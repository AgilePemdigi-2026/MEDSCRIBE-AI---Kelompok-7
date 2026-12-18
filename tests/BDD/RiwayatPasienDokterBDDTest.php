<?php

namespace Tests\BDD;

use App\Models\Finalisasi;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\Pengguna;

/**
 * BDD Test Suite: Fitur 14 - Riwayat Pasien untuk Dokter
 * Mengimplementasikan pengujian berbasis perilaku sesuai features/14_riwayat_pasien_dokter.feature
 */
class RiwayatPasienDokterBDDTest extends BDDTestCase
{
    protected Pengguna $dokter;

    protected function setUp(): void
    {
        parent::setUp();

        // Background: dokter RSUA sedang login.
        $this->dokter = $this->createDokter(['hospital' => $this->getDefaultHospital()]);
    }

    private function pasien(string $nama, $hospital): Pasien
    {
        return Pasien::create([
            'hospital_id'    => $hospital->id,
            'no_rekam_medis' => 'RIW-' . uniqid(),
            'nama_pasien'    => $nama,
            'jenis_kelamin'  => 'Laki-laki',
        ]);
    }

    /**
     * Skenario: Dokter mencari pasien di Daftar Pasien
     * @scenario Search Patient in the Patient List
     */
    public function test_skenario_dokter_mencari_pasien(): void
    {
        $this->given('"Ahmad Fauzi BDD" dan "Budi Hartono BDD" pasien RSUA, "Ahmad Sutrisno BDD" pasien RSUD Dr. Soetomo');
        $this->pasien('Ahmad Fauzi BDD', $this->getDefaultHospital());
        $this->pasien('Ahmad Sutrisno BDD', $this->getSecondaryHospital());
        $this->pasien('Budi Hartono BDD', $this->getDefaultHospital());

        $this->when('Dokter membuka "Daftar Pasien" dan mencari "Ahmad"');
        $response = $this->actingAs($this->dokter)->get(route('dokter.pasien.index', ['cari' => 'Ahmad']));

        $this->then('Dokter melihat "Ahmad Fauzi BDD"');
        $response->assertOk();
        $response->assertSee('Ahmad Fauzi BDD');

        $this->and('Dokter tidak melihat "Ahmad Sutrisno BDD" (RS lain)');
        $response->assertDontSee('Ahmad Sutrisno BDD');

        $this->and('Dokter tidak melihat "Budi Hartono BDD" (tidak cocok dengan kata kunci)');
        $response->assertDontSee('Budi Hartono BDD');
    }

    /**
     * Skenario: Dokter membaca rekam medis final yang diperiksa dokter lain di RS yang sama
     * @scenario Read Another Doctor's Finalized Record
     */
    public function test_skenario_dokter_membaca_rekam_medis_final_dokter_lain(): void
    {
        $this->given('Kunjungan final pasien RSUA yang diperiksa dokter lain di RS yang sama');
        $dokterLain = $this->createDokter(['nama_lengkap' => 'dr. Pemeriksa Lain BDD', 'hospital' => $this->getDefaultHospital()]);
        $kunjungan = $this->createKunjunganKlinis($dokterLain, 'Pasien Riwayat Final BDD');
        $this->createWawancaraDitinjau($kunjungan);
        $this->createDrafSoap($kunjungan, ['assessment_text' => 'Demam tifoid dalam observasi.', 'kode_icd10' => 'A01.0']);
        Finalisasi::create([
            'id_kunjungan' => $kunjungan->id_kunjungan,
            'id_dokter'    => $dokterLain->id_pengguna,
            'status'       => 'Final',
            'FINAL'        => true,
            'finalized_at' => now(),
            'finalized_by' => $dokterLain->id_pengguna,
            'sip_dokter'   => $dokterLain->nomor_sip,
        ]);
        $kunjungan->update(['status' => Kunjungan::STATUS_FINALISASI]);

        $this->when('Dokter membuka kunjungan tersebut dari riwayat pasien');
        $riwayat = $this->actingAs($this->dokter)->get(route('dokter.pasien.show', $kunjungan->id_pasien));
        $tautan = route('dokter.soap.preview', ['kunjungan' => $kunjungan->id_kunjungan, 'kembali' => 'pasien']);
        $riwayat->assertOk()->assertSee($tautan, false);
        $response = $this->actingAs($this->dokter)->get($tautan);

        $this->then('Dokter melihat rekam medis dalam mode baca-saja');
        $response->assertOk();
        $response->assertSee('Demam tifoid dalam observasi.');
        $response->assertSee('Kembali ke riwayat pasien');
        $response->assertDontSee('Simpan Koreksi');

        $this->and('Kunjungan tetap milik dokter pemeriksanya');
        $this->assertSame($dokterLain->id_pengguna, (int) $kunjungan->fresh()->id_dokter);
    }

