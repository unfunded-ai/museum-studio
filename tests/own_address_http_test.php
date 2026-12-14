<?php
declare(strict_types=1);

/*
 * A copy knows its own address and never any company server.
 * Runs against a temporary copy of public/ served by PHP's own web server, like
 * setup_screen_http_test.php, with the web server's mail handed to a script that
 * only files each message, so the real password-reset email can be read:
 *  - setup records the address the copy was installed on;
 *  - the password-reset link starts with that address and /studio/;
 *  - a forged Host header changes nothing in the link;
 *  - a copy installed on plain http keeps working on http: no redirect to another
 *    host, sign-in works, and the session cookie is not marked Secure;
 *  - an https copy is only ever sent to the https form of the SAME host;
 *  - no company server name is left anywhere under public/.
 */

$root = dirname(__DIR__);
$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
if (!in_array($host, ['127.0.0.1', 'localhost'], true)) { fwrite(STDERR, "Local test database only.\n"); exit(1); }
$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD');
if ($password === false) $password = 'root';
$database = preg_replace('/[^a-zA-Z0-9_]/', '', getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test') . '_own_address';
$server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS `$database`");
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$user = 'own_address_t';
$password = 'Own-address-' . bin2hex(random_bytes(6));
foreach (['localhost', '127.0.0.1', '%'] as $from) {
    $server->exec("DROP USER IF EXISTS '$user'@'$from'");
    $server->exec("CREATE USER '$user'@'$from' IDENTIFIED BY '$password'");
    $server->exec("GRANT ALL ON `$database`.* TO '$user'@'$from'");
}

$copy = sys_get_temp_dir() . '/own-address-' . bin2hex(random_bytes(4));
mkdir($copy . '/public', 0700, true);
mkdir($copy . '/mail', 0700, true);
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public', FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($files as $file) {
    $relative = substr($file->getPathname(), strlen($root . '/public'));
    if (str_starts_with($relative, '/uploads/') || str_starts_with($relative, '/storage/') || str_ends_with($relative, 'config.local.php')) continue;
    $file->isDir() ? @mkdir($copy . '/public' . $relative, 0700, true) : copy($file->getPathname(), $copy . '/public' . $relative);
}
// The web server's mail: file each message instead of sending it.
$sendmail = $copy . '/file-mail.sh';
file_put_contents($sendmail, "#!/bin/sh\ncat > " . escapeshellarg($copy . '/mail') . "/message-\$(date +%s%N)-\$\$.eml\n");
chmod($sendmail, 0700);
$log = tempnam(sys_get_temp_dir(), 'own-address-php-');
$webPort = random_int(39001, 39900);
$process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $log, '-d', 'sendmail_path=' . $sendmail, '-S', '127.0.0.1:' . $webPort, '-t', $copy . '/public'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, $copy);
register_shutdown_function(static function () use ($process, $server, $database, $copy, $log): void {
    @proc_terminate($process);
    try { $server->exec("DROP DATABASE IF EXISTS `$database`"); foreach (['localhost', '127.0.0.1', '%'] as $from) $server->exec("DROP USER IF EXISTS 'own_address_t'@'$from'"); } catch (Throwable) {}
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($copy, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) { $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname()); }
    @rmdir($copy);
    @unlink($log);
});
for ($i = 0; $i < 100; $i++) { $socket = @fsockopen('127.0.0.1', $webPort, $errno, $error, 0.1); if ($socket) { fclose($socket); break; } usleep(100000); }
$base = 'http://127.0.0.1:' . $webPort;
$ownAddress = 'http://127.0.0.1:' . $webPort;

$failures = [];
$check = static function (bool $condition, string $label) use (&$failures): void { if (!$condition) $failures[] = $label; };

