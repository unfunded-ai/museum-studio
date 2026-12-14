<?php

declare(strict_types=1);

defined('STUDIO_OPS')||exit;

/** @return array<string,mixed> */
function state_publication_contract(string $state):array
{
    $contracts=[
        'CT'=>['official_url'=>'https://portal.ct.gov/drs/sales-tax/tax-information','effective_from'=>'2011-07-01 00:00:00','rate_capture_pattern'=>'/sales tax rate of\s*([0-9]+(?:\.[0-9]{1,4})?)%\s+applies.{0,300}retail sale/is','boundary_pattern'=>'/There are no additional sales taxes imposed by local jurisdictions in Connecticut\./i','shipping_taxability'=>'taxable','shipping_reason_code'=>'shipping_connected_to_taxable_sale'],
        'DC'=>['official_url'=>'https://otr.cfo.dc.gov/page/sales-use-tax','effective_from'=>'2018-10-01 00:00:00','rate_capture_pattern'=>'/alt=["\']Window sticker on a car showing ([0-9]+(?:\.[0-9]{1,4})?)%["\']/i','rate_capture_source'=>'raw','taxability_pattern'=>'/Sales and use tax is applied.{0,200}tangible personal property/is','shipping_taxability'=>'exempt','shipping_reason_code'=>'separately_stated_post_sale_transportation'],
        'ME'=>['official_url'=>'https://www.maine.gov/revenue/taxes/sales-use-service-provider-tax/rates-due-dates','effective_from'=>'2013-10-01 00:00:00','rate_capture_pattern'=>'/General Sales.{0,200}?([0-9]+(?:\.[0-9]{1,4})?)%/is','shipping_taxability'=>'exempt','shipping_reason_code'=>'separately_stated_common_carrier_shipping','alternate_publications'=>[
            // From 15 Oct 2026 every www.maine.gov page answers cloud servers with a CloudFront 403, so the daily check reads the
            // enacted rate from the Maine Revised Statutes instead. A new rate period amends this sentence, so the pattern stops
            // matching and the check fails closed until the source is reviewed.
            ['official_url'=>'https://legislature.maine.gov/statutes/36/title36sec1811.html','rate_capture_pattern'=>'/For sales occurring on or after October 1, 2019, the rate of tax is ([0-9]+(?:\.[0-9]{1,4})?)% on the value of all tangible personal property/i'],
        ]],
        'MD'=>['official_url'=>'https://mgaleg.maryland.gov/mgawebsite/Laws/StatuteText?article=gtg&section=11-104','effective_from'=>'2008-01-03 00:00:00','rate_capture_pattern'=>'/sales and use tax rate is.{0,700}?([0-9]+(?:\.[0-9]{1,4})?) cents for each exact dollar/is','shipping_taxability'=>'exempt','shipping_reason_code'=>'separately_stated_shipping'],
        'MA'=>['official_url'=>'https://malegislature.gov/Laws/GeneralLaws/PartI/TitleIX/Chapter64H/Section2','effective_from'=>'2009-08-01 00:00:00','rate_capture_pattern'=>'/sales at retail.{0,200}tangible personal property.{0,200}rate of ([0-9]+(?:\.[0-9]{1,4})?) per cent/is','shipping_taxability'=>'exempt','shipping_reason_code'=>'separately_stated_post_sale_transportation'],
    ];
    $state=strtoupper($state);if(!isset($contracts[$state]))throw new GovernmentTaxImportException('tax_source_adapter_unavailable');
    return['state_code'=>$state]+$contracts[$state];
}

function state_publication_text(string $body):string
{
    $withoutExecutable=(string)preg_replace('~<(script|style)\b[^>]*>.*?</\1>~is',' ',$body);
    return trim((string)preg_replace('/\s+/u',' ',html_entity_decode(strip_tags($withoutExecutable),ENT_QUOTES|ENT_HTML5,'UTF-8')));
}

function state_publication_percent_millionths(string $percent):int
{
    if(preg_match('/^(\d{1,3})(?:\.(\d{1,4}))?$/',$percent,$parts)!==1)throw new GovernmentTaxImportException('tax_source_rate_invalid');
    $millionths=((int)$parts[1])*10000+(int)str_pad((string)($parts[2]??''),4,'0');
    if($millionths<0||$millionths>1000000)throw new GovernmentTaxImportException('tax_source_rate_invalid');
    return$millionths;
}

