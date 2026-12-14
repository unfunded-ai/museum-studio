<?php

declare(strict_types=1);

define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/payment_http.php';
require dirname(__DIR__).'/public/app/tax/government_tax_sources.php';
require dirname(__DIR__).'/public/app/tax/government_tax_importer.php';
require dirname(__DIR__).'/public/app/tax/adapters/no_general_sales_tax.php';

function government_tax_zero_check(bool $condition,string $message):void
{
    if($condition)return;
    fwrite(STDERR,"Government zero-state tax adapter failed: {$message}\n");
    exit(1);
}

$fixturePath=__DIR__.'/fixtures/tax/zero-states/policies.json';
$fixture=json_decode((string)file_get_contents($fixturePath),true,flags:JSON_THROW_ON_ERROR);
$sources=government_tax_sources();
$now=new DateTimeImmutable('2026-09-01 12:00:00 America/Los_Angeles');

foreach(['DE','MT','NH','OR'] as$state){
    $artifact=government_tax_parse_zero_state_policy($sources[$state],$fixture,$now);
    government_tax_zero_check($artifact['jurisdiction_code']===$state,"{$state} jurisdiction changed");
    government_tax_zero_check($artifact['rate_millionths']===[0],"{$state} must be an explicit zero rate");
    government_tax_zero_check($artifact['row_count']===1,"{$state} must emit exactly one state jurisdiction");
    government_tax_zero_check(($artifact['product_rules'][0]['taxability_state']??null)==='exempt',"{$state} tangible artwork must be explicitly exempt");
    government_tax_zero_check(($artifact['shipping_rules'][0]['shipping_taxability']??null)==='exempt',"{$state} shipping must be explicitly exempt");
    government_tax_zero_check($artifact['official_url']===$fixture['policies'][$state]['official_url'],"{$state} official evidence URL changed");
    government_tax_zero_check($artifact['product_category']==='original_tangible_artwork',"{$state} adapter is not restricted to tangible artwork");
    $download=['body'=>'<html><body>'.$fixture['policies'][$state]['evidence'].'</body></html>','official_url'=>$fixture['policies'][$state]['official_url']];
    $live=government_tax_adapter_no_general_sales_tax_v1($sources[$state],$download,$now);
    government_tax_zero_check($live['rate_millionths']===[0],"{$state} live policy adapter did not verify zero explicitly");
    government_tax_zero_check(($live['product_rules'][0]['taxability_state']??null)==='exempt',"{$state} live artwork rule is missing");
}

$missing=$fixture;unset($missing['policies']['MT']);
try{government_tax_parse_zero_state_policy($sources['MT'],$missing,$now);government_tax_zero_check(false,'missing evidence was treated as zero');}
catch(GovernmentTaxImportException$exception){government_tax_zero_check($exception->safeCode()==='tax_zero_policy_missing','wrong missing-evidence failure');}

$stale=$fixture;$stale['checked_at']='2026-01-01T00:00:00-08:00';
try{government_tax_parse_zero_state_policy($sources['OR'],$stale,$now);government_tax_zero_check(false,'stale evidence was treated as current');}
catch(GovernmentTaxImportException$exception){government_tax_zero_check($exception->safeCode()==='tax_zero_policy_stale','wrong stale-evidence failure');}

$altered=$fixture;$altered['policies']['DE']['evidence']='';
try{government_tax_parse_zero_state_policy($sources['DE'],$altered,$now);government_tax_zero_check(false,'empty evidence was treated as zero');}
catch(GovernmentTaxImportException$exception){government_tax_zero_check($exception->safeCode()==='tax_zero_policy_invalid','wrong altered-evidence failure');}

fwrite(STDOUT,"PASS: zero-general-sales-tax states require fresh explicit official policy evidence.\n");
