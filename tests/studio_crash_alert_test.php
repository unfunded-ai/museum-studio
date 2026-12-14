<?php
declare(strict_types=1);
// Issue #875: a crash tells the owner through the app's own mailer, at most once per error per
// 15 minutes, with no private details; the page never says anyone was told.
if(PHP_SAPI!=='cli')exit;
$root=dirname(__DIR__);
function crash_alert_fail(string $why):never{fwrite(STDERR,"FAIL: $why\n");exit(1);}
function crash_alert_server(string $root,string $dir,string $sent):array{
    $socket=stream_socket_server('tcp://127.0.0.1:0');$port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
    $env=getenv()+['STUDIO_CRASH_INCIDENT_DIR'=>$dir,'STUDIO_CRASH_ALERT_SENT'=>$sent];
    $env['STUDIO_CRASH_INCIDENT_DIR']=$dir;$env['STUDIO_CRASH_ALERT_SENT']=$sent;
    $process=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',$root],[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes,$root,$env);
    for($n=0;$n<80;$n++){$probe=@fsockopen('127.0.0.1',$port);if($probe){fclose($probe);break;}usleep(50000);}
    return [$process,$port];
}
function crash_alert_get(int $port,string $query):array{
    $body=@file_get_contents('http://127.0.0.1:'.$port.'/tests/studio_crash_fixture.php?'.$query,false,stream_context_create(['http'=>['ignore_errors'=>true,'timeout'=>20]]));
    $status=(int)(preg_match('#HTTP/\S+ (\d+)#',$http_response_header[0]??'',$m)?$m[1]:0);
    return [$status,(string)$body];
}
function crash_alert_lines(string $file):array{return is_file($file)?array_values(array_filter(explode("\n",(string)file_get_contents($file)))):[];}
$base=sys_get_temp_dir().'/studio-crash-alert-'.bin2hex(random_bytes(4));
$told='We’ve been told';
$private=['SYNTHETIC_PRIVATE','secret@example.test','token','fault=','?',$root];

// 1. The first crash emails the owner, records the incident, and the page says so.
$dir=$base.'/a';$sent=$base.'/a-sent.jsonl';@mkdir($dir,0700,true);
[$server,$port]=crash_alert_server($root,$dir,$sent);
try{
    [$status,$html]=crash_alert_get($port,'fault=alerted&token=SYNTHETIC_PRIVATE_QUERY');
    if($status!==500)crash_alert_fail("crash answered $status, not 500");
    if(str_contains($html,$told))crash_alert_fail('page says someone was told');
    if(!str_contains($html,'Something went wrong.')||str_contains($html,'on our side'))crash_alert_fail('page lost its plain crash wording');
    if(str_contains($html,'SYNTHETIC_PRIVATE'))crash_alert_fail('page shows private details');
    $mails=crash_alert_lines($sent);
    if(count($mails)!==1)crash_alert_fail('expected exactly one owner email, got '.count($mails));
    $mail=json_decode($mails[0],true);
    if(($mail['to']??'')!=='owner@example.test')crash_alert_fail('alert did not go to the configured owner address');
    foreach(['Page: /tests/studio_crash_fixture.php','Error: RuntimeException','Where: studio_crash_fixture.php line ','UTC'] as $want)
        if(!str_contains((string)$mail['text'],$want))crash_alert_fail("alert text is missing \"$want\"");
    foreach($private as $secret)if(str_contains($mails[0],$secret))crash_alert_fail("alert carries private detail \"$secret\"");
    $records=crash_alert_lines($dir.'/crash-incidents.jsonl');
    if(count($records)!==1)crash_alert_fail('expected one incident record');
    $record=json_decode($records[0],true);
    if(array_keys($record)!==['time','fingerprint','type','file','line','path']||$record['path']!=='/tests/studio_crash_fixture.php')crash_alert_fail('incident record has unexpected fields: '.$records[0]);
    foreach($private as $secret)if(str_contains($records[0],$secret))crash_alert_fail("incident record carries private detail \"$secret\"");

    // 2. The same error again within 15 minutes: recorded, no second email.
    [$status,$html]=crash_alert_get($port,'fault=alerted');
    if(str_contains($html,$told))crash_alert_fail('repeat crash says someone was told');
    if(count(crash_alert_lines($sent))!==1)crash_alert_fail('a second email went out within 15 minutes');
    if(count(crash_alert_lines($dir.'/crash-incidents.jsonl'))!==2)crash_alert_fail('repeat crash was not recorded');

    // 3. After 15 minutes the same error emails again.
    $stamps=glob($dir.'/crash-alert-*.stamp')?:[];
    if(count($stamps)!==1)crash_alert_fail('expected one rate-limit stamp');
    file_put_contents($stamps[0],(string)(time()-901));
    crash_alert_get($port,'fault=alerted');
    if(count(crash_alert_lines($sent))!==2)crash_alert_fail('the alert did not repeat after 15 minutes');
}finally{proc_terminate($server);proc_close($server);}

// 4. A mail failure, or no mailer at all, makes no claim and shows nothing private.
$dir=$base.'/b';$sent=$base.'/b-sent.jsonl';@mkdir($dir,0700,true);
[$server,$port]=crash_alert_server($root,$dir,$sent);
try{
    foreach(['alert-failed','exception'] as $fault){
        [$status,$html]=crash_alert_get($port,'fault='.$fault);
        if($status!==500)crash_alert_fail("$fault answered $status, not 500");
        if(str_contains($html,$told))crash_alert_fail("$fault claims the owner was told");
        if(str_contains($html,'SYNTHETIC_PRIVATE'))crash_alert_fail("$fault shows private details");
        if(!str_contains($html,'Please try again in a moment.'))crash_alert_fail("$fault lost the recovery text");
    }
    if(crash_alert_lines($sent)!==[])crash_alert_fail('an email was recorded although sending failed');
    foreach(glob($dir.'/crash-alert-*.stamp')?:[] as $stampFile){
        $saved=trim((string)file_get_contents($stampFile));
        if($saved!==''&&!str_starts_with($saved,'f'))crash_alert_fail('a failed alert was remembered as sent');
    }
    // A failed send pauses retries for 5 minutes, so a mail outage never slows every crash request.
    $failed=array_values(array_filter(glob($dir.'/crash-alert-*.stamp')?:[],static fn($f)=>str_starts_with(trim((string)file_get_contents($f)),'f')));
    if($failed===[])crash_alert_fail('a failed send left no retry pause');
    [$status,$html]=crash_alert_get($port,'fault=alert-failed');
    if($status!==500||str_contains($html,$told))crash_alert_fail('a crash during the retry pause changed the page');
}finally{proc_terminate($server);proc_close($server);}

exec('rm -rf '.escapeshellarg($base));
echo "PASS: a crash emails the owner once per error per 15 minutes with no private details, records the incident, and the page never says anyone was told\n";
