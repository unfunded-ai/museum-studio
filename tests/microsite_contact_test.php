<?php
declare(strict_types=1);define('STUDIO_OPS',true);
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);echo "PASS: $message\n";}
function rejects(callable $fn,string $message):void{try{$fn();}catch(InvalidArgumentException|RuntimeException $e){echo "PASS: $message\n";return;}throw new RuntimeException($message);}
$module=__DIR__.'/../public/app/microsite_contact.php';if(is_file($module))require $module;check(function_exists('microsite_contact_submit'),'General contact service exists');
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
if(($argv[1]??'sqlite')==='mysql'){$server=new PDO('mysql:host=127.0.0.1;port=59118;charset=utf8mb4','root','microsite-local-only',$options);$database='microsite_contact_'.bin2hex(random_bytes(4));$server->exec("CREATE DATABASE $database");$pdo=new PDO("mysql:host=127.0.0.1;port=59118;dbname=$database;charset=utf8mb4",'root','microsite-local-only',$options);register_shutdown_function(fn()=>$server->exec("DROP DATABASE $database"));}else $pdo=new PDO('sqlite::memory:',null,null,$options);
$auto=($argv[1]??'sqlite')==='mysql'?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
$pdo->exec('CREATE TABLE studios(id INTEGER PRIMARY KEY,status TEXT,account_kind TEXT)');$pdo->exec("INSERT INTO studios VALUES(1,'active','artist'),(2,'active','artist'),(3,'active','gallery')");
$pdo->exec("CREATE TABLE contacts(id $auto,studio_id INTEGER,name TEXT,email TEXT,country_code TEXT,contact_type TEXT,source_text TEXT,preferred_contact TEXT,notes TEXT,created_at TEXT,updated_at TEXT)");
$pdo->exec("CREATE TABLE gallery_inquiries(id $auto,studio_id INTEGER,artwork_id INTEGER,contact_id INTEGER,name TEXT,email TEXT,message TEXT,status TEXT,created_at TEXT)");
$session=[];$now=1800000000;$csrf='session-secret';$studio=['id'=>1,'status'=>'active','account_kind'=>'artist'];
$form=microsite_contact_form_state($session,1,$csrf,$now);$input=['csrf_token'=>$csrf,'contact_token'=>$form['token'],'name'=>'Collector','email'=>'collector@example.test','message'=>'I would like to learn about your practice.','website'=>''];
foreach(['name','message'] as $field){$bad=$input;$bad[$field]='<script>alert(1)</script>';$attackSession=$session;rejects(function()use($pdo,$studio,$bad,&$attackSession,$csrf,$now){microsite_contact_submit($pdo,$studio,$bad,$attackSession,$csrf,$now+3,false);},'Hostile '.$field.' is rejected before storage');}
rejects(function()use($pdo,$studio,$input,&$session,$csrf,$now){microsite_contact_submit($pdo,$studio,$input,$session,'other-secret',$now+3,false);},'Invalid CSRF rejected');
rejects(function()use($pdo,$input,&$session,$csrf,$now){microsite_contact_submit($pdo,['id'=>2],$input,$session,$csrf,$now+3,false);},'Token cannot move between studios');
rejects(function()use($pdo,$studio,$input,&$session,$csrf,$now){microsite_contact_submit($pdo,$studio,$input,$session,$csrf,$now+3,true);},'Preview does not create live messages');
$bot=$input;$bot['website']='spam';rejects(function()use($pdo,$studio,$bot,&$session,$csrf,$now){microsite_contact_submit($pdo,$studio,$bot,$session,$csrf,$now+3,false);},'Honeypot rejected');
$result=microsite_contact_submit($pdo,$studio,$input,$session,$csrf,$now+3,false);check($result['sent']===true,'Message stored');
$row=$pdo->query('SELECT * FROM gallery_inquiries')->fetch();check($row['artwork_id']===null&&$row['studio_id']===1,'General message uses canonical inbox without invented artwork');
check($pdo->query('SELECT country_code FROM contacts')->fetchColumn()==='','Contact residence not fabricated');
$again=microsite_contact_submit($pdo,$studio,$input,$session,$csrf,$now+4,false);check($again['sent']===true&&(int)$pdo->query('SELECT COUNT(*) FROM gallery_inquiries')->fetchColumn()===1,'Duplicate form retry does not duplicate message');
for($i=1;$i<=2;$i++){$form=microsite_contact_form_state($session,1,$csrf,$now+10*$i);$input['contact_token']=$form['token'];microsite_contact_submit($pdo,$studio,$input,$session,$csrf,$now+10*$i+3,false);}
check((int)$pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn()===1,'Existing People record reused');
$form=microsite_contact_form_state($session,1,$csrf,$now+40);$input['contact_token']=$form['token'];rejects(function()use($pdo,$studio,$input,&$session,$csrf,$now){microsite_contact_submit($pdo,$studio,$input,$session,$csrf,$now+43,false);},'Persistent email rate limit enforced');
$session2=[];$form=microsite_contact_form_state($session2,2,$csrf,$now);$input['contact_token']=$form['token'];microsite_contact_submit($pdo,['id'=>2],$input,$session2,$csrf,$now+3,false);check((int)$pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn()===2,'Same email has separate tenant People records');
check(!str_contains(file_get_contents($module),'notify_artwork_inquiry('),'No live email pathway');
echo "General Contact checks passed.\n";
