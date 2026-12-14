<?php

declare(strict_types=1);
define('STUDIO_OPS', true);
const APP_VERSION = 'artwork-recovery-test';
$GLOBALS['artwork_recovery_pdo'] = null;
$GLOBALS['artwork_recovery_audit'] = [];
function config(string $key, mixed $default = null): mixed { return $key === 'installed' ? true : $default; }
function db(): PDO { return $GLOBALS['artwork_recovery_pdo']; }
function public_path(string $path = ''): string { return dirname(__DIR__) . '/public/' . ltrim($path, '/\\'); }
function audit_event(string $type, ?int $userId = null, ?int $studioId = null, array $data = []): void { $GLOBALS['artwork_recovery_audit'][] = compact('type', 'userId', 'studioId', 'data'); }
function audit_event_required(PDO $pdo, string $type, ?int $userId = null, ?int $studioId = null, array $data = []): void { audit_event($type, $userId, $studioId, $data); }

require dirname(__DIR__) . '/public/app/schema.php';
require dirname(__DIR__) . '/public/app/artworks.php';
require dirname(__DIR__) . '/public/app/recently_deleted.php';

if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    echo "Artwork recovery database test skipped: pdo_mysql is unavailable.\n";
    exit(0);
}

$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$base = preg_replace('/[^a-zA-Z0-9_]/', '', getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test');
$database = $base . '_recovery';
if (!str_ends_with($database, '_recovery')) throw new RuntimeException('Refusing to manage an unscoped test database.');
$server = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS `{$database}`");
$server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $GLOBALS['artwork_recovery_pdo'] = $pdo;
    migrate($pdo);
    apply_studio_security_migration($pdo);
    $now = gmdate('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO users (email,password_hash,display_name,status,created_at,updated_at) VALUES ('recovery@example.test',?,'Recovery Owner','active',?,?)")->execute([password_hash('Recovery-test-2026!', PASSWORD_DEFAULT), $now, $now]);
    $userId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studios (owner_user_id,name,slug,country_code,currency_code,status,created_at,updated_at) VALUES (?,'Recovery Studio','recovery-studio','US','USD','active',?,?)")->execute([$userId, $now, $now]);
    $studioId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studio_memberships (studio_id,user_id,role,status,version,created_at,updated_at) VALUES (?,?,'owner','active',1,?,?)")->execute([$studioId, $userId, $now, $now]);
    $pdo->prepare("INSERT INTO contacts (studio_id,name,country_code,contact_type,preferred_contact,personal_updates,newsletter_consent,created_at,updated_at) VALUES (?,'Collector','US','collector','email',0,0,?,?)")->execute([$studioId, $now, $now]);
    $contactId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO artworks (studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,record_status,availability_status,published_at,created_at,updated_at,catalogue_status,public_site_visible) VALUES (?,?,'SO-000001','Recoverable work','Painting',2026,'Oil on canvas',120000,'USD','published','available',?,?,?,'active',1)")->execute([$studioId, $userId, $now, $now, $now]);
    $artworkId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO artwork_images (artwork_id,image_role,sort_order,storage_path,original_name,mime_type,size_bytes,pixel_width,pixel_height,is_public,created_at) VALUES (?,'primary',0,'uploads/recovery.jpg','recovery.jpg','image/jpeg',100,10,10,1,?)")->execute([$artworkId, $now]);
    $imageId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO artwork_history (studio_id,artwork_id,user_id,event_type,note,created_at) VALUES (?,?,?,'created','History remains',?)")->execute([$studioId, $artworkId, $userId, $now]);
    $pdo->prepare("INSERT INTO private_prices (studio_id,artwork_id,contact_id,public_token,pricing_mode,price_minor,shipping_minor,currency_code,status,created_at,updated_at) VALUES (?,?,?,?,'exact',100000,0,'USD','active',?,?)")->execute([$studioId, $artworkId, $contactId, str_repeat('a', 48), $now, $now]);

    $actor = ['id' => $userId, 'studio_id' => $studioId];
    $before = get_artwork($studioId, $artworkId);
    delete_artwork_record($actor, $before);
    $deleted = $pdo->query("SELECT * FROM artworks WHERE id={$artworkId}")->fetch();
    if (!$deleted || !$deleted['deleted_at'] || !$deleted['delete_purge_after']) throw new RuntimeException('Deletion did not retain the artwork with recovery timestamps.');
    if (strtotime($deleted['delete_purge_after']) - strtotime($deleted['deleted_at']) !== 30 * 86400) throw new RuntimeException('The purge deadline is not exactly 30 days after deletion.');
    if ($deleted['record_status'] !== 'draft' || $deleted['availability_status'] !== 'not_for_sale' || (int) $deleted['public_site_visible'] !== 0) throw new RuntimeException('Deletion did not close publication and sale state.');
    if ((int) $pdo->query("SELECT COUNT(*) FROM artwork_images WHERE id={$imageId}")->fetchColumn() !== 1 || (int) $pdo->query("SELECT COUNT(*) FROM artwork_history WHERE artwork_id={$artworkId}")->fetchColumn() !== 1) throw new RuntimeException('Deletion destroyed retained artwork data.');
    if ((string) $pdo->query("SELECT status FROM private_prices WHERE artwork_id={$artworkId}")->fetchColumn() !== 'withdrawn') throw new RuntimeException('Deletion left an offer open.');
    if (get_artwork($studioId, $artworkId) !== null || list_artworks($studioId) !== []) throw new RuntimeException('Deleted work remains visible through ordinary artwork access.');
    if (count(list_recently_deleted_artworks($studioId)) !== 1) throw new RuntimeException('Deleted work is absent from recovery.');

    restore_deleted_artwork($actor, $artworkId);
    $restored = get_artwork($studioId, $artworkId);
    if (!$restored || $restored['record_status'] !== 'draft' || $restored['catalogue_status'] !== 'active' || $restored['availability_status'] !== 'not_for_sale' || (int) $restored['public_site_visible'] !== 0) throw new RuntimeException('Restore did not return a safe private draft.');
    if ((string) $pdo->query("SELECT status FROM private_prices WHERE artwork_id={$artworkId}")->fetchColumn() !== 'withdrawn') throw new RuntimeException('Restore reopened an old offer.');
    if (!in_array('artwork.deleted', array_column($GLOBALS['artwork_recovery_audit'], 'type'), true) || !in_array('artwork.restored', array_column($GLOBALS['artwork_recovery_audit'], 'type'), true)) throw new RuntimeException('Delete and restore were not audited.');
} finally {
    $GLOBALS['artwork_recovery_pdo'] = null;
    $server->exec("DROP DATABASE IF EXISTS `{$database}`");
}
echo "Artwork recovery database test passed.\n";
