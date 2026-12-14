<?php

declare(strict_types=1);

define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/payment_http.php';
require dirname(__DIR__).'/public/app/tax/government_tax_sources.php';
require dirname(__DIR__).'/public/app/tax/government_tax_importer.php';
require dirname(__DIR__).'/public/app/tax/adapters/streamlined.php';

function government_tax_streamlined_check(bool $condition,string $message):void
{
    if($condition)return;
    fwrite(STDERR,"Government Streamlined adapter failed: {$message}\n");
    exit(1);
}

$rateCsv=(string)file_get_contents(__DIR__.'/fixtures/tax/streamlined/wa-rate-sample.csv');
$boundaryCsv=(string)file_get_contents(__DIR__.'/fixtures/tax/streamlined/wa-boundary-sample.csv');
$rates=streamlined_parse_rate_csv($rateCsv,'WA');
$boundaries=streamlined_parse_boundary_csv($boundaryCsv,'WA');

$directory='<a href="WAR2026Q3MAY27.zip">Q3</a><a href="WAR2026Q4AUG27.zip">Q4</a>';
government_tax_streamlined_check(
    streamlined_discover_artifact_url($directory,'WA','R','https://www.streamlinedsalestax.org/ratesandboundry/Rates/')==='https://www.streamlinedsalestax.org/ratesandboundry/Rates/WAR2026Q4AUG27.zip',
    'live directory discovery selected a stale quarter'
);
$directDirectory='<a href="ARR2026Q3JUN02.csv">current direct CSV</a>';
government_tax_streamlined_check(
    streamlined_discover_artifact_url($directDirectory,'AR','R','https://www.streamlinedsalestax.org/ratesandboundry/Rates/')==='https://www.streamlinedsalestax.org/ratesandboundry/Rates/ARR2026Q3JUN02.csv',
    'direct official CSV artifact was not discovered'
);

government_tax_streamlined_check(count($rates)===8,'all effective-dated rate rows were not parsed');
government_tax_streamlined_check($rates[0]['level']==='state'&&$rates[0]['rate_millionths']===65000,'state component changed');
government_tax_streamlined_check($rates[3]['level']==='city'&&$rates[3]['rate_millionths']===38000,'city component changed');
government_tax_streamlined_check($rates[5]['level']==='special'&&$rates[5]['rate_millionths']===39000,'special-district component changed');
government_tax_streamlined_check(count($boundaries)===8&&!$boundaries[7]['usable'],'historical malformed address row was not isolated');

$source=government_tax_sources()['WA'];
government_tax_streamlined_check(isset($source['rate_directory_url'],$source['boundary_directory_url']),'official Streamlined directories are not registered');
government_tax_streamlined_check(isset($source['taxability_api_url']),'official Streamlined taxability matrix API is not registered');
government_tax_streamlined_check(function_exists('government_tax_adapter_streamlined_v1'),'live Streamlined updater adapter is missing');
$matrixVersion=streamlined_select_taxability_matrix_version(json_encode([['stateId'=>47,'formId'=>14954,'version'=>2026.0,'published'=>true],['stateId'=>47,'formId'=>14833,'version'=>2025.1,'published'=>true]],JSON_THROW_ON_ERROR),'WA');
$matrixRules=streamlined_parse_taxability_matrix_rows(json_encode([['tOriginId'=>6,'displayColumns'=>[['orderId'=>1,'tValue'=>'11010','value'=>null],['orderId'=>3,'tValue'=>'','value'=>'1'],['orderId'=>4,'tValue'=>'','value'=>'RCW 82.08.010']]]],JSON_THROW_ON_ERROR),'WA',$matrixVersion,new DateTimeImmutable('2026-09-01 12:00:00'));
government_tax_streamlined_check($matrixVersion['form_id']===14954&&$matrixVersion['version']==='2026','current published state matrix was not selected');
government_tax_streamlined_check($matrixRules['product_rule']['taxability_state']==='taxable'&&$matrixRules['shipping_rule']['shipping_taxability']==='taxable','current official matrix rules were not normalized');
$artifact=streamlined_build_artifact(
    $source,$rateCsv,$boundaryCsv,new DateTimeImmutable('2026-09-01 12:00:00 America/Los_Angeles'),
    'https://www.streamlinedsalestax.org/ratesandboundry/Rates/WAR2026Q4AUG27.zip',
    'https://www.streamlinedsalestax.org/ratesandboundry/Boundary/WAB2026Q4AUG27.zip'
);
government_tax_streamlined_check($artifact['row_count']===16,'normalized artifact row count changed');
government_tax_streamlined_check($artifact['parser_version']==='streamlined-v1.1.0','address-aware parser version was not advanced');
government_tax_streamlined_check(count($artifact['jurisdictions'])===4,'normalized jurisdictions were not deduplicated');
government_tax_streamlined_check(count($artifact['boundaries'])===8,'each boundary component was not retained for exact addition');
government_tax_streamlined_check(count($artifact['address_boundaries'])===6,'address-level jurisdiction components were not retained');
government_tax_streamlined_check($artifact['sha256']===hash('sha256',$rateCsv."\0".$boundaryCsv),'combined artifact checksum changed');
$activeBlank=$boundaryCsv."A,20261001,99991231,,,E,NE,5TH,CT,,,,,,BELLEVUE,98005,3034,,,,,01704,53,53,,05210,,,\n";
try{streamlined_build_artifact($source,$rateCsv,$activeBlank,new DateTimeImmutable('2026-09-01 12:00:00 America/Los_Angeles'),'https://www.streamlinedsalestax.org/ratesandboundry/Rates/WAR2026Q4AUG27.zip','https://www.streamlinedsalestax.org/ratesandboundry/Boundary/WAB2026Q4AUG27.zip');government_tax_streamlined_check(false,'active malformed official address row was accepted');}
catch(GovernmentTaxImportException$exception){government_tax_streamlined_check($exception->safeCode()==='tax_source_parser_invalid','active malformed row returned the wrong failure');}