// One browser per Host name. Redirects are NOT followed: the answer itself is what is checked.
$jars = [];
$request = static function (string $path, ?array $post = null, string $hostHeader = '') use ($base, &$jars): array {
    $jar = &$jars[$hostHeader];
    $jar ??= [];
    $header = "Connection: close\r\n";
    if ($hostHeader !== '') $header .= "Host: $hostHeader\r\n";
    if ($jar) $header .= 'Cookie: ' . implode('; ', array_map(static fn($k, $v) => "$k=$v", array_keys($jar), $jar)) . "\r\n";
    $options = ['method' => $post === null ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 120];
    if ($post !== null) { $header .= "Content-Type: application/x-www-form-urlencoded\r\n"; $options['content'] = http_build_query($post); }
    $options['header'] = $header;
    $body = (string) @file_get_contents($base . $path, false, stream_context_create(['http' => $options]));
    $location = ''; $cookieLines = []; $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) $status = (int) $m[1];
        if (stripos($line, 'Set-Cookie:') === 0) { $cookieLines[] = $line; if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $line, $m)) $jar[$m[1]] = $m[2]; }
        if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
    }
    return ['body' => $body, 'status' => $status, 'location' => $location, 'cookies' => $cookieLines];
};
/** Follow redirects that stay on this server's own paths; fail loudly on any other host. */
$follow = static function (string $path, ?array $post = null, string $hostHeader = '') use ($request): array {
    for ($hop = 0; $hop < 6; $hop++) {
        $answer = $request($path, $post, $hostHeader);
        if ($answer['location'] === '') return $answer;
        $path = preg_replace('#^https?://[^/]+#', '', $answer['location']);
        if ($path === '' || $path[0] !== '/') $path = '/studio/' . ltrim($path, './');
        $post = null;
    }
    return $answer;
};
$token = static fn(string $html): string => preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) === 1 ? $m[1] : '';
$signIn = ['studio_name' => 'Maria Paints', 'display_name' => 'Maria', 'email' => 'maria@example.test', 'password' => 'Maria-fixture-2026!', 'password_confirmation' => 'Maria-fixture-2026!'];

// 1. A fresh setup records the address the copy was installed on.
$page = $follow('/studio/')['body'];
$setupCodeValue = preg_match('/setup code: ([A-Z0-9]{4}-[A-Z0-9]{4})/', (string) @file_get_contents($copy . '/public/setup-code.php'), $codeMatch) === 1 ? $codeMatch[1] : '';
$follow('/studio/?page=setup', ['csrf_token' => $token($page), 'setup_code' => $setupCodeValue, 'db_host' => '', 'db_port' => $port === 3306 ? '' : (string) $port, 'db_name' => $database, 'db_user' => $user, 'db_password' => $password] + $signIn);
$configFile = $copy . '/public/app/config.local.php';
$check(is_file($configFile), 'setup wrote the settings file');
define('STUDIO_OPS', true);
$config = is_file($configFile) ? (array) require $configFile : [];
$check(($config['app']['public_origin'] ?? '') === $ownAddress, 'setup recorded the install address as app.public_origin: ' . var_export($config['app']['public_origin'] ?? null, true));
$check(!empty($config['installed']) && is_array($config['database'] ?? null) && strlen((string) ($config['app_key'] ?? '')) === 64, 'the settings file still holds installed, app_key and database');

// 2. The password-reset email link starts with that address and /studio/.
$messages = static function () use ($copy): array {
    $found = glob($copy . '/mail/*.eml') ?: [];
    sort($found);
    return array_map(static fn(string $f): string => quoted_printable_decode((string) file_get_contents($f)), $found);
};
$resetLink = static fn (string $message): string => preg_match('#(https?://[^\s"<>]+page=reset-password[^\s"<>]*)#', $message, $m) === 1 ? $m[1] : '';
$askForReset = static function (string $hostHeader) use ($follow, $token): void {
    $form = $follow('/studio/?page=forgot-password', null, $hostHeader)['body'];
    $follow('/studio/?page=forgot-password', ['csrf_token' => $token($form), 'email' => 'maria@example.test'], $hostHeader);
};
$askForReset('');
$sent = $messages();
$check(count($sent) === 1, 'one reset email was handed to the web server\'s mail, got ' . count($sent));
$link = $resetLink($sent[0] ?? '');
$check($link !== '' && str_starts_with($link, $ownAddress . '/studio/'), 'the reset link starts with the install address and /studio/: ' . $link);
$check(!str_contains($sent[0] ?? '', 'href="https://museum.studio/"') && str_contains($sent[0] ?? '', 'href="' . $ownAddress . '/"'), 'the email footer link goes to this install\'s own website address');

