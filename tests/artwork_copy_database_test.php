<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
define('STUDIO_OPS', true);
const APP_VERSION = 'artwork-copy-test';

$root = dirname(__DIR__);
$mediaRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'studio-artwork-copy-' . bin2hex(random_bytes(6));
$GLOBALS['artwork_copy_pdo'] = null;
$GLOBALS['artwork_copy_media_root'] = $mediaRoot;

function public_path(string $path = ''): string
{
    $base = dirname(__DIR__) . '/public';
    return $path === '' ? $base : $base . '/' . ltrim($path, '/\\');
}

function db(): PDO
{
    return $GLOBALS['artwork_copy_pdo'];
}

function config(string $key, mixed $default = null): mixed
{
    return $key === 'media.storage_path' ? $GLOBALS['artwork_copy_media_root'] : $default;
}

function audit_event(string $event, ?int $userId = null, ?int $studioId = null, array $data = []): void {}

require $root . '/public/app/schema.php';
require $root . '/public/app/platform.php';
require $root . '/public/app/media.php';
require $root . '/public/app/artworks.php';
require $root . '/public/app/record.php';

function artwork_copy_check(bool $passed, string $message): void
{
    if (!$passed) throw new RuntimeException('FAIL: ' . $message);
    echo 'PASS: ' . $message . PHP_EOL;
}

function artwork_copy_remove_tree(string $path): void
{
    if (!is_dir($path)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($path);
}

$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3311);
if (!in_array($port, [3311, 3307, 3306], true)) throw new RuntimeException('Use the disposable local MySQL server.');
$password = getenv('STUDIO_TEST_DB_PASSWORD');
$password = $password === false ? 'root' : $password;
$database = 'studio_ops_artwork_copy_test';
$server = new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4", 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS `{$database}`");
$server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $pdo = new PDO("mysql:host=127.0.0.1;port={$port};dbname={$database};charset=utf8mb4", 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    $GLOBALS['artwork_copy_pdo'] = $pdo;
    migrate($pdo);
    $now = gmdate('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO users (email,password_hash,display_name,status,created_at,updated_at) VALUES ('copy@example.test',?,'Copy Owner','active',?,?)")->execute([password_hash('Copy-test-2026!', PASSWORD_DEFAULT), $now, $now]);
    $userId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studios (owner_user_id,name,slug,country_code,currency_code,status,created_at,updated_at) VALUES (?,'Copy Studio','copy-studio','US','USD','active',?,?)")->execute([$userId, $now, $now]);
    $studioId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studio_memberships (studio_id,user_id,role,status,created_at,updated_at) VALUES (?,?,'owner','active',?,?)")->execute([$studioId, $userId, $now, $now]);
    $pdo->prepare("INSERT INTO artworks (studio_id,created_by_user_id,inventory_id,title,series_text,category,subject_text,year_created,height,width,depth,dimension_unit,medium_materials,support_materials,style_tags,price_minor,currency_code,record_status,availability_status,catalogue_status,public_site_visible,is_sample,created_at,updated_at) VALUES (?,?,'SO-000009','Venenatis','Heads','Sculpture','Figure',2026,29,11,10,'in','Carved wood','Wood','Figurative',360000,'USD','draft','available','active',0,1,?,?)")->execute([$studioId, $userId, $now, $now]);
    $sourceId = (int) $pdo->lastInsertId();

    $sourceRelative = 'private/' . $studioId . '/artworks/' . $sourceId . '/' . str_repeat('a', 40) . '.webp';
    $sourcePath = media_absolute_path($sourceRelative);
    if (!is_dir(dirname($sourcePath)) && !mkdir(dirname($sourcePath), 0755, true) && !is_dir(dirname($sourcePath))) throw new RuntimeException('Could not create the test image directory.');
    if (!copy(__DIR__.'/fixtures/test-images/test-image-6.webp', $sourcePath)) throw new RuntimeException('Could not create the test image.');
    $dimensions = getimagesize($sourcePath);
    $pdo->prepare("INSERT INTO artwork_images (artwork_id,image_role,sort_order,storage_path,original_name,mime_type,size_bytes,pixel_width,pixel_height,is_public,created_at) VALUES (?,'primary',0,?,'venenatis.webp','image/webp',?,?,?,1,?)")->execute([$sourceId, $sourceRelative, filesize($sourcePath), $dimensions[0], $dimensions[1], $now]);

    $actor = ['id' => $userId, 'studio_id' => $studioId];
    $source = get_artwork($studioId, $sourceId);
    $copyId = duplicate_artwork_record($actor, $source);
    $copy = get_artwork($studioId, $copyId);

    artwork_copy_check($copy !== null && $copy['title'] === 'Copy of Venenatis', 'sample copy is titled Copy of Venenatis');
    artwork_copy_check(!empty($copy['is_sample']), 'sample copy preserves its sample identity');
    artwork_copy_check($copy['inventory_id'] !== $source['inventory_id'], 'copy receives its own reference number');
    artwork_copy_check($copy['record_status'] === 'draft' && (int) $copy['public_site_visible'] === 0 && $copy['availability_status'] === 'not_set', 'copy is a safe private draft');
    artwork_copy_check($copy['series_text'] === 'Heads' && $copy['category'] === 'Sculpture' && $copy['medium_materials'] === 'Carved wood', 'copy retains artwork information');
    artwork_copy_check(count($copy['images']) === 1 && is_file(media_absolute_path($copy['images'][0]['storage_path'])), 'copy retains an independent image file');
    artwork_copy_check($copy['images'][0]['storage_path'] !== $source['images'][0]['storage_path'], 'copy does not reuse the original image file');
} finally {
    $GLOBALS['artwork_copy_pdo'] = null;
    $server->exec("DROP DATABASE IF EXISTS `{$database}`");
    artwork_copy_remove_tree($mediaRoot);
}

echo "Artwork copy database test passed.\n";
