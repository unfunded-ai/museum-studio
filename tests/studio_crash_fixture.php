<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli-server'){http_response_code(404);exit;}
require __DIR__.'/../public/app/crash_error.php';
function asset_url(string $path): string {
    if(($_GET['fault']??'')==='renderer')throw new RuntimeException('SYNTHETIC_PRIVATE_RENDERER');
    return '/public/'.$path;
}
// Crash records from fixture runs stay out of the checkout.
if(getenv('STUDIO_CRASH_INCIDENT_DIR')===false)putenv('STUDIO_CRASH_INCIDENT_DIR='.sys_get_temp_dir().'/studio-crash-fixture-incidents');
studio_crash_install();
// Owner alert path: a stand-in for the app's own mailer that writes what it would send.
if(in_array($_GET['fault']??'',['alerted','alert-failed'],true)){
    function config(string $key,mixed $default=null):mixed{return $key==='crash.alert_email'?'owner@example.test':$default;}
    function mail_deliver(string $to,string $name,string $subject,string $text):string{
        if(($_GET['fault']??'')==='alert-failed')throw new RuntimeException('SYNTHETIC_PRIVATE_MAIL_FAILURE');
        $sent=getenv('STUDIO_CRASH_ALERT_SENT');
        if(is_string($sent)&&$sent!=='')file_put_contents($sent,json_encode(['to'=>$to,'subject'=>$subject,'text'=>$text])."\n",FILE_APPEND|LOCK_EX);
        return 'Accepted by test.';
    }
}
if(in_array($_GET['fault']??'',['warning','suppressed-warning','masked-warning'],true)){
    error_reporting(E_ALL);
    if($_GET['fault']==='masked-warning')error_reporting(E_ALL&~E_USER_WARNING);
    if($_GET['fault']==='suppressed-warning')@trigger_error('SYNTHETIC_PRIVATE_WARNING secret@example.test',E_USER_WARNING);
    else trigger_error('SYNTHETIC_PRIVATE_WARNING secret@example.test',E_USER_WARNING);
    echo 'DIAGNOSTIC_OK';exit;
}
if(($_GET['fault']??'')==='entity'){
    header('Content-Length: 4');header('Content-Disposition: attachment; filename="private.bin"');header('Location: /private');
}
if(($_GET['fault']??'')==='renderer'){
    header('Content-Type: application/json');
    header("Content-Security-Policy: default-src 'none'; style-src 'nonce-never'; font-src 'self'");
}
if(in_array($_GET['fault']??'',['buffer','uncleanable-buffer','throwing-buffer'],true))echo 'SYNTHETIC_PRIVATE_LOWER_PREFIX';
if(($_GET['fault']??'')==='cache')ob_start(static function(string $buffer,int $phase): string {
    if($phase&PHP_OUTPUT_HANDLER_FINAL)error_log('CACHE_CLEAN_STATUS:'.http_response_code());
    return $buffer;
});
if(($_GET['fault']??'')==='buffer')ob_start(null,0,PHP_OUTPUT_HANDLER_CLEANABLE|PHP_OUTPUT_HANDLER_FLUSHABLE);
if(($_GET['fault']??'')==='uncleanable-buffer')ob_start(null,0,0);
if(($_GET['fault']??'')==='throwing-buffer')ob_start(static function(string $buffer): string {
    throw new RuntimeException('SYNTHETIC_PRIVATE_BUFFER_CALLBACK');
});
echo 'SYNTHETIC_PRIVATE_PARTIAL';
if(($_GET['fault']??'')==='shutdown'){
    register_shutdown_function(static function(): void {
        error_log('SHUTDOWN_CLEANUP_RAN');
        $marker=getenv('STUDIO_CRASH_SHUTDOWN_MARKER');
        if(is_string($marker)&&$marker!=='')file_put_contents($marker,'cleanup-ran');
        echo 'SYNTHETIC_PRIVATE_SHUTDOWN';
    });
    eval('function studio_crash_test_duplicate() {} function studio_crash_test_duplicate() {}');
}
if(($_GET['fault']??'')==='fatal')trigger_error('SYNTHETIC_PRIVATE_ERROR',E_USER_ERROR);
if(($_GET['fault']??'')==='anonymous')throw new class('SYNTHETIC_PRIVATE_ERROR') extends RuntimeException {};
throw new RuntimeException('SYNTHETIC_PRIVATE_ERROR token=secret@example.test');
