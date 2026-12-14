<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

const PORTABLE_XLSX_MAX_COLUMNS = 256;
const PORTABLE_XLSX_MAX_ROWS = 5001;
const PORTABLE_XLSX_MAX_CELLS = 100000;
const PORTABLE_XLSX_MAX_SHARED_STRINGS = 100000;
const PORTABLE_XLSX_MAX_TEXT_BYTES = 65535;
const PORTABLE_XLSX_MAX_SHARED_TEXT_BYTES = 20971520;
const PORTABLE_XLSX_MAX_XML_DEPTH = 32;
const PORTABLE_XLSX_MAX_ARCHIVE_FILES = 5000;
const PORTABLE_XLSX_MAX_ARCHIVE_BYTES = 104857600;
const PORTABLE_XLSX_MAX_SHEET_XML_BYTES = 26214400;
const PORTABLE_XLSX_MAX_SHARED_XML_BYTES = 26214400;

function portable_xlsx_cell_index(string $reference): int
{
    $reference = strtoupper(trim($reference));
    if (!preg_match('/^([A-Z]{1,2})[1-9][0-9]*$/D', $reference, $match)) {
        throw new InvalidArgumentException('The spreadsheet contains an invalid cell reference.');
    }

    $index = 0;
    foreach (str_split($match[1]) as $letter) {
        $index = ($index * 26) + (ord($letter) - 64);
    }
    $index--;
    if ($index < 0 || $index >= PORTABLE_XLSX_MAX_COLUMNS) {
        throw new InvalidArgumentException('Spreadsheet columns must remain within A through IV.');
    }
    return $index;
}

function portable_xlsx_materialize_row(array $row): array
{
    if ($row === []) return [];
    foreach (array_keys($row) as $index) {
        if (!is_int($index) || $index < 0 || $index >= PORTABLE_XLSX_MAX_COLUMNS) {
            throw new InvalidArgumentException('The spreadsheet contains an invalid column index.');
        }
    }
    ksort($row);
    $result = array_fill(0, max(array_keys($row)) + 1, '');
    foreach ($row as $index => $value) $result[$index] = (string)$value;
    return $result;
}

function portable_xlsx_archive_member(ZipArchive $zip, string $name, int $maxBytes, bool $required): ?string
{
    $stat = $zip->statName($name);
    if ($stat === false) {
        if ($required) throw new InvalidArgumentException('The workbook does not contain a readable first worksheet.');
        return null;
    }
    $size = (int)($stat['size'] ?? -1);
    if ($size < 0 || $size > $maxBytes) {
        throw new InvalidArgumentException('The Excel workbook contains an oversized XML part.');
    }
    $xml = $zip->getFromName($name);
    if (!is_string($xml) || strlen($xml) !== $size) {
        throw new InvalidArgumentException('The Excel workbook contains an unreadable XML part.');
    }
    if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $xml)) {
        throw new InvalidArgumentException('The Excel workbook contains forbidden XML declarations.');
    }
    return $xml;
}

function portable_xlsx_reader(string $xml): XMLReader
{
    if (!class_exists('XMLReader')) {
        throw new InvalidArgumentException('Excel reading is not available on this server yet. Save the workbook as CSV and upload it without changing the headings.');
    }
    $reader = new XMLReader();
    if (!$reader->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
        throw new InvalidArgumentException('The Excel workbook contains invalid XML.');
    }
    $reader->setParserProperty(XMLReader::SUBST_ENTITIES, false);
    $reader->setParserProperty(XMLReader::LOADDTD, false);
    $reader->setParserProperty(XMLReader::VALIDATE, false);
    return $reader;
}

function portable_xlsx_assert_reader_node(XMLReader $reader): void
{
    if ($reader->depth > PORTABLE_XLSX_MAX_XML_DEPTH) {
        throw new InvalidArgumentException('The Excel workbook contains XML nested beyond the safe reading limit.');
    }
    if (in_array($reader->nodeType, [XMLReader::DOC_TYPE, XMLReader::ENTITY, XMLReader::ENTITY_REF], true)) {
        throw new InvalidArgumentException('The Excel workbook contains forbidden XML declarations.');
    }
}

