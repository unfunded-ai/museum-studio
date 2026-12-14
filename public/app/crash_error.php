<?php
declare(strict_types=1);
require_once __DIR__.'/private_data.php';

/** Install before bootstrap: the failure screen must not need configuration or a DB. */
function studio_crash_install(): void
{
    if(PHP_SAPI==='cli')return; // Preserve failing CLI test/process exit status.
    ini_set('display_errors','0');
    // The engine's raw exception/fatal message can contain SQL, tokens or customer data.
    // Critical failures are logged below as a bounded event without their message/trace.
    ini_set('log_errors','0');
    $GLOBALS['studio_crash_reserve']=str_repeat(' ',262144);
    // If an inner buffer cannot be removed or cleaned, PHP will flush it at
    // shutdown. Keep this bottom guard so that private partial output is still
    // discarded after a crash, even when Content-Length: 0 would only hide it
    // from well-behaved clients.
    ob_start(static function(string $buffer): string {
        return empty($GLOBALS['studio_crash_reported'])?$buffer:'';
    },65536);
    set_exception_handler(static function(Throwable $error): void {
        studio_crash_report(get_class($error),$error->getFile(),$error->getLine());
    });
    set_error_handler(static function(int $severity,string $message,string $file,int $line): bool {
        if(in_array($severity,[E_USER_ERROR,E_RECOVERABLE_ERROR],true))studio_crash_report('fatal:'.$severity,$file,$line);
        // Keep reportable diagnostics without logging raw messages, and honor
        // both @ suppression and the application's error_reporting mask.
        if(error_reporting()&$severity)error_log('STUDIO_DIAGNOSTIC '.json_encode([
            'time'=>gmdate('c'),'type'=>'nonfatal:'.$severity,
            'file'=>substr(basename($file),0,120),'line'=>$line,
        ],JSON_UNESCAPED_SLASHES));
        return true;
    });
    register_shutdown_function(static function(): void {
        $error=error_get_last();
        if(!empty($GLOBALS['studio_crash_reported'])||!is_array($error)||!in_array($error['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR],true))return;
        studio_crash_report('fatal:'.$error['type'],(string)$error['file'],(int)$error['line'],true);
    });
}

function studio_crash_report(string $type,string $file,int $line,bool $duringShutdown=false): void
{
    $GLOBALS['studio_crash_reported']=true;
    unset($GLOBALS['studio_crash_reserve']);
    $type=preg_replace('/@anonymous.*$/s','@anonymous',$type)??'Throwable';
    $type=substr(preg_replace('/[^A-Za-z0-9_\\\\:@-]/','',$type)??'Throwable',0,120);
    error_log('STUDIO_CRASH '.json_encode(['time'=>gmdate('c'),'type'=>$type,'file'=>substr(basename($file),0,120),'line'=>$line],JSON_UNESCAPED_SLASHES));
    error_clear_last();
    // Before any presentation: the optional owner email and the incident record are written first.
    $told=false;
    try{$told=studio_crash_alert($type,$file,$line);}catch(Throwable){$told=false;}
    // Cache/finalization callbacks must see failure before their buffers are discarded.
    studio_crash_headers();
    if(!studio_crash_clear_buffers()){
        if(!headers_sent())header('Content-Length: 0');
        if($duringShutdown)return;
        exit(1);
    }
    defined('STUDIO_OPS')||define('STUDIO_OPS',true);
    ob_start();
    try{
        require_once __DIR__.'/museum_error.php';
        $detail=t('museum_error.crash_detail','Please try again in a moment.');
        render_museum_error(t('museum_error.crash','Something went wrong.'),t('museum_error.back','Back to your studio'),(function_exists('studio_base_path')?studio_base_path():'/studio').'/',500,$detail);
        $body=(string)ob_get_clean();echo $body;
    }catch(Throwable){
        // A second failure while loading shared presentation still has a static fallback.
        if(!studio_crash_clear_buffers()){
            if(!headers_sent())header('Content-Length: 0');
            if($duringShutdown)return;
            exit(1);
        }
        studio_crash_headers();
        if(!headers_sent())header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; font-src data:; base-uri 'none'; frame-ancestors 'none'");
        readfile(dirname(__DIR__).'/unavailable.html');
    }
    // Preserve later shutdown cleanup (including database lock release), but
    // never let its output append private details to the failure response.
    ob_start(static fn(string $buffer): string=>'');
    if(!$duringShutdown)exit(1);
}

/** A non-removable/throwing callback cannot trap the exception handler in a loop. */
function studio_crash_clear_buffers(): bool
{
    for($attempt=0;$attempt<32&&ob_get_level()>0;$attempt++){
        $before=ob_get_level();$status=ob_get_status();
        if(!is_array($status)||!(($status['flags']??0)&PHP_OUTPUT_HANDLER_REMOVABLE)){
            if(is_array($status)&&(($status['flags']??0)&PHP_OUTPUT_HANDLER_CLEANABLE)){
                try{@ob_clean();}catch(Throwable){}
            }
            return false;
        }
        try{$removed=@ob_end_clean();}catch(Throwable){return false;}
        if(!$removed||ob_get_level()>=$before)return false;
    }
    return ob_get_level()===0;
}

/** Replace stale download/redirect entities before either presentation path. */
function studio_crash_headers(): void
{
    if(headers_sent())return;
    foreach(['Content-Length','Content-Disposition','Content-Encoding','Content-Range','Accept-Ranges','Content-Transfer-Encoding','Location','Refresh','ETag','Last-Modified','X-Sendfile','X-Accel-Redirect'] as $header)header_remove($header);
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('Retry-After: 60');
}

/**
 * Tell the owner about a crash through the app's own owner mailer (mail_deliver, the
 * alert path the signup-cap and server-clock alerts already use), and
 * keep a local append-only incident record (crash-incidents.jsonl) for the owner. At most one email per fingerprint per 15 minutes. Only the error
 * class, file name, line, time and URL path (never the query string) leave the request:
 * no message, trace, cookie, token, body or customer data.
 * Returns true only when the owner was emailed now or within the last 15 minutes.
 */
function studio_crash_alert(string $type,string $file,int $line,?int $now=null): bool
{
    $now??=time();
    $fingerprint=substr(hash('sha256',$type."\n".$file."\n".$line),0,16);
    $path=(string)($_SERVER['REQUEST_URI']??'');
    $path=(string)strtok($path==='' ? '/' : $path,'?#');
    $path=substr(preg_replace('#[^A-Za-z0-9._~/-]#','',$path)??'/',0,120)?:'/';
    $where=substr(basename($file),0,120);
    $dir=studio_crash_incident_dir();
    if($dir===null)return false; // Without a place to remember, rate limiting cannot be honored.
    $record=['time'=>gmdate('c',$now),'fingerprint'=>$fingerprint,'type'=>$type,'file'=>$where,'line'=>$line,'path'=>$path];
    $log=$dir.'/crash-incidents.jsonl';
    clearstatcache(true,$log);
    if(!is_file($log)||filesize($log)<5242880){
        @file_put_contents($log,json_encode($record,JSON_UNESCAPED_SLASHES)."\n",FILE_APPEND|LOCK_EX);
        @chmod($log,0600);
    }
    $stamp=@fopen($dir.'/crash-alert-'.$fingerprint.'.stamp','c+');
    if($stamp===false)return false;
    $told=false;
    try{
        // Another request is sending this alert right now: make no claim and do not send twice.
        if(!flock($stamp,LOCK_EX|LOCK_NB))return false;
        $saved=trim((string)stream_get_contents($stamp));
        // "f<time>" records a failed send: wait 5 minutes before trying again, so a mail outage never slows every crash request.
        if(str_starts_with($saved,'f')){$failedAt=(int)substr($saved,1);if($failedAt>0&&$now>=$failedAt&&$now-$failedAt<300)return false;$saved='';}
        $last=(int)$saved;
        if($last>0&&$now-$last<900&&$now>=$last)return true;
        if(!function_exists('mail_deliver')&&function_exists('config')&&defined('STUDIO_OPS')&&defined('APP_VERSION')&&is_file(__DIR__.'/mail.php'))require_once __DIR__.'/mail.php';
        if(!function_exists('mail_deliver')||!function_exists('config'))return false;
        if(function_exists('mail_configured')&&!mail_configured())return false;
        $to=(string)config('crash.alert_email',config('self_repair.alert_email',''));
        if(!filter_var($to,FILTER_VALIDATE_EMAIL))return false;
        $text="Someone just saw Studio's \"Something went wrong.\" page.\n\n"
            ."Time: ".gmdate('Y-m-d H:i',$now)." UTC\n"
            ."Page: ".$path."\n"
            ."Error: ".$type."\n"
            ."Where: ".$where." line ".$line."\n"
            ."Reference: ".$fingerprint."\n\n"
            ."No personal details, messages or page contents are included. "
            ."You get at most one email every 15 minutes for the same error. "
            ."Every crash is also listed on the server in crash-incidents.jsonl.\n";
        mail_deliver($to,'Museum.Studio','Museum.Studio: Studio showed its error page ('.$where.' line '.$line.')',$text);
        ftruncate($stamp,0);rewind($stamp);fwrite($stamp,(string)$now);fflush($stamp);
        $told=true;
    }catch(Throwable){
        error_log('STUDIO_CRASH_ALERT '.json_encode(['fingerprint'=>$fingerprint,'sent'=>false]));
        try{ftruncate($stamp,0);rewind($stamp);fwrite($stamp,'f'.$now);fflush($stamp);}catch(Throwable){}
        $told=false;
    }finally{
        @flock($stamp,LOCK_UN);fclose($stamp);
    }
    return $told;
}

/** A private, writable folder for crash records: configured, beside the site's private media, or the temp folder. */
function studio_crash_incident_dir(): ?string
{
    $candidates=[];
    if(function_exists('config')){
        $configured=config('crash.incident_dir','');
        if(is_string($configured)&&$configured!=='')$candidates[]=$configured;
    }
    $env=getenv('STUDIO_CRASH_INCIDENT_DIR');
    if(is_string($env)&&$env!=='')$candidates[]=$env;
    $candidates[]=private_data_path('incidents');
    $candidates[]=rtrim(sys_get_temp_dir(),'/').'/studio-crash-incidents';
    foreach($candidates as $dir){
        $dir=rtrim($dir,'/');
        if(!is_dir($dir))@mkdir($dir,0700,true);
        if(is_dir($dir)&&is_writable($dir))return $dir;
    }
    return null;
}
