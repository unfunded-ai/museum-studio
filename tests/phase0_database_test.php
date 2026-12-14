<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
const APP_VERSION = 'phase0-test';
require dirname(__DIR__) . '/public/app/schema.php';

$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$base = getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test';
$database = preg_replace('/[^a-zA-Z0-9_]/', '', $base) . '_phase0';
if (!str_ends_with($database, '_phase0')) {
    throw new RuntimeException('Refusing to manage an unscoped test database.');
}

$server = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $password, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$server->exec("DROP DATABASE IF EXISTS `{$database}`");
$server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    migrate($pdo);

    $migrations = $pdo->query('SELECT migration_id FROM schema_migrations ORDER BY migration_id')->fetchAll(PDO::FETCH_COLUMN);
    $expected = [
        '0001_legacy_baseline',
        '0002_tenant_context',
        '0003_activity_integrity',
        '0004_gallery_office_core',
        '0005_gallery_tenant_constraints',
        '0006_movement_tenant_constraints',
        '0007_gallery_finance_parent_keys',
        '0008_gallery_sales_and_rentals',
        '0009_gallery_settlements',
        '0010_gallery_rental_contracts',
        '0011_gallery_rental_custody_receipts',
        '0012_artist_commission_requests',
        '0013_artwork_wall_views',
        '0014_automatic_studio_migrations',
        '0016_sales_archive',
        '0017_subscriber_shipping_pricing',
        '0018_studio_payment_department',
        '0019_payment_safe_test_evidence',
        '0019_secure_competitor_imports',
        '0020_payment_checkout_snapshots',
        '0020_secure_import_url_queue',
        '0021_payment_recovery_controls',
        '0021_secure_import_operation_journal',
        '0022_shared_import_product_scope',
        '0023_studio_tax_profiles',
        '0024_government_tax_data',
        '0025_government_tax_postal_ranges',
        '0026_government_tax_address_boundaries',
        '0027_payment_tax_snapshots',
        '0027_studio_declared_tax_rate',
        '0028_studio_tax_service',
        '0029_checkout_tax_receipt_bytes',
        '0030_artwork_ai_drafts',
        '0032_studio_security_hardening',
        '0034_artist_commission_jobs',
        '0035_email_delivery_events',
        '20260909_signup_samples',
    ];
    // Every listed migration is recorded, none twice, and a second run adds nothing.
    // Newer migrations (0037 onward) may follow; the list is the floor, not the ceiling.
    migrate($pdo);
    $again = $pdo->query('SELECT migration_id FROM schema_migrations ORDER BY migration_id')->fetchAll(PDO::FETCH_COLUMN);
    if (array_diff($expected, $migrations) || count($migrations) !== count(array_unique($migrations)) || $again !== $migrations) {
        throw new RuntimeException('Versioned migrations were not recorded exactly once.');
    }

    $now = gmdate('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO users (email,password_hash,display_name,status,created_at,updated_at) VALUES ("owner@example.test","hash","Owner","active",:created_at,:updated_at)')->execute(['created_at' => $now, 'updated_at' => $now]);
    $userId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO studios (owner_user_id,name,slug,country_code,currency_code,status,created_at,updated_at) VALUES (:owner,"Artist Test","artist-test","US","USD","active",:created_at,:updated_at)')->execute(['owner' => $userId, 'created_at' => $now, 'updated_at' => $now]);
    $studioId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO studio_memberships (studio_id,user_id,role,created_at) VALUES (:studio,:user,"owner",:now)')->execute(['studio' => $studioId, 'user' => $userId, 'now' => $now]);

    $accountKind = $pdo->query("SELECT account_kind FROM studios WHERE id = {$studioId}")->fetchColumn();
    $membership = $pdo->query("SELECT status, version FROM studio_memberships WHERE studio_id = {$studioId} AND user_id = {$userId}")->fetch();
    if ($accountKind !== 'artist' || $membership['status'] !== 'active' || (int) $membership['version'] !== 1) {
        throw new RuntimeException('Existing-account defaults are not safe.');
    }

    $pdo->prepare('INSERT INTO studios (owner_user_id,name,slug,account_kind,country_code,currency_code,status,created_at,updated_at) VALUES (:owner,"Gallery Test","gallery-test","gallery","US","USD","active",:created_at,:updated_at)')->execute(['owner' => $userId, 'created_at' => $now, 'updated_at' => $now]);
    $galleryStudioId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO represented_artists (studio_id,created_by_user_id,display_name,status,created_at,updated_at) VALUES (:studio,:user,"Other Tenant Artist","active",:created_at,:updated_at)')->execute(['studio' => $galleryStudioId, 'user' => $userId, 'created_at' => $now, 'updated_at' => $now]);
    $otherArtistId = (int) $pdo->lastInsertId();
    $crossTenantBlocked = false;
    try {
        $pdo->prepare('INSERT INTO artworks (studio_id,created_by_user_id,represented_artist_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,record_status,availability_status,created_at,updated_at) VALUES (:studio,:user,:artist,"TEST-1","Cross tenant","Painting",2026,"Canvas",0,"USD","draft","not_set",:created_at,:updated_at)')->execute(['studio' => $studioId, 'user' => $userId, 'artist' => $otherArtistId, 'created_at' => $now, 'updated_at' => $now]);
    } catch (PDOException) {
        $crossTenantBlocked = true;
    }
    if (!$crossTenantBlocked) {
        throw new RuntimeException('The database allowed a cross-tenant artist relationship.');
    }

    $pdo->prepare('INSERT INTO locations (studio_id,name,location_type,status,created_at,updated_at) VALUES (:studio,"Other storage","storage","active",:created_at,:updated_at)')->execute(['studio' => $galleryStudioId, 'created_at' => $now, 'updated_at' => $now]);
    $otherLocationId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO artworks (studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,record_status,availability_status,created_at,updated_at) VALUES (:studio,:user,"TEST-2","Owned work","Painting",2026,"Canvas",0,"USD","draft","not_set",:created_at,:updated_at)')->execute(['studio' => $studioId, 'user' => $userId, 'created_at' => $now, 'updated_at' => $now]);
    $ownedArtworkId = (int) $pdo->lastInsertId();
    $crossTenantMovementBlocked = false;
    try {
        $pdo->prepare('INSERT INTO artwork_movements (studio_id,artwork_id,from_location_id,movement_type,moved_by_user_id,moved_at) VALUES (:studio,:artwork,:location,"transfer",:user,:moved_at)')->execute(['studio' => $studioId, 'artwork' => $ownedArtworkId, 'location' => $otherLocationId, 'user' => $userId, 'moved_at' => $now]);
    } catch (PDOException) {
        $crossTenantMovementBlocked = true;
    }
    if (!$crossTenantMovementBlocked) {
        throw new RuntimeException('The database allowed a cross-tenant movement location.');
    }

    foreach (['idempotency_keys', 'represented_artists', 'locations', 'artwork_movements'] as $table) {
        $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = :schema AND table_name = :table');
        $check->execute(['schema' => $database, 'table' => $table]);
        if ((int) $check->fetchColumn() !== 1) {
            throw new RuntimeException('Missing Phase 0 table: ' . $table);
        }
    }

    migrate($pdo);
    if ((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() !== count($migrations)) {
        throw new RuntimeException('A second request replayed or duplicated migrations.');
    }
} finally {
    $server->exec("DROP DATABASE IF EXISTS `{$database}`");
}

echo "Phase 0 database migration test passed.\n";