    /**
     * Skenario: Dokter ditolak membuka kunjungan belum final milik dokter lain
     * @scenario Blocked From Another Doctor's Unfinished Visit
     */
    public function test_skenario_dokter_ditolak_membuka_kunjungan_belum_final_dokter_lain(): void
    {
        $this->given('Kunjungan belum final yang ditugaskan ke dokter lain');
        $dokterLain = $this->createDokter(['hospital' => $this->getDefaultHospital()]);
        $kunjungan = $this->createKunjunganKlinis($dokterLain, 'Pasien Berjalan BDD');

        $this->when('Dokter membuka kunjungan tersebut');
        $response = $this->actingAs($this->dokter)->get(route('dokter.rekam-medis', ['id_antrean' => $kunjungan->id_antrean]));

        $this->then('Sistem merespons 403 Forbidden dengan pesan "Kunjungan ini ditugaskan kepada dokter lain."');
        $response->assertForbidden();
        $response->assertSee('Kunjungan ini ditugaskan kepada dokter lain.');
        $this->assertSame($dokterLain->id_pengguna, (int) $kunjungan->fresh()->id_dokter);
    }

    /**
     * Skenario: Dokter ditolak membuka riwayat pasien RS lain
     * @scenario Blocked From a Patient of Another Hospital
     */
    public function test_skenario_dokter_ditolak_membuka_pasien_rs_lain(): void
    {
        $pasienLain = $this->pasien('Pasien RSUD BDD', $this->getSecondaryHospital());

        $this->when('Dokter membuka riwayat pasien dari "RSUD Dr. Soetomo"');
        $response = $this->actingAs($this->dokter)->get(route('dokter.pasien.show', $pasienLain->id_pasien));

        $this->then('Sistem merespons 403 Forbidden');
        $response->assertForbidden();
        $response->assertSee('Akses ditolak: Anda tidak memiliki wewenang untuk melihat data pasien dari rumah sakit lain.');
    }

    /**
     * Skenario: Perawat tidak dapat membuka daftar pasien dokter
     * @scenario Nurse Cannot Open the Doctor Patient List
     */
    public function test_skenario_perawat_tidak_dapat_membuka_daftar_pasien_dokter(): void
    {
        $this->given('Perawat RSUA login, dan ada pasien RSUA dengan draf SOAP');
        $perawat = $this->createPerawat(['hospital' => $this->getDefaultHospital()]);
        $kunjungan = $this->createKunjunganKlinis($this->dokter, 'Pasien Rahasia SOAP BDD', $perawat);
        $this->createDrafSoap($kunjungan, ['assessment_text' => 'Isi SOAP rahasia BDD.']);

        $this->when('Perawat membuka "/dokter/pasien"');
        $response = $this->actingAs($perawat)->get('/dokter/pasien');

        $this->then('Perawat dialihkan ke "/perawat/dashboard"');
        $response->assertRedirect(route('perawat.dashboard'));

        $this->and('Perawat tidak melihat isi SOAP apa pun');
        $this->actingAs($perawat)->get(route('dokter.pasien.show', $kunjungan->id_pasien))
            ->assertRedirect(route('perawat.dashboard'));
        $this->actingAs($perawat)->get(route('perawat.dashboard'))
            ->assertOk()
            ->assertDontSee('Isi SOAP rahasia BDD.');
    }
}
