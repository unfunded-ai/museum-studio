<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
class CurrencyRedirect extends RuntimeException {}
function db(): PDO { return $GLOBALS['pdo']; }
function verify_csrf(): void {}
function flash(string $kind,string $message): void { $GLOBALS['last_flash']=[$kind,$message]; }
function audit_event(...$args): void {}
function redirect(string $url): never { throw new CurrencyRedirect($url); }
function url(string $page,array $args=[]): string { return $page; }
function studio_validate_timezone(string $zone): string { return $zone; }
function save_studio_setting(PDO $pdo,int $id,string $key,mixed $value): void { $pdo->prepare('INSERT OR REPLACE INTO studio_settings VALUES(?,?,?)')->execute([$id,$key,json_encode($value)]); }
function studio_setting(int $id,string $key,mixed $default=null): mixed { $q=db()->prepare('SELECT value FROM studio_settings WHERE studio_id=? AND key=?');$q->execute([$id,$key]);$v=$q->fetchColumn();return $v===false?$default:json_decode($v,true); }
require dirname(__DIR__).'/public/app/settings_approved.php';
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE studios(id INTEGER PRIMARY KEY,country_code TEXT,currency_code TEXT,updated_at TEXT); CREATE TABLE studio_settings(studio_id INTEGER,key TEXT,value TEXT,PRIMARY KEY(studio_id,key)); CREATE TABLE artworks(id INTEGER,price_minor INTEGER,currency_code TEXT); CREATE TABLE sales(id INTEGER,total_minor INTEGER,currency_code TEXT)');
$pdo->exec('CREATE TABLE studio_payment_preferences(studio_id INTEGER PRIMARY KEY,currency_code TEXT,row_version INTEGER,updated_at TEXT)'); // Settings, Selling keeps checkout on the main currency.
$pdo->exec("INSERT INTO studios VALUES(1,'CA','CAD','');INSERT INTO artworks VALUES(1,380000,'EUR');INSERT INTO sales VALUES(1,500000,'DKK')");
$original=[$pdo->query('SELECT * FROM artworks')->fetchAll(),$pdo->query('SELECT * FROM sales')->fetchAll()];
function verify(bool $ok,string $label): void { if(!$ok)throw new RuntimeException($label);echo 'PASS '.$label."\n"; }
function save(array $fields): void { $_SERVER['REQUEST_METHOD']='POST';$_POST=['section'=>'regional','country_code'=>'CA','currency_code'=>'CAD','number_format'=>'4.500,00']+$fields;try{handle_approved_settings(['studio_id'=>1,'id'=>1,'currency_code'=>'CAD']);}catch(CurrencyRedirect){} }
verify(studio_setting(1,'secondary_currency_enabled',false)===false,'Existing account defaults off');
save(['secondary_currency_enabled'=>'1','secondary_currency_code'=>'USD']);
verify($GLOBALS['last_flash'][0]==='success'&&studio_setting(1,'secondary_currency_enabled')===true&&studio_setting(1,'secondary_currency_code')==='USD','Save/reopen preserves enabled USD against CAD');
save(['secondary_currency_enabled'=>'1','secondary_currency_code'=>'CAD']);
verify($GLOBALS['last_flash'][0]==='error'&&studio_setting(1,'secondary_currency_code')==='USD','Same-currency rejection rolls back settings');
save(['secondary_currency_code'=>'USD']);
verify(studio_setting(1,'secondary_currency_enabled')===false&&studio_setting(1,'secondary_currency_code')==='USD','Turn off preserves selected second currency');
verify($pdo->query('SELECT country_code FROM studios')->fetchColumn()==='CA','Regional currency save preserves saved Canadian country');
verify($pdo->query('SELECT currency_code FROM studios')->fetchColumn()==='CAD','Saving unrelated Regional fields preserves current CAD');
verify($original===[$pdo->query('SELECT * FROM artworks')->fetchAll(),$pdo->query('SELECT * FROM sales')->fetchAll()],'Existing artwork and sale values/currencies remain unchanged');
echo "Secondary currency Settings persistence passed.\n";