// 3. A forged Host header does not change the link.
$askForReset('evil.example');
$sent = $messages();
$check(count($sent) === 2, 'the forged-Host request also produced one email, got ' . count($sent));
$forgedLink = $resetLink($sent[1] ?? '');
$check($forgedLink !== '' && str_starts_with($forgedLink, $ownAddress . '/studio/') && !str_contains($sent[1] ?? '', 'evil.example'), 'a forged Host header does not reach the email: ' . $forgedLink);

// 4. A copy installed on plain http keeps working on http, whatever name it is opened by.
foreach (['', 'maria-paints.example', 'evil.example'] as $name) {
    $answer = $request('/studio/?page=login', null, $name);
    $where = strtolower($answer['location']);
    $label = $name === '' ? 'the install address' : $name;
    $check($answer['status'] === 200 && $where === '', "plain http on $label answers directly, no redirect (status {$answer['status']}, Location '{$answer['location']}')");
    $check(preg_match('#^https?://#', $where) !== 1, "plain http on $label is never sent to another address");
}
$login = $request('/studio/?page=login', null, 'cookie-probe.example');
$cookieFlags = implode(' ', $login['cookies']);
$check($cookieFlags !== '' && stripos($cookieFlags, 'secure') === false && stripos($cookieFlags, 'HttpOnly') !== false && stripos($cookieFlags, 'SameSite=Lax') !== false, 'on plain http the session cookie is HttpOnly and SameSite=Lax, and not Secure: ' . $cookieFlags);
$home = $follow('/studio/?page=login', ['csrf_token' => $token($login['body']), 'email' => 'maria@example.test', 'password' => 'Maria-fixture-2026!'], 'cookie-probe.example')['body'];
$check(preg_match('/<title>Overview, Museum\.Studio/', $home) === 1, 'sign-in works on plain http under a real-looking host name');
$headers = [];
$probe = $request('/studio/?page=login', null, 'header-probe.example');
$check($probe['status'] === 200, 'the security headers are still sent on plain http');
$raw = (string) @file_get_contents($base . '/studio/?page=login', false, stream_context_create(['http' => ['ignore_errors' => true, 'header' => "Host: header-probe-2.example\r\nConnection: close\r\n"]]));
$sentHeaders = implode("\n", $http_response_header ?? []);
foreach (['X-Content-Type-Options: nosniff', 'Referrer-Policy:', 'Permissions-Policy:', 'Content-Security-Policy:', 'X-Frame-Options: SAMEORIGIN'] as $must) {
    $check(stripos($sentHeaders, $must) !== false, "plain http still sends $must");
}
$check(stripos($sentHeaders, 'Strict-Transport-Security') === false, 'no HSTS is sent over plain http');

