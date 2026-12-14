<?php
declare(strict_types=1);

/*
 * The setup code: nobody else can set up a copy that was just uploaded.
 *  (a) no code or a wrong code is refused: no settings file, no database connection attempted;
 *  (b) the right code sets the studio up, and setup-code.php is gone afterwards;
 *  (c) asking for /setup-code.php over the web gives a 404 with an empty body, never the code;
 *  (d) an installed copy does not create the file (also checked in setup_closed_after_install_http_test.php);
 *  (e) the browser's time zone is stored when valid and ignored when not.
 * Runs against a temporary copy of public/ served by PHP's own web server.
 */

$root = dirname(__DIR__);
$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
if (!in_array($host, ['127.0.0.1', 'localhost'], true)) { fwrite(STDERR, "Local test database only.\n"); exit(1); }
$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD');
if ($password === false) $password = 'root';
$database = preg_replace('/[^a-zA-Z0-9_]/', '', getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test') . '_setup_code';
$server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS `$database`");
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$user = 'setup_code_t';
$password = 'Setup-code-' . bin2hex(random_bytes(6));
foreach (['localhost', '127.0.0.1', '%'] as $from) {
    $server->exec("DROP USER IF EXISTS '$user'@'$from'");
    $server->exec("CREATE USER '$user'@'$from' IDENTIFIED BY '$password'");
    $server->exec("GRANT ALL ON `$database`.* TO '$user'@'$from'");
}

$copy = sys_get_temp_dir() . '/setup-code-' . bin2hex(random_bytes(4));
mkdir($copy . '/public', 0700, true);
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public', FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($files as $file) {
    $relative = substr($file->getPathname(), strlen($root . '/public'));
    if (str_starts_with($relative, '/uploads/') || str_starts_with($relative, '/storage/') || str_ends_with($relative, 'config.local.php') || str_ends_with($relative, 'setup-code.php')) continue;
    $file->isDir() ? @mkdir($copy . '/public' . $relative, 0700, true) : copy($file->getPathname(), $copy . '/public' . $relative);
}
$log = tempnam(sys_get_temp_dir(), 'setup-code-php-');
$webPort = random_int(39001, 39900);
$process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $log, '-S', '127.0.0.1:' . $webPort, '-t', $copy . '/public'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, $copy);
register_shutdown_function(static function () use ($process, $server, $database, $copy, $log): void {
    @proc_terminate($process);
    try { $server->exec("DROP DATABASE IF EXISTS `$database`"); foreach (['localhost', '127.0.0.1', '%'] as $from) $server->exec("DROP USER IF EXISTS 'setup_code_t'@'$from'"); } catch (Throwable) {}
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($copy, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) { $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname()); }
    @rmdir($copy);
    @unlink($log);
});
for ($i = 0; $i < 100; $i++) { $socket = @fsockopen('127.0.0.1', $webPort, $errno, $error, 0.1); if ($socket) { fclose($socket); break; } usleep(100000); }
$base = 'http://127.0.0.1:' . $webPort;

$failures = [];
$check = static function (bool $condition, string $label) use (&$failures): void { if (!$condition) $failures[] = $label; };

$cookies = [];
$request = static function (string $path, ?array $post = null) use ($base, &$cookies): array {
    $status = 0; $body = '';
    for ($hop = 0; $hop < 6; $hop++) {
        $header = "Connection: close\r\n";
        if ($cookies) $header .= 'Cookie: ' . implode('; ', array_map(static fn($k, $v) => "$k=$v", array_keys($cookies), $cookies)) . "\r\n";
        $options = ['method' => $post === null ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 120];
        if ($post !== null) { $header .= "Content-Type: application/x-www-form-urlencoded\r\n"; $options['content'] = http_build_query($post); }
        $options['header'] = $header;
        $body = (string) @file_get_contents($base . $path, false, stream_context_create(['http' => $options]));
        $location = '';
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) $status = (int) $m[1];
            if (stripos($line, 'Set-Cookie:') === 0 && preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $line, $m)) $cookies[$m[1]] = $m[2];
            if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
        }
        if ($location === '') break;
        $path = preg_replace('#^https?://[^/]+#', '', $location);
        if ($path === '' || $path[0] !== '/') $path = '/studio/' . ltrim($path, './');
        $post = null;
    }
    return [$body, $status];
};
$token = static fn(string $html): string => preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) === 1 ? $m[1] : '';
$alerts = static function (string $html): string {
    preg_match_all('/class="alert[^"]*"[^>]*>([^<]*)</', $html, $m);
    return html_entity_decode(implode(' | ', $m[1]));
};
$codeFile = $copy . '/public/setup-code.php';
$config = $copy . '/public/app/config.local.php';
$readCode = static fn(): string => preg_match('/setup code: ([A-Z0-9]{4}-[A-Z0-9]{4})/', (string) @file_get_contents($codeFile), $m) === 1 ? $m[1] : '';
$signIn = ['studio_name' => 'Maria Paints', 'display_name' => 'Maria', 'email' => 'maria@example.test', 'password' => 'Maria-fixture-2026!', 'password_confirmation' => 'Maria-fixture-2026!'];
$good = ['db_host' => '', 'db_port' => $port === 3306 ? '' : (string) $port, 'db_name' => $database, 'db_user' => $user, 'db_password' => $password];
$submit = static function (array $extra) use ($request, $token, $signIn): string {
    [$page] = $request('/studio/?page=setup');
    [$result] = $request('/studio/?page=setup', ['csrf_token' => $token($page)] + $extra + $signIn);
    return $result;
};

