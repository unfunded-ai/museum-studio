<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
const APP_VERSION = 'studio-media-database-test';
$GLOBALS['media_database_pdo'] = null;
$GLOBALS['media_database_config'] = ['app_key'=>str_repeat('media-db-key-',4),'media'=>['storage_path'=>sys_get_temp_dir().'/museum-media-db-test']];
function config(string $key,mixed $default=null):mixed{$value=$GLOBALS['media_database_config'];foreach(explode('.',$key)as$part){if(!is_array($value)||!array_key_exists($part,$value))return $default;$value=$value[$part];}return $value;}
function public_path(string $path=''):string{return dirname(__DIR__).'/public'.($path===''?'':'/'.ltrim($path,'/\\'));}
function db():PDO{return $GLOBALS['media_database_pdo'];}
function url(string $page,array $params=[]):string{return '/?'.http_build_query(['page'=>$page]+$params);}

require dirname(__DIR__).'/public/app/schema.php';
require dirname(__DIR__).'/public/app/media.php';

if(!in_array('mysql',PDO::getAvailableDrivers(),true)){echo "Studio media database test skipped: pdo_mysql is unavailable.\n";exit(0);}
$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3306);$user=getenv('STUDIO_TEST_DB_USER')?:'root';$password=getenv('STUDIO_TEST_DB_PASSWORD')?:'root';
$base=preg_replace('/[^a-zA-Z0-9_]/','',getenv('STUDIO_TEST_DB_NAME')?:'studio_ops_test');$database=$base.'_media';if(!str_ends_with($database,'_media'))throw new RuntimeException('Refusing an unscoped database.');
$server=new PDO("mysql:host={$host};port={$port};charset=utf8mb4",$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$server->exec("DROP DATABASE IF EXISTS `{$database}`");$server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try{
    $pdo=new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);$GLOBALS['media_database_pdo']=$pdo;migrate($pdo);apply_studio_security_migration($pdo);$now=gmdate('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO users(email,password_hash,display_name,status,created_at,updated_at)VALUES('media@example.test',?,'Media Owner','active',?,?)")->execute([password_hash('Media-test-2026!',PASSWORD_DEFAULT),$now,$now]);$uid=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studios(owner_user_id,name,slug,country_code,currency_code,status,created_at,updated_at)VALUES(?,'Media Studio','media-studio','US','USD','active',?,?)")->execute([$uid,$now,$now]);$sid=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO artworks(studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,record_status,availability_status,catalogue_status,public_site_visible,created_at,updated_at)VALUES(?,?,'SO-000001','Media Work','Painting',2026,'Oil',100,'USD','draft','not_for_sale','active',0,?,?)")->execute([$sid,$uid,$now,$now]);$aid=(int)$pdo->lastInsertId();
    $path=media_private_relative_path($sid,'artworks/'.$aid,'jpg');$file=media_absolute_path($path);if(!is_dir(dirname($file)))mkdir(dirname($file),0750,true);file_put_contents($file,'private bytes');
    $pdo->prepare("INSERT INTO artwork_images(artwork_id,image_role,sort_order,storage_path,original_name,mime_type,size_bytes,pixel_width,pixel_height,is_public,created_at)VALUES(?,'primary',0,?,'work.jpg','image/jpeg',13,1,1,1,?)")->execute([$aid,$path,$now]);
    $private=['studio_id'=>$sid,'studio_status'=>'active','deleted_at'=>null,'is_public'=>1,'is_sample'=>0,'record_status'=>'draft','catalogue_status'=>'active','public_site_visible'=>0];
    if(media_artwork_access($private,null)['allowed'])throw new RuntimeException('A private draft was public.');
    if(!media_artwork_access($private,['studio_id'=>$sid])['allowed']||media_artwork_access($private,['studio_id'=>$sid+1])['allowed'])throw new RuntimeException('Tenant ownership was not enforced.');
    $published=$private;$published['record_status']='published';$published['public_site_visible']=1;if(!media_artwork_access($published,null)['public'])throw new RuntimeException('A published image was not public.');$published['deleted_at']=$now;if(media_artwork_access($published,null)['allowed'])throw new RuntimeException('A deleted artwork image remained public.');
    queue_media_cleanup($pdo,$sid,$path,'test');$first=run_media_cleanup_jobs($pdo,1);if($first['deferred']!==1||!is_file($file))throw new RuntimeException('Referenced media was deleted.');
    $pdo->exec('DELETE FROM artwork_images');$second=run_media_cleanup_jobs($pdo,1);if($second['completed']!==1||is_file($file))throw new RuntimeException('Unreferenced media was not safely cleaned up.');
}finally{$GLOBALS['media_database_pdo']=null;$server->exec("DROP DATABASE IF EXISTS `{$database}`");}
echo "Studio media database test passed.\n";
