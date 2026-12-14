<?php

declare(strict_types=1);

define('STUDIO_OPS',true);
const APP_VERSION='government-tax-database-test';
require dirname(__DIR__).'/public/app/schema.php';

$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';
$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3306);
$user=getenv('STUDIO_TEST_DB_USER')?:'root';
$password=getenv('STUDIO_TEST_DB_PASSWORD')?:'root';
$base=getenv('STUDIO_TEST_DB_NAME')?:'studio_ops_test';
$database=preg_replace('/[^a-zA-Z0-9_]/','',$base).'_government_tax';
if(!str_ends_with($database,'_government_tax'))throw new RuntimeException('Refusing to manage an unscoped government-tax database.');
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO("mysql:host={$host};port={$port};charset=utf8mb4",$user,$password,$options);
$server->exec("DROP DATABASE IF EXISTS `{$database}`");
$server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try{
    $pdo=new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",$user,$password,$options);
    migrate($pdo);migrate($pdo);
    if(!$pdo->query("SELECT 1 FROM schema_migrations WHERE migration_id='0024_government_tax_data'")->fetchColumn())throw new RuntimeException('Government tax migration was not recorded.');
    if(!$pdo->query("SELECT 1 FROM schema_migrations WHERE migration_id='0026_government_tax_address_boundaries'")->fetchColumn())throw new RuntimeException('Government address-boundary migration was not recorded.');
    foreach(['tax_source_registry','tax_source_versions','tax_jurisdictions','tax_postal_boundaries','tax_address_boundaries','tax_rates','tax_product_rules','tax_shipping_rules','tax_update_runs'] as $table){
        $check=$pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=:schema AND table_name=:table');
        $check->execute(['schema'=>$database,'table'=>$table]);if(!$check->fetchColumn())throw new RuntimeException("Missing {$table}.");
    }
    $pdo->exec("INSERT INTO tax_source_registry (source_key,jurisdiction_code,source_owner,official_landing_url,official_data_url,source_format,importer_id,boundary_method,cadence_hours,freshness_limit_hours,support_state,created_at,updated_at) VALUES ('ca-cdtfa','CA','California Department of Tax and Fee Administration','https://cdtfa.ca.gov/','https://cdtfa.ca.gov/data.csv','csv','ca-v1','official_address',24,168,'configured','2026-09-01 18:00:00','2026-09-01 18:00:00')");
    $version=$pdo->prepare("INSERT INTO tax_source_versions (source_key,artifact_sha256,official_url,fetched_at,effective_from,effective_to,expires_at,parser_version,row_count,validation_state,created_at) VALUES ('ca-cdtfa',:sha,'https://cdtfa.ca.gov/data.csv','2026-09-01 18:00:00',:effective,NULL,'2026-09-08 18:00:00','ca-v1',:rows,:state,'2026-09-01 18:00:00')");
    $version->execute(['sha'=>str_repeat('a',64),'effective'=>'2026-07-01 00:00:00','rows'=>1,'state'=>'promoted']);$first=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO tax_jurisdictions (version_id,state_code,jurisdiction_level,source_jurisdiction_id,jurisdiction_name,created_at) VALUES (:version,'CA','state','CA','California','2026-09-01 18:00:00')")->execute(['version'=>$first]);$jurisdiction=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO tax_rates (version_id,jurisdiction_id,state_code,rate_millionths,effective_from,effective_to,created_at) VALUES (:version,:jurisdiction,'CA',72500,'2026-07-01 00:00:00',NULL,'2026-09-01 18:00:00')")->execute(['version'=>$first,'jurisdiction'=>$jurisdiction]);
    $invalidBlocked=false;try{$pdo->prepare("INSERT INTO tax_rates (version_id,jurisdiction_id,state_code,rate_millionths,effective_from,created_at) VALUES (:version,:jurisdiction,'CA',1000001,'2026-08-01 00:00:00','2026-09-01 18:00:00')")->execute(['version'=>$first,'jurisdiction'=>$jurisdiction]);}catch(PDOException){$invalidBlocked=true;}
    if(!$invalidBlocked)throw new RuntimeException('Database accepted an impossible tax rate.');
    $version->execute(['sha'=>str_repeat('b',64),'effective'=>'2026-10-01 00:00:00','rows'=>0,'state'=>'valid']);$second=(int)$pdo->lastInsertId();
    $pdo->beginTransaction();
    try{
        $pdo->prepare("UPDATE tax_source_versions SET validation_state='retired' WHERE id=:id")->execute(['id'=>$first]);
        $pdo->prepare("UPDATE tax_source_versions SET validation_state='promoted',promoted_at='2026-09-01 19:00:00' WHERE id=:id")->execute(['id'=>$second]);
        throw new RuntimeException('simulated validation failure');
    }catch(RuntimeException){$pdo->rollBack();}
    if((int)$pdo->query("SELECT id FROM tax_source_versions WHERE validation_state='promoted'")->fetchColumn()!==$first)throw new RuntimeException('Failed promotion replaced the prior verified source.');
    $pdo->beginTransaction();
    $pdo->prepare("UPDATE tax_source_versions SET validation_state='retired' WHERE id=:id")->execute(['id'=>$first]);
    $pdo->prepare("UPDATE tax_source_versions SET validation_state='promoted',promoted_at='2026-09-01 19:05:00' WHERE id=:id")->execute(['id'=>$second]);
    $pdo->commit();
    if((int)$pdo->query("SELECT COUNT(*) FROM tax_source_versions WHERE source_key='ca-cdtfa' AND validation_state='promoted'")->fetchColumn()!==1)throw new RuntimeException('Source has more than one promoted version.');
    migrate($pdo);
    if((int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE migration_id='0024_government_tax_data'")->fetchColumn()!==1)throw new RuntimeException('Migration replay duplicated 0024.');
    if((int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE migration_id='0026_government_tax_address_boundaries'")->fetchColumn()!==1)throw new RuntimeException('Migration replay duplicated 0026.');
}finally{$server->exec("DROP DATABASE IF EXISTS `{$database}`");}
fwrite(STDOUT,"PASS: government tax source versions promote atomically and reject impossible rates in MySQL.\n");
