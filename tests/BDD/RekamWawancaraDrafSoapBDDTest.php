<?php

namespace Tests\BDD;

use App\Contracts\SoapGenerationService;
use App\Models\DrafSoap;
use App\Models\Kunjungan;
use App\Models\Pengguna;
use App\Models\Wawancara;
use RuntimeException;

/**
 * BDD Test Suite: Fitur 11 - Rekam Wawancara Klinis dan Draf SOAP Otomatis
 * Mengimplementasikan pengujian berbasis perilaku sesuai features/11_rekam_wawancara_dan_draf_soap_ai.feature
 */
class RekamWawancaraDrafSoapBDDTest extends BDDTestCase
{
    protected Pengguna $dokter;
    protected Kunjungan $kunjungan;

    private const TRANSKRIP = "Dokter: Apa keluhannya?\nPasien: Batuk berdahak sudah 3 hari, dahaknya kuning.";

    protected function setUp(): void
    {
        parent::setUp();

        // Background: dokter login dan sudah memulai sesi wawancara untuk pasien yang TTV-nya tercatat.
        $this->dokter = $this->createDokter();
        $this->kunjungan = $this->createKunjunganKlinis($this->dokter, 'Pasien Wawancara BDD');
        $this->actingAs($this->dokter)
            ->post(route('dokter.interview.start', $this->kunjungan))
            ->assertSessionHas('status', 'Wawancara dimulai. Rekam audio untuk membuat transkrip.');
    }

    private function prosesRekaman(string $transkrip)
    {
        return $this->actingAs($this->dokter)->postJson(route('dokter.interview.process', $this->kunjungan), [
            'realtime_transcript'  => $transkrip,
            'accumulated_duration' => 42,
        ]);
    }

