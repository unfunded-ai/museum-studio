<?php

declare(strict_types=1);

define('STUDIO_OPS',true);const APP_VERSION='optimistic-lock-test';
function config(string $key,mixed $default=null):mixed{return $default;}
require dirname(__DIR__).'/public/app/schema.php';
require dirname(__DIR__).'/public/app/optimistic_lock.php';
if(!in_array('mysql',PDO::getAvailableDrivers(),true)){echo "Studio optimistic-lock database test skipped: pdo_mysql is unavailable.\n";exit(0);}
$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3306);$user=getenv('STUDIO_TEST_DB_USER')?:'root';$password=getenv('STUDIO_TEST_DB_PASSWORD')?:'root';$base=preg_replace('/[^a-zA-Z0-9_]/','',getenv('STUDIO_TEST_DB_NAME')?:'studio_ops_test');$database=$base.'_optimistic';if(!str_ends_with($database,'_optimistic'))throw new RuntimeException('Unsafe test database.');
$server=new PDO("mysql:host={$host};port={$port};charset=utf8mb4",$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$server->exec("DROP DATABASE IF EXISTS `{$database}`");$server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try{
    $pdo=new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);migrate($pdo);$now=gmdate('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO users(email,password_hash,display_name,status,created_at,updated_at)VALUES('lock@example.test',?,'Lock Owner','active',?,?)")->execute([password_hash('Lock-test-2026!',PASSWORD_DEFAULT),$now,$now]);$uid=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studios(owner_user_id,name,slug,country_code,currency_code,status,created_at,updated_at)VALUES(?,'Lock Studio','lock-studio','US','USD','active',?,?)")->execute([$uid,$now,$now]);$sid=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO artworks(studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,created_at,updated_at)VALUES(?,?,'LOCK-1','Original','Painting',2026,'Oil',0,'USD',?,?)")->execute([$sid,$uid,$now,$now]);$aid=(int)$pdo->lastInsertId();
    $startingVersion=(int)$pdo->query("SELECT row_version FROM artworks WHERE id={$aid}")->fetchColumn();
    optimistic_claim_artwork($pdo,$sid,$aid,$startingVersion);$pdo->prepare('UPDATE artworks SET title=? WHERE id=?')->execute(['First tab',$aid]);
    $stale=false;try{optimistic_claim_artwork($pdo,$sid,$aid,$startingVersion);}catch(OptimisticLockException){$stale=true;}
    if(!$stale||(string)$pdo->query("SELECT title FROM artworks WHERE id={$aid}")->fetchColumn()!=='First tab')throw new RuntimeException('A stale artwork save was not refused without overwrite.');
    optimistic_claim_settings($pdo,$sid,1);$settingValue=json_encode('First tab',JSON_THROW_ON_ERROR);$pdo->prepare("INSERT INTO studio_settings(studio_id,setting_key,setting_value,updated_at)VALUES(?,'public_artist_name',?,?)")->execute([$sid,$settingValue,$now]);
    $stale=false;try{optimistic_claim_settings($pdo,$sid,1);}catch(OptimisticLockException){$stale=true;}
    if(!$stale)throw new RuntimeException('A stale Settings save was not refused.');
    if((string)$pdo->query("SELECT setting_value FROM studio_settings WHERE studio_id={$sid} AND setting_key='public_artist_name'")->fetchColumn()!==$settingValue)throw new RuntimeException('A stale Settings save overwrote the current value.');
}finally{$server->exec("DROP DATABASE IF EXISTS `{$database}`");}
echo "Studio optimistic-lock database test passed.\n";
