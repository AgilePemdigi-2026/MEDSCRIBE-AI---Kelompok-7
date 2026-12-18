<?php

namespace Tests\BDD;

use App\Models\Finalisasi;
use App\Models\Kunjungan;
use App\Models\Pengguna;
use App\Models\TindakLanjut;

/**
 * BDD Test Suite: Fitur 13 - Finalisasi Rekam Medis dan Dokumen SOAP
 * Mengimplementasikan pengujian berbasis perilaku sesuai features/13_finalisasi_rekam_medis.feature
 */
class FinalisasiRekamMedisBDDTest extends BDDTestCase
{
    protected Pengguna $dokter;
    protected Pengguna $perawat;
    protected Kunjungan $kunjungan;

    protected function setUp(): void
    {
        parent::setUp();

        // Background: pasien dokter sudah punya TTV, transkrip terverifikasi, SOAP terverifikasi, dan tindak lanjut.
        $this->dokter = $this->createDokter(['nomor_sip' => '503/2468/SIP-D/2026']);
        $this->perawat = $this->createPerawat();
        $this->kunjungan = $this->createKunjunganKlinis($this->dokter, 'Pasien Finalisasi BDD', $this->perawat);
        $this->createWawancaraDitinjau($this->kunjungan);
        $this->createDrafSoap($this->kunjungan, ['assessment_text' => 'Faringitis akut tanpa komplikasi.']);
        $this->tandaiSoapTerverifikasi();
        $this->simpanTindakLanjut();
    }

    private function tandaiSoapTerverifikasi(): void
    {
        Finalisasi::create([
            'id_kunjungan' => $this->kunjungan->id_kunjungan,
            'id_dokter'    => $this->dokter->id_pengguna,
            'status'       => 'Terverifikasi',
            'FINAL'        => false,
        ]);
        $this->kunjungan->update(['status' => Kunjungan::STATUS_SOAP_TERVERIFIKASI]);
    }

    private function simpanTindakLanjut(): void
    {
        TindakLanjut::create([
            'id_kunjungan'        => $this->kunjungan->id_kunjungan,
            'jenis_tindak_lanjut' => TindakLanjut::JENIS_TANPA_TINDAKAN,
            'status'              => 'Tersimpan',
        ]);
        $this->kunjungan->update(['status' => Kunjungan::STATUS_SELESAI_TANPA_TINDAKAN_LANJUT]);
    }

    private function finalisasi(bool $centang = true)
    {
        return $this->actingAs($this->dokter)
            ->post(route('dokter.rekam-medis.finalisasi', $this->kunjungan), $centang ? ['konfirmasi_persetujuan' => '1'] : []);
    }

    private function halamanRekamMedis(): string
    {
        return route('dokter.rekam-medis', ['id_antrean' => $this->kunjungan->id_antrean]);
    }

    /**
     * Skenario: Dokter memfinalisasi rekam medis
     * @scenario Finalize the Medical Record
     */
    public function test_skenario_dokter_memfinalisasi_rekam_medis(): void
    {
        $this->when('Dokter mencentang pernyataan tanggung jawab lalu menekan "Finalisasi" dan mengonfirmasi');
        $response = $this->finalisasi();

        $this->then('Sistem menampilkan pesan "Rekam medis berhasil disetujui dan difinalisasi."');
        $response->assertRedirect($this->halamanRekamMedis());
        $response->assertSessionHas('status', 'Rekam medis berhasil disetujui dan difinalisasi.');

        $this->and('Status kunjungan menjadi "Final" dan No. SIP/SIPP dibekukan');
        $this->kunjungan->refresh();
        $this->assertSame(Kunjungan::STATUS_FINALISASI, $this->kunjungan->status);
        $final = Finalisasi::where('id_kunjungan', $this->kunjungan->id_kunjungan)->firstOrFail();
        $this->assertTrue((bool) $final->FINAL);
        $this->assertNotNull($final->finalized_at);
        $this->assertSame('503/2468/SIP-D/2026', $final->sip_dokter);
        $this->assertSame($this->perawat->nomor_sip, $final->sipp_perawat);

        $this->and('Status antrean menjadi "Selesai"');
        $this->assertSame('Selesai', $this->kunjungan->antrean->fresh()->status);

        $this->and('Semua tahap bersifat baca-saja: koreksi SOAP ditolak');
        $this->actingAs($this->dokter)
            ->put(route('dokter.soap.save', $this->kunjungan), $this->formSoap($this->kunjungan, ['plan_text' => 'Diubah setelah final.']))
            ->assertForbidden();
        $this->assertSame('Edukasi istirahat dan minum air hangat.', $this->kunjungan->drafSoap()->value('plan_text'));
    }

