<?php

namespace Tests\BDD;

use App\Models\Hospital;
use App\Models\MutasiTenagaMedis;
use App\Models\Pengguna;

/**
 * BDD Test Suite: Fitur 09 - Profil RS dan Mutasi Tenaga Medis
 * Mengimplementasikan pengujian berbasis perilaku sesuai features/09_profil_rs_dan_mutasi_tenaga_medis.feature
 */
class ProfilRsMutasiBDDTest extends BDDTestCase
{
    protected Hospital $rsua;
    protected Hospital $soetomo;
    protected Pengguna $adminRsua;
    protected Pengguna $adminSoetomo;

    protected function setUp(): void
    {
        parent::setUp();

        // Background: admin RSUA sedang login. Admin RSUD Dr. Soetomo disiapkan untuk skenario mutasi.
        $this->rsua = $this->getDefaultHospital();
        $this->soetomo = $this->getSecondaryHospital();
        $this->adminRsua = $this->createAdmin($this->rsua);
        $this->adminSoetomo = $this->createAdmin($this->soetomo);
    }

    /** Data profil RS yang sedang tersimpan, dipakai sebagai isi awal formulir. */
    private function formProfilRs(array $ubah = []): array
    {
        return array_merge([
            'address'  => $this->rsua->address,
            'city'     => $this->rsua->city ?: 'Kota Surabaya',
            'province' => $this->rsua->province ?: 'Jawa Timur',
            'telepon'  => $this->rsua->telepon,
            'email'    => $this->rsua->email,
        ], $ubah);
    }

    /** Dokter aktif RSUA yang akan dimutasi. */
    private function dokterRina(): Pengguna
    {
        return $this->createDokter([
            'nama_lengkap' => 'dr. Rina Anggraini, Sp.PD',
            'nomor_sip'    => '503/7788/SIP-D/2026',
            'hospital'     => $this->rsua,
        ]);
    }

    /** Admin RSUA mengajukan pelepasan dokter ke RSUD Dr. Soetomo. */
    private function ajukanLepas(Pengguna $dokter, string $alasan = 'Penugasan baru')
    {
        return $this->actingAs($this->adminRsua)->post(route('admin.mutasi.lepas', $dokter), [
            'hospital_tujuan_id' => $this->soetomo->id,
            'alasan'             => $alasan,
        ]);
    }

    /**
     * Skenario: Admin memperbarui telepon dan email profil RS
     * @scenario Update Hospital Profile
     */
    public function test_skenario_admin_memperbarui_profil_rs(): void
    {
        $this->given('Admin RSUA membuka halaman "Profil RS"');
        $this->actingAs($this->adminRsua)->get(route('admin.hospital.info'))->assertOk();

        $this->when('Admin mengisi Telepon "(031) 5916290" dan Email "info@rsua.ac.id" lalu menyimpan');
        $response = $this->actingAs($this->adminRsua)->put(route('admin.hospital.update'), $this->formProfilRs([
            'telepon' => '(031) 5916290',
            'email'   => 'info@rsua.ac.id',
        ]));

        $this->then('Sistem menampilkan pesan "Data fasilitas berhasil diperbarui."');
        $response->assertRedirect(route('admin.hospital.info'));
        $response->assertSessionHas('status', 'Data fasilitas berhasil diperbarui.');

        $this->and('Telepon dan email RS tersimpan');
        $this->rsua->refresh();
        $this->assertSame('(031) 5916290', $this->rsua->telepon);
        $this->assertSame('info@rsua.ac.id', $this->rsua->email);
    }

    /**
     * Skenario: Profil RS gagal disimpan bila kota dikosongkan
     * @scenario Failed Update Without City
     */
    public function test_skenario_profil_rs_gagal_tanpa_kota(): void
    {
        $this->given('Admin RSUA membuka halaman "Profil RS"');
        $kotaAwal = $this->rsua->city;

        $this->when('Admin mengosongkan "Kota/kabupaten" lalu menyimpan');
        $response = $this->actingAs($this->adminRsua)
            ->from(route('admin.hospital.info'))
            ->put(route('admin.hospital.update'), $this->formProfilRs(['city' => '']));

        $this->then('Sistem menampilkan pesan "Kota/kabupaten wajib diisi."');
        $response->assertSessionHasErrors(['city' => 'Kota/kabupaten wajib diisi.']);

        $this->and('Kota RS tidak berubah');
        $this->assertSame($kotaAwal, $this->rsua->fresh()->city);
    }

