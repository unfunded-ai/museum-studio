<?php

declare(strict_types=1);

// Adding a work must never reuse an inventory number the studio already has.
// Works copied in or imported with their own SO numbers do not move the counter.
if (PHP_SAPI !== 'cli') exit;
define('STUDIO_OPS', true);
const APP_VERSION = 'inventory-id-skip-used-test';

$root = dirname(__DIR__);
$mediaRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'studio-inventory-skip-' . bin2hex(random_bytes(6));
$GLOBALS['inv_pdo'] = null;

function public_path(string $path = ''): string
{
    $base = dirname(__DIR__) . '/public';
    return $path === '' ? $base : $base . '/' . ltrim($path, '/\\');
}
function db(): PDO { return $GLOBALS['inv_pdo']; }
function config(string $key, mixed $default = null): mixed
{
    return $key === 'media.storage_path' ? sys_get_temp_dir() . '/studio-inventory-skip-media' : $default;
}
function audit_event(string $event, ?int $userId = null, ?int $studioId = null, array $data = []): void {}

require $root . '/public/app/schema.php';
require $root . '/public/app/platform.php';
require $root . '/public/app/media.php';
require $root . '/public/app/artworks.php';
require $root . '/public/app/record.php';
require $root . '/public/app/settings_approved.php';

function inv_check(bool $passed, string $message): void
{
    if (!$passed) throw new RuntimeException('FAIL: ' . $message);
    echo 'PASS: ' . $message . PHP_EOL;
}

