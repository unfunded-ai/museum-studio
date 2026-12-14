<?php
declare(strict_types=1);

const MUSEUM_IMPORT_FETCH_MAX_BYTES=10*1024*1024;
const MUSEUM_IMPORT_FETCH_DEADLINE=25;

/** Public unicast only, including ranges FILTER_FLAG_NO_RES_RANGE does not cover. */
function museum_import_public_ip(string $ip):bool
{
    if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)===false)return false;
    $bytes=inet_pton($ip);if($bytes===false)return false;
    $cidrs=strlen($bytes)===4
        ?['0.0.0.0/8','10.0.0.0/8','100.64.0.0/10','127.0.0.0/8','169.254.0.0/16','172.16.0.0/12','192.0.0.0/24','192.0.2.0/24','192.168.0.0/16','198.18.0.0/15','198.51.100.0/24','203.0.113.0/24','224.0.0.0/4','240.0.0.0/4']
        :['2001::/23','2001:db8::/32','2002::/16','3fff::/20'];
    if(strlen($bytes)===16&&(ord($bytes[0])&0xe0)!==0x20)return false;
    foreach($cidrs as$cidr){
        [$network,$bits]=explode('/',$cidr);$network=inet_pton($network);$bits=(int)$bits;$whole=intdiv($bits,8);$rest=$bits%8;
        if(substr($bytes,0,$whole)===substr($network,0,$whole)&&($rest===0||((ord($bytes[$whole])^ord($network[$whole]))&(0xff<<(8-$rest)))===0))return false;
    }
    return true;
}

/** Resolver/transport injection is for isolated tests; the worker uses the built-in defaults. */
function museum_import_remote_target(string $url,?callable $resolver=null):array
{
    if(strlen($url)>4096||preg_match('/[\x00-\x20\x7f\\\\]/',$url))throw new InvalidArgumentException('Image links must be complete public HTTPS addresses.');
    $parts=parse_url($url);
    if(!is_array($parts)||($parts['scheme']??'')!=='https'||isset($parts['user'])||isset($parts['pass'])||isset($parts['fragment'])||(isset($parts['port'])&&(int)$parts['port']!==443))throw new InvalidArgumentException('Use an HTTPS image link without a password, fragment or custom port.');
    $host=strtolower((string)($parts['host']??''));
    if(strlen($host)>253||filter_var($host,FILTER_VALIDATE_IP)||!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$host)||preg_match('/\.(?:local|localhost|internal|home|lan)$/D',$host))throw new InvalidArgumentException('The image address must use a public hostname.');
    if($resolver===null){
        $resolver=static function(string $name):array{
            $records=@dns_get_record($name,DNS_A|DNS_AAAA);$addresses=[];
            if(is_array($records))foreach($records as$record){$ip=$record['ip']??$record['ipv6']??null;if(is_string($ip))$addresses[]=$ip;}
            return array_values(array_unique($addresses));
        };
    }
    $addresses=$resolver($host);
    if(!is_array($addresses)||!$addresses)throw new RuntimeException('The image host could not be resolved.');
    foreach($addresses as$ip)if(!is_string($ip)||!museum_import_public_ip($ip))throw new InvalidArgumentException('The image host does not resolve exclusively to public addresses.');
    return ['url'=>$url,'host'=>$host,'ip'=>$addresses[0]];
}

function museum_import_redirect_url(string $base,string $location):string
{
    if($location===''||strlen($location)>4096||preg_match('/[\x00-\x20\x7f\\\\]/',$location))throw new InvalidArgumentException('The image redirect is not a valid public address.');
    if(preg_match('/^[a-z][a-z0-9+.-]*:/i',$location))return $location;
    if(str_starts_with($location,'//'))return 'https:'.$location;
    $parts=parse_url($base);$origin='https://'.$parts['host'];
    if(str_starts_with($location,'?'))return $origin.($parts['path']??'/').$location;
    $path=str_starts_with($location,'/')?$location:preg_replace('~/[^/]*$~','/',(string)($parts['path']??'/')).$location;
    $query='';if(str_contains($path,'?')){[$path,$query]=explode('?',$path,2);$query='?'.$query;}
    $segments=[];foreach(explode('/',$path)as$segment){if($segment===''||$segment==='.')continue;if($segment==='..'){array_pop($segments);continue;}$segments[]=$segment;}
    return $origin.'/'.implode('/',$segments).$query;
}

