<?php

declare(strict_types=1);

defined('STUDIO_OPS')||exit;

final class GovernmentTaxImportException extends RuntimeException
{
    public function __construct(private readonly string $safeFailureCode)
    {
        parent::__construct('Official tax data could not be verified. Checkout remains off.');
    }

    public function safeCode():string{return$this->safeFailureCode;}
}

interface GovernmentTaxFileHttpTransport extends PaymentHttpTransport
{
    /** @return array{status:int,headers:array<string,string>,bytes:int,sha256:string} */
    public function requestToFile(string $method,string $url,array $headers,?string $body,string $path,int $maximumBytes):array;
}

final class CurlGovernmentTaxHttpTransport implements GovernmentTaxFileHttpTransport
{
    public function __construct(private readonly int $maximumBytes=20971520,private readonly int $attempts=5){}

    public function request(string $method,string $url,array $headers,?string $body):array
    {
        // Some official hosts (legislature.maine.gov) reset a share of TLS connections. Retry only a failed connection,
        // never an answered request: a 403, 404 or changed page still fails on the first answer.
        for($attempt=1;;$attempt++){
            try{return$this->requestOnce($method,$url,$headers,$body);}
            catch(GovernmentTaxImportException$exception){
                if($exception->safeCode()!=='tax_source_transport_failure'||$attempt>=max(1,$this->attempts))throw$exception;
                sleep(3*$attempt);
            }
        }
    }

    private function requestOnce(string $method,string $url,array $headers,?string $body):array
    {
        if(strtoupper($method)!=='GET'||$body!==null)throw new GovernmentTaxImportException('tax_source_method_rejected');
        if(!function_exists('curl_init'))throw new GovernmentTaxImportException('tax_source_transport_unavailable');
        $responseHeaders=[];$responseBody='';$tooLarge=false;$headerLines=[];
        foreach($headers as$key=>$value)$headerLines[]=is_int($key)?(string)$value:(string)$key.': '.(string)$value;
        $handle=curl_init($url);
        curl_setopt_array($handle,[
            CURLOPT_CUSTOMREQUEST=>'GET',CURLOPT_HTTPHEADER=>$headerLines,CURLOPT_RETURNTRANSFER=>false,
            CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>45,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_HEADERFUNCTION=>static function($curl,string$line)use(&$responseHeaders):int{$parts=explode(':',$line,2);if(count($parts)===2)$responseHeaders[strtolower(trim($parts[0]))]=trim($parts[1]);return strlen($line);},
            CURLOPT_WRITEFUNCTION=>function($curl,string$chunk)use(&$responseBody,&$tooLarge):int{
                if(strlen($responseBody)+strlen($chunk)>max(1,$this->maximumBytes)){$tooLarge=true;return 0;}
                $responseBody.=$chunk;return strlen($chunk);
            },
        ]);
        $result=curl_exec($handle);$status=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);curl_close($handle);
        if($tooLarge)throw new GovernmentTaxImportException('tax_source_too_large');
        if($result===false)throw new GovernmentTaxImportException('tax_source_transport_failure');
        return['status'=>$status,'headers'=>$responseHeaders,'body'=>$responseBody];
    }

    public function requestToFile(string $method,string $url,array $headers,?string $body,string $path,int $maximumBytes):array
    {
        if(strtoupper($method)!=='GET'||$body!==null)throw new GovernmentTaxImportException('tax_source_method_rejected');
        if(!function_exists('curl_init'))throw new GovernmentTaxImportException('tax_source_transport_unavailable');
        $output=fopen($path,'wb');if($output===false)throw new GovernmentTaxImportException('tax_source_transport_failure');
        $responseHeaders=[];$tooLarge=false;$bytes=0;$hash=hash_init('sha256');$headerLines=[];$limit=max(1,min($this->maximumBytes,$maximumBytes));
        foreach($headers as$key=>$value)$headerLines[]=is_int($key)?(string)$value:(string)$key.': '.(string)$value;
        $handle=curl_init($url);
        curl_setopt_array($handle,[
            CURLOPT_CUSTOMREQUEST=>'GET',CURLOPT_HTTPHEADER=>$headerLines,CURLOPT_RETURNTRANSFER=>false,
            CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>120,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_HEADERFUNCTION=>static function($curl,string$line)use(&$responseHeaders):int{$parts=explode(':',$line,2);if(count($parts)===2)$responseHeaders[strtolower(trim($parts[0]))]=trim($parts[1]);return strlen($line);},
            CURLOPT_WRITEFUNCTION=>static function($curl,string$chunk)use($output,&$tooLarge,&$bytes,$limit,$hash):int{
                $length=strlen($chunk);if($bytes+$length>$limit){$tooLarge=true;return 0;}
                if($length!==0&&fwrite($output,$chunk)!==$length)return 0;
                hash_update($hash,$chunk);$bytes+=$length;return$length;
            },
        ]);
        try{$result=curl_exec($handle);$status=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);}
        finally{curl_close($handle);fclose($output);}
        if($tooLarge)throw new GovernmentTaxImportException('tax_source_too_large');
        if($result===false)throw new GovernmentTaxImportException('tax_source_transport_failure');
        return['status'=>$status,'headers'=>$responseHeaders,'bytes'=>$bytes,'sha256'=>hash_final($hash)];
    }
}

