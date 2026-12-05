<?php

namespace App\Console\Commands;

use App\Contracts\SoapGenerationService;
use App\Models\Icd10;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\Wawancara;
use App\Services\Icd10EvaluationScorer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Fase generate evaluasi ICD-10: memilih baris dataset (bisa stratified sample),
 * memanggil service aplikasi persis seperti layar dokter, lalu menyimpan hasil
 * per baris ke cache. Metrik TIDAK dihitung di sini; gunakan
 * `medscribe:icd10:score` (offline, tanpa API) untuk menghitung skor.
 *
 * Alur yang disarankan untuk evaluasi hemat:
 *   1. medscribe:evaluate-icd10 --prepare --per-dataset=20 --run=<dir>
 *   2. medscribe:evaluate-icd10 --run=<dir> --shard=0/3   (ulangi untuk shard lain)
 *   3. medscribe:icd10:score --run=<dir>
 */
class EvaluateIcd10Command extends Command
{
    protected $signature = 'medscribe:evaluate-icd10
                            {--file= : Path CSV dataset (default: aci_bench_icd10_original_all.csv di root proyek)}
                            {--run= : Direktori run (menyimpan manifest, log, dan hasil skor)}
                            {--out= : Alias lain untuk --run}
                            {--dataset= : Filter kolom dataset (aci|virtassist|virtscribe)}
                            {--per-dataset= : Ambil N baris secara stratified untuk tiap dataset}
                            {--sample= : Ambil sampel acak global sejumlah N baris}
                            {--seed=7 : Seed acak deterministik untuk sampling}
                            {--limit= : Batasi jumlah baris setelah seleksi}
                            {--offset=0 : Lewati sejumlah baris setelah seleksi}
                            {--shard= : Proses hanya shard ke-i dari n, format i/n (mis. 0/3)}
                            {--prepare : Hanya tulis manifest pemilihan baris, tanpa memanggil API}
                            {--retry-errors : Proses ulang baris yang sebelumnya error, lewati yang sudah ok}
                            {--sleep=2 : Jeda detik antarpanggilan API yang sukses}
                            {--retries=4 : Jumlah percobaan ulang saat rate limit/timeout}
                            {--refresh : Abaikan cache, panggil ulang API}
                            {--dry-run : Tampilkan baris yang akan diproses, tanpa memanggil API}';

    protected $description = 'Generate hasil evaluasi ICD-10 (transkrip -> kode dari aplikasi) ke cache untuk diskor offline';

