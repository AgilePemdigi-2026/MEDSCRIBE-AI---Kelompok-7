<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Uji akurasi ICD-10 LLM (Nemotron via OpenRouter) memakai dataset ACI-Bench
 * berbahasa INDONESIA. Berbeda dari `medscribe:evaluate-icd10` yang memakai
 * dataset berbahasa Inggris dan prompt aplikasi.
 *
 * Alur per baris:
 *   1. Baca kolom `dialogue`.
 *   2. Kirim ke LLM, tunggu respons berupa SOAP + daftar kode ICD-10.
 *   3. Prediksi dinyatakan BENAR jika minimal satu kode prediksi cocok di
 *      level kategori (3 karakter pertama, mis. I50.9 ~ I50.0) dengan salah
 *      satu kode ICD-10 pada baris tersebut. Kecocokan kode persis tetap
 *      dicatat sebagai metrik tambahan.
 *   4. Simpan hasil ICD-10 dan SOAP ke dua CSV terpisah (ditulis per baris).
 *
 * Akurasi akhir = jumlah benar / jumlah seluruh baris dataset (207).
 *
 * Bisa dilanjutkan: baris yang sudah ada di CSV hasil dilewati, sehingga jika
 * limit OpenRouter habis, cukup jalankan ulang perintah yang sama nanti.
 */
class UjiIcd10IndonesiaCommand extends Command
{
    protected $signature = 'medscribe:uji-icd10-indonesia
                            {--file= : Path CSV dataset (default: aci_bench_icd10_indonesia_207_rows.csv)}
                            {--out= : Folder output (default: storage/app/eval/uji_icd10_indonesia)}
                            {--model=nvidia/nemotron-3-ultra-550b-a55b:free : Model OpenRouter yang diuji}
                            {--limit= : Proses maksimal N baris yang belum selesai (untuk uji coba)}
                            {--sleep=3 : Jeda detik antarpanggilan}
                            {--retries=3 : Percobaan ulang untuk error non-limit (JSON rusak, timeout, 5xx)}
                            {--tunggu-limit=60 : Detik menunggu saat kena rate limit per menit}
                            {--max-tunggu=5 : Berapa kali menunggu rate limit sebelum berhenti}
                            {--timeout=300 : Timeout HTTP per panggilan (detik)}
                            {--panjang-dialog=300 : Jumlah karakter dialog yang ditampilkan (0 = penuh)}
                            {--ulang : Hapus hasil lama dan mulai dari awal}';

    protected $description = '[Dataset INDONESIA] Uji akurasi ICD-10-CM (level 3 karakter) + generate SOAP via Nemotron OpenRouter';

    private const SYSTEM_PROMPT = <<<'PROMPT'
Anda adalah asisten medis AI profesional yang menganalisis transkrip konsultasi dokter-pasien untuk menyusun catatan SOAP dalam Bahasa Indonesia klinis yang baku, beserta kode diagnosis ICD-10-CM.

Aturan wajib:
1. Ekstrak informasi medis hanya dari transkrip. Jangan mengarang gejala, hasil pemeriksaan, riwayat, atau obat yang tidak disebutkan.
2. Bedakan informasi yang disampaikan pasien (Subjective) dan temuan klinis (Objective).
3. Jangan memasukkan PII seperti nama pasien, alamat, atau nomor telepon.
4. Gunakan terminologi medis Bahasa Indonesia yang baku.
5. Bagian yang informasinya tidak tersedia ditulis "Tidak disebutkan".
6. Sistem kode yang WAJIB dipakai adalah ICD-10-CM (International Classification of Diseases, 10th Revision, Clinical Modification, versi Amerika Serikat), BUKAN ICD-10 WHO. Gunakan kode ICD-10-CM yang valid dan paling spesifik, termasuk karakter ke-4 sampai ke-7 bila ada (contoh format ICD-10-CM: I10, E11.9, I50.9, F32.A, M17.0, G43.909, S62.662A, W18.49XA).
7. Kode ICD-10-CM diturunkan dari Assessment yang Anda susun: cantumkan diagnosis utama dan juga kondisi penyerta/komorbid yang dibahas dalam konsultasi.

Kembalikan SATU objek JSON valid saja, tanpa markdown dan tanpa code fence, dengan field:
- "subjective": string (Keluhan Utama, Riwayat Penyakit Sekarang, Riwayat Penyakit Dahulu / Alergi / Obat)
- "objective": string (Tanda-Tanda Vital, Hasil Pemeriksaan Fisik, Pemeriksaan Penunjang)
- "assessment": string (Diagnosis Utama / Diagnosis Kerja, Diagnosis Banding)
- "plan": string (Rencana Terapi, Rencana Tindak Lanjut, Edukasi Pasien)
- "icd10": array maksimal 5 objek {"code": "<kode ICD-10-CM>", "description": "..."}; objek pertama adalah diagnosis utama.
PROMPT;

