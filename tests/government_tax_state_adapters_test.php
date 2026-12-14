<?php

declare(strict_types=1);

define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/payment_http.php';
require dirname(__DIR__).'/public/app/tax/government_tax_sources.php';
require dirname(__DIR__).'/public/app/tax/government_tax_importer.php';
foreach(glob(dirname(__DIR__).'/public/app/tax/adapters/*.php')?:[]as$file)require_once$file;

function state_adapter_check(bool $condition,string $message):void
{
    if($condition)return;
    fwrite(STDERR,"Government state adapter failed: {$message}\n");
    exit(1);
}

$fixturePath=__DIR__.'/fixtures/tax/state-specific/flat-publications.json';
$fixtureBody=(string)file_get_contents($fixturePath);
state_adapter_check(hash('sha256',$fixtureBody)==='a42fa8e702fb0d817502159eea5170dd9d28a42d05a3e14aee795a8b0269e35c','fixture checksum changed');
$fixtures=json_decode($fixtureBody,true,flags:JSON_THROW_ON_ERROR);
$sources=government_tax_sources();$now=new DateTimeImmutable('2026-09-01 12:00:00 America/Los_Angeles');

foreach(['CT','DC','ME','MD','MA']as$state){
    $fixture=$fixtures[$state];$source=$sources[$state];$adapter=government_tax_adapter_for($source);
    state_adapter_check(is_callable($adapter),"{$state} adapter is missing");
    state_adapter_check(function_exists('state_'.strtolower($state).'_source_contract'),"{$state} source contract is missing");
    state_adapter_check(function_exists('state_'.strtolower($state).'_parse'),"{$state} parser is missing");
    state_adapter_check(function_exists('state_'.strtolower($state).'_normalize'),"{$state} normalizer is missing");
    state_adapter_check(function_exists('state_'.strtolower($state).'_validate'),"{$state} validator is missing");
    $artifact=$adapter($source,['body'=>$fixture['body'],'bytes'=>strlen($fixture['body']),'sha256'=>hash('sha256',$fixture['body']),'official_url'=>$fixture['official_url']],$now,new class implements PaymentHttpTransport{public function request(string$method,string$url,array$headers,?string$body):array{throw new RuntimeException('Unexpected state fixture request.');}});
    state_adapter_check($artifact['parser_version']==='state-'.strtolower($state).'-v1.2.0',"{$state} dynamic-rate parser version changed");
    state_adapter_check($artifact['rate_millionths']===[$fixture['rate_millionths']],"{$state} rate changed");
    state_adapter_check($artifact['effective_from']===$fixture['effective_from'],"{$state} effective date changed");
    state_adapter_check($artifact['jurisdictions'][0]['source_jurisdiction_id']==='state:'.$state,"{$state} jurisdiction changed");
    state_adapter_check($artifact['rates'][0]['rate_millionths']===$fixture['rate_millionths'],"{$state} normalized rate changed");
    state_adapter_check(($artifact['product_rules'][0]['taxability_state']??null)==='taxable',"{$state} artwork taxability rule is missing");
    $expectedShipping=$state==='CT'?'taxable':'exempt';
    state_adapter_check(($artifact['shipping_rules'][0]['shipping_taxability']??null)===$expectedShipping,"{$state} shipping taxability rule changed");
    state_adapter_check($artifact['expires_at']==='2026-09-08 12:00:00',"{$state} seven-day freshness changed");
    state_adapter_check($source['support_state']==='supported',"{$state} verified publication adapter is not active");
    $changed=str_replace(match($state){'CT'=>'6.35%','DC'=>'6%','ME'=>'5.5%','MD'=>'6 cents','MA'=>'6.25 per cent'},match($state){'MD'=>'7.25 cents','MA'=>'7.25 per cent',default=>'7.25%'},$fixture['body']);
    $changedArtifact=$adapter($source,['body'=>$changed,'bytes'=>strlen($changed),'sha256'=>hash('sha256',$changed),'official_url'=>$fixture['official_url']],$now,new class implements PaymentHttpTransport{public function request(string$method,string$url,array$headers,?string$body):array{throw new RuntimeException('Unexpected state fixture request.');}});
    state_adapter_check($changedArtifact['rate_millionths']===[72500],"{$state} official rate change was not activated automatically");
}

$ct=$fixtures['CT'];$missingLocal=str_replace('There are no additional sales taxes imposed by local jurisdictions in Connecticut.','',$ct['body']);$ctAdapter=government_tax_adapter_for($sources['CT']);
try{$ctAdapter($sources['CT'],['body'=>$missingLocal,'bytes'=>strlen($missingLocal),'sha256'=>hash('sha256',$missingLocal),'official_url'=>$ct['official_url']],$now,new class implements PaymentHttpTransport{public function request(string$method,string$url,array$headers,?string$body):array{throw new RuntimeException('Unexpected state fixture request.');}});state_adapter_check(false,'Connecticut missing local-tax statement was accepted');}
catch(GovernmentTaxImportException$exception){state_adapter_check($exception->safeCode()==='tax_source_boundary_invalid','Connecticut missing local statement returned the wrong failure');}

fwrite(STDOUT,"PASS: five official flat-rate state publications activate verified rate changes automatically and retain exact taxability rules.\n");
