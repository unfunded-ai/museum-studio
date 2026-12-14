<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
const APP_VERSION = 'studio-tax-profile-schema-contract-test';
require dirname(__DIR__) . '/public/app/schema.php';

function studio_tax_schema_check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "Studio tax profile schema contract failed: {$message}\n");
    exit(1);
}

studio_tax_schema_check(
    function_exists('studio_tax_profile_schema_statements'),
    'the authoritative seller tax-profile schema definition is missing'
);

$sql = implode("\n", studio_tax_profile_schema_statements());

foreach (['studio_tax_profiles', 'studio_tax_registrations'] as $table) {
    studio_tax_schema_check(
        str_contains($sql, "CREATE TABLE IF NOT EXISTS {$table}"),
        "the migration does not create {$table}"
    );
}

foreach ([
    'studio_id BIGINT UNSIGNED NOT NULL PRIMARY KEY',
    'legal_name VARCHAR(255) NOT NULL',
    'address_line1 VARCHAR(255) NOT NULL',
    'address_line2 VARCHAR(255) NULL',
    'city VARCHAR(120) NOT NULL',
    'state_code CHAR(2) NOT NULL',
    'postal_code VARCHAR(10) NOT NULL',
    "country_code CHAR(2) NOT NULL DEFAULT 'US'",
    'address_fingerprint CHAR(64) NOT NULL',
    "verification_state VARCHAR(20) NOT NULL DEFAULT 'unverified'",
    'verified_at DATETIME NULL',
    'verified_source VARCHAR(120) NULL',
    'verified_source_version VARCHAR(120) NULL',
    'INDEX idx_studio_tax_profile_state (state_code)',
    'INDEX idx_studio_tax_profile_verification (verification_state, updated_at)',
    'CONSTRAINT chk_studio_tax_profile_country CHECK (country_code = \'US\')',
    'CONSTRAINT chk_studio_tax_profile_state CHECK (state_code IN (',
    "CONSTRAINT chk_studio_tax_profile_verification CHECK (verification_state IN ('unverified','verified','stale','failed'))",
    'CONSTRAINT fk_studio_tax_profile_studio FOREIGN KEY (studio_id) REFERENCES studios(id) ON DELETE CASCADE',
] as $invariant) {
    studio_tax_schema_check(str_contains($sql, $invariant), "the profile schema does not enforce {$invariant}");
}

foreach ([
    'PRIMARY KEY (studio_id, state_code)',
    "registration_state VARCHAR(20) NOT NULL DEFAULT 'confirmed'",
    'registration_reference_last4 CHAR(4) NULL',
    'confirmed_by_user_id BIGINT UNSIGNED NOT NULL',
    'confirmed_at DATETIME NOT NULL',
    'INDEX idx_studio_tax_registration_state (state_code, registration_state, updated_at)',
    "CONSTRAINT chk_studio_tax_registration_state CHECK (registration_state IN ('confirmed','removed'))",
    'CONSTRAINT fk_studio_tax_registration_profile FOREIGN KEY (studio_id) REFERENCES studio_tax_profiles(studio_id) ON DELETE CASCADE',
    'CONSTRAINT fk_studio_tax_registration_member FOREIGN KEY (studio_id, confirmed_by_user_id) REFERENCES studio_memberships(studio_id, user_id) ON DELETE RESTRICT',
] as $invariant) {
    studio_tax_schema_check(str_contains($sql, $invariant), "the registration schema does not enforce {$invariant}");
}

fwrite(STDOUT, "PASS: Studio tax-profile schema enforces one private profile and explicit state registrations per studio.\n");
