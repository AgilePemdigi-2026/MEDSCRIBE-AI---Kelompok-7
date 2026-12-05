<?php

namespace App\Services;

use App\Models\Icd10;
use Illuminate\Support\Facades\File;

/**
 * Mesin penilaian evaluasi ICD-10 yang dipakai bersama oleh perintah generate
 * dan perintah score. Semua perhitungan metrik dilakukan offline dari cache,
 * sehingga aturan penilaian bisa diubah dan dihitung ulang tanpa memanggil API.
 *
 * Aturan skor utama: sebuah baris dianggap BENAR bila SALAH SATU kode ICD-10
 * yang ditampilkan aplikasi (kode utama atau salah satu saran) muncul di
 * himpunan kode ground truth. Tidak perlu mencocokkan seluruh kode GT.
 */
class Icd10EvaluationScorer
{
    /**
     * Kunci cache deterministik untuk satu baris dataset.
     *
     * @param  array<string, string>  $row
     */
    public function cacheKey(array $row): string
    {
        return md5(implode('|', [
            (string) config('medscribe.openrouter.model'),
            (string) ($row['encounter_id'] ?? ''),
            (string) ($row['patient_age'] ?? ''),
            (string) ($row['patient_gender'] ?? ''),
            hash('sha256', (string) ($row['dialogue'] ?? '')),
        ]));
    }

    /**
     * Baca cache hasil pemanggilan AI untuk satu baris.
     *
     * @param  array<string, string>  $row
     * @return array{status: string, result: ?array, error: string}
     */
    public function readCache(string $cacheDir, array $row): array
    {
        $path = $cacheDir.DIRECTORY_SEPARATOR.$this->cacheKey($row).'.json';

        if (! File::exists($path)) {
            return ['status' => 'missing', 'result' => null, 'error' => ''];
        }

        $data = json_decode((string) File::get($path), true);

        if (! is_array($data)) {
            return ['status' => 'missing', 'result' => null, 'error' => 'cache tidak terbaca'];
        }

        // Kompatibilitas cache lama: file berisi array hasil service langsung.
        if (array_key_exists('icd10_suggestions', $data) || array_key_exists('subjective_text', $data)) {
            return ['status' => 'ok', 'result' => $data, 'error' => ''];
        }

        return [
            'status' => (string) ($data['status'] ?? 'ok'),
            'result' => is_array($data['result'] ?? null) ? $data['result'] : null,
            'error' => (string) ($data['error'] ?? ''),
        ];
    }

