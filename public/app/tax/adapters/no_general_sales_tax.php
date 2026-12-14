<?php

declare(strict_types=1);

defined('STUDIO_OPS')||exit;

/** @return array<string,mixed> */
function government_tax_parse_zero_state_policy(array $source,array $fixture,DateTimeImmutable $now):array
{
    $state=strtoupper((string)($source['jurisdiction_code']??''));
    $policy=$fixture['policies'][$state]??null;
    if(!is_array($policy))throw new GovernmentTaxImportException('tax_zero_policy_missing');
    $url=(string)($policy['official_url']??'');
    $evidence=trim((string)($policy['evidence']??''));
    if($url===''||$url!==(string)($source['landing_url']??'')||!government_tax_source_url_is_official($url)||$evidence===''){
        throw new GovernmentTaxImportException('tax_zero_policy_invalid');
    }
    try{$checked=new DateTimeImmutable((string)($fixture['checked_at']??''));}
    catch(Throwable){throw new GovernmentTaxImportException('tax_zero_policy_invalid');}
    $freshnessHours=max(1,(int)($source['freshness_limit_hours']??0));
    $expires=$checked->modify("+{$freshnessHours} hours");
    if($checked>$now||$expires<=$now)throw new GovernmentTaxImportException('tax_zero_policy_stale');
    return[
        'jurisdiction_code'=>$state,
        'official_url'=>$url,
        'sha256'=>hash('sha256',json_encode(['state'=>$state,'url'=>$url,'evidence'=>$evidence,'checked_at'=>$checked->format(DateTimeInterface::ATOM)],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)),
        'parser_version'=>'no-general-sales-tax-v1.0.0',
        'row_count'=>1,
        'minimum_row_count'=>1,
        'rate_millionths'=>[0],
        'effective_from'=>$checked->format('Y-m-d H:i:s'),
        'effective_to'=>null,
        'expires_at'=>$expires->format('Y-m-d H:i:s'),
        'product_category'=>'original_tangible_artwork',
        'jurisdictions'=>[['source_jurisdiction_id'=>$state,'level'=>'state','name'=>$state]],
        'rates'=>[['source_jurisdiction_id'=>$state,'rate_millionths'=>0,'effective_from'=>$checked->format('Y-m-d H:i:s'),'effective_to'=>null]],
        'product_rules'=>[['product_category'=>'fine_art','taxability_state'=>'exempt','reason_code'=>'no_general_sales_tax','effective_from'=>$checked->format('Y-m-d H:i:s'),'effective_to'=>null]],
        'shipping_rules'=>[['shipping_taxability'=>'exempt','reason_code'=>'no_general_sales_tax','effective_from'=>$checked->format('Y-m-d H:i:s'),'effective_to'=>null]],
    ];
}

/** @return array<string,mixed> */
function government_tax_adapter_no_general_sales_tax_v1(array $source,array $download,DateTimeImmutable $now):array
{
    $state=strtoupper((string)($source['jurisdiction_code']??''));
    $evidence=[
        'DE'=>'Delaware does not impose a state or local sales tax.',
        'MT'=>'Montana does not have a general-use sales tax.',
        'NH'=>'The state of New Hampshire does not impose a sales tax on customers making purchases of goods and services in New Hampshire.',
        'OR'=>"Oregon doesn't have a general sales or use/transaction tax.",
    ];
    $signatures=[
        'DE'=>'Delaware does not impose a state or local sales tax',
        'MT'=>'Montana does not have a general-use sales tax',
        'NH'=>'The state of New Hampshire does not impose a sales tax on customers making purchases of goods and services in New Hampshire',
        'OR'=>"Oregon doesn't have a general sales or use/transaction tax",
    ];
    if(!isset($evidence[$state]))throw new GovernmentTaxImportException('tax_zero_policy_invalid');
    $page=html_entity_decode(strip_tags((string)($download['body']??'')),ENT_QUOTES|ENT_HTML5,'UTF-8');
    $page=str_replace(["\u{2018}","\u{2019}"],"'",$page);$page=preg_replace('/\s+/u',' ',trim($page))??'';
    if(!str_contains(strtolower($page),strtolower($signatures[$state])))throw new GovernmentTaxImportException('tax_zero_policy_invalid');
    return government_tax_parse_zero_state_policy($source,[
        'checked_at'=>$now->format(DateTimeInterface::ATOM),
        'policies'=>[$state=>['official_url'=>(string)($download['official_url']??$source['landing_url']),'evidence'=>$evidence[$state]]],
    ],$now);
}
