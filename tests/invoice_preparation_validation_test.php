<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/artworks.php';
require dirname(__DIR__).'/public/app/invoice_details.php';
require dirname(__DIR__).'/public/app/invoice_preparation.php';
function check_preparation(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);echo "PASS: $message\n";}
$sale=['artwork_minor'=>100000,'shipping_minor'=>0,'tax_minor'=>13000];
$input=['sender_name'=>'Fixture Artist','sender_address'=>'123 Example Street','sender_country'=>'CA','buyer_tax_id'=>'BUYER-ID','supply_date'=>'2026-10-10','invoice_note'=>'Recorded supply','tax_rows'=>[
 ['label'=>'GST','base'=>'1000.00','rate'=>'5','amount'=>'50.00'],
 ['label'=>'PST','base'=>'1000,00','rate'=>'8','amount'=>'80,00'],
]];
$details=invoice_preparation_details($input,$sale);
check_preparation(count($details['tax_rows'])===2&&array_sum(array_column($details['tax_rows'],'tax_minor'))===13000,'Explicit overlapping GST/PST bases reconcile to the authoritative tax');
$invalid=[];
$bad=$input;$bad['tax_rows'][0]['rate']='';$invalid['Missing rate']=$bad;
$bad=$input;$bad['tax_rows'][0]['amount']='51.00';$invalid['Inconsistent rate/base/amount']=$bad;
$bad=$input;$bad['tax_rows']=[$input['tax_rows'][0]];$invalid['Rows do not sum to recorded tax']=$bad;
$bad=$input;$bad['tax_rows'][0]['base']='1,000.00';$invalid['Ambiguous thousands separator']=$bad;
$bad=$input;$bad['supply_date']='2026-02-30';$invalid['Invalid supply date']=$bad;
$bad=$input;$bad['tax_rows'][0]['base']='1001';$invalid['Base exceeds subtotal']=$bad;
$bad=$input;$bad['buyer_tax_id']=['nested'];$invalid['Non-text identity']=$bad;
foreach($invalid as $name=>$bad){try{invoice_preparation_details($bad,$sale);throw new RuntimeException('Accepted '.$name);}catch(InvalidArgumentException){check_preparation(true,$name.' rejected');}}
$zero=array_replace($input,['invoice_note'=>'Reverse charge','tax_rows'=>[['label'=>'VAT','treatment'=>'reverse-charge','base'=>'1000','amount'=>'0','rate'=>'']]]);
check_preparation(invoice_preparation_details($zero,array_replace($sale,['tax_minor'=>0]))['tax_rows'][0]['rate_millionths']===null,'Reverse charge records supplied wording and no fabricated rate');
$zero['invoice_note']='';try{invoice_preparation_details($zero,array_replace($sale,['tax_minor'=>0]));throw new RuntimeException('Missing wording accepted');}catch(InvalidArgumentException){check_preparation(true,'Exemption/reverse charge requires explicit wording');}
$round=array_replace($input,['tax_rows'=>[['label'=>'Tax','base'=>'0.10','rate'=>'5','amount'=>'0.01']]]);
check_preparation(invoice_preparation_details($round,['artwork_minor'=>10,'shipping_minor'=>0,'tax_minor'=>1])['tax_rows'][0]['tax_minor']===1,'Half-cent rounding verifies the supplied cent with integer arithmetic');
check_preparation(invoice_preparation_details([], $sale)['tax_rows']===[],'Artists may keep aggregate tax without invented detailed rows');
