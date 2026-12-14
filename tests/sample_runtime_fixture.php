<?php
declare(strict_types=1);

// These integration tests must never use an installed artist's database.
// Run serially in a disposable checkout with no application server.
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI test fixture only.');
$sampleHost = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
if (!in_array($sampleHost, ['127.0.0.1', 'localhost'], true)) throw new RuntimeException('Local test database required.');
$samplePort = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$sampleUser = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$samplePassword = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$sampleDatabase = 'studio_sample_test_' . bin2hex(random_bytes(6));
$sampleServer = new PDO("mysql:host={$sampleHost};port={$samplePort};charset=utf8mb4", $sampleUser, $samplePassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$sampleConfigPath = dirname(__DIR__) . '/public/app/config.local.php';
$sampleConfigBackup = is_file($sampleConfigPath) ? file_get_contents($sampleConfigPath) : null;
if ($sampleConfigBackup === false) throw new RuntimeException('Cannot back up local configuration.');
$sampleServer->exec("CREATE DATABASE `{$sampleDatabase}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(static function () use ($sampleServer, $sampleDatabase, $sampleConfigPath, $sampleConfigBackup): void {
    // Restore the app configuration even if test assertions fail.
    if ($sampleConfigBackup === null) {
        if (is_file($sampleConfigPath)) unlink($sampleConfigPath);
    } else {
        file_put_contents($sampleConfigPath, $sampleConfigBackup);
    }
    $sampleServer->exec("DROP DATABASE `{$sampleDatabase}`");
});
$sampleConfig = ['installed' => true, 'app_key' => bin2hex(random_bytes(32)), 'database' => [
    'host' => $sampleHost, 'port' => $samplePort, 'name' => $sampleDatabase,
    'user' => $sampleUser, 'password' => $samplePassword,
]];
if (file_put_contents($sampleConfigPath, "<?php\nreturn " . var_export($sampleConfig, true) . ";\n") === false) {
    throw new RuntimeException('Cannot configure isolated sample test.');
}
require dirname(__DIR__) . '/public/app/bootstrap.php';
if (config('database.name') !== $sampleDatabase) throw new RuntimeException('Unexpected sample database.');
// Files are tenant-scoped outside MySQL. Avoid IDs left by earlier local fixtures.
$sampleFirstStudio = random_int(100000000, 1000000000);
for ($i = 0; $i < 10; $i++) {
    if (file_exists(dirname(__DIR__) . '/museum-studio-data/microsite-images/' . ($sampleFirstStudio + $i))) {
        throw new RuntimeException('Test storage collision; no sample files were changed.');
    }
}
db()->exec('ALTER TABLE studios AUTO_INCREMENT = ' . $sampleFirstStudio);