$september=streamlined_lookup($rates,$boundaries,'98001',null,new DateTimeImmutable('2026-09-15'));
government_tax_streamlined_check($september['total_rate_millionths']===104000,'September ZIP total must be 10.4%');
government_tax_streamlined_check($september['components']===['45:53'=>65000,'63:L1701'=>39000],'September component arithmetic changed');

$octoberZip=streamlined_lookup($rates,$boundaries,'98001',null,new DateTimeImmutable('2026-10-15'));
government_tax_streamlined_check($octoberZip['total_rate_millionths']===104000,'October ZIP fallback total must be 10.4%');
$octoberPlus4=streamlined_lookup($rates,$boundaries,'98001','2704',new DateTimeImmutable('2026-10-15'));
government_tax_streamlined_check($octoberPlus4['total_rate_millionths']===105000,'ZIP+4 total must override ZIP fallback at 10.5%');
$city=streamlined_lookup($rates,$boundaries,'98005',null,new DateTimeImmutable('2026-10-15'));
government_tax_streamlined_check($city['total_rate_millionths']===103000,'city boundary total must be 10.3%');
$address=streamlined_lookup_address($rates,$boundaries,['number'=>'120','predirectional'=>'','street_name'=>'MAIN','suffix'=>'ST','postdirectional'=>'','city'=>'BELLEVUE','zip'=>'98005','plus4'=>null],new DateTimeImmutable('2026-10-15'));
government_tax_streamlined_check($address['total_rate_millionths']===105000&&$address['boundary']['record_type']==='A','exact address did not take priority over ZIP fallback');
$fallback=streamlined_lookup_address($rates,$boundaries,['number'=>'120','predirectional'=>'','street_name'=>'OTHER','suffix'=>'ST','postdirectional'=>'','city'=>'BELLEVUE','zip'=>'98005','plus4'=>null],new DateTimeImmutable('2026-10-15'));
government_tax_streamlined_check($fallback['total_rate_millionths']===103000&&$fallback['boundary']['record_type']==='Z','unmatched address did not fall back to ZIP');
$secondary=streamlined_lookup_address($rates,$boundaries,['number'=>'851','predirectional'=>'','street_name'=>'137TH','suffix'=>'AVE','postdirectional'=>'NE','secondary_abbreviation'=>'APT','secondary_number'=>'B7-201','city'=>'BELLEVUE','zip'=>'98005','plus4'=>'0001'],new DateTimeImmutable('2026-10-15'));
government_tax_streamlined_check($secondary['total_rate_millionths']===103000&&$secondary['boundary']['record_type']==='A','official-style secondary address range was not matched');
$secondaryFallback=streamlined_lookup_address($rates,$boundaries,['number'=>'851','predirectional'=>'','street_name'=>'137TH','suffix'=>'AVE','postdirectional'=>'NE','secondary_abbreviation'=>'APT','secondary_number'=>'B7-999','city'=>'BELLEVUE','zip'=>'98005','plus4'=>null],new DateTimeImmutable('2026-10-15'));
government_tax_streamlined_check($secondaryFallback['boundary']['record_type']==='Z','out-of-range secondary address did not fall back safely');
$fractional=streamlined_lookup_address($rates,$boundaries,['number'=>'300 1/2','predirectional'=>'','street_name'=>'8TH','suffix'=>'AVE','postdirectional'=>'N','city'=>'BELLEVUE','zip'=>'98005','plus4'=>'4306'],new DateTimeImmutable('2026-02-15'));
government_tax_streamlined_check($fractional['total_rate_millionths']===103000&&$fractional['boundary']['record_type']==='A','official fractional house-number range was not matched');

