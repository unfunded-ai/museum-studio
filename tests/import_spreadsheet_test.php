<?php
declare(strict_types=1);

define('STUDIO_OPS', true);
require_once __DIR__ . '/../public/app/import_provider_contract.php';

function spreadsheet_check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function spreadsheet_fixture(string $bytes): string
{
    $path = tempnam(sys_get_temp_dir(), 'museum-import-');
    if ($path === false || file_put_contents($path, $bytes) !== strlen($bytes)) {
        throw new RuntimeException('Could not create spreadsheet fixture.');
    }
    return $path;
}

function spreadsheet_rejected(string $bytes, string $expectedMessage, string $matrixRowId = 'GENERIC-CSV-XLSX'): void
{
    $path = spreadsheet_fixture($bytes);
    try {
        museum_import_read_csv($path, $matrixRowId);
        spreadsheet_check(false, "expected rejection containing {$expectedMessage}");
    } catch (InvalidArgumentException|RuntimeException $exception) {
        spreadsheet_check(str_contains($exception->getMessage(), $expectedMessage), "rejection must explain {$expectedMessage}; got {$exception->getMessage()}");
    } finally {
        @unlink($path);
    }
}

/** @param array<string,string> $extraMembers */
function spreadsheet_xlsx(string $sheetXml, ?string $sharedXml = null, array $extraMembers = []): string
{
    $path = tempnam(sys_get_temp_dir(), 'museum-xlsx-');
    if ($path === false) {
        throw new RuntimeException('Could not create XLSX fixture.');
    }
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not open XLSX fixture.');
        }
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        if ($sharedXml !== null) $zip->addFromString('xl/sharedStrings.xml', $sharedXml);
        foreach ($extraMembers as $name => $bytes) $zip->addFromString($name, $bytes);
        $zip->close();
    } else {
        @unlink($path);
        $zipPath = $path . '.zip';
        $zip = new PharData($zipPath, 0, null, Phar::ZIP);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        if ($sharedXml !== null) $zip->addFromString('xl/sharedStrings.xml', $sharedXml);
        foreach ($extraMembers as $name => $bytes) $zip->addFromString($name, $bytes);
        unset($zip);
        $path = $zipPath;
    }
    return $path;
}

function spreadsheet_xlsx_rejected(string $sheetXml, string $expectedMessage, ?string $sharedXml = null, array $extraMembers = []): void
{
    $path = spreadsheet_xlsx($sheetXml, $sharedXml, $extraMembers);
    try {
        museum_import_read_xlsx($path, 'GENERIC-CSV-XLSX');
        spreadsheet_check(false, "expected XLSX rejection containing {$expectedMessage}");
    } catch (InvalidArgumentException|RuntimeException $exception) {
        spreadsheet_check(str_contains($exception->getMessage(), $expectedMessage), "XLSX rejection must explain {$expectedMessage}; got {$exception->getMessage()}");
    } finally {
        @unlink($path);
    }
}

$module = __DIR__ . '/../public/app/import_spreadsheet.php';
spreadsheet_check(is_file($module), 'bounded import spreadsheet module must exist');
require_once $module;
spreadsheet_check(function_exists('museum_import_read_csv'), 'bounded CSV reader must exist');
spreadsheet_check(function_exists('museum_import_redact_url_secrets'), 'inert URL secret redaction must exist');
spreadsheet_check(
    museum_import_redact_url_secrets('Image https://user:secret@example.test/work.jpg?token=abc#part') === 'Image [redacted-url]',
    'spreadsheet persistence must redact URL userinfo, query credentials, and fragments'
);
spreadsheet_check(
    museum_import_redact_url_secrets('Image ftp://user:secret@example.test/work.jpg?token=abc') === 'Image [redacted-url]',
    'spreadsheet persistence must redact credentialed non-HTTP URLs'
);
spreadsheet_check(
    museum_import_redact_url_secrets('Reference https://example.test/work.jpg') === 'Reference https://example.test/work.jpg',
    'ordinary credential-free URLs may remain inert spreadsheet text'
);
spreadsheet_check(function_exists('museum_import_safe_csv_cell'), 'shared formula-safe CSV boundary must exist');
spreadsheet_check(museum_import_safe_csv_cell("\u{00A0}\u{FF1D}SUM(A1)") === "'\u{00A0}\u{FF1D}SUM(A1)", 'Unicode whitespace and full-width formula operators must be neutralized');

$valid = spreadsheet_fixture("Stock number,Title,Description\r\nA-1,Blue Field,\"First line\nSecond line\"\r\n");
try {
    spreadsheet_check(museum_import_read_csv($valid, 'GENERIC-CSV-XLSX') === [
        ['Stock number', 'Title', 'Description'],
        ['A-1', 'Blue Field', "First line\nSecond line"],
    ], 'bounded CSV reader must preserve quoted multiline cells');
} finally {
    @unlink($valid);
}

spreadsheet_rejected("Title,Notes\nWork,\0hidden\n", 'NUL');
spreadsheet_rejected("Title,Notes\nWork,\xC3\x28\n", 'UTF-8');
spreadsheet_rejected(implode(',', array_fill(0, 257, 'Column')) . "\n", '256 columns');
spreadsheet_rejected("Title\n" . str_repeat('x', 65536) . "\n", '65,535 bytes');

$tooManyRows = "Title\n";
for ($row = 0; $row < 5001; $row++) {
    $tooManyRows .= "Work {$row}\n";
}
spreadsheet_rejected($tooManyRows, '5,001 physical rows');

$guided = spreadsheet_fixture("Title,Inventory number\nWork,AB-1\n");
try {
    spreadsheet_check(museum_import_read_csv($guided, 'AB-LEGACY-CSV-PENDING') === [['Title','Inventory number'],['Work','AB-1']], 'guided competitor CSV must use the bounded ordinary reader');
} finally {
    @unlink($guided);
}

spreadsheet_check(function_exists('museum_import_read_xlsx'), 'bounded XLSX reader must exist');
$validSheet = '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Title</t></is></c></row><row r="2"><c r="A2" t="inlineStr"><is><t>Blue Field</t></is></c></row></sheetData></worksheet>';
$validXlsx = spreadsheet_xlsx($validSheet);
try {
    spreadsheet_check(museum_import_read_xlsx($validXlsx, 'GENERIC-CSV-XLSX') === [['Title'], ['Blue Field']], 'bounded XLSX reader must materialize the first worksheet');
} finally {
    @unlink($validXlsx);
}

$oversizedCell = str_replace('Blue Field', str_repeat('x', 65536), $validSheet);
spreadsheet_xlsx_rejected($oversizedCell, '65,535 bytes');
spreadsheet_xlsx_rejected($validSheet, 'macros', null, ['xl/vbaProject.bin' => 'macro']);
if (class_exists('ZipArchive')) spreadsheet_xlsx_rejected($validSheet, 'path', null, ['../escape.xml' => 'escape']);
spreadsheet_xlsx_rejected($validSheet, 'external relationships', null, ['xl/_rels/workbook.xml.rels' => '<Relationships><Relationship TargetMode="External" Target="https://example.com/"/></Relationships>']);

fwrite(STDOUT, "Secure import spreadsheet boundary passed.\n");
