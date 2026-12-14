<?php

declare(strict_types=1);

define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/payment_http.php';
require dirname(__DIR__).'/public/app/tax/government_tax_sources.php';
require dirname(__DIR__).'/public/app/tax/government_tax_importer.php';

final class GovernmentTaxFixtureHttp implements PaymentHttpTransport
{
    /** @var list<array{status:int,headers:array<string,string>,body:string}> */
    public array $responses=[];
    /** @var list<string> */
    public array $urls=[];
    /** @var list<array<string,string>|list<string>> */
    public array $requestHeaders=[];

    public function request(string $method,string $url,array $headers,?string $body):array
    {
        $this->urls[]=$url;
        $this->requestHeaders[]=$headers;
        if(strtoupper($method)!=='GET'||$body!==null)throw new RuntimeException('Unexpected government fixture request.');
        if($this->responses===[])throw new RuntimeException('Missing government fixture response.');
        return array_shift($this->responses);
    }
}

final class GovernmentTaxFixtureStreamingHttp implements GovernmentTaxFileHttpTransport
{
    public bool $streamed=false;
    public function request(string $method,string $url,array $headers,?string $body):array{throw new RuntimeException('Buffered request must not be used.');}
    public function requestToFile(string $method,string $url,array $headers,?string $body,string $path,int $maximumBytes):array
    {
        $this->streamed=true;$contents=str_repeat("official-csv-row\n",10);file_put_contents($path,$contents);
        return['status'=>200,'headers'=>['content-length'=>(string)strlen($contents)],'bytes'=>strlen($contents),'sha256'=>hash('sha256',$contents)];
    }
}

function government_tax_importer_check(bool $condition,string $message):void
{
    if($condition)return;
    fwrite(STDERR,"Government tax importer failed: {$message}\n");
    exit(1);
}

function government_tax_expect_code(callable $operation,string $code):void
{
    try{$operation();}catch(GovernmentTaxImportException $exception){
        government_tax_importer_check($exception->safeCode()===$code,"expected {$code}, received {$exception->safeCode()}");
        government_tax_importer_check(!str_contains($exception->getMessage(),'SECRET_RESPONSE_BODY'),'response body leaked into exception');
        return;
    }
    government_tax_importer_check(false,"expected {$code}");
}

foreach(['government_tax_fetch_source','government_tax_stage_version','government_tax_validate_version','government_tax_promote_version'] as $function){
    government_tax_importer_check(function_exists($function),"missing {$function}");
}

$options=government_tax_cli_options(['update-government-tax-data.php','--jurisdiction=WA','--dry-run']);
government_tax_importer_check($options===['jurisdictions'=>['WA'],'all'=>false,'dry_run'=>true,'supported_only'=>false],'single-jurisdiction CLI options are wrong');
$options=government_tax_cli_options(['update-government-tax-data.php','--all']);
government_tax_importer_check($options===['jurisdictions'=>[],'all'=>true,'dry_run'=>false,'supported_only'=>false],'all-jurisdiction CLI options are wrong');
government_tax_expect_code(fn()=>government_tax_cli_options(['update-government-tax-data.php','--all','--jurisdiction=WA']),'tax_update_cli_invalid');
government_tax_expect_code(fn()=>government_tax_cli_options(['update-government-tax-data.php']),'tax_update_cli_invalid');

$source=government_tax_sources()['AR'];
$source['max_download_bytes']=1024;
$http=new GovernmentTaxFixtureHttp();
$http->responses=[['status'=>200,'headers'=>['etag'=>'"v1"','content-length'=>'13'],'body'=>'official-data']];
$artifact=government_tax_fetch_source($source,$http);
government_tax_importer_check($artifact['body']==='official-data','download body changed');
government_tax_importer_check($artifact['bytes']===13,'download byte count is wrong');
government_tax_importer_check($artifact['sha256']===hash('sha256','official-data'),'download SHA-256 is wrong');
government_tax_importer_check($artifact['official_url']===$source['data_url'],'official URL was not retained');
government_tax_importer_check(in_array('Accept: */*',$http->requestHeaders[0],true),'official ZIP-compatible Accept header is missing');

$streamingHttp=new GovernmentTaxFixtureStreamingHttp();
$streamed=government_tax_fetch_registered_url_to_path($source,$streamingHttp,(string)$source['data_url']);
government_tax_importer_check($streamingHttp->streamed&&is_file($streamed['path']),'large official artifact was not streamed to disk');
government_tax_importer_check($streamed['bytes']===170&&$streamed['sha256']===hash_file('sha256',$streamed['path']),'streamed artifact evidence is wrong');
unlink($streamed['path']);

$http=new GovernmentTaxFixtureHttp();
$http->responses=[
    ['status'=>302,'headers'=>['location'=>'/files/arrates.csv'],'body'=>''],
    ['status'=>200,'headers'=>[],'body'=>'redirected-data'],
];
$artifact=government_tax_fetch_source($source,$http);
government_tax_importer_check(count($http->urls)===2&&str_ends_with($artifact['official_url'],'/files/arrates.csv'),'same-host redirect was not followed safely');

$http=new GovernmentTaxFixtureHttp();
$http->responses=[['status'=>302,'headers'=>['location'=>'https://example.com/SECRET_RESPONSE_BODY.csv'],'body'=>'SECRET_RESPONSE_BODY']];
government_tax_expect_code(fn()=>government_tax_fetch_source($source,$http),'tax_source_redirect_rejected');

$badSource=$source;$badSource['data_url']='https://example.com/rates.csv';
government_tax_expect_code(fn()=>government_tax_fetch_source($badSource,new GovernmentTaxFixtureHttp()),'tax_source_url_rejected');

