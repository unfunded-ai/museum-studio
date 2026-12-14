<?php

declare(strict_types=1);

define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/tax/government_tax_engine.php';

function tax_quote_check(bool $condition,string $message):void
{
    if($condition)return;
    fwrite(STDERR,"Government tax quote failed: {$message}\n");
    exit(1);
}

$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE studio_tax_profiles (studio_id INTEGER PRIMARY KEY,state_code TEXT,country_code TEXT,verification_state TEXT,verified_at TEXT,verified_source TEXT,verified_source_version TEXT)");
$pdo->exec("CREATE TABLE studio_tax_registrations (studio_id INTEGER,state_code TEXT,registration_state TEXT,declared_rate_millionths INTEGER,PRIMARY KEY(studio_id,state_code))");
$pdo->exec("CREATE TABLE tax_source_registry (source_key TEXT PRIMARY KEY,jurisdiction_code TEXT,source_format TEXT,boundary_method TEXT,support_state TEXT)");
$pdo->exec("CREATE TABLE tax_source_versions (id INTEGER PRIMARY KEY,source_key TEXT,effective_from TEXT,effective_to TEXT,expires_at TEXT,validation_state TEXT,artifact_sha256 TEXT,parser_version TEXT)");
$pdo->exec("CREATE TABLE tax_jurisdictions (id INTEGER PRIMARY KEY,version_id INTEGER,state_code TEXT,jurisdiction_level TEXT,source_jurisdiction_id TEXT,jurisdiction_name TEXT)");
$pdo->exec("CREATE TABLE tax_postal_boundaries (version_id INTEGER,jurisdiction_id INTEGER,state_code TEXT,postal_code TEXT,postal_code_high TEXT,plus4_low TEXT,plus4_high TEXT,effective_from TEXT,effective_to TEXT)");
$pdo->exec("CREATE TABLE tax_address_boundaries (version_id INTEGER,jurisdiction_id INTEGER,state_code TEXT,address_low TEXT,address_high TEXT,parity TEXT,street_predirectional TEXT,street_name TEXT,street_suffix TEXT,street_postdirectional TEXT,secondary_abbreviation TEXT,secondary_low TEXT,secondary_high TEXT,secondary_parity TEXT,city_name TEXT,postal_code TEXT,plus4 TEXT,effective_from TEXT,effective_to TEXT)");
$pdo->exec("CREATE TABLE tax_rates (version_id INTEGER,jurisdiction_id INTEGER,state_code TEXT,rate_millionths INTEGER,effective_from TEXT,effective_to TEXT)");
$pdo->exec("CREATE TABLE tax_product_rules (id INTEGER PRIMARY KEY,version_id INTEGER,jurisdiction_id INTEGER,state_code TEXT,product_category TEXT,taxability_state TEXT,reason_code TEXT,effective_from TEXT,effective_to TEXT)");
$pdo->exec("CREATE TABLE tax_shipping_rules (id INTEGER PRIMARY KEY,version_id INTEGER,jurisdiction_id INTEGER,state_code TEXT,shipping_taxability TEXT,reason_code TEXT,effective_from TEXT,effective_to TEXT)");
$pdo->exec("INSERT INTO studio_tax_profiles VALUES (8,'CA','US','verified','2026-09-01 00:00:00','official','v1')");
$pdo->exec("INSERT INTO studio_tax_registrations VALUES (8,'CA','confirmed',NULL)");
$pdo->exec("INSERT INTO tax_source_registry VALUES ('official-ca','CA','publication','state_rule','supported')");
$pdo->exec("INSERT INTO tax_source_versions VALUES (41,'official-ca','2026-01-01 00:00:00',NULL,'2026-12-31 23:59:59','promoted','aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','ca-v1')");
$pdo->exec("INSERT INTO tax_jurisdictions VALUES (91,41,'CA','state','state:CA','California')");
$pdo->exec("INSERT INTO tax_rates VALUES (41,91,'CA',72500,'2026-01-01 00:00:00',NULL)");
$pdo->exec("INSERT INTO tax_product_rules VALUES (1,41,NULL,'CA','fine_art','taxable','tangible_personal_property','2026-01-01 00:00:00',NULL)");
$pdo->exec("INSERT INTO tax_shipping_rules VALUES (1,41,NULL,'CA','exempt','separately_stated_shipping','2026-01-01 00:00:00',NULL)");

