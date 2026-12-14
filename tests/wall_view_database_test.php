<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
const APP_VERSION = 'wall-view-database-test';
require dirname(__DIR__) . '/public/app/schema.php';

$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('STUDIO_TEST_DB_PORT') ?: 3306);
$user = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$base = getenv('STUDIO_TEST_DB_NAME') ?: 'studio_ops_test';
$database = preg_replace('/[^a-zA-Z0-9_]/', '', $base) . '_wall_views';
if (!str_ends_with($database, '_wall_views')) throw new RuntimeException('Refusing to manage an unscoped test database.');

$server = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS `{$database}`");
$server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    migrate($pdo);
    if (!$pdo->query("SELECT 1 FROM schema_migrations WHERE migration_id='0013_artwork_wall_views'")->fetchColumn()) throw new RuntimeException('Wall-view migration was not recorded.');
    $now = gmdate('Y-m-d H:i:s');
    $studios = [];
    foreach ([1, 2] as $number) {
        $pdo->prepare('INSERT INTO users (email,password_hash,display_name,status,created_at,updated_at) VALUES (:email,"hash",:name,"active",:created_at,:updated_at)')->execute(['email' => "wall-owner-{$number}@example.test", 'name' => "Owner {$number}", 'created_at' => $now, 'updated_at' => $now]);
        $userId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO studios (owner_user_id,name,slug,country_code,currency_code,status,created_at,updated_at) VALUES (:owner,:name,:slug,"US","USD","active",:created_at,:updated_at)')->execute(['owner' => $userId, 'name' => "Wall Studio {$number}", 'slug' => "wall-studio-{$number}", 'created_at' => $now, 'updated_at' => $now]);
        $studioId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO artworks (studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,height,width,dimension_unit,price_minor,currency_code,record_status,availability_status,created_at,updated_at) VALUES (:studio,:user,:inventory,:title,"Painting",2026,"Oil",30,20,"in",100000,"USD","published","available",:created_at,:updated_at)')->execute(['studio' => $studioId, 'user' => $userId, 'inventory' => "WALL-{$number}", 'title' => "Wall work {$number}", 'created_at' => $now, 'updated_at' => $now]);
        $studios[] = ['studio' => $studioId, 'artwork' => (int) $pdo->lastInsertId()];
    }

    $insert = $pdo->prepare('INSERT INTO artwork_wall_views (studio_id,primary_artwork_id,public_token,room_image_path,room_image_mime,room_image_name,wall_measurement,measurement_unit,calibration_json,placements_json,saved_at,created_at,updated_at) VALUES (:studio,:artwork,:token,"uploads/room.jpg","image/jpeg","room.jpg",80,"in",:calibration,:placements,:saved_at,:created_at,:updated_at)');
    $insert->execute(['studio' => $studios[0]['studio'], 'artwork' => $studios[0]['artwork'], 'token' => str_repeat('a', 48), 'calibration' => '{"start":{"x":0.1,"y":0.2},"end":{"x":0.8,"y":0.2}}', 'placements' => '[{"artwork_id":1,"x":0.4,"y":0.3}]', 'saved_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    $wallViewId = (int) $pdo->lastInsertId();

    $crossTenantBlocked = false;
    try {
        $insert->execute(['studio' => $studios[0]['studio'], 'artwork' => $studios[1]['artwork'], 'token' => str_repeat('b', 48), 'calibration' => '{}', 'placements' => '[]', 'saved_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    } catch (PDOException) { $crossTenantBlocked = true; }
    if (!$crossTenantBlocked) throw new RuntimeException('A wall view was linked to another tenant’s artwork.');

    $invalidMeasurementBlocked = false;
    try { $pdo->exec('UPDATE artwork_wall_views SET wall_measurement=0 WHERE id=' . $wallViewId); }
    catch (PDOException) { $invalidMeasurementBlocked = true; }
    if (!$invalidMeasurementBlocked) throw new RuntimeException('A zero wall measurement reached the database.');

    $crossInquiryBlocked = false;
    try {
        $pdo->prepare('INSERT INTO gallery_inquiries (studio_id,artwork_id,wall_view_id,name,email,message,status,created_at) VALUES (:studio,:artwork,:wall,"Collector","collector@example.test","Interested","new",:created_at)')->execute(['studio' => $studios[1]['studio'], 'artwork' => $studios[1]['artwork'], 'wall' => $wallViewId, 'created_at' => $now]);
    } catch (PDOException) { $crossInquiryBlocked = true; }
    if (!$crossInquiryBlocked) throw new RuntimeException('Another tenant attached the private wall view to an inquiry.');

    migrate($pdo);
    if ((int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE migration_id='0013_artwork_wall_views'")->fetchColumn() !== 1) throw new RuntimeException('Wall-view migration replayed.');
} finally {
    $server->exec("DROP DATABASE IF EXISTS `{$database}`");
}

echo "Wall-view database test passed.\n";