$correctedRates=streamlined_parse_rate_csv($rateCsv."53,63,L1702,0.04100,0.04100,0.04100,0.04100,20260701,20310331\n",'WA');
$corrected=streamlined_lookup($correctedRates,$boundaries,'98001','2704',new DateTimeImmutable('2026-10-15'));
government_tax_streamlined_check($corrected['total_rate_millionths']===106000,'later correction row did not take precedence');

$correctedBoundaryCsv=$boundaryCsv."4,20261001,99991231,,,,,,,,,,,,,,,98001,2704,98001,2704,01703,53,53,,05210,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,,\n";
$correctedBoundary=streamlined_parse_boundary_csv($correctedBoundaryCsv,'WA');
$corrected=streamlined_lookup($rates,$correctedBoundary,'98001','2704',new DateTimeImmutable('2026-10-15'));
government_tax_streamlined_check($corrected['total_rate_millionths']===103000,'later quarterly boundary correction did not take precedence');

try{streamlined_lookup($rates,$boundaries,'99999',null,new DateTimeImmutable('2026-10-15'));government_tax_streamlined_check(false,'missing boundary was estimated');}
catch(GovernmentTaxImportException$exception){government_tax_streamlined_check($exception->safeCode()==='tax_boundary_unsupported','wrong missing-boundary failure');}

$beforeDownloads=glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'museum-tax-download-*')?:[];
$failureHttp=new class implements PaymentHttpTransport{
    private int$call=0;
    public function request(string$method,string$url,array$headers,?string$body):array{
        $this->call++;
        return match($this->call){
            1=>['status'=>200,'headers'=>[],'body'=>'<a href="WAB2026Q4AUG27.zip">boundary</a>'],
            2=>['status'=>200,'headers'=>[],'body'=>'[{"stateId":47,"formId":14954,"version":2026.0,"published":true}]'],
            3=>['status'=>200,'headers'=>[],'body'=>'[{"tOriginId":6,"displayColumns":[{"orderId":3,"value":"1"},{"orderId":4,"value":"RCW 82.08.010"}]}]'],
            4=>['status'=>200,'headers'=>[],'body'=>'rate-zip-placeholder'],
            default=>['status'=>500,'headers'=>[],'body'=>'failure'],
        };
    }
};
try{government_tax_adapter_streamlined_v1($source,['body'=>'<a href="WAR2026Q4AUG27.zip">rate</a>','official_url'=>$source['rate_directory_url']],new DateTimeImmutable('2026-09-01 12:00:00'),$failureHttp);government_tax_streamlined_check(false,'failed second artifact was accepted');}
catch(GovernmentTaxImportException$exception){government_tax_streamlined_check($exception->safeCode()==='tax_source_http_failure','wrong second-artifact failure');}
$afterDownloads=glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'museum-tax-download-*')?:[];
government_tax_streamlined_check($afterDownloads===$beforeDownloads,'failed multi-artifact download leaked a temporary file');