$now=new DateTimeImmutable('2026-09-02 12:00:00',new DateTimeZone('UTC'));
$ca=['address_line1'=>'100 Main Street','city'=>'Los Angeles','state_code'=>'CA','postal_code'=>'90012','country_code'=>'US'];
$quote=government_tax_quote($pdo,8,$ca,267000,12500,true,$now);
tax_quote_check($quote['artwork_tax_minor']===19358&&$quote['shipping_tax_minor']===0&&$quote['tax_minor']===19358,'tax was not rounded once per taxable line from the promoted official rate');
tax_quote_check($quote['amount_minor']===298858&&$quote['tax_rate_millionths']===72500,'the frozen total or combined rate is wrong');
tax_quote_check($quote['tax_reason_code']==='registered_destination_taxed'&&$quote['tax_source_version_ids']===[41],'the decision did not preserve its official source version');
tax_quote_check(preg_match('/^[a-f0-9]{64}$/',$quote['tax_snapshot_sha256'])===1&&hash('sha256',$quote['tax_snapshot_json'])===$quote['tax_snapshot_sha256'],'the canonical snapshot hash does not authenticate the exact JSON');

$ny=government_tax_quote($pdo,8,array_replace($ca,['state_code'=>'NY','postal_code'=>'10001']),267000,12500,true,$now);
tax_quote_check($ny['tax_minor']===0&&$ny['tax_reason_code']==='destination_not_registered','an unregistered destination state must be an explicit zero-tax decision');
$gb=government_tax_quote($pdo,8,array_replace($ca,['state_code'=>'','postal_code'=>'SW1A 1AA','country_code'=>'GB']),267000,12500,true,$now);
tax_quote_check($gb['tax_minor']===0&&$gb['tax_reason_code']==='international_destination','an international destination must be an explicit zero-tax decision');
$off=government_tax_quote($pdo,8,$ca,267000,12500,false,$now);
tax_quote_check($off['tax_minor']===0&&$off['tax_reason_code']==='collection_disabled','turning tax collection off must be explicit in the snapshot');

