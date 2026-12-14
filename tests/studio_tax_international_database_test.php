<?php

declare(strict_types=1);

// Migration 0061 on a real database: a live database from before the change
// upgrades in place, runs safely twice, accepts a Danish address without a
// state, and still refuses every invalid US row.

define('STUDIO_OPS', true);
const APP_VERSION = 'studio-tax-international-database-test';
require dirname(__DIR__) . '/public/app/schema.php';

$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$base = getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test';
$database = preg_replace('/[^a-zA-Z0-9_]/', '', $base) . '_studio_tax_international';
if (!str_ends_with($database, '_studio_tax_international')) {
    throw new RuntimeException('Refusing to manage an unscoped test database.');
}

function intl_db_check(bool $condition, string $message): void
{
    if ($condition) return;
    throw new RuntimeException('International tax database test failed: ' . $message);
}

$server = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS `{$database}`");
$server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    migrate($pdo);

    // Put the table back the way the live site has it before this change.
    $drop = stripos((string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'mariadb') !== false ? 'CONSTRAINT' : 'CHECK';
    $states = "'AL','AK','AZ','AR','CA','CO','CT','DE','DC','FL','GA','HI','ID','IL','IN','IA','KS','KY','LA','ME','MD','MA','MI','MN','MS','MO','MT','NE','NV','NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC','SD','TN','TX','UT','VT','VA','WA','WV','WI','WY'";
    $pdo->exec("ALTER TABLE studio_tax_profiles DROP {$drop} chk_studio_tax_profile_state, DROP COLUMN declared_rate_millionths, DROP COLUMN declared_rate_set_at, DROP COLUMN declared_rate_set_by_user_id");
    $pdo->exec("ALTER TABLE studio_tax_profiles ADD CONSTRAINT chk_studio_tax_profile_country CHECK (country_code = 'US'), ADD CONSTRAINT chk_studio_tax_profile_state CHECK (state_code IN ({$states}))");
    $pdo->exec("DELETE FROM schema_migrations WHERE migration_id='0061_studio_tax_profile_international'");

    $now = '2026-10-13 19:00:00';
    $pdo->prepare('INSERT INTO users (email,password_hash,display_name,status,created_at,updated_at) VALUES (?,?,?,?,?,?)')->execute(['intl-owner@example.test', 'hash', 'Owner', 'active', $now, $now]);
    $userId = (int) $pdo->lastInsertId();
    $studios = [];
    foreach (['us-studio' => 'US', 'dk-studio' => 'DK'] as $slug => $country) {
        $pdo->prepare('INSERT INTO studios (owner_user_id,name,slug,country_code,currency_code,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)')->execute([$userId, $slug, $slug, $country, 'USD', 'active', $now, $now]);
        $studios[$country] = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO studio_memberships (studio_id,user_id,role,created_at) VALUES (?,?,?,?)')->execute([$studios[$country], $userId, 'owner', $now]);
    }
    $profile = $pdo->prepare('INSERT INTO studio_tax_profiles (studio_id,legal_name,address_line1,address_line2,city,state_code,postal_code,country_code,address_fingerprint,verification_state,created_at,updated_at) VALUES (?,?,?,NULL,?,?,?,?,?,?,?,?)');
    $profile->execute([$studios['US'], 'LA Studio', '1 Main St', 'Los Angeles', 'CA', '90012', 'US', str_repeat('a', 64), 'verified', $now, $now]);

    $blockedBefore = false;
    try {
        $profile->execute([$studios['DK'], 'Studio Rowan ApS', 'Boulevarden 1', 'Odense', '', '5000', 'DK', str_repeat('b', 64), 'unverified', $now, $now]);
    } catch (PDOException) {
        $blockedBefore = true;
    }
    intl_db_check($blockedBefore, 'the simulated live table already accepted a Danish address');

    migrate($pdo);
    migrate($pdo);
    intl_db_check((int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE migration_id='0061_studio_tax_profile_international'")->fetchColumn() === 1, 'migration 0061 was not recorded exactly once');
    intl_db_check($pdo->query("SELECT state_code FROM studio_tax_profiles WHERE studio_id={$studios['US']}")->fetchColumn() === 'CA', 'the existing US row changed');
    foreach (['declared_rate_millionths', 'declared_rate_set_at', 'declared_rate_set_by_user_id'] as $column) {
        intl_db_check(schema_column_exists($pdo, 'studio_tax_profiles', $column), "{$column} was not added");
    }

    $profile->execute([$studios['DK'], 'Studio Rowan ApS', 'Boulevarden 1', 'Odense', '', '5000', 'DK', str_repeat('b', 64), 'unverified', $now, $now]);
    $pdo->prepare('UPDATE studio_tax_profiles SET declared_rate_millionths=250000,declared_rate_set_at=?,declared_rate_set_by_user_id=? WHERE studio_id=?')->execute([$now, $userId, $studios['DK']]);
    intl_db_check((int) $pdo->query("SELECT declared_rate_millionths FROM studio_tax_profiles WHERE studio_id={$studios['DK']}")->fetchColumn() === 250000, 'the Danish rate was not stored');

    foreach ([
        [$studios['US'], "state_code='XX'", 'an unknown US state'],
        [$studios['US'], "state_code=''", 'a US address without a state'],
        [$studios['US'], "country_code='CA'", 'a Canadian address with a US state'],
        [$studios['DK'], "state_code='CA'", 'a Danish address with a US state'],
        [$studios['US'], "verification_state='trusted'", 'an unknown verification state'],
    ] as [$studioId, $change, $label]) {
        $blocked = false;
        try {
            $pdo->exec("UPDATE studio_tax_profiles SET {$change} WHERE studio_id={$studioId}");
        } catch (PDOException) {
            $blocked = true;
        }
        intl_db_check($blocked, "the database accepted {$label}");
    }
} finally {
    $server->exec("DROP DATABASE IF EXISTS `{$database}`");
}

fwrite(STDOUT, "PASS: migration 0061 upgrades the live tax table in place, runs safely twice, accepts a Danish address without a state and still refuses invalid US rows.\n");
