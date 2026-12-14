<?php
declare(strict_types=1);

require_once __DIR__ . '/../public/app/import_provider_contract.php';

function manifest_check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$path = __DIR__ . '/fixtures/import/provider-manifest.json';
manifest_check(is_file($path), 'provider evidence manifest must exist');
$decoded = json_decode((string)file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
manifest_check(is_array($decoded['rows'] ?? null), 'provider evidence manifest must contain rows');

$catalog = museum_import_provider_catalog();
$manifestRows = $decoded['rows'];
$catalogIds = array_keys($catalog);
$manifestIds = array_keys($manifestRows);
sort($catalogIds);
sort($manifestIds);
manifest_check($manifestIds === $catalogIds, 'manifest must account for every catalog row exactly once');

foreach ($catalog as $matrixRowId => $provider) {
    $evidence = $manifestRows[$matrixRowId];
    manifest_check(($evidence['state'] ?? '') === $provider['evidence_state'], "{$matrixRowId} evidence state must match runtime catalog");
    if (($evidence['state'] ?? '') === 'pending') {
        manifest_check(is_string($evidence['blocker'] ?? null) && $evidence['blocker'] !== '', "{$matrixRowId} must name its exact evidence blocker");
        continue;
    }
    if ($matrixRowId !== 'GENERIC-CSV-XLSX') {
        manifest_check(in_array($evidence['evidence_kind'] ?? '', ['official_fixture', 'official_schema_derived', 'official_field_model_derived', 'official_mapping_profile'], true), "{$matrixRowId} must disclose truthful fixture provenance");
        manifest_check(is_string($evidence['fixture'] ?? null) && $evidence['fixture'] !== '', "{$matrixRowId} must name its fixture");
        manifest_check(preg_match('/^[a-f0-9]{64}$/D', (string) ($evidence['fixture_sha256'] ?? '')) === 1, "{$matrixRowId} must bind its fixture hash");
        manifest_check(str_starts_with((string) ($evidence['source_url'] ?? ''), 'https://'), "{$matrixRowId} must cite a first-party source");
    }
}

fwrite(STDOUT, "Secure import provider evidence manifest passed.\n");
