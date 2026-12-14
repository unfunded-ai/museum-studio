<?php
declare(strict_types=1);

// Built-in email: with no API key, mail goes out through the web server's own mail().
// Headers, sender address, injection, and what the password-reset screen says.
// The mail() call is swapped for a recorder; nothing is sent. Local disposable database.
define('STUDIO_OPS', true);
const APP_VERSION = 'built-in-mail-test';
$GLOBALS['cfg'] = ['app_key' => 'test-key-0123456789abcdef0123456789abcdef', 'app.public_origin' => 'https://www.mariapaints.example', 'app.canonical_origin' => 'https://www.mariapaints.example'];
function config(string $key, mixed $default = null): mixed { return array_key_exists($key, $GLOBALS['cfg']) ? $GLOBALS['cfg'][$key] : $default; }
function client_ip(): string { return '127.0.0.1'; }
function installed(): bool { return true; }
require dirname(__DIR__) . '/public/app/schema.php';
require dirname(__DIR__) . '/public/app/auth.php';
require dirname(__DIR__) . '/public/app/mail.php';
function db(): PDO { return $GLOBALS['mail_pdo']; }
function url(string $page, array $params = []): string { return './?' . http_build_query(['page' => $page] + $params); }
function check(bool $ok, string $message): void { if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } echo "PASS: $message\n"; }

$sent = [];
$accept = true;
mail_builtin_transport(function (string $to, string $subject, string $body, string $headers, string $params) use (&$sent, &$accept): bool {
    $sent[] = compact('to', 'subject', 'body', 'headers', 'params');
    return $accept;
});