    private const HEADER_ICD = [
        'row_no', 'encounter_id', 'id', 'dataset', 'icd10_dataset', 'deskripsi_dataset',
        'icd10_prediksi', 'deskripsi_prediksi', 'kategori_cocok', 'kode_persis_cocok', 'benar', 'model', 'durasi_detik', 'waktu',
    ];

    private const HEADER_SOAP = [
        'row_no', 'encounter_id', 'id', 'subjective', 'objective', 'assessment', 'plan',
        'soap_gabungan', 'note_dataset',
    ];

    public function handle(): int
    {
        $file = $this->option('file') ?: base_path('aci_bench_icd10_indonesia_207_rows.csv');
        $outDir = $this->option('out') ?: storage_path('app/eval/uji_icd10_indonesia');
        $model = $this->option('model') ?: 'nvidia/nemotron-3-ultra-550b-a55b:free';
        $apiKey = config('medscribe.openrouter.api_key');

        if (! File::exists($file)) {
            $this->error("Dataset tidak ditemukan: {$file}");

            return self::FAILURE;
        }

        if (! $apiKey) {
            $this->error('OPENROUTER_API_KEY belum diisi di .env.');

            return self::FAILURE;
        }

        $rows = $this->readDataset($file);
        $total = count($rows);

        if ($total === 0) {
            $this->error('Dataset kosong.');

            return self::FAILURE;
        }

        File::ensureDirectoryExists($outDir);
        $icdCsv = $outDir.DIRECTORY_SEPARATOR.'hasil_icd10.csv';
        $soapCsv = $outDir.DIRECTORY_SEPARATOR.'hasil_soap.csv';
        $logFile = $outDir.DIRECTORY_SEPARATOR.'run.log';
        $checkpointFile = $outDir.DIRECTORY_SEPARATOR.'checkpoint.json';

        if ($this->option('ulang')) {
            File::delete([$icdCsv, $soapCsv, $checkpointFile]);
        }

        // Lanjutkan dari checkpoint. Sumber kebenaran checkpoint adalah
        // hasil_icd10.csv (ditulis PALING AKHIR untuk tiap baris), sehingga
        // Ctrl+C di tengah proses paling banyak hanya mengulang 1 baris.
        [$done, $exactCorrect] = $this->readDone($icdCsv);
        $correct = count(array_filter($done, fn (bool $benar) => $benar));
        $removedSoap = $this->syncSoapCsv($soapCsv, $done);

        $this->line(str_repeat('=', 78));
        $this->info('UJI AKURASI ICD-10 - DATASET BAHASA INDONESIA');
        $this->line("Dataset : {$file} ({$total} baris)");
        $this->line("Model   : {$model}");
        $this->line('Kriteria: BENAR jika minimal 1 kode cocok di level 3 karakter (kategori ICD-10-CM)');
        $this->line("Output  : {$outDir}");
        if ($done !== []) {
            $checkpoint = File::exists($checkpointFile) ? json_decode((string) File::get($checkpointFile), true) : null;
            $nextRow = null;
            foreach ($rows as $i => $r) {
                if (! array_key_exists($r['encounter_id'] ?? '-', $done)) {
                    $nextRow = sprintf('Row %d (%s)', $i + 1, $r['encounter_id'] ?? '-');
                    break;
                }
            }
            $this->line('<fg=green>CHECKPOINT DITEMUKAN</>');
            if (is_array($checkpoint)) {
                $this->line(sprintf('  Terakhir selesai : Row %s (%s) pada %s', $checkpoint['row_terakhir'] ?? '-', $checkpoint['encounter_id_terakhir'] ?? '-', $checkpoint['diperbarui'] ?? '-'));
            }
            $this->line(sprintf('  Sudah selesai    : %d/%d baris (%d benar = %s dari total)', count($done), $total, $correct, $this->pct($correct, $total)));
            $this->line('  Melanjutkan dari : '.($nextRow ?? '(semua baris sudah selesai)'));
            if ($removedSoap > 0) {
                $this->line("  Dibersihkan      : {$removedSoap} baris SOAP setengah jadi dari run yang terhenti");
            }
        }
        $this->line('<fg=gray>Tekan Ctrl+C kapan saja untuk berhenti. Progres tersimpan otomatis setiap 1 baris selesai.</>');
        $this->line(str_repeat('=', 78));

        $limit = $this->option('limit') !== null ? max(0, (int) $this->option('limit')) : null;
        $processedNow = 0;
        $failedNow = [];
        $stoppedByLimit = false;

        foreach ($rows as $index => $row) {
            $rowNo = $index + 1;
            $encounterId = $row['encounter_id'] ?? '-';
            $rowId = $row['id'] ?? '-';

            if (array_key_exists($encounterId, $done)) {
                continue;
            }

            if ($limit !== null && $processedNow >= $limit) {
                break;
            }

            $processedNow++;
            $groundTruth = $this->parseCodes($row['icd10'] ?? '');
            $dialogue = (string) ($row['dialogue'] ?? '');

            $this->newLine();
            $this->line(str_repeat('-', 78));
            $this->line(sprintf('<fg=cyan>[Row %d/%d] encounter_id: %s | id: %s | dataset: %s</>', $rowNo, $total, $encounterId, $rowId, $row['dataset'] ?? '-'));
            $this->line('Dialog ('.mb_strlen($dialogue).' karakter):');
            $this->line('  '.str_replace("\n", "\n  ", $this->preview($dialogue)));
            $this->line('ICD-10 dataset : '.implode(', ', $groundTruth));
            $this->line('<fg=yellow>Mengirim ke LLM, menunggu respons...</>');

            $started = microtime(true);
            $result = $this->callWithRetry($apiKey, $model, $row, $encounterId, $logFile);
            $duration = round(microtime(true) - $started, 1);

            if ($result['status'] === 'limit_stop') {
                $stoppedByLimit = true;
                $this->newLine();
                $this->error('LIMIT OPENROUTER HABIS: '.$result['error']);
                $this->warn("Proses dihentikan di Row {$rowNo} ({$encounterId}). Hasil yang sudah ada aman tersimpan.");
                $this->warn('Jalankan ulang perintah yang sama nanti; baris yang sudah selesai akan otomatis dilewati.');
                $this->log($logFile, "[{$encounterId}] BERHENTI karena limit: {$result['error']}");
                break;
            }

            if ($result['status'] !== 'ok') {
                $failedNow[] = $encounterId;
                $this->error("Gagal setelah beberapa percobaan ({$duration}s): ".$result['error']);
                $this->warn('Baris ini TIDAK disimpan dan akan dicoba lagi saat perintah dijalankan ulang.');
                $this->log($logFile, "[{$encounterId}] GAGAL: {$result['error']}");

                continue;
            }

            $data = $result['data'];
            $predicted = $this->extractPredictedCodes($data['icd10'] ?? []);
            $predCodes = array_column($predicted, 'code');
            $matched = $this->match($predCodes, $groundTruth, 3);
            $exactMatched = $this->match($predCodes, $groundTruth);
            $isCorrect = $matched !== [];
            if ($exactMatched !== []) {
                $exactCorrect++;
            }

            if ($isCorrect) {
                $correct++;
            }
            $done[$encounterId] = $isCorrect;

            $soap = [
                'S' => $this->text($data['subjective'] ?? ''),
                'O' => $this->text($data['objective'] ?? ''),
                'A' => $this->text($data['assessment'] ?? ''),
                'P' => $this->text($data['plan'] ?? ''),
            ];
            $this->appendCsv($soapCsv, self::HEADER_SOAP, [
                $rowNo, $encounterId, $rowId, $soap['S'], $soap['O'], $soap['A'], $soap['P'],
                "SUBJECTIVE\n{$soap['S']}\n\nOBJECTIVE\n{$soap['O']}\n\nASSESSMENT\n{$soap['A']}\n\nPLAN\n{$soap['P']}",
                $row['note'] ?? '',
            ]);

            // Ditulis terakhir: baris dianggap selesai (checkpoint) hanya bila
            // sudah ada di hasil_icd10.csv.
            $this->appendCsv($icdCsv, self::HEADER_ICD, [
                $rowNo, $encounterId, $rowId, $row['dataset'] ?? '',
                implode(' | ', $groundTruth), $row['description'] ?? '',
                implode(' | ', $predCodes), implode(' | ', array_column($predicted, 'description')),
                implode(' | ', $matched), implode(' | ', $exactMatched), $isCorrect ? 'BENAR' : 'SALAH', $model, $duration, now()->toDateTimeString(),
            ]);

            $this->writeCheckpoint($checkpointFile, $rowNo, $encounterId, $done, $correct, $exactCorrect, $total, $model);

            $this->line("Respons diterima ({$duration}s).");
            $this->line('Tebakan LLM    : '.($predCodes !== [] ? implode(', ', array_map(
                fn ($p) => $p['code'].($p['description'] !== '' ? " ({$p['description']})" : ''),
                $predicted,
            )) : '(tidak ada kode)'));
            if ($isCorrect) {
                $this->line('<fg=green;options=bold>Hasil          : BENAR</> (kategori cocok: '.implode(', ', $matched).($exactMatched !== [] ? ' | kode persis: '.implode(', ', $exactMatched) : ' | kode persis: tidak ada').')');
            } else {
                $this->line('<fg=red;options=bold>Hasil          : SALAH</>');
            }
            $this->line(sprintf(
                '<fg=magenta>Akurasi saat ini: %d/%d diuji = %s | terhadap total dataset: %d/%d = %s</>',
                $correct, count($done), $this->pct($correct, count($done)),
                $correct, $total, $this->pct($correct, $total),
            ));
            $this->log($logFile, sprintf('[%s] %s pred=%s gt=%s', $encounterId, $isCorrect ? 'BENAR' : 'SALAH', implode('|', $predCodes), implode('|', $groundTruth)));

            $sleep = max(0, (int) $this->option('sleep'));
            if ($sleep > 0) {
                sleep($sleep);
            }
        }

        $this->printSummary($done, $correct, $exactCorrect, $total, $failedNow, $stoppedByLimit, $icdCsv, $soapCsv, $outDir, $model);

        return self::SUCCESS;
    }

