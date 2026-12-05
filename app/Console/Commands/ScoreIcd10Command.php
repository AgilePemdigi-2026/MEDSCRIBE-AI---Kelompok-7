<?php

namespace App\Console\Commands;

use App\Services\Icd10EvaluationScorer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Hitung skor evaluasi ICD-10 secara offline dari cache hasil generate.
 *
 * Perintah ini TIDAK memanggil API sama sekali, sehingga bisa dijalankan
 * berkali-kali secara gratis setelah hasil generate tersedia. Aturan skor
 * utama: benar bila salah satu kode ICD-10 yang tampil di aplikasi muncul di
 * himpunan kode ground truth (tidak perlu mencocokkan semua kode GT).
 */
class ScoreIcd10Command extends Command
{
    protected $signature = 'medscribe:icd10:score
                            {--run= : Direktori run yang berisi manifest.json}
                            {--file= : Path CSV dataset (default: aci_bench_icd10_original_all.csv di root proyek)}
                            {--cache= : Direktori cache hasil generate (default: storage/app/eval/icd10/cache)}
                            {--dataset= : Batasi skor ke satu dataset (aci|virtassist|virtscribe)}
                            {--out= : Direktori keluaran skor (default: direktori --run)}';

    protected $description = 'Hitung skor evaluasi ICD-10 secara offline dari cache (tanpa API)';

    public function handle(Icd10EvaluationScorer $scorer): int
    {
        $runDir = $this->option('run');

        if (! $runDir) {
            $this->error('Opsi --run wajib diisi, mis. --run=storage/app/eval/icd10/sample60');

            return self::FAILURE;
        }

        $file = $this->option('file') ?: base_path('aci_bench_icd10_original_all.csv');

        if (! File::exists($file)) {
            $this->error("Berkas dataset tidak ditemukan: {$file}");

            return self::FAILURE;
        }

        $cacheDir = $this->option('cache') ?: storage_path('app/eval/icd10/cache');
        $outDir = $this->option('out') ?: $runDir;
        $manifestPath = $runDir.DIRECTORY_SEPARATOR.'manifest.json';

        $allRows = $this->readDataset($file);

        if (File::exists($manifestPath)) {
            $rows = $this->rowsFromManifest($allRows, $manifestPath);
        } else {
            $this->warn("Manifest tidak ditemukan di {$manifestPath}; menilai seluruh baris dataset.");
            $rows = $allRows;
        }

        if ($dataset = $this->option('dataset')) {
            $rows = array_values(array_filter($rows, fn (array $row) => ($row['dataset'] ?? '') === $dataset));
        }

        if ($rows === []) {
            $this->warn('Tidak ada baris untuk dinilai.');

            return self::SUCCESS;
        }

        $scored = $scorer->scoreRows($rows, $cacheDir, [
            'file' => $file,
            'model' => config('medscribe.openrouter.model'),
            'driver' => config('medscribe.soap_driver'),
            'started_at' => null,
            'finished_at' => null,
            'scored_at' => now()->toDateTimeString(),
            'run_dir' => $runDir,
            'cache_dir' => $cacheDir,
        ]);

        File::ensureDirectoryExists($outDir);
        File::put($outDir.DIRECTORY_SEPARATOR.'predictions.csv', $scored['predictions_csv']);
        File::put(
            $outDir.DIRECTORY_SEPARATOR.'summary.json',
            json_encode($scored['summary'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
        File::put($outDir.DIRECTORY_SEPARATOR.'report.md', $scored['report']);

        $overall = $scored['summary']['overall'];
        $this->newLine();
        $this->info(sprintf(
            'Skor: %d/%d benar (akurasi %s) | kode utama: %d/%d (%s) | error: %d | pending: %d',
            $overall['correct'],
            $overall['evaluated'],
            number_format($overall['accuracy'] * 100, 2).'%',
            $overall['primary_correct'],
            $overall['evaluated'],
            number_format($overall['primary_accuracy'] * 100, 2).'%',
            $overall['errors'],
            $overall['pending'],
        ));
        $this->line('Laporan: '.$outDir);

        if ($overall['pending'] > 0) {
            $this->warn(sprintf(
                '%d baris belum diproses. Jalankan generate (mis. --shard lain atau --retry-errors) lalu skor ulang.',
                $overall['pending'],
            ));
        }

        return self::SUCCESS;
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
}
