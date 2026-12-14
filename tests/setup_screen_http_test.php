<?php
declare(strict_types=1);

/*
 * The one-time setup screen, as an artist meets it on a fresh copy.
 * It asks for three database details and a sign-in, never a server address or port
 * unless the artist opens that part. Wrong details get one plain sentence, never a
 * raw database error. Right details create the studio and the artist can sign in.
 * Runs against a temporary copy of public/ served by PHP's own web server.
 */

$root = dirname(__DIR__);
$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
if (!in_array($host, ['127.0.0.1', 'localhost'], true)) { fwrite(STDERR, "Local test database only.\n"); exit(1); }
$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD');
if ($password === false) $password = 'root';
$database = preg_replace('/[^a-zA-Z0-9_]/', '', getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test') . '_setup_screen';
$server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS `$database`");
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
// The artist's own database user, as a web host would hand it out (the test server's
// root user can skip the password check on some machines, which would hide mistakes).
$adminUser = $user; $adminPassword = $password;
$user = 'setup_screen_t';
$password = 'Setup-screen-' . bin2hex(random_bytes(6));
foreach (['localhost', '127.0.0.1', '%'] as $from) {
    $server->exec("DROP USER IF EXISTS '$user'@'$from'");
    $server->exec("CREATE USER '$user'@'$from' IDENTIFIED BY '$password'");
    $server->exec("GRANT ALL ON `$database`.* TO '$user'@'$from'");
}

// A private copy of the app, so the real checkout never gets a config file.
$copy = sys_get_temp_dir() . '/setup-screen-' . bin2hex(random_bytes(4));
mkdir($copy . '/public', 0700, true);
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public', FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($files as $file) {
    $relative = substr($file->getPathname(), strlen($root . '/public'));
    if (str_starts_with($relative, '/uploads/') || str_starts_with($relative, '/storage/') || str_ends_with($relative, 'config.local.php')) continue;
    $file->isDir() ? @mkdir($copy . '/public' . $relative, 0700, true) : copy($file->getPathname(), $copy . '/public' . $relative);
}
$log = tempnam(sys_get_temp_dir(), 'setup-screen-php-');
$webPort = random_int(39001, 39900);
$process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $log, '-S', '127.0.0.1:' . $webPort, '-t', $copy . '/public'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes, $copy);
register_shutdown_function(static function () use ($process, $server, $database, $copy, $log): void {
    @proc_terminate($process);
    try { $server->exec("DROP DATABASE IF EXISTS `$database`"); foreach (['localhost', '127.0.0.1', '%'] as $from) $server->exec("DROP USER IF EXISTS 'setup_screen_t'@'$from'"); } catch (Throwable) {}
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
    $body = '';
    for ($hop = 0; $hop < 6; $hop++) {
        $header = "Connection: close\r\n";
        if ($cookies) $header .= 'Cookie: ' . implode('; ', array_map(static fn($k, $v) => "$k=$v", array_keys($cookies), $cookies)) . "\r\n";
        $options = ['method' => $post === null ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 120];
        if ($post !== null) { $header .= "Content-Type: application/x-www-form-urlencoded\r\n"; $options['content'] = http_build_query($post); }
        $options['header'] = $header;
        $body = (string) @file_get_contents($base . $path, false, stream_context_create(['http' => $options]));
        $location = '';
        foreach ($http_response_header ?? [] as $line) {
            if (stripos($line, 'Set-Cookie:') === 0 && preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $line, $m)) $cookies[$m[1]] = $m[2];
            if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
        }
        if ($location === '') break;
        $path = preg_replace('#^https?://[^/]+#', '', $location);
        if ($path === '' || $path[0] !== '/') $path = '/studio/' . ltrim($path, './');
        $post = null;
    }
    return [$body, $path];
};
$token = static fn(string $html): string => preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) === 1 ? $m[1] : '';
$alerts = static function (string $html): string {
    preg_match_all('/class="alert[^"]*"[^>]*>([^<]*)</', $html, $m);
    return html_entity_decode(implode(' | ', $m[1]));
};
$signIn = ['studio_name' => 'Maria Paints', 'display_name' => 'Maria', 'email' => 'maria@example.test', 'password' => 'Maria-fixture-2026!', 'password_confirmation' => 'Maria-fixture-2026!'];
// The artist reads the setup code from the uploaded file, as the screen tells them to.
$setupCode = static fn(): string => preg_match('/setup code: ([A-Z0-9]{4}-[A-Z0-9]{4})/', (string) @file_get_contents($copy . '/public/setup-code.php'), $m) === 1 ? $m[1] : '';
$setup = static function (array $details) use ($request, $token, $signIn, $port, $setupCode): string {
    $details += ['db_port' => $port === 3306 ? '' : (string) $port];
    [$page] = $request('/studio/');
    [$result] = $request('/studio/?page=setup', ['csrf_token' => $token($page), 'setup_code' => $setupCode()] + $details + $signIn);
    return $result;
};

