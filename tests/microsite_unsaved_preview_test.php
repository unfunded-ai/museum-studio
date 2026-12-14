<?php
declare(strict_types=1);define('STUDIO_OPS',true);
require __DIR__.'/../public/app/microsite_data.php';require __DIR__.'/../public/app/microsite_admin.php';
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE studios(id INT,status TEXT,account_kind TEXT);CREATE TABLE users(id INT,status TEXT);CREATE TABLE studio_memberships(studio_id INT,user_id INT,status TEXT,role TEXT)");
$pdo->exec("INSERT INTO studios VALUES(1,'active','artist'),(2,'active','artist');INSERT INTO users VALUES(11,'active'),(22,'active');INSERT INTO studio_memberships VALUES(1,11,'active','owner'),(2,22,'active','owner')");
function db():PDO{return $GLOBALS['pdo'];}function current_user():?array{return $GLOBALS['user'];}function url(string $page,array $query=[]):string{return '/?'.http_build_query(['page'=>$page]+$query);}
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
$user=['id'=>11,'studio_id'=>1];$_SESSION=[];$site=['studio_id'=>1,'slug'=>'one','draft'=>['original'=>true],'published'=>['original'=>true],'revision'=>4];$draft=['new'=>'Unsaved text'];
$url=microsite_unsaved_preview_url($site,$draft,'about');parse_str((string)parse_url($url,PHP_URL_QUERY),$query);$token=$query['site_preview'];
check(microsite_authorized_preview_site($site,$token)['draft']===$draft,'owner session resolves unsaved snapshot');
check($site['draft']===['original'=>true]&&$site['revision']===4,'saved site remains unchanged');
$user=null;check(microsite_authorized_preview_site($site,$token)===null,'anonymous caller cannot use unsaved preview');$user=['id'=>22,'studio_id'=>2];check(microsite_authorized_preview_site($site,$token)===null,'another signed-in studio cannot use the preview');$user=['id'=>11,'studio_id'=>1];
check(microsite_authorized_preview_site(array_replace($site,['studio_id'=>2]),$token)===null,'preview is bound to its studio');
check(microsite_authorized_preview_site($site,'editor-../../x')===null,'malformed preview key rejected');
$_SESSION['microsite_editor_previews'][$token]['expires']=time()-1;check(microsite_authorized_preview_site($site,$token)===null,'expired preview rejected');
for($n=0;$n<7;$n++)microsite_unsaved_preview_url($site,['sequence'=>$n],'about');check(count($_SESSION['microsite_editor_previews'])===5,'session preview storage is bounded and expired entries pruned');
check(!isset($_SESSION['microsite_editor_previews'][$token]),'expired snapshot removed');
