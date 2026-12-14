<?php
declare(strict_types=1);

require_once __DIR__ . '/import_provider_contract.php';
require_once __DIR__ . '/portable_export_contract.php';

const MUSEUM_IMPORT_MAX_UPLOAD_BYTES = 15728640;
const MUSEUM_IMPORT_MAX_COLUMNS = 256;
const MUSEUM_IMPORT_MAX_ORDINARY_ROWS = 5001;
const MUSEUM_IMPORT_MAX_GROUPED_ROWS = 30000;
const MUSEUM_IMPORT_MAX_CELL_BYTES = 65535;
const MUSEUM_IMPORT_MAX_CSV_TEXT_BYTES = 67108864;

function museum_import_csv_delimiter(string $firstLine): string
{
    $counts = [
        ',' => substr_count($firstLine, ','),
        ';' => substr_count($firstLine, ';'),
        "\t" => substr_count($firstLine, "\t"),
    ];
    arsort($counts);
    $delimiter = (string)array_key_first($counts);
    return ($counts[$delimiter] ?? 0) > 0 ? $delimiter : ',';
}

function museum_import_validate_cell(string $value): string
{
    if (str_contains($value, "\0")) {
        throw new InvalidArgumentException('The spreadsheet contains a forbidden NUL byte.');
    }
    if (preg_match('//u', $value) !== 1) {
        throw new InvalidArgumentException('The spreadsheet must contain valid UTF-8 text.');
    }
    if (strlen($value) > MUSEUM_IMPORT_MAX_CELL_BYTES) {
        throw new InvalidArgumentException('A spreadsheet cell exceeds the safe 65,535 bytes limit.');
    }
    return $value;
}

function museum_import_redact_url_secrets(string $value): string
{
    return preg_replace_callback(
        '~[a-z][a-z0-9+.-]*://[^\s<>"\']+~iu',
        static function (array $match): string {
            $url = (string)$match[0];
            $schemeEnd = strpos($url, '://');
            $authorityStart = $schemeEnd === false ? 0 : $schemeEnd + 3;
            $authorityLength = strcspn(substr($url, $authorityStart), '/?#');
            $authority = substr($url, $authorityStart, $authorityLength);
            return str_contains($authority, '@') || strpbrk($url, '?#') !== false
                ? '[redacted-url]'
                : $url;
        },
        $value
    ) ?? '[redacted-url]';
}

function museum_import_safe_csv_cell(string $value): string
{
    $probe = preg_replace('/^[\p{Z}\p{C}]*/u', '', $value);
    if (!is_string($probe)) {
        $probe = ltrim($value, "\x00..\x20");
    }
    return preg_match('/^(?:[=+\-@]|\x{FF1D}|\x{FF0B}|\x{FF0D}|\x{FF20})/u', $probe) === 1
        ? "'" . $value
        : $value;
}

function museum_import_artwork_snapshot(array $row): array
{
    $snapshot = [];
    foreach ($row as $column => $value) {
        if (!is_string($column) || (!is_scalar($value) && $value !== null)) {
            throw new RuntimeException('The imported artwork snapshot is invalid.');
        }
        $snapshot[$column] = $value === null ? null : (string)$value;
    }
    ksort($snapshot);
    return $snapshot;
}

function museum_import_artwork_snapshot_matches(array $artwork, mixed $expected): bool
{
    return is_array($expected)
        && museum_import_artwork_snapshot($artwork) === museum_import_artwork_snapshot($expected);
}

/**
 * @return list<list<string>>
 */
function museum_import_read_csv(string $path, string $matrixRowId): array
{
    $provider = museum_import_provider($matrixRowId);
    $size = filesize($path);
    if (!is_int($size) || $size < 1 || $size > MUSEUM_IMPORT_MAX_UPLOAD_BYTES) {
        throw new InvalidArgumentException('The spreadsheet must be 15 MB or smaller.');
    }

    $stream = fopen($path, 'rb');
    if ($stream === false) {
        throw new RuntimeException('The spreadsheet could not be opened.');
    }

    try {
        $firstLine = fgets($stream, 65536);
        if (!is_string($firstLine)) {
            throw new InvalidArgumentException('The spreadsheet is empty.');
        }
        $delimiter = museum_import_csv_delimiter($firstLine);
        rewind($stream);

        $physicalLimit = $provider['parser_profile'] === 'grouped'
            ? MUSEUM_IMPORT_MAX_GROUPED_ROWS
            : MUSEUM_IMPORT_MAX_ORDINARY_ROWS;
        $rows = [];
        $decodedBytes = 0;
        while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            if (count($rows) >= $physicalLimit) {
                $message = number_format($physicalLimit);
                throw new InvalidArgumentException("The spreadsheet exceeds the safe {$message} physical rows limit.");
            }
            if (count($row) > MUSEUM_IMPORT_MAX_COLUMNS) {
                throw new InvalidArgumentException('The spreadsheet exceeds the safe 256 columns limit.');
            }
            $validated = [];
            foreach ($row as $cell) {
                $value = museum_import_validate_cell((string)$cell);
                $decodedBytes += strlen($value);
                if ($decodedBytes > MUSEUM_IMPORT_MAX_CSV_TEXT_BYTES) {
                    throw new InvalidArgumentException('The CSV expands beyond the safe 64 MB decoded-text limit.');
                }
                $validated[] = $value;
            }
            $rows[] = $validated;
        }
        if (!feof($stream)) {
            throw new InvalidArgumentException('The CSV could not be read completely.');
        }
        return $rows;
    } finally {
        fclose($stream);
    }
}

/** @return list<list<string>> */
function museum_import_read_xlsx(string $path, string $matrixRowId): array
{
    $provider = museum_import_provider($matrixRowId);
    $size = filesize($path);
    if (!is_int($size) || $size < 1 || $size > MUSEUM_IMPORT_MAX_UPLOAD_BYTES) {
        throw new InvalidArgumentException('The spreadsheet must be 15 MB or smaller.');
    }
    if ((!class_exists('ZipArchive') && !class_exists('PharData')) || !class_exists('XMLReader')) {
        throw new InvalidArgumentException('Excel reading is not available on this server yet. Save the workbook as CSV and upload it without changing the headings.');
    }
    $physicalLimit = $provider['parser_profile'] === 'grouped'
        ? MUSEUM_IMPORT_MAX_GROUPED_ROWS
        : MUSEUM_IMPORT_MAX_ORDINARY_ROWS;
    return portable_xlsx_read_workbook($path, $physicalLimit);
}
