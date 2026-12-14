<?php
declare(strict_types=1);

// Which web address prints under the artist's name on the Certificate of Authenticity,
// checked against the real website code. The website lives where Museum.Studio is installed.
// A printed address must open.

define('STUDIO_OPS', true);
require_once __DIR__.'/../public/app/microsite_data.php';
require_once __DIR__.'/../public/app/microsite_host.php';
require_once __DIR__.'/../public/app/certificate.php';

function check(bool $ok, string $label): void { if (!$ok) throw new RuntimeException('FAIL: '.$label); echo "PASS: $label\n"; }

$GLOBALS['cert_typed'] = '';
function config(string $key, mixed $default = null): mixed { return $key === 'app.public_origin' ? 'https://studio.example.org' : $default; }
function is_https(): bool { return true; }
function studio_setting(int $studioId, string $key, mixed $default = null): mixed { return $key === 'profile_website' ? $GLOBALS['cert_typed'] : $default; }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
function db(): PDO { return $GLOBALS['cert_pdo']; }
$GLOBALS['cert_pdo'] = $pdo;
$pdo->exec("CREATE TABLE studios(id BIGINT PRIMARY KEY,slug VARCHAR(160),status VARCHAR(20),account_kind VARCHAR(20))");
$pdo->exec("CREATE TABLE users(id BIGINT PRIMARY KEY,status VARCHAR(20))");
$pdo->exec("CREATE TABLE studio_memberships(studio_id BIGINT,user_id BIGINT,role VARCHAR(30),status VARCHAR(20))");
$pdo->exec("CREATE TABLE artworks(id BIGINT PRIMARY KEY,studio_id BIGINT,record_status VARCHAR(20),public_site_visible INT,catalogue_status VARCHAR(20),is_sample INTEGER NOT NULL DEFAULT 0,deleted_at VARCHAR(30) NULL)");
$pdo->exec("CREATE TABLE studio_settings(studio_id BIGINT,setting_key VARCHAR(120),setting_value TEXT)");
$pdo->exec("INSERT INTO studios VALUES(1,'artist-one','active','artist')");
$pdo->exec("INSERT INTO users VALUES(11,'active')");
$pdo->exec("INSERT INTO studio_memberships VALUES(1,11,'owner','active')");
microsite_ensure_schema($pdo);

// 1. The Website typed in Settings, You always wins: the artist's own site, wherever it is hosted.
$GLOBALS['cert_typed'] = 'https://www.artistone-paintings.com/';
check(certificate_website(1) === 'www.artistone-paintings.com', 'the website typed in Settings, You prints, without https and with www kept');
$GLOBALS['cert_typed'] = 'artistone-paintings.com';
check(certificate_website(1) === 'artistone-paintings.com', 'a typed own domain prints exactly as typed');
$GLOBALS['cert_typed'] = '';

// 2. Nothing typed: the address of this install, only when visitors can actually open the website.
check(certificate_website(1) === '', 'no website typed and no Museum.Studio website: nothing prints');
$site = microsite_ensure($pdo, 1);
check(certificate_website(1) === '', 'an unpublished Museum.Studio website does not print');
$site = microsite_publish($pdo, 1, $site['revision'], 11);
check(certificate_website(1) === '', 'a published website that the artist has not put online does not print');
$site = microsite_set_online($pdo, 1, $site['revision'], 11, true);
check(certificate_website(1) === 'studio.example.org', 'the published website prints as the address of this install');
$GLOBALS['cert_typed'] = 'artistone-paintings.com';
check(certificate_website(1) === 'artistone-paintings.com', 'the typed website still wins over the install address');
$GLOBALS['cert_typed'] = '';

// 3. A website that is offline does not print.
$pdo->exec('UPDATE microsite_sites SET is_online=0 WHERE studio_id=1');
check(certificate_website(1) === '', 'an offline Museum.Studio website does not print');

echo "Certificate website tests passed.\n";
