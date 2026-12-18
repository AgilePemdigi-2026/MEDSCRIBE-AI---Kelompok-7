<?php

namespace Tests\BDD;

use App\Models\Antrean;
use App\Models\DrafSoap;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\PemeriksaanAwal;
use App\Models\Pengguna;

/**
 * BDD Test Suite: Fitur 05 - Nurse Station - Manajemen Antrean dan Input Pemeriksaan Awal TTV
 * Mengimplementasikan pengujian berbasis perilaku sesuai features/05_nurse_station_pemeriksaan_awal.feature
 */
class NurseStationPemeriksaanAwalBDDTest extends BDDTestCase
{
    protected Pengguna $perawat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->perawat = $this->createPerawat();
    }

    /**
     * Skenario: Perawat mendaftarkan pasien baru hanya dengan data identitas, lalu diarahkan ke form TTV
     * @scenario Register New Patient with Identity Data Only
     */
    public function test_skenario_perawat_mendaftarkan_pasien_baru(): void
    {
        $this->given('Perawat aktif sedang login di Nurse Station');
        $namaPasien = 'Andi Prasetyo ' . uniqid();

        $this->when('Perawat mengisi form registrasi pasien baru berisi data diri');
        $response = $this->actingAs($this->perawat)->post('/perawat/pasien-baru', [
            'nama_pasien'   => $namaPasien,
            'tanggal_lahir' => '1990-05-15',
            'jenis_kelamin' => 'Laki-laki',
            'nik'           => '3578012345670001',
            'no_bpjs'       => '0001234567890',
            'no_hp'         => '081234567890',
        ]);

        $this->then('Data pasien baru tersimpan di database dengan nomor rekam medis');
        $response->assertSessionDoesntHaveErrors();
        $pasien = Pasien::where('nama_pasien', $namaPasien)->first();
        $this->assertNotNull($pasien);
        $this->assertNotEmpty($pasien->no_rekam_medis);
        $this->assertSame('3578012345670001', $pasien->nik);
        $this->assertSame('0001234567890', $pasien->no_bpjs);
        $this->assertSame('081234567890', $pasien->no_hp);
        $this->assertSame('1990-05-15', $pasien->tanggal_lahir->toDateString());
        $this->assertSame(\Carbon\Carbon::parse('1990-05-15')->age, $pasien->umur);
        $response->assertSessionHas('status', 'Pasien berhasil didaftarkan dengan No. RM ' . $pasien->no_rekam_medis . '. Lanjutkan dengan mengisi TTV.');

        $this->and('Antrean baru terbuat dengan status "Menunggu TTV" dan perawat diarahkan ke form TTV');
        $antrean = Antrean::where('id_pasien', $pasien->id_pasien)->first();
        $this->assertNotNull($antrean);
        $this->assertEquals('Menunggu TTV', $antrean->status);
        $response->assertRedirect(route('perawat.dashboard', ['antrean_id' => $antrean->id_antrean]));
    }

    /**
     * Skenario: Perawat mencari pasien pada daftar antrean
     * @scenario Search Patient in Queue
     */
    public function test_skenario_perawat_mencari_pasien_pada_antrean(): void
    {
        $this->given('Terdapat dua pasien antrean aktif: "Budi Santoso BDD" dan "Siti Aminah BDD"');
        $pasienA = Pasien::create([
            'hospital_id'    => $this->perawat->hospital_id,
            'no_rekam_medis' => 'SRCH-1-' . uniqid(),
            'nama_pasien'    => 'Budi Santoso BDD',
            'jenis_kelamin'  => 'Laki-laki',
        ]);
        Antrean::create([
            'hospital_id'       => $this->perawat->hospital_id,
            'id_pasien'         => $pasienA->id_pasien,
            'tanggal_kunjungan' => now()->toDateString(),
            'status'            => 'Menunggu TTV',
        ]);

        $pasienB = Pasien::create([
            'hospital_id'    => $this->perawat->hospital_id,
            'no_rekam_medis' => 'SRCH-2-' . uniqid(),
            'nama_pasien'    => 'Siti Aminah BDD',
            'jenis_kelamin'  => 'Perempuan',
        ]);
        Antrean::create([
            'hospital_id'       => $this->perawat->hospital_id,
            'id_pasien'         => $pasienB->id_pasien,
            'tanggal_kunjungan' => now()->toDateString(),
            'status'            => 'Menunggu TTV',
        ]);

        $this->when('Perawat melakukan pencarian antrean dengan kata kunci "Budi"');
        $response = $this->actingAs($this->perawat)->get('/perawat/dashboard?cari=Budi+Santoso+BDD');

        $this->then('Hasil antrean menampilkan nama "Budi Santoso BDD"');
        $response->assertStatus(200);
        $response->assertSee('Budi Santoso BDD');

        $this->and('Hasil antrean tidak memuat nama "Siti Aminah BDD"');
        $response->assertDontSee('Siti Aminah BDD');
    }

    /**
     * Skenario: Perawat berhasil menginput TTV lengkap dan status antrean berubah menjadi Siap Periksa
     * @scenario Record Vital Signs (TTV) for Waiting Patient
     */
    public function test_skenario_perawat_input_ttv_dan_status_menjadi_siap_periksa(): void
    {
        $this->given('Pasien antrean dengan status "Menunggu TTV"');
        $pasien = Pasien::create([
            'hospital_id'    => $this->perawat->hospital_id,
            'no_rekam_medis' => 'TTV-' . uniqid(),
            'nama_pasien'    => 'Pasien Cek TTV',
            'jenis_kelamin'  => 'Laki-laki',
        ]);
        $antrean = Antrean::create([
            'hospital_id'       => $this->perawat->hospital_id,
            'id_pasien'         => $pasien->id_pasien,
            'tanggal_kunjungan' => now()->toDateString(),
            'status'            => 'Menunggu TTV',
        ]);

        $this->when('Perawat mengirimkan payload data TTV lengkap');
        $payload = [
            'id_antrean'      => $antrean->id_antrean,
            'tekanan_darah'   => '120/80',
            'nadi'            => 80,
            'suhu_tubuh'      => 36.8,
            'laju_pernapasan' => 18,
            'saturasi_oksigen' => 98,
            'berat_badan'     => 65,
            'tinggi_badan'    => 170,
            'catatan'         => 'Pusing sejak kemarin malam',
        ];
        $response = $this->actingAs($this->perawat)->post('/perawat/pemeriksaan-awal', $payload);

        $this->then('Data pemeriksaan awal tersimpan untuk kunjungan pasien ini dengan semua nilai yang diisi');
        $response->assertSessionDoesntHaveErrors();
        $response->assertRedirect(route('perawat.dashboard', ['antrean_id' => $antrean->id_antrean]));
        $response->assertSessionHas('status', 'Data berhasil disimpan!');
        $kunjungan = Kunjungan::where('id_antrean', $antrean->id_antrean)->first();
        $this->assertNotNull($kunjungan);
        $this->assertDatabaseHas('pemeriksaan_awal', [
            'id_kunjungan'     => $kunjungan->id_kunjungan,
            'tekanan_darah'    => '120/80',
            'nadi'             => 80,
            'suhu_tubuh'       => 36.8,
            'laju_pernapasan'  => 18,
            'saturasi_oksigen' => 98,
            'berat_badan'      => 65,
            'tinggi_badan'     => 170,
            'catatan'          => 'Pusing sejak kemarin malam',
        ]);

        $this->and('Status antrean pasien terupdate menjadi "Siap Periksa"');
        $antrean->refresh();
        $this->assertEquals('Siap Periksa', $antrean->status);

        $this->and('Komponen Objective pada Draf SOAP dokter otomatis terisi ringkasan TTV');
        $draf = DrafSoap::where('id_kunjungan', $kunjungan->id_kunjungan)->first();
        $this->assertNotNull($draf);
        $this->assertStringContainsString('TD 120/80', $draf->objective_text);
        $this->assertStringContainsString('Nadi 80', $draf->objective_text);
        $this->assertStringContainsString('Suhu 36,8°C', $draf->objective_text);
    }

    /**
     * Skenario: Perawat membatalkan pemeriksaan pasien dengan alasan yang valid
     * @scenario Cancel Patient Registration
     */
    public function test_skenario_perawat_membatalkan_pemeriksaan_pasien(): void
    {
        $this->given('Pasien antrean menunggu TTV yang batal periksa');
        $pasien = Pasien::create([
            'hospital_id'    => $this->perawat->hospital_id,
            'no_rekam_medis' => 'BATAL-' . uniqid(),
            'nama_pasien'    => 'Pasien Batal Hadir',
            'jenis_kelamin'  => 'Laki-laki',
        ]);
        $antrean = Antrean::create([
            'hospital_id'       => $this->perawat->hospital_id,
            'id_pasien'         => $pasien->id_pasien,
            'tanggal_kunjungan' => now()->toDateString(),
            'status'            => 'Menunggu TTV',
        ]);

        $this->when('Perawat mengirimkan aksi delete pembatalan dengan alasan');
        // Nilai tetap yang dikirim dialog "Hapus Registrasi Pasien?" pada Nurse Station.
        $alasan = 'Pasien tidak hadir / pembatalan registrasi oleh perawat';
        $response = $this->actingAs($this->perawat)->delete('/perawat/pasien/' . $pasien->id_pasien, [
            'alasan' => $alasan,
        ]);

        $this->then('Record pasien ter-soft delete (deleted_at tidak null)');
        $response->assertRedirect(route('perawat.dashboard', ['tab' => 'pasien']));
        $pasien->refresh();
        $response->assertSessionHas('status', "Registrasi pasien {$pasien->nama_pasien} ({$pasien->no_rekam_medis}) berhasil dibatalkan.");
        $this->assertNotNull($pasien->deleted_at);

        $this->and('Metadata audit tersimpan dengan alasan pembatalan dan ID perawat');
        $this->assertEquals($this->perawat->id_pengguna, $pasien->cancelled_by);
        $this->assertEquals($alasan, $pasien->cancellation_reason);

        $this->and('Status antrean pasien diperbarui menjadi "Dibatalkan"');
        $antrean->refresh();
        $this->assertEquals('Dibatalkan', $antrean->status);
    }

    /**
     * Skenario: Pasien darurat didaftarkan hanya dengan nama
     * @scenario Register Emergency Patient with Name Only
     */
    public function test_skenario_pasien_darurat_didaftarkan_hanya_dengan_nama(): void
    {
        $this->given('Perawat aktif sedang login di Nurse Station');
        $nama = 'Tn. X (tanpa identitas) ' . uniqid();

        $this->when('Perawat mendaftarkan pasien baru hanya dengan mengisi nama lengkap');
        $response = $this->actingAs($this->perawat)->post('/perawat/pasien-baru', [
            'nama_pasien' => $nama,
        ]);

        $this->then('Pasien tersimpan tanpa umur dan jenis kelamin');
        $response->assertSessionDoesntHaveErrors();
        $pasien = Pasien::where('nama_pasien', $nama)->first();
        $this->assertNotNull($pasien);
        $this->assertNull($pasien->umur);
        $this->assertNull($pasien->jenis_kelamin);
        $this->assertNotEmpty($pasien->no_rekam_medis);

        $this->and('Antrean berstatus "Menunggu TTV" terbuat untuk pasien tersebut');
        $antrean = Antrean::where('id_pasien', $pasien->id_pasien)->first();
        $this->assertNotNull($antrean);
        $this->assertSame('Menunggu TTV', $antrean->status);

        $this->and('Belum ada pemeriksaan awal maupun draf SOAP');
        $kunjungan = Kunjungan::where('id_antrean', $antrean->id_antrean)->firstOrFail();
        $this->assertDatabaseMissing('pemeriksaan_awal', ['id_kunjungan' => $kunjungan->id_kunjungan]);
        $this->assertDatabaseMissing('draf_soap', ['id_kunjungan' => $kunjungan->id_kunjungan]);
    }

    /**
     * Skenario: TTV pasien darurat disimpan tanpa berat badan, tinggi badan, dan catatan
     * @scenario Record Vital Signs for an Emergency Patient
     */
    public function test_skenario_ttv_pasien_darurat_tanpa_data_opsional(): void
    {
        $this->given('Pasien antrean dengan status "Menunggu TTV"');
        [, $antrean] = $this->createPasienDenganAntrean($this->perawat->hospital, 'Pasien Darurat TTV ' . uniqid());

        $this->when('Perawat hanya mengisi TD, nadi, suhu, laju napas, dan SpO2 lalu menyimpan');
        $response = $this->actingAs($this->perawat)->post('/perawat/pemeriksaan-awal', [
            'id_antrean'       => $antrean->id_antrean,
            'tekanan_darah'    => '90/60',
            'nadi'             => 110,
            'suhu_tubuh'       => 38.2,
            'laju_pernapasan'  => 24,
            'saturasi_oksigen' => 94,
        ]);

        $this->then('Pemeriksaan awal tersimpan tanpa berat badan, tinggi badan, dan catatan perawat');
        $response->assertSessionDoesntHaveErrors();
        $kunjungan = Kunjungan::where('id_antrean', $antrean->id_antrean)->firstOrFail();
        $pemeriksaan = PemeriksaanAwal::where('id_kunjungan', $kunjungan->id_kunjungan)->first();
        $this->assertNotNull($pemeriksaan);
        $this->assertSame('90/60', $pemeriksaan->tekanan_darah);
        $this->assertNull($pemeriksaan->berat_badan);
        $this->assertNull($pemeriksaan->tinggi_badan);
        $this->assertNull($pemeriksaan->catatan);

        $this->and('Status antrean berubah menjadi "Siap Periksa"');
        $this->assertSame('Siap Periksa', $antrean->fresh()->status);
    }

    /**
     * Skenario: Kunjungan ulang pasien lama tanpa membuat No. RM baru, dan tidak bisa didaftarkan dua kali
     * @scenario Register Repeat Visit for an Existing Patient
     */
    public function test_skenario_kunjungan_ulang_pasien_lama(): void
    {
        $this->given('Pasien "Rudi Hartono BDD" pernah terdaftar dan kunjungan terakhirnya sudah selesai');
        [$pasien] = $this->createPasienDenganAntrean($this->perawat->hospital, 'Rudi Hartono BDD', 'Selesai');
        $jumlahPasienAwal = Pasien::count();

        $this->when('Perawat menekan "Daftarkan kunjungan" pada pasien tersebut');
        $response = $this->actingAs($this->perawat)->post(route('perawat.pasien.kunjungan', $pasien->id_pasien));

        $this->then('Antrean baru "Menunggu TTV" terbuat untuk pasien yang sama');
        $antreanBaru = Antrean::where('id_pasien', $pasien->id_pasien)->where('status', 'Menunggu TTV')->first();
        $this->assertNotNull($antreanBaru);
        $response->assertRedirect(route('perawat.dashboard', ['antrean_id' => $antreanBaru->id_antrean]));
        $response->assertSessionHas('status', 'Kunjungan Rudi Hartono BDD (No. RM ' . $pasien->no_rekam_medis . ') berhasil didaftarkan. Lanjutkan dengan mengisi TTV.');

        $this->and('Tidak ada data pasien atau No. RM baru');
        $this->assertSame($jumlahPasienAwal, Pasien::count());
        $this->assertSame($pasien->no_rekam_medis, $pasien->fresh()->no_rekam_medis);

        $this->when('Perawat menekan "Daftarkan kunjungan" lagi selagi antrean itu masih aktif');
        $ulang = $this->actingAs($this->perawat)->post(route('perawat.pasien.kunjungan', $pasien->id_pasien));

        $this->then('Sistem menampilkan peringatan bahwa pasien masih ada di antrean');
        $ulang->assertSessionHas('warning', 'Rudi Hartono BDD masih ada di antrean (status: Menunggu TTV). Kunjungan baru bisa didaftarkan setelah antrean itu selesai.');

        $this->and('Tidak ada antrean tambahan yang dibuat');
        $this->assertSame(1, Antrean::where('id_pasien', $pasien->id_pasien)->where('status', 'Menunggu TTV')->count());
    }

    /**
     * Skenario: Peringatan NIK ganda sebelum pasien baru disimpan
     * @scenario Warning for Duplicate NIK
     */
    public function test_skenario_peringatan_nik_ganda(): void
    {
        $this->given('Pasien dengan NIK "3578019988770001" sudah terdaftar di rumah sakit perawat');
        $pasienLama = Pasien::create([
            'hospital_id'    => $this->perawat->hospital_id,
            'no_rekam_medis' => 'NIK-' . uniqid(),
            'nama_pasien'    => 'Pasien Lama NIK BDD',
            'nik'            => '3578019988770001',
        ]);

        $this->when('Perawat mendaftarkan pasien baru "Pasien Kembar BDD" dengan NIK yang sama');
        $data = ['nama_pasien' => 'Pasien Kembar BDD', 'nik' => '3578019988770001'];
        $response = $this->actingAs($this->perawat)->post('/perawat/pasien-baru', $data);

        $this->then('Pasien belum disimpan dan sistem menandai pasien serupa');
        $this->assertDatabaseMissing('pasien', ['nama_pasien' => 'Pasien Kembar BDD']);
        $response->assertSessionHas('pasien_serupa', [$pasienLama->id_pasien]);

        $this->and('Halaman Nurse Station menampilkan peringatan "NIK atau No. BPJS ini sudah terdaftar"');
        $this->actingAs($this->perawat)
            ->withSession(['pasien_serupa' => [$pasienLama->id_pasien]])
            ->get('/perawat/dashboard')
            ->assertSee('NIK atau No. BPJS ini sudah terdaftar')
            ->assertSee('Pasien Lama NIK BDD');

        $this->when('Perawat menekan "Tetap daftarkan pasien baru"');
        $lanjut = $this->actingAs($this->perawat)->post('/perawat/pasien-baru', $data + ['konfirmasi_duplikat' => '1']);

        $this->then('Pasien baru tersimpan dengan No. RM yang berbeda');
        $lanjut->assertSessionDoesntHaveErrors();
        $pasienBaru = Pasien::where('nama_pasien', 'Pasien Kembar BDD')->first();
        $this->assertNotNull($pasienBaru);
        $this->assertNotSame($pasienLama->no_rekam_medis, $pasienBaru->no_rekam_medis);
    }

    /**
     * Skenario: TTV ditolak bila formatnya salah atau field wajib kosong
     * @scenario Vital Signs Rejected When Invalid
     */
    public function test_skenario_ttv_tidak_valid_ditolak(): void
    {
        $this->given('Pasien antrean dengan status "Menunggu TTV"');
        [, $antrean] = $this->createPasienDenganAntrean($this->perawat->hospital, 'Pasien TTV Salah ' . uniqid());

        $this->when('Perawat mengisi tekanan darah "120-80" dan mengosongkan SpO2');
        $response = $this->actingAs($this->perawat)->post('/perawat/pemeriksaan-awal', [
            'id_antrean'      => $antrean->id_antrean,
            'tekanan_darah'   => '120-80',
            'nadi'            => 80,
            'suhu_tubuh'      => 36.5,
            'laju_pernapasan' => 18,
        ]);

        $this->then('Sistem menampilkan pesan validasi untuk tekanan darah dan SpO2');
        $response->assertSessionHasErrors([
            'tekanan_darah'    => 'Format tekanan darah harus berupa sistol/diastol (contoh: 120/80).',
            'saturasi_oksigen' => 'Saturasi oksigen (SpO2) wajib diisi.',
        ]);

        $this->and('Tidak ada pemeriksaan awal tersimpan dan antrean tetap "Menunggu TTV"');
        $kunjunganIds = Kunjungan::where('id_antrean', $antrean->id_antrean)->pluck('id_kunjungan');
        $this->assertSame(0, PemeriksaanAwal::whereIn('id_kunjungan', $kunjunganIds)->count());
        $this->assertSame('Menunggu TTV', $antrean->fresh()->status);
    }
}
