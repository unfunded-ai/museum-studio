<?php
declare(strict_types=1);

// Real HTTP sign-in after another browser tab replaced the Studio session.
define('STUDIO_OPS', true);
const APP_VERSION = 'login-expired-form-runtime-test';
require dirname(__DIR__) . '/public/app/schema.php';

$root = dirname(__DIR__);
$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int)(getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$dbUser = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$dbPassword = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$base = preg_replace('/[^a-zA-Z0-9_]/', '', getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test');
$database = $base . '_login_form_recovery';
if (!str_ends_with($database, '_login_form_recovery')) throw new RuntimeException('Unscoped test database.');
$serverDb = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $dbUser, $dbPassword,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$configPath = $root . '/public/app/config.local.php';
$configBackup = is_file($configPath) ? file_get_contents($configPath) : null;
$phpServer = null;
$pipes = [];
$serverLog = tempnam(sys_get_temp_dir(), 'studio-login-');
$cookie = '';
if ($serverLog === false) throw new RuntimeException('Could not create server log.');

try {
    $serverDb->exec("DROP DATABASE IF EXISTS `{$database}`");
    $serverDb->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $dbUser, $dbPassword,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    migrate($pdo);
    $now = gmdate('Y-m-d H:i:s');
    $password = 'Fresh-login-test-2026!';
    $pdo->prepare("INSERT INTO users(email,password_hash,display_name,status,created_at,updated_at)
        VALUES(?,?,'Test Artist','active',?,?)")
        ->execute(['fresh-login@example.test', password_hash($password, PASSWORD_DEFAULT), $now, $now]);
    $userId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studios(owner_user_id,name,slug,account_kind,country_code,currency_code,status,created_at,updated_at)
        VALUES(?,'Test Studio','fresh-login-test','artist','US','USD','active',?,?)")
        ->execute([$userId, $now, $now]);
    $studioId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studio_memberships(studio_id,user_id,role,status,version,created_at)
        VALUES(?,?,'owner','active',1,?)")->execute([$studioId, $userId, $now]);

    $config = ['installed' => true, 'app_key' => bin2hex(random_bytes(32)),
        'database' => ['host' => $host, 'port' => $port, 'name' => $database,
            'user' => $dbUser, 'password' => $dbPassword]];
    file_put_contents($configPath, "<?php\ndefined('STUDIO_OPS') || exit;\nreturn " . var_export($config, true) . ";\n");
    $webPort = random_int(26001, 30000);
    $phpServer = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $webPort, '-t', $root . '/public'],
        [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']], $pipes, $root);
    if (!is_resource($phpServer)) throw new RuntimeException('Could not start PHP server.');
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', $webPort, $errorNo, $errorText, 0.1);
        if ($socket) { fclose($socket); $ready = true; break; }
        usleep(100000);
    }
    if (!$ready) throw new RuntimeException('PHP server did not start.');
    $url = 'http://127.0.0.1:' . $webPort . '/studio/?page=login';
    $request = static function (string $method, array $form = []) use ($url, &$cookie): array {
        $headers = ['Connection: close'];
        if ($cookie !== '') $headers[] = 'Cookie: ' . $cookie;
        if ($method === 'POST') $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers),
            'content' => $method === 'POST' ? http_build_query($form) : '',
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20,
        ]]);
        $body = @file_get_contents($url, false, $context);
        $responseHeaders = $http_response_header ?? [];
        foreach ($responseHeaders as $header) {
            if (preg_match('/^Set-Cookie:\s*studio_ops_session=([^;]+)/i', $header, $match)) {
                $cookie = 'studio_ops_session=' . $match[1];
            }
        }
        preg_match('/\s(\d{3})\s/', $responseHeaders[0] ?? '', $status);
        return [(int)($status[1] ?? 0), (string)$body, $responseHeaders];
    };

    [$status, $body] = $request('GET');
    if ($status !== 200 || !preg_match('/name="csrf_token" value="([^"]+)"/', $body, $old)) {
        throw new RuntimeException('Initial sign-in form did not load.');
    }
    $cookie = ''; // Browser session was renewed while the form remained open.
    [$status, , $headers] = $request('POST', [
        'csrf_token' => $old[1], 'email' => 'fresh-login@example.test', 'password' => $password,
    ]);
    if ($status !== 303 || !preg_grep('/^Location:\s*\.\/\?page=login$/i', $headers)) {
        throw new RuntimeException('Expired form did not return to sign-in; HTTP ' . $status . '.');
    }
    [$status, $body] = $request('GET');
    if ($status !== 200 || !str_contains($body, 'Your sign-in page expired')
        || !preg_match('/name="csrf_token" value="([^"]+)"/', $body, $fresh)
        || hash_equals($old[1], $fresh[1])) {
        throw new RuntimeException('Fresh sign-in form or explanation missing.');
    }
    [$status] = $request('POST', [
        'csrf_token' => $fresh[1], 'email' => 'fresh-login@example.test', 'password' => $password,
    ]);
    if ($status !== 303) throw new RuntimeException('Fresh form could not sign in; HTTP ' . $status . '.');
    echo "Expired sign-in form recovery and fresh login passed.\n";
} finally {
    if (is_resource($phpServer)) {
        proc_terminate($phpServer);
        foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
        proc_close($phpServer);
    }
    if ($configBackup === null) @unlink($configPath);
    else file_put_contents($configPath, $configBackup);
    @unlink($serverLog);
    $serverDb->exec("DROP DATABASE IF EXISTS `{$database}`");
}
