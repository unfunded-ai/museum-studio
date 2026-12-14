<?php
declare(strict_types=1);
define('STUDIO_OPS', true);
require dirname(__DIR__).'/public/app/studio_time.php';
function studio_setting(int $id,string $key,mixed $default=null):mixed{return [25=>'America/Los_Angeles',26=>'Asia/Tokyo'][$id]??$default;}
function current_user():array{return ['studio_id'=>25];}
function check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
check(studio_format_date('Y-m-d H:i','2026-09-23 18:34:00',25)==='2026-09-23 11:34','LA inquiry time');
check(studio_format_date('Y-m-d','2026-09-23 01:00:00',25)==='2026-09-22','UTC midnight crosses local day');
check(studio_format_date('Y-m-d','2026-09-22',25)==='2026-09-22','Civil sale date stays fixed');
check(studio_format_date('H:i','2026-03-08 09:59:00',25)==='01:59','Before spring DST');
check(studio_format_date('H:i','2026-03-08 10:00:00',25)==='03:00','After spring DST');
check(studio_format_date('H:i T','2026-11-01 08:30:00',25)==='01:30 PDT','Before autumn DST');
check(studio_format_date('H:i T','2026-11-01 09:30:00',25)==='01:30 PST','After autumn DST');
check(studio_format_date('H:i','2026-09-23 18:34:00',26)==='03:34','Independent artist zone');
check(studio_format_date('H:i','2026-09-23 18:34:00',99)==='18:34','Missing zone UTC fallback');
check(studio_format_date('H:i','2026-09-23 18:34:00')==='11:34','Authenticated artist zone');
check(studio_format_date('Y-m-d','nonsense',25)==='','Invalid timestamp never becomes 1970');
try{studio_validate_timezone('Mars/City');throw new RuntimeException('Invalid zone accepted');}catch(InvalidArgumentException){}
echo "Studio time zone: 12 checks passed\n";