    /**
     * Panggil LLM dengan retry. Rate limit per menit -> tunggu lalu coba lagi;
     * limit harian/kredit habis -> berhenti (status limit_stop).
     *
     * @param  array<string, string>  $row
     * @return array{status: string, data?: array<string, mixed>, error?: string}
     */
    private function callWithRetry(string $apiKey, string $model, array $row, string $encounterId, string $logFile): array
    {
        $retries = max(1, (int) $this->option('retries'));
        $limitWait = max(5, (int) $this->option('tunggu-limit'));
        $maxLimitWaits = max(0, (int) $this->option('max-tunggu'));
        $limitWaits = 0;
        $attempt = 0;
        $lastError = '';

        while (true) {
            $attempt++;

            try {
                $response = $this->request($apiKey, $model, $row);
            } catch (ConnectionException $e) {
                $lastError = 'Koneksi/timeout: '.mb_substr($e->getMessage(), 0, 200);
                if ($attempt >= $retries) {
                    return ['status' => 'error', 'error' => $lastError];
                }
                $this->warn("  Percobaan {$attempt}/{$retries} gagal ({$lastError}). Coba lagi 10 detik...");
                sleep(10);

                continue;
            }

            $status = $response->status();
            $apiError = (string) (data_get($response->json(), 'error.message') ?? '');

            // OpenRouter kadang mengembalikan HTTP 200 dengan objek error di body.
            if ($status === 200 && $apiError !== '') {
                $status = (int) (data_get($response->json(), 'error.code') ?: 500);
            }

            if ($status === 402) {
                return ['status' => 'limit_stop', 'error' => 'Kredit/saldo OpenRouter habis (HTTP 402). '.$apiError];
            }

            if ($status === 429) {
                $reset = $this->rateLimitReset($response);
                $isDaily = stripos($apiError, 'per-day') !== false
                    || stripos($apiError, 'per day') !== false
                    || stripos($apiError, 'daily') !== false
                    || ($reset !== null && $reset - time() > 600);

                $resetText = $reset !== null ? ' Reset: '.date('Y-m-d H:i:s', $reset).'.' : '';

                if ($isDaily) {
                    return ['status' => 'limit_stop', 'error' => "Limit harian tercapai (HTTP 429). {$apiError}{$resetText}"];
                }

                $limitWaits++;
                if ($limitWaits > $maxLimitWaits) {
                    return ['status' => 'limit_stop', 'error' => "Masih kena rate limit setelah {$maxLimitWaits}x menunggu. {$apiError}{$resetText}"];
                }

                $wait = $reset !== null ? min(600, max(5, $reset - time() + 2)) : $limitWait;
                $this->warn("  LIMIT: kena rate limit OpenRouter (HTTP 429).{$resetText} Menunggu {$wait} detik ({$limitWaits}/{$maxLimitWaits})...");
                $this->log($logFile, "[{$encounterId}] rate limit 429, tunggu {$wait}s: {$apiError}");
                sleep($wait);
                $attempt--; // menunggu limit tidak dihitung sebagai percobaan gagal

                continue;
            }

            if ($status !== 200) {
                $lastError = "HTTP {$status}".($apiError !== '' ? ": {$apiError}" : '');
            } else {
                $content = data_get($response->json(), 'choices.0.message.content');
                $data = $this->parseJson(is_string($content) ? $content : '');

                if ($data !== null) {
                    return ['status' => 'ok', 'data' => $data];
                }

                $finish = data_get($response->json(), 'choices.0.finish_reason');
                $lastError = 'Respons bukan JSON valid'.($finish ? " (finish_reason: {$finish})" : '').'. Isi: '.mb_substr((string) $content, 0, 150);
            }

            if ($attempt >= $retries) {
                return ['status' => 'error', 'error' => $lastError];
            }

            $backoff = 5 * $attempt;
            $this->warn("  Percobaan {$attempt}/{$retries} gagal ({$lastError}). Coba lagi {$backoff} detik...");
            sleep($backoff);
        }
    }