    public function handle(Icd10EvaluationScorer $scorer): int
    {
        $file = $this->option('file') ?: base_path('aci_bench_icd10_original_all.csv');

        if (! File::exists($file)) {
            $this->error("Berkas dataset tidak ditemukan: {$file}");

            return self::FAILURE;
        }

        if (Icd10::query()->doesntExist()) {
            $this->error('Katalog ICD-10 kosong. Jalankan `php artisan db:seed --class=Icd10Seeder` terlebih dahulu.');

            return self::FAILURE;
        }

        $allRows = $this->readDataset($file);
        $runDir = $this->option('run') ?: $this->option('out') ?: storage_path('app/eval/icd10/'.now()->format('Ymd_His'));
        $cacheDir = storage_path('app/eval/icd10/cache');
        $manifestPath = $runDir.DIRECTORY_SEPARATOR.'manifest.json';

        $hasExplicitSelection = $this->option('dataset') !== null
            || $this->option('sample') !== null
            || $this->option('per-dataset') !== null
            || $this->option('limit') !== null
            || (int) $this->option('offset') > 0;

        $selectionMode = 'selection';

        if (! $hasExplicitSelection && File::exists($manifestPath)) {
            $rows = $this->rowsFromManifest($allRows, $manifestPath);
            $selectionMode = 'manifest';
        } else {
            $rows = $allRows;

            if ($dataset = $this->option('dataset')) {
                $rows = array_values(array_filter($rows, fn (array $row) => ($row['dataset'] ?? '') === $dataset));
            }

            if ($this->option('per-dataset') !== null && (int) $this->option('per-dataset') > 0) {
                $rows = $this->selectPerDataset($rows, (int) $this->option('per-dataset'), (int) $this->option('seed'));
            } elseif ($this->option('sample') !== null) {
                $rows = $this->selectRandom($rows, (int) $this->option('sample'), (int) $this->option('seed'));
            }

            if ((int) $this->option('offset') > 0) {
                $rows = array_slice($rows, (int) $this->option('offset'));
            }

            if ($this->option('limit') !== null) {
                $rows = array_slice($rows, 0, max(0, (int) $this->option('limit')));
            }
        }

        if ($rows === []) {
            $this->warn('Tidak ada baris yang cocok dengan filter.');

            return self::SUCCESS;
        }

        // Manifest selalu berisi seleksi penuh (sebelum dipecah ke shard), agar
        // semua shard memperoleh divisi yang konsisten dan bisa diskor bersama.
        if ($selectionMode === 'selection' || ! File::exists($manifestPath)) {
            $this->writeManifest($manifestPath, $file, $rows);
        }

        $this->line(sprintf(
            'Dataset: %s | baris terpilih: %d | model: %s | driver: %s',
            $file,
            count($rows),
            config('medscribe.openrouter.model'),
            config('medscribe.soap_driver'),
        ));
        $this->line('Run: '.$runDir);

        if ($this->option('prepare')) {
            $this->info('Manifest ditulis. Tidak ada panggilan API.');
            $this->line('Langkah berikut: php artisan medscribe:evaluate-icd10 --run='.$runDir.' --shard=0/1');

            return self::SUCCESS;
        }

        [$shardIndex, $shardTotal] = $this->parseShard($this->option('shard'));
        $shardRows = $shardTotal > 1
            ? array_values(array_filter($rows, fn (array $row, int $index) => $index % $shardTotal === $shardIndex, ARRAY_FILTER_USE_BOTH))
            : $rows;

        if ($shardRows === []) {
            $this->warn('Shard ini tidak berisi baris.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->table(
                ['encounter_id', 'dataset', 'patient_age', 'patient_gender', 'gt_codes', 'dialogue_len'],
                array_map(fn (array $row) => [
                    $row['encounter_id'] ?? '',
                    $row['dataset'] ?? '',
                    $row['patient_age'] ?? '',
                    $row['patient_gender'] ?? '',
                    implode('|', $scorer->groundTruth($row)),
                    strlen((string) ($row['dialogue'] ?? '')),
                ], array_slice($shardRows, 0, 20)),
            );
            $this->info(sprintf('Dry-run: %d baris akan diproses (shard %d/%d). Tidak ada panggilan API.', count($shardRows), $shardIndex, $shardTotal));

            return self::SUCCESS;
        }

        File::ensureDirectoryExists($runDir);
        File::ensureDirectoryExists($cacheDir);

        $service = app(SoapGenerationService::class);
        $startedAt = now();
        $processed = 0;
        $cached = 0;
        $failed = 0;
        $total = count($shardRows);

        foreach ($shardRows as $index => $row) {
            $encounterId = trim((string) ($row['encounter_id'] ?? '-'));
            $cache = $scorer->readCache($cacheDir, $row);

            if (! $this->option('refresh') && $cache['status'] === 'ok') {
                $cached++;
                $this->line(sprintf('[%d/%d] %s -> cache ok', $index + 1, $total, $encounterId));

                continue;
            }

            if (! $this->option('refresh') && ! $this->option('retry-errors') && $cache['status'] === 'error') {
                $cached++;
                $this->line(sprintf('[%d/%d] %s -> cache error (lewati; pakai --retry-errors untuk ulang)', $index + 1, $total, $encounterId));

                continue;
            }

            $processed++;
            $outcome = $this->generateOne($row, $service, $scorer, $cacheDir, $runDir);

            if ($outcome['ok']) {
                $this->line(sprintf('[%d/%d] %s -> ok', $index + 1, $total, $encounterId));
            } else {
                $failed++;
                $this->line(sprintf('[%d/%d] %s -> error: %s', $index + 1, $total, $encounterId, mb_substr($outcome['error'], 0, 120)));
            }
        }

        $this->newLine();
        $this->info(sprintf(
            'Generate selesai: %d dipanggil API, %d dari cache, %d gagal (shard %d/%d).',
            $processed,
            $cached,
            $failed,
            $shardIndex,
            $shardTotal,
        ));

        $scored = $scorer->scoreRows($rows, $cacheDir, [
            'file' => $file,
            'model' => config('medscribe.openrouter.model'),
            'driver' => config('medscribe.soap_driver'),
            'started_at' => $startedAt->toDateTimeString(),
            'finished_at' => now()->toDateTimeString(),
            'scored_at' => now()->toDateTimeString(),
            'run_dir' => $runDir,
            'cache_dir' => $cacheDir,
        ]);

        $this->writeOutputs($runDir, $scored);

        $overall = $scored['summary']['overall'];
        $this->info(sprintf(
            'Skor saat ini: %d/%d benar (akurasi %s). Error: %d, pending: %d.',
            $overall['correct'],
            $overall['evaluated'],
            number_format($overall['accuracy'] * 100, 2).'%',
            $overall['errors'],
            $overall['pending'],
        ));
        $this->line("Laporan: {$runDir}");

        if ($shardTotal > 1) {
            $this->line('Jika semua shard selesai, hitung ulang kapan saja: php artisan medscribe:icd10:score --run='.$runDir);
        }

        return self::SUCCESS;
    }

