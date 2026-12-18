<?php

namespace Tests\BDD;

use App\Models\Pengguna;

/**
 * BDD Test Suite: Fitur 10 - Profil Tenaga Medis (No. SIP/SIPP)
 * Mengimplementasikan pengujian berbasis perilaku sesuai features/10_profil_tenaga_medis.feature
 */
class ProfilTenagaMedisBDDTest extends BDDTestCase
{
    /** Dokter aktif tanpa No. SIP beserta email login-nya. */
    private function dokterTanpaSip(): Pengguna
    {
        return $this->createDokter([
            'nama_lengkap' => 'dr. Profil Kosong, Sp.A',
            'email'        => 'dokter.tanpa.sip.' . uniqid() . '@medscribe.id',
            'nomor_sip'    => null,
        ]);
    }

    /**
     * Skenario: Dokter tanpa No. SIP diarahkan ke halaman profil setelah login
     * @scenario Doctor Without License Number Is Asked to Complete the Profile
     */
    public function test_skenario_dokter_tanpa_sip_diminta_melengkapi_profil(): void
    {
        $this->given('Dokter aktif tanpa No. SIP');
        $dokter = $this->dokterTanpaSip();

        $this->when('Dokter login');
        $response = $this->post('/login', ['email' => $dokter->email, 'password' => 'password123']);

        $this->then('Dokter diarahkan ke "/profil"');
        $response->assertRedirect('/profil');

        $this->and('Halaman menampilkan "Lengkapi profil Anda"');
        $this->get('/profil')->assertOk()->assertSee('Lengkapi profil Anda')->assertSee('Lewati dulu');
    }

    /**
     * Skenario: Dokter melewati pengisian profil
     * @scenario Skip Completing the Profile
     */
    public function test_skenario_dokter_melewati_pengisian_profil(): void
    {
        $this->given('Dokter tanpa No. SIP berada di halaman "/profil"');
        $dokter = $this->dokterTanpaSip();
        $this->actingAs($dokter)->get('/profil')->assertOk()->assertSee('Lengkapi profil Anda');

        $this->when('Dokter menekan "Lewati dulu"');
        $response = $this->actingAs($dokter)->post(route('profil.lewati'));

        $this->then('Dokter diarahkan ke dashboard dokter');
        $response->assertRedirect(route('dokter.dashboard'));
        $this->assertNull($dokter->fresh()->nomor_sip);
    }

    /**
     * Skenario: Dokter menyimpan No. SIP, lalu login berikutnya langsung ke dashboard
     * @scenario Save License Number
     */
    public function test_skenario_dokter_menyimpan_nomor_sip(): void
    {
        $this->given('Dokter tanpa No. SIP berada di halaman "/profil"');
        $dokter = $this->dokterTanpaSip();

        $this->when('Dokter mengisi No. SIP "503/1234/SIP-D/436.7.2/2026" dan menekan "Simpan dan lanjutkan"');
        $response = $this->actingAs($dokter)->put('/profil', [
            'nama_lengkap' => 'dr. Profil Kosong, Sp.A',
            'nomor_sip'    => '503/1234/SIP-D/436.7.2/2026',
            'lanjut'       => '1',
        ]);

        $this->then('Sistem menampilkan pesan "Profil berhasil disimpan."');
        $response->assertRedirect(route('dokter.dashboard'));
        $response->assertSessionHas('status', 'Profil berhasil disimpan.');
        $this->assertSame('503/1234/SIP-D/436.7.2/2026', $dokter->fresh()->nomor_sip);

        $this->and('Login berikutnya langsung menuju dashboard');
        $this->post('/logout');
        $this->post('/login', ['email' => $dokter->email, 'password' => 'password123'])
            ->assertRedirect(route('dokter.dashboard'));
    }

    /**
     * Skenario: No. SIP dengan karakter tidak valid ditolak
     * @scenario Failed Save With Invalid Characters
     */
    public function test_skenario_nomor_sip_karakter_tidak_valid_ditolak(): void
    {
        $this->given('Dokter tanpa No. SIP berada di halaman "/profil"');
        $dokter = $this->dokterTanpaSip();

        $this->when('Dokter mengisi No. SIP "SIP#123" dan menekan "Simpan dan lanjutkan"');
        $response = $this->actingAs($dokter)->from('/profil')->put('/profil', [
            'nama_lengkap' => 'dr. Profil Kosong, Sp.A',
            'nomor_sip'    => 'SIP#123',
            'lanjut'       => '1',
        ]);

        $this->then('Sistem menampilkan error bahwa nomor hanya boleh berisi huruf, angka, titik, garis miring, dan tanda hubung');
        $response->assertRedirect('/profil');
        $response->assertSessionHasErrors([
            'nomor_sip' => 'No. SIP hanya boleh berisi huruf, angka, titik, garis miring, dan tanda hubung.',
        ]);
        $this->assertNull($dokter->fresh()->nomor_sip);
    }
}