/** @return array{jurisdictions:list<string>,all:bool,dry_run:bool,supported_only:bool} */
function government_tax_cli_options(array $arguments):array
{
    $jurisdictions=[];$all=false;$dryRun=false;$supportedOnly=false;
    foreach(array_slice($arguments,1)as$argument){
        $argument=(string)$argument;
        if($argument==='--all'){$all=true;continue;}
        if($argument==='--supported'){$all=true;$supportedOnly=true;continue;}
        if($argument==='--dry-run'){$dryRun=true;continue;}
        if(str_starts_with($argument,'--jurisdiction=')){
            $state=strtoupper(trim(substr($argument,15)));
            if(preg_match('/^[A-Z]{2}$/',$state)!==1)throw new GovernmentTaxImportException('tax_update_cli_invalid');
            $jurisdictions[]=$state;continue;
        }
        throw new GovernmentTaxImportException('tax_update_cli_invalid');
    }
    $jurisdictions=array_values(array_unique($jurisdictions));
    if($all===($jurisdictions!==[]))throw new GovernmentTaxImportException('tax_update_cli_invalid');
    return['jurisdictions'=>$jurisdictions,'all'=>$all,'dry_run'=>$dryRun,'supported_only'=>$supportedOnly];
}

/** @return array<string,array<string,mixed>> */
function government_tax_cli_sources(array $options):array
{
    $sources=government_tax_sources();
    if(($options['supported_only']??false)===true)return array_filter($sources,static fn(array$source):bool=>($source['support_state']??'unsupported')==='supported');
    if(($options['all']??false)===true)return$sources;
    $selected=[];
    foreach((array)($options['jurisdictions']??[])as$state){
        $state=strtoupper((string)$state);
        if(!isset($sources[$state]))throw new GovernmentTaxImportException('tax_update_jurisdiction_unknown');
        $selected[$state]=$sources[$state];
    }
    return$selected;
}

function government_tax_response_header(array $headers,string $name):?string
{
    foreach($headers as$key=>$value)if(strtolower((string)$key)===strtolower($name))return trim((string)$value);
    return null;
}

function government_tax_source_url_is_registered(array $source,string $url):bool
{
    if(!government_tax_source_url_is_official($url))return false;
    $hosts=[];
    foreach($source as$field=>$value){
        if(!str_ends_with((string)$field,'_url')||!is_string($value)||$value==='')continue;
        $hosts[]=strtolower((string)parse_url($value,PHP_URL_HOST));
    }
    foreach((array)($source['redirect_hosts']??[])as$host)$hosts[]=strtolower(trim((string)$host));
    $hosts=array_values(array_unique(array_filter($hosts)));
    return in_array(strtolower((string)parse_url($url,PHP_URL_HOST)),$hosts,true);
}

