<?php

namespace Tests\BDD;

use App\Models\DrafSoap;
use App\Models\Finalisasi;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\Pengguna;
use Illuminate\Support\Facades\Http;

/**
 * BDD Test Suite: Fitur 12 - Review, Edit, dan Verifikasi Draf SOAP
 * Mengimplementasikan pengujian berbasis perilaku sesuai features/12_review_dan_verifikasi_soap.feature
 */
class ReviewVerifikasiSoapBDDTest extends BDDTestCase
{
    protected Pengguna $dokter;
    protected Kunjungan $kunjungan;

    protected function setUp(): void
    {
        parent::setUp();

        // Background: dokter login dan draf SOAP pasiennya sudah dibuat dari transkrip yang ditinjau.
        $this->dokter = $this->createDokter();
        $this->kunjungan = $this->createKunjunganKlinis($this->dokter, 'Pasien Review SOAP BDD');
        $this->createWawancaraDitinjau($this->kunjungan);
        $this->createDrafSoap($this->kunjungan);
    }

    private function halamanRekamMedis(): string
    {
        return route('dokter.rekam-medis', ['id_antrean' => $this->kunjungan->id_antrean]);
    }

    private function simpanKoreksi(array $ubah, ?Pengguna $sebagai = null)
    {
        return $this->actingAs($sebagai ?? $this->dokter)
            ->from($this->halamanRekamMedis())
            ->put(route('dokter.soap.save', $this->kunjungan), $this->formSoap($this->kunjungan, $ubah));
    }

    private function verifikasi()
    {
        return $this->actingAs($this->dokter)
            ->from($this->halamanRekamMedis())
            ->post(route('dokter.soap.verify', $this->kunjungan), $this->formSoap($this->kunjungan));
    }

    /**
     * Skenario: Dokter menyimpan koreksi kode ICD-10 dan Plan
     * @scenario Save Corrections to the SOAP Draft
     */
    public function test_skenario_dokter_menyimpan_koreksi_soap(): void
    {
        $this->when('Dokter memilih kode ICD-10 "J00", mengubah teks Plan, lalu menekan "Simpan Koreksi"');
        $planBaru = 'Paracetamol 3x500 mg bila demam, kontrol 3 hari lagi.';
        $response = $this->simpanKoreksi(['kode_icd10' => 'J00', 'plan_text' => $planBaru]);

        $this->then('Sistem menampilkan pesan "Perubahan draf SOAP berhasil disimpan."');
        $response->assertSessionHasNoErrors();
        $response->assertSessionHas('status', 'Perubahan draf SOAP berhasil disimpan.');

        $this->and('Draf SOAP menyimpan kode ICD-10 "J00" dan teks Plan yang baru');
        $draf = DrafSoap::where('id_kunjungan', $this->kunjungan->id_kunjungan)->firstOrFail();
        $this->assertSame('J00', $draf->kode_icd10);
        $this->assertSame($planBaru, $draf->plan_text);
    }

    /**
     * Skenario: Koreksi ditolak bila salah satu bagian SOAP dikosongkan
     * @scenario Failed Save With Empty Section
     */
    public function test_skenario_simpan_gagal_bila_bagian_kosong(): void
    {
        $this->when('Dokter mengosongkan Assessment lalu menekan "Simpan Koreksi"');
        $response = $this->simpanKoreksi(['assessment_text' => '']);

        $this->then('Sistem menampilkan pesan "Field ini wajib diisi."');
        $response->assertSessionHasErrors(['assessment_text' => 'Field ini wajib diisi.']);
        $this->assertSame('Faringitis akut.', DrafSoap::where('id_kunjungan', $this->kunjungan->id_kunjungan)->value('assessment_text'));
    }

    /**
     * Skenario: Koreksi ditolak bila No. RM sudah dipakai pasien lain
     * @scenario Failed Save With Duplicate Medical Record Number
     */
    public function test_skenario_simpan_gagal_bila_no_rm_ganda(): void
    {
        $pasienLain = Pasien::create([
            'hospital_id'    => $this->dokter->hospital_id,
            'no_rekam_medis' => 'RM-LAIN-' . uniqid(),
            'nama_pasien'    => 'Pasien Lain BDD',
        ]);

        $this->when('Dokter mengganti No. RM dengan nomor milik pasien lain lalu menekan "Simpan Koreksi"');
        $response = $this->simpanKoreksi(['no_rekam_medis' => $pasienLain->no_rekam_medis]);

        $this->then('Sistem menampilkan pesan "No. RM ini sudah dipakai pasien lain."');
        $response->assertSessionHasErrors(['no_rekam_medis' => 'No. RM ini sudah dipakai pasien lain.']);
        $this->assertNotSame($pasienLain->no_rekam_medis, $this->kunjungan->pasien()->value('no_rekam_medis'));
    }

