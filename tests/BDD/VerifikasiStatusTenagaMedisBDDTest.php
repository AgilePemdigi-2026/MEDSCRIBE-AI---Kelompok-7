<?php

namespace Tests\BDD;

use App\Models\Pengguna;

/**
 * BDD Test Suite: Fitur 08 - Verifikasi dan Kelola Status Tenaga Medis oleh Admin RS
 * Mengimplementasikan pengujian berbasis perilaku sesuai features/08_verifikasi_dan_status_tenaga_medis.feature
 */
class VerifikasiStatusTenagaMedisBDDTest extends BDDTestCase
{
    protected Pengguna $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // Background: admin RSUA sedang login.
        $this->admin = $this->createAdmin($this->getDefaultHospital());
    }

    /**
     * Skenario: Admin menyetujui pendaftaran dokter yang menunggu verifikasi
     * @scenario Approve a Pending Registration
     */
    public function test_skenario_admin_menyetujui_pendaftaran(): void
    {
        $this->given('Dokter "dr. Uji Coba, Sp.PD" terdaftar di RSUA dengan status "pending"');
        $dokter = $this->createDokter(['nama_lengkap' => 'dr. Uji Coba, Sp.PD', 'approval_status' => 'pending']);

        $this->when('Admin membuka halaman "Verifikasi Pendaftaran" lalu menekan "Setujui"');
        $this->actingAs($this->admin)->get(route('admin.pending'))->assertOk()->assertSee('dr. Uji Coba, Sp.PD');
        $response = $this->actingAs($this->admin)
            ->from(route('admin.pending'))
            ->patch(route('admin.staff.approve', $dokter));

        $this->then('Sistem menampilkan pesan persetujuan');
        $response->assertRedirect(route('admin.pending'));
        $response->assertSessionHas('status', 'Selamat! Akun dr. Uji Coba, Sp.PD (dokter) berhasil diverifikasi dan disetujui.');

        $this->and('Status akun menjadi "active"');
        $this->assertSame('active', $dokter->fresh()->approval_status);

        $this->and('Log audit "approve_staff" tercatat');
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id'       => $this->admin->id_pengguna,
            'target_user_id' => $dokter->id_pengguna,
            'action'         => 'approve_staff',
            'status_after'   => 'active',
        ]);
    }

    /**
     * Skenario: Admin menolak pendaftaran dengan alasan, dan alasan tampil saat pendaftar login
     * @scenario Reject a Registration With a Reason
     */
    public function test_skenario_admin_menolak_pendaftaran_dengan_alasan(): void
    {
        $this->given('Perawat "Ners Uji" terdaftar di RSUA dengan status "pending"');
        $email = 'ners.uji.' . uniqid() . '@medscribe.id';
        $perawat = $this->createPerawat(['nama_lengkap' => 'Ners Uji', 'email' => $email, 'approval_status' => 'pending']);

        $this->when('Admin menekan "Tolak" dan mengisi alasan "Nomor SIPP tidak dapat diverifikasi"');
        $response = $this->actingAs($this->admin)
            ->from(route('admin.pending'))
            ->patch(route('admin.staff.reject', $perawat), ['reason' => 'Nomor SIPP tidak dapat diverifikasi']);

        $this->then('Sistem menampilkan pesan penolakan');
        $response->assertSessionHas('status', 'Permohonan pendaftaran Ners Uji telah ditolak dengan alasan yang tercatat.');
        $this->assertSame('rejected', $perawat->fresh()->approval_status);

        $this->and('Saat "Ners Uji" login, halaman penolakan menampilkan alasannya');
        $this->post('/logout');
        $this->post('/login', ['email' => $email, 'password' => 'password123'])->assertRedirect(route('auth.rejected'));
        $this->get(route('auth.rejected'))->assertOk()->assertSee('Nomor SIPP tidak dapat diverifikasi');
    }

    /**
     * Skenario: Penolakan tanpa alasan ditolak sistem
     * @scenario Failed Rejection Without a Reason
     */
    public function test_skenario_penolakan_tanpa_alasan_gagal(): void
    {
        $this->given('Perawat "Ners Uji" terdaftar di RSUA dengan status "pending"');
        $perawat = $this->createPerawat(['nama_lengkap' => 'Ners Uji', 'approval_status' => 'pending']);

        $this->when('Admin menekan "Tolak" dengan alasan kosong');
        $response = $this->actingAs($this->admin)
            ->from(route('admin.pending'))
            ->patch(route('admin.staff.reject', $perawat), ['reason' => '']);

        $this->then('Sistem menampilkan pesan "Alasan penolakan pendaftaran wajib diisi."');
        $response->assertSessionHasErrors(['reason' => 'Alasan penolakan pendaftaran wajib diisi.']);

        $this->and('Status akun tetap "pending"');
        $this->assertSame('pending', $perawat->fresh()->approval_status);
    }

    /**
     * Skenario: Admin menonaktifkan lalu mengaktifkan kembali dokter
     * @scenario Deactivate and Reactivate a Medical Staff
     */
    public function test_skenario_admin_menonaktifkan_dan_mengaktifkan_kembali(): void
    {
        $this->given('Dokter aktif "dr. Rina Anggraini, Sp.PD" di RSUA');
        $dokter = $this->createDokter(['nama_lengkap' => 'dr. Rina Anggraini, Sp.PD', 'approval_status' => 'active']);

        $this->when('Admin menekan "Nonaktifkan" dengan alasan "Cuti panjang"');
        $nonaktif = $this->actingAs($this->admin)
            ->from(route('admin.doctors'))
            ->patch(route('admin.staff.deactivate', $dokter), ['reason' => 'Cuti panjang']);

        $this->then('Sistem menampilkan pesan akun dinonaktifkan dan statusnya "inactive"');
        $nonaktif->assertSessionHas('status', 'Akun tenaga medis dr. Rina Anggraini, Sp.PD berhasil dinonaktifkan.');
        $this->assertSame('inactive', $dokter->fresh()->approval_status);

        $this->when('Admin menekan "Aktifkan" untuk dokter tersebut');
        $aktif = $this->actingAs($this->admin)
            ->from(route('admin.inactive'))
            ->patch(route('admin.staff.reactivate', $dokter));

        $this->then('Sistem menampilkan pesan akun diaktifkan kembali dan statusnya aktif');
        $aktif->assertSessionHas('status', 'Akun tenaga medis dr. Rina Anggraini, Sp.PD berhasil diaktifkan kembali.');
        $this->assertTrue($dokter->fresh()->isActive());
    }

    /**
     * Skenario: Admin tidak dapat mengelola staf rumah sakit lain
     * @scenario Admin Cannot Manage Staff From Another Hospital
     */
    public function test_skenario_admin_tidak_dapat_mengelola_staf_rs_lain(): void
    {
        $this->given('Dokter pending terdaftar di "RSUD Dr. Soetomo"');
        $dokterLain = $this->createDokter(['hospital' => $this->getSecondaryHospital(), 'approval_status' => 'pending']);

        $this->when('Admin RSUA mencoba menyetujui dokter tersebut');
        $response = $this->actingAs($this->admin)->patch(route('admin.staff.approve', $dokterLain));

        $this->then('Sistem merespons 403 Forbidden dan status dokter tidak berubah');
        $response->assertForbidden();
        $this->assertSame('pending', $dokterLain->fresh()->approval_status);
    }

    /**
     * Skenario: Penonaktifan tanpa alasan ditolak sistem
     * @scenario Failed Deactivation Without a Reason
     */
    public function test_skenario_penonaktifan_tanpa_alasan_gagal(): void
    {
        $this->given('Perawat aktif "Ners Aktif" di RSUA');
        $perawat = $this->createPerawat(['nama_lengkap' => 'Ners Aktif', 'approval_status' => 'active']);

        $this->when('Admin menekan "Nonaktifkan" dengan alasan kosong');
        $response = $this->actingAs($this->admin)
            ->from(route('admin.nurses'))
            ->patch(route('admin.staff.deactivate', $perawat), ['reason' => '']);

        $this->then('Sistem menampilkan pesan "Alasan penonaktifan wajib diisi."');
        $response->assertSessionHasErrors(['reason' => 'Alasan penonaktifan wajib diisi.']);

        $this->and('Status akun tetap aktif');
        $this->assertTrue($perawat->fresh()->isActive());
    }
}
