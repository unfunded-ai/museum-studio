<?php
declare(strict_types=1);

function provider_contract_check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$contractPath = __DIR__ . '/../public/app/import_provider_contract.php';
provider_contract_check(is_file($contractPath), 'provider contract module must exist');
require_once $contractPath;

$expectedIds = [
    'A5-WORKS-CSV',
    'AA-CSV-2026-09-ARTWORK',
    'AB-LEGACY-CSV-PENDING',
    'AB-LEGACY-XLSX-PENDING',
    'AC-CSV-2026-09-INVENTORY',
    'AG-CSV-2026-09-INVENTORY',
    'AL-CSV-2026-09-WORK',
    'AL-XLSX-2026-09-WORK',
    'AM-ARTIST-CSV-PENDING',
    'AM-ARTIST-XLSX-PENDING',
    'AM-COLLECTOR-CSV-PENDING',
    'AM-COLLECTOR-XLSX-PENDING',
    'AM-GALLERY-CSV-PENDING',
    'AM-GALLERY-XLSX-PENDING',
    'AR-CSV-2026-09-OBJECT',
    'ARN-CSV-2026-09-INVENTORY',
    'AS-WORKS-CSV',
    'CI-TABLE-CSV-2026-09',
    'CI-TABLE-XLSX-2026-09',
    'EE-LEGACY-CSV-PENDING',
    'EE-LEGACY-XLSX-PENDING',
    'GENERIC-CSV-XLSX',
    'GM-LEGACY-CSV-PENDING',
    'GM-LEGACY-XLSX-PENDING',
    'GYST-CSV-FILEMAKER',
    'GYST-XLSX-FILEMAKER',
    'MM-INVENTORY-CSV-PENDING',
    'MM-INVENTORY-XLSX-PENDING',
    'SA-CSV-2026-09-ARTWORK',
    'SH-CSV-2026-09-PRODUCT',
    'SQ-CSV-2026-09-PRODUCT',
    'WC-CSV-2026-09-PRODUCT',
    'WIX-CSV-2026-09-PRODUCT',
];

$catalog = museum_import_provider_catalog();
$actualIds = array_keys($catalog);
sort($actualIds);
provider_contract_check($actualIds === $expectedIds, 'catalog must expose every approved exact matrix row and no broad provider row');

foreach ($catalog as $matrixRowId => $row) {
    provider_contract_check(($row['matrix_row_id'] ?? null) === $matrixRowId, "{$matrixRowId} must bind its immutable ID");
    provider_contract_check(is_string($row['provider_id'] ?? null) && $row['provider_id'] !== '', "{$matrixRowId} must name a provider");
    provider_contract_check(is_string($row['format_label'] ?? null) && $row['format_label'] !== '', "{$matrixRowId} must name an exact format");
    provider_contract_check(is_array($row['extensions'] ?? null) && $row['extensions'] !== [], "{$matrixRowId} must declare extensions");
    if ($matrixRowId !== 'GENERIC-CSV-XLSX') {
        provider_contract_check(count($row['extensions']) === 1, "{$matrixRowId} must represent one file format");
    }
    provider_contract_check(in_array($row['evidence_state'] ?? '', ['pending', 'verified'], true), "{$matrixRowId} must declare its evidence state");
    provider_contract_check(str_starts_with((string)($row['help_url'] ?? ''), 'https://'), "{$matrixRowId} must link to HTTPS help");
    provider_contract_check(preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($row['retrieved_on'] ?? '')) === 1, "{$matrixRowId} must date its help reference");
    provider_contract_check(in_array($row['parser_profile'] ?? '', ['ordinary', 'grouped'], true), "{$matrixRowId} must select a fixed parser profile");
    provider_contract_check(is_array($row['required_headers'] ?? null), "{$matrixRowId} must declare exact required headers");
    provider_contract_check(is_array($row['aliases'] ?? null), "{$matrixRowId} must declare data-only aliases");
    provider_contract_check(in_array($row['row_strategy'] ?? '', ['one_row', 'wix_product_media', 'squarespace_product_variant', 'shopify_handle_rows', 'woocommerce_parent_variations', 'arternal_image_urls'], true), "{$matrixRowId} must use an allowlisted row strategy");
    if (($row['support_mode'] ?? '') === 'guided_mapping') {
        provider_contract_check(($row['selectable'] ?? false) === true, "{$matrixRowId} must be available through guided mapping");
        provider_contract_check(($row['evidence_state'] ?? '') === 'pending', "{$matrixRowId} must not claim verified native evidence");
        provider_contract_check(($row['row_strategy'] ?? '') === 'one_row' && ($row['required_headers'] ?? null) === [], "{$matrixRowId} guided mapping must never activate an unverified transform");
    }
}