// 5. The rules, checked directly: https is only ever sent to the https form of the SAME host.
require_once $root . '/public/app/request_security.php';
$policy = static fn(array $server, ?string $own): array => request_security_policy($server + ['REMOTE_ADDR' => '203.0.113.5', 'REQUEST_URI' => '/studio/?page=login'], [], $own);
$p = $policy(['HTTP_HOST' => 'mariapaints.example'], 'https://mariapaints.example');
$check($p['redirect'] === 'https://mariapaints.example/studio/?page=login', 'an https copy opened on http goes to the https form of the same host: ' . var_export($p['redirect'], true));
$p = $policy(['HTTP_HOST' => 'MariaPaints.example:80'], 'https://mariapaints.example');
$check($p['redirect'] === 'https://mariapaints.example/studio/?page=login', 'the host is compared without case or port');
$p = $policy(['HTTP_HOST' => 'evil.example'], 'https://mariapaints.example');
$check($p['redirect'] === null, 'a different host is never redirected to the install, nor anywhere');
$p = $policy(['HTTP_HOST' => 'mariapaints.example'], 'http://mariapaints.example');
$check($p['redirect'] === null && $p['secure_cookie'] === false, 'a copy recorded on http has no redirect and no Secure cookie');
$p = $policy(['HTTP_HOST' => 'mariapaints.example'], '');
$check($p['redirect'] === null && $p['secure_cookie'] === false, 'a copy with no recorded address has no redirect and no Secure cookie');
$p = $policy(['HTTP_HOST' => 'mariapaints.example', 'HTTPS' => 'on'], 'https://mariapaints.example');
$check($p['redirect'] === null && $p['secure_cookie'] === true && isset($p['headers']['Strict-Transport-Security']), 'on https there is no redirect, the cookie is Secure and HSTS is sent');
$p = $policy(['HTTP_HOST' => 'mariapaints.example', 'REQUEST_URI' => '//evil.example/x'], 'https://mariapaints.example');
$check($p['redirect'] === 'https://mariapaints.example//evil.example/x', 'a path can never turn into another host');
foreach (['https://a.example/path', 'https://user@a.example', 'javascript:alert(1)', "https://a.example\r\nX: y", 'https://', 'https://a_b.example', 'ftp://a.example', 'https://a.example:99999', ' '] as $bad) {
    $check(studio_clean_origin($bad) === '', 'an invalid address is refused: ' . json_encode($bad));
}
$check(studio_clean_origin('HTTPS://Maria-Paints.COM:443/') === 'https://maria-paints.com' && studio_clean_origin('http://127.0.0.1:8080') === 'http://127.0.0.1:8080', 'valid addresses are normalized');
$check(studio_origin_choice('http://mariapaints.example', 'https://mariapaints.example') === 'https://mariapaints.example', 'a copy set up before the host had a certificate uses https once it is reached on https');
$check(studio_origin_choice('http://mariapaints.example', 'https://evil.example') === 'http://mariapaints.example' && studio_origin_choice('https://mariapaints.example', 'http://mariapaints.example') === 'https://mariapaints.example' && studio_origin_choice('https://mariapaints.example', 'https://evil.example') === 'https://mariapaints.example', 'the recorded host is never replaced, and https is never given up');
$check(studio_origin_choice('', 'http://old.example') === 'http://old.example', 'only a copy with nothing recorded uses the request address');

// 6. No company server name is left in the code.
$left = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public', FilesystemIterator::SKIP_DOTS)) as $f) {
    if (!$f->isFile() || str_ends_with($f->getFilename(), 'config.local.php')) continue;
    if (!preg_match('/\.(php|js|html|css|json|webmanifest|svg|htaccess|txt|md)$/i', $f->getFilename()) && $f->getFilename() !== '.htaccess') continue;
    $text = (string) file_get_contents($f->getPathname());
    foreach (['app.museum.studio', 'manager.museum.studio'] as $name) {
        if (str_contains($text, $name)) $left[] = substr($f->getPathname(), strlen($root) + 1) . ' has ' . $name;
    }
}
$check($left === [], 'none of the company server names is left under public/: ' . implode('; ', $left));
foreach (['owner_access', 'staff_access', 'owner_direct_access', 'account_lifecycle_api', 'studio_brand_head'] as $gone) {
    $check(!is_file($root . '/public/app/' . $gone . '.php'), "$gone.php is gone");
}

$errors = trim((string) file_get_contents($log));
$check($errors === '' || !preg_match('/PHP (Fatal|Warning|Deprecated|Notice)/', $errors), 'no PHP errors were logged: ' . substr($errors, 0, 300));

if ($failures !== []) {
    fwrite(STDERR, "Own address test failed:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "Own address test passed.\n";