    /**
     * @param  array<string, string>  $row
     */
    private function request(string $apiKey, string $model, array $row): Response
    {
        $verify = config('medscribe.openrouter.verify_ssl', true);
        if ($verify) {
            $verify = config('medscribe.openrouter.ca_bundle')
                ?: (file_exists(storage_path('cacert.pem')) ? storage_path('cacert.pem') : true);
        }

        $context = json_encode([
            'usia' => ($row['patient_age'] ?? '') !== '' ? $row['patient_age'].' tahun' : 'Tidak disebutkan',
            'jenis_kelamin' => match (strtolower(trim($row['patient_gender'] ?? ''))) {
                'male' => 'Laki-laki',
                'female' => 'Perempuan',
                default => 'Tidak disebutkan',
            },
        ], JSON_UNESCAPED_UNICODE);

        return Http::withToken($apiKey)
            ->withOptions(['verify' => $verify])
            ->acceptJson()
            ->timeout(max(30, (int) $this->option('timeout')))
            ->post(rtrim(config('medscribe.openrouter.base_url'), '/').'/chat/completions', [
                'model' => $model,
                'temperature' => 0.1,
                'messages' => [
                    ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                    ['role' => 'user', 'content' => "Konteks Pasien:\n{$context}\n\nTranskrip Konsultasi:\n".($row['dialogue'] ?? '')."\n\nKembalikan satu objek JSON valid sesuai format."],
                ],
            ]);
    }

