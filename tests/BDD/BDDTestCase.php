<?php

namespace Tests\BDD;

use App\Models\Antrean;
use App\Models\DrafSoap;
use App\Models\Hospital;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\PemeriksaanAwal;
use App\Models\Pengguna;
use App\Models\Wawancara;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

abstract class BDDTestCase extends TestCase
{
    use DatabaseTransactions;

    /** @var array<int, array{0: string, 1: string}> Langkah yang sudah dijalankan: [kata kunci, deskripsi] */
    protected array $bddStepLog = [];

    protected int $bddStartedAt = 0;

    protected function setUp(): void
    {
        $this->bddStartedAt = hrtime(true);

        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->recordBddScenario();

        parent::tearDown();
    }

    /**
     * BDD Step: Given (Dengan/Diberikan)
     */
    protected function given(string $description): static
    {
        $this->bddStepLog[] = ['Given', $description];
        return $this;
    }

    /**
     * BDD Step: When (Ketika)
     */
    protected function when(string $description): static
    {
        $this->bddStepLog[] = ['When', $description];
        return $this;
    }

    /**
     * BDD Step: Then (Maka)
     */
    protected function then(string $description): static
    {
        $this->bddStepLog[] = ['Then', $description];
        return $this;
    }

    /**
     * BDD Step: And (Dan)
     */
    protected function and(string $description): static
    {
        $this->bddStepLog[] = ['And', $description];
        return $this;
    }