$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3311);
if (!in_array($port, [3311, 3307, 3306], true)) throw new RuntimeException('Use the disposable local MySQL server.');
$password = getenv('STUDIO_TEST_DB_PASSWORD');
$password = $password === false ? 'root' : $password;
$database = 'studio_ops_inventory_skip_test';
$server = new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4", 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS `{$database}`");
$server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $pdo = new PDO("mysql:host=127.0.0.1;port={$port};dbname={$database};charset=utf8mb4", 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    $GLOBALS['inv_pdo'] = $pdo;
    migrate($pdo);
    $now = gmdate('Y-m-d H:i:s');

    $makeStudio = static function (string $slug) use ($pdo, $now): array {
        $pdo->prepare("INSERT INTO users (email,password_hash,display_name,status,created_at,updated_at) VALUES (?,?,'Owner','active',?,?)")->execute([$slug . '@example.test', password_hash('Inventory-test-2026!', PASSWORD_DEFAULT), $now, $now]);
        $userId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO studios (owner_user_id,name,slug,country_code,currency_code,status,created_at,updated_at) VALUES (?,?,?,'US','USD','active',?,?)")->execute([$userId, $slug, $slug, $now, $now]);
        $studioId = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO studio_memberships (studio_id,user_id,role,status,created_at,updated_at) VALUES (?,?,'owner','active',?,?)")->execute([$studioId, $userId, $now, $now]);
        return ['id' => $userId, 'studio_id' => $studioId, 'currency_code' => 'USD'];
    };
    // Same shape as the import and the demo copy: the number is written as is and the counter is not touched.
    $addWork = static function (array $actor, string $inventoryId, ?string $deletedAt = null) use ($pdo, $now): int {
        $pdo->prepare("INSERT INTO artworks (studio_id,created_by_user_id,inventory_id,title,category,year_created,height,width,depth,dimension_unit,medium_materials,price_minor,currency_code,record_status,deleted_at,created_at,updated_at) VALUES (?,?,?,?,'Painting',2026,10,10,1,'in','Oil on canvas',0,'USD','draft',?,?,?)")
            ->execute([$actor['studio_id'], $actor['id'], $inventoryId, 'Work ' . $inventoryId, $deletedAt, $now, $now]);
        return (int) $pdo->lastInsertId();
    };
    $setCounter = static function (int $studioId, int $value) use ($pdo, $now): void {
        $pdo->prepare('INSERT INTO inventory_sequences (studio_id,`last_value`,updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE `last_value`=VALUES(`last_value`)')->execute([$studioId, $value, $now]);
    };
    $counter = static fn (int $studioId) => (int) $pdo->query('SELECT `last_value` FROM inventory_sequences WHERE studio_id=' . $studioId)->fetchColumn();
    $nextId = static function (int $studioId) use ($pdo): string {
        $pdo->beginTransaction();
        $id = next_inventory_id($pdo, $studioId);
        $pdo->commit();
        return $id;
    };
    $id = static fn (int $n): string => 'SO-' . str_pad((string) $n, 6, '0', STR_PAD_LEFT);

    // (a) Copied studio: SO-000001..SO-000020, no counter row. A real Add a work must save.
    $copied = $makeStudio('copied');
    for ($n = 1; $n <= 20; $n++) $addWork($copied, $id($n));
    inv_check((int) $pdo->query('SELECT COUNT(*) FROM inventory_sequences WHERE studio_id=' . $copied['studio_id'])->fetchColumn() === 0, 'copied studio starts with no counter row');
    $newId = create_artwork_record($copied, ['title' => 'First new work', 'category' => 'Painting', 'year_created' => '2026', 'medium_materials' => 'Oil'], []);
    $saved = get_artwork($copied['studio_id'], $newId);
    inv_check($saved !== null && $saved['inventory_id'] === 'SO-000021', 'Add a work in a copied studio saves as SO-000021');
    inv_check($counter($copied['studio_id']) === 21, 'counter now sits at 21');
    inv_check($nextId($copied['studio_id']) === 'SO-000022', 'the one after that is SO-000022');

    // (d) Duplicate on a copied studio succeeds and gets the next free number.
    $copyId = duplicate_artwork_record($copied, get_artwork($copied['studio_id'], $newId));
    $copyRow = get_artwork($copied['studio_id'], $copyId);
    inv_check($copyRow !== null && $copyRow['inventory_id'] === 'SO-000023', 'Duplicate in a copied studio succeeds as SO-000023');

    // Fresh copied studio, Duplicate straight away (counter row never written).
    $copied2 = $makeStudio('copied-two');
    $first = 0;
    for ($n = 1; $n <= 20; $n++) { $w = $addWork($copied2, $id($n)); $first = $first ?: $w; }
    $dup = duplicate_artwork_record($copied2, get_artwork($copied2['studio_id'], $first));
    inv_check(get_artwork($copied2['studio_id'], $dup)['inventory_id'] === 'SO-000021', 'Duplicate as the very first action in a copied studio succeeds');

    // (b) Normal studio: counter 5, works 1..5. Unchanged behavior.
    $normal = $makeStudio('normal');
    for ($n = 1; $n <= 5; $n++) $addWork($normal, $id($n));
    $setCounter($normal['studio_id'], 5);
    inv_check($nextId($normal['studio_id']) === 'SO-000006', 'normal studio still gets SO-000006');
    inv_check($nextId($normal['studio_id']) === 'SO-000007', 'and then SO-000007');

    // (c) Counter ahead of works: the counter wins, never goes backwards.
    $ahead = $makeStudio('ahead');
    for ($n = 1; $n <= 3; $n++) $addWork($ahead, $id($n));
    $setCounter($ahead['studio_id'], 10);
    inv_check($nextId($ahead['studio_id']) === 'SO-000011', 'counter ahead of works wins (SO-000011)');
    inv_check($counter($ahead['studio_id']) === 11, 'counter never moves backwards');

    // Empty studio, no rows at all.
    $empty = $makeStudio('empty');
    inv_check($nextId($empty['studio_id']) === 'SO-000001', 'empty studio starts at SO-000001');

    // Archived and deleted works still hold their numbers. Other formats and other studios are ignored.
    $mixed = $makeStudio('mixed');
    $addWork($mixed, $id(1));
    $archived = $addWork($mixed, $id(7));
    $pdo->prepare("UPDATE artworks SET record_status='archived' WHERE id=?")->execute([$archived]);
    $addWork($mixed, $id(9), $now);
    $addWork($mixed, 'ABC-99');
    $addWork($mixed, 'SO-12');
    $addWork($mixed, 'TEST-IMPORT-1');
    $addWork($normal, $id(500));
    inv_check($nextId($mixed['studio_id']) === 'SO-000013', 'archived and deleted numbers are skipped, other formats and studios ignored, short SO-12 counts');

    // Spreadsheet import with its own numbers SO-000001..SO-000003, then Add a work.
    $imported = $makeStudio('imported');
    foreach ([1, 2, 3] as $n) $addWork($imported, $id($n));
    $newImported = create_artwork_record($imported, ['title' => 'After the import', 'category' => 'Painting', 'year_created' => '2026', 'medium_materials' => 'Oil'], []);
    inv_check(get_artwork($imported['studio_id'], $newImported)['inventory_id'] === 'SO-000004', 'Add a work after an import of SO-000001..SO-000003 gets SO-000004 and saves');

    // The read-only "Next number" shown in Settings (settings_approved.php, its own two plain reads) matches what the next save gets and writes nothing.
    $peek = static fn (int $studioId): string => $id(settings_next_inventory_number($studioId));
    $copiedPeek = $makeStudio('peek-copied');
    for ($n = 1; $n <= 20; $n++) $addWork($copiedPeek, $id($n));
    inv_check($peek($copiedPeek['studio_id']) === 'SO-000021', 'Settings shows SO-000021 for a copied studio with no counter row');
    inv_check($peek($mixed['studio_id']) === 'SO-000014', 'Settings matches the next save when archived and deleted numbers exist');
    $aheadPeek = $makeStudio('peek-ahead');
    $addWork($aheadPeek, $id(2));
    $setCounter($aheadPeek['studio_id'], 9);
    inv_check($peek($aheadPeek['studio_id']) === 'SO-000010', 'Settings shows the counter when it is ahead of the works');
    inv_check($peek($makeStudio('peek-empty')['studio_id']) === 'SO-000001', 'Settings shows SO-000001 for an empty studio');
    inv_check((int) $pdo->query('SELECT COUNT(*) FROM inventory_sequences WHERE studio_id=' . $copiedPeek['studio_id'])->fetchColumn() === 0, 'showing the number writes no counter row');
    $shown = $peek($copiedPeek['studio_id']);
    inv_check($nextId($copiedPeek['studio_id']) === $shown, 'the number shown is the number the next save takes');

    // Two saves in a row never produce the same number, and the numbers are all unique per studio.
    $seen = [];
    for ($n = 0; $n < 5; $n++) $seen[] = $nextId($copied['studio_id']);
    inv_check(count(array_unique($seen)) === 5, 'repeated saves never repeat a number');
    inv_check((int) $pdo->query('SELECT COUNT(*) - COUNT(DISTINCT inventory_id) FROM artworks WHERE studio_id=' . $copied['studio_id'])->fetchColumn() === 0, 'no duplicate numbers in the studio');
} finally {
    $GLOBALS['inv_pdo'] = null;
    $server->exec("DROP DATABASE IF EXISTS `{$database}`");
}

echo "Inventory number skip-used database test passed.\n";