    /**
     * Skenario: Rekaman diproses menjadi transkrip dan draf SOAP
     * @scenario Process Recording Into a SOAP Draft
     */
    public function test_skenario_rekaman_diproses_menjadi_draf_soap(): void
    {
        $this->given('Transkrip langsung berisi percakapan tentang batuk berdahak 3 hari');

        $this->when('Dokter menekan "Hentikan" lalu "Proses Rekaman"');
        $response = $this->prosesRekaman(self::TRANSKRIP);

        $this->then('Transkrip tersimpan');
        $wawancara = Wawancara::where('id_kunjungan', $this->kunjungan->id_kunjungan)->firstOrFail();
        $this->assertSame(self::TRANSKRIP, $wawancara->transkrip);
        $this->assertSame('Wawancara Selesai', $wawancara->status);

        $this->and('Sistem menampilkan pesan "Draf SOAP berhasil dibuat. Silakan tinjau hasilnya sebelum melanjutkan."');
        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'message' => 'Draf SOAP berhasil dibuat. Silakan tinjau hasilnya sebelum melanjutkan.',
        ]);

        $this->and('Bagian Subjective, Objective, Assessment, dan Plan terisi');
        $draf = DrafSoap::where('id_kunjungan', $this->kunjungan->id_kunjungan)->firstOrFail();
        $this->assertStringContainsString('Batuk berdahak sudah 3 hari', $draf->subjective_text);
        $this->assertStringContainsString('120/80', $draf->objective_text);
        $this->assertNotSame('', trim((string) $draf->assessment_text));
        $this->assertNotSame('', trim((string) $draf->plan_text));
        $this->assertSame('completed', $draf->generation_status);
    }

    /**
     * Skenario: Proses rekaman ditolak bila transkrip kosong
     * @scenario Process Recording With Empty Transcript
     */
    public function test_skenario_proses_rekaman_dengan_transkrip_kosong(): void
    {
        $this->given('Transkrip langsung masih kosong');

        $this->when('Dokter menekan "Proses Rekaman"');
        $response = $this->prosesRekaman('');

        $this->then('Sistem menampilkan pesan "Transkrip wawancara belum tersedia. Silakan lakukan rekaman terlebih dahulu."');
        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Transkrip wawancara belum tersedia. Silakan lakukan rekaman terlebih dahulu.');

        $this->and('Belum ada draf SOAP yang dibuat');
        $this->assertDatabaseMissing('draf_soap', ['id_kunjungan' => $this->kunjungan->id_kunjungan]);
    }

    /**
     * Skenario: Layanan AI gagal; dokter mendapat pesan galat, transkrip tetap tersimpan, draf lama tidak tertimpa
     * @scenario AI Service Fails
     */
    public function test_skenario_layanan_ai_gagal(): void
    {
        $this->given('Sudah ada draf SOAP sebelumnya untuk kunjungan ini');
        $this->createDrafSoap($this->kunjungan, [
            'assessment_text' => 'Draf lama: faringitis akut.',
            'plan_text'       => 'Draf lama: istirahat cukup.',
        ]);

        $this->and('Layanan OpenRouter sedang tidak tersedia');
        $this->app->instance(SoapGenerationService::class, new class implements SoapGenerationService {
            public function generate(Kunjungan $kunjungan, string $transcript): array
            {
                throw new RuntimeException('OpenRouter tidak dapat dihubungi (HTTP 503).');
            }
        });

        $this->when('Dokter menekan "Proses Rekaman"');
        $response = $this->prosesRekaman(self::TRANSKRIP);

        $this->then('Transkrip tetap tersimpan');
        $this->assertSame(
            self::TRANSKRIP,
            Wawancara::where('id_kunjungan', $this->kunjungan->id_kunjungan)->value('transkrip')
        );

        $this->and('Draf SOAP sebelumnya tidak tertimpa');
        $draf = DrafSoap::where('id_kunjungan', $this->kunjungan->id_kunjungan)->firstOrFail();
        $this->assertSame('Draf lama: faringitis akut.', $draf->assessment_text);
        $this->assertSame('Draf lama: istirahat cukup.', $draf->plan_text);

        $this->and('Sistem menampilkan pesan yang diawali "Gagal menyusun Draf SOAP dengan AI:"');
        $this->assertStringStartsWith(
            'Gagal menyusun Draf SOAP dengan AI:',
            (string) $response->json('message'),
            'Respons "Proses Rekaman" saat AI gagal: HTTP ' . $response->status() . ', pesan "' . $response->json('message') . '"'
        );
    }

    /**
     * Skenario: Dokter mengoreksi pembicara segmen lalu memverifikasi transkrip
     * @scenario Correct and Verify the Transcript
     */
    public function test_skenario_koreksi_dan_verifikasi_transkrip(): void
    {
        $this->given('Transkrip menunggu ditinjau');
        $wawancara = Wawancara::where('id_kunjungan', $this->kunjungan->id_kunjungan)->firstOrFail();
        $segmen = [
            ['id' => 'seg-1', 'startTime' => 0, 'endTime' => 2.5, 'text' => 'Apa keluhannya hari ini?', 'speakerRole' => 'unknown', 'reviewStatus' => 'ambiguous'],
            ['id' => 'seg-2', 'startTime' => 2.6, 'endTime' => 6.0, 'text' => 'Batuk berdahak sudah 3 hari.', 'speakerRole' => 'patient', 'reviewStatus' => 'confirmed'],
        ];
        $wawancara->update(['transkrip' => "Apa keluhannya hari ini?\nBatuk berdahak sudah 3 hari.", 'transcript_segments' => $segmen]);

        $this->when('Dokter mengubah pembicara segmen pertama menjadi "Dokter" dan menekan "Simpan Koreksi"');
        $segmen[0]['speakerRole'] = 'doctor';
        $segmen[0]['reviewStatus'] = 'edited';
        $simpan = $this->actingAs($this->dokter)->putJson(route('dokter.interview.transcript.update', $this->kunjungan), [
            'segments'   => $segmen,
            'speakerMap' => ['seg-1' => 'doctor', 'seg-2' => 'patient'],
        ]);
        $simpan->assertOk()->assertJson(['status' => 'saved']);
        $this->assertSame('doctor', $wawancara->fresh()->transcript_segments[0]['speakerRole']);

        $this->and('Dokter menekan "Verifikasi Transkripsi"');
        $verifikasi = $this->actingAs($this->dokter)->postJson(route('dokter.interview.transcript.verify', $this->kunjungan), [
            'segments' => $segmen,
        ]);

        $this->then('Sistem menampilkan pesan "Transkripsi berhasil diverifikasi. Draf SOAP telah otomatis disusun."');
        $verifikasi->assertOk();
        $verifikasi->assertJson([
            'success' => true,
            'message' => 'Transkripsi berhasil diverifikasi. Draf SOAP telah otomatis disusun.',
        ]);
        $this->assertSame($this->dokter->id_pengguna, (int) $wawancara->fresh()->transcript_verified_by);
        $this->assertDatabaseHas('draf_soap', ['id_kunjungan' => $this->kunjungan->id_kunjungan]);
    }
}