    /**
     * Panggil service untuk satu baris dengan retry + cache (termasuk cache error
     * agar bisa dilanjutkan tanpa memanggil ulang yang sudah sukses).
     *
     * @param  array<string, string>  $row
     * @return array{ok: bool, error: string}
     */
    private function generateOne(array $row, SoapGenerationService $service, Icd10EvaluationScorer $scorer, string $cacheDir, string $runDir): array
    {
        $encounterId = trim((string) ($row['encounter_id'] ?? '-'));
        $dialogue = (string) ($row['dialogue'] ?? '');

        if ($dialogue === '') {
            $scorer->writeCache($cacheDir, $row, 'error', null, 'dialogue kosong');
            $this->appendLog($runDir, "[{$encounterId}] error: dialogue kosong");

            return ['ok' => false, 'error' => 'dialogue kosong'];
        }

        $attempts = max(1, (int) $this->option('retries'));
        $sleep = max(0, (int) $this->option('sleep'));
        $lastException = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $result = $service->generate($this->buildKunjungan($row), $dialogue);
                $scorer->writeCache($cacheDir, $row, 'ok', $result);

                if ($sleep > 0) {
                    sleep($sleep);
                }

                return ['ok' => true, 'error' => ''];
            } catch (Throwable $exception) {
                $lastException = $exception;
                $message = $exception->getMessage();
                $retryable = str_contains($message, '429')
                    || str_contains($message, '503')
                    || str_contains($message, 'cURL error 28')
                    || stripos($message, 'timed out') !== false
                    || stripos($message, 'rate limit') !== false
                    || stripos($message, 'overload') !== false
                    || stripos($message, 'sibuk') !== false;

                if (! $retryable || $attempt === $attempts) {
                    break;
                }

                $backoff = min(60, 5 * (2 ** ($attempt - 1)));
                $this->appendLog($runDir, sprintf(
                    '[%s] percobaan %d/%d gagal (%s). Tunggu %ds...',
                    $encounterId,
                    $attempt,
                    $attempts,
                    mb_substr($message, 0, 160),
                    $backoff,
                ));
                sleep($backoff);
            }
        }

        $error = mb_substr($lastException?->getMessage() ?? 'Panggilan AI gagal tanpa detail.', 0, 500);
        $scorer->writeCache($cacheDir, $row, 'error', null, $error);
        $this->appendLog($runDir, "[{$encounterId}] error: {$error}");

        return ['ok' => false, 'error' => $error];
    }

    /**
     * @param  array{records: array<int, array<string, mixed>>, summary: array<string, mixed>, report: string, predictions_csv: string}  $scored
     */
    private function writeOutputs(string $runDir, array $scored): void
    {
        File::ensureDirectoryExists($runDir);
        File::put($runDir.DIRECTORY_SEPARATOR.'predictions.csv', $scored['predictions_csv']);
        File::put(
            $runDir.DIRECTORY_SEPARATOR.'summary.json',
            json_encode($scored['summary'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
        File::put($runDir.DIRECTORY_SEPARATOR.'report.md', $scored['report']);
    }

    private function appendLog(string $runDir, string $line): void
    {
        File::ensureDirectoryExists($runDir);
        File::append($runDir.DIRECTORY_SEPARATOR.'run.log', '['.now()->toDateTimeString()."] {$line}\n");
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseShard(?string $shard): array
    {
        if ($shard === null || $shard === '') {
            return [0, 1];
        }

        if (! preg_match('/^(\d+)\/(\d+)$/', $shard, $matches)) {
            throw new \InvalidArgumentException('Format --shard harus i/n, misalnya 0/3.');
        }

        $index = (int) $matches[1];
        $total = (int) $matches[2];

        if ($total < 1 || $index >= $total) {
            throw new \InvalidArgumentException('--shard tidak valid: indeks harus < total dan total >= 1.');
        }

        return [$index, $total];
    }

    /**
     * @param  array<int, array<string, string>>  $allRows
     * @return array<int, array<string, string>>
     */
    private function rowsFromManifest(array $allRows, string $manifestPath): array
    {
        $manifest = json_decode((string) File::get($manifestPath), true);
        $ids = is_array($manifest) ? ($manifest['encounter_ids'] ?? []) : [];

        $map = [];
        foreach ($allRows as $row) {
            $map[(string) ($row['encounter_id'] ?? '')] = $row;
        }

        $rows = [];
        foreach ($ids as $id) {
            if (isset($map[(string) $id])) {
                $rows[] = $map[(string) $id];
            }
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     */
    private function writeManifest(string $manifestPath, string $file, array $rows): void
    {
        File::ensureDirectoryExists(dirname($manifestPath));
        File::put($manifestPath, json_encode([
            'file' => $file,
            'created_at' => now()->toDateTimeString(),
            'count' => count($rows),
            'encounter_ids' => array_values(array_map(fn (array $row) => (string) ($row['encounter_id'] ?? ''), $rows)),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Ambil N baris acak deterministik per nilai kolom dataset.
     *
     * @param  array<int, array<string, string>>  $rows
     * @return array<int, array<string, string>>
     */
    private function selectPerDataset(array $rows, int $perDataset, int $seed): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[(string) ($row['dataset'] ?? '')][] = $row;
        }

        mt_srand($seed);
        ksort($groups);
        $selected = [];

        foreach ($groups as $items) {
            shuffle($items);
            $selected = array_merge($selected, array_slice($items, 0, $perDataset));
        }

        usort($selected, fn (array $a, array $b) => strcmp((string) ($a['encounter_id'] ?? ''), (string) ($b['encounter_id'] ?? '')));

        return $selected;
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     * @return array<int, array<string, string>>
     */
    private function selectRandom(array $rows, int $sample, int $seed): array
    {
        mt_srand($seed);
        shuffle($rows);
        $rows = array_slice($rows, 0, max(0, $sample));

        usort($rows, fn (array $a, array $b) => strcmp((string) ($a['encounter_id'] ?? ''), (string) ($b['encounter_id'] ?? '')));

        return $rows;
    }

    /**
     * Baca CSV dataset (menghormati field multi-baris seperti kolom dialogue).
     *
     * @return array<int, array<string, string>>
     */
    private function readDataset(string $file): array
    {
        $handle = fopen($file, 'r');

        if ($handle === false) {
            return [];
        }

        $header = null;
        $rows = [];

        while (($data = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if ($data === [] || $data === [null]) {
                continue;
            }

            if ($header === null) {
                // Header CSV ini berawalan BOM sebelum tanda kutip, sehingga
                // fgetcsv tidak membuang kutip kolom pertama. Bersihkan manual.
                $header = array_map(static function ($column) {
                    $column = preg_replace('/^\xEF\xBB\xBF/', '', (string) $column);

                    return strtolower(trim($column, " \t\n\r\0\x0B\""));
                }, $data);

                continue;
            }

            $row = [];
            foreach ($header as $index => $column) {
                $row[$column] = (string) ($data[$index] ?? '');
            }

            $rows[] = $row;
        }

        fclose($handle);

        return $rows;
    }

    /**
     * Bentuk model Kunjungan in-memory (tanpa menyimpan ke database) agar
     * service aplikasi menerima konteks pasien yang sama seperti alur asli.
     *
     * @param  array<string, string>  $row
     */
    private function buildKunjungan(array $row): Kunjungan
    {
        $age = trim((string) ($row['patient_age'] ?? ''));

        $pasien = new Pasien([
            'umur' => is_numeric($age) ? (int) $age : null,
            'jenis_kelamin' => $this->mapGender((string) ($row['patient_gender'] ?? '')),
        ]);

        $wawancara = new Wawancara([
            'transkrip' => (string) ($row['dialogue'] ?? ''),
            'transcript_segments' => [],
        ]);

        $kunjungan = new Kunjungan;
        $kunjungan->setRelation('pasien', $pasien);
        $kunjungan->setRelation('pemeriksaanAwal', null);
        $kunjungan->setRelation('wawancara', $wawancara);

        return $kunjungan;
    }

    private function mapGender(string $gender): ?string
    {
        return match (strtolower(trim($gender))) {
            'male', 'm', 'l', 'laki-laki', 'laki laki' => 'Laki-laki',
            'female', 'f', 'p', 'perempuan' => 'Perempuan',
            default => null,
        };
    }
}
