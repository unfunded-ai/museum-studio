<?php
declare(strict_types=1);
$probe=@stream_socket_client('tcp://127.0.0.1:9083',$errno,$error,.1);if($probe){fclose($probe);throw new RuntimeException('Audit test port is occupied');}
require __DIR__.'/studio_audit_polish_database_test.php';

$owner=db()->query('SELECT u.id,s.id studio_id,s.slug studio_slug,u.display_name,u.email,s.country_code,s.currency_code,s.name studio_name FROM users u JOIN studios s ON s.owner_user_id=u.id LIMIT 1')->fetch();$sid=(int)$owner['studio_id'];$owner['studio_role']='owner';$owner['role']='owner';$owner['account_kind']='artist';
save_studio_setting(db(),$sid,'time_zone','America/Los_Angeles');
$real=(int)db()->query("SELECT id FROM artworks WHERE studio_id=$sid AND availability_status='available' ORDER BY id LIMIT 1")->fetchColumn();
$sale=(int)db()->query("SELECT id FROM sales WHERE studio_id=$sid ORDER BY id DESC LIMIT 1")->fetchColumn();
$contact=(int)db()->query("SELECT id FROM contacts WHERE studio_id=$sid LIMIT 1")->fetchColumn();
db()->prepare("INSERT INTO gallery_inquiries(studio_id,artwork_id,name,email,message,status,created_at)VALUES(?,?,'Fixture Collector','fixture@example.test','Time-zone browser check','new','2026-09-23 18:34:00')")->execute([$sid,$real]);$inquiry=(int)db()->lastInsertId();
db()->prepare("INSERT INTO sales(studio_id,artwork_id,contact_id,sale_uuid,status,artwork_minor,currency_code,created_at,updated_at)VALUES(?,?,?,?,'paid',10000,'USD',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute([$sid,$real,$contact,uuid_v4()]);$shipSale=(int)db()->lastInsertId();
$site=microsite_owner_site($owner);
db()->prepare('UPDATE artworks SET sort_order=id WHERE studio_id=?')->execute([$sid]);
file_put_contents($root.'/var/audit-fixture.json',json_encode(compact('owner','sid','real','sale','contact','inquiry','shipSale')));
echo "Local browser fixture prepared.\n";

$server=proc_open([PHP_BINARY,'-S','127.0.0.1:9083','-t','public'],[['pipe','r'],['file',$root.'/var/browser-server.log','a'],['file',$root.'/var/browser-server.log','a']],$pipes,$root);
try{
    for($i=0;$i<40;$i++){$probe=@stream_socket_client('tcp://127.0.0.1:9083',$errno,$error,.1);if($probe){fclose($probe);break;}usleep(100000);}
    passthru('node '.escapeshellarg(__DIR__.'/studio_audit_ui_browser_test.cjs'),$exit);if($exit!==0)throw new RuntimeException('Audit UI browser checks failed');
$f=json_decode(file_get_contents($root.'/var/audit-fixture.json'),true);$sid=$f['sid'];
db()->prepare("UPDATE artworks SET availability_status='sold' WHERE id=? AND studio_id=?")->execute([$f['real'],$sid]);
$f['token']=db()->query('SELECT public_token FROM private_prices WHERE studio_id='.(int)$sid.' LIMIT 1')->fetchColumn();
db()->prepare('UPDATE artworks SET is_sample=1 WHERE id=? AND studio_id=?')->execute([$f['real'],$sid]);
$offerArt=(int)db()->query('SELECT artwork_id FROM private_prices WHERE studio_id='.(int)$sid.' LIMIT 1')->fetchColumn();db()->prepare('UPDATE artworks SET is_sample=1 WHERE id=? AND studio_id=?')->execute([$offerArt,$sid]);
file_put_contents($root.'/var/audit-fixture.json',json_encode($f));echo "Sample owner-preview fixture ready.\n";

    passthru('node '.escapeshellarg(__DIR__.'/studio_audit_workflows_browser_test.cjs'),$exit);if($exit!==0)throw new RuntimeException('Audit workflows browser checks failed');
$f=json_decode(file_get_contents($root.'/var/audit-fixture.json'),true);
save_studio_setting(db(),$f['sid'],'signup_state',['version'=>1,'stage'=>5,'trial_started_at'=>time()-31*86400,'options'=>['samples'=>false],'maps'=>[]]);
echo "Expired-trial fixture prepared.\n";

    passthru('node '.escapeshellarg(__DIR__.'/studio_audit_expiry_browser_test.cjs'),$exit);if($exit!==0)throw new RuntimeException('Audit expiry browser checks failed');
}finally{proc_terminate($server);proc_close($server);}
echo "Audit browser fixture complete; synthetic database retained.\n";
