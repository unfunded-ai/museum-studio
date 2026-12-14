<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
const APP_VERSION = 'studio-security-test';
$GLOBALS['studio_security_test_config'] = ['app_key' => str_repeat('database-test-key-', 4)];
function config(string $key, mixed $default = null): mixed
{
    $value = $GLOBALS['studio_security_test_config'];
    foreach (explode('.', $key) as $segment) {
        if (!is_array($value) || !array_key_exists($segment, $value)) return $default;
        $value = $value[$segment];
    }
    return $value;
}
require dirname(__DIR__) . '/public/app/request_security.php';
require dirname(__DIR__) . '/public/app/schema.php';

if (!function_exists('apply_studio_security_migration')) {
    throw new RuntimeException('The Studio security migration is missing.');
}

if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    echo "Studio security database test skipped: pdo_mysql is unavailable.\n";
    exit(0);
}

$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$base = preg_replace('/[^a-zA-Z0-9_]/', '', getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test');
$database = $base . '_security';
if (!str_ends_with($database, '_security')) throw new RuntimeException('Refusing to manage an unscoped test database.');

$server = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS `{$database}`");
$server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    migrate($pdo);
    apply_studio_security_migration($pdo);
    apply_studio_security_migration($pdo);

    foreach ([
        ['users', 'security_version'], ['users', 'email_verified_at'],
        ['artworks', 'deleted_at'], ['artworks', 'deleted_by_user_id'], ['artworks', 'delete_purge_after'],
    ] as [$table, $column]) {
        $q = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
        $q->execute([$table, $column]);
        if ((int) $q->fetchColumn() !== 1) throw new RuntimeException("Missing {$table}.{$column}.");
    }
    foreach (['security_attempts', 'account_email_changes', 'media_cleanup_jobs'] as $table) {
        $q = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
        $q->execute([$table]);
        if ((int) $q->fetchColumn() !== 1) throw new RuntimeException("Missing {$table} table.");
    }
    $migrationCount = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE migration_id='0032_studio_security_hardening'")->fetchColumn();
    if ($migrationCount !== 1) throw new RuntimeException('The Studio security migration must be recorded exactly once.');

    $_SERVER = ['REMOTE_ADDR' => '203.0.113.10'];
    $limits = ['subject' => 2, 'requester' => 20, 'global' => 100, 'window' => 600, 'count_success' => false];
    $first = security_begin_attempt($pdo, 'login', 'owner@example.test', $limits);
    $second = security_begin_attempt($pdo, 'login', 'owner@example.test', $limits);
    if ($first === null || $second === null) throw new RuntimeException('Available durable login budgets were refused.');
    security_finish_attempt($pdo, $first, 'failure');
    security_finish_attempt($pdo, $second, 'failure');
    if (security_begin_attempt($pdo, 'login', 'owner@example.test', $limits) !== null) throw new RuntimeException('The durable account budget reset without a session cookie.');
    $_SERVER = ['REMOTE_ADDR' => '203.0.113.11'];
    if (security_begin_attempt($pdo, 'login', 'owner@example.test', $limits) !== null) throw new RuntimeException('Changing requester identity bypassed the durable account budget.');
} finally {
    $server->exec("DROP DATABASE IF EXISTS `{$database}`");
}

echo "Studio security database migration test passed.\n";
