<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
require_once __DIR__.'/../public/app/microsite_data.php';require_once __DIR__.'/../public/app/microsite_host.php';
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
// The website lives where Museum.Studio is installed: its address comes from this install, never from a company domain.
$GLOBALS['studio_ops_config']=[];
function config(string $key,mixed $default=null):mixed
{
    $value=$GLOBALS['studio_ops_config']??[];
    foreach(explode('.',$key) as $segment){if(!is_array($value)||!array_key_exists($segment,$value))return $default;$value=$value[$segment];}
    return $value;
}
function is_https():bool{return !empty($_SERVER['HTTPS']);}
unset($_SERVER['HTTP_HOST'],$_SERVER['HTTPS']);
check(microsite_install_origin()==='','with no request and no setting there is no address to give');
$_SERVER['HTTP_HOST']='Studio.Example.ORG';$_SERVER['HTTPS']='on';
check(microsite_install_origin()==='https://studio.example.org'&&microsite_install_host()==='studio.example.org','the address is the one the install is opened on');
$_SERVER['HTTP_HOST']='127.0.0.1:8161';unset($_SERVER['HTTPS']);
check(microsite_install_origin()==='http://127.0.0.1:8161'&&microsite_install_host()==='127.0.0.1:8161','a port is kept');
$_SERVER['HTTP_HOST']="studio.example.org\r\nX:bad";
check(microsite_install_origin()==='','a malformed host header is refused');
$_SERVER['HTTP_HOST']='ignored.example';
$GLOBALS['studio_ops_config']=['app'=>['public_origin'=>'https://art.example.com/']];
check(microsite_install_origin()==='https://art.example.com'&&microsite_install_host()==='art.example.com','a configured address wins over the request');
$url=microsite_site_url(['slug'=>'artistone']);
check($url==='https://art.example.com/','the website is the plain address of the install');
check(microsite_site_url(['slug'=>'artistone'],['site_page'=>'work'])==='https://art.example.com/work','a page of the website has its own clean address');
$_SERVER['SERVER_SOFTWARE']='nginx/1.24';$GLOBALS['studio_ops_config']['app']['clean_urls']=false;
check(microsite_site_url(['slug'=>'artistone'],['site_page'=>'work'])==='https://art.example.com/?site_page=work','without clean addresses the plain form is used');
$GLOBALS['studio_ops_config']['app']['clean_urls']=null;unset($_SERVER['SERVER_SOFTWARE']);
foreach(['microsite_host_request','microsite_route_host','microsite_resolve_host','microsite_canonical_host','microsite_domain_connect','microsite_change_slug'] as $gone)check(!function_exists($gone),"$gone is gone");

$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$pdo=new PDO('sqlite::memory:',null,null,$options);
$pdo->exec("CREATE TABLE studios(id BIGINT PRIMARY KEY,slug VARCHAR(160),status VARCHAR(20),account_kind VARCHAR(20))");$pdo->exec("CREATE TABLE users(id BIGINT PRIMARY KEY,status VARCHAR(20))");$pdo->exec("CREATE TABLE studio_memberships(studio_id BIGINT,user_id BIGINT,role VARCHAR(30),status VARCHAR(20))");
$pdo->exec("INSERT INTO studios VALUES(1,'artist-one','active','artist')");$pdo->exec("INSERT INTO users VALUES(11,'active')");$pdo->exec("INSERT INTO studio_memberships VALUES(1,11,'owner','active')");
microsite_ensure_schema($pdo);microsite_domains_ensure_schema($pdo);
$tables=$pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
check(!in_array('microsite_domains',$tables,true)&&!in_array('microsite_host_preferences',$tables,true)&&!in_array('microsite_direct_domains',$tables,true),'a fresh install creates no domain tables');
check(in_array('microsite_sites',$tables,true)&&in_array('microsite_slug_history',$tables,true),'the website tables are still there');
echo "Host boundary tests passed.\n";