    /**
     * Skenario: Finalisasi ditolak tanpa mencentang pernyataan
     * @scenario Failed Finalization Without the Statement
     */
    public function test_skenario_finalisasi_tanpa_pernyataan_gagal(): void
    {
        $this->when('Dokter menekan "Finalisasi" tanpa mencentang pernyataan');
        $response = $this->finalisasi(false);

        $this->then('Sistem menampilkan pesan wajib mencentang pernyataan');
        $response->assertSessionHasErrors([
            'konfirmasi_persetujuan' => 'Anda wajib mencentang pernyataan persetujuan dan verifikasi sebelum memfinalisasi rekam medis.',
        ]);
        $this->assertFalse($this->kunjungan->fresh()->isFinalized());
    }

    /**
     * Skenario: Finalisasi ditolak bila tindak lanjut belum disimpan
     * @scenario Failed Finalization Before Follow-up Is Saved
     */
    public function test_skenario_finalisasi_sebelum_tindak_lanjut_gagal(): void
    {
        $this->given('Tindak lanjut belum disimpan');
        TindakLanjut::where('id_kunjungan', $this->kunjungan->id_kunjungan)->delete();
        $this->kunjungan->update(['status' => Kunjungan::STATUS_SOAP_TERVERIFIKASI]);

        $this->when('Dokter mencentang pernyataan dan menekan "Finalisasi"');
        $response = $this->finalisasi();

        $this->then('Sistem menampilkan pesan tindak lanjut wajib disimpan');
        $response->assertSessionHas('error', 'Tindak lanjut medis (resep / rujukan laboratorium / selesai tanpa tindakan) wajib disimpan terlebih dahulu.');
        $this->assertFalse($this->kunjungan->fresh()->isFinalized());
    }

    /**
     * Skenario: Pratinjau dokumen SOAP setelah final
     * @scenario Preview the SOAP Document
     */
    public function test_skenario_pratinjau_dokumen_soap(): void
    {
        $this->given('Rekam medis sudah difinalisasi');
        $this->finalisasi()->assertSessionHas('status', 'Rekam medis berhasil disetujui dan difinalisasi.');

        $this->when('Dokter menekan "Pratinjau SOAP (PDF)"');
        $response = $this->actingAs($this->dokter)->get(route('dokter.soap.preview', $this->kunjungan));

        $this->then('Dokumen menampilkan nama rumah sakit "RS Universitas Airlangga (RSUA)"');
        $response->assertOk();
        $response->assertSee('RS Universitas Airlangga (RSUA)');

        $this->and('Dokumen menampilkan nama dan No. RM pasien');
        $pasien = $this->kunjungan->pasien;
        $response->assertSee($pasien->nama_pasien);
        $response->assertSee($pasien->no_rekam_medis);

        $this->and('Dokumen menampilkan tekanan darah "120/80"');
        $response->assertSee('120/80');

        $this->and('Dokumen menampilkan teks Assessment dan kode ICD-10 "J02.9"');
        $response->assertSee('Faringitis akut tanpa komplikasi.');
        $response->assertSee('J02.9');

        $this->and('Dokumen menampilkan No. SIP dokter');
        $response->assertSee('503/2468/SIP-D/2026');
    }