$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
if (!in_array($host, ['127.0.0.1', 'localhost'], true)) throw new RuntimeException('Local fixture only.');
$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$database = 'studio_builtin_mail_' . bin2hex(random_bytes(5));
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $password, $options);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $GLOBALS['mail_pdo'] = new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4", $user, $password, $options);
    $pdo = db();
    migrate($pdo);
    create_initial_account($pdo, ['email' => 'maria@example.test', 'password' => 'Fixture-only-2026!', 'display_name' => 'María Núñez', 'studio_name' => 'Maria Paints Studio']);
    $studioId = (int) $pdo->query('SELECT id FROM studios LIMIT 1')->fetchColumn();

    // (a) No key: the built-in driver is chosen and builds a correct message.
    check(!mail_api_configured() && mail_provider() === 'builtin' && mail_configured(), 'with no API key the built-in sender is chosen');
    $result = send_email($studioId, 'maria@example.test', 'María Núñez', 'Café ☕ news', "Line one\nLine two", 'test:1', 'collector@example.test', '<p>Hello <b>there</b></p>');
    check($result === 'sent' && count($sent) === 1, 'send_email hands the message to mail() and reports sent');
    $m = $sent[0];
    check($m['to'] === 'maria@example.test', 'the recipient is the bare address');
    check(!preg_match('/^To:/mi', $m['headers']), 'the header block carries no To line (mail() adds it; two To lines get the message refused)');
    check(str_contains($m['headers'], "MIME-Version: 1.0") && str_contains($m['headers'], 'Reply-To: collector@example.test'), 'MIME-Version and Reply-To are set');
    check(preg_match('/Content-Type: multipart\/alternative; boundary="([^"]+)"/', $m['headers'], $b) === 1, 'text plus HTML is multipart/alternative');
    check(str_contains($m['body'], 'Content-Type: text/plain; charset=UTF-8') && str_contains($m['body'], 'Content-Type: text/html; charset=UTF-8') && substr_count($m['body'], '--' . $b[1]) === 3, 'both parts and the closing boundary are present');
    check(str_starts_with($m['subject'], '=?UTF-8?B?') && str_contains(base64_decode(substr($m['subject'], 10, strpos($m['subject'], '?=') - 10)), 'Caf'), 'a non-ASCII subject is UTF-8 encoded');
    check(!preg_match('/(?<!\r)\n/', $m['headers'] . $m['body']), 'every line ends in CRLF');
    check(str_contains($m['headers'], 'From: "Maria Paints Studio" <noreply@mariapaints.example>'), 'From shows the studio name');
    $plain = send_email($studioId, 'maria@example.test', '', 'Plain', 'Only text');
    check($plain === 'sent' && str_contains($sent[1]['headers'], 'Content-Type: text/plain; charset=UTF-8') && !str_contains($sent[1]['headers'], 'multipart'), 'text only is a plain single-part message');
    check($sent[1]['params'] === '-fnoreply@mariapaints.example', 'the envelope sender is the install address');
    $withPhoto = mail_builtin_build('a@example.test', '', 'Photo', 'text', '', '<img src="cid:p1">', 'Studio', 'noreply@mariapaints.example', [['filename' => 'p.jpg', 'content' => base64_encode('xx'), 'content_type' => 'image/jpeg', 'content_id' => 'p1']]);
    check(str_contains($withPhoto['headers'], 'multipart/related') && str_contains($withPhoto['body'], 'Content-ID: <p1>'), 'photos in a reply are attached inline');

    // (b) Header injection is blocked.
    $evil = mail_builtin_build('a@example.test', "Eve\r\nBcc: spy@example.test", "Hi\r\nBcc: spy@example.test", 'body', "x@example.test", '', "Studio\r\nBcc: spy@example.test", 'noreply@mariapaints.example');
    check(!preg_match('/^Bcc:/mi', $evil['headers']) && !preg_match('/^Bcc:/mi', $evil['subject']), 'a CR/LF in a name or subject cannot start a new header');
    $threw = false;
    try { mail_builtin_build("a@example.test\r\nBcc: spy@example.test", '', 's', 'b', '', '', 'S', 'noreply@mariapaints.example'); } catch (RuntimeException) { $threw = true; }
    check($threw, 'a recipient address with a line break is refused');
    $before = count($sent);
    check(send_email($studioId, "a@example.test\nBcc: spy@example.test", '', 's', 'b') === 'failed' && count($sent) === $before, 'send_email refuses it before mail() is called');
    $badReply = mail_builtin_build('a@example.test', '', 's', 'b', "x@example.test\r\nBcc: spy@example.test", '', 'S', 'noreply@mariapaints.example');
    check(!str_contains($badReply['headers'], 'Bcc:') && !str_contains($badReply['headers'], 'Reply-To'), 'a bad Reply-To is dropped');

    // (c) From uses the install's own host.
    check(mail_from_address() === 'noreply@mariapaints.example', 'From is noreply@ the install host, "www." removed');
    $GLOBALS['cfg']['app.public_origin'] = '';
    $_SERVER['HTTP_HOST'] = 'www.artist-site.org:8443';
    check(mail_from_address() === 'noreply@artist-site.org', 'with no configured origin the request host is used');
    foreach (['127.0.0.1:8201', 'localhost', '[::1]:80'] as $bad) {
        $_SERVER['HTTP_HOST'] = $bad;
        unset($_SERVER['SERVER_NAME']);
        check(mail_from_address() === 'noreply@localhost.localdomain', "a host of $bad falls back safely");
    }
    $GLOBALS['cfg']['mail.from_address'] = 'noreply@museum.studio';
    $_SERVER['HTTP_HOST'] = 'artist-site.org';
    check(mail_from_address() === 'noreply@artist-site.org', 'the software author\'s own address is never used');
    $GLOBALS['cfg']['mail.from_address'] = 'hello@artist-site.org';
    check(mail_from_address() === 'hello@artist-site.org', 'an address the owner set is kept');
    unset($GLOBALS['cfg']['mail.from_address']);
    $GLOBALS['cfg']['app.public_origin'] = 'https://www.mariapaints.example';

    // An API key keeps the web service path.
    $GLOBALS['cfg']['mail.api_key'] = 're_test';
    check(mail_provider() === 'resend', 'with an API key the Resend path is still chosen');
    unset($GLOBALS['cfg']['mail.api_key']);

    // (d) The reset screen tells the truth.
    $index = (string) file_get_contents(dirname(__DIR__) . '/public/studio/index.php');
    check(str_contains($index, "if (\$result === 'failed')") && str_contains($index, 'Your web host did not send the email.') && str_contains($index, 'check your spam folder'), 'the screen has a failure sentence and a sent sentence with the spam note');
    $sent = [];
    check(request_password_reset('maria@example.test') === 'sent' && count($sent) === 1 && str_contains($sent[0]['body'], 'token='), 'a reset request for the owner sends one email with the link and reports sent');
    $accept = false;
    check(request_password_reset('maria@example.test') === 'failed', 'when mail() refuses, the reset says failed');
    $accept = true;
    $count = count($sent);
    check(request_password_reset('nobody@example.test') === 'unknown' && count($sent) === $count, 'an unknown address sends nothing and says nothing different from a success');
    $GLOBALS['cfg']['mail.builtin'] = false;
    check(!mail_configured() && request_password_reset('nobody@example.test') === 'failed' && request_password_reset('maria@example.test') === 'failed', 'with mail switched off the answer is failed for every address, so nothing about accounts leaks');
    check(send_email($studioId, 'maria@example.test', '', 's', 'b') === 'not_configured', 'send_email reports not_configured when mail is off');
    check(str_contains(mail_notification_preferences_summary(), 'web host'), 'the Settings line says the web host has sending off');
    unset($GLOBALS['cfg']['mail.builtin']);
    check(!str_contains(mail_notification_preferences_summary(), 'cannot be sent'), 'the Settings line does not claim a problem when sending works');
} finally {
    $server->exec("DROP DATABASE IF EXISTS `$database`");
}
echo "Built-in mail checks passed.\n";
