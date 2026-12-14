<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/private_data.php';
require_once __DIR__.'/secondary_currency.php';

/** Only explicit public artist routes. All identity, preview and private-link routes stay dynamic. */
function public_page_cache_request_key(array $server,array $query,array $session):?string
{
    if(($server['REQUEST_METHOD']??'')!=='GET'||isset($server['PHP_AUTH_USER']))return null;
    // Apache can forward an absent Authorization header as an empty environment value.
    foreach(['HTTP_AUTHORIZATION','REDIRECT_HTTP_AUTHORIZATION']as$field)if(($server[$field]??'')!=='')return null;
    if(array_diff(array_keys($session),['csrf_token','microsite_contact_forms']))return null;
    $host=strtolower((string)($server['HTTP_HOST']??''));
    if(!preg_match('/^[a-z0-9][a-z0-9.-]*[a-z0-9]$/D',$host))return null;
    $path=parse_url((string)($server['REQUEST_URI']??'/'),PHP_URL_PATH);
    // The plain address and the clean page addresses (/work, /about ...), with or without a sub-folder.
    if(!is_string($path)||!($path==='/'||str_ends_with($path,'/index.php')||preg_match('~^(?:/[A-Za-z0-9._-]+)*/(?:work|about|exhibitions|press|contact)$~D',$path)===1))return null;
    if(array_diff(array_keys($query),['page','site','studio','site_page','work_page','id','slug','category','kind','inquire','visit']))return null;
    foreach($query as $value)if(!is_string($value)||strlen($value)>255||preg_match('/[\x00-\x1f\x7f]/',$value))return null;
    // Only a website page named by its site. Artwork pages can start a checkout, so they stay dynamic.
    if(($query['page']??'')!=='microsite-public'||empty($query['site']))return null;
    if(!in_array($query['site_page']??'home',['home','work','about','exhibitions','press','contact'],true))return null;
    ksort($query);
    return hash('sha256',$host.'|'.$path.'|'.json_encode($query,JSON_THROW_ON_ERROR));
}

/**
 * A shared cache in front of the site may keep a public artist page for 60 seconds when the
 * page holds nothing personal: no form token, no contact token, and the visitor has no Studio
 * session. The new visitor's session cookie is then not sent, so every visitor gets the same
 * answer. Everything else keeps "private, no-store". A published change shows within 60 seconds.
 */
const PUBLIC_PAGE_SHARED_SECONDS=60;
function public_page_cache_shareable(string $html,array $cookies,string $csrf,string $contact,int $status):bool
{
    if($status!==200||!empty($cookies['studio_ops_session']))return false;
    foreach([$csrf,$contact]as$token)if($token!==''&&str_contains($html,$token))return false;
    return !str_contains($html,'@@MUSEUM_PUBLIC_CSRF')&&!str_contains($html,'@@MUSEUM_PUBLIC_CONTACT');
}

/** Sets the final caching headers just before they leave PHP. Only one decision per request. */
function public_page_cache_share_headers():void
{
    if(empty($GLOBALS['public_page_cache_shared']))return;
    header_remove('Set-Cookie');
    header('Cache-Control: public, max-age=0, s-maxage='.PUBLIC_PAGE_SHARED_SECONDS);
}

/** Hash current tenant data, not just second-resolution timestamps. No private row data is stored. */
function public_page_cache_sources():array
{
    $sources=[
        'studio'=>"SELECT s.*,u.display_name,u.status owner_status FROM studios s JOIN users u ON u.id=s.owner_user_id WHERE s.id=? AND s.status='active' AND s.account_kind='artist'",
        'images'=>'SELECT i.* FROM artwork_images i JOIN artworks a ON a.id=i.artwork_id WHERE a.studio_id=?',
        'emergency'=>'SELECT e.* FROM account_emergency_controls e JOIN account_lifecycle l ON l.account_id=e.account_id WHERE l.studio_id=?',
    ];
    foreach(['microsite_sites','studio_settings','artworks','account_lifecycle','studio_payment_preferences','payment_connections','payment_test_attempts','studio_tax_profiles','studio_tax_registrations','studio_rentals']as$table)$sources[$table]="SELECT * FROM $table WHERE studio_id=?";
    return $sources;
}