    /**
     * Skenario: Perawat tidak dapat membatalkan pasien yang rekam medisnya sudah final
     * @scenario Nurse Cannot Cancel a Finalized Patient
     */
    public function test_skenario_perawat_tidak_dapat_membatalkan_pasien_final(): void
    {
        $this->given('Rekam medis sudah difinalisasi');
        $this->finalisasi()->assertSessionHas('status', 'Rekam medis berhasil disetujui dan difinalisasi.');

        $this->when('Perawat mencoba membatalkan registrasi pasien');
        $response = $this->actingAs($this->perawat)->delete('/perawat/pasien/' . $this->kunjungan->id_pasien);

        $this->then('Perawat melihat pesan pembatalan tidak dapat dilakukan');
        $response->assertSessionHasErrors([
            'error' => 'Registrasi pasien tidak dapat dibatalkan karena riwayat pemeriksaan dokter telah selesai.',
        ]);
        $this->assertNotSoftDeleted('pasien', ['id_pasien' => $this->kunjungan->id_pasien]);
    }

    /**
     * Skenario: Finalisasi ditolak bila SOAP belum diverifikasi
     * @scenario Failed Finalization Before SOAP Is Verified
     */
    public function test_skenario_finalisasi_sebelum_soap_diverifikasi_gagal(): void
    {
        $this->given('Draf SOAP belum diverifikasi');
        Finalisasi::where('id_kunjungan', $this->kunjungan->id_kunjungan)->update(['status' => 'Perlu Ditinjau']);
        $this->kunjungan->update(['status' => Kunjungan::STATUS_SOAP_BELUM_DIVERIFIKASI]);

        $this->when('Dokter mencentang pernyataan dan menekan "Finalisasi"');
        $response = $this->finalisasi();

        $this->then('Sistem menampilkan pesan SOAP wajib diverifikasi');
        $response->assertSessionHas('error', 'Draf SOAP wajib diverifikasi oleh dokter terlebih dahulu sebelum finalisasi.');

        $this->and('Rekam medis tidak menjadi final');
        $this->assertFalse($this->kunjungan->fresh()->isFinalized());
        $this->assertNotSame(Kunjungan::STATUS_FINALISASI, $this->kunjungan->fresh()->status);
    }

    /**
     * Skenario: Finalisasi tidak dapat diulang
     * @scenario Finalization Cannot Be Repeated
     */
    public function test_skenario_finalisasi_tidak_dapat_diulang(): void
    {
        $this->given('Rekam medis sudah difinalisasi');
        $this->finalisasi()->assertSessionHas('status', 'Rekam medis berhasil disetujui dan difinalisasi.');
        $waktuFinal = Finalisasi::where('id_kunjungan', $this->kunjungan->id_kunjungan)->value('finalized_at');
        $this->travel(5)->minutes();

        $this->when('Dokter mengirim finalisasi lagi');
        $response = $this->finalisasi();

        $this->then('Sistem menampilkan pesan "Rekam medis ini sudah difinalisasi."');
        $response->assertSessionHas('info', 'Rekam medis ini sudah difinalisasi.');

        $this->and('Waktu finalisasi tidak berubah');
        $this->assertEquals($waktuFinal, Finalisasi::where('id_kunjungan', $this->kunjungan->id_kunjungan)->value('finalized_at'));
    }

    /**
     * Skenario: Pratinjau SOAP sebelum final dialihkan ke bagian finalisasi
     * @scenario SOAP Preview Before Finalization
     */
    public function test_skenario_pratinjau_soap_sebelum_final(): void
    {
        $this->given('Rekam medis belum difinalisasi');
        $this->assertFalse($this->kunjungan->isFinalized());

        $this->when('Dokter membuka "/dokter/kunjungan/{id}/soap/preview"');
        $response = $this->actingAs($this->dokter)->get(route('dokter.soap.preview', $this->kunjungan));

        $this->then('Dokter dialihkan ke bagian finalisasi halaman rekam medis');
        $response->assertRedirect($this->halamanRekamMedis() . '#finalisasi');

        $this->and('Sistem menampilkan pesan pratinjau hanya tersedia setelah final');
        $response->assertSessionHas('warning', 'Pratinjau SOAP hanya tersedia setelah rekam medis berhasil disetujui dan difinalisasi.');
    }
}
