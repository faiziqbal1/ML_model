<?php

namespace App\Services;

use App\Exceptions\ResourceLimitException;
use App\Exceptions\SpreadsheetValidationException;
use App\Support\XlsxZipPreflight;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class DatasetAnalysisService
{
    // Conservative shared limits; 20 MiB byte cap remains in StoreDatasetRequest/Python.
    public const MAX_ROWS = 250000;

    public const MAX_COLUMNS = 1000;

    public const MAX_CELLS = 1000000;

    public function analyze(string $path): array
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $isSpreadsheet = in_array($extension, ['xlsx', 'xls'], true);

        try {
            if ($extension === 'csv') {
                $rows = $this->readCsv($path);
            } else {
                $rows = $this->readSpreadsheet($path);
            }
        } catch (SpreadsheetValidationException $error) {
            throw $error;
        } catch (HttpException $error) {
            throw $error;
        } catch (Throwable) {
            if ($isSpreadsheet) {
                throw SpreadsheetValidationException::withMessages([
                    'file' => $extension === 'xlsx'
                        ? 'The XLSX workbook could not be safely validated.'
                        : 'The XLS workbook could not be safely validated.',
                ]);
            }

            return $this->emptyAnalysis([[
                'scope' => 'dataset',
                'message' => 'The file could not be read for inspection. The original file has been preserved.',
            ]]);
        }

        return $this->analyzeRows($rows);
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<int, array{scope: string, message: string, column?: string}>  $initialWarnings
     */
    private function analyzeRows(array $rows, array $initialWarnings = []): array
    {
        $rows = array_values($rows);

        if ($rows === []) {
            return $this->emptyAnalysis(array_merge($initialWarnings, [[
                'scope' => 'dataset',
                'message' => 'No rows or columns were detected.',
            ]]));
        }

        $header = array_values($rows[0] ?? []);
        $columnCount = count($header);
        $this->enforceRowColumnCellLimits(max(0, count($rows) - 1), $columnCount, max(0, count($rows) - 1) * $columnCount);
        $columnNames = array_map(fn ($column) => trim((string) $column), $header);
        if ($columnNames !== [] && isset($columnNames[0])) {
            $columnNames[0] = preg_replace('/^\xEF\xBB\xBF/', '', $columnNames[0]) ?? $columnNames[0];
        }

        $warnings = $initialWarnings;

        if ($columnCount === 0) {
            return $this->emptyAnalysis(array_merge($warnings, [[
                'scope' => 'dataset',
                'message' => 'No columns were detected.',
            ]]));
        }

        $uniqueColumnNames = array_unique($columnNames, SORT_STRING);
        if (count($uniqueColumnNames) !== $columnCount) {
            $warnings[] = [
                'scope' => 'dataset',
                'message' => 'Duplicate column names were detected; review headers before training.',
            ];
        }

        $dataRows = array_values(array_filter(array_slice($rows, 1), fn ($row) => ! $this->isBlankRow($row)));
        $rowCount = count($dataRows);
        $invalidRowCount = 0;
        $normalizedRows = [];

        foreach ($dataRows as $row) {
            $row = array_values((array) $row);
            if (count($row) !== $columnCount) {
                $invalidRowCount++;
            }
            $normalizedRows[] = array_pad(array_slice($row, 0, $columnCount), $columnCount, null);
        }

        if ($rowCount === 0) {
            $warnings[] = [
                'scope' => 'dataset',
                'message' => 'The dataset has headers but no data rows.',
            ];
        }
        if ($invalidRowCount > 0) {
            $warnings[] = [
                'scope' => 'dataset',
                'message' => $invalidRowCount.' row(s) have a different number of columns than the header.',
            ];
        }

        $columnInfo = [];
        $dataTypes = [];
        $missingValues = [];
        $missingTotal = 0;

        for ($index = 0; $index < $columnCount; $index++) {
            $name = $columnNames[$index] !== '' ? $columnNames[$index] : 'column_'.($index + 1);
            $values = array_map(fn ($row) => $row[$index] ?? null, $normalizedRows);
            $nonEmpty = array_values(array_filter($values, fn ($value) => ! $this->isEmptyValue($value)));
            $missingCount = count($values) - count($nonEmpty);
            $missingValues[$name] = $missingCount;
            $missingTotal += $missingCount;

            $uniqueCount = count($this->uniqueKeys($nonEmpty));
            $type = $nonEmpty === [] ? 'string' : ($this->allNumeric($nonEmpty) ? 'numeric' : 'string');
            $dataTypes[$name] = $type;

            $info = [
                'name' => $name,
                'type' => $type,
                'missing_count' => $missingCount,
                'missing' => $missingCount,
                'unique_count' => $uniqueCount,
                'sample_values' => array_slice($this->sampleValues($nonEmpty), 0, 5),
            ];

            if ($type === 'numeric') {
                $numbers = array_map(fn ($value) => (float) trim((string) $value), $nonEmpty);
                $info['numeric_count'] = count($numbers);
                $info['min'] = $numbers === [] ? null : min($numbers);
                $info['max'] = $numbers === [] ? null : max($numbers);
                $info['mean'] = $numbers === [] ? null : array_sum($numbers) / count($numbers);
            } else {
                $info['top_values'] = $this->topValues($nonEmpty);
            }

            $columnInfo[] = $info;

            if ($rowCount > 0 && $missingCount === $rowCount) {
                $warnings[] = [
                    'scope' => 'column',
                    'column' => $name,
                    'message' => 'All values are missing.',
                ];
            } elseif ($missingCount > 0) {
                $warnings[] = [
                    'scope' => 'column',
                    'column' => $name,
                    'message' => $missingCount.' missing value(s).',
                ];
            }

            if ($rowCount > 0 && $uniqueCount === 1) {
                $warnings[] = [
                    'scope' => 'column',
                    'column' => $name,
                    'message' => 'Constant column; it may not help training.',
                ];
            }
        }

        $duplicateRows = $this->duplicateRowCount($normalizedRows);
        if ($duplicateRows > 0) {
            $warnings[] = [
                'scope' => 'dataset',
                'message' => $duplicateRows.' duplicate record(s) detected; no rows have been removed.',
            ];
        }

        $previewRows = array_slice($normalizedRows, 0, 10);
        $preview = array_map(
            fn (array $row) => array_combine($columnNames, $row),
            $previewRows,
        );

        return [
            'row_count' => $rowCount,
            'column_count' => $columnCount,
            'columns' => $columnNames,
            'column_info' => $columnInfo,
            'data_types' => $dataTypes,
            'missing_values' => $missingValues,
            'missing_total' => $missingTotal,
            'duplicate_rows' => $duplicateRows,
            'duplicate_records' => $duplicateRows,
            'invalid_rows' => $invalidRowCount,
            'preview' => $preview,
            'preview_rows' => $previewRows,
            'quality_warnings' => array_values($warnings),
        ];
    }

    /**
     * @param  array<int, array{scope: string, message: string, column?: string}>  $warnings
     */
    private function emptyAnalysis(array $warnings = []): array
    {
        return [
            'row_count' => 0,
            'column_count' => 0,
            'columns' => [],
            'column_info' => [],
            'missing_values' => [],
            'missing_total' => 0,
            'duplicate_rows' => 0,
            'duplicate_records' => 0,
            'invalid_rows' => 0,
            'preview' => [],
            'preview_rows' => [],
            'data_types' => [],
            'quality_warnings' => array_values($warnings),
        ];
    }

    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'r');
        $rows = [];

        if ($handle === false) {
            return [];
        }

        try {
            // Constant-memory first pass rejects excessive input before collecting any output array.
            $this->scanCsvLimits($handle);
            rewind($handle);
            while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                if ($this->isBlankRow($row)) {
                    continue;
                }
                $rows[] = array_map(fn ($value) => $value, $row);
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }

    /** @param resource $handle */
    private function scanCsvLimits(mixed $handle): void
    {
        $header = null;
        $dataRowCount = 0;
        $columnCount = 0;
        $cellCount = 0;

        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            $rowCellCount = count($row);
            if ($header === null) {
                $header = $row;
                $columnCount = $rowCellCount;
                $cellCount = $rowCellCount;
                $this->enforceRowColumnCellLimits(0, $columnCount, $cellCount);
            } else {
                $cellCount += $rowCellCount;
                if (! $this->isBlankRow($row)) {
                    $dataRowCount++;
                }
            }
            $this->enforceRowColumnCellLimits($dataRowCount, max($columnCount, $rowCellCount), $cellCount);
        }
    }

    private function readSpreadsheet(string $path): array
    {
        $isXlsx = strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'xlsx';

        if ($isXlsx) {
            if (! class_exists(\ZipArchive::class)) {
                throw SpreadsheetValidationException::withMessages(['file' => 'The XLSX workbook could not be safely validated.']);
            }
            // Milestone 11.3.2: preflight archive before PhpSpreadsheet loads it; retain PhpSpreadsheet XXE protections.
            (new XlsxZipPreflight)->validate($path);
        }

        try {
            // Never fall back to CSV/XML/HTML readers for a file declared as XLS or XLSX.
            $readerType = $isXlsx ? IOFactory::READER_XLSX : IOFactory::READER_XLS;
            $reader = IOFactory::createReaderForFile($path, [$readerType]);
            // Never calculate/execute uploaded formulas during ingestion.
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($path);
            $sheet = $spreadsheet->getActiveSheet();
            $highestRow = max(1, $sheet->getHighestRow());
            $highestColumn = max(1, Coordinate::columnIndexFromString($sheet->getHighestColumn()));
            $dataRowCount = max(0, $highestRow - 1);
            // Conservative range checks before materializing the full worksheet array; count all worksheet cells.
            $this->enforceRowColumnCellLimits($dataRowCount, $highestColumn, $highestRow * $highestColumn);

            // calculateFormulas=false explicitly; cached formula values are not trusted.
            return array_values($sheet->toArray(null, false, true));
        } catch (Throwable $error) {
            if ($error instanceof HttpException) {
                throw $error;
            }
            if ($isXlsx) {
                throw SpreadsheetValidationException::withMessages(['file' => 'The XLSX workbook could not be safely validated.']);
            }

            throw $error;
        }
    }

    private function enforceRowColumnCellLimits(int $rowCount, int $columnCount, int $cellCount): void
    {
        if ($rowCount > self::MAX_ROWS) {
            throw new ResourceLimitException('The dataset exceeds the '.self::MAX_ROWS.'-row limit.');
        }
        if ($columnCount > self::MAX_COLUMNS) {
            throw new ResourceLimitException('The dataset exceeds the '.self::MAX_COLUMNS.'-column limit.');
        }
        if ($cellCount > self::MAX_CELLS) {
            throw new ResourceLimitException('The dataset exceeds the '.self::MAX_CELLS.'-cell limit.');
        }
    }

    private function isBlankRow(mixed $row): bool
    {
        if (! is_array($row)) {
            return trim((string) $row) === '';
        }

        foreach ($row as $value) {
            if (! $this->isEmptyValue($value)) {
                return false;
            }
        }

        return true;
    }

    private function isEmptyValue(mixed $value): bool
    {
        return $value === null || trim((string) $value) === '';
    }

    /**
     * @param  array<int, mixed>  $values
     */
    private function allNumeric(array $values): bool
    {
        foreach ($values as $value) {
            if (! is_numeric(trim((string) $value))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array<string, true>
     */
    private function uniqueKeys(array $values): array
    {
        $keys = [];
        foreach ($values as $value) {
            if (is_numeric(trim((string) $value))) {
                $key = 'n:'.(float) trim((string) $value);
            } else {
                $key = 's:'.mb_strtolower(trim((string) $value));
            }
            $keys[(string) $key] = true;
        }

        return $keys;
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array<int, string>
     */
    private function sampleValues(array $values): array
    {
        $samples = [];
        $seen = [];
        foreach ($values as $value) {
            $text = $this->displayValue($value);
            $key = mb_strtolower($text);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $samples[] = $text;
        }

        return $samples;
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array<int, array{value: string, count: int}>
     */
    private function topValues(array $values): array
    {
        $counts = [];
        foreach ($values as $value) {
            $text = $this->displayValue($value);
            $counts[$text] = ($counts[$text] ?? 0) + 1;
        }
        arsort($counts);

        $top = [];
        foreach (array_slice($counts, 0, 5, true) as $value => $count) {
            $top[] = ['value' => (string) $value, 'count' => $count];
        }

        return $top;
    }

    private function displayValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return '';
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function duplicateRowCount(array $rows): int
    {
        $seen = [];
        $duplicates = 0;

        foreach ($rows as $row) {
            $signature = json_encode($row);
            if ($signature === false) {
                continue;
            }
            if (isset($seen[$signature])) {
                $duplicates++;

                continue;
            }
            $seen[$signature] = true;
        }

        return $duplicates;
    }
}
