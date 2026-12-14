<?php
declare(strict_types=1);

define('STUDIO_OPS', true);
require_once __DIR__ . '/../public/app/import_provider_contract.php';
require_once __DIR__ . '/../public/app/import_spreadsheet.php';

function provider_fixture_check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$manifest = json_decode((string) file_get_contents(__DIR__ . '/fixtures/import/provider-manifest.json'), true, 64, JSON_THROW_ON_ERROR);
$verifiedRows = [
    'AA-CSV-2026-09-ARTWORK',
    'AL-XLSX-2026-09-WORK',
    'AL-CSV-2026-09-WORK',
    'AC-CSV-2026-09-INVENTORY',
    'AG-CSV-2026-09-INVENTORY',
    'AR-CSV-2026-09-OBJECT',
    'ARN-CSV-2026-09-INVENTORY',
    'WIX-CSV-2026-09-PRODUCT',
    'SQ-CSV-2026-09-PRODUCT',
    'SH-CSV-2026-09-PRODUCT',
    'WC-CSV-2026-09-PRODUCT',
];

foreach ($verifiedRows as $matrixRowId) {
    $provider = museum_import_provider($matrixRowId);
    provider_fixture_check(($provider['evidence_state'] ?? '') === 'verified', "{$matrixRowId} must be verified");
    provider_fixture_check(($provider['selectable'] ?? false) === true, "{$matrixRowId} must be selectable");
    $evidence = $manifest['rows'][$matrixRowId] ?? null;
    provider_fixture_check(is_array($evidence), "{$matrixRowId} must have manifest evidence");
    provider_fixture_check(in_array($evidence['evidence_kind'] ?? '', ['official_fixture', 'official_schema_derived', 'official_field_model_derived', 'official_mapping_profile'], true), "{$matrixRowId} must disclose its evidence kind");
    $fixture = __DIR__ . '/fixtures/import/providers/' . $matrixRowId . '/' . ($evidence['fixture'] ?? '');
    provider_fixture_check(is_file($fixture), "{$matrixRowId} fixture must exist");
    provider_fixture_check(hash_file('sha256', $fixture) === ($evidence['fixture_sha256'] ?? ''), "{$matrixRowId} fixture hash must match");
    $extension = strtolower(pathinfo($fixture, PATHINFO_EXTENSION));
    $rows = $extension === 'xlsx'
        ? museum_import_read_xlsx($fixture, $matrixRowId)
        : museum_import_read_csv($fixture, $matrixRowId);
    provider_fixture_check(count($rows) >= 2, "{$matrixRowId} fixture must contain headings and data");
    $headers = array_map(static fn (mixed $value): string => trim((string) $value), array_shift($rows));
    $mapping = museum_import_suggest_mapping($matrixRowId, $headers);
    provider_fixture_check(($mapping['collisions'] ?? ['unexpected']) === [], "{$matrixRowId} fixture headings must not collide");
    provider_fixture_check(isset($mapping['mapping']['title']), "{$matrixRowId} must map a title");
    $transformed = museum_import_transform_rows($matrixRowId, $headers, $rows);
    provider_fixture_check($transformed !== [], "{$matrixRowId} must produce artwork rows");
}

$wixHeaders = ['handle', 'fieldType', 'name', 'price', 'sku', 'media'];
$wixRows = [
    ['blue-field', 'PRODUCT', 'Blue Field', '1200', 'BF-1', ''],
    ['blue-field', 'MEDIA', '', '', '', 'https://images.example.test/blue-1.jpg'],
    ['blue-field', 'MEDIA', '', '', '', 'https://images.example.test/blue-2.jpg'],
];
$wix = museum_import_transform_rows('WIX-CSV-2026-09-PRODUCT', $wixHeaders, $wixRows);
provider_fixture_check(count($wix) === 1, 'Wix product and media rows must become one artwork row');
provider_fixture_check(($wix[0][5] ?? '') === 'https://images.example.test/blue-1.jpg;https://images.example.test/blue-2.jpg', 'Wix media order must be preserved');

$shopifyHeaders = ['Handle', 'Title', 'Variant SKU', 'Variant Price', 'Image Src'];
$shopifyRows = [
    ['red-field', 'Red Field', 'RF-1', '900', 'https://images.example.test/red-1.jpg'],
    ['red-field', '', 'RF-2', '950', 'https://images.example.test/red-2.jpg'],
];
$shopify = museum_import_transform_rows('SH-CSV-2026-09-PRODUCT', $shopifyHeaders, $shopifyRows);
provider_fixture_check(count($shopify) === 1, 'Shopify handle rows must become one artwork row');
provider_fixture_check(($shopify[0][4] ?? '') === 'https://images.example.test/red-1.jpg;https://images.example.test/red-2.jpg', 'Shopify image order must be preserved');

$wooHeaders = ['Type', 'SKU', 'Name', 'Regular price', 'Images', 'Parent'];
$wooRows = [
    ['variable', 'GREEN', 'Green Field', '1800', 'https://images.example.test/green-1.jpg', ''],
    ['variation', 'GREEN-S', 'Green Field — Small', '1600', '', 'GREEN'],
];
$woo = museum_import_transform_rows('WC-CSV-2026-09-PRODUCT', $wooHeaders, $wooRows);
provider_fixture_check(count($woo) === 1 && ($woo[0][2] ?? '') === 'Green Field', 'WooCommerce variations must remain attached to one parent artwork');

$squareHeaders = ['Product Type [Non Editable]', 'Product URL', 'Title', 'SKU'];
$squareRows = [
    ['PHYSICAL', 'blue-work', 'Blue Work', 'SQ-1'],
    ['', '', '', 'SQ-2'],
];
$square = museum_import_transform_rows('SQ-CSV-2026-09-PRODUCT', $squareHeaders, $squareRows);
provider_fixture_check(count($square) === 1 && ($square[0][2] ?? '') === 'Blue Work', 'Squarespace variant continuation rows must remain attached to one product artwork');

$arternalHeaders = ['id', 'artist', 'title', 'imgurl', 'alternateviewurl'];
$arternalRows = [['ARN-1', 'Inez Cole', 'Soft Horizon', 'https://images.example.test/primary.jpg', 'https://images.example.test/detail-1.jpg;https://images.example.test/detail-2.jpg']];
$arternal = museum_import_transform_rows('ARN-CSV-2026-09-INVENTORY', $arternalHeaders, $arternalRows);
provider_fixture_check(($arternal[0][3] ?? '') === 'https://images.example.test/primary.jpg;https://images.example.test/detail-1.jpg;https://images.example.test/detail-2.jpg', 'ARTERNAL primary and alternate image order must be preserved');

fwrite(STDOUT, "Secure import provider fixtures passed.\n");
