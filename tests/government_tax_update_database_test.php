<?php

declare(strict_types=1);

define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/payment_http.php';
require dirname(__DIR__).'/public/app/tax/government_tax_sources.php';
require dirname(__DIR__).'/public/app/tax/government_tax_importer.php';

function government_tax_update_db_check(bool $condition,string $message):void
{
    if($condition)return;
    fwrite(STDERR,"Government tax update database failed: {$message}\n");
    exit(1);
}

if(!in_array('sqlite',PDO::getAvailableDrivers(),true)){
    fwrite(STDOUT,"SKIP: PDO SQLite unavailable for government updater transaction test.\n");
    exit(0);
}

$pdo=new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE tax_source_registry (
    source_key TEXT PRIMARY KEY,jurisdiction_code TEXT NOT NULL,source_owner TEXT NOT NULL,
    official_landing_url TEXT NOT NULL,official_data_url TEXT,source_format TEXT NOT NULL,
    importer_id TEXT NOT NULL,boundary_method TEXT NOT NULL,cadence_hours INTEGER NOT NULL,
    freshness_limit_hours INTEGER NOT NULL,support_state TEXT NOT NULL,created_at TEXT NOT NULL,updated_at TEXT NOT NULL
)");
$pdo->exec("CREATE TABLE tax_source_versions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,source_key TEXT NOT NULL,artifact_sha256 TEXT NOT NULL,
    official_url TEXT NOT NULL,fetched_at TEXT NOT NULL,effective_from TEXT NOT NULL,effective_to TEXT,
    expires_at TEXT NOT NULL,parser_version TEXT NOT NULL,row_count INTEGER NOT NULL,
    validation_state TEXT NOT NULL,validation_evidence_sha256 TEXT,promoted_at TEXT,created_at TEXT NOT NULL,
    UNIQUE(source_key,artifact_sha256,parser_version)
)");
$pdo->exec("CREATE UNIQUE INDEX one_promoted_tax_version ON tax_source_versions(source_key) WHERE validation_state='promoted'");
$pdo->exec("CREATE TABLE tax_jurisdictions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER NOT NULL,state_code TEXT NOT NULL,jurisdiction_level TEXT NOT NULL,
    source_jurisdiction_id TEXT NOT NULL,parent_source_jurisdiction_id TEXT,jurisdiction_name TEXT NOT NULL,created_at TEXT NOT NULL,
    UNIQUE(version_id,jurisdiction_level,source_jurisdiction_id)
)");
$pdo->exec("CREATE TABLE tax_postal_boundaries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER NOT NULL,jurisdiction_id INTEGER NOT NULL,state_code TEXT NOT NULL,
    postal_code TEXT NOT NULL,postal_code_high TEXT NOT NULL,plus4_low TEXT,plus4_high TEXT,effective_from TEXT NOT NULL,effective_to TEXT,created_at TEXT NOT NULL
)");
$pdo->exec("CREATE TABLE tax_address_boundaries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER NOT NULL,jurisdiction_id INTEGER NOT NULL,state_code TEXT NOT NULL,
    address_low TEXT NOT NULL,address_high TEXT NOT NULL,parity TEXT NOT NULL,street_predirectional TEXT,street_name TEXT NOT NULL,
    street_suffix TEXT,street_postdirectional TEXT,secondary_abbreviation TEXT,secondary_low TEXT,secondary_high TEXT,secondary_parity TEXT,
    city_name TEXT NOT NULL,postal_code TEXT NOT NULL,plus4 TEXT,effective_from TEXT NOT NULL,effective_to TEXT,created_at TEXT NOT NULL
)");
$pdo->exec("CREATE TABLE tax_rates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER NOT NULL,jurisdiction_id INTEGER NOT NULL,state_code TEXT NOT NULL,
    rate_millionths INTEGER NOT NULL CHECK(rate_millionths<=1000000),effective_from TEXT NOT NULL,effective_to TEXT,created_at TEXT NOT NULL,
    UNIQUE(version_id,jurisdiction_id,effective_from)
)");
$pdo->exec("CREATE TABLE tax_product_rules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER NOT NULL,jurisdiction_id INTEGER,state_code TEXT NOT NULL,
    product_category TEXT NOT NULL,taxability_state TEXT NOT NULL,reason_code TEXT NOT NULL,effective_from TEXT NOT NULL,effective_to TEXT,created_at TEXT NOT NULL
)");
$pdo->exec("CREATE TABLE tax_shipping_rules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER NOT NULL,jurisdiction_id INTEGER,state_code TEXT NOT NULL,
    shipping_taxability TEXT NOT NULL,reason_code TEXT NOT NULL,effective_from TEXT NOT NULL,effective_to TEXT,created_at TEXT NOT NULL
)");
$pdo->exec("CREATE TABLE tax_update_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,source_key TEXT NOT NULL,version_id INTEGER,run_state TEXT NOT NULL,
    error_code TEXT,fetched_bytes INTEGER NOT NULL DEFAULT 0,staged_row_count INTEGER NOT NULL DEFAULT 0,
    started_at TEXT NOT NULL,finished_at TEXT,created_at TEXT NOT NULL
)");