if(class_exists('ZipArchive')){
    $makeZip=static function(string$name,string$contents):string{
        $path=tempnam(sys_get_temp_dir(),'museum-tax-test-');
        if($path===false)throw new RuntimeException('Could not create fixture ZIP.');
        $zip=new ZipArchive();
        if($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new RuntimeException('Could not open fixture ZIP.');
        $zip->addFromString($name,$contents);$zip->close();$body=(string)file_get_contents($path);unlink($path);return$body;
    };
    $rateZip=$makeZip('WAR2026Q4AUG27.csv',$rateCsv);$boundaryZip=$makeZip('WAB2026Q4AUG27.csv',$boundaryCsv);
    $extracted=streamlined_extract_single_csv_to_path($rateZip);
    government_tax_streamlined_check((string)file_get_contents($extracted)===$rateCsv,'ZIP was not extracted through a bounded stream');
    unlink($extracted);
    $directPath=streamlined_materialize_csv_path(['body'=>$rateCsv,'official_url'=>'https://www.streamlinedsalestax.org/ratesandboundry/Rates/WAR2026Q4AUG27.csv']);
    government_tax_streamlined_check((string)file_get_contents($directPath)===$rateCsv,'direct official CSV was not materialized safely');
    unlink($directPath);
    $http=new class($source,$rateZip,$boundaryZip)implements PaymentHttpTransport{
        public function __construct(private array$source,private string$rateZip,private string$boundaryZip){}
        public function request(string$method,string$url,array$headers,?string$body):array{
            $responses=[
                $this->source['rate_directory_url']=>'<a href="WAR2026Q4AUG27.zip">rates</a>',
                $this->source['boundary_directory_url']=>'<a href="WAB2026Q4AUG27.zip">boundaries</a>',
                rtrim($this->source['taxability_api_url'],'/').'/forms/State/47/FormType/1/Versions'=>'[{"stateId":47,"formId":14954,"version":2026.0,"published":true}]',
                rtrim($this->source['taxability_api_url'],'/').'/forms/14954/rows'=>'[{"tOriginId":6,"displayColumns":[{"orderId":1,"tValue":"11010","value":null},{"orderId":3,"tValue":"","value":"1"},{"orderId":4,"tValue":"","value":"RCW 82.08.010"}]}]',
                $this->source['rate_directory_url'].'WAR2026Q4AUG27.zip'=>$this->rateZip,
                $this->source['boundary_directory_url'].'WAB2026Q4AUG27.zip'=>$this->boundaryZip,
            ];
            if(!array_key_exists($url,$responses))throw new RuntimeException('Unexpected fixture URL '.$url);
            return['status'=>200,'headers'=>[],'body'=>$responses[$url]];
        }
    };
    $liveArtifact=government_tax_download_and_validate($source,$http,'government_tax_adapter_streamlined_v1',new DateTimeImmutable('2026-09-01 12:00:00 America/Los_Angeles'));
    government_tax_streamlined_check($liveArtifact['row_count']===18,'live updater did not parse both official ZIPs and the current state taxability matrix');
    government_tax_streamlined_check(isset($liveArtifact['normalized_spool_path'])&&!isset($liveArtifact['boundaries']),'live updater retained the entire official boundary file in memory');
    $normalized=iterator_to_array(government_tax_normalized_rows($liveArtifact),false);
    government_tax_streamlined_check(count(array_filter($normalized,static fn(array$row):bool=>$row['kind']==='jurisdiction'))===4,'spooled updater lost jurisdictions');
    government_tax_streamlined_check(count(array_filter($normalized,static fn(array$row):bool=>$row['kind']==='rate'))===8,'spooled updater lost effective rates');
    government_tax_streamlined_check(count(array_filter($normalized,static fn(array$row):bool=>$row['kind']==='boundary'))===8,'spooled updater lost boundary components');
    government_tax_streamlined_check(count(array_filter($normalized,static fn(array$row):bool=>$row['kind']==='address_boundary'))===6,'spooled updater lost address-level components');
    government_tax_streamlined_check(count(array_filter($normalized,static fn(array$row):bool=>$row['kind']==='product_rule'))===1,'spooled updater lost the fine-art taxability rule');
    government_tax_streamlined_check(count(array_filter($normalized,static fn(array$row):bool=>$row['kind']==='shipping_rule'))===1,'spooled updater lost the separately-stated shipping rule');
    government_tax_cleanup_artifact($liveArtifact);
}

fwrite(STDOUT,"PASS: Streamlined fixtures produce exact effective-dated address, state, city, special, ZIP and ZIP+4 rates.\n");