$publicationCanaries=[
    'CT'=>['rate'=>63500,'shipping'=>'taxable','tax'=>699],
    'DC'=>['rate'=>60000,'shipping'=>'exempt','tax'=>600],
    'ME'=>['rate'=>55000,'shipping'=>'exempt','tax'=>550],
    'MD'=>['rate'=>60000,'shipping'=>'exempt','tax'=>600],
    'MA'=>['rate'=>62500,'shipping'=>'exempt','tax'=>625],
];
$versionId=50;$jurisdictionId=100;$ruleId=10;
foreach($publicationCanaries as$state=>$canary){
    $pdo->prepare("INSERT INTO studio_tax_registrations VALUES (8,:state,'confirmed',NULL)")->execute(['state'=>$state]);
    $sourceKey='official-'.strtolower($state);$boundary=$state==='DC'?'district_rule':'state_rule';
    $pdo->prepare("INSERT INTO tax_source_registry VALUES (:source,:state,'publication',:boundary,'supported')")->execute(['source'=>$sourceKey,'state'=>$state,'boundary'=>$boundary]);
    $pdo->prepare("INSERT INTO tax_source_versions VALUES (:id,:source,'2000-01-01 00:00:00',NULL,'2026-12-31 23:59:59','promoted',:sha,:parser)")->execute(['id'=>$versionId,'source'=>$sourceKey,'sha'=>str_repeat(strtolower(substr($state,0,1)),64),'parser'=>'state-'.strtolower($state).'-v1.2.0']);
    $pdo->prepare("INSERT INTO tax_jurisdictions VALUES (:id,:version,:state,'state',:source_id,:name)")->execute(['id'=>$jurisdictionId,'version'=>$versionId,'state'=>$state,'source_id'=>'state:'.$state,'name'=>$state]);
    $pdo->prepare("INSERT INTO tax_rates VALUES (:version,:jurisdiction,:state,:rate,'2000-01-01 00:00:00',NULL)")->execute(['version'=>$versionId,'jurisdiction'=>$jurisdictionId,'state'=>$state,'rate'=>$canary['rate']]);
    $pdo->prepare("INSERT INTO tax_product_rules VALUES (:id,:version,NULL,:state,'fine_art','taxable','tangible_personal_property','2000-01-01 00:00:00',NULL)")->execute(['id'=>$ruleId++,'version'=>$versionId,'state'=>$state]);
    $pdo->prepare("INSERT INTO tax_shipping_rules VALUES (:id,:version,NULL,:state,:shipping,'verified_shipping_rule','2000-01-01 00:00:00',NULL)")->execute(['id'=>$ruleId++,'version'=>$versionId,'state'=>$state,'shipping'=>$canary['shipping']]);
    $quote=government_tax_quote($pdo,8,['address_line1'=>'100 Main Street','city'=>'Capital','state_code'=>$state,'postal_code'=>'20001','country_code'=>'US'],10000,1000,true,$now);
    tax_quote_check($quote['tax_minor']===$canary['tax']&&$quote['tax_rate_millionths']===$canary['rate'],"{$state} publication checkout canary failed");
    $versionId++;$jurisdictionId++;
}

$pdo->exec("INSERT INTO tax_jurisdictions VALUES (210,41,'CA','city','city:exact','Exact city')");
$pdo->exec("INSERT INTO tax_jurisdictions VALUES (211,41,'CA','special','special:zip','ZIP fallback')");
$pdo->exec("INSERT INTO tax_address_boundaries VALUES (41,210,'CA','100','198','E',NULL,'MAIN','ST',NULL,NULL,NULL,NULL,NULL,'LOS ANGELES','90012',NULL,'2026-01-01 00:00:00',NULL)");
$pdo->exec("INSERT INTO tax_postal_boundaries VALUES (41,211,'CA','90012','90012',NULL,NULL,'2026-01-01 00:00:00',NULL)");
$exact=government_tax_destination_jurisdiction_ids($pdo,41,$ca,'official_address','2026-09-02 12:00:00');
tax_quote_check($exact===[210],'an exact official street boundary did not take precedence over the ZIP fallback');
$unresolved=government_tax_destination_jurisdiction_ids($pdo,41,array_replace($ca,['address_line1'=>'121 Other Street']),'official_address','2026-09-02 12:00:00');
tax_quote_check($unresolved===[],'an exact-address jurisdiction incorrectly fell back to a ZIP-only tax');
$fallback=government_tax_destination_jurisdiction_ids($pdo,41,array_replace($ca,['address_line1'=>'121 Other Street']),'sst_zip_plus4','2026-09-02 12:00:00');
tax_quote_check($fallback===[211],'the official SST ZIP fallback was not used when its street boundary did not match');

