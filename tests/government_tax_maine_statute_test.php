<?php

declare(strict_types=1);

// Issue 681: www.maine.gov answers cloud servers with a CloudFront 403 since 15 Oct 2026, so Maine's daily
// check reads the enacted rate from 36 M.R.S. section 1811 on legislature.maine.gov instead.

define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/payment_http.php';
require dirname(__DIR__).'/public/app/tax/government_tax_sources.php';
require dirname(__DIR__).'/public/app/tax/government_tax_importer.php';
foreach(glob(dirname(__DIR__).'/public/app/tax/adapters/*.php')?:[]as$file)require_once$file;

function maine_statute_check(bool $condition,string $message):void
{
    if($condition)return;
    fwrite(STDERR,"Maine statute source failed: {$message}\n");
    exit(1);
}

$statuteUrl='https://legislature.maine.gov/statutes/36/title36sec1811.html';
// Excerpt of the live statute page as published on 17 Oct 2026 ("Data for this page extracted on 10/05/2026").
$body='<div class="qsec"><h3>&sect;1811. Sales tax</h3><div class="qpar"><p>For sales occurring on or after May 2, 2018 and before October 1, 2019, the rate of tax is 5.5% on the value of all tangible personal property and taxable services, except the rate of tax is:</p></div>'
    .'<div class="qpar"><p>For sales occurring on or after October 1, 2019, the rate of tax is 5.5% on the value of all tangible personal property and taxable services, except the rate of tax is:</p><p>(1) Eight percent on the value of prepared food;</p></div></div>';
$sources=government_tax_sources();$source=$sources['ME'];$now=new DateTimeImmutable('2026-10-17 12:00:00 UTC');
$noNetwork=new class implements PaymentHttpTransport{public function request(string$method,string$url,array$headers,?string$body):array{throw new RuntimeException('Unexpected Maine fixture request.');}};
$adapter=government_tax_adapter_for($source);
$run=static fn(string$html,string$url):array=>$adapter($source,['body'=>$html,'bytes'=>strlen($html),'sha256'=>hash('sha256',$html),'official_url'=>$url],$now,$noNetwork);

maine_statute_check($source['data_url']===$statuteUrl,'the daily check does not read the Maine statute');
maine_statute_check(government_tax_source_url_is_official($statuteUrl),'legislature.maine.gov is not an approved official host');
maine_statute_check(government_tax_source_url_is_registered($source,$statuteUrl),'the Maine statute URL is not registered to the Maine source');
maine_statute_check(!government_tax_source_url_is_official('https://legislature.maine.gov.example.com/statutes/36/title36sec1811.html'),'a lookalike Maine host was accepted');

$artifact=$run($body,$statuteUrl);
maine_statute_check($artifact['rate_millionths']===[55000],'the current 5.5% period was not read from the statute');
maine_statute_check($artifact['rates'][0]['source_jurisdiction_id']==='state:ME','the Maine jurisdiction changed');
maine_statute_check(($artifact['shipping_rules'][0]['shipping_taxability']??null)==='exempt','the Maine shipping rule changed');
maine_statute_check(($artifact['product_rules'][0]['taxability_state']??null)==='taxable','the Maine artwork taxability rule is missing');

$changed=str_replace('October 1, 2019, the rate of tax is 5.5%','October 1, 2019, the rate of tax is 7.25%',$body);
maine_statute_check($run($changed,$statuteUrl)['rate_millionths']===[72500],'an enacted Maine rate change was not activated automatically');

$amended=str_replace('For sales occurring on or after October 1, 2019, the rate','For sales occurring on or after October 1, 2019 and before July 1, 2027, the rate',$body);
try{$run($amended,$statuteUrl);maine_statute_check(false,'a new Maine rate period was accepted without review');}
catch(GovernmentTaxImportException$exception){maine_statute_check($exception->safeCode()==='tax_source_rate_invalid','a new Maine rate period returned the wrong failure');}

try{$run($body,'https://legislature.maine.gov/statutes/36/title36sec1812.html');maine_statute_check(false,'an unregistered Maine statute section was accepted');}
catch(GovernmentTaxImportException$exception){maine_statute_check($exception->safeCode()==='tax_source_url_rejected','an unregistered Maine page returned the wrong failure');}

fwrite(STDOUT,"PASS: Maine reads its 5.5% general sales tax from 36 M.R.S. section 1811 and fails closed when the statute adds a new rate period.\n");
