<?php
declare(strict_types=1);

// Add an artwork with pictures larger than the server accepts in one upload.
// PHP then receives an empty form with no security token. The artist must be
// sent back to the form with one plain line, never the bare "This form
// expired" page. Real HTTP, real sign-in, real multipart upload, against a
// local PHP server whose whole-upload limit is set to 1 MB.
define('STUDIO_OPS', true);
const APP_VERSION = 'artwork-new-too-large-test';
require dirname(__DIR__) . '/public/app/schema.php';

$root = dirname(__DIR__);
$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int)(getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$dbUser = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$dbPassword = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$base = preg_replace('/[^a-zA-Z0-9_]/', '', getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test');
$database = $base . '_artwork_new_too_large';
if (!str_ends_with($database, '_artwork_new_too_large')) throw new RuntimeException('Unscoped test database.');
$serverDb = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $dbUser, $dbPassword,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$configPath = $root . '/public/app/config.local.php';
$configBackup = is_file($configPath) ? file_get_contents($configPath) : null;
$phpServer = null;
$pipes = [];
$serverLog = tempnam(sys_get_temp_dir(), 'studio-too-large-');
$cookie = '';
if ($serverLog === false) throw new RuntimeException('Could not create server log.');
$message = 'Your pictures were too large to send together. Add them in smaller groups or use smaller files.';

function too_large_check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $what);
    echo "ok · {$what}\n";
}

