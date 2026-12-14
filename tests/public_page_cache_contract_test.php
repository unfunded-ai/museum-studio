<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
$module=__DIR__.'/../public/app/public_page_cache.php';
if(!is_file($module)){fwrite(STDERR,"FAIL: anonymous artist pages have no reusable public copy\n");exit(1);}
require $module;
function expect_cache(bool $value,string $label):void{if(!$value)throw new RuntimeException($label);}
$server=['REQUEST_METHOD'=>'GET','HTTP_HOST'=>'studio.example.test','REQUEST_URI'=>'/'];
$site=['page'=>'microsite-public','site'=>'artist'];
$key=public_page_cache_request_key($server,$site,[]);
expect_cache(is_string($key),'anonymous website home is cacheable');
expect_cache(public_page_cache_request_key($server,$site+['site_page'=>'work','work_page'=>'2'],[])!==null,'paginated public works are cacheable');
expect_cache(public_page_cache_request_key($server,['page'=>'public-artwork','id'=>'8'],[])===null&&public_page_cache_request_key($server,array_replace($site,['page'=>'public-artwork']),[])===null,'artwork pages can start a checkout, so they stay dynamic');
expect_cache(str_contains(file_get_contents(__DIR__.'/../public/app/public_gallery.php'),"public_page_cache_capture((int)\$studio['id'])"),'public artwork renderer captures the resolved artist');
foreach([['page'=>'public-lookbook','token'=>'private'],['site_preview'=>'private'],['preview'=>'1'],['page'=>'login'],['page'=>'public-price'],['unknown'=>'anything']] as $query)expect_cache(public_page_cache_request_key($server,$query,[])===null,'private/unknown route bypass');
foreach([['user_id'=>8],['mm_owner_access'=>[]],['flash'=>[['message'=>'personal']]],['public_inquiry_old'=>['email'=>'private']]]as$session)expect_cache(public_page_cache_request_key($server,$site,$session)===null,'personal session bypass');
expect_cache(public_page_cache_request_key(array_replace($server,['REQUEST_METHOD'=>'POST']),$site,[])===null,'POST bypass');
expect_cache(public_page_cache_request_key($server,$site+['site_page'=>'contact'],['csrf_token'=>'visitor'])!==null,'contact copy can receive fresh form tokens');
expect_cache($key!==public_page_cache_request_key(array_replace($server,['HTTP_HOST'=>'another.example.test']),$site,[]),'hosts do not share copies');
expect_cache(public_page_cache_request_key($server,[],[])===null,'Studio dashboard bypass');
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach(public_page_cache_sources() as $name=>$sql){
    if(in_array($name,['studio','images','emergency'],true))continue;
    $pdo->exec("CREATE TABLE $name (studio_id INTEGER,id INTEGER,value TEXT)");
}
$pdo->exec('CREATE TABLE studios(id INTEGER,owner_user_id INTEGER,status TEXT,account_kind TEXT,name TEXT)');
$pdo->exec('CREATE TABLE users(id INTEGER,display_name TEXT,status TEXT)');
$pdo->exec('CREATE TABLE artwork_images(id INTEGER,artwork_id INTEGER,storage_path TEXT,is_public INTEGER)');
$pdo->exec('CREATE TABLE account_emergency_controls(account_id TEXT,website_forced_offline INTEGER)');
$pdo->exec('ALTER TABLE account_lifecycle ADD COLUMN account_id TEXT');
$pdo->exec("INSERT INTO studios VALUES(1,1,'active','artist','First'); INSERT INTO users VALUES(1,'First','active'); INSERT INTO artworks VALUES(1,10,'price 100'); INSERT INTO artwork_images VALUES(1,10,'image-a',1); INSERT INTO account_lifecycle VALUES(1,1,'active','account1')");
$base=public_page_cache_fingerprint($pdo,1,'release');
expect_cache(is_string($base),'fresh public fingerprint');
foreach(['microsite_sites','studio_settings','artworks']as$table){
    $pdo->exec("INSERT INTO $table VALUES(1,99,'change')");
    expect_cache(public_page_cache_fingerprint($pdo,1,'release')!==$base,"$table changes invalidate immediately");
    $pdo->exec("DELETE FROM $table WHERE id=99");
}
$pdo->exec("UPDATE artwork_images SET is_public=0 WHERE id=1");
expect_cache(public_page_cache_fingerprint($pdo,1,'release')!==$base,'private image invalidates');
$pdo->exec('UPDATE artwork_images SET is_public=1 WHERE id=1');
$pdo->exec("INSERT INTO account_emergency_controls VALUES('account1',1)");
expect_cache(public_page_cache_fingerprint($pdo,1,'release')!==$base,'emergency offline invalidates');
$pdo->exec('DELETE FROM account_emergency_controls');
$pdo->exec("INSERT INTO artworks VALUES(2,200,'other studio')");
expect_cache(public_page_cache_fingerprint($pdo,1,'release')===$base,'other tenant does not invalidate');
expect_cache(public_page_cache_fingerprint($pdo,1,'new release')!==$base,'release invalidates');
$html='<html><script nonce="nonce-a"></script><form><input name="csrf_token" value="csrf-a"><input name="contact_token" value="contact-a"></form></html>';
$template=public_page_cache_template($html,'nonce-a','csrf-a','contact-a');
expect_cache(!str_contains($template,'csrf-a')&&!str_contains($template,'contact-a')&&!str_contains($template,'nonce-a'),'no visitor tokens in stored copy');
$hydrated=public_page_cache_hydrate($template,'nonce-b','csrf-b','contact-b');
expect_cache(str_contains($hydrated,'nonce-b')&&str_contains($hydrated,'csrf-b')&&str_contains($hydrated,'contact-b'),'all tokens freshly populated');
echo "PASS: public copies, tenant isolation, immediate edits/privacy changes, fresh visitor tokens\n";
