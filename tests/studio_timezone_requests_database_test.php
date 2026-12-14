<?php
declare(strict_types=1);
require __DIR__.'/plan_access_requests_database_test.php';
$r=plan_request(['handler'=>'settings','owner'=>$owner,'post'=>['settings_revision'=>(int)studio_setting($sid,'__settings_revision',1),'section'=>'studio','studio_name'=>'Request Studio','time_zone'=>'America/Los_Angeles','date_format'=>'Sep 12, 2026','measurement_unit'=>'in']]);
// Time zone and dates moved from Regional to Settings, Studio (13 Oct 2026).
request_check(studio_setting($sid,'time_zone')==='America/Los_Angeles' && studio_setting($sid,'date_format')==='Sep 12, 2026','Studio POST saves artist time zone and dates');
$r=plan_request(['handler'=>'settings','owner'=>$owner,'post'=>['settings_revision'=>(int)studio_setting($sid,'__settings_revision',1),'section'=>'studio','studio_name'=>'Request Studio','time_zone'=>'Invalid/Place']]);
request_check(studio_setting($sid,'time_zone')==='America/Los_Angeles' && str_contains(json_encode($r['flashes']),'valid time zone'),'Invalid zone refused without replacing saved zone');
db()->prepare("INSERT INTO gallery_inquiries (studio_id,artwork_id,name,email,message,status,created_at) VALUES (?,?,'Local Collector','collector@example.test','Time zone fixture','new','2026-09-23 18:34:00')")->execute([$sid,$real]);
$id=(int)db()->lastInsertId();
// The shared fixture studio is on Free, which has no Messages since 16 Oct 2026. Read the inquiry on Studio.
save_studio_setting(db(),$sid,'artist_plan_key','artist');
$_GET=['view'=>'messages','message_id'=>$id];
ob_start();render_contacts_page($owner+['display_name'=>'Local Artist']);$html=(string)ob_get_clean();
request_check(str_contains($html,'11:34 am'),'Real Messages screen displays Los Angeles inquiry time');
request_check(db()->query("SELECT created_at FROM gallery_inquiries WHERE id=$id")->fetchColumn()==='2026-09-23 18:34:00','Stored UTC inquiry remains unchanged');
if (!is_dir($root.'/var')) mkdir($root.'/var',0777,true);
if(file_put_contents($root.'/var/timezone-messages.html',$html)===false)throw new RuntimeException('Could not save render evidence');
echo "Time zone requests/render checks passed. Fixtures retained: $database\n";
