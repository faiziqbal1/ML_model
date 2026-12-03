<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Dataset;
use App\Models\Organization;
use App\Models\SavedReport;
use App\Services\OrganizationAccessService;
use App\Support\CsvCell;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ReportController extends Controller
{
    public function __construct(private readonly OrganizationAccessService $access) {}

    public function index(Request $request, Organization $organization)
    {
        $this->authorize($request, $organization, 'view_reports');

        return response()->json(SavedReport::query()
            ->where('organization_id', $organization->id)
            ->orderByDesc('created_at')->get()
            ->map(fn (SavedReport $r) => $this->payload($r)));
    }

    public function store(Request $request, Organization $organization)
    {
        $this->authorize($request, $organization, 'manage_reports');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'source_type' => ['sometimes', 'string', 'max:50', 'in:dataset'],
            'source_id' => ['required', 'uuid'],
            'config' => ['nullable', 'array'],
            'result' => ['nullable', 'array'],
        ]);

        // Only organization-owned sources are supported; organization/source ownership is server-side.
        $sourceType = $validated['source_type'] ?? 'dataset';
        $sourceId = $validated['source_id'];
        abort_unless(
            $sourceType === 'dataset' && Dataset::query()->where('organization_id', $organization->id)->whereKey($sourceId)->exists(),
            422,
            'Source dataset is not available in this organization.',
        );

        $report = SavedReport::query()->create([
            'organization_id' => $organization->id,
            'user_id' => $request->user()->id,
            'name' => $validated['name'],
            'source_type' => $sourceType,
            'source_id' => $validated['source_id'] ?? null,
            'config' => $validated['config'] ?? null,
            'result' => $validated['result'] ?? null,
        ]);

        return response()->json($this->payload($report->fresh()), 201);
    }

    public function show(Request $request, Organization $organization, string $reportId)
    {
        $this->authorize($request, $organization, 'view_reports');
        $report = SavedReport::query()->where('organization_id', $organization->id)->findOrFail($reportId);

        return response()->json($this->payload($report));
    }

    public function destroy(Request $request, Organization $organization, string $reportId)
    {
        $this->authorize($request, $organization, 'manage_reports');
        $report = SavedReport::query()->where('organization_id', $organization->id)->findOrFail($reportId);
        $report->delete();

        return response()->json(['message' => 'Report deleted.']);
    }

    private function payload(SavedReport $r): array
    {
        return [
            'id' => $r->id, 'name' => $r->name, 'source_type' => $r->source_type, 'source_id' => $r->source_id,
            'config' => $r->config, 'result' => $r->result, 'created_at' => $r->created_at?->toISOString(), 'updated_at' => $r->updated_at?->toISOString(),
        ];
    }

    /** Standalone dataset business report derived from actual file values. */
    public function datasetReport(Request $request, Organization $organization, string $datasetId)
    {
        $this->authorize($request, $organization, 'view_reports');
        $dataset = Dataset::query()->where('organization_id', $organization->id)->findOrFail($datasetId);

        $report = $this->computeDatasetReport($dataset, $organization->name);

        if ($request->query('format') === 'csv') {
            return $this->csvDownload($report);
        }

        return response()->json($report);
    }

    private function computeDatasetReport(Dataset $dataset, string $orgName): array
    {
        $meta = $dataset->metadata ?? [];
        $filePath = $dataset->file_path;
        $rows = [];
        $header = [];
        $disk = Storage::disk('local');
        $safeFilePath = $this->safeDatasetPath($filePath, $disk->path('datasets'));
        if ($safeFilePath !== null && is_file($safeFilePath)) {
            [$header, $rows] = $this->readCsv($safeFilePath);
        }

        $columnNames = $header ?: array_map(fn ($c) => (string) $c, $meta['columns'] ?? []);
        $totalRows = count($rows);
        if ($totalRows === 0) {
            $totalRows = (int) ($meta['row_count'] ?? 0);
        }

        $numeric = [];
        $categorical = [];
        $missing = [];
        $dates = [];
        $n = max(count($rows), 1);
        foreach ($columnNames as $i => $name) {
            $vals = [];
            $miss = 0;
            $numericCount = 0;
            foreach ($rows as $row) {
                $v = $row[$i] ?? null;
                if ($v === null || $v === '' || $v === false) {
                    $miss++;

                    continue;
                }
                $vals[] = $v;
                if (is_numeric((string) $v)) {
                    $numericCount++;
                }
            }
            $missing[$name] = $miss + max(0, $n - count($rows));
            if ($numericCount > 0 && $numericCount >= count($vals) * 0.8 && count($vals) > 0) {
                $nums = array_map(fn ($v) => (float) $v, array_values(array_filter($vals, fn ($v) => is_numeric((string) $v))));
                $sorted = $nums;
                sort($sorted);
                $cnt = count($sorted);
                $numeric[$name] = [
                    'count' => $cnt,
                    'average' => array_sum($sorted) / max(1, $cnt),
                    'min' => $sorted[0] ?? 0,
                    'max' => $sorted[$cnt - 1] ?? 0,
                    'sum' => array_sum($sorted),
                    'median' => $cnt % 2 ? $sorted[intdiv($cnt, 2)] : (($sorted[$cnt / 2 - 1] + $sorted[$cnt / 2]) / 2),
                    'missing' => $miss,
                ];
            } else {
                $freq = [];
                foreach ($vals as $v) {
                    $k = (string) $v;
                    $freq[$k] = ($freq[$k] ?? 0) + 1;
                }
                arsort($freq);
                $categorical[$name] = [
                    'unique' => count($freq),
                    'most_frequent' => array_slice($freq, 0, 5, true),
                    'distribution' => array_slice($freq, 0, 10, true),
                    'missing' => $miss,
                ];
                $ts = 0;
                $sample = '';
                foreach ($vals as $v) {
                    if (strtotime((string) $v) !== false && ! is_numeric((string) $v)) {
                        $ts++;
                        $sample = (string) $v;
                    }
                }
                if ($ts >= count($vals) * 0.8 && count($vals) > 0) {
                    $dates[] = $name;
                }
            }
        }

        $insights = ["{$totalRows} record(s) and ".count($columnNames).' column(s) analyzed.'];
        foreach ($numeric as $name => $s) {
            $insights[] = "Average {$name} = ".round($s['average'], 4).'; range '.round($s['min'], 4).' to '.round($s['max'], 4).'.';
        }
        foreach ($categorical as $name => $s) {
            $top = array_key_first($s['most_frequent']);
            if ($top !== null) {
                $insights[] = "Most frequent {$name}: \"{$top}\".";
            }
        }
        $missingTotal = array_sum($missing);
        if ($missingTotal > 0) {
            $insights[] = "{$missingTotal} missing value(s) across the dataset.";
        }
        $insights[] = 'Descriptive statistics from the selected dataset; not model predictions; no causation inferred.';

        return [
            'report_title' => $dataset->name.' — Dataset Analysis',
            'dataset_name' => $dataset->name,
            'organization_name' => $orgName,
            'generated_at' => now()->toISOString(),
            'records_analyzed' => $totalRows,
            'columns_analyzed' => count($columnNames),
            'analysis_period' => $dates ? 'Date column(s): '.implode(', ', $dates) : 'No usable date column detected.',
            'date_columns' => $dates,
            'column_names' => $columnNames,
            'numeric' => $numeric,
            'categorical' => $categorical,
            'missing' => $missing,
            'missing_total' => $missingTotal,
            'duplicate_rows' => $meta['duplicate_rows'] ?? null,
            'sample' => array_slice($rows ? array_map(fn ($row) => array_combine($columnNames, array_slice(array_pad($row, count($columnNames), null), 0, count($columnNames))), $rows) : ($meta['preview'] ?? []), 0, 10),
            'insights' => $insights,
            'data_available' => $rows !== [] || isset($meta['row_count']),
        ];
    }

    private function safeDatasetPath(mixed $path, string $datasetsRoot): ?string
    {
        if (! is_string($path) || $path === '' || trim($path) !== $path || str_contains($path, "\0")) {
            return null;
        }
        if (! str_starts_with($path, 'datasets/') || preg_match('/%(?![0-9A-Fa-f]{2})/', $path)) {
            return null;
        }

        $decodedPath = $path;
        for ($depth = 0; $depth < 5; $depth++) {
            $nextPath = rawurldecode($decodedPath);
            if ($nextPath === $decodedPath) {
                break;
            }
            $decodedPath = $nextPath;
            if ($depth === 4) {
                return null;
            }
        }
        if (str_contains($decodedPath, "\0") || preg_match('/[\x00-\x1F\x7F]/', $decodedPath)) {
            return null;
        }
        if (! preg_match('//u', $decodedPath) || $decodedPath !== trim($decodedPath) || ! str_starts_with($decodedPath, 'datasets/')) {
            return null;
        }

        $filename = substr($decodedPath, strlen('datasets/'));
        $rawFilename = substr($path, strlen('datasets/'));
        foreach ([$filename, $rawFilename] as $candidateFilename) {
            if (
                $candidateFilename === '' || trim($candidateFilename) === '' || trim($candidateFilename) !== $candidateFilename
                || $candidateFilename === '.' || $candidateFilename === '..' || str_ends_with($candidateFilename, '.')
                || str_contains($candidateFilename, '/') || str_contains($candidateFilename, '\\')
                || preg_match('/[<>:"|?*]/', $candidateFilename)
                || preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.[^.]*)?$/i', $candidateFilename)
                || ! preg_match('//u', $candidateFilename)
            ) {
                return null;
            }
        }

        $canonicalRoot = realpath($datasetsRoot);
        if ($canonicalRoot === false || ! is_dir($canonicalRoot)) {
            return null;
        }
        $candidate = $canonicalRoot.DIRECTORY_SEPARATOR.$rawFilename;
        if (is_link($candidate)) {
            return null;
        }
        $canonicalPath = realpath($candidate);
        if ($canonicalPath === false || ! is_file($canonicalPath)) {
            return null;
        }
        $root = rtrim(str_replace('\\', '/', $canonicalRoot), '/');
        $resolved = str_replace('\\', '/', $canonicalPath);
        if (! str_starts_with(strtolower($resolved), strtolower($root.'/'))) {
            return null;
        }

        return $canonicalPath;
    }

    /** @return array{0: string[], 1: array<int, string[]>} */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'r');
        $header = [];
        $rows = [];
        if ($handle === false) {
            return [[], []];
        }
        if (($h = fgetcsv($handle)) !== false) {
            $header = array_map(fn ($x) => trim((string) $x), $h);
        }
        while (($row = fgetcsv($handle)) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return [$header, $rows];
    }

    private function csvDownload(array $report)
    {
        $cols = $report['column_names'] ?: ['info'];
        $numeric = $report['numeric'];

        return response()->streamDownload(function () use ($cols, $numeric, $report) {
            $out = fopen('php://output', 'wb');
            $writeRow = static fn (array $cells): int|false => fputcsv(
                $out,
                array_map(static fn (mixed $cell): string => CsvCell::sanitize($cell), $cells),
            );
            $writeRow(['Column', 'Type', 'Count', 'Average', 'Min', 'Max', 'Sum', 'Median', 'Missing', 'Unique', 'MostFrequent']);
            foreach ($cols as $name) {
                if (isset($numeric[$name])) {
                    $s = $numeric[$name];
                    $writeRow([$name, 'numeric', $s['count'], $s['average'], $s['min'], $s['max'], $s['sum'], $s['median'], $s['missing'], '', '']);
                } else {
                    $c = $report['categorical'][$name] ?? [];
                    $top = array_key_first($c['most_frequent'] ?? []);
                    $writeRow([$name, 'categorical', '', '', '', '', '', '', $c['missing'] ?? '', $c['unique'] ?? '', $top ?? '']);
                }
            }
            fclose($out);
        }, 'report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function authorize(Request $request, Organization $organization, string $permission): void
    {
        $membership = $this->access->membership($request->user(), $organization);
        abort_unless($membership !== null && $this->access->allows($membership, $permission), 403, 'Access denied.');
    }
}