function government_tax_redirect_url(string $current,string $location):?string
{
    $location=trim($location);
    if($location===''||str_starts_with($location,'//'))return null;
    if(str_starts_with($location,'https://'))return$location;
    if(str_contains($location,'://'))return null;
    $parts=parse_url($current);if(!is_array($parts)||($parts['scheme']??'')!=='https'||empty($parts['host']))return null;
    $origin='https://'.$parts['host'].(isset($parts['port'])?':'.(int)$parts['port']:'');
    if(str_starts_with($location,'/'))return$origin.$location;
    $path=(string)($parts['path']??'/');$base=substr($path,0,(int)strrpos($path,'/')+1);
    return$origin.$base.$location;
}

/** @return array{body:string,bytes:int,sha256:string,official_url:string,etag:?string,last_modified:?string,content_type:?string} */
function government_tax_fetch_registered_url(array $source,PaymentHttpTransport $http,string $url):array
{
    if(!government_tax_source_url_is_registered($source,$url))throw new GovernmentTaxImportException('tax_source_url_rejected');
    $maximum=max(1,(int)($source['max_download_bytes']??20971520));
    for($redirects=0;$redirects<=3;$redirects++){
        $response=$http->request('GET',$url,['Accept: */*'],null);
        $status=(int)($response['status']??0);$headers=is_array($response['headers']??null)?$response['headers']:[];
        if(in_array($status,[301,302,303,307,308],true)){
            $next=government_tax_redirect_url($url,(string)(government_tax_response_header($headers,'location')??''));
            if($next===null||!government_tax_source_url_is_registered($source,$next))throw new GovernmentTaxImportException('tax_source_redirect_rejected');
            $url=$next;continue;
        }
        if($status!==200)throw new GovernmentTaxImportException('tax_source_http_failure');
        $declared=government_tax_response_header($headers,'content-length');
        if($declared!==null&&ctype_digit($declared)&&(int)$declared>$maximum)throw new GovernmentTaxImportException('tax_source_too_large');
        $body=$response['body']??null;
        if(!is_string($body)||$body==='')throw new GovernmentTaxImportException('tax_source_empty');
        $bytes=strlen($body);if($bytes>$maximum)throw new GovernmentTaxImportException('tax_source_too_large');
        return[
            'body'=>$body,'bytes'=>$bytes,'sha256'=>hash('sha256',$body),'official_url'=>$url,
            'etag'=>government_tax_response_header($headers,'etag'),'last_modified'=>government_tax_response_header($headers,'last-modified'),
            'content_type'=>government_tax_response_header($headers,'content-type'),
        ];
    }
    throw new GovernmentTaxImportException('tax_source_redirect_limit');
}

/** @return array{body:string,bytes:int,sha256:string,official_url:string,etag:?string,last_modified:?string,content_type:?string} */
function government_tax_fetch_source(array $source,PaymentHttpTransport $http):array
{
    return government_tax_fetch_registered_url($source,$http,(string)($source['data_url']??$source['landing_url']??''));
}