try {
    $serverDb->exec("DROP DATABASE IF EXISTS `{$database}`");
    $serverDb->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $dbUser, $dbPassword,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    migrate($pdo);
    $now = gmdate('Y-m-d H:i:s');
    $password = 'Too-large-upload-2026!';
    $pdo->prepare("INSERT INTO users(email,password_hash,display_name,status,created_at,updated_at)
        VALUES(?,?,'Test Artist','active',?,?)")
        ->execute(['too-large@example.test', password_hash($password, PASSWORD_DEFAULT), $now, $now]);
    $userId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studios(owner_user_id,name,slug,account_kind,country_code,currency_code,status,created_at,updated_at)
        VALUES(?,'Test Studio','too-large-test','artist','US','USD','active',?,?)")
        ->execute([$userId, $now, $now]);
    $studioId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studio_memberships(studio_id,user_id,role,status,version,created_at)
        VALUES(?,?,'owner','active',1,?)")->execute([$studioId, $userId, $now]);

    $config = ['installed' => true, 'app_key' => bin2hex(random_bytes(32)),
        'database' => ['host' => $host, 'port' => $port, 'name' => $database,
            'user' => $dbUser, 'password' => $dbPassword]];
    file_put_contents($configPath, "<?php\ndefined('STUDIO_OPS') || exit;\nreturn " . var_export($config, true) . ";\n");
    $webPort = random_int(30001, 34000);
    $phpServer = proc_open([PHP_BINARY, '-d', 'post_max_size=1M', '-d', 'upload_max_filesize=1M',
        '-S', '127.0.0.1:' . $webPort, '-t', $root . '/public'],
        [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']], $pipes, $root);
    if (!is_resource($phpServer)) throw new RuntimeException('Could not start PHP server.');
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', $webPort, $errorNo, $errorText, 0.1);
        if ($socket) { fclose($socket); $ready = true; break; }
        usleep(100000);
    }
    if (!$ready) throw new RuntimeException('PHP server did not start.');
    $baseUrl = 'http://127.0.0.1:' . $webPort . '/studio/';

    $request = static function (string $url, string $method = 'GET', string $content = '', string $type = 'application/x-www-form-urlencoded') use (&$cookie): array {
        $headers = ['Connection: close'];
        if ($cookie !== '') $headers[] = 'Cookie: ' . $cookie;
        if ($method === 'POST') { $headers[] = 'Content-Type: ' . $type; $headers[] = 'Content-Length: ' . strlen($content); }
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $content,
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30,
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

    [$status, $body] = $request($baseUrl . '?page=login');
    if ($status !== 200 || !preg_match('/name="csrf_token" value="([^"]+)"/', $body, $csrf)) throw new RuntimeException('Sign-in form did not load.');
    [$status] = $request($baseUrl . '?page=login', 'POST', http_build_query([
        'csrf_token' => html_entity_decode($csrf[1], ENT_QUOTES), 'email' => 'too-large@example.test', 'password' => $password,
    ]));
    too_large_check(in_array($status, [302, 303], true), 'Test artist signs in');

    [$status, $form] = $request($baseUrl . '?page=artwork-new');
    too_large_check($status === 200 && str_contains($form, 'data-artwork-form'), 'Add an artwork opens');
    too_large_check(str_contains($form, 'data-post-bytes="1048576"') && str_contains($form, 'data-file-bytes="1048576"'),
        'The form carries the server\'s real limits for the check before sending');
    too_large_check(!str_contains($form, 'data-upload-too-large'), 'A fresh form shows no too-large notice');
    preg_match('/name="csrf_token" value="([^"]+)"/', $form, $token);
    preg_match('/name="intake_key" value="([^"]+)"/', $form, $intake);
    too_large_check(isset($token[1], $intake[1]), 'The form has its security token and intake key');

    // 2 MB of picture against a 1 MB server limit.
    $boundary = '----studio' . bin2hex(random_bytes(8));
    $part = static fn (string $name, string $value): string => "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
    $multipart = $part('csrf_token', html_entity_decode($token[1], ENT_QUOTES))
        . $part('intake_key', $intake[1]) . $part('title', 'Large Picture Work') . $part('completion_mode', 'manual')
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"primary_image\"; filename=\"big.jpg\"\r\nContent-Type: image/jpeg\r\n\r\n"
        . str_repeat('A', 2 * 1024 * 1024) . "\r\n--{$boundary}--\r\n";
    $before = (int)$pdo->query('SELECT COUNT(*) FROM artworks')->fetchColumn();
    [$status, $body, $headers] = $request($baseUrl . '?page=artwork-new', 'POST', $multipart, 'multipart/form-data; boundary=' . $boundary);
    too_large_check($status !== 419 && !str_contains($body, 'This form expired'), 'Too-large upload no longer shows "This form expired"');
    too_large_check($status === 303 && (bool)preg_grep('/^Location:\s*\.\/\?page=artwork-new$/i', $headers), 'Too-large upload returns to Add an artwork');
    too_large_check((int)$pdo->query('SELECT COUNT(*) FROM artworks')->fetchColumn() === $before, 'Nothing half-saved');

    [$status, $back] = $request($baseUrl . '?page=artwork-new');
    too_large_check($status === 200 && str_contains($back, 'role="status">' . h_test($message) . '</div>'), 'The form shows the plain too-large message');
    too_large_check(str_contains($back, 'data-upload-too-large'), 'The returned form asks the page to put the typed words back');
    [, $again] = $request($baseUrl . '?page=artwork-new');
    too_large_check(!str_contains($again, 'data-upload-too-large') && !str_contains($again, 'role="status">' . h_test($message) . '</div>'), 'The notice shows once only');

    // A normal-sized save with a stale token still gets the existing expired-form answer.
    [$status, $body] = $request($baseUrl . '?page=artwork-new', 'POST', http_build_query(['csrf_token' => 'wrong', 'title' => 'x']));
    too_large_check($status === 419, 'A genuinely expired form is still refused');
    echo "PASS: Add an artwork handles too-large uploads without the expired-form page.\n";
} catch (Throwable $e) {
    // No exit here: exit would skip the cleanup below and leave the test settings behind.
    fwrite(STDERR, $e->getMessage() . "\n" . (is_file($serverLog) ? (string) file_get_contents($serverLog) : '') . "\n");
    $failed = true;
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
if (!empty($failed)) exit(1);

function h_test(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