// The screen itself.
[$page] = $request('/');
$check(str_contains($page, 'Set up your studio.'), 'a fresh copy opens the setup screen from the plain address');
$check(str_contains($page, 'Your sign-in') && str_contains($page, 'Your database') && str_contains($page, 'Create my studio'), 'the screen has the sign-in, the database part and one button');
$check(!str_contains($page, 'GoDaddy') && !str_contains($page, 'Install Museum.Studio'), 'no host company name and no installer wording');
$check(preg_match('/<details class="setup-advanced">\s*<summary>/', $page) === 1, 'server address and port are folded away, closed');
$check(str_contains($page, 'Not sure how? Ask your own AI') && preg_match('/data-copy-text="I am setting up an app called Museum\.Studio[^"]+"/', $page) === 1, 'the screen offers a ready question for the artist\'s own AI');
// Help-guide links are welcome; nothing to write to is.
$check(preg_match('/mailto:/i', $page) === 0 && preg_match('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+\.[A-Za-z]{2,}/', $page) === 0, 'the setup screen gives no email address to write to');
$check(str_contains($page, 'https://support.museum.studio/documentation/set-up-your-studio/'), 'the setup screen links to the step-by-step setup guide');
$check(preg_match('/name="db_host"[^>]*required/', $page) === 0 && preg_match('/name="db_port"[^>]*required/', $page) === 0, 'server address and port are not required');
$check(preg_match('/<title>Set up, Museum\.Studio/', $page) === 1, 'the tab title says Set up');

// Wrong details: one plain sentence each, never the raw database message, nothing installed.
$wrongPassword = $alerts($setup(['db_name' => $database, 'db_user' => $user, 'db_password' => $password . '-wrong']));
$check(str_contains($wrongPassword, 'The database user or password is not right.'), 'a wrong database password is explained plainly: ' . $wrongPassword);
$unreachable = $alerts($setup(['db_host' => 'db.invalid.example', 'db_name' => $database, 'db_user' => $user, 'db_password' => $password]));
$check(str_contains($unreachable, 'The database could not be reached.'), 'an unreachable server address is explained plainly: ' . $unreachable);
$missing = $alerts($setup(['db_name' => $database . '_missing', 'db_user' => $user, 'db_password' => $password]));
$check(str_contains($missing, 'no database with that name') || str_contains($missing, 'The database name is not right'), 'a wrong database name is explained plainly: ' . $missing);
foreach ([$wrongPassword, $unreachable, $missing] as $message) {
    $check(!str_contains($message, 'SQLSTATE') && !str_contains($message, 'PDO') && !str_contains($message, 'Access denied'), 'no raw database error reaches the artist: ' . $message);
}
$check(!is_file($copy . '/public/app/config.local.php'), 'failed tries install nothing');
[$again] = $request('/studio/');
$check(str_contains($again, '<details class="setup-advanced setup-ai" open>'), 'after a failed try the AI help is already open');
$check(str_contains($again, 'value="Maria Paints"') && str_contains($again, 'value="maria@example.test"'), 'after a failed try the artist does not retype their name and email');

// Right details, with no server address or port typed.
$done = $setup(['db_host' => '', 'db_name' => $database, 'db_user' => $user, 'db_password' => $password]);
$check(str_contains($alerts($done), 'Your studio is ready.'), 'the right details create the studio: ' . $alerts($done));
$check(str_contains($done, 'name="password"') && !str_contains($done, 'Create my studio'), 'setup ends on the sign-in page');
$check(is_file($copy . '/public/app/config.local.php'), 'the settings file is written');
[$login] = $request('/studio/?page=login');
[$home] = $request('/studio/?page=login', ['csrf_token' => $token($login), 'email' => 'maria@example.test', 'password' => 'Maria-fixture-2026!']);
$check(preg_match('/<title>Overview, Museum\.Studio/', $home) === 1, 'the artist signs in with the email and password they chose');

// Support goes to the Help site home with nothing about the artist, and the old hand-off is gone.
$rawLocation = static function (string $path) use ($base, &$cookies): string {
    $header = "Connection: close\r\n" . ($cookies ? 'Cookie: ' . implode('; ', array_map(static fn($k, $v) => "$k=$v", array_keys($cookies), $cookies)) . "\r\n" : '');
    @file_get_contents($base . $path, false, stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'header' => $header]]));
    foreach ($http_response_header ?? [] as $line) if (stripos($line, 'Location:') === 0) return trim(substr($line, 9));
    return '';
};
foreach (['/studio/?page=support', '/studio/?page=support-handoff&to=%2F', '/studio/?page=support-handoff-key'] as $old) {
    $check($rawLocation($old) === 'https://support.museum.studio/', 'old Support address goes to the Help home page, with no token or identity: ' . $old);
}
$check(str_contains($home, 'href="https://support.museum.studio/" target="_blank"') && !str_contains($home, 'support-handoff'), 'the sidebar Support link is a plain link to the Help site');
$handoffFiles = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public', FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->isFile() && preg_match('/\.(php|js|html|cnf)$/', $f->getFilename()) && !str_ends_with($f->getFilename(), 'config.local.php') && str_contains((string) file_get_contents($f->getPathname()), 'support-handoff')) $handoffFiles[] = $f->getPathname();
}
$check($handoffFiles === [], 'no file under public/ mentions support-handoff: ' . implode(', ', $handoffFiles));
$check(preg_match('/Forgot your password\?<\/a><a href="https:\/\/support\.museum\.studio\/"[^>]*>Help<\/a>/', $login) === 1, 'the sign-in page has a small Help link beside Forgot your password');

// The setup screen is gone for good.
$cookies = [];
[$after] = $request('/studio/?page=setup');
$check(!str_contains($after, 'Create my studio') && str_contains($after, 'name="password"'), 'after setup, the setup address only shows sign-in');
$check(trim((string) file_get_contents($log)) === '' || !preg_match('/PHP (Fatal|Warning|Deprecated)/', (string) file_get_contents($log)), 'no PHP errors were logged');

if ($failures !== []) {
    fwrite(STDERR, "Setup screen test failed:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "Setup screen test passed.\n";