function portable_xlsx_shared_strings(string $xml): array
{
    $reader = portable_xlsx_reader($xml);
    $previousErrors = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $shared = [];
    $insideString = false;
    $insideText = false;
    $value = '';
    $aggregateTextBytes = 0;
    try {
        while ($reader->read()) {
            portable_xlsx_assert_reader_node($reader);
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                $insideString = true;
                $value = '';
            } elseif ($insideString && $reader->nodeType === XMLReader::ELEMENT && $reader->localName === 't') {
                $insideText = true;
            } elseif ($insideString && $insideText && in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                $value .= $reader->value;
                if (strlen($value) > PORTABLE_XLSX_MAX_TEXT_BYTES) throw new InvalidArgumentException('The Excel workbook contains a text value larger than 65,535 bytes.');
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 't') {
                $insideText = false;
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'si') {
                $shared[] = $value;
                $aggregateTextBytes += strlen($value);
                if ($aggregateTextBytes > PORTABLE_XLSX_MAX_SHARED_TEXT_BYTES) throw new InvalidArgumentException('The Excel workbook contains more than 20 MB of shared text.');
                if (count($shared) > PORTABLE_XLSX_MAX_SHARED_STRINGS) throw new InvalidArgumentException('The Excel workbook contains too many shared text values.');
                $insideString = false;
                $insideText = false;
            }
        }
        if (libxml_get_errors() !== []) throw new InvalidArgumentException('The Excel workbook contains malformed XML.');
    } finally {
        $reader->close();
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
    }
    return $shared;
}

function portable_xlsx_sheet_rows(string $xml, array $shared, int $maxRows = PORTABLE_XLSX_MAX_ROWS): array
{
    $reader = portable_xlsx_reader($xml);
    $previousErrors = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $rows = [];
    $row = [];
    $insideSheetData = false;
    $insideRow = false;
    $insideCell = false;
    $insideValue = false;
    $insideText = false;
    $cellIndex = -1;
    $cellType = '';
    $cellValue = '';
    $rowCount = 0;
    $cellCount = 0;
    try {
        while ($reader->read()) {
            portable_xlsx_assert_reader_node($reader);
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'sheetData') {
                $insideSheetData = true;
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'sheetData') {
                $insideSheetData = false;
            } elseif ($insideSheetData && $reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'row') {
                if (++$rowCount > $maxRows) throw new InvalidArgumentException('The Excel workbook contains more than ' . number_format($maxRows) . ' physical rows.');
                $insideRow = true;
                $row = [];
            } elseif ($insideRow && $reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'c') {
                if (++$cellCount > PORTABLE_XLSX_MAX_CELLS) throw new InvalidArgumentException('The Excel workbook contains too many cells.');
                $insideCell = true;
                $cellIndex = portable_xlsx_cell_index((string)$reader->getAttribute('r'));
                if (array_key_exists($cellIndex, $row)) throw new InvalidArgumentException('The Excel workbook contains the same cell twice in one row.');
                $cellType = (string)($reader->getAttribute('t') ?? '');
                $cellValue = '';
            } elseif ($insideCell && $reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'v') {
                $insideValue = true;
            } elseif ($insideCell && $reader->nodeType === XMLReader::ELEMENT && $reader->localName === 't') {
                $insideText = true;
            } elseif ($insideCell && ($insideValue || $insideText) && in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                $cellValue .= $reader->value;
                if (strlen($cellValue) > PORTABLE_XLSX_MAX_TEXT_BYTES) throw new InvalidArgumentException('The Excel workbook contains a text value larger than 65,535 bytes.');
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'v') {
                $insideValue = false;
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 't') {
                $insideText = false;
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'c') {
                if ($cellType === 's') {
                    $sharedIndex = trim($cellValue);
                    if ($sharedIndex === '' || !ctype_digit($sharedIndex) || !array_key_exists((int)$sharedIndex, $shared)) throw new InvalidArgumentException('The Excel workbook contains an invalid shared text reference.');
                    $cellValue = (string)$shared[(int)$sharedIndex];
                } elseif ($cellType === 'b') {
                    $cellValue = trim($cellValue) === '1' ? 'true' : 'false';
                }
                $row[$cellIndex] = $cellValue;
                $insideCell = false;
                $insideValue = false;
                $insideText = false;
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'row') {
                $rows[] = portable_xlsx_materialize_row($row);
                $insideRow = false;
            }
        }
        if (libxml_get_errors() !== []) throw new InvalidArgumentException('The Excel workbook contains malformed XML.');
    } finally {
        $reader->close();
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
    }
    return $rows;
}

