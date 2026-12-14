<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
const APP_VERSION = 'payment-department-database-test';
require dirname(__DIR__) . '/public/app/schema.php';
require dirname(__DIR__) . '/public/app/payment_department.php';
require dirname(__DIR__) . '/public/app/payment_checkout.php';
$storeSource = dirname(__DIR__) . '/public/app/payment_store.php';
if (!is_file($storeSource)) {
    fwrite(STDERR, "Payment department database test failed: the PDO payment store is missing\n");
    exit(1);
}
require $storeSource;
foreach (['upsertConnection','saveCredentialBundle','loadCredentialBundle'] as $method) {
    if (!method_exists(PdoPaymentDepartmentStore::class, $method)) {
        fwrite(STDERR, "Payment department database test failed: {$method} is missing\n");
        exit(1);
    }
}

$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$base = getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test';
$database = preg_replace('/[^a-zA-Z0-9_]/', '', $base) . '_payment_department';

if (!str_ends_with($database, '_payment_department')) {
    throw new RuntimeException('Refusing to manage an unscoped test database.');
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

    $requiredTables = [
        'studio_payment_preferences',
        'payment_connections',
        'payment_connection_credentials',
        'payment_authorization_attempts',
        'payment_test_attempts',
        'payment_webhook_events',
        'payment_connection_events',
        'payment_checkouts',
    ];
    $query = $pdo->prepare(
        'SELECT table_name FROM information_schema.tables
         WHERE table_schema = :schema_name AND table_name = :table_name'
    );
    foreach ($requiredTables as $table) {
        $query->execute(['schema_name' => $database, 'table_name' => $table]);
        if ($query->fetchColumn() !== $table) {
            throw new RuntimeException("Payment department migration did not create {$table}.");
        }
    }

    $now = '2026-08-31 18:00:00';
    $pdo->prepare('INSERT INTO users (email,password_hash,display_name,status,created_at,updated_at) VALUES (:email,:hash,:name,:status,:created,:updated)')->execute([
        'email' => 'payment-owner@example.test',
        'hash' => 'test-hash',
        'name' => 'Payment Owner',
        'status' => 'active',
        'created' => $now,
        'updated' => $now,
    ]);
    $userId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO studios (owner_user_id,name,slug,country_code,currency_code,status,created_at,updated_at) VALUES (:owner,:name,:slug,:country,:currency,:status,:created,:updated)')->execute([
        'owner' => $userId,
        'name' => 'Payment Studio',
        'slug' => 'payment-studio',
        'country' => 'US',
        'currency' => 'USD',
        'status' => 'active',
        'created' => $now,
        'updated' => $now,
    ]);
    $studioId = (int) $pdo->lastInsertId();
    $store = new PdoPaymentDepartmentStore($pdo);
    $preference = $store->initializePreference($studioId, 'USD', 'paypal', $now);
    if ($preference['selected_provider'] !== 'paypal' || (int) $preference['row_version'] !== 1) {
        throw new RuntimeException('The payment preference was not initialized deterministically.');
    }
    $updated = payment_department_select_provider(
        $store,
        $studioId,
        $userId,
        'paypal',
        'test',
        new DateTimeImmutable($now, new DateTimeZone('UTC'))
    );
    if ($updated['selected_provider'] !== 'paypal' || $updated['checkout_enabled'] || $updated['active_connection_id'] !== null) {
        throw new RuntimeException('The PDO store did not persist a fail-closed provider switch.');
    }
    $saved = $store->loadPreference($studioId);
    if (!is_array($saved) || $saved['selected_provider'] !== 'paypal' || (int) $saved['row_version'] !== 2) {
        throw new RuntimeException('The PDO store did not read back the selected provider and version.');
    }
    if ((int) $pdo->query('SELECT COUNT(*) FROM payment_connection_events')->fetchColumn() !== 1) {
        throw new RuntimeException('The PDO store did not append the provider selection event.');
    }
    $connection=$store->upsertConnection(['studio_id'=>$studioId,'provider'=>'paypal','environment'=>'live','lifecycle_state'=>'enabled','provider_account_reference'=>'own-0123456789abcdef','display_label'=>'PayPal AbCdEf'.chr(0xE2).chr(0x80).chr(0xA2),'capabilities'=>['authorization_path'=>'own_codes','production_authorized'=>true],'last_checked_at'=>$now,'created_at'=>$now,'updated_at'=>$now]);
    $readback=(new PdoPaymentDepartmentStore($pdo))->loadConnections($studioId,'live')['paypal']??null;
    if(!is_array($readback)||($readback['capabilities']['authorization_path']??'')!=='own_codes')throw new RuntimeException('Connection was not persisted.');
    if($store->loadConnections($studioId+1,'live')!==[])throw new RuntimeException('Another studio inherited the payment account.');
    if($store->loadCredentialBundle($studioId,(int)$connection['id'])!==null)throw new RuntimeException('A credential was fabricated.');
    if($store->loadPreference($studioId)['checkout_enabled'])throw new RuntimeException('Connecting switched checkout on.');
    fwrite(STDOUT,"PASS: connection readback, cross-studio isolation and checkout off after connecting.\n");
} finally {
    $server->exec("DROP DATABASE IF EXISTS `{$database}`");
}

fwrite(STDOUT, "PASS: payment department migration creates its authoritative tables.\n");