/** @return array{path:string,bytes:int,sha256:string,official_url:string,etag:?string,last_modified:?string,content_type:?string} */
function government_tax_fetch_registered_url_to_path(array $source,PaymentHttpTransport $http,string $url):array
{
    if(!government_tax_source_url_is_registered($source,$url))throw new GovernmentTaxImportException('tax_source_url_rejected');
    $maximum=max(1,(int)($source['max_download_bytes']??20971520));
    $path=sys_get_temp_dir().DIRECTORY_SEPARATOR.'museum-tax-download-'.bin2hex(random_bytes(16)).'.bin';
    $created=@fopen($path,'x+b');if($created===false)throw new GovernmentTaxImportException('tax_source_transport_failure');fclose($created);
    try{
        for($redirects=0;$redirects<=3;$redirects++){
            if($http instanceof GovernmentTaxFileHttpTransport){$response=$http->requestToFile('GET',$url,['Accept: */*'],null,$path,$maximum);}
            else{
                $buffered=$http->request('GET',$url,['Accept: */*'],null);$body=$buffered['body']??null;
                if(!is_string($body)||strlen($body)>$maximum)throw new GovernmentTaxImportException('tax_source_too_large');
                if(file_put_contents($path,$body)!==strlen($body))throw new GovernmentTaxImportException('tax_source_transport_failure');
                $response=['status'=>(int)($buffered['status']??0),'headers'=>is_array($buffered['headers']??null)?$buffered['headers']:[],'bytes'=>strlen($body),'sha256'=>hash('sha256',$body)];
            }
            $status=(int)($response['status']??0);$headers=is_array($response['headers']??null)?$response['headers']:[];
            if(in_array($status,[301,302,303,307,308],true)){
                $next=government_tax_redirect_url($url,(string)(government_tax_response_header($headers,'location')??''));
                if($next===null||!government_tax_source_url_is_registered($source,$next))throw new GovernmentTaxImportException('tax_source_redirect_rejected');
                $url=$next;continue;
            }
            if($status!==200)throw new GovernmentTaxImportException('tax_source_http_failure');
            $declared=government_tax_response_header($headers,'content-length');
            if($declared!==null&&ctype_digit($declared)&&(int)$declared>$maximum)throw new GovernmentTaxImportException('tax_source_too_large');
            $bytes=(int)($response['bytes']??0);$sha=(string)($response['sha256']??'');
            if($bytes<1||$bytes>$maximum||filesize($path)!==$bytes||!preg_match('/^[a-f0-9]{64}$/',$sha))throw new GovernmentTaxImportException('tax_source_empty');
            return['path'=>$path,'bytes'=>$bytes,'sha256'=>$sha,'official_url'=>$url,'etag'=>government_tax_response_header($headers,'etag'),'last_modified'=>government_tax_response_header($headers,'last-modified'),'content_type'=>government_tax_response_header($headers,'content-type')];
        }
        throw new GovernmentTaxImportException('tax_source_redirect_limit');
    }catch(Throwable$exception){if(is_file($path))unlink($path);throw$exception;}
}

/** @param list<string> $names */
function government_tax_zip_entry_names_are_safe(array $names):bool
{
    foreach($names as$name){
        $name=str_replace('\\','/',trim((string)$name));
        if($name===''||str_starts_with($name,'/')||preg_match('/^[A-Za-z]:\//',$name)===1)return false;
        foreach(explode('/',$name)as$part)if($part==='..'||$part==='')return false;
    }
    return true;
}

/** @return array{valid:bool,evidence_sha256:string,row_count:int} */
function government_tax_validate_artifact_metadata(array $source,array $artifact,DateTimeImmutable $now):array
{
    if(!preg_match('/^[a-f0-9]{64}$/',(string)($artifact['sha256']??'')))throw new GovernmentTaxImportException('tax_source_hash_invalid');
    $parser=(string)($artifact['parser_version']??'');
    if($parser===''||preg_match('/^[a-z0-9][a-z0-9._-]{2,79}$/',$parser)!==1)throw new GovernmentTaxImportException('tax_source_parser_invalid');
    $rows=(int)($artifact['row_count']??0);$minimum=max(1,(int)($artifact['minimum_row_count']??1));
    if($rows<$minimum)throw new GovernmentTaxImportException('tax_source_row_count_invalid');
    foreach((array)($artifact['rate_millionths']??[])as$rate)if(!is_int($rate)||$rate<0||$rate>1000000)throw new GovernmentTaxImportException('tax_source_rate_invalid');
    try{
        $effective=new DateTimeImmutable((string)($artifact['effective_from']??''));
        $expires=new DateTimeImmutable((string)($artifact['expires_at']??''));
        $effectiveTo=($artifact['effective_to']??null)===null?null:new DateTimeImmutable((string)$artifact['effective_to']);
    }catch(Throwable){throw new GovernmentTaxImportException('tax_source_dates_invalid');}
    if($expires<=$now||$expires<=$effective||($effectiveTo!==null&&($effectiveTo<$effective||$expires<$effectiveTo)))throw new GovernmentTaxImportException('tax_source_dates_invalid');
    if(!government_tax_source_url_is_registered($source,(string)($artifact['official_url']??'')))throw new GovernmentTaxImportException('tax_source_url_rejected');
    $evidence=[
        'expires_at'=>$expires->format(DateTimeInterface::ATOM),'effective_from'=>$effective->format(DateTimeInterface::ATOM),
        'effective_to'=>$effectiveTo?->format(DateTimeInterface::ATOM),'format'=>(string)($source['format']??''),
        'parser_version'=>$parser,'row_count'=>$rows,'sha256'=>(string)$artifact['sha256'],'source_key'=>(string)($source['source_key']??''),
    ];
    return['valid'=>true,'evidence_sha256'=>hash('sha256',json_encode($evidence,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)),'row_count'=>$rows];
}