/** @return array{state_code:string,rate_millionths:int,effective_from:string,shipping_taxability:string,shipping_reason_code:string} */
function state_publication_parse(string $state,array $download):array
{
    $contract=state_publication_contract($state);$body=$download['body']??null;$url=(string)($download['official_url']??'');
    foreach((array)($contract['alternate_publications']??[])as$alternate)if(is_array($alternate)&&($alternate['official_url']??null)===$url)$contract=array_replace($contract,$alternate);
    if(!is_string($body)||$body===''||$url!==$contract['official_url'])throw new GovernmentTaxImportException('tax_source_url_rejected');
    $text=state_publication_text($body);$rateSource=($contract['rate_capture_source']??'text')==='raw'?$body:$text;$matches=[];
    if(preg_match((string)$contract['rate_capture_pattern'],$rateSource,$matches)!==1||!isset($matches[1]))throw new GovernmentTaxImportException('tax_source_rate_invalid');
    if(isset($contract['taxability_pattern'])&&preg_match((string)$contract['taxability_pattern'],$text)!==1)throw new GovernmentTaxImportException('tax_source_rate_invalid');
    if(isset($contract['boundary_pattern'])&&preg_match((string)$contract['boundary_pattern'],$text)!==1)throw new GovernmentTaxImportException('tax_source_boundary_invalid');
    return['state_code'=>(string)$contract['state_code'],'rate_millionths'=>state_publication_percent_millionths((string)$matches[1]),'effective_from'=>(string)$contract['effective_from'],'shipping_taxability'=>(string)$contract['shipping_taxability'],'shipping_reason_code'=>(string)$contract['shipping_reason_code']];
}

/** @return array<string,mixed> */
function state_publication_normalize(array $parsed,DateTimeImmutable $now,int $freshnessHours):array
{
    $state=(string)($parsed['state_code']??'');$rate=$parsed['rate_millionths']??null;$effective=(string)($parsed['effective_from']??'');$shipping=(string)($parsed['shipping_taxability']??'');$shippingReason=(string)($parsed['shipping_reason_code']??'');
    if(preg_match('/^[A-Z]{2}$/',$state)!==1||!is_int($rate)||$rate<0||$rate>1000000||$effective==='')throw new GovernmentTaxImportException('tax_source_parser_invalid');
    if(!in_array($shipping,['taxable','exempt'],true)||preg_match('/^[a-z0-9_]{3,120}$/',$shippingReason)!==1)throw new GovernmentTaxImportException('tax_source_parser_invalid');
    $sourceId='state:'.$state;$expires=$now->modify('+'.max(1,$freshnessHours).' hours');
    return[
        'parser_version'=>'state-'.strtolower($state).'-v1.2.0','row_count'=>1,'minimum_row_count'=>1,
        'effective_from'=>$effective,'effective_to'=>null,'expires_at'=>$expires->format('Y-m-d H:i:s'),'rate_millionths'=>[$rate],
        'jurisdictions'=>[['source_jurisdiction_id'=>$sourceId,'level'=>'state','name'=>$state,'parent_source_jurisdiction_id'=>null]],
        'rates'=>[['source_jurisdiction_id'=>$sourceId,'rate_millionths'=>$rate,'effective_from'=>$effective,'effective_to'=>null]],
        'product_rules'=>[['product_category'=>'fine_art','taxability_state'=>'taxable','reason_code'=>'tangible_personal_property','effective_from'=>$effective,'effective_to'=>null]],
        'shipping_rules'=>[['shipping_taxability'=>$shipping,'reason_code'=>$shippingReason,'effective_from'=>$effective,'effective_to'=>null]],
    ];
}

/** @return array{state_code:string,rate_millionths:int,effective_from:string} */
function state_publication_validate(string $state,array $source,array $download):array
{
    if(strtoupper((string)($source['jurisdiction_code']??''))!==strtoupper($state))throw new GovernmentTaxImportException('tax_source_jurisdiction_invalid');
    return state_publication_parse($state,$download);
}

/** @return array<string,mixed> */
function government_tax_adapter_state_publication(string $state,array $source,array $download,DateTimeImmutable $now):array
{
    return state_publication_normalize(state_publication_validate($state,$source,$download),$now,(int)($source['freshness_limit_hours']??168));
}