/** No cookies, credentials, proxy, implicit redirects or unpinned second DNS lookup. */
function museum_import_fetch_transport(array $target,float $remaining):array
{
    if(!function_exists('curl_init'))throw new RuntimeException('The controlled image download service is unavailable.');
    $body='';$headers=[];$overflow=false;$headerBytes=0;
    $ip=str_contains($target['ip'],':')?'['.$target['ip'].']':$target['ip'];
    $curl=curl_init($target['url']);
    curl_setopt_array($curl,[
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_NOPROXY=>'*',
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_RESOLVE=>[$target['host'].':443:'.$ip],
        CURLOPT_CONNECTTIMEOUT_MS=>min(5000,(int)($remaining*1000)),CURLOPT_TIMEOUT_MS=>max(1,(int)($remaining*1000)),
        CURLOPT_HTTPHEADER=>['Accept: image/jpeg, image/png, image/webp','Accept-Encoding: identity'],
        CURLOPT_USERAGENT=>'Museum-Artwork-Import/1.0',CURLOPT_RETURNTRANSFER=>false,
        CURLOPT_HEADERFUNCTION=>static function($handle,string $line)use(&$headers,&$headerBytes):int{
            $headerBytes+=strlen($line);if($headerBytes>32768)return 0;
            if(preg_match('~^HTTP/~i',$line))$headers=[];
            if(str_contains($line,':')){[$name,$value]=explode(':',$line,2);$name=strtolower(trim($name));$value=trim($value);if(isset($headers[$name])&&$headers[$name]!==$value&&in_array($name,['location','content-length','content-encoding'],true))return 0;$headers[$name]=$value;}
            if(isset($headers['content-length'])&&(!ctype_digit($headers['content-length'])||(float)$headers['content-length']>MUSEUM_IMPORT_FETCH_MAX_BYTES))return 0;
            if(isset($headers['content-encoding'])&&strtolower($headers['content-encoding'])!=='identity')return 0;
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body,&$overflow):int{
            if(strlen($body)+strlen($chunk)>MUSEUM_IMPORT_FETCH_MAX_BYTES){$overflow=true;return 0;}
            $body.=$chunk;return strlen($chunk);
        },
    ]);
    try{
        $ok=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);$connected=(string)curl_getinfo($curl,CURLINFO_PRIMARY_IP);
        if($ok===false||$overflow||inet_pton($connected)!==inet_pton($target['ip']))throw new RuntimeException('The image could not be downloaded safely within its size and time limits.');
        return ['status'=>$status,'body'=>$body,'location'=>$headers['location']??'','encoding'=>$headers['content-encoding']??''];
    }finally{curl_close($curl);}
}

function museum_import_fetch_https(string $url,callable $authorized,?callable $resolver=null,?callable $transport=null):string
{
    $deadline=microtime(true)+MUSEUM_IMPORT_FETCH_DEADLINE;$transport??='museum_import_fetch_transport';
    for($redirect=0;$redirect<=3;$redirect++){
        if($authorized()!==true)throw new RuntimeException('Import access changed. No image was downloaded.');
        $target=museum_import_remote_target($url,$resolver);
        $remaining=$deadline-microtime(true);if($remaining<=0)throw new RuntimeException('Image download timed out.');
        if($authorized()!==true)throw new RuntimeException('Import access changed. No image was downloaded.');
        $response=$transport($target,$remaining);
        if(!in_array(strtolower((string)($response['encoding']??'')),['','identity'],true))throw new InvalidArgumentException('Compressed image responses are not supported.');
        if(in_array($response['status']??0,[301,302,303,307,308],true)){$url=museum_import_redirect_url($url,(string)($response['location']??''));continue;}
        $body=$response['body']??null;
        if(($response['status']??0)!==200||!is_string($body)||$body===''||strlen($body)>MUSEUM_IMPORT_FETCH_MAX_BYTES)throw new RuntimeException('The public image link did not return a complete image within 10 MB.');
        return $body;
    }
    throw new RuntimeException('The image link redirected too many times.');
}