    /**
     * Skenario: Admin RS asal mengajukan pelepasan dokter ke RS lain
     * @scenario Release a Staff to Another Hospital
     */
    public function test_skenario_admin_melepas_staf_ke_rs_lain(): void
    {
        $this->given('Dokter aktif "dr. Rina Anggraini, Sp.PD" di RSUA');
        $dokter = $this->dokterRina();

        $this->when('Admin memilih mutasi ke "RSUD Dr. Soetomo" dengan alasan "Penugasan baru" dan menekan "Lepas"');
        $response = $this->ajukanLepas($dokter);

        $this->then('Sistem menampilkan pesan permintaan mutasi terkirim');
        $response->assertRedirect(route('admin.mutasi', ['tab' => 'diajukan']));
        $response->assertSessionHas('status', 'Permintaan mutasi dr. Rina Anggraini, Sp.PD ke RSUD Dr. Soetomo terkirim. Menunggu persetujuan admin rumah sakit tujuan.');

        $this->and('Mutasi tercatat menunggu persetujuan dan dokter masih bertugas di RSUA');
        $this->assertDatabaseHas('mutasi_tenaga_medis', [
            'id_pengguna'        => $dokter->id_pengguna,
            'hospital_asal_id'   => $this->rsua->id,
            'hospital_tujuan_id' => $this->soetomo->id,
            'status'             => MutasiTenagaMedis::MENUNGGU,
        ]);
        $this->assertSame($this->rsua->id, (int) $dokter->fresh()->hospital_id);
    }

    /**
     * Skenario: Admin RS tujuan menyetujui mutasi; No. SIP dikosongkan dan disimpan di riwayat izin
     * @scenario Destination Admin Approves the Transfer
     */
    public function test_skenario_admin_tujuan_menyetujui_mutasi(): void
    {
        $this->given('Mutasi "dr. Rina Anggraini, Sp.PD" dari RSUA ke "RSUD Dr. Soetomo" menunggu persetujuan');
        $dokter = $this->dokterRina();
        $this->ajukanLepas($dokter);
        $mutasi = MutasiTenagaMedis::where('id_pengguna', $dokter->id_pengguna)->firstOrFail();

        $this->when('Admin RSUD Dr. Soetomo login dan menekan "Setujui" pada permintaan masuk');
        $response = $this->actingAs($this->adminSoetomo)->post(route('admin.mutasi.setujui', $mutasi));

        $this->then('Sistem menampilkan pesan dokter kini bertugas di RSUD Dr. Soetomo');
        $response->assertSessionHas('status', 'dr. Rina Anggraini, Sp.PD kini bertugas di RSUD Dr. Soetomo.');
        $dokter->refresh();
        $this->assertSame($this->soetomo->id, (int) $dokter->hospital_id);

        $this->and('No. SIP dokter dikosongkan');
        $this->assertNull($dokter->nomor_sip);

        $this->and('No. SIP lama disimpan dalam riwayat izin praktik di RSUA');
        $this->assertDatabaseHas('izin_praktik', [
            'id_pengguna' => $dokter->id_pengguna,
            'hospital_id' => $this->rsua->id,
            'nomor_sip'   => '503/7788/SIP-D/2026',
        ]);
    }

