<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/invoice_details.php';
require dirname(__DIR__).'/public/app/invoice_preparation.php';
function verify_csrf():void {if(($_POST['_csrf']??'')!=='fixture')throw new RuntimeException('Fixture CSRF');}
function require_capability(array $user,string $capability):void {if(($user['deny_manage']??false))throw new RuntimeException('Fixture permission');}
$input=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);
if(!preg_match('/^studio_invoice_test_[a-f0-9]{12}$/D',$input['database']))throw new RuntimeException('Isolated fixture database required');
$pdo=new PDO('mysql:host='.(getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1').';port='.(getenv('STUDIO_TEST_DB_PORT')?:3307).';dbname='.$input['database'].';charset=utf8mb4',getenv('STUDIO_TEST_DB_USER')?:'root',getenv('STUDIO_TEST_DB_PASSWORD')?:'root',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$_SERVER['REQUEST_METHOD']='POST';$_POST=$input['post'];
$issued=invoice_prepared_document($pdo,$input['user'],$input['art'],$input['sale'],$input['snapshot'],'invoice','unused');
echo $issued['number'];