$generic = museum_import_provider('GENERIC-CSV-XLSX');
provider_contract_check(($generic['provider_id'] ?? '') === 'generic', 'enabled exact row lookup must return its definition');

provider_contract_check(museum_import_provider('AB-LEGACY-CSV-PENDING')['support_mode'] === 'guided_mapping', 'legacy ArtBase CSV must be available through guided mapping');

foreach (['NOT-A-MATRIX-ROW'] as $unsupportedId) {
    $blocked = false;
    try {
        museum_import_provider($unsupportedId);
    } catch (RuntimeException $exception) {
        $blocked = str_contains($exception->getMessage(), 'not supported');
    }
    provider_contract_check($blocked, "{$unsupportedId} must fail closed as unsupported");
}

provider_contract_check(function_exists('museum_import_detect_provider'), 'provider detection function must exist');
$wixDetection = museum_import_detect_provider(['handle', 'fieldType', 'name', 'price']);
provider_contract_check(($wixDetection['status'] ?? '') === 'matched', 'Wix signature must produce a visible suggestion');
provider_contract_check(($wixDetection['candidates'] ?? []) === ['WIX-CSV-2026-09-PRODUCT'], 'Wix suggestion must name one exact matrix row');
provider_contract_check(($wixDetection['selectable'] ?? false) === true, 'verified Wix evidence must be selectable through detection');

$ambiguousDetection = museum_import_detect_provider(['handleId', 'fieldType', 'name', 'Handle', 'Title', 'Variant SKU', 'Image Src']);
provider_contract_check(($ambiguousDetection['status'] ?? '') === 'ambiguous', 'colliding provider signatures must block automatic selection');
provider_contract_check(($ambiguousDetection['candidates'] ?? []) === ['SH-CSV-2026-09-PRODUCT', 'WIX-CSV-2026-09-PRODUCT'], 'ambiguous candidates must be stable exact matrix rows');

$duplicateDetection = museum_import_detect_provider(['Title', " title \t"]);
provider_contract_check(($duplicateDetection['status'] ?? '') === 'ambiguous', 'duplicate normalized headers must block detection');
provider_contract_check(($duplicateDetection['reason'] ?? '') === 'duplicate_headers', 'duplicate normalized headers must disclose the blocking reason');

$unknownDetection = museum_import_detect_provider(['Painting', 'Notes']);
provider_contract_check(($unknownDetection['status'] ?? '') === 'unknown', 'unknown headers must remain unknown rather than generic or guessed');
provider_contract_check(($unknownDetection['candidates'] ?? []) === [], 'unknown detection must not invent a candidate');

provider_contract_check(function_exists('museum_import_suggest_mapping'), 'provider mapping function must exist');
$genericMapping = museum_import_suggest_mapping('GENERIC-CSV-XLSX', ['Stock number', 'Title', 'Price', 'Unusual Column']);
provider_contract_check(($genericMapping['mapping'] ?? []) === [
    'inventory_number' => 'Stock number',
    'title' => 'Title',
    'price' => 'Price',
], 'generic mapping must suggest only allowed exact header aliases');
provider_contract_check(($genericMapping['unmapped_headers'] ?? []) === ['Unusual Column'], 'generic mapping must disclose every unmapped header name');
provider_contract_check(($genericMapping['collisions'] ?? []) === [], 'non-colliding generic aliases must not invent collisions');

$collisionMapping = museum_import_suggest_mapping('GENERIC-CSV-XLSX', ['Title', ' title ']);
provider_contract_check(($collisionMapping['mapping'] ?? ['unexpected']) === [], 'duplicate normalized headers must not produce a mapping');
provider_contract_check(($collisionMapping['collisions'] ?? []) === ['title'], 'duplicate normalized headers must disclose the exact collision key');

provider_contract_check(function_exists('museum_import_transform_rows'), 'provider row transform function must exist');
$sourceRows = [['Studio 12', 'Blue Field', '1200'], ['Studio 13', 'Red Field', '900']];
provider_contract_check(
    museum_import_transform_rows('GENERIC-CSV-XLSX', ['Stock number', 'Title', 'Price'], $sourceRows) === $sourceRows,
    'generic one-row strategy must preserve source row order and values'
);

fwrite(STDOUT, "Secure import provider catalog contract passed.\n");