    /**
     * Tulis hasil skenario (langkah, status, durasi) ke file laporan yang dibaca `php artisan test:bdd`.
     * Hanya aktif jika runner menyetel BDD_REPORT_FILE, sehingga `php artisan test` biasa tidak terpengaruh.
     */
    private function recordBddScenario(): void
    {
        $reportFile = getenv('BDD_REPORT_FILE');
        if (! $reportFile) {
            return;
        }

        $class = new \ReflectionClass($this);
        $method = $class->getMethod($this->name());
        preg_match('/features\/([\w\-]+\.feature)/', (string) $class->getDocComment(), $feature);
        preg_match('/@scenario\s+(.+)/', (string) $method->getDocComment(), $scenario);

        $status = $this->status();

        file_put_contents($reportFile, json_encode([
            'feature'  => $feature[1] ?? null,
            'class'    => $class->getShortName(),
            'scenario' => isset($scenario[1]) ? trim($scenario[1]) : $this->name(),
            'status'   => match (true) {
                $status->isSuccess() => 'passed',
                $status->isSkipped(), $status->isIncomplete() => 'skipped',
                default => 'failed',
            },
            'message'  => $status->isSuccess() ? null : $status->message(),
            'steps'    => $this->bddStepLog,
            'duration' => (hrtime(true) - $this->bddStartedAt) / 1e9,
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    /**
     * Ambil hospital default untuk testing (RSUA)
     */
    protected function getDefaultHospital(): Hospital
    {
        return Hospital::where('hospital_code', '3578770')->first()
            ?? Hospital::firstOrCreate(
                ['hospital_code' => '3578770'],
                [
                    'name'      => 'RS Universitas Airlangga',
                    'type'      => 'RSU',
                    'address'   => 'Jl. Dharmahusada Permai No. 1, Mulyorejo',
                    'city'      => 'Kota Surabaya',
                    'province'  => 'Jawa Timur',
                    'is_active' => true,
                ]
            );
    }

    /**
     * Ambil hospital sekunder untuk multi-tenancy testing (RSUD Dr Soetomo)
     */
    protected function getSecondaryHospital(): Hospital
    {
        return Hospital::where('hospital_code', '3578016')->first()
            ?? Hospital::firstOrCreate(
                ['hospital_code' => '3578016'],
                [
                    'name'      => 'RSUD Dr. Soetomo',
                    'type'      => 'RSUD',
                    'address'   => 'Jl. Mayjen Prof. Dr. Moestopo No. 6-8, Gubeng',
                    'city'      => 'Kota Surabaya',
                    'province'  => 'Jawa Timur',
                    'is_active' => true,
                ]
            );
    }

    /**
     * Helper membuat pengguna dokter aktif
     */
    protected function createDokter(array $overrides = []): Pengguna
    {
        $hospital = $overrides['hospital'] ?? $this->getDefaultHospital();
        unset($overrides['hospital']);

        return Pengguna::create(array_merge([
            'nama_lengkap'      => 'dr. ' . fake()->name() . ', Sp.PD',
            'email'             => 'dokter.' . uniqid() . '@medscribe.id',
            'role'              => 'dokter',
            'nomor_sip'         => '503/' . random_int(1000, 9999) . '/SIP-D/2026',
            'hospital_id'       => $hospital->id,
            'email_verified_at' => now(),
            'approval_status'   => 'approved',
            'password'          => Hash::make('password123'),
        ], $overrides));
    }

    /**
     * Helper membuat Admin RS aktif untuk rumah sakit tertentu
     */
    protected function createAdmin(?Hospital $hospital = null): Pengguna
    {
        $hospital ??= $this->getDefaultHospital();

        return Pengguna::create([
            'nama_lengkap'      => 'Admin ' . $hospital->hospital_name,
            'email'             => 'admin.bdd.' . uniqid() . '@medscribe.id',
            'role'              => 'admin',
            'hospital_id'       => $hospital->id,
            'email_verified_at' => now(),
            'approval_status'   => 'active',
            'password'          => Hash::make('password123'),
        ]);
    }

    /**
     * Helper membuat pasien beserta antrean hari ini di rumah sakit tertentu
     *
     * @return array{0: Pasien, 1: Antrean}
     */
    protected function createPasienDenganAntrean(Hospital $hospital, string $nama, string $statusAntrean = 'Menunggu TTV'): array
    {
        $pasien = Pasien::create([
            'hospital_id'    => $hospital->id,
            'no_rekam_medis' => 'BDD-' . uniqid(),
            'nama_pasien'    => $nama,
            'jenis_kelamin'  => 'Laki-laki',
            'umur'           => 35,
        ]);

        $antrean = Antrean::create([
            'hospital_id'       => $hospital->id,
            'id_pasien'         => $pasien->id_pasien,
            'tanggal_kunjungan' => now('Asia/Jakarta')->toDateString(),
            'status'            => $statusAntrean,
        ]);

        return [$pasien, $antrean];
    }

    /**
     * Helper kunjungan poliklinik yang sedang ditangani dokter, lengkap dengan TTV dari perawat
     * (TD 120/80, nadi 80, suhu 36,8, napas 18, SpO2 98).
     */
    protected function createKunjunganKlinis(Pengguna $dokter, string $namaPasien = 'Pasien Klinis BDD', ?Pengguna $perawat = null): Kunjungan
    {
        $hospital = $dokter->hospital;
        [$pasien, $antrean] = $this->createPasienDenganAntrean($hospital, $namaPasien, 'Sedang Diperiksa');
        $perawat ??= $this->createPerawat(['hospital' => $hospital]);

        $kunjungan = Kunjungan::create([
            'hospital_id' => $hospital->id,
            'id_antrean'  => $antrean->id_antrean,
            'id_pasien'   => $pasien->id_pasien,
            'id_dokter'   => $dokter->id_pengguna,
            'tanggal'     => now('Asia/Jakarta')->toDateString(),
            'status'      => 'Sedang Diperiksa',
        ]);

        PemeriksaanAwal::create([
            'id_kunjungan'            => $kunjungan->id_kunjungan,
            'id_perawat'              => $perawat->id_pengguna,
            'tekanan_darah'           => '120/80',
            'tekanan_darah_sistolik'  => 120,
            'tekanan_darah_diastolik' => 80,
            'nadi'                    => 80,
            'suhu_tubuh'              => 36.8,
            'laju_pernapasan'         => 18,
            'saturasi_oksigen'        => 98,
        ]);

        return $kunjungan;
    }

    /**
     * Helper transkrip wawancara yang sudah ditinjau dokter.
     */
    protected function createWawancaraDitinjau(Kunjungan $kunjungan, string $transkrip = 'Pasien batuk berdahak sejak 3 hari, disertai demam ringan.'): Wawancara
    {
        return Wawancara::create([
            'id_kunjungan'           => $kunjungan->id_kunjungan,
            'status'                 => 'Wawancara Selesai',
            'jawaban'                => [],
            'transkrip'              => $transkrip,
            'processing_status'      => 'completed',
            'transcript_reviewed_at' => now(),
            'transcript_verified_by' => $kunjungan->id_dokter,
        ]);
    }

    /**
     * Helper draf SOAP hasil AI untuk sebuah kunjungan.
     */
    protected function createDrafSoap(Kunjungan $kunjungan, array $overrides = []): DrafSoap
    {
        return DrafSoap::create(array_merge([
            'id_kunjungan'      => $kunjungan->id_kunjungan,
            'id_pengguna'       => $kunjungan->id_dokter,
            'subjective_text'   => 'Batuk berdahak sejak 3 hari, demam ringan.',
            'objective_text'    => 'TD 120/80 mmHg, Nadi 80 x/menit, Suhu 36,8°C.',
            'assessment_text'   => 'Faringitis akut.',
            'plan_text'         => 'Edukasi istirahat dan minum air hangat.',
            'kode_icd10'        => 'J02.9',
            'needs_review'      => false,
            'generation_status' => 'completed',
            'source_type'       => 'mock_generation',
        ], $overrides));
    }

    /**
     * Isi formulir SOAP (identitas pasien + empat bagian SOAP) seperti yang dikirim halaman rekam medis.
     */
    protected function formSoap(Kunjungan $kunjungan, array $ubah = []): array
    {
        $pasien = $kunjungan->pasien()->first();
        $draf = $kunjungan->drafSoap()->first();

        return array_merge([
            'no_rekam_medis'  => $pasien->no_rekam_medis,
            'nama_pasien'     => $pasien->nama_pasien,
            'tanggal_lahir'   => $pasien->tanggal_lahir?->toDateString(),
            'jenis_kelamin'   => $pasien->jenis_kelamin,
            'subjective_text' => $draf?->subjective_text,
            'objective_text'  => $draf?->objective_text,
            'assessment_text' => $draf?->assessment_text,
            'plan_text'       => $draf?->plan_text,
            'kode_icd10'      => $draf?->kode_icd10,
        ], $ubah);
    }

    /**
     * Helper membuat pengguna perawat aktif
     */
    protected function createPerawat(array $overrides = []): Pengguna
    {
        $hospital = $overrides['hospital'] ?? $this->getDefaultHospital();
        unset($overrides['hospital']);

        return Pengguna::create(array_merge([
            'nama_lengkap'      => fake()->name(),
            'email'             => 'perawat.' . uniqid() . '@medscribe.id',
            'role'              => 'perawat',
            'nomor_sip'         => '503/' . random_int(1000, 9999) . '/SIPP/2026',
            'hospital_id'       => $hospital->id,
            'email_verified_at' => now(),
            'approval_status'   => 'approved',
            'password'          => Hash::make('password123'),
        ], $overrides));
    }
}