    private function rateLimitReset(Response $response): ?int
    {
        $reset = $response->header('X-RateLimit-Reset')
            ?: data_get($response->json(), 'error.metadata.headers.X-RateLimit-Reset');

        if (! is_numeric($reset)) {
            return null;
        }

        $reset = (int) $reset;

        return $reset > 10_000_000_000 ? intdiv($reset, 1000) : $reset; // ms -> s
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseJson(string $content): ?array
    {
        $content = trim(preg_replace('/^```(?:json)?|```$/m', '', $content));
        $data = json_decode($content, true);

        if (! is_array($data)) {
            $start = strpos($content, '{');
            $end = strrpos($content, '}');
            if ($start !== false && $end !== false && $end > $start) {
                $data = json_decode(substr($content, $start, $end - $start + 1), true);
            }
        }

        if (! is_array($data) || ! array_key_exists('icd10', $data)) {
            return null;
        }

        return $data;
    }

    /**
     * @return array<int, array{code: string, description: string}>
     */
    private function extractPredictedCodes(mixed $items): array
    {
        $result = [];
        $seen = [];

        foreach (is_array($items) ? $items : [] as $item) {
            $code = is_array($item) ? ($item['code'] ?? $item['kode'] ?? '') : $item;
            $code = strtoupper(trim((string) $code));
            $key = $this->normalize($code);

            if ($key === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $result[] = [
                'code' => $code,
                'description' => is_array($item) ? trim((string) ($item['description'] ?? $item['deskripsi'] ?? '')) : '',
            ];
        }

        return $result;
    }

    /**
     * Kode dataset yang cocok dengan kode prediksi (abaikan huruf besar/kecil,
     * spasi, dan titik). $level = null -> kode persis; $level = 3 -> cukup 3
     * karakter pertama / kategori (mis. prediksi M17.9 cocok dengan M17.0).
     *
     * @param  array<int, string>  $predicted
     * @param  array<int, string>  $groundTruth
     * @return array<int, string>
     */
    private function match(array $predicted, array $groundTruth, ?int $level = null): array
    {
        $key = fn (string $code) => $level === null
            ? $this->normalize($code)
            : substr($this->normalize($code), 0, $level);

        $predKeys = [];
        foreach ($predicted as $code) {
            $predKeys[$key($code)] = true;
        }

        $matched = [];
        foreach ($groundTruth as $code) {
            if (isset($predKeys[$key($code)])) {
                $matched[] = $code;
            }
        }

        return array_values(array_unique($matched));
    }

    private function normalize(string $code): string
    {
        return strtoupper(preg_replace('/[\s.]/', '', $code));
    }

    /**
     * @return array<int, string>
     */
    private function parseCodes(string $value): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($c) => strtoupper(trim($c)),
            preg_split('/[|;,]/', $value),
        ))));
    }

    private function text(mixed $value): string
    {
        if (is_array($value)) {
            return collect($value)->map(fn ($v, $k) => (is_string($k) ? "{$k}: " : '').(is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v))->implode("\n");
        }

        return trim((string) $value);
    }

    private function preview(string $dialogue): string
    {
        $max = (int) $this->option('panjang-dialog');

        if ($max <= 0 || mb_strlen($dialogue) <= $max) {
            return $dialogue;
        }

        return mb_substr($dialogue, 0, $max).' ...';
    }

    private function pct(int $num, int $den): string
    {
        return $den > 0 ? number_format($num / $den * 100, 2).'%' : '0.00%';
    }

    /**
     * @param  array<string, bool>  $done
     * @param  array<int, string>  $failedNow
     */
    private function printSummary(array $done, int $correct, int $exactCorrect, int $total, array $failedNow, bool $stoppedByLimit, string $icdCsv, string $soapCsv, string $outDir, string $model): void
    {
        $evaluated = count($done);
        $pending = $total - $evaluated;

        $summary = [
            'dataset' => 'indonesia',
            'model' => $model,
            'kriteria' => 'BENAR jika minimal 1 kode cocok di level 3 karakter (kategori)',
            'waktu' => now()->toDateTimeString(),
            'total_dataset' => $total,
            'sudah_diuji' => $evaluated,
            'belum_diuji' => $pending,
            'benar' => $correct,
            'salah' => $evaluated - $correct,
            'akurasi_terhadap_total' => $total > 0 ? round($correct / $total, 4) : 0,
            'akurasi_terhadap_yang_diuji' => $evaluated > 0 ? round($correct / $evaluated, 4) : 0,
            'tambahan_benar_kode_persis' => $exactCorrect,
            'tambahan_akurasi_kode_persis_terhadap_total' => $total > 0 ? round($exactCorrect / $total, 4) : 0,
            'selesai' => $pending === 0,
        ];
        File::put($outDir.DIRECTORY_SEPARATOR.'ringkasan.json', json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $this->newLine();
        $this->line(str_repeat('=', 78));
        $this->info('RINGKASAN');
        $this->line("Sudah diuji          : {$evaluated}/{$total}");
        $this->line("Benar / Salah        : {$correct} / ".($evaluated - $correct));
        $this->line("Akurasi (benar/{$total}) : ".$this->pct($correct, $total));
        $this->line('Akurasi (benar/diuji): '.$this->pct($correct, $evaluated));
        $this->line("Tambahan - kode persis cocok: {$exactCorrect}/{$total} = ".$this->pct($exactCorrect, $total));
        if ($failedNow !== []) {
            $this->warn('Gagal di run ini (akan dicoba ulang saat dijalankan lagi): '.implode(', ', $failedNow));
        }
        if ($pending > 0) {
            $this->warn("Masih ada {$pending} baris belum diuji".($stoppedByLimit ? ' karena limit OpenRouter.' : '.').' Jalankan ulang perintah yang sama untuk melanjutkan.');
        } else {
            $this->info('Semua baris selesai diuji. Akurasi final = '.$this->pct($correct, $total));
        }
        $this->line("CSV ICD-10 : {$icdCsv}");
        $this->line("CSV SOAP   : {$soapCsv}");
        $this->line(str_repeat('=', 78));
    }

    /**
     * @param  array<string, bool>  $done
     */
    private function writeCheckpoint(string $path, int $rowNo, string $encounterId, array $done, int $correct, int $exactCorrect, int $total, string $model): void
    {
        $json = json_encode([
            'row_terakhir' => $rowNo,
            'encounter_id_terakhir' => $encounterId,
            'diperbarui' => now()->toDateTimeString(),
            'model' => $model,
            'selesai' => count($done),
            'total' => $total,
            'benar' => $correct,
            'benar_kode_persis' => $exactCorrect,
            'akurasi_terhadap_total' => $total > 0 ? round($correct / $total, 4) : 0,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // Tulis ke file sementara lalu rename agar tidak pernah setengah jadi.
        File::put($path.'.tmp', $json);
        File::move($path.'.tmp', $path);
    }

    /**
     * Buang baris SOAP yang tidak punya pasangan di hasil_icd10.csv (sisa
     * run yang dihentikan di tengah) dan duplikat, agar CSV SOAP konsisten.
     *
     * @param  array<string, bool>  $done
     */
    private function syncSoapCsv(string $soapCsv, array $done): int
    {
        if (! File::exists($soapCsv)) {
            return 0;
        }

        $rows = $this->readCsv($soapCsv);
        $keep = [];
        foreach ($rows as $row) {
            $id = $row['encounter_id'] ?? '';
            if ($id !== '' && array_key_exists($id, $done)) {
                $keep[$id] = $row; // duplikat: simpan yang terakhir
            }
        }

        $removed = count($rows) - count($keep);
        if ($removed === 0) {
            return 0;
        }

        $tmp = $soapCsv.'.tmp';
        File::delete($tmp);
        foreach ($keep as $row) {
            $this->appendCsv($tmp, self::HEADER_SOAP, array_map(fn ($col) => $row[$col] ?? '', self::HEADER_SOAP));
        }
        if (! File::exists($tmp)) {
            File::delete($soapCsv);
        } else {
            File::move($tmp, $soapCsv);
        }

        return $removed;
    }

    /**
     * Baca hasil sebelumnya: [encounter_id => benar?, jumlah cocok kode persis].
     *
     * @return array{0: array<string, bool>, 1: int}
     */
    private function readDone(string $icdCsv): array
    {
        if (! File::exists($icdCsv)) {
            return [[], 0];
        }

        $done = [];
        $exact = 0;
        foreach ($this->readCsv($icdCsv) as $row) {
            if (($row['encounter_id'] ?? '') !== '') {
                $done[$row['encounter_id']] = ($row['benar'] ?? '') === 'BENAR';
                $exact += ($row['kode_persis_cocok'] ?? '') !== '' ? 1 : 0;
            }
        }

        return [$done, $exact];
    }

    /**
     * @param  array<int, string>  $header
     * @param  array<int, mixed>  $values
     */
    private function appendCsv(string $path, array $header, array $values): void
    {
        $isNew = ! File::exists($path) || filesize($path) === 0;
        $handle = fopen($path, 'a');

        if ($isNew) {
            fwrite($handle, "\xEF\xBB\xBF"); // BOM agar Excel membaca UTF-8
            fputcsv($handle, $header, ',', '"', '');
        }

        fputcsv($handle, $values, ',', '"', '');
        fclose($handle);
    }

    private function log(string $logFile, string $line): void
    {
        File::append($logFile, '['.now()->toDateTimeString()."] {$line}\n");
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function readDataset(string $file): array
    {
        return $this->readCsv($file);
    }

    /**
     * Baca CSV (mendukung field multi-baris dan BOM), header di-lowercase.
     *
     * @return array<int, array<string, string>>
     */
    private function readCsv(string $file): array
    {
        $handle = fopen($file, 'r');

        if ($handle === false) {
            throw new RuntimeException("Tidak bisa membuka {$file}");
        }

        $header = null;
        $rows = [];

        while (($data = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if ($data === [] || $data === [null]) {
                continue;
            }

            if ($header === null) {
                $header = array_map(static function ($column) {
                    $column = preg_replace('/^\xEF\xBB\xBF/', '', (string) $column);

                    return strtolower(trim($column, " \t\n\r\0\x0B\""));
                }, $data);

                continue;
            }

            $row = [];
            foreach ($header as $i => $column) {
                $row[$column] = (string) ($data[$i] ?? '');
            }
            $rows[] = $row;
        }

        fclose($handle);

        return $rows;
    }
}