    /**
     * Skenario: Dokter memverifikasi draf SOAP dan bagian tindak lanjut terbuka
     * @scenario Verify the SOAP Draft
     */
    public function test_skenario_dokter_memverifikasi_draf_soap(): void
    {
        $this->when('Dokter menekan "Verifikasi SOAP" dan mengonfirmasi "Verifikasi"');
        $response = $this->verifikasi();

        $this->then('Sistem menampilkan pesan "Draf SOAP berhasil diverifikasi oleh dokter."');
        $response->assertSessionHas('status', 'Draf SOAP berhasil diverifikasi oleh dokter.');

        $this->and('Status kunjungan menjadi "SOAP Terverifikasi"');
        $this->assertSame(Kunjungan::STATUS_SOAP_TERVERIFIKASI, $this->kunjungan->fresh()->status);

        $this->and('Bagian tindak lanjut terbuka');
        $this->actingAs($this->dokter)->get($this->halamanRekamMedis())
            ->assertOk()
            ->assertSee('Buat E-Resep')
            ->assertDontSee('Verifikasi draf SOAP untuk membuka tindak lanjut medis.');
    }

    /**
     * Skenario: Membuat ulang draf AI setelah verifikasi membatalkan status terverifikasi
     * @scenario Regenerate the Draft After Verification
     */
    public function test_skenario_buat_ulang_draf_setelah_verifikasi(): void
    {
        $this->given('Draf SOAP sudah diverifikasi');
        $this->verifikasi()->assertSessionHas('status', 'Draf SOAP berhasil diverifikasi oleh dokter.');

        $this->when('Dokter menekan "Buat Ulang Draf AI" dan mengonfirmasi');
        $response = $this->actingAs($this->dokter)
            ->from($this->halamanRekamMedis())
            ->post(route('dokter.soap.generate', $this->kunjungan));

        $this->then('Sistem menampilkan pesan "Draf SOAP berhasil dibuat ulang menggunakan OpenRouter AI."');
        $response->assertSessionHas('status', 'Draf SOAP berhasil dibuat ulang menggunakan OpenRouter AI.');

        $this->and('Draf SOAP tidak lagi berstatus terverifikasi');
        $this->assertSame(Kunjungan::STATUS_SOAP_BELUM_DIVERIFIKASI, $this->kunjungan->fresh()->status);
        $this->assertSame('Perlu Ditinjau', Finalisasi::where('id_kunjungan', $this->kunjungan->id_kunjungan)->value('status'));
    }

    /**
     * Skenario: Dokter lain di RS yang sama tidak dapat mengubah draf SOAP
     * @scenario Another Doctor Cannot Edit the SOAP Draft
     */
    public function test_skenario_dokter_lain_tidak_dapat_mengubah_soap(): void
    {
        $this->given('Dokter lain di rumah sakit yang sama sedang login');
        $dokterLain = $this->createDokter(['hospital' => $this->dokter->hospital]);

        $this->when('Dokter tersebut menyimpan koreksi pada draf SOAP pasien ini');
        $response = $this->simpanKoreksi(['plan_text' => 'Diubah oleh dokter lain.'], $dokterLain);

        $this->then('Sistem merespons 403 Forbidden dengan pesan "Kunjungan ini ditugaskan kepada dokter lain."');
        $response->assertForbidden();
        $response->assertSee('Kunjungan ini ditugaskan kepada dokter lain.');

        $this->and('Draf SOAP tidak berubah');
        $this->assertSame('Edukasi istirahat dan minum air hangat.', DrafSoap::where('id_kunjungan', $this->kunjungan->id_kunjungan)->value('plan_text'));
    }

    /**
     * Skenario: Saran ICD-10 di luar katalog dibuang (respons OpenRouter dipalsukan, tanpa memanggil API sungguhan)
     * @scenario ICD-10 Codes Outside the Catalog Are Discarded
     */
    public function test_skenario_kode_icd10_di_luar_katalog_dibuang(): void
    {
        $this->given('AI menyarankan kode ICD-10 "J00" dan "ZZ9.99" untuk transkrip');
        config([
            'medscribe.soap_driver'        => 'openrouter',
            'medscribe.openrouter.api_key' => 'sk-or-test-bdd-palsu',
        ]);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response([
            'choices' => [[
                'message' => ['content' => json_encode([
                    'subjective'         => 'Pilek dan bersin sejak 2 hari.',
                    'objective'          => 'TD 120/80 mmHg.',
                    'assessment'         => 'Common cold.',
                    'plan'               => 'Istirahat dan cukup minum.',
                    'icd10Suggestions'   => [
                        ['code' => 'J00', 'description' => 'Acute nasopharyngitis'],
                        ['code' => 'ZZ9.99', 'description' => 'Kode karangan'],
                    ],
                    'missingInformation' => [],
                    'reviewWarnings'     => [],
                ])],
            ]],
        ])]);

        $this->when('Draf SOAP dibuat');
        $response = $this->actingAs($this->dokter)
            ->from($this->halamanRekamMedis())
            ->post(route('dokter.soap.generate', $this->kunjungan));
        $response->assertSessionHas('status', 'Draf SOAP berhasil dibuat ulang menggunakan OpenRouter AI.');
        Http::assertSentCount(1);

        $this->then('Saran ICD-10 memuat "J00"');
        $draf = DrafSoap::where('id_kunjungan', $this->kunjungan->id_kunjungan)->firstOrFail();
        $kode = array_column($draf->icd10_suggestions ?? [], 'code');
        $this->assertContains('J00', $kode);
        $this->assertSame('J00', $draf->kode_icd10);

        $this->and('Saran ICD-10 tidak memuat "ZZ9.99"');
        $this->assertNotContains('ZZ9.99', $kode);
    }
}