final class GovernmentTaxUpdateDatabaseHttp implements PaymentHttpTransport
{
    public function __construct(private array $response){}
    public function request(string $method,string $url,array $headers,?string $body):array{return$this->response;}
}

$source=government_tax_sources()['AR'];
$now=new DateTimeImmutable('2026-09-01 12:00:00');
$artifact=[
    'sha256'=>hash('sha256','first'),'official_url'=>$source['data_url'],'parser_version'=>'streamlined-v1.0.0',
    'row_count'=>2,'minimum_row_count'=>1,'effective_from'=>'2026-10-01 00:00:00','effective_to'=>null,
    'expires_at'=>'2027-01-05 00:00:00','rate_millionths'=>[40000,32500],
];
$parser=static fn(array $registered,array $download,DateTimeImmutable $at):array=>[
    'parser_version'=>'streamlined-v1.0.0','row_count'=>2,'minimum_row_count'=>1,
    'effective_from'=>'2026-10-01 00:00:00','effective_to'=>null,'expires_at'=>'2027-01-05 00:00:00',
    'rate_millionths'=>[65000],
    'jurisdictions'=>[['source_jurisdiction_id'=>'45:05','level'=>'state','name'=>'Arkansas','parent_source_jurisdiction_id'=>null]],
    'rates'=>[['source_jurisdiction_id'=>'45:05','rate_millionths'=>65000,'effective_from'=>'2026-10-01 00:00:00','effective_to'=>null]],
    'boundaries'=>[['source_jurisdiction_id'=>'45:05','postal_code'=>'72201','postal_code_high'=>'72201','plus4_low'=>null,'plus4_high'=>null,'effective_from'=>'2026-10-01 00:00:00','effective_to'=>null]],
    'address_boundaries'=>[['source_jurisdiction_id'=>'45:05','address_low'=>'100','address_high'=>'198','parity'=>'E','street_predirectional'=>null,'street_name'=>'MAIN','street_suffix'=>'ST','street_postdirectional'=>null,'secondary_abbreviation'=>null,'secondary_low'=>null,'secondary_high'=>null,'secondary_parity'=>null,'city_name'=>'LITTLE ROCK','postal_code'=>'72201','plus4'=>null,'effective_from'=>'2026-10-01 00:00:00','effective_to'=>null]],
];
$dry=government_tax_run_source_update($pdo,$source,new GovernmentTaxUpdateDatabaseHttp(['status'=>200,'headers'=>[],'body'=>'dry-run']),$parser,$now,true);
government_tax_update_db_check($dry['state']==='validated'&&$dry['version_id']===null,'dry run wrote a source version');
$failedHttp=new GovernmentTaxUpdateDatabaseHttp(['status'=>500,'headers'=>[],'body'=>'SECRET_RESPONSE_BODY']);
try{government_tax_run_source_update($pdo,$source,$failedHttp,$parser,$now,false);government_tax_update_db_check(false,'failed source update was accepted');}catch(GovernmentTaxImportException){}
$failure=$pdo->query("SELECT run_state,error_code FROM tax_update_runs ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
government_tax_update_db_check($failure['run_state']==='failed'&&$failure['error_code']==='tax_source_http_failure','safe failed run was not recorded');
government_tax_update_db_check(!str_contains(json_encode($failure,JSON_THROW_ON_ERROR),'SECRET_RESPONSE_BODY'),'response body was stored in update evidence');

$run=government_tax_run_source_update($pdo,$source,new GovernmentTaxUpdateDatabaseHttp(['status'=>200,'headers'=>[],'body'=>'first']),$parser,$now,false);
$first=(int)$run['version_id'];
government_tax_update_db_check($run['state']==='promoted'&&$first>0,'first updater run was not promoted');
government_tax_update_db_check((int)$pdo->query("SELECT COUNT(*) FROM tax_jurisdictions WHERE version_id={$first}")->fetchColumn()===1,'normalized jurisdiction was not staged');
government_tax_update_db_check((int)$pdo->query("SELECT COUNT(*) FROM tax_rates WHERE version_id={$first}")->fetchColumn()===1,'normalized rate was not staged');
government_tax_update_db_check((int)$pdo->query("SELECT COUNT(*) FROM tax_postal_boundaries WHERE version_id={$first}")->fetchColumn()===1,'normalized boundary was not staged');
government_tax_update_db_check((int)$pdo->query("SELECT COUNT(*) FROM tax_address_boundaries WHERE version_id={$first}")->fetchColumn()===1,'normalized address boundary was not staged');
$repeat=government_tax_run_source_update($pdo,$source,new GovernmentTaxUpdateDatabaseHttp(['status'=>200,'headers'=>[],'body'=>'first']),$parser,$now,false);
government_tax_update_db_check($repeat['state']==='skipped'&&$repeat['version_id']===$first,'unchanged promoted artifact was not safely deduplicated');
government_tax_update_db_check((int)$pdo->query("SELECT COUNT(*) FROM tax_source_versions WHERE source_key='sst-ar'")->fetchColumn()===1,'unchanged artifact created a duplicate version');

$createdSpool=government_tax_create_normalized_spool();$spool=$createdSpool['path'];fclose($createdSpool['handle']);
$spoolRows=[
    ['kind'=>'jurisdiction','source_jurisdiction_id'=>'45:13','level'=>'state','name'=>'Georgia','parent_source_jurisdiction_id'=>null],
    ['kind'=>'rate','source_jurisdiction_id'=>'45:13','rate_millionths'=>40000,'effective_from'=>'2026-10-01 00:00:00','effective_to'=>null],
    ['kind'=>'boundary','source_jurisdiction_id'=>'45:13','postal_code'=>'30303','postal_code_high'=>'30303','plus4_low'=>null,'plus4_high'=>null,'effective_from'=>'2026-10-01 00:00:00','effective_to'=>null],
    ['kind'=>'address_boundary','source_jurisdiction_id'=>'45:13','address_low'=>'1','address_high'=>'99','parity'=>'B','street_predirectional'=>null,'street_name'=>'PEACHTREE','street_suffix'=>'ST','street_postdirectional'=>null,'secondary_abbreviation'=>null,'secondary_low'=>null,'secondary_high'=>null,'secondary_parity'=>null,'city_name'=>'ATLANTA','postal_code'=>'30303','plus4'=>null,'effective_from'=>'2026-10-01 00:00:00','effective_to'=>null],
];
file_put_contents($spool,implode("\n",array_map(static fn(array$row):string=>json_encode($row,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$spoolRows))."\n");
$gaSource=government_tax_sources()['GA'];
$gaArtifact=$artifact;
$gaArtifact['sha256']=hash('sha256','ga-spool');$gaArtifact['official_url']=$gaSource['data_url'];$gaArtifact['normalized_spool_path']=$spool;$gaArtifact['row_count']=3;$gaArtifact['rate_millionths']=[40000];
$gaVersion=government_tax_stage_version($pdo,$gaSource,$gaArtifact,$now);
government_tax_update_db_check((int)$pdo->query("SELECT COUNT(*) FROM tax_rates WHERE version_id={$gaVersion}")->fetchColumn()===1,'spooled normalized rate was not staged');
government_tax_update_db_check((int)$pdo->query("SELECT COUNT(*) FROM tax_address_boundaries WHERE version_id={$gaVersion}")->fetchColumn()===1,'spooled address boundary was not staged');
government_tax_cleanup_artifact($gaArtifact);
government_tax_update_db_check(!is_file($spool),'normalized spool was not cleaned up');
government_tax_update_db_check(government_tax_stage_version($pdo,$source,$artifact,$now)===$first,'artifact SHA/parser deduplication failed');
government_tax_update_db_check((int)$pdo->query("SELECT id FROM tax_source_versions WHERE validation_state='promoted'")->fetchColumn()===$first,'first version was not promoted');

$secondArtifact=$artifact;$secondArtifact['sha256']=hash('sha256','second');$secondArtifact['effective_from']='2027-01-01 00:00:00';$secondArtifact['expires_at']='2027-04-05 00:00:00';
$secondArtifact['jurisdictions']=[['source_jurisdiction_id'=>'45:05','level'=>'state','name'=>'Arkansas','parent_source_jurisdiction_id'=>null]];
$secondArtifact['rates']=[['source_jurisdiction_id'=>'45:05','rate_millionths'=>65000,'effective_from'=>'2027-01-01 00:00:00','effective_to'=>null]];
$secondArtifact['boundaries']=[['source_jurisdiction_id'=>'45:05','postal_code'=>'72201','postal_code_high'=>'72201','plus4_low'=>null,'plus4_high'=>null,'effective_from'=>'2027-01-01 00:00:00','effective_to'=>null]];
$second=government_tax_stage_version($pdo,$source,$secondArtifact,$now);
government_tax_validate_version($pdo,$second);
$pdo->exec("CREATE TRIGGER reject_second_promotion BEFORE UPDATE OF validation_state ON tax_source_versions WHEN NEW.id={$second} AND NEW.validation_state='promoted' BEGIN SELECT RAISE(ABORT,'forced promotion failure'); END");
try{government_tax_promote_version($pdo,$second,$now);government_tax_update_db_check(false,'forced promotion failure was accepted');}catch(PDOException){}
government_tax_update_db_check((int)$pdo->query("SELECT id FROM tax_source_versions WHERE validation_state='promoted'")->fetchColumn()===$first,'failed promotion replaced the prior verified version');
$pdo->exec('DROP TRIGGER reject_second_promotion');
government_tax_promote_version($pdo,$second,$now);
government_tax_update_db_check((int)$pdo->query("SELECT id FROM tax_source_versions WHERE validation_state='promoted'")->fetchColumn()===$second,'validated replacement was not promoted');
government_tax_update_db_check((int)$pdo->query("SELECT COUNT(*) FROM tax_source_versions WHERE validation_state='promoted'")->fetchColumn()===1,'multiple versions are promoted');

$emptySource=government_tax_sources()['NC'];$emptyArtifact=$artifact;$emptyArtifact['sha256']=hash('sha256','empty-normalized');$emptyArtifact['official_url']=$emptySource['data_url'];
$emptyVersion=government_tax_stage_version($pdo,$emptySource,$emptyArtifact,$now);
try{government_tax_validate_version($pdo,$emptyVersion);government_tax_update_db_check(false,'version without normalized rates and boundaries was validated');}
catch(GovernmentTaxImportException$exception){government_tax_update_db_check($exception->safeCode()==='tax_source_normalized_missing','wrong missing-normalized failure');}

$badPostalSource=government_tax_sources()['IA'];$badPostalArtifact=$artifact;$badPostalArtifact['sha256']=hash('sha256','fake-zero-postal');$badPostalArtifact['official_url']=$badPostalSource['data_url'];
$badPostalArtifact['jurisdictions']=[['source_jurisdiction_id'=>'45:19','level'=>'state','name'=>'Iowa','parent_source_jurisdiction_id'=>null]];
$badPostalArtifact['rates']=[['source_jurisdiction_id'=>'45:19','rate_millionths'=>60000,'effective_from'=>'2026-10-01 00:00:00','effective_to'=>null]];
$badPostalArtifact['boundaries']=[['source_jurisdiction_id'=>'45:19','postal_code'=>'00000','postal_code_high'=>'00000','plus4_low'=>null,'plus4_high'=>null,'effective_from'=>'2026-10-01 00:00:00','effective_to'=>null]];
$badPostalVersion=government_tax_stage_version($pdo,$badPostalSource,$badPostalArtifact,$now);
try{government_tax_validate_version($pdo,$badPostalVersion);government_tax_update_db_check(false,'fabricated zero postal boundary was validated');}
catch(GovernmentTaxImportException$exception){government_tax_update_db_check($exception->safeCode()==='tax_boundary_invalid','wrong fabricated-postal failure');}

$ctSource=government_tax_sources()['CT'];$ctArtifact=$artifact;$ctArtifact['sha256']=hash('sha256','ct-flat-rate');$ctArtifact['official_url']=$ctSource['data_url']??$ctSource['landing_url'];$ctArtifact['parser_version']='state-ct-v1.1.0';$ctArtifact['row_count']=1;$ctArtifact['rate_millionths']=[63500];
$ctArtifact['effective_from']='2011-07-01 00:00:00';$ctArtifact['jurisdictions']=[['source_jurisdiction_id'=>'state:CT','level'=>'state','name'=>'CT','parent_source_jurisdiction_id'=>null]];
$ctArtifact['rates']=[['source_jurisdiction_id'=>'state:CT','rate_millionths'=>63500,'effective_from'=>'2011-07-01 00:00:00','effective_to'=>null]];unset($ctArtifact['boundaries']);
$ctArtifact['product_rules']=[['product_category'=>'fine_art','taxability_state'=>'taxable','reason_code'=>'tangible_personal_property','effective_from'=>'2011-07-01 00:00:00','effective_to'=>null]];
$ctArtifact['shipping_rules']=[['shipping_taxability'=>'taxable','reason_code'=>'shipping_connected_to_taxable_sale','effective_from'=>'2011-07-01 00:00:00','effective_to'=>null]];
$ctVersion=government_tax_stage_version($pdo,$ctSource,$ctArtifact,$now);$ctEvidence=government_tax_validate_version($pdo,$ctVersion);
government_tax_update_db_check($ctEvidence['valid']&&((int)$pdo->query("SELECT COUNT(*) FROM tax_postal_boundaries WHERE version_id={$ctVersion}")->fetchColumn())===0,'statewide publication required a fabricated postal boundary');

try{$pdo->exec("INSERT INTO tax_rates (version_id,jurisdiction_id,state_code,rate_millionths,effective_from,created_at) VALUES ({$second},1,'AR',1000001,'2026-10-01','2026-09-01')");government_tax_update_db_check(false,'impossible rate was accepted');}catch(PDOException){}

fwrite(STDOUT,"PASS: government tax staging deduplicates and failed promotion retains the prior verified version.\n");
