<?php
declare(strict_types=1);

// The first-time install page must be closed once Studio is installed,
// and must still work on a fresh copy that is not installed yet.
define('STUDIO_OPS', true);
const APP_VERSION = 'setup-closed-after-install-test';
require dirname(__DIR__) . '/public/app/schema.php';

function setup_lock_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$root = dirname(__DIR__);
$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int)(getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$dbUser = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$dbPassword = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$base = preg_replace('/[^a-zA-Z0-9_]/', '', getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test');
$database = $base . '_setup_lock';
$serverDb = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $dbUser, $dbPassword, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$configPath = $root . '/public/app/config.local.php';
$configBackup = is_file($configPath) ? file_get_contents($configPath) : null;
$codeFile = $root . '/public/setup-code.php';
$hadCodeFile = is_file($codeFile);
$serverLog = tempnam(sys_get_temp_dir(), 'studio-setup-lock-');
$phpServer = null;
$pipes = [];
$webPort = random_int(30001, 34000);

$startServer = static function () use (&$phpServer, &$pipes, $root, $serverLog, $webPort): void {
    $phpServer = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $webPort, '-t', $root . '/public'],
        [0=>['pipe','r'], 1=>['file',$serverLog,'a'], 2=>['file',$serverLog,'a']], $pipes, $root);
    setup_lock_check(is_resource($phpServer), 'Could not start PHP server.');
    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', $webPort, $n, $t, 0.1);
        if ($socket) { fclose($socket); return; }
        usleep(100000);
    }
    throw new RuntimeException('PHP server did not start.');
};
$stopServer = static function () use (&$phpServer, &$pipes): void {
    if (is_resource($phpServer)) { proc_terminate($phpServer); foreach ($pipes as $p) if (is_resource($p)) fclose($p); proc_close($phpServer); }
    $phpServer = null;
};
$request = static function (string $method, array $form = []) use ($webPort): array {
    $headers = ['Connection: close'];
    if ($method === 'POST') $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    $ctx = stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",$headers),
        'content'=>$method==='POST'?http_build_query($form):'','ignore_errors'=>true,'follow_location'=>0,'timeout'=>20]]);
    $body = @file_get_contents('http://127.0.0.1:' . $webPort . '/studio/?page=setup', false, $ctx);
    $h = $http_response_header ?? [];
    preg_match('/\s(\d{3})\s/', $h[0] ?? '', $st);
    $location = '';
    foreach ($h as $line) if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
    return [(int)($st[1] ?? 0), (string)$body, $location];
};

try {
    // 1. Installed Studio: setup is closed for reading and for submitting.
    $serverDb->exec("DROP DATABASE IF EXISTS `{$database}`");
    $serverDb->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $dbUser, $dbPassword, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    migrate($pdo);
    $installed = "<?php\ndefined('STUDIO_OPS') || exit;\nreturn " . var_export(['installed'=>true,'app_key'=>bin2hex(random_bytes(32)),
        'database'=>['host'=>$host,'port'=>$port,'name'=>$database,'user'=>$dbUser,'password'=>$dbPassword]], true) . ";\n";
    file_put_contents($configPath, $installed);
    $startServer();

    [$status, , $location] = $request('GET');
    setup_lock_check(in_array($status, [302, 303], true) && str_contains($location, 'page=login'), 'Installed Studio still shows the setup page.');
    [$status, , $location] = $request('POST', ['studio_name'=>'x','display_name'=>'x','email'=>'x@example.test']);
    setup_lock_check(in_array($status, [302, 303], true) && str_contains($location, 'page=login'), 'Installed Studio still accepts setup submissions.');
    setup_lock_check(file_get_contents($configPath) === $installed, 'Installed configuration changed.');
    setup_lock_check($hadCodeFile || !is_file($codeFile), 'An installed copy created setup-code.php.');
    $stopServer();

    // 2. Fresh copy (not installed): the install page still opens.
    file_put_contents($configPath, "<?php\ndefined('STUDIO_OPS') || exit;\nreturn ['installed'=>false];\n");
    $startServer();
    [$status, $body] = $request('GET');
    setup_lock_check($status === 200 && str_contains($body, 'csrf_token'), 'Fresh install page no longer opens.');
    $stopServer();

    echo "Setup page closed after install; fresh install still works.\n";
} finally {
    $stopServer();
    if (!$hadCodeFile) @unlink($codeFile);
    if ($configBackup === null) @unlink($configPath); else file_put_contents($configPath, $configBackup);
    @unlink($serverLog);
    $serverDb->exec("DROP DATABASE IF EXISTS `{$database}`");
}