// A listener standing in for a database server: any connection attempt to it would show up here.
$listener = stream_socket_server('tcp://127.0.0.1:0', $lerrno, $lerror);
$listenerPort = (int) substr(strrchr((string) stream_socket_get_name($listener, false), ':'), 1);
stream_set_blocking($listener, false);
$probe = @fsockopen('127.0.0.1', $listenerPort, $e1, $e2, 1);
$probeSeen = @stream_socket_accept($listener, 1) !== false;
if ($probe) fclose($probe);
$check($probeSeen, 'the test listener notices a connection (so silence below means something)');
$decoy = ['db_host' => '127.0.0.1', 'db_port' => (string) $listenerPort, 'db_name' => $database, 'db_user' => $user, 'db_password' => $password];

// The screen makes the file and asks for the code first.
[$page] = $request('/studio/?page=setup');
$code = $readCode();
$check(preg_match('/^[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{4}-[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{4}$/', $code) === 1, 'the first visit creates setup-code.php with an XXXX-XXXX code: ' . $code);
$check(str_starts_with((string) file_get_contents($codeFile), '<?php http_response_code(404); exit;'), 'the file is a PHP file that answers 404 and stops');
$check(preg_match('/<label>Setup code<input name="setup_code"/', $page) === 1 && strpos($page, 'name="setup_code"') < strpos($page, 'name="studio_name"'), 'the Setup code field comes before the studio name');
$check(str_contains($page, 'setup-code.php') && !str_contains($page, $code), 'the screen names the file and never shows the code');
[$again] = $request('/studio/?page=setup');
$check($readCode() === $code, 'a second visit keeps the same code');

// (c) Over the web the file shows nothing.
[$body, $status] = $request('/setup-code.php');
$check($status === 404 && $body === '' && !str_contains($body, $code), "(c) /setup-code.php answers 404 with an empty body (status $status)");

// (a) No code, a wrong code, a near miss: refused, nothing written, nothing connected to.
foreach ([['none', null], ['empty', ''], ['wrong', 'AAAA-AAAA'], ['half', substr($code, 0, 4)]] as [$name, $value]) {
    $extra = $decoy + ($value === null ? [] : ['setup_code' => $value]);
    $result = $alerts($submit($extra));
    $check(str_contains($result, 'That setup code does not match.') && str_contains($result, 'setup-code.php'), "(a) $name code: refused with the plain error: $result");
}
$check(!is_file($config), '(a) refused tries write no settings file');
$check(@stream_socket_accept($listener, 0) === false, '(a) refused tries make no database connection attempt');
$check($readCode() === $code, '(a) the code is unchanged after refused tries');

// (b) The right code, typed lower case without the dash and with spaces, still counts.
$typed = ' ' . strtolower(str_replace('-', '', $code)) . ' ';
$done = $submit(['setup_code' => $typed, 'time_zone' => 'America/Los_Angeles'] + $good);
$check(str_contains($alerts($done), 'Your studio is ready.'), '(b) the right code creates the studio: ' . $alerts($done));
$check(is_file($config), '(b) the settings file is written');
$check(!is_file($codeFile), '(b) setup-code.php is gone after setup');
[$gone] = $request('/setup-code.php');
$check(!str_contains($gone, $code), '(b) the code is not served after setup');

// (e) The valid time zone is stored.
$studioDb = new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$stored = $studioDb->query("SELECT setting_value FROM studio_settings WHERE setting_key = 'time_zone' LIMIT 1")->fetchColumn();
$check(json_decode((string) $stored, true) === 'America/Los_Angeles', '(e) a valid posted time zone is stored: ' . var_export($stored, true));

// (d) Installed: no file is made, and a planted one is ignored.
[$login] = $request('/studio/?page=setup');
$check(!is_file($codeFile), '(d) an installed copy does not create setup-code.php');
$check(!str_contains($login, 'Setup code') && str_contains($login, 'name="password"'), '(d) an installed copy shows sign-in, not setup');
file_put_contents($codeFile, '<?php http_response_code(404); exit; /* Museum.Studio setup code: AAAA-AAAA */');
$cookies = [];
[$page] = $request('/studio/?page=setup');
[$after] = $request('/studio/?page=setup', ['csrf_token' => $token($page), 'setup_code' => 'AAAA-AAAA'] + $good + $signIn);
$check(!str_contains($after, 'Create my studio'), '(d) an installed copy ignores a planted code file');
unlink($codeFile);

// (e) An invalid time zone is ignored: a second fresh copy of the same site, new database.
$server->exec("DROP DATABASE IF EXISTS `$database`");
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
foreach (['localhost', '127.0.0.1', '%'] as $from) $server->exec("GRANT ALL ON `$database`.* TO '$user'@'$from'");
unlink($config);
$cookies = [];
$request('/studio/?page=setup');
$done = $submit(['setup_code' => $readCode(), 'time_zone' => 'Mars/Olympus_Mons'] + $good);
$check(str_contains($alerts($done), 'Your studio is ready.'), '(e) setup with a bad time zone still works: ' . $alerts($done));
$studioDb = new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$stored = $studioDb->query("SELECT setting_value FROM studio_settings WHERE setting_key = 'time_zone' LIMIT 1")->fetchColumn();
$check($stored === false, '(e) an invalid posted time zone is ignored (nothing stored): ' . var_export($stored, true));

$check(trim((string) file_get_contents($log)) === '' || !preg_match('/PHP (Fatal|Warning|Deprecated)/', (string) file_get_contents($log)), 'no PHP errors were logged');

if ($failures !== []) {
    fwrite(STDERR, "Setup code test failed:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "Setup code test passed.\n";