$pdo->exec("INSERT INTO tax_jurisdictions VALUES (221,41,'CA','city','city:elm-generic','Elm generic')");
$pdo->exec("INSERT INTO tax_jurisdictions VALUES (222,41,'CA','city','city:elm-unit','Elm unit')");
$pdo->exec("INSERT INTO tax_jurisdictions VALUES (223,41,'CA','city','city:oak','Oak')");
$pdo->exec("INSERT INTO tax_jurisdictions VALUES (224,41,'CA','city','city:pine','Pine')");
$pdo->exec("INSERT INTO tax_address_boundaries VALUES (41,221,'CA','100','198','E',NULL,'ELM','ST',NULL,NULL,NULL,NULL,NULL,'LOS ANGELES','90012',NULL,'2026-01-01 00:00:00',NULL)");
$pdo->exec("INSERT INTO tax_address_boundaries VALUES (41,222,'CA','100','198','E',NULL,'ELM','ST',NULL,'#','4','4',NULL,'LOS ANGELES','90012',NULL,'2026-01-01 00:00:00',NULL)");
$pdo->exec("INSERT INTO tax_address_boundaries VALUES (41,223,'CA','121','125','O',NULL,'OAK','AVE',NULL,NULL,NULL,NULL,NULL,'LOS ANGELES','90012',NULL,'2026-01-01 00:00:00',NULL)");
$pdo->exec("INSERT INTO tax_address_boundaries VALUES (41,224,'CA','1','99','B',NULL,'PINE','RD',NULL,'APT','1','99','E','LOS ANGELES','90012',NULL,'2026-01-01 00:00:00',NULL)");

$hashUnit=government_tax_destination_jurisdiction_ids($pdo,41,array_replace($ca,['address_line1'=>'100 Elm Street #4']),'official_address','2026-09-02 12:00:00');
tax_quote_check($hashUnit===[222],'an attached #4 unit was not parsed and matched to its official unit boundary');
$noUnit=government_tax_destination_jurisdiction_ids($pdo,41,array_replace($ca,['address_line1'=>'100 Elm Street']),'official_address','2026-09-02 12:00:00');
tax_quote_check($noUnit===[221],'a street address without a unit did not resolve to its generic official boundary');
$fraction=government_tax_destination_jurisdiction_ids($pdo,41,array_replace($ca,['address_line1'=>'121 1/2 Oak Avenue']),'official_address','2026-09-02 12:00:00');
tax_quote_check($fraction===[223],'a fractional house number computed odd/even parity from the wrong digits');
$hyphen=government_tax_destination_jurisdiction_ids($pdo,41,array_replace($ca,['address_line1'=>'121-2 Oak Avenue']),'official_address','2026-09-02 12:00:00');
tax_quote_check($hyphen===[223],'a hyphenated house number computed odd/even parity from the wrong digits');
$oddUnit=government_tax_destination_jurisdiction_ids($pdo,41,array_replace($ca,['address_line1'=>'5 Pine Road Apt 3']),'official_address','2026-09-02 12:00:00');
tax_quote_check($oddUnit===[],'an official even-only unit parity was not enforced against an odd unit number');
$evenUnit=government_tax_destination_jurisdiction_ids($pdo,41,array_replace($ca,['address_line1'=>'5 Pine Road Apt 4']),'official_address','2026-09-02 12:00:00');
tax_quote_check($evenUnit===[224],'an official even unit inside its published range did not match');

$pdo->exec("INSERT INTO studio_tax_profiles VALUES (9,'OR','US','verified','2026-09-01 00:00:00','official','v1')");
$pdo->exec("INSERT INTO studio_tax_registrations VALUES (9,'OR','confirmed',NULL)");
$pdo->exec("INSERT INTO tax_source_registry VALUES ('zero-or','OR','official_policy','none','supported')");
$pdo->exec("INSERT INTO tax_source_versions VALUES (42,'zero-or','2026-01-01 00:00:00',NULL,'2026-12-31 23:59:59','promoted','bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb','no-general-sales-tax-v1.0.0')");
$pdo->exec("INSERT INTO tax_jurisdictions VALUES (92,42,'OR','state','OR','Oregon')");
$pdo->exec("INSERT INTO tax_rates VALUES (42,92,'OR',0,'2026-01-01 00:00:00',NULL)");
$pdo->exec("INSERT INTO tax_product_rules VALUES (2,42,NULL,'OR','fine_art','exempt','no_general_sales_tax','2026-01-01 00:00:00',NULL)");
$pdo->exec("INSERT INTO tax_shipping_rules VALUES (2,42,NULL,'OR','exempt','no_general_sales_tax','2026-01-01 00:00:00',NULL)");
$or=['address_line1'=>'400 High Street SE','city'=>'Salem','state_code'=>'OR','postal_code'=>'97301','country_code'=>'US'];
$zeroState=government_tax_quote($pdo,9,$or,267000,12500,true,$now);
tax_quote_check($zeroState['tax_minor']===0&&$zeroState['tax_rate_millionths']===0,'a no-general-sales-tax state did not produce a zero-rate decision');
tax_quote_check($zeroState['amount_minor']===279500,'a no-general-sales-tax checkout total was not the artwork plus shipping alone');
tax_quote_check($zeroState['tax_reason_code']==='registered_destination_taxed'&&$zeroState['tax_source_version_ids']===[42],'a no-general-sales-tax decision did not freeze its official policy source');

