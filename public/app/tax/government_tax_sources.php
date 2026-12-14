<?php

declare(strict_types=1);

defined('STUDIO_OPS')||exit;

function government_tax_source_url_is_official(string $url):bool
{
    if(!str_starts_with($url,'https://'))return false;
    $host=strtolower((string)parse_url($url,PHP_URL_HOST));
    return in_array($host,[
        'www.streamlinedsalestax.org','sst.streamlinedsalestax.org','www.revenue.alabama.gov','arsstc.org','azdor.gov',
        'cdtfa.ca.gov','tax.colorado.gov','portal.ct.gov','otr.cfo.dc.gov',
        'pointmatch.floridarevenue.com','tax.hawaii.gov','tax.idaho.gov','tax.illinois.gov',
        'revenue.louisiana.gov','www.maine.gov','legislature.maine.gov','services.marylandcomptroller.gov','mgaleg.maryland.gov','www.mass.gov','malegislature.gov',
        'www.dor.ms.gov','dor.mo.gov','www.tax.newmexico.gov','www.tax.ny.gov','www.pa.gov',
        'dor.sc.gov','comptroller.texas.gov','www.tax.virginia.gov','revenue.delaware.gov',
        'revenue.mt.gov','www.revenue.nh.gov','gc.nh.gov','www.oregon.gov',
    ],true);
}

/** @return array<string,array<string,mixed>> */
function government_tax_sources():array
{
    static$sources=null;
    if(is_array($sources))return$sources;
    $path=__DIR__.'/government_tax_source_registry.php';
    $loaded=require$path;
    if(!is_array($loaded))throw new RuntimeException('Government tax source registry is unavailable.');
    $expected=['AL','AK','AZ','AR','CA','CO','CT','DE','DC','FL','GA','HI','ID','IL','IN','IA','KS','KY','LA','ME','MD','MA','MI','MN','MS','MO','MT','NE','NV','NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC','SD','TN','TX','UT','VT','VA','WA','WV','WI','WY'];
    if(array_keys($loaded)!==$expected)throw new RuntimeException('Government tax registry must contain exactly 50 states plus DC.');
    $supported=['CT','DC','ME','MD','MA','DE','MT','NH','OR'];
    foreach($loaded as$state=>$source){
        foreach(['source_key','source_owner','landing_url','format','cadence_hours','freshness_limit_hours','boundary_method','importer_id','retrieval_route','support_state']as$field)if(!isset($source[$field])||$source[$field]==='')throw new RuntimeException("Government tax source {$state} is incomplete.");
        foreach(['landing_url','data_url']as$field){$url=$source[$field]??null;if($url===null)continue;if(!government_tax_source_url_is_official((string)$url))throw new RuntimeException("Government tax source {$state} is not on an approved official host.");}
        if((int)$source['cadence_hours']<1||(int)$source['freshness_limit_hours']<(int)$source['cadence_hours'])throw new RuntimeException("Government tax source {$state} has no fail-closed freshness policy.");
        if(in_array($state,$supported,true)){if($source['support_state']!=='supported')throw new RuntimeException("Government tax source {$state} is not active.");}
        elseif(!in_array($source['support_state'],['configured','unsupported'],true))throw new RuntimeException("Government tax source {$state} is prematurely supported.");
    }
    return$sources=$loaded;
}
