<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$schema = (string) file_get_contents($root . '/public/app/schema.php');
$platform = (string) file_get_contents($root . '/public/app/platform.php');
$auth = (string) file_get_contents($root . '/public/app/auth.php');
$index = (string) file_get_contents($root . '/public/studio/index.php');
$public = (string) file_get_contents($root . '/public/app/public_gallery.php');

function phase0_contract(bool $condition, string $message): void
{
    if ($condition) return;
    throw new RuntimeException('Phase 0 contract failed: ' . $message);
}

foreach ([$schema, $platform, $auth, $index, $public] as $source) {
    phase0_contract($source !== '', 'a required source file could not be read');
}

foreach (['schema_migrations', '0001_legacy_baseline', '0002_tenant_context', '0003_activity_integrity', '0004_gallery_office_core', '0005_gallery_tenant_constraints', '0006_movement_tenant_constraints', '0023_studio_tax_profiles', '0024_government_tax_data', '0025_government_tax_postal_ranges', '0026_government_tax_address_boundaries'] as $token) {
    phase0_contract(str_contains($schema, $token), 'migration ledger is missing ' . $token);
}
phase0_contract(str_contains($schema, 'function execute_migration_statement') && str_contains($schema, 'information_schema.columns'), 'column migrations must be portable across supported MySQL variants');
phase0_contract(str_contains($schema, "account_kind VARCHAR(20) NOT NULL DEFAULT 'artist'"), 'existing accounts must default to artist');
phase0_contract(str_contains($schema, 'FOREIGN KEY (studio_id, represented_artist_id)') && str_contains($schema, 'FOREIGN KEY (studio_id, current_location_id)'), 'Gallery relationships must enforce tenant ownership in the database');
phase0_contract(str_contains($schema, 'FOREIGN KEY (studio_id, artwork_id)') && str_contains($schema, 'FOREIGN KEY (studio_id, from_location_id)') && str_contains($schema, 'FOREIGN KEY (studio_id, to_location_id)'), 'movement relationships must enforce tenant ownership in the database');
foreach (['status VARCHAR(20)', 'version INT UNSIGNED', 'idempotency_keys', 'request_fingerprint', 'represented_artists', 'artwork_movements'] as $token) {
    phase0_contract(str_contains($schema, $token), 'platform schema is missing ' . $token);
}

phase0_contract(str_contains($auth, 's.id = :studio_id'), 'current user lookup must bind the selected studio');
phase0_contract(!str_contains($auth, 'ORDER BY s.id ASC'), 'current user must not choose the first studio row');
phase0_contract(str_contains($auth, 'studio_memberships_for_user'), 'authentication must validate active memberships');
phase0_contract(str_contains($index, "url('choose-studio')"), 'multi-workspace users need an explicit chooser');
phase0_contract(str_contains($index, 'enforce_page_capability'), 'server-side page permissions are not enforced');

foreach (['role_capabilities', 'require_capability', 'critical_command', 'insert_activity_event', 'claim_idempotency_key'] as $function) {
    phase0_contract(str_contains($platform, 'function ' . $function), 'platform safety helper is missing ' . $function);
}
phase0_contract(str_contains($platform, '$pdo->rollBack()'), 'critical writes must roll back with failed Activity Log writes');
phase0_contract(str_contains($public, "s.slug = :slug"), 'public pages must resolve an explicit tenant slug');
phase0_contract(!str_contains($public, "ORDER BY s.id LIMIT 1"), 'public pages must not expose the first global studio');
phase0_contract(str_contains($public, "config('public.default_studio_slug'"), 'a configured public default must be explicit');

echo "Phase 0 platform contract passed.\n";