$pdo->exec("INSERT INTO studio_tax_profiles VALUES (10,'TX','US','verified','2026-09-01 00:00:00','official','v1')");
$pdo->exec("INSERT INTO studio_tax_registrations VALUES (10,'TX','confirmed',82500)");
$tx=['address_line1'=>'701 Brazos Street','city'=>'Austin','state_code'=>'TX','postal_code'=>'78701','country_code'=>'US'];
$unregistered=government_tax_quote($pdo,10,array_replace($tx,['state_code'=>'CO','postal_code'=>'80202','city'=>'Denver']),267000,12500,true,$now);
tax_quote_check($unregistered['tax_minor']===0&&$unregistered['tax_reason_code']==='destination_not_registered','a studio with a declared rate still owes nothing outside its registered state');

$declared=government_tax_quote($pdo,10,$tx,267000,12500,true,$now);
tax_quote_check($declared['tax_rate_millionths']===82500&&$declared['tax_reason_code']==='registered_destination_declared_rate','a registered state without official data did not use the studio declared rate');
tax_quote_check($declared['artwork_tax_minor']===22028&&$declared['shipping_tax_minor']===0,'a declared rate was not applied to the artwork alone');
tax_quote_check($declared['amount_minor']===301528&&$declared['tax_source_version_ids']===[],'a declared-rate decision must freeze its total and claim no official source version');
tax_quote_check(str_contains((string)$declared['tax_rule_version'],'studio-declared-rate-v1'),'a declared-rate decision did not record the studio as the source of the rate');
tax_quote_check(hash('sha256',$declared['tax_snapshot_json'])===$declared['tax_snapshot_sha256'],'a declared-rate receipt hash does not authenticate its exact JSON');

$pdo->exec("UPDATE studio_tax_registrations SET declared_rate_millionths=250000 WHERE studio_id=10");
$refused=false;
try{government_tax_quote($pdo,10,$tx,267000,12500,true,$now);}
catch(GovernmentTaxQuoteException $fault){$refused=$fault->reasonCode()==='declared_tax_rate_invalid';}
tax_quote_check($refused,'an impossible 25 per cent declared rate was not refused');
$pdo->exec("UPDATE studio_tax_registrations SET declared_rate_millionths=NULL WHERE studio_id=10");
$needed=false;
try{government_tax_quote($pdo,10,$tx,267000,12500,true,$now);}
catch(GovernmentTaxQuoteException $fault){$needed=$fault->reasonCode()==='government_tax_data_needed';}
tax_quote_check($needed,'a registered state with neither official data nor a declared rate must still fail closed');

$pdo->exec("UPDATE tax_source_versions SET expires_at='2026-09-02 11:59:59'");
$blocked=false;try{government_tax_quote($pdo,8,$ca,267000,12500,true,$now);}catch(GovernmentTaxQuoteException $fault){$blocked=$fault->reasonCode()==='government_tax_data_stale';}
tax_quote_check($blocked,'a registered-state checkout did not fail closed when its official source expired');

fwrite(STDOUT,"PASS: canonical tax quotes distinguish international and unregistered zero tax, calculate registered-state tax, and freeze official source evidence.\n");