/** @return list<list<string>> */
function portable_xlsx_read_workbook_phar(string $path, int $maxRows): array
{
    try {
        $archive = new PharData($path);
    } catch (Throwable) {
        throw new InvalidArgumentException('The Excel workbook could not be opened. It may be damaged or password-protected.');
    }
    $resolved = realpath($path);
    if (!is_string($resolved)) {
        throw new InvalidArgumentException('The Excel workbook could not be resolved.');
    }
    $prefix = 'phar://' . str_replace('\\', '/', $resolved) . '/';
    $names = [];
    $uncompressed = 0;
    $fileCount = 0;
    $sharedXml = null;
    $sheetXml = null;
    try {
        foreach (new RecursiveIteratorIterator($archive) as $file) {
            if (!$file instanceof PharFileInfo || $file->isDir() || $file->isLink()) {
                throw new InvalidArgumentException('The Excel workbook contains an unsupported archive entry.');
            }
            if (++$fileCount > PORTABLE_XLSX_MAX_ARCHIVE_FILES) {
                throw new InvalidArgumentException('The Excel workbook contains too many internal files to read safely.');
            }
            $fullName = str_replace('\\', '/', $file->getPathName());
            if (!str_starts_with($fullName, $prefix)) {
                throw new InvalidArgumentException('The Excel workbook contains an unsafe archive path.');
            }
            $name = substr($fullName, strlen($prefix));
            $segments = explode('/', $name);
            if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\')
                || str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name) === 1
                || in_array('..', $segments, true)) {
                throw new InvalidArgumentException('The Excel workbook contains an unsafe archive path.');
            }
            $nameKey = strtolower($name);
            if (isset($names[$nameKey])) {
                throw new InvalidArgumentException('The Excel workbook contains duplicate archive members.');
            }
            $names[$nameKey] = true;
            if (preg_match('~(?:^|/)vbaProject\.bin$~i', $name) === 1) {
                throw new InvalidArgumentException('Excel workbooks containing macros are not accepted.');
            }
            $size = $file->getSize();
            if (!is_int($size) || $size < 0) {
                throw new InvalidArgumentException('The Excel workbook contains an unreadable archive member.');
            }
            $uncompressed += $size;
            if ($uncompressed > PORTABLE_XLSX_MAX_ARCHIVE_BYTES) {
                throw new InvalidArgumentException('The Excel workbook expands beyond the safe 100 MB reading limit.');
            }
            $needsContent = str_ends_with($nameKey, '.rels')
                || $nameKey === 'xl/sharedstrings.xml'
                || $nameKey === 'xl/worksheets/sheet1.xml';
            if (!$needsContent) {
                continue;
            }
            $limit = str_ends_with($nameKey, '.rels') ? 1048576
                : ($nameKey === 'xl/sharedstrings.xml' ? PORTABLE_XLSX_MAX_SHARED_XML_BYTES : PORTABLE_XLSX_MAX_SHEET_XML_BYTES);
            if ($size > $limit) {
                throw new InvalidArgumentException('The Excel workbook contains an oversized XML part.');
            }
            $content = $file->getContent();
            if (!is_string($content) || strlen($content) !== $size) {
                throw new InvalidArgumentException('The Excel workbook contains an unreadable XML part.');
            }
            if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $content)) {
                throw new InvalidArgumentException('The Excel workbook contains forbidden XML declarations.');
            }
            if (str_ends_with($nameKey, '.rels')
                && preg_match('/TargetMode\s*=\s*["\']External["\']/i', $content) === 1) {
                throw new InvalidArgumentException('The Excel workbook contains forbidden external relationships.');
            }
            if ($nameKey === 'xl/sharedstrings.xml') {
                $sharedXml = $content;
            } elseif ($nameKey === 'xl/worksheets/sheet1.xml') {
                $sheetXml = $content;
            }
        }
    } catch (InvalidArgumentException $exception) {
        throw $exception;
    } catch (Throwable) {
        throw new InvalidArgumentException('The Excel workbook contains an unreadable archive member.');
    }
    if (!is_string($sheetXml)) {
        throw new InvalidArgumentException('The workbook does not contain a readable first worksheet.');
    }
    $shared = $sharedXml === null ? [] : portable_xlsx_shared_strings($sharedXml);
    return portable_xlsx_sheet_rows($sheetXml, $shared, $maxRows);
}