    /**
     * @param  array<string, string>  $row
     */
    public function writeCache(string $cacheDir, array $row, string $status, ?array $result = null, string $error = ''): void
    {
        File::ensureDirectoryExists($cacheDir);
        $path = $cacheDir.DIRECTORY_SEPARATOR.$this->cacheKey($row).'.json';

        File::put($path, json_encode([
            'status' => $status,
            'result' => $result,
            'error' => $error,
            'model' => config('medscribe.openrouter.model'),
            'cached_at' => now()->toDateTimeString(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Ubah satu kode menjadi bentuk baku (huruf besar, tanpa spasi pinggir).
     */
    public function normalisasiKode(mixed $kode): string
    {
        return strtoupper(trim((string) $kode));
    }

    /**
     * @param  array<string, string>  $row
     * @return array<int, string>
     */
    public function groundTruth(array $row): array
    {
        return collect(explode('|', (string) ($row['icd10'] ?? '')))
            ->map(fn ($code) => $this->normalisasiKode($code))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Himpunan seluruh kode katalog aktif (untuk statistik cakupan).
     *
     * @return array<string, bool>
     */
    public function catalogSet(): array
    {
        return Icd10::query()
            ->pluck('kode_icd10')
            ->map(fn ($code) => $this->normalisasiKode($code))
            ->filter()
            ->flip()
            ->map(fn () => true)
            ->all();
    }

    /**
     * @return array<string, bool>
     */
    public function anchorSet(): array
    {
        return array_fill_keys(Icd10Catalog::KODE_ANCHOR, true);
    }

    /**
     * Susun satu record evaluasi dari cache (tanpa memanggil API).
     *
     * @param  array<string, string>  $row
     * @param  array<string, bool>  $catalogSet
     * @param  array<string, bool>  $anchorSet
     * @return array<string, mixed>
     */
    public function record(array $row, string $cacheDir, array $catalogSet, array $anchorSet): array
    {
        $gtCodes = $this->groundTruth($row);
        $cache = $this->readCache($cacheDir, $row);

        $record = [
            'encounter_id' => trim((string) ($row['encounter_id'] ?? '')),
            'dataset' => trim((string) ($row['dataset'] ?? '')),
            'source_file' => trim((string) ($row['source_file'] ?? '')),
            'patient_age' => trim((string) ($row['patient_age'] ?? '')),
            'patient_gender' => trim((string) ($row['patient_gender'] ?? '')),
            'gt_codes' => $gtCodes,
            'gt_count' => count($gtCodes),
            'gt_in_catalog' => count(array_filter($gtCodes, fn (string $code) => isset($catalogSet[$code]))),
            'gt_in_anchor' => count(array_filter($gtCodes, fn (string $code) => isset($anchorSet[$code]))),
            'predicted_primary' => '',
            'predicted_all' => [],
            'matched_codes' => [],
            'is_correct' => false,
            'primary_is_correct' => false,
            'status' => 'pending',
            'error' => '',
        ];

        if ($cache['status'] === 'missing') {
            $record['status'] = 'pending';
            $record['error'] = is_string($cache['error']) ? $cache['error'] : '';

            return $record;
        }

        if ($cache['status'] === 'error') {
            $record['status'] = 'error';
            $record['error'] = $cache['error'];

            return $record;
        }

        $result = $cache['result'] ?? [];
        $primary = $this->normalisasiKode($result['kode_icd10'] ?? '');

        $predictedAll = collect($result['icd10_suggestions'] ?? [])
            ->map(fn ($item) => $this->normalisasiKode(is_array($item) ? ($item['code'] ?? '') : $item))
            ->filter()
            ->unique()
            ->values()
            ->all();

        // Pastikan kode utama (yang tampil di field ICD-10) ikut dinilai.
        if ($primary !== '' && ! in_array($primary, $predictedAll, true)) {
            array_unshift($predictedAll, $primary);
        }

        $gtSet = array_fill_keys($gtCodes, true);
        $matched = array_values(array_filter($predictedAll, fn (string $code) => isset($gtSet[$code])));

        return array_merge($record, [
            'predicted_primary' => $primary,
            'predicted_all' => $predictedAll,
            'matched_codes' => $matched,
            'is_correct' => $matched !== [],
            'primary_is_correct' => $primary !== '' && isset($gtSet[$primary]),
            'status' => 'ok',
            'error' => '',
        ]);
    }

    /**
     * Nilai semua baris dalam scope tertentu dan hasilkan ringkasan + laporan.
     *
     * @param  array<int, array<string, string>>  $rows
     * @param  array<string, mixed>  $meta
     * @return array{records: array<int, array<string, mixed>>, summary: array<string, mixed>, report: string, predictions_csv: string}
     */
    public function scoreRows(array $rows, string $cacheDir, array $meta): array
    {
        $catalogSet = $this->catalogSet();
        $anchorSet = $this->anchorSet();

        $records = array_map(
            fn (array $row) => $this->record($row, $cacheDir, $catalogSet, $anchorSet),
            $rows,
        );

        $summary = $this->summarize($records, $meta, $catalogSet, $anchorSet);

        return [
            'records' => $records,
            'summary' => $summary,
            'report' => $this->buildReport($summary),
            'predictions_csv' => $this->buildPredictionsCsv($records),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     * @param  array<string, mixed>  $meta
     * @param  array<string, bool>  $catalogSet
     * @param  array<string, bool>  $anchorSet
     * @return array<string, mixed>
     */
    private function summarize(array $records, array $meta, array $catalogSet, array $anchorSet): array
    {
        $okRecords = array_values(array_filter($records, fn (array $r) => $r['status'] === 'ok'));
        $errors = count(array_filter($records, fn (array $r) => $r['status'] === 'error'));
        $pending = count(array_filter($records, fn (array $r) => $r['status'] === 'pending'));

        $correct = count(array_filter($okRecords, fn (array $r) => $r['is_correct']));
        $primaryCorrect = count(array_filter($okRecords, fn (array $r) => $r['primary_is_correct']));
        $denominator = count($okRecords);

        $uniqueGt = [];
        foreach ($records as $record) {
            foreach ($record['gt_codes'] as $code) {
                $uniqueGt[$code] = true;
            }
        }

        $gtInCatalog = count(array_filter(array_keys($uniqueGt), fn (string $code) => isset($catalogSet[$code])));
        $gtInAnchor = count(array_filter(array_keys($uniqueGt), fn (string $code) => isset($anchorSet[$code])));

        $byDataset = $this->groupStats($records, fn (array $r) => $r['dataset'] !== '' ? $r['dataset'] : 'unknown');
        $byLabelCount = $this->groupStats($records, fn (array $r) => $r['gt_count'] >= 3 ? '3+' : (string) $r['gt_count']);
        ksort($byLabelCount);

        $incorrect = array_values(array_map(fn (array $r) => [
            'encounter_id' => $r['encounter_id'],
            'dataset' => $r['dataset'],
            'gt_codes' => $r['gt_codes'],
            'predicted_primary' => $r['predicted_primary'],
            'predicted_all' => $r['predicted_all'],
        ], array_filter($okRecords, fn (array $r) => ! $r['is_correct'])));

        $unscored = array_values(array_map(fn (array $r) => [
            'encounter_id' => $r['encounter_id'],
            'dataset' => $r['dataset'],
            'gt_codes' => $r['gt_codes'],
            'status' => $r['status'],
            'error' => $r['error'],
        ], array_filter($records, fn (array $r) => $r['status'] !== 'ok')));

        return array_merge($meta, [
            'coverage' => [
                'unique_gt_codes' => count($uniqueGt),
                'unique_gt_in_catalog' => $gtInCatalog,
                'unique_gt_in_anchor' => $gtInAnchor,
                'catalog_total_codes' => count($catalogSet),
                'anchor_total_codes' => count($anchorSet),
            ],
            'overall' => [
                'scope' => count($records),
                'evaluated' => $denominator,
                'correct' => $correct,
                'accuracy' => $denominator > 0 ? round($correct / $denominator, 4) : 0.0,
                'primary_correct' => $primaryCorrect,
                'primary_accuracy' => $denominator > 0 ? round($primaryCorrect / $denominator, 4) : 0.0,
                'errors' => $errors,
                'pending' => $pending,
            ],
            'per_dataset' => $byDataset,
            'by_gt_label_count' => $byLabelCount,
            'incorrect_rows' => $incorrect,
            'unscored_rows' => $unscored,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     * @param  callable(array<string, mixed>): string  $keyResolver
     * @return array<string, array<string, mixed>>
     */
    private function groupStats(array $records, callable $keyResolver): array
    {
        $groups = [];

        foreach ($records as $record) {
            $key = $keyResolver($record);
            $groups[$key]['scope'] = ($groups[$key]['scope'] ?? 0) + 1;
            $groups[$key]['evaluated'] = ($groups[$key]['evaluated'] ?? 0) + ($record['status'] === 'ok' ? 1 : 0);
            $groups[$key]['correct'] = ($groups[$key]['correct'] ?? 0) + ($record['is_correct'] ? 1 : 0);
            $groups[$key]['primary_correct'] = ($groups[$key]['primary_correct'] ?? 0) + ($record['primary_is_correct'] ? 1 : 0);
            $groups[$key]['errors'] = ($groups[$key]['errors'] ?? 0) + ($record['status'] === 'error' ? 1 : 0);
            $groups[$key]['pending'] = ($groups[$key]['pending'] ?? 0) + ($record['status'] === 'pending' ? 1 : 0);
        }

        foreach ($groups as $key => $stats) {
            $groups[$key]['accuracy'] = $stats['evaluated'] > 0
                ? round($stats['correct'] / $stats['evaluated'], 4)
                : 0.0;
            $groups[$key]['primary_accuracy'] = $stats['evaluated'] > 0
                ? round($stats['primary_correct'] / $stats['evaluated'], 4)
                : 0.0;
        }

        return $groups;
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     */
    private function buildPredictionsCsv(array $records): string
    {
        $handle = fopen('php://temp', 'r+');

        fputcsv($handle, [
            'encounter_id', 'dataset', 'source_file', 'patient_age', 'patient_gender',
            'gt_codes', 'gt_count', 'predicted_primary', 'predicted_all', 'matched_codes',
            'is_correct', 'primary_is_correct', 'status', 'error',
        ]);

        foreach ($records as $record) {
            fputcsv($handle, [
                $record['encounter_id'],
                $record['dataset'],
                $record['source_file'],
                $record['patient_age'],
                $record['patient_gender'],
                implode('|', $record['gt_codes']),
                $record['gt_count'],
                $record['predicted_primary'],
                implode('|', $record['predicted_all']),
                implode('|', $record['matched_codes']),
                $record['is_correct'] ? '1' : '0',
                $record['primary_is_correct'] ? '1' : '0',
                $record['status'],
                $record['error'],
            ]);
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    public function buildReport(array $summary): string
    {
        $overall = $summary['overall'];
        $coverage = $summary['coverage'];

        $lines = [];
        $lines[] = '# Evaluasi Baseline ICD-10 (MedScribe AI)';
        $lines[] = '';
        $lines[] = '- File dataset: `'.$summary['file'].'`';
        $lines[] = '- Model: `'.$summary['model'].'` (driver: `'.$summary['driver'].'`)';
        $lines[] = '- Dibuat: '.($summary['scored_at'] ?? now()->toDateTimeString());
        $lines[] = '- Aturan benar (utama): **salah satu kode ICD-10 yang tampil di aplikasi muncul di CSV**.';
        $lines[] = '  Tidak perlu mencocokkan seluruh kode ground truth.';
        $lines[] = '';
        $lines[] = '## Ringkasan';
        $lines[] = '';
        $lines[] = '| Metrik | Nilai |';
        $lines[] = '| --- | --- |';
        $lines[] = '| Baris dalam scope | '.$overall['scope'].' |';
        $lines[] = '| Baris terskor (ok) | '.$overall['evaluated'].' |';
        $lines[] = '| Benar (salah satu saran tampil) | '.$overall['correct'].' |';
        $lines[] = '| **Akurasi (salah satu saran)** | **'.number_format($overall['accuracy'] * 100, 2).'%** |';
        $lines[] = '| Benar (kode utama saja) | '.$overall['primary_correct'].' |';
        $lines[] = '| Akurasi (kode utama saja) | '.number_format($overall['primary_accuracy'] * 100, 2).'% |';
        $lines[] = '| Error panggilan | '.$overall['errors'].' |';
        $lines[] = '| Belum diproses (pending) | '.$overall['pending'].' |';
        $lines[] = '';
        $lines[] = '## Cakupan kode ground truth';
        $lines[] = '';
        $lines[] = '| Metrik | Nilai |';
        $lines[] = '| --- | --- |';
        $lines[] = '| Kode GT unik | '.$coverage['unique_gt_codes'].' |';
        $lines[] = '| GT ada di katalog ('.$coverage['catalog_total_codes'].' kode) | '.$coverage['unique_gt_in_catalog'].' |';
        $lines[] = '| GT ada di KODE_ANCHOR ('.$coverage['anchor_total_codes'].' kode) | '.$coverage['unique_gt_in_anchor'].' |';
        $lines[] = '';
        $lines[] = '## Per dataset';
        $lines[] = '';
        $lines[] = '| Dataset | Scope | Ok | Benar | Akurasi | Benar (utama) | Error | Pending |';
        $lines[] = '| --- | --- | --- | --- | --- | --- | --- | --- |';
        foreach ($summary['per_dataset'] as $dataset => $stats) {
            $lines[] = sprintf(
                '| %s | %d | %d | %d | %s%% | %d | %d | %d |',
                $dataset,
                $stats['scope'],
                $stats['evaluated'],
                $stats['correct'],
                number_format($stats['accuracy'] * 100, 2),
                $stats['primary_correct'],
                $stats['errors'],
                $stats['pending'],
            );
        }
        $lines[] = '';
        $lines[] = '## Berdasarkan jumlah kode GT';
        $lines[] = '';
        $lines[] = '| Jumlah kode GT | Ok | Benar | Akurasi |';
        $lines[] = '| --- | --- | --- | --- |';
        foreach ($summary['by_gt_label_count'] as $bucket => $stats) {
            $lines[] = sprintf(
                '| %s | %d | %d | %s%% |',
                $bucket,
                $stats['evaluated'],
                $stats['correct'],
                number_format($stats['accuracy'] * 100, 2),
            );
        }
        $lines[] = '';
        $lines[] = '## Baris yang salah ('.$overall['evaluated'].' terskor)';
        $lines[] = '';
        $lines[] = '| Encounter | Dataset | GT | Prediksi utama | Semua saran |';
        $lines[] = '| --- | --- | --- | --- | --- |';
        foreach ($summary['incorrect_rows'] as $row) {
            $lines[] = sprintf(
                '| %s | %s | %s | %s | %s |',
                $row['encounter_id'],
                $row['dataset'],
                implode(', ', $row['gt_codes']),
                $row['predicted_primary'] !== '' ? $row['predicted_primary'] : '-',
                implode(', ', $row['predicted_all']) ?: '-',
            );
        }
        $lines[] = '';
        $lines[] = '## Baris belum terskor ('.$overall['errors'].' error, '.$overall['pending'].' pending)';
        $lines[] = '';
        $lines[] = '| Encounter | Dataset | GT | Status | Error |';
        $lines[] = '| --- | --- | --- | --- | --- |';
        foreach ($summary['unscored_rows'] as $row) {
            $lines[] = sprintf(
                '| %s | %s | %s | %s | %s |',
                $row['encounter_id'],
                $row['dataset'],
                implode(', ', $row['gt_codes']),
                $row['status'],
                $row['error'] !== '' ? mb_substr($row['error'], 0, 120) : '-',
            );
        }
        $lines[] = '';
        $lines[] = '> Catatan: akurasi exact-code dipengaruhi mismatch sistem kode. Dataset memakai ICD-10-CM';
        $lines[] = '> (mis. F32.A, M25.561, S33.5XXA) sedangkan aplikasi memakai katalog WHO/SATUSEHAT + ICD-IM';
        $lines[] = '> dan prompt hanya mengizinkan kode dari KODE_ANCHOR. Lihat tabel cakupan di atas untuk konteks.';

        return implode("\n", $lines)."\n";
    }
}
