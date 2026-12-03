<?php

namespace App\Support;

use App\Exceptions\SpreadsheetValidationException;
use ZipArchive;

class XlsxZipPreflight
{
    // Conservative, clearly documented defaults; constructor arguments allow smaller limits in controlled callers/tests.
    public const MAX_ZIP_ENTRY_COUNT = 1000;

    public const MAX_ENTRY_UNCOMPRESSED_BYTES = 16 * 1024 * 1024;

    public const MAX_TOTAL_UNCOMPRESSED_BYTES = 64 * 1024 * 1024;

    public const MAX_COMPRESSION_RATIO = 100;

    public const MAX_WORKBOOK_XML_BYTES = 2 * 1024 * 1024;

    public const MAX_WORKSHEET_XML_BYTES = 8 * 1024 * 1024;

    public const MAX_WORKSHEETS = 50;

    public function __construct(
        private readonly int $maxZipEntryCount = self::MAX_ZIP_ENTRY_COUNT,
        private readonly int $maxEntryUncompressedBytes = self::MAX_ENTRY_UNCOMPRESSED_BYTES,
        private readonly int $maxTotalUncompressedBytes = self::MAX_TOTAL_UNCOMPRESSED_BYTES,
        private readonly int $maxCompressionRatio = self::MAX_COMPRESSION_RATIO,
        private readonly int $maxWorkbookXmlBytes = self::MAX_WORKBOOK_XML_BYTES,
        private readonly int $maxWorksheetXmlBytes = self::MAX_WORKSHEET_XML_BYTES,
        private readonly int $maxWorksheets = self::MAX_WORKSHEETS,
    ) {}

    public function validate(string $path): void
    {
        $zip = new ZipArchive;
        $opened = $zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS);
        if ($opened !== true) {
            $this->reject();
        }

        try {
            $entryCount = $zip->numFiles;
            if ($entryCount < 1 || $entryCount > $this->maxZipEntryCount) {
                $this->reject();
            }

            $names = [];
            $totalUncompressed = 0;
            for ($index = 0; $index < $entryCount; $index++) {
                $stats = $zip->statIndex($index);
                if (! is_array($stats) || ! is_string($stats['name'] ?? null)) {
                    $this->reject();
                }

                $name = $stats['name'];
                $names[] = $name;
                if ($name === '' || str_contains($name, "\0")) {
                    $this->reject();
                }

                $size = $this->nonNegativeInteger($stats['size'] ?? null);
                $compressedSize = $this->nonNegativeInteger($stats['comp_size'] ?? null);
                $totalUncompressed += $size;
                if ($totalUncompressed > $this->maxTotalUncompressedBytes || $size > $this->maxEntryUncompressedBytes) {
                    $this->reject();
                }

                // Encrypted members cannot be inspected safely without credentials.
                if (isset($stats['encryption_method']) && $stats['encryption_method'] !== ZipArchive::EM_NONE) {
                    $this->reject();
                }
                if ($this->isEncryptedFlag($stats)) {
                    $this->reject();
                }

                $isDirectory = str_ends_with($name, '/');
                if ($isDirectory) {
                    continue;
                }

                if ($size > 0 && ($compressedSize === 0 || ($size / max(1, $compressedSize)) > $this->maxCompressionRatio)) {
                    $this->reject();
                }

                // Read at most one byte from each member; never extract the archive or trust compressed size alone.
                if ($zip->getFromIndex($index, 1) === false) {
                    $this->reject();
                }
            }

            foreach (['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels'] as $required) {
                if (! in_array($required, $names, true)) {
                    $this->reject();
                }
            }

            $workbookXml = $zip->getFromName('xl/workbook.xml', $this->maxWorkbookXmlBytes + 1);
            if (! is_string($workbookXml) || strlen($workbookXml) > $this->maxWorkbookXmlBytes) {
                $this->reject();
            }
            if (($stats = $zip->statName('xl/workbook.xml')) === false || $this->nonNegativeInteger($stats['size'] ?? null) > $this->maxWorkbookXmlBytes) {
                $this->reject();
            }

            $worksheetNames = array_values(array_filter(
                $names,
                static fn (string $name): bool => str_starts_with($name, 'xl/worksheets/')
                    && str_ends_with($name, '.xml')
                    && ! str_contains(substr($name, strlen('xl/worksheets/')), '/'),
            ));
            if ($worksheetNames === [] || count($worksheetNames) > $this->maxWorksheets) {
                $this->reject();
            }

            preg_match_all('/<(?:[A-Za-z_][\w.-]*:)?sheet(?:\s|>)/', $workbookXml, $matches);
            if (count($matches[0]) > $this->maxWorksheets) {
                $this->reject();
            }

            foreach ($worksheetNames as $worksheetName) {
                $stats = $zip->statName($worksheetName);
                if (
                    $stats === false
                    || $this->nonNegativeInteger($stats['size'] ?? null) > $this->maxWorksheetXmlBytes
                ) {
                    $this->reject();
                }
            }
        } finally {
            $zip->close();
        }
    }

    /** @param array<string, mixed> $stats */
    private function isEncryptedFlag(array $stats): bool
    {
        $flags = $stats['flags'] ?? $stats['encrypted'] ?? null;

        return $flags === true || (is_int($flags) && ($flags & 1) === 1);
    }

    private function nonNegativeInteger(mixed $value): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value)) {
            return (int) $value;
        }

        $this->reject();
    }

    private function reject(): never
    {
        throw SpreadsheetValidationException::withMessages([
            'file' => 'The XLSX workbook could not be safely validated.',
        ]);
    }
}
