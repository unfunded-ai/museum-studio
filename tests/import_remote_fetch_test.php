<?php
declare(strict_types=1);
$module=__DIR__.'/../public/app/import_remote_fetch.php';
if(!is_file($module)){fwrite(STDERR,"FAIL: import image links have no controlled HTTPS fetcher\n");exit(1);}
require_once $module;
function remote_check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function remote_reject(callable $fn,string $why):void{try{$fn();}catch(InvalidArgumentException|RuntimeException){return;}throw new RuntimeException($why);}
foreach(['127.0.0.1','10.0.0.1','169.254.169.254','100.64.0.1','192.168.1.1','172.16.0.1','0.0.0.0','192.0.0.9','198.18.0.1','192.0.2.1','224.1.1.1','255.255.255.255','::1','::ffff:8.8.8.8','fc00::1','fe80::1','2001:db8::1','2001:20::1']as$ip)remote_check(!museum_import_public_ip($ip),'reject unsafe IP '.$ip);
foreach(['8.8.8.8','1.1.1.1','2606:4700:4700::1111']as$ip)remote_check(museum_import_public_ip($ip),'allow public IP');
foreach(['http://images.example.test/a.jpg','https://127.0.0.1/a','https://2130706433/a','https://user:pass@images.example.test/a','https://images.example.test:8443/a','https://images.example.test/a#secret','https://images.example.test./a','https://localhost/a',"https://images.example.test/a\r\nX: value"]as$url)remote_reject(fn()=>museum_import_remote_target($url,fn()=>['8.8.8.8']),'unsafe URL');
remote_reject(fn()=>museum_import_remote_target('https://images.example.test/a',fn()=>['8.8.8.8','10.0.0.1']),'mixed DNS answers');
remote_reject(fn()=>museum_import_remote_target('https://images.example.test/a',fn()=>[]),'empty DNS answers');
$target=museum_import_remote_target('https://images.example.test/a?signature=kept-in-memory',fn()=>['8.8.8.8']);
remote_check($target['host']==='images.example.test'&&$target['ip']==='8.8.8.8','validated target retains hostname and pinned IP');
remote_check(museum_import_redirect_url('https://images.example.test/path/a.jpg','../b.jpg')==='https://images.example.test/b.jpg','relative redirect');
$calls=0;$resolves=0;$authorized=0;
$bytes=museum_import_fetch_https('https://images.example.test/a',function()use(&$authorized){$authorized++;return true;},function()use(&$resolves){$resolves++;return ['8.8.8.8'];},function($target)use(&$calls){$calls++;return $calls===1?['status'=>302,'location'=>'/b','encoding'=>'','body'=>'']:['status'=>200,'location'=>'','encoding'=>'','body'=>'image-bytes'];});
remote_check($bytes==='image-bytes'&&$calls===2&&$resolves===2&&$authorized===4,'authorization and all DNS answers checked on every redirect/connect');
remote_reject(fn()=>museum_import_fetch_https('https://images.example.test/a',fn()=>false,fn()=>['8.8.8.8'],fn()=>throw new LogicException('network must not run')),'revoked actor');
$resolves=0;
remote_reject(fn()=>museum_import_fetch_https('https://images.example.test/a',fn()=>true,function()use(&$resolves){return ++$resolves===1?['8.8.8.8']:['127.0.0.1'];},fn()=>['status'=>302,'location'=>'/next','encoding'=>'','body'=>'']),'same-host rebinding');
remote_reject(fn()=>museum_import_fetch_https('https://images.example.test/a',fn()=>true,fn()=>['8.8.8.8'],fn()=>['status'=>200,'location'=>'','encoding'=>'gzip','body'=>'image']),'encoded body');
remote_reject(fn()=>museum_import_fetch_https('https://images.example.test/a',fn()=>true,fn()=>['8.8.8.8'],fn()=>['status'=>302,'location'=>'https://other.example.test/a','encoding'=>'','body'=>'']),'redirect ceiling');
echo "PASS: public HTTPS only, all DNS answers checked/pinned, credential/proxy restrictions, redirects and role revocation\n";
