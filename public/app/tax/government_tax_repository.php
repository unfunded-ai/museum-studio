<?php

declare(strict_types=1);

defined('STUDIO_OPS')||exit;

function government_tax_sync_source_registry(PDO $pdo,array $source,DateTimeImmutable $now):void
{
    $values=[
        'source_key'=>(string)$source['source_key'],'jurisdiction_code'=>(string)$source['jurisdiction_code'],
        'source_owner'=>(string)$source['source_owner'],'landing_url'=>(string)$source['landing_url'],
        'data_url'=>$source['data_url']??null,'format'=>(string)$source['format'],'importer_id'=>(string)$source['importer_id'],
        'boundary_method'=>(string)$source['boundary_method'],'cadence_hours'=>(int)$source['cadence_hours'],
        'freshness_limit_hours'=>(int)$source['freshness_limit_hours'],'support_state'=>(string)$source['support_state'],
        'updated_at'=>$now->format('Y-m-d H:i:s'),
    ];
    $update=$pdo->prepare('UPDATE tax_source_registry SET jurisdiction_code=:jurisdiction_code,source_owner=:source_owner,official_landing_url=:landing_url,official_data_url=:data_url,source_format=:format,importer_id=:importer_id,boundary_method=:boundary_method,cadence_hours=:cadence_hours,freshness_limit_hours=:freshness_limit_hours,support_state=:support_state,updated_at=:updated_at WHERE source_key=:source_key');
    $update->execute($values);
    if($update->rowCount()!==0)return;
    $insert=$pdo->prepare('INSERT INTO tax_source_registry (source_key,jurisdiction_code,source_owner,official_landing_url,official_data_url,source_format,importer_id,boundary_method,cadence_hours,freshness_limit_hours,support_state,created_at,updated_at) VALUES (:source_key,:jurisdiction_code,:source_owner,:landing_url,:data_url,:format,:importer_id,:boundary_method,:cadence_hours,:freshness_limit_hours,:support_state,:updated_at,:updated_at)');
    try{$insert->execute($values);}catch(PDOException $exception){
        $existing=$pdo->prepare('SELECT source_key FROM tax_source_registry WHERE source_key=:source_key');$existing->execute(['source_key'=>$values['source_key']]);
        if($existing->fetchColumn()===false)throw$exception;
    }
}

function government_tax_start_update_run(PDO $pdo,array $source,DateTimeImmutable $now):int
{
    government_tax_sync_source_registry($pdo,$source,$now);
    $statement=$pdo->prepare("INSERT INTO tax_update_runs (source_key,version_id,run_state,error_code,fetched_bytes,staged_row_count,started_at,finished_at,created_at) VALUES (:source_key,NULL,'started',NULL,0,0,:started_at,NULL,:created_at)");
    $timestamp=$now->format('Y-m-d H:i:s');
    $statement->execute(['source_key'=>$source['source_key'],'started_at'=>$timestamp,'created_at'=>$timestamp]);
    return(int)$pdo->lastInsertId();
}

/** @return array{validation_state:string,expires_at:string}|null */
function government_tax_version_status(PDO $pdo,int $versionId):?array
{
    $statement=$pdo->prepare('SELECT validation_state,expires_at FROM tax_source_versions WHERE id=:id');$statement->execute(['id'=>$versionId]);$row=$statement->fetch(PDO::FETCH_ASSOC);
    return is_array($row)?['validation_state'=>(string)$row['validation_state'],'expires_at'=>(string)$row['expires_at']]:null;
}

function government_tax_finish_update_run(PDO $pdo,int $runId,string $state,DateTimeImmutable $now,?int $versionId=null,?string $errorCode=null,int $bytes=0,int $rows=0):void
{
    if(!in_array($state,['downloaded','validated','promoted','failed','skipped'],true))throw new InvalidArgumentException('Unsupported government tax update state.');
    if($errorCode!==null&&preg_match('/^[a-z0-9_]{3,120}$/',$errorCode)!==1)$errorCode='tax_update_failure';
    $statement=$pdo->prepare('UPDATE tax_update_runs SET version_id=:version_id,run_state=:state,error_code=:error_code,fetched_bytes=:bytes,staged_row_count=:rows,finished_at=:finished_at WHERE id=:id');
    $statement->execute(['version_id'=>$versionId,'state'=>$state,'error_code'=>$errorCode,'bytes'=>max(0,$bytes),'rows'=>max(0,$rows),'finished_at'=>$now->format('Y-m-d H:i:s'),'id'=>$runId]);
}

