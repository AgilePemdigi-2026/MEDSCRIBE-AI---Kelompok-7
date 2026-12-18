<?php

namespace Tests\BDD;

use App\Models\EmailOtp;
use App\Models\Pengguna;
use Illuminate\Support\Facades\Hash;

/**
 * BDD Test Suite: Fitur 03 - Lupa Kata Sandi dan Reset Password via OTP
 * Mengimplementasikan pengujian berbasis perilaku sesuai features/03_lupa_dan_reset_password.feature
 */
class LupaResetPasswordBDDTest extends BDDTestCase
{
    /**
     * Skenario: Permintaan reset password mengirimkan OTP ke email terdaftar
     * @scenario Request Password Reset Success
     */
    public function test_skenario_permintaan_reset_password_mengirim_otp(): void
    {
        $this->given('Akun pengguna dokter terdaftar di sistem');
        $dokter = $this->createDokter();

        $this->when('Pengguna mengirimkan permintaan forgot-password untuk emailnya');
        $response = $this->post(route('password.email'), [
            'email' => $dokter->email,
        ]);

        $this->then('Sistem menyimpan kode OTP tujuan password reset di database');
        $this->assertDatabaseHas('email_otps', [
            'user_id' => $dokter->id_pengguna,
            'purpose' => EmailOtp::PURPOSE_PASSWORD_RESET,
        ]);

        $this->and('Pengguna diarahkan ke halaman input verifikasi OTP');
        $response->assertRedirect(route('password.otp.show', ['email' => $dokter->email]));
        $response->assertSessionHas('status', 'Jika alamat email terdaftar di sistem, kode verifikasi 6 digit telah dikirimkan.');
    }

    /**
     * Skenario: Permintaan reset password dengan email yang tidak terdaftar
     * @scenario Request Password Reset With Unregistered Email
     */
    public function test_skenario_permintaan_reset_password_email_tidak_terdaftar(): void
    {
        $this->given('Email fiktif yang tidak pernah terdaftar');
        $fakeEmail = 'unknown.' . uniqid() . '@medscribe.id';

        $this->when('Pengguna mengirimkan form lupa password dengan email tersebut');
        $response = $this->post(route('password.email'), [
            'email' => $fakeEmail,
        ]);

        $this->then('Sistem merespons secara aman (anti user-enumeration) mengarahkan ke halaman OTP');
        $response->assertRedirect(route('password.otp.show', ['email' => $fakeEmail]));
        $response->assertSessionHas('status', 'Jika alamat email terdaftar di sistem, kode verifikasi 6 digit telah dikirimkan.');

        $this->and('Tidak ada OTP yang dibuat untuk email fiktif tersebut');
        $this->assertDatabaseMissing('email_otps', [
            'email' => $fakeEmail,
        ]);
    }

    /**
     * Skenario: Verifikasi kode OTP reset password berhasil dan memberikan token sesi
     * @scenario Verify Password Reset OTP Success
     */
    public function test_skenario_verifikasi_otp_reset_password_berhasil(): void
    {
        $this->given('Pengguna terdaftar dengan kode OTP reset password aktif "789123"');
        $user = $this->createPerawat();
        $plainOtp = '789123';

        $otpRecord = EmailOtp::create([
            'user_id'      => $user->id_pengguna,
            'email'        => $user->email,
            'otp_hash'     => Hash::make($plainOtp),
            'purpose'      => EmailOtp::PURPOSE_PASSWORD_RESET,
            'expires_at'   => now()->addMinutes(10),
            'attempts'     => 0,
            'max_attempts' => 5,
        ]);

        $this->when('Pengguna memasukkan kode OTP "789123"');
        $response = $this->post(route('password.otp.verify'), [
            'email' => $user->email,
            'otp'   => $plainOtp,
        ]);

        $this->then('Kode OTP ditandai telah dikonsumsi (consumed_at terisi)');
        $otpRecord->refresh();
        $this->assertNotNull($otpRecord->consumed_at);

        $this->and('Pengguna diarahkan ke halaman /reset-password disertai parameter token');
        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertStringContainsString('/reset-password', $location);
        $this->assertStringContainsString('token=', $location);
        $response->assertSessionHas('status', 'Verifikasi berhasil. Silakan tentukan kata sandi baru Anda.');
    }

    /**
     * Skenario: Verifikasi kode OTP reset password gagal jika kode salah
     * @scenario Failed Verify Password Reset OTP (wrong code)
     */
    public function test_skenario_verifikasi_otp_reset_password_gagal_jika_salah(): void
    {
        $this->given('Pengguna dengan kode OTP reset "789123"');
        $user = $this->createDokter();

        EmailOtp::create([
            'user_id'      => $user->id_pengguna,
            'email'        => $user->email,
            'otp_hash'     => Hash::make('789123'),
            'purpose'      => EmailOtp::PURPOSE_PASSWORD_RESET,
            'expires_at'   => now()->addMinutes(10),
            'attempts'     => 0,
            'max_attempts' => 5,
        ]);

        $this->when('Pengguna memasukkan kode OTP yang keliru "000000"');
        $response = $this->post(route('password.otp.verify'), [
            'email' => $user->email,
            'otp'   => '000000',
        ]);

        $this->then('Sistem menolak verifikasi dengan error pada session');
        $response->assertSessionHasErrors(['otp' => 'Kode verifikasi tidak valid. Sisa percobaan: 4 kali.']);
    }