function public_page_cache_fingerprint(PDO $pdo,int $studioId,string $release,?int &$expires=null):?string
{
    $rates=studio_reference_rates();$rateState=studio_reference_rates_valid($rates,time())?json_encode($rates):'unavailable';
    $hash=hash_init('sha256');hash_update($hash,$release.'|'.$rateState);$expires=time()+300;
    foreach(public_page_cache_sources()as$name=>$sql){
        $q=$pdo->prepare($sql);$q->execute([$studioId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
        if($name==='studio'&&!$rows)return null;
        foreach($rows as$row)foreach(['active_until','evidence_expires_at','token_expires_at','expires_at']as$field){
            $value=$row[$field]??null;$end=is_numeric($value)?(int)$value:strtotime((string)$value);
            if($end&&$end>time())$expires=min($expires,$end);
        }
        $encoded=array_map(static fn($row)=>json_encode($row,JSON_THROW_ON_ERROR),$rows);sort($encoded,SORT_STRING);
        hash_update($hash,$name.'|'.implode("\n",$encoded).'|');
    }
    return hash_final($hash);
}

function public_page_cache_template(string $html,string $nonce,string $csrf,string $contact,string $salt=''):string
{
    $replace=[];
    foreach([$nonce=>'@@MUSEUM_PUBLIC_NONCE'.$salt.'@@',$csrf=>'@@MUSEUM_PUBLIC_CSRF'.$salt.'@@',$contact=>'@@MUSEUM_PUBLIC_CONTACT'.$salt.'@@']as$value=>$marker)if($value!=='')$replace[$value]=$marker;
    return strtr($html,$replace);
}

function public_page_cache_hydrate(string $html,string $nonce,string $csrf,string $contact,string $salt=''):string
{
    return strtr($html,['@@MUSEUM_PUBLIC_NONCE'.$salt.'@@'=>$nonce,'@@MUSEUM_PUBLIC_CSRF'.$salt.'@@'=>$csrf,'@@MUSEUM_PUBLIC_CONTACT'.$salt.'@@'=>$contact]);
}

function public_page_cache_directory():string
{
    return private_data_path('public-page-cache');
}

/** A release or private configuration change makes every previous copy ineligible. */
function public_page_cache_release():string
{
    static $release=null;if($release!==null)return $release;
    $parts=[json_encode($GLOBALS['studio_ops_config']??[],JSON_THROW_ON_ERROR)];
    foreach([__DIR__.'/*.php',__DIR__.'/tax/*.php',dirname(__DIR__).'/assets/*.js',dirname(__DIR__).'/assets/*.css']as$pattern){
        foreach(glob($pattern)?:[]as$file)$parts[]=$file.':'.filemtime($file).':'.filesize($file);
    }
    return $release=hash('sha256',implode('|',$parts));
}

/** Runs before the large application bootstrap; failures always fall back to the ordinary renderer. */
function public_page_cache_boot():void
{
    if(PHP_SAPI==='cli'||!installed())return;
    $key=public_page_cache_request_key($_SERVER,$_GET,$_SESSION??[]);if($key===null)return;
    $GLOBALS['public_page_cache_key']=$key;
    header('X-Museum-Page-Cache: MISS');
    $file=public_page_cache_directory().'/'.$key.'.json';
    if(!is_file($file)||is_link($file)||filesize($file)>2500000)return;
    try{
        $entry=json_decode((string)file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
        if(!is_array($entry)||($entry['expires']??0)<=time()||($entry['key']??'')!==$key||!is_string($entry['html']??null))return;
        $id=(int)($entry['studio_id']??0);$expires=null;
        $fingerprint=public_page_cache_fingerprint(db(),$id,public_page_cache_release(),$expires);
        if($fingerprint===null||!hash_equals($entry['fingerprint']??'',$fingerprint))return;
        $csrf='';$contact='';$salt=(string)($entry['salt']??'');
        if(!preg_match('/^[a-f0-9]{32}$/D',$salt))return;
        if(str_contains($entry['html'],'@@MUSEUM_PUBLIC_CSRF'.$salt.'@@'))$csrf=csrf_token();
        if(str_contains($entry['html'],'@@MUSEUM_PUBLIC_CONTACT'.$salt.'@@')){
            require_once __DIR__.'/microsite_contact.php';
            $contact=microsite_contact_form_state($_SESSION,$id,$csrf,time())['token'];
        }
        $shared=public_page_cache_shareable($entry['html'],$_COOKIE,'','',200);
        $body=public_page_cache_hydrate($entry['html'],csp_nonce(),$csrf,$contact,$salt);
        foreach($entry['headers']??[]as$name=>$value)if(in_array($name,['Content-Type','Referrer-Policy','X-Robots-Tag'],true)&&is_string($value)&&!preg_match('/[\r\n]/',$value))header($name.': '.$value);
        header('Cache-Control: private, no-store');
        if($shared){$GLOBALS['public_page_cache_shared']=true;public_page_cache_share_headers();}
        header('X-Museum-Page-Cache: HIT');
        echo $body;exit;
    }catch(Throwable){/* Cache is an optimization, never an availability dependency. */}
}

/** Called after the real router resolves the tenant. Both ordinary and offline pages retain their design. */
function public_page_cache_capture(int $studioId):void
{
    $key=$GLOBALS['public_page_cache_key']??null;
    if(!is_string($key)||isset($GLOBALS['public_page_cache_capture']))return;
    try{$expires=null;$release=public_page_cache_release();$before=public_page_cache_fingerprint(db(),$studioId,$release,$expires);if($before===null)return;}
    catch(Throwable){return;}
    $GLOBALS['public_page_cache_capture']=true;
    // No browser/CDN copy may outlive a subsequent publish or privacy change.
    header('Cache-Control: private, no-store');
    header_register_callback('public_page_cache_share_headers');
    ob_start(static function(string $html,int $phase)use($key,$studioId,$release,$before,$expires):string{
        if(!($phase&PHP_OUTPUT_HANDLER_FINAL)||http_response_code()!==200||strlen($html)>2000000||!str_contains(strtolower($html),'</html>'))return $html;
        $GLOBALS['public_page_cache_shared']=public_page_cache_shareable($html,$_COOKIE,(string)($_SESSION['csrf_token']??''),(string)($_SESSION['microsite_contact_forms'][$studioId]['token']??''),200);
        try{
            $afterExpiry=null;$after=public_page_cache_fingerprint(db(),$studioId,$release,$afterExpiry);
            if($after!==$before)return $html;
            $headers=[];foreach(headers_list()as$header){[$name,$value]=array_pad(explode(':',$header,2),2,'');if(in_array($name,['Content-Type','Referrer-Policy','X-Robots-Tag'],true))$headers[$name]=trim($value);}
            $salt=bin2hex(random_bytes(16));
            $template=public_page_cache_template($html,csp_nonce(),(string)($_SESSION['csrf_token']??''),(string)($_SESSION['microsite_contact_forms'][$studioId]['token']??''),$salt);
            $entry=['key'=>$key,'studio_id'=>$studioId,'fingerprint'=>$before,'expires'=>min($expires,$afterExpiry),'headers'=>$headers,'html'=>$template,'salt'=>$salt];
            $dir=public_page_cache_directory();if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))return $html;
            if(is_link($dir))return $html;
            // Arbitrary public URL variations cannot consume unbounded private disk space.
            $copies=glob($dir.'/*.json')?:[];
            if(count($copies)>=2048){
                foreach($copies as$file)if(!is_link($file)&&filemtime($file)<time()-300)@unlink($file);
                if(count(glob($dir.'/*.json')?:[])>=2048&&!is_file($dir.'/'.$key.'.json'))return $html;
            }
            $tmp=tempnam($dir,'write-');if($tmp===false)return $html;@chmod($tmp,0600);
            try{if(file_put_contents($tmp,json_encode($entry,JSON_THROW_ON_ERROR),LOCK_EX)!==false)rename($tmp,$dir.'/'.$key.'.json');}
            finally{if(is_file($tmp))unlink($tmp);}
        }catch(Throwable){/* Send the verified ordinary response even when storage is unavailable. */}
        return $html;
    });
}