/** @param callable(array<string,mixed>,array<string,mixed>,DateTimeImmutable):array<string,mixed> $adapter */
function government_tax_download_and_validate(array $source,PaymentHttpTransport $http,callable $adapter,DateTimeImmutable $now):array
{
    $download=government_tax_fetch_source($source,$http);$parsed=$adapter($source,$download,$now,$http);
    if(!is_array($parsed))throw new GovernmentTaxImportException('tax_source_parser_invalid');
    $artifact=array_replace($download,$parsed);government_tax_validate_artifact_metadata($source,$artifact,$now);
    return$artifact;
}

function government_tax_adapter_for(array $source):?callable
{
    $function='government_tax_adapter_'.preg_replace('/[^a-z0-9]+/','_',strtolower((string)($source['importer_id']??'')));
    return function_exists($function)?$function:null;
}

/** @return array{bytes:int,row_count:int,sha256:string,official_url:string} */
function government_tax_validate_source_dry_run(array $source,PaymentHttpTransport $http,callable $adapter,DateTimeImmutable $now):array
{
    $artifact=null;
    try{
        $artifact=government_tax_download_and_validate($source,$http,$adapter,$now);
        return['bytes'=>(int)$artifact['bytes'],'row_count'=>(int)$artifact['row_count'],'sha256'=>(string)$artifact['sha256'],'official_url'=>(string)$artifact['official_url']];
    }finally{if(is_array($artifact))government_tax_cleanup_artifact($artifact);}
}

require_once __DIR__.'/government_tax_repository.php';

/**
 * @param callable(array<string,mixed>,array<string,mixed>,DateTimeImmutable):array<string,mixed> $adapter
 * @return array{state:string,version_id:?int,bytes:int,row_count:int}
 */
function government_tax_run_source_update(PDO $pdo,array $source,PaymentHttpTransport $http,callable $adapter,DateTimeImmutable $now,bool $dryRun=false):array
{
    $runId=government_tax_start_update_run($pdo,$source,$now);$bytes=0;$rows=0;$versionId=null;$artifact=null;
    try{
        $artifact=government_tax_download_and_validate($source,$http,$adapter,$now);
        $bytes=(int)$artifact['bytes'];$rows=(int)($artifact['row_count']??0);
        if($dryRun){
            government_tax_finish_update_run($pdo,$runId,'validated',$now,null,null,$bytes,$rows);
            return['state'=>'validated','version_id'=>null,'bytes'=>$bytes,'row_count'=>$rows];
        }
        $versionId=government_tax_stage_version($pdo,$source,$artifact,$now);
        $versionStatus=government_tax_version_status($pdo,$versionId);
        if(($versionStatus['validation_state']??null)==='promoted'){
            if(new DateTimeImmutable((string)$versionStatus['expires_at'])<=$now)throw new GovernmentTaxImportException('tax_source_version_expired');
            government_tax_finish_update_run($pdo,$runId,'skipped',$now,$versionId,null,$bytes,$rows);
            return['state'=>'skipped','version_id'=>$versionId,'bytes'=>$bytes,'row_count'=>$rows];
        }
        government_tax_validate_version($pdo,$versionId);
        government_tax_promote_version($pdo,$versionId,$now);
        government_tax_finish_update_run($pdo,$runId,'promoted',$now,$versionId,null,$bytes,$rows);
        return['state'=>'promoted','version_id'=>$versionId,'bytes'=>$bytes,'row_count'=>$rows];
    }catch(GovernmentTaxImportException $exception){
        government_tax_finish_update_run($pdo,$runId,'failed',$now,$versionId,$exception->safeCode(),$bytes,$rows);
        throw$exception;
    }catch(Throwable){
        government_tax_finish_update_run($pdo,$runId,'failed',$now,$versionId,'tax_update_unexpected_failure',$bytes,$rows);
        throw new GovernmentTaxImportException('tax_update_unexpected_failure');
    }finally{if(is_array($artifact))government_tax_cleanup_artifact($artifact);}
}