    /**
     * Skenario: Pengguna berhasil menyetel kata sandi baru dan dapat login kembali
     * @scenario Reset Password Success
     */
    public function test_skenario_pengguna_berhasil_set_kata_sandi_baru(): void
    {
        $this->given('Pengguna telah memverifikasi OTP dan mendapatkan token reset');
        $user = $this->createDokter();
        $plainOtp = '654321';

        EmailOtp::create([
            'user_id'      => $user->id_pengguna,
            'email'        => $user->email,
            'otp_hash'     => Hash::make($plainOtp),
            'purpose'      => EmailOtp::PURPOSE_PASSWORD_RESET,
            'expires_at'   => now()->addMinutes(10),
            'attempts'     => 0,
            'max_attempts' => 5,
        ]);

        $verifyResponse = $this->post(route('password.otp.verify'), [
            'email' => $user->email,
            'otp'   => $plainOtp,
        ]);

        $location = $verifyResponse->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $queryParams);
        $token = $queryParams['token'] ?? null;

        $this->when('Pengguna mengirim formulir update password baru "PasswordBaru#2026"');
        $newPassword = 'PasswordBaru#2026';
        $response = $this->post(route('password.update'), [
            'email'                 => $user->email,
            'token'                 => $token,
            'password'              => $newPassword,
            'password_confirmation' => $newPassword,
        ]);

        $this->then('Password pengguna di database terupdate dengan hash baru');
        $user->refresh();
        $this->assertTrue(Hash::check($newPassword, $user->password));

        $this->and('Pengguna diarahkan ke login dengan notifikasi sukses');
        $response->assertRedirect(route('login'));
        $response->assertSessionHas('status', 'Password berhasil diperbarui. Silakan login menggunakan password baru Anda.');

        $this->and('Pengguna berhasil login menggunakan kata sandi baru tersebut');
        $loginRes = $this->post('/login', [
            'email'    => $user->email,
            'password' => $newPassword,
        ]);
        $loginRes->assertRedirect('/dokter/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    /**
     * Skenario: Verifikasi OTP reset password ditolak jika kode sudah kedaluwarsa
     * @scenario Failed Verify Password Reset OTP (expired code)
     */
    public function test_skenario_verifikasi_otp_reset_password_gagal_jika_kedaluwarsa(): void
    {
        $this->given('Pengguna dengan kode OTP reset "789123" yang sudah kedaluwarsa');
        $user = $this->createDokter();
        $otpRecord = EmailOtp::create([
            'user_id'      => $user->id_pengguna,
            'email'        => $user->email,
            'otp_hash'     => Hash::make('789123'),
            'purpose'      => EmailOtp::PURPOSE_PASSWORD_RESET,
            'expires_at'   => now()->subMinutes(5),
            'attempts'     => 0,
            'max_attempts' => 5,
        ]);

        $this->when('Pengguna memasukkan kode OTP "789123"');
        $response = $this->post(route('password.otp.verify'), [
            'email' => $user->email,
            'otp'   => '789123',
        ]);

        $this->then('Sistem menolak verifikasi karena kode kedaluwarsa');
        $response->assertSessionHasErrors(['otp' => 'Kode verifikasi telah kedaluwarsa. Silakan minta kode verifikasi baru.']);

        $this->and('Kode OTP tidak ditandai telah dipakai');
        $this->assertNull($otpRecord->fresh()->consumed_at);
    }

    /**
     * Skenario: Reset password ditolak jika kata sandi baru kurang dari 8 karakter
     * @scenario Failed Reset Password (password too short)
     */
    public function test_skenario_reset_password_ditolak_jika_terlalu_pendek(): void
    {
        $this->given('Pengguna telah memverifikasi OTP dan mendapatkan token reset');
        $user = $this->createPerawat();
        EmailOtp::create([
            'user_id'      => $user->id_pengguna,
            'email'        => $user->email,
            'otp_hash'     => Hash::make('135790'),
            'purpose'      => EmailOtp::PURPOSE_PASSWORD_RESET,
            'expires_at'   => now()->addMinutes(10),
            'attempts'     => 0,
            'max_attempts' => 5,
        ]);
        $verify = $this->post(route('password.otp.verify'), ['email' => $user->email, 'otp' => '135790']);
        parse_str((string) parse_url($verify->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['token'] ?? null);

        $this->when('Pengguna mengirim kata sandi baru "abc123" (6 karakter)');
        $response = $this->post(route('password.update'), [
            'email'                 => $user->email,
            'token'                 => $query['token'],
            'password'              => 'abc123',
            'password_confirmation' => 'abc123',
        ]);

        $this->then('Sistem menampilkan error "Kata sandi minimal 8 karakter."');
        $response->assertSessionHasErrors(['password' => 'Kata sandi minimal 8 karakter.']);

        $this->and('Kata sandi lama tetap berlaku');
        $this->assertTrue(Hash::check('password123', $user->fresh()->password));
    }
}

