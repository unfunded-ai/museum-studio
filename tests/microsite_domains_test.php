<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
require_once __DIR__.'/../public/app/microsite_data.php';require_once __DIR__.'/../public/app/microsite_domains.php';
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
function rejects(callable $fn,string $label):void{try{$fn();}catch(InvalidArgumentException|RuntimeException $e){echo "PASS: $label\n";return;}throw new RuntimeException('FAIL: '.$label);}
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$pdo=new PDO('sqlite::memory:',null,null,$options);
$pdo->exec("CREATE TABLE studios(id BIGINT PRIMARY KEY,slug VARCHAR(160),status VARCHAR(20),account_kind VARCHAR(20))");$pdo->exec("CREATE TABLE users(id BIGINT PRIMARY KEY,status VARCHAR(20))");$pdo->exec("CREATE TABLE studio_memberships(studio_id BIGINT,user_id BIGINT,role VARCHAR(30),status VARCHAR(20))");
$pdo->exec("INSERT INTO studios VALUES(1,'artist-one','active','artist'),(2,'artist-two','active','artist')");$pdo->exec("INSERT INTO users VALUES(11,'active'),(22,'active')");$pdo->exec("INSERT INTO studio_memberships VALUES(1,11,'owner','active'),(2,22,'owner','active')");
microsite_ensure_schema($pdo);microsite_domains_ensure_schema($pdo);
$one=microsite_ensure($pdo,1);$two=microsite_ensure($pdo,2);
check($one['slug']==='artistone'&&$two['slug']==='artisttwo','each website gets its own name from the artist name');
check(!microsite_slug_available($pdo,'artistone',2)&&microsite_slug_available($pdo,'artistone',1),'a name in use is taken for others and free for its owner');
rejects(fn()=>microsite_slug_normalize('Not Valid!'),'a name with odd characters is refused');
rejects(fn()=>microsite_slug_normalize('admin'),'a name the app needs for itself is refused');
$pdo->exec("INSERT INTO microsite_slug_history VALUES('stale-name',1,'2026-09-01')");
check(microsite_release_former_addresses($pdo)===1&&microsite_slug_available($pdo,'stale-name',2),'old held-back names are released');
check(microsite_release_former_addresses($pdo)===0,'releasing twice does nothing more');
check(!function_exists('microsite_domain_connect')&&!function_exists('microsite_resolve_host'),'connecting a domain is gone');
echo "Website name tests passed.\n";
