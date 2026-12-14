<?php

declare(strict_types=1);

define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/tax/government_tax_sources.php';

function government_tax_registry_check(bool $condition,string $message):void
{
    if($condition)return;
    fwrite(STDERR,"Government tax source registry failed: {$message}\n");
    exit(1);
}

$sources=government_tax_sources();
government_tax_registry_check(function_exists('government_tax_source_url_is_official'),'official-host validator is missing');
government_tax_registry_check(!government_tax_source_url_is_official('https://example.com/rates'),'arbitrary HTTPS hosts must fail closed');
government_tax_registry_check(!government_tax_source_url_is_official('https://evil-streamlinedsalestax.org/rates'),'lookalike official hosts must fail closed');
$states=['AL','AK','AZ','AR','CA','CO','CT','DE','DC','FL','GA','HI','ID','IL','IN','IA','KS','KY','LA','ME','MD','MA','MI','MN','MS','MO','MT','NE','NV','NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC','SD','TN','TX','UT','VT','VA','WA','WV','WI','WY'];
government_tax_registry_check(array_keys($sources)===$states,'registry must contain all 50 states plus DC in canonical order');
$forbidden=['avalara','taxjar','stripe.com','taxcloud','salestaxapi'];
$supported=['CT','DC','ME','MD','MA','DE','MT','NH','OR'];
foreach($sources as $state=>$source){
    foreach(['source_key','jurisdiction_code','source_owner','landing_url','format','cadence_hours','freshness_limit_hours','boundary_method','importer_id','retrieval_route','support_state'] as $field){
        government_tax_registry_check(isset($source[$field])&&$source[$field]!==''&&$source[$field]!==null,"{$state} missing {$field}");
    }
    government_tax_registry_check($source['jurisdiction_code']===$state,"{$state} jurisdiction mismatch");
    foreach(['landing_url','data_url'] as $field){
        if(($source[$field]??null)===null)continue;
        $url=(string)$source[$field];$host=strtolower((string)parse_url($url,PHP_URL_HOST));
        government_tax_registry_check(str_starts_with($url,'https://')&&$host!==''&&!str_contains($host,'localhost'),"{$state} has non-HTTPS source URL");
        government_tax_registry_check(government_tax_source_url_is_official($url),"{$state} has a non-official source host");
        foreach($forbidden as $vendor)government_tax_registry_check(!str_contains($host,$vendor),"{$state} uses forbidden vendor {$vendor}");
    }
    government_tax_registry_check((int)$source['cadence_hours']>0&&(int)$source['freshness_limit_hours']>=(int)$source['cadence_hours'],"{$state} has invalid freshness policy");
    if(in_array($state,$supported,true))government_tax_registry_check($source['support_state']==='supported',"{$state} verified publication adapter is not active");
    else government_tax_registry_check(in_array($source['support_state'],['configured','unsupported'],true),"{$state} is prematurely marked supported");
}
$sst=['AR','GA','IN','IA','KS','KY','MI','MN','NE','NV','NJ','NC','ND','OH','OK','RI','SD','TN','UT','VT','WA','WV','WI','WY'];
foreach($sst as $state)government_tax_registry_check($sources[$state]['importer_id']==='streamlined-v1',"{$state} is not on the shared Streamlined importer");
foreach(['DE','MT','NH','OR'] as $state)government_tax_registry_check($sources[$state]['importer_id']==='no-general-sales-tax-v1',"{$state} is not explicit zero-general-sales-tax policy");
$specific=['AL','AK','AZ','CA','CO','CT','DC','FL','HI','ID','IL','LA','ME','MD','MA','MS','MO','NM','NY','PA','SC','TX','VA'];
foreach($specific as $state)government_tax_registry_check($sources[$state]['retrieval_route']!=='state-specific official adapter; exact artifact or documented lookup response is retained',"{$state} still has a generic retrieval route");
government_tax_registry_check($sources['AK']['boundary_method']==='official_local_destination','Alaska local jurisdiction handling is missing');
fwrite(STDOUT,"PASS: all 50 states plus DC have fail-closed, no-fee official-source registry contracts.\n");