/** @return array{valid:bool,evidence_sha256:string,row_count:int} */
function government_tax_validate_version(PDO $pdo,int $versionId):array
{
    $statement=$pdo->prepare('SELECT v.id,v.source_key,v.artifact_sha256,v.official_url,v.effective_from,v.effective_to,v.expires_at,v.parser_version,v.row_count,v.validation_state,r.source_format FROM tax_source_versions v JOIN tax_source_registry r ON r.source_key=v.source_key WHERE v.id=:id');
    $statement->execute(['id'=>$versionId]);
    $version=$statement->fetch(PDO::FETCH_ASSOC);
    if(!is_array($version))throw new GovernmentTaxImportException('tax_source_version_missing');
    if(!in_array((string)$version['validation_state'],['staged','valid'],true))throw new GovernmentTaxImportException('tax_source_version_state_invalid');
    if((int)$version['row_count']<1)throw new GovernmentTaxImportException('tax_source_row_count_invalid');
    if(!preg_match('/^[a-f0-9]{64}$/',(string)$version['artifact_sha256']))throw new GovernmentTaxImportException('tax_source_hash_invalid');
    $invalidRate=$pdo->prepare('SELECT COUNT(*) FROM tax_rates WHERE version_id=:id AND rate_millionths>1000000');
    $invalidRate->execute(['id'=>$versionId]);
    if((int)$invalidRate->fetchColumn()!==0)throw new GovernmentTaxImportException('tax_source_rate_invalid');
    $counts=[];
    foreach(['tax_jurisdictions','tax_rates','tax_postal_boundaries','tax_address_boundaries','tax_product_rules','tax_shipping_rules']as$table){$count=$pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE version_id=:id");$count->execute(['id'=>$versionId]);$counts[$table]=(int)$count->fetchColumn();}
    $format=(string)$version['source_format'];
    if($counts['tax_jurisdictions']<1||$counts['tax_rates']<1||($format==='sst_rate_boundary_files'&&$counts['tax_postal_boundaries']<1))throw new GovernmentTaxImportException('tax_source_normalized_missing');
    $ruleParser=str_starts_with((string)$version['parser_version'],'streamlined-v1.2.')||str_starts_with((string)$version['parser_version'],'state-')||str_starts_with((string)$version['parser_version'],'no-general-sales-tax-');
    if($ruleParser&&($counts['tax_product_rules']<1||$counts['tax_shipping_rules']<1))throw new GovernmentTaxImportException('tax_source_normalized_missing');
    if($format==='sst_rate_boundary_files'){$invalidPostal=$pdo->prepare("SELECT COUNT(*) FROM tax_postal_boundaries WHERE version_id=:id AND (postal_code='00000' OR postal_code_high='00000')");$invalidPostal->execute(['id'=>$versionId]);if((int)$invalidPostal->fetchColumn()!==0)throw new GovernmentTaxImportException('tax_boundary_invalid');}
    $evidence=[
        'artifact_sha256'=>(string)$version['artifact_sha256'],
        'effective_from'=>(string)$version['effective_from'],
        'effective_to'=>$version['effective_to']===null?null:(string)$version['effective_to'],
        'expires_at'=>(string)$version['expires_at'],
        'official_url'=>(string)$version['official_url'],
        'parser_version'=>(string)$version['parser_version'],
        'row_count'=>(int)$version['row_count'],
        'source_key'=>(string)$version['source_key'],
    ];
    $evidenceSha=hash('sha256',json_encode($evidence,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    $update=$pdo->prepare("UPDATE tax_source_versions SET validation_state='valid',validation_evidence_sha256=:evidence WHERE id=:id AND validation_state IN ('staged','valid')");
    $update->execute(['evidence'=>$evidenceSha,'id'=>$versionId]);
    return['valid'=>true,'evidence_sha256'=>$evidenceSha,'row_count'=>(int)$version['row_count']];
}

function government_tax_stage_version(PDO $pdo,array $source,array $artifact,DateTimeImmutable $now):int
{
    $validation=government_tax_validate_artifact_metadata($source,$artifact,$now);
    $ownsTransaction=!$pdo->inTransaction();
    if($ownsTransaction)$pdo->beginTransaction();
    try{
        government_tax_sync_source_registry($pdo,$source,$now);
        $existing=$pdo->prepare('SELECT id FROM tax_source_versions WHERE source_key=:source_key AND artifact_sha256=:sha AND parser_version=:parser');
        $existing->execute(['source_key'=>$source['source_key'],'sha'=>$artifact['sha256'],'parser'=>$artifact['parser_version']]);
        $existingId=$existing->fetchColumn();
        if($existingId!==false){if($ownsTransaction)$pdo->commit();return(int)$existingId;}
        $insert=$pdo->prepare("INSERT INTO tax_source_versions (source_key,artifact_sha256,official_url,fetched_at,effective_from,effective_to,expires_at,parser_version,row_count,validation_state,validation_evidence_sha256,created_at) VALUES (:source_key,:sha,:url,:fetched_at,:effective_from,:effective_to,:expires_at,:parser,:row_count,'staged',:evidence,:created_at)");
        $insert->execute([
            'source_key'=>$source['source_key'],'sha'=>$artifact['sha256'],'url'=>$artifact['official_url'],
            'fetched_at'=>$now->format('Y-m-d H:i:s'),'effective_from'=>$artifact['effective_from'],
            'effective_to'=>$artifact['effective_to']??null,'expires_at'=>$artifact['expires_at'],
            'parser'=>$artifact['parser_version'],'row_count'=>(int)$artifact['row_count'],
            'evidence'=>$validation['evidence_sha256'],'created_at'=>$now->format('Y-m-d H:i:s'),
        ]);
        $id=(int)$pdo->lastInsertId();
        government_tax_stage_normalized_rows($pdo,$id,$source,$artifact,$now);
        if($ownsTransaction)$pdo->commit();
        return$id;
    }catch(Throwable $exception){if($ownsTransaction&&$pdo->inTransaction())$pdo->rollBack();throw$exception;}
}

function government_tax_stage_normalized_rows(PDO $pdo,int $versionId,array $source,array $artifact,DateTimeImmutable $now):void
{
    $state=strtoupper((string)($source['jurisdiction_code']??''));$timestamp=$now->format('Y-m-d H:i:s');$ids=[];
    $insertJurisdiction=$pdo->prepare('INSERT INTO tax_jurisdictions (version_id,state_code,jurisdiction_level,source_jurisdiction_id,parent_source_jurisdiction_id,jurisdiction_name,created_at) VALUES (:version_id,:state_code,:level,:source_id,:parent_id,:name,:created_at)');
    $insertRate=$pdo->prepare('INSERT INTO tax_rates (version_id,jurisdiction_id,state_code,rate_millionths,effective_from,effective_to,created_at) VALUES (:version_id,:jurisdiction_id,:state_code,:rate,:effective_from,:effective_to,:created_at)');
    $insertBoundary=$pdo->prepare('INSERT INTO tax_postal_boundaries (version_id,jurisdiction_id,state_code,postal_code,postal_code_high,plus4_low,plus4_high,effective_from,effective_to,created_at) VALUES (:version_id,:jurisdiction_id,:state_code,:postal_code,:postal_code_high,:plus4_low,:plus4_high,:effective_from,:effective_to,:created_at)');
    $insertAddress=$pdo->prepare('INSERT INTO tax_address_boundaries (version_id,jurisdiction_id,state_code,address_low,address_high,parity,street_predirectional,street_name,street_suffix,street_postdirectional,secondary_abbreviation,secondary_low,secondary_high,secondary_parity,city_name,postal_code,plus4,effective_from,effective_to,created_at) VALUES (:version_id,:jurisdiction_id,:state_code,:address_low,:address_high,:parity,:street_predirectional,:street_name,:street_suffix,:street_postdirectional,:secondary_abbreviation,:secondary_low,:secondary_high,:secondary_parity,:city_name,:postal_code,:plus4,:effective_from,:effective_to,:created_at)');
    $insertProductRule=$pdo->prepare('INSERT INTO tax_product_rules (version_id,jurisdiction_id,state_code,product_category,taxability_state,reason_code,effective_from,effective_to,created_at) VALUES (:version_id,NULL,:state_code,:category,:taxability,:reason,:effective_from,:effective_to,:created_at)');
    $insertShippingRule=$pdo->prepare('INSERT INTO tax_shipping_rules (version_id,jurisdiction_id,state_code,shipping_taxability,reason_code,effective_from,effective_to,created_at) VALUES (:version_id,NULL,:state_code,:taxability,:reason,:effective_from,:effective_to,:created_at)');
    foreach(government_tax_normalized_rows($artifact)as$row){
        $kind=(string)($row['kind']??'');$sourceId=(string)($row['source_jurisdiction_id']??'');
        if($kind==='product_rule'){
            $category=(string)($row['product_category']??'');$taxability=(string)($row['taxability_state']??'');$reason=(string)($row['reason_code']??'');
            if($category!=='fine_art'||!in_array($taxability,['taxable','exempt','unsupported'],true)||preg_match('/^[a-z0-9_]{3,120}$/',$reason)!==1)throw new GovernmentTaxImportException('tax_source_normalized_invalid');
            $insertProductRule->execute(['version_id'=>$versionId,'state_code'=>$state,'category'=>$category,'taxability'=>$taxability,'reason'=>$reason,'effective_from'=>$row['effective_from'],'effective_to'=>$row['effective_to']??null,'created_at'=>$timestamp]);continue;
        }
        if($kind==='shipping_rule'){
            $taxability=(string)($row['shipping_taxability']??'');$reason=(string)($row['reason_code']??'');
            if(!in_array($taxability,['taxable','exempt','conditional','unsupported'],true)||preg_match('/^[a-z0-9_]{3,120}$/',$reason)!==1)throw new GovernmentTaxImportException('tax_source_normalized_invalid');
            $insertShippingRule->execute(['version_id'=>$versionId,'state_code'=>$state,'taxability'=>$taxability,'reason'=>$reason,'effective_from'=>$row['effective_from'],'effective_to'=>$row['effective_to']??null,'created_at'=>$timestamp]);continue;
        }
        if($kind==='jurisdiction'){
            if(!in_array((string)($row['level']??''),['state','county','city','special'],true)||trim($sourceId)==='')throw new GovernmentTaxImportException('tax_source_jurisdiction_invalid');
            $insertJurisdiction->execute(['version_id'=>$versionId,'state_code'=>$state,'level'=>$row['level'],'source_id'=>$sourceId,'parent_id'=>$row['parent_source_jurisdiction_id']??null,'name'=>(string)($row['name']??$sourceId),'created_at'=>$timestamp]);
            $ids[$sourceId]=(int)$pdo->lastInsertId();continue;
        }
        if($kind==='rate'){
            if(!isset($ids[$sourceId])||!is_int($row['rate_millionths']??null)||$row['rate_millionths']<0||$row['rate_millionths']>1000000)throw new GovernmentTaxImportException('tax_source_rate_invalid');
            $insertRate->execute(['version_id'=>$versionId,'jurisdiction_id'=>$ids[$sourceId],'state_code'=>$state,'rate'=>$row['rate_millionths'],'effective_from'=>$row['effective_from'],'effective_to'=>$row['effective_to']??null,'created_at'=>$timestamp]);continue;
        }
        if($kind==='address_boundary'&&isset($ids[$sourceId])){
            $low=(string)($row['address_low']??'');$high=(string)($row['address_high']??'');$parity=(string)($row['parity']??'');$postal=(string)($row['postal_code']??'');$plus4=$row['plus4']??null;
            $lowValid=strlen($low)>=1&&strlen($low)<=10&&preg_match('/^[0-9A-Z# \/-]+$/i',$low)===1&&preg_match('/\d/',$low)===1;$highValid=strlen($high)>=1&&strlen($high)<=10&&preg_match('/^[0-9A-Z# \/-]+$/i',$high)===1&&preg_match('/\d/',$high)===1;
            if(!$lowValid||!$highValid||strnatcasecmp($low,$high)>0||!in_array($parity,['O','E','B'],true)||trim((string)($row['street_name']??''))===''||preg_match('/^\d{5}$/',$postal)!==1||($plus4!==null&&preg_match('/^\d{4}$/',(string)$plus4)!==1))throw new GovernmentTaxImportException('tax_boundary_invalid');
            $insertAddress->execute(['version_id'=>$versionId,'jurisdiction_id'=>$ids[$sourceId],'state_code'=>$state,'address_low'=>$low,'address_high'=>$high,'parity'=>$parity,'street_predirectional'=>$row['street_predirectional']??null,'street_name'=>$row['street_name'],'street_suffix'=>$row['street_suffix']??null,'street_postdirectional'=>$row['street_postdirectional']??null,'secondary_abbreviation'=>$row['secondary_abbreviation']??null,'secondary_low'=>$row['secondary_low']??null,'secondary_high'=>$row['secondary_high']??null,'secondary_parity'=>$row['secondary_parity']??null,'city_name'=>(string)($row['city_name']??''),'postal_code'=>$postal,'plus4'=>$plus4,'effective_from'=>$row['effective_from'],'effective_to'=>$row['effective_to']??null,'created_at'=>$timestamp]);continue;
        }
        if($kind!=='boundary'||!isset($ids[$sourceId]))throw new GovernmentTaxImportException('tax_boundary_invalid');
        $low=(string)($row['postal_code']??'');$high=(string)($row['postal_code_high']??$low);$plus4Low=$row['plus4_low']??null;$plus4High=$row['plus4_high']??null;
        if(preg_match('/^\d{5}$/',$low)!==1||preg_match('/^\d{5}$/',$high)!==1||$low>$high||($plus4Low!==null&&preg_match('/^\d{4}$/',(string)$plus4Low)!==1)||($plus4High!==null&&preg_match('/^\d{4}$/',(string)$plus4High)!==1))throw new GovernmentTaxImportException('tax_boundary_invalid');
        $insertBoundary->execute(['version_id'=>$versionId,'jurisdiction_id'=>$ids[$sourceId],'state_code'=>$state,'postal_code'=>$low,'postal_code_high'=>$high,'plus4_low'=>$plus4Low,'plus4_high'=>$plus4High,'effective_from'=>$row['effective_from'],'effective_to'=>$row['effective_to']??null,'created_at'=>$timestamp]);
    }
}

/** @return Generator<int,array<string,mixed>> */
function government_tax_normalized_rows(array $artifact):Generator
{
    $hasArrays=isset($artifact['jurisdictions'])||isset($artifact['rates'])||isset($artifact['boundaries'])||isset($artifact['address_boundaries'])||isset($artifact['product_rules'])||isset($artifact['shipping_rules']);
    $spool=$artifact['normalized_spool_path']??null;
    if($hasArrays&&$spool!==null)throw new GovernmentTaxImportException('tax_source_normalized_invalid');
    if($hasArrays){
        foreach(['jurisdictions'=>'jurisdiction','rates'=>'rate','boundaries'=>'boundary','address_boundaries'=>'address_boundary','product_rules'=>'product_rule','shipping_rules'=>'shipping_rule']as$field=>$kind){
            foreach((array)($artifact[$field]??[])as$row){if(!is_array($row))throw new GovernmentTaxImportException('tax_source_normalized_invalid');yield['kind'=>$kind]+$row;}
        }
        return;
    }
    if($spool===null)return;
    $path=realpath((string)$spool);$temporary=realpath(sys_get_temp_dir());
    if($path===false||$temporary===false||!str_starts_with(strtolower($path),strtolower($temporary.DIRECTORY_SEPARATOR))||!str_starts_with(basename($path),'museum-tax-normalized-'))throw new GovernmentTaxImportException('tax_source_normalized_invalid');
    $handle=fopen($path,'rb');if($handle===false)throw new GovernmentTaxImportException('tax_source_normalized_invalid');
    try{
        while(($line=fgets($handle))!==false){
            if(strlen($line)>131072)throw new GovernmentTaxImportException('tax_source_normalized_invalid');
            try{$row=json_decode($line,true,flags:JSON_THROW_ON_ERROR);}catch(Throwable){throw new GovernmentTaxImportException('tax_source_normalized_invalid');}
            if(!is_array($row)||!in_array((string)($row['kind']??''),['jurisdiction','rate','boundary','address_boundary','product_rule','shipping_rule'],true))throw new GovernmentTaxImportException('tax_source_normalized_invalid');
            yield$row;
        }
        if(!feof($handle))throw new GovernmentTaxImportException('tax_source_normalized_invalid');
    }finally{fclose($handle);}
}

function government_tax_cleanup_artifact(array $artifact):void
{
    $path=$artifact['normalized_spool_path']??null;
    if(!is_string($path)||!is_file($path))return;
    $real=realpath($path);$temporary=realpath(sys_get_temp_dir());
    if($real!==false&&$temporary!==false&&str_starts_with(strtolower($real),strtolower($temporary.DIRECTORY_SEPARATOR))&&str_starts_with(basename($real),'museum-tax-normalized-'))unlink($real);
}

/** @return array{path:string,handle:resource} */
function government_tax_create_normalized_spool():array
{
    for($attempt=0;$attempt<5;$attempt++){
        $path=sys_get_temp_dir().DIRECTORY_SEPARATOR.'museum-tax-normalized-'.bin2hex(random_bytes(16)).'.jsonl';
        $handle=@fopen($path,'x+b');
        if(is_resource($handle))return['path'=>$path,'handle'=>$handle];
    }
    throw new GovernmentTaxImportException('tax_source_normalized_invalid');
}

function government_tax_promote_version(PDO $pdo,int $versionId,DateTimeImmutable $now):void
{
    $ownsTransaction=!$pdo->inTransaction();
    if($ownsTransaction)$pdo->beginTransaction();
    try{
        $lockSuffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $target=$pdo->prepare('SELECT id,source_key,validation_state,expires_at FROM tax_source_versions WHERE id=:id'.$lockSuffix);
        $target->execute(['id'=>$versionId]);$version=$target->fetch(PDO::FETCH_ASSOC);
        if(!is_array($version))throw new GovernmentTaxImportException('tax_source_version_missing');
        if((string)$version['validation_state']!=='valid')throw new GovernmentTaxImportException('tax_source_version_not_valid');
        if(new DateTimeImmutable((string)$version['expires_at'])<=$now)throw new GovernmentTaxImportException('tax_source_version_expired');
        $retire=$pdo->prepare("UPDATE tax_source_versions SET validation_state='retired' WHERE source_key=:source_key AND validation_state='promoted' AND id<>:id");
        $retire->execute(['source_key'=>$version['source_key'],'id'=>$versionId]);
        $promote=$pdo->prepare("UPDATE tax_source_versions SET validation_state='promoted',promoted_at=:promoted_at WHERE id=:id AND validation_state='valid'");
        $promote->execute(['promoted_at'=>$now->format('Y-m-d H:i:s'),'id'=>$versionId]);
        if($promote->rowCount()!==1)throw new GovernmentTaxImportException('tax_source_promotion_failed');
        if($ownsTransaction)$pdo->commit();
    }catch(Throwable $exception){if($ownsTransaction&&$pdo->inTransaction())$pdo->rollBack();throw$exception;}
}
