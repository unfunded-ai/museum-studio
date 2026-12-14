<?php

declare(strict_types=1);

/*
 * A public artist page may be kept by a shared cache in front of the site for
 * 60 seconds, but only when it holds nothing personal. Real PHP over HTTP:
 * - a page with no form token, for a visitor with no Studio session: shared,
 *   and the new session cookie is not sent (first answer and the reused copy);
 * - a page with a form token or a contact token: private, no-store;
 * - a visitor who already has a Studio session: private, no-store;
 * - a signed-in owner: never the shared copy.
 */

$root = dirname(__DIR__);
$fail = static function (string $message): never { throw new RuntimeException($message); };
$tmp = sys_get_temp_dir() . '/cdn-share-' . bin2hex(random_bytes(6));
$public = $tmp . '/site/public';
mkdir($public . '/app', 0700, true);
foreach (['private_data.php', 'public_page_cache.php', 'secondary_currency.php'] as $file) copy($root . '/public/app/' . $file, $public . '/app/' . $file);

$db = $tmp . '/fixture.sqlite';
$pdo = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach (['microsite_sites', 'studio_settings', 'artworks', 'account_lifecycle', 'studio_payment_preferences', 'payment_connections', 'payment_test_attempts', 'studio_tax_profiles', 'studio_tax_registrations', 'studio_rentals'] as $table) {
    $pdo->exec("CREATE TABLE $table(studio_id INTEGER,id INTEGER,value TEXT" . ($table === 'microsite_sites' ? ',slug TEXT' : '') . ')');
}
$pdo->exec("CREATE TABLE studios(id INTEGER,owner_user_id INTEGER,status TEXT,account_kind TEXT,name TEXT);
  CREATE TABLE users(id INTEGER,display_name TEXT,status TEXT);
  CREATE TABLE artwork_images(id INTEGER,artwork_id INTEGER,storage_path TEXT,is_public INTEGER);
  CREATE TABLE account_emergency_controls(account_id TEXT,website_forced_offline INTEGER);
  ALTER TABLE account_lifecycle ADD COLUMN account_id TEXT;
  INSERT INTO studios VALUES(1,1,'active','artist','Artist');
  INSERT INTO users VALUES(1,'Artist','active');
  INSERT INTO artworks VALUES(1,10,'price 100');
  INSERT INTO microsite_sites VALUES(1,1,'site','rowan');
  INSERT INTO account_lifecycle VALUES(1,1,'active','account1');");
$pdo = null;

$configFile = $tmp . '/config.json';
file_put_contents($configFile, '{}');
file_put_contents($public . '/index.php', '<?php
define("STUDIO_OPS", true);
session_name("studio_ops_session"); session_start();
function installed(){return true;}
function config($key,$default=null){$c=json_decode((string)file_get_contents(' . var_export($configFile, true) . '),true);return $c[$key]??$default;}
function db(){static $pdo;return $pdo??=new PDO("sqlite:' . $db . '",null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);}
function csrf_token(){return $_SESSION["csrf_token"]??=bin2hex(random_bytes(32));}
function csp_nonce(){return $GLOBALS["nonce"];}
$GLOBALS["nonce"]=bin2hex(random_bytes(18));
if(isset($_SERVER["HTTP_X_FIXTURE_SIGNED_IN"]))$_SESSION["user_id"]=22;
require __DIR__."/app/public_page_cache.php";
public_page_cache_boot();
public_page_cache_capture(1);
$form="";
if(($_GET["site_page"]??"")==="contact")$form="<form><input name=\"csrf_token\" value=\"".csrf_token()."\"></form>";
if(($_GET["site_page"]??"")==="press"){$_SESSION["microsite_contact_forms"][1]["token"]=bin2hex(random_bytes(16));$form="<input name=\"contact_token\" value=\"".$_SESSION["microsite_contact_forms"][1]["token"]."\">";}
http_response_code(200);header("Content-Type: text/html");
echo "<html><p>".db()->query("SELECT value FROM artworks WHERE id=10")->fetchColumn()."</p><script nonce=\"".csp_nonce()."\"></script>".$form."</html>";
');

$freePort = static function (): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $n = (string) stream_socket_get_name($s, false); fclose($s); return (int) substr($n, strrpos($n, ':') + 1); };
$port = $freePort();
$null = ['file', '/dev/null', 'w'];
$servers = [
    proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $public], [1 => $null, 2 => $null], $p1),
];

$visit = static function (string $query = '', array $headers = []) use ($port): array {
    $query = '?page=microsite-public&site=rowan' . ($query !== '' ? '&' . ltrim($query, '?') : '');
    for ($i = 0; $i < 50; $i++) {
        $lines = 'Host: studio.example.test' . "\r\n";
        foreach ($headers as $name => $value) $lines .= "$name: $value\r\n";
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'header' => $lines, 'proxy' => '']]);
        $body = @file_get_contents('http://127.0.0.1:' . $port . '/' . $query, false, $context);
        if ($body === false) { usleep(100000); continue; }
        $out = ['cache' => '', 'cookie' => false, 'page' => '', 'status' => (string) ($http_response_header[0] ?? ''), 'body' => $body];
        foreach ($http_response_header as $line) {
            if (stripos($line, 'cache-control:') === 0) $out['cache'] = trim(substr($line, 14));
            if (stripos($line, 'set-cookie:') === 0) $out['cookie'] = true;
            if (stripos($line, 'x-museum-page-cache:') === 0) $out['page'] = trim(substr($line, 21));
        }
        return $out;
    }
    throw new RuntimeException('The test web server did not start.');
};

try {
    $first = $visit();
    if ($first['page'] !== 'MISS' || $first['cache'] !== 'public, max-age=0, s-maxage=60') $fail("A public page with nothing personal must be shareable for 60 s on first render; got '{$first['cache']}' ({$first['page']}) {$first['status']}");
    if ($first['cookie']) $fail('A shared page must not hand out a session cookie.');
    $second = $visit();
    if ($second['page'] !== 'HIT' || $second['cache'] !== 'public, max-age=0, s-maxage=60' || $second['cookie']) $fail("The reused copy must be shared the same way; got '{$second['cache']}' ({$second['page']}).");

    $contact = $visit('?site_page=contact');
    if ($contact['cache'] !== 'private, no-store') $fail("A page with a form token must stay private; got '{$contact['cache']}'.");
    $press = $visit('?site_page=press');
    if ($press['cache'] !== 'private, no-store') $fail("A page with a contact token must stay private; got '{$press['cache']}'.");

    $returning = $visit('', ['Cookie' => 'studio_ops_session=abc123']);
    if (str_contains($returning['cache'], 'public')) $fail("A visitor with a Studio session must never get a shared answer; got '{$returning['cache']}'.");
    $owner = $visit('', ['X-Fixture-Signed-In' => '1']);
    if (str_contains($owner['cache'], 'public') || $owner['page'] !== '') $fail('A signed-in owner must never get the shared copy.');
} finally {
    foreach ($servers as $server) { proc_terminate($server); proc_close($server); }
    exec('rm -rf ' . escapeshellarg($tmp));
}

echo "PASS: public artist pages shared 60 s only when nothing personal; sessions, forms and owners stay private\n";
