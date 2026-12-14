<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
const APP_VERSION = 'studio-tax-profile-database-test';
require dirname(__DIR__) . '/public/app/schema.php';

$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$base = getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test';
$database = preg_replace('/[^a-zA-Z0-9_]/', '', $base) . '_studio_tax_profile';

if (!str_ends_with($database, '_studio_tax_profile')) {
    throw new RuntimeException('Refusing to manage an unscoped tax-profile test database.');
}

$server = new PDO(
    "mysql:host={$host};port={$port};charset=utf8mb4",
    $user,
    $password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$server->exec("DROP DATABASE IF EXISTS `{$database}`");
$server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $pdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    migrate($pdo);
    migrate($pdo);

    if (!$pdo->query("SELECT 1 FROM schema_migrations WHERE migration_id='0023_studio_tax_profiles'")->fetchColumn()) {
        throw new RuntimeException('The seller tax-profile migration was not recorded.');
    }
    foreach (['studio_tax_profiles', 'studio_tax_registrations'] as $table) {
        $statement = $pdo->prepare(
            'SELECT 1 FROM information_schema.tables WHERE table_schema=:schema_name AND table_name=:table_name'
        );
        $statement->execute(['schema_name' => $database, 'table_name' => $table]);
        if (!$statement->fetchColumn()) {
            throw new RuntimeException("The seller tax-profile migration did not create {$table}.");
        }
    }

    $now = '2026-09-01 18:00:00';
    $userInsert = $pdo->prepare(
        'INSERT INTO users (email,password_hash,display_name,status,created_at,updated_at)
         VALUES (:email,:hash,:name,:status,:created,:updated)'
    );
    $studioInsert = $pdo->prepare(
        'INSERT INTO studios (owner_user_id,name,slug,country_code,currency_code,status,created_at,updated_at)
         VALUES (:owner,:name,:slug,:country,:currency,:status,:created,:updated)'
    );
    $membershipInsert = $pdo->prepare(
        'INSERT INTO studio_memberships (studio_id,user_id,role,created_at) VALUES (:studio,:user,:role,:created)'
    );
    $identities = [];
    foreach ([1, 2] as $number) {
        $userInsert->execute([
            'email' => "tax-owner-{$number}@example.test",
            'hash' => 'test-hash',
            'name' => "Tax Owner {$number}",
            'status' => 'active',
            'created' => $now,
            'updated' => $now,
        ]);
        $userId = (int) $pdo->lastInsertId();
        $studioInsert->execute([
            'owner' => $userId,
            'name' => "Tax Studio {$number}",
            'slug' => "tax-studio-{$number}",
            'country' => 'US',
            'currency' => 'USD',
            'status' => 'active',
            'created' => $now,
            'updated' => $now,
        ]);
        $studioId = (int) $pdo->lastInsertId();
        $membershipInsert->execute(['studio' => $studioId, 'user' => $userId, 'role' => 'owner', 'created' => $now]);
        $identities[] = ['user_id' => $userId, 'studio_id' => $studioId];
    }

    $profileInsert = $pdo->prepare(
        'INSERT INTO studio_tax_profiles
         (studio_id,legal_name,address_line1,address_line2,city,state_code,postal_code,country_code,address_fingerprint,verification_state,created_at,updated_at)
         VALUES (:studio,:legal_name,:line1,NULL,:city,:state,:postal,:country,:fingerprint,:verification,:created,:updated)'
    );
    foreach ($identities as $index => $identity) {
        $profileInsert->execute([
            'studio' => $identity['studio_id'],
            'legal_name' => 'Private Studio ' . ($index + 1),
            'line1' => ($index + 10) . ' Private Way',
            'city' => 'Los Angeles',
            'state' => 'CA',
            'postal' => '90012',
            'country' => 'US',
            'fingerprint' => str_repeat((string) ($index + 1), 64),
            'verification' => 'unverified',
            'created' => $now,
            'updated' => $now,
        ]);
    }

    foreach ([
        ['column' => 'country_code', 'value' => 'CA'],
        ['column' => 'state_code', 'value' => 'XX'],
        ['column' => 'verification_state', 'value' => 'trusted'],
    ] as $invalid) {
        $blocked = false;
        try {
            $pdo->exec(
                "UPDATE studio_tax_profiles SET {$invalid['column']}=" . $pdo->quote($invalid['value'])
                . ' WHERE studio_id=' . (int) $identities[0]['studio_id']
            );
        } catch (PDOException) {
            $blocked = true;
        }
        if (!$blocked) {
            throw new RuntimeException("The database accepted invalid {$invalid['column']} tax-profile data.");
        }
    }

    $registration = $pdo->prepare(
        'INSERT INTO studio_tax_registrations
         (studio_id,state_code,registration_state,registration_reference_last4,confirmed_by_user_id,confirmed_at,updated_at)
         VALUES (:studio,:state,:registration_state,NULL,:user,:confirmed,:updated)'
    );
    $registration->execute([
        'studio' => $identities[0]['studio_id'],
        'state' => 'CA',
        'registration_state' => 'confirmed',
        'user' => $identities[0]['user_id'],
        'confirmed' => $now,
        'updated' => $now,
    ]);

    $crossTenantBlocked = false;
    try {
        $registration->execute([
            'studio' => $identities[1]['studio_id'],
            'state' => 'NY',
            'registration_state' => 'confirmed',
            'user' => $identities[0]['user_id'],
            'confirmed' => $now,
            'updated' => $now,
        ]);
    } catch (PDOException) {
        $crossTenantBlocked = true;
    }
    if (!$crossTenantBlocked) {
        throw new RuntimeException('The database allowed another studio member to confirm a tax registration.');
    }

    $replay = $pdo->prepare(
        'INSERT INTO studio_tax_registrations
         (studio_id,state_code,registration_state,registration_reference_last4,confirmed_by_user_id,confirmed_at,updated_at)
         VALUES (:studio,:state,:registration_state,NULL,:user,:confirmed,:updated)
         ON DUPLICATE KEY UPDATE registration_state=VALUES(registration_state),updated_at=VALUES(updated_at)'
    );
    $replay->execute([
        'studio' => $identities[0]['studio_id'],
        'state' => 'CA',
        'registration_state' => 'confirmed',
        'user' => $identities[0]['user_id'],
        'confirmed' => $now,
        'updated' => $now,
    ]);
    if ((int) $pdo->query('SELECT COUNT(*) FROM studio_tax_profiles')->fetchColumn() !== 2
        || (int) $pdo->query('SELECT COUNT(*) FROM studio_tax_registrations')->fetchColumn() !== 1) {
        throw new RuntimeException('Migration or registration replay duplicated authoritative tax-profile rows.');
    }
} finally {
    $server->exec("DROP DATABASE IF EXISTS `{$database}`");
}

fwrite(STDOUT, "PASS: seller tax profiles are tenant-scoped, validated, and replay-safe in MySQL.\n");