function portable_xlsx_read_workbook(string $path, int $maxRows = PORTABLE_XLSX_MAX_ROWS): array
{
    if (!class_exists('ZipArchive')) {
        if (!class_exists('PharData')) {
            throw new InvalidArgumentException('Excel reading is not available on this server yet. Save the workbook as CSV and upload it without changing the headings.');
        }
        return portable_xlsx_read_workbook_phar($path, $maxRows);
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new InvalidArgumentException('The Excel workbook could not be opened. It may be damaged or password-protected.');
    try {
        if ($zip->numFiles > PORTABLE_XLSX_MAX_ARCHIVE_FILES) throw new InvalidArgumentException('The Excel workbook contains too many internal files to read safely.');
        $uncompressed = 0;
        $names = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            $name = (string)($stat['name'] ?? '');
            $segments = explode('/', $name);
            if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\') || str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name) === 1 || in_array('..', $segments, true)) {
                throw new InvalidArgumentException('The Excel workbook contains an unsafe archive path.');
            }
            $nameKey = strtolower($name);
            if (isset($names[$nameKey])) throw new InvalidArgumentException('The Excel workbook contains duplicate archive members.');
            $names[$nameKey] = true;
            if (preg_match('~(?:^|/)vbaProject\.bin$~i', $name) === 1) {
                throw new InvalidArgumentException('Excel workbooks containing macros are not accepted.');
            }
            if (str_ends_with(strtolower($name), '.rels')) {
                $relationshipSize = (int)($stat['size'] ?? -1);
                if ($relationshipSize < 0 || $relationshipSize > 1048576) throw new InvalidArgumentException('The Excel workbook contains an oversized relationship file.');
                $relationships = $zip->getFromIndex($index);
                if (!is_string($relationships) || strlen($relationships) !== $relationshipSize) throw new InvalidArgumentException('The Excel workbook contains an unreadable relationship file.');
                if (preg_match('/TargetMode\s*=\s*["\']External["\']/i', $relationships) === 1) {
                    throw new InvalidArgumentException('The Excel workbook contains forbidden external relationships.');
                }
            }
            $uncompressed += (int)($stat['size'] ?? 0);
            if ($uncompressed > PORTABLE_XLSX_MAX_ARCHIVE_BYTES) throw new InvalidArgumentException('The Excel workbook expands beyond the safe 100 MB reading limit.');
        }
        $sharedXml = portable_xlsx_archive_member($zip, 'xl/sharedStrings.xml', PORTABLE_XLSX_MAX_SHARED_XML_BYTES, false);
        $sheetXml = portable_xlsx_archive_member($zip, 'xl/worksheets/sheet1.xml', PORTABLE_XLSX_MAX_SHEET_XML_BYTES, true);
    } finally {
        $zip->close();
    }
    $shared = $sharedXml === null ? [] : portable_xlsx_shared_strings($sharedXml);
    return portable_xlsx_sheet_rows((string)$sheetXml, $shared, $maxRows);
}
