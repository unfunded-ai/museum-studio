<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
define('STUDIO_OPS', true);
const APP_VERSION = 'lookbook-share-save-test';
require dirname(__DIR__).'/public/app/schema.php';
require dirname(__DIR__).'/public/app/artworks.php';
require dirname(__DIR__).'/public/app/modules.php';
function db(): PDO { return $GLOBALS['lookbook_pdo']; }
function verify_csrf(): void { if (($_POST['_csrf']??'')!=='fixture') throw new RuntimeException('Bad test token'); }
function flash(string $type,string $message): void { $GLOBALS['flashes'][]=[$type,$message]; }
function redirect(string $url): void { $GLOBALS['redirects'][]=$url; }
function url(string $page,array $params=[]): string { return '/?'.http_build_query(['page'=>$page]+$params); }
function audit_event(mixed ...$args): void {}
function studio_setting(int $id,string $key,mixed $default=null): mixed { return $default; }
function check_lookbook(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); echo "PASS: $message\n"; }
$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';
$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3307);
$user=getenv('STUDIO_TEST_DB_USER')?:'root';
$password=getenv('STUDIO_TEST_DB_PASSWORD')?:'root';
if (!in_array($host,['127.0.0.1','localhost'],true) || !in_array($port,[3307,3306,3311],true)) throw new RuntimeException('Local fixture only');
$database='studio_lookbook_save_'.bin2hex(random_bytes(6));
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$password,$options);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$GLOBALS['lookbook_pdo']=new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",$user,$password,$options);
migrate(db());
create_initial_account(db(),['email'=>'lookbook-save@example.test','password'=>'Fixture-only-2026!','display_name'=>'Lookbook Artist','studio_name'=>'Lookbook Studio']);
$studio=db()->query('SELECT id,owner_user_id FROM studios LIMIT 1')->fetch();
$owner=['id'=>(int)$studio['owner_user_id'],'studio_id'=>(int)$studio['id']];
db()->prepare("INSERT INTO artworks(studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,is_sample,created_at,updated_at) VALUES(?,?,'LOOKBOOK-SAVE','Own work','Painting',2026,'Oil',10000,'USD',0,NOW(),NOW())")->execute([$owner['studio_id'],$owner['id']]);
$art=(int)db()->lastInsertId();
db()->prepare("INSERT INTO lookbooks(studio_id,name,public_token,status,created_at,updated_at) VALUES(?,'Saved selection',?,'draft',NOW(),NOW())")->execute([$owner['studio_id'],bin2hex(random_bytes(24))]);
$book=(int)db()->lastInsertId();
db()->prepare('INSERT INTO lookbook_items(lookbook_id,artwork_id,sort_order,created_at) VALUES(?,?,0,NOW())')->execute([$book,$art]);
$_SERVER['REQUEST_METHOD']='POST';
$_GET=['tab'=>'share'];
$post=['_csrf'=>'fixture','module_action'=>'save','lookbook_id'=>$book,'return_tab'=>'share','name'=>'Saved selection'];
$_POST=$post+['published'=>'1'];
handle_module_page($owner,'lookbooks');
check_lookbook(db()->query('SELECT status FROM lookbooks WHERE id='.$book)->fetchColumn()==='published', 'Live switch persisted');
check_lookbook(end($GLOBALS['redirects'])==='/?page=lookbooks&id='.$book.'&tab=share', 'Live save explicitly returns to Send it');
check_lookbook(($_SESSION['lookbook_share_saved']??null)===['id'=>$book,'status'=>'published'], 'Live save queues confirmation beside the switch');
$_POST=$post;
handle_module_page($owner,'lookbooks');
check_lookbook(db()->query('SELECT status FROM lookbooks WHERE id='.$book)->fetchColumn()==='draft', 'Off switch persisted');
check_lookbook(end($GLOBALS['redirects'])==='/?page=lookbooks&id='.$book.'&tab=share', 'Off save explicitly returns to Send it');
check_lookbook(($_SESSION['lookbook_share_saved']??null)===['id'=>$book,'status'=>'draft'], 'Off save queues its own confirmation');