$http=new GovernmentTaxFixtureHttp();
$http->responses=[['status'=>200,'headers'=>['content-length'=>'2048'],'body'=>'SECRET_RESPONSE_BODY']];
government_tax_expect_code(fn()=>government_tax_fetch_source($source,$http),'tax_source_too_large');

government_tax_importer_check(government_tax_zip_entry_names_are_safe(['rates.csv','nested/boundaries.txt']),'safe ZIP entries were rejected');
government_tax_importer_check(!government_tax_zip_entry_names_are_safe(['../secret.txt']),'ZIP parent traversal was accepted');
government_tax_importer_check(!government_tax_zip_entry_names_are_safe(['/absolute.txt']),'ZIP absolute path was accepted');
government_tax_importer_check(!government_tax_zip_entry_names_are_safe(['C:\\secret.txt']),'ZIP drive path was accepted');

$metadata=$artifact+[
    'parser_version'=>'streamlined-v1.0.0',
    'row_count'=>2,
    'minimum_row_count'=>1,
    'effective_from'=>'2026-10-01 00:00:00',
    'effective_to'=>null,
    'expires_at'=>'2027-01-05 00:00:00',
    'rate_millionths'=>[40000,32500],
];
$evidence=government_tax_validate_artifact_metadata($source,$metadata,new DateTimeImmutable('2026-09-01 12:00:00'));
government_tax_importer_check($evidence['valid']===true&&strlen($evidence['evidence_sha256'])===64,'valid artifact metadata did not produce evidence');

$adapterSawTransport=false;
$overrideSha=hash('sha256','combined-official-artifacts');
$combinedHttp=new GovernmentTaxFixtureHttp();
$combinedHttp->responses=[['status'=>200,'headers'=>[],'body'=>'directory']];
$combined=government_tax_download_and_validate($source,$combinedHttp,static function(array$registered,array$download,DateTimeImmutable$at,PaymentHttpTransport$transport)use(&$adapterSawTransport,$overrideSha):array{
    $adapterSawTransport=$transport instanceof GovernmentTaxFixtureHttp;
    return[
        'body'=>'combined','bytes'=>8,'sha256'=>$overrideSha,'official_url'=>$registered['data_url'],
        'parser_version'=>'streamlined-v1.0.0','row_count'=>1,'minimum_row_count'=>1,
        'effective_from'=>'2026-10-01 00:00:00','effective_to'=>null,'expires_at'=>'2027-01-05 00:00:00','rate_millionths'=>[65000],
    ];
},new DateTimeImmutable('2026-09-01 12:00:00'));
government_tax_importer_check($adapterSawTransport,'adapter did not receive the bounded official-source transport');
government_tax_importer_check($combined['sha256']===$overrideSha,'multi-artifact adapter checksum did not replace the directory checksum');

$drySpool=government_tax_create_normalized_spool();fclose($drySpool['handle']);file_put_contents($drySpool['path'],json_encode(['kind'=>'jurisdiction','source_jurisdiction_id'=>'45:05','level'=>'state','name'=>'AR'],JSON_THROW_ON_ERROR)."\n");
$dryHttp=new GovernmentTaxFixtureHttp();$dryHttp->responses=[['status'=>200,'headers'=>[],'body'=>'directory']];
$drySummary=government_tax_validate_source_dry_run($source,$dryHttp,static fn(array$registered,array$download,DateTimeImmutable$at):array=>[
    'sha256'=>hash('sha256','dry-spool'),'official_url'=>$registered['data_url'],'parser_version'=>'streamlined-v1.0.0',
    'row_count'=>1,'minimum_row_count'=>1,'effective_from'=>'2026-10-01 00:00:00','effective_to'=>null,'expires_at'=>'2027-01-05 00:00:00',
    'rate_millionths'=>[65000],'normalized_spool_path'=>$drySpool['path'],
],new DateTimeImmutable('2026-09-01 12:00:00'));
government_tax_importer_check($drySummary['row_count']===1&&!is_file($drySpool['path']),'dry-run validation leaked its normalized spool');

$invalid=$metadata;$invalid['rate_millionths']=[1000001];
government_tax_expect_code(fn()=>government_tax_validate_artifact_metadata($source,$invalid,new DateTimeImmutable('2026-09-01 12:00:00')),'tax_source_rate_invalid');
$invalid=$metadata;$invalid['row_count']=0;
government_tax_expect_code(fn()=>government_tax_validate_artifact_metadata($source,$invalid,new DateTimeImmutable('2026-09-01 12:00:00')),'tax_source_row_count_invalid');
$invalid=$metadata;$invalid['expires_at']='2026-09-01 11:59:59';
government_tax_expect_code(fn()=>government_tax_validate_artifact_metadata($source,$invalid,new DateTimeImmutable('2026-09-01 12:00:00')),'tax_source_dates_invalid');
$invalid=$metadata;$invalid['official_url']='https://cdtfa.ca.gov/rates.csv';
government_tax_expect_code(fn()=>government_tax_validate_artifact_metadata($source,$invalid,new DateTimeImmutable('2026-09-01 12:00:00')),'tax_source_url_rejected');

$timeoutHttp=new class implements PaymentHttpTransport{
    public function request(string $method,string $url,array $headers,?string $body):array{throw new GovernmentTaxImportException('tax_source_transport_failure');}
};
government_tax_expect_code(fn()=>government_tax_fetch_source($source,$timeoutHttp),'tax_source_transport_failure');

fwrite(STDOUT,"PASS: government tax downloads and metadata validation fail closed before database promotion.\n");