    /**
     * Skenario: Meminta staf yang sudah bertugas di RS sendiri ditolak
     * @scenario Request a Staff That Is Already in My Hospital
     */
    public function test_skenario_meminta_staf_rs_sendiri_ditolak(): void
    {
        $this->given('Dokter yang sudah bertugas di RSUA');
        $dokter = $this->createDokter(['hospital' => $this->rsua]);

        $this->when('Admin RSUA meminta staf dengan email dokter tersebut');
        $response = $this->actingAs($this->adminRsua)
            ->from(route('admin.mutasi'))
            ->post(route('admin.mutasi.tarik'), ['email' => $dokter->email, 'alasan' => 'Kebutuhan poliklinik']);

        $this->then('Sistem menampilkan pesan "Tenaga medis ini sudah bertugas di rumah sakit Anda."');
        $response->assertSessionHas('warning', 'Tenaga medis ini sudah bertugas di rumah sakit Anda.');

        $this->and('Tidak ada permintaan mutasi yang dibuat');
        $this->assertDatabaseMissing('mutasi_tenaga_medis', ['id_pengguna' => $dokter->id_pengguna]);
    }

    /**
     * Skenario: Admin RS tujuan menolak mutasi; dokter tetap di RS asal dengan No. SIP yang sama
     * @scenario Destination Admin Rejects the Transfer
     */
    public function test_skenario_admin_tujuan_menolak_mutasi(): void
    {
        $this->given('Mutasi "dr. Rina Anggraini, Sp.PD" dari RSUA ke "RSUD Dr. Soetomo" menunggu persetujuan');
        $dokter = $this->dokterRina();
        $this->ajukanLepas($dokter);
        $mutasi = MutasiTenagaMedis::where('id_pengguna', $dokter->id_pengguna)->firstOrFail();

        $this->when('Admin RSUD Dr. Soetomo menekan "Tolak" dengan alasan "Formasi dokter penuh"');
        $response = $this->actingAs($this->adminSoetomo)->post(route('admin.mutasi.tolak', $mutasi), [
            'alasan_penolakan' => 'Formasi dokter penuh',
        ]);

        $this->then('Sistem menampilkan pesan "Permintaan mutasi dr. Rina Anggraini, Sp.PD ditolak."');
        $response->assertSessionHas('status', 'Permintaan mutasi dr. Rina Anggraini, Sp.PD ditolak.');

        $this->and('Status mutasi menjadi "Ditolak"');
        $mutasi->refresh();
        $this->assertSame(MutasiTenagaMedis::DITOLAK, $mutasi->status);
        $this->assertSame('Formasi dokter penuh', $mutasi->alasan_penolakan);

        $this->and('Dokter tetap bertugas di RSUA dengan No. SIP yang sama');
        $dokter->refresh();
        $this->assertSame($this->rsua->id, (int) $dokter->hospital_id);
        $this->assertSame('503/7788/SIP-D/2026', $dokter->nomor_sip);
    }

    /**
     * Skenario: Admin meminta staf dari RS lain lewat email
     * @scenario Request a Staff From Another Hospital
     */
    public function test_skenario_admin_meminta_staf_dari_rs_lain(): void
    {
        $this->given('Perawat aktif "Ners Pindahan" bertugas di "RSUD Dr. Soetomo"');
        $perawat = $this->createPerawat(['nama_lengkap' => 'Ners Pindahan', 'hospital' => $this->soetomo]);

        $this->when('Admin RSUA meminta staf dengan email "Ners Pindahan" dan alasan "Kebutuhan poliklinik"');
        $response = $this->actingAs($this->adminRsua)->post(route('admin.mutasi.tarik'), [
            'email'  => $perawat->email,
            'alasan' => 'Kebutuhan poliklinik',
        ]);

        $this->then('Sistem menampilkan pesan permintaan terkirim ke admin RSUD Dr. Soetomo');
        $response->assertSessionHas('status', 'Permintaan untuk Ners Pindahan terkirim. Menunggu persetujuan admin RSUD Dr. Soetomo.');

        $this->and('Mutasi dari RSUD Dr. Soetomo ke RSUA tercatat menunggu persetujuan');
        $this->assertDatabaseHas('mutasi_tenaga_medis', [
            'id_pengguna'        => $perawat->id_pengguna,
            'hospital_asal_id'   => $this->soetomo->id,
            'hospital_tujuan_id' => $this->rsua->id,
            'arah'               => MutasiTenagaMedis::TARIK,
            'status'             => MutasiTenagaMedis::MENUNGGU,
        ]);
        $this->assertSame($this->soetomo->id, (int) $perawat->fresh()->hospital_id);
    }
}
