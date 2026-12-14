<?php

declare(strict_types=1);

define('STUDIO_OPS',true);
const APP_VERSION='government-tax-schema-contract-test';
require dirname(__DIR__).'/public/app/schema.php';

function government_tax_schema_check(bool $condition,string $message):void
{
    if($condition)return;
    fwrite(STDERR,"Government tax schema contract failed: {$message}\n");
    exit(1);
}

government_tax_schema_check(function_exists('government_tax_data_schema_statements'),'government tax schema definition is missing');
$sql=implode("\n",government_tax_data_schema_statements());
foreach(['tax_source_registry','tax_source_versions','tax_jurisdictions','tax_postal_boundaries','tax_address_boundaries','tax_rates','tax_product_rules','tax_shipping_rules','tax_update_runs'] as $table){
    government_tax_schema_check(str_contains($sql,"CREATE TABLE IF NOT EXISTS {$table}"),"missing {$table}");
}
foreach([
    'artifact_sha256 CHAR(64) NOT NULL',
    'official_url VARCHAR(1000) NOT NULL',
    'fetched_at DATETIME NOT NULL',
    'effective_from DATETIME NOT NULL',
    'expires_at DATETIME NOT NULL',
    'parser_version VARCHAR(80) NOT NULL',
    'row_count BIGINT UNSIGNED NOT NULL',
    "validation_state VARCHAR(20) NOT NULL DEFAULT 'staged'",
    "promoted_slot TINYINT GENERATED ALWAYS AS (CASE WHEN validation_state = 'promoted' THEN 1 ELSE NULL END) STORED",
    'UNIQUE KEY uq_tax_source_promoted (source_key, promoted_slot)',
    "jurisdiction_level VARCHAR(20) NOT NULL",
    'source_jurisdiction_id VARCHAR(191) NOT NULL',
    'rate_millionths INT UNSIGNED NOT NULL',
    'postal_code_high CHAR(5) NOT NULL',
    'address_low VARCHAR(10) NOT NULL',
    'street_name VARCHAR(20) NOT NULL',
    'CONSTRAINT chk_tax_rate_bounds CHECK (rate_millionths <= 1000000)',
    'INDEX idx_tax_boundary_postal (state_code, postal_code, postal_code_high, plus4_low, plus4_high)',
    'INDEX idx_tax_rate_effective (state_code, effective_from, effective_to)',
    "CONSTRAINT chk_tax_jurisdiction_level CHECK (jurisdiction_level IN ('state','county','city','special'))",
    "CONSTRAINT chk_tax_source_validation CHECK (validation_state IN ('staged','valid','invalid','promoted','retired'))",
] as $invariant){
    government_tax_schema_check(str_contains($sql,$invariant),"missing invariant {$invariant}");
}
$schema=(string)file_get_contents(dirname(__DIR__).'/public/app/schema.php');
government_tax_schema_check(str_contains($schema,"'0024_government_tax_data'"),'migration 0024 is not applied');
government_tax_schema_check(str_contains($schema,"'0025_government_tax_postal_ranges'"),'migration 0025 is not applied');
government_tax_schema_check(str_contains($schema,"'0026_government_tax_address_boundaries'"),'migration 0026 is not applied');
fwrite(STDOUT,"PASS: government tax data schema versions official artifacts and normalized rates without floating point.\n");
