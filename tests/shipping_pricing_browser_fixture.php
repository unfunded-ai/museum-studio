<?php
// Local-only browser fixture for the actual shipping form/renderer. Not deployed.
declare(strict_types=1);
if(!in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'],true)){http_response_code(403);exit;}
define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/artworks.php';
require dirname(__DIR__).'/public/app/shipping_pricing.php';
session_start();
function h(mixed $v): string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function field_help(string $v,string $label=''): string{return '<span class="help-dot" title="'.h($v).'" data-help-label="'.h($label).'">?</span>';}
function studio_setting(int $id,string $key,mixed $default=null): mixed{return $default;}
$work=$_SESSION['shipping_fixture']??['studio_id'=>1,'price_minor'=>100000,'currency_code'=>'USD','shipping_cost_minor'=>7300,'shipping_price_mode'=>'studio'];
$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    try{$terms=shipping_pricing_input($_POST,$work);$work=array_replace($work,['shipping_price_mode'=>$terms['mode'],'shipping_charge_minor'=>$terms['charge_minor'],'shipping_terms_note'=>$terms['note']]);$_SESSION['shipping_fixture']=$work;}
    catch(InvalidArgumentException $e){$error=$e->getMessage();}
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Shipping pricing test</title><link rel="stylesheet" href="/public/assets/app.css"><link rel="stylesheet" href="/public/assets/record-tabs.css"></head><body><main style="max-width:960px;margin:32px auto;padding:0 20px"><h1>Shipping pricing test</h1><p>Local test fixture · artwork price $1,000.00 · private shipping estimate $73.00</p><?php if($error!==''):?><p role="alert"><?=h($error)?></p><?php endif?><form class="record-tab-form" method="post"><?php render_shipping_pricing_fields($work);?><button class="record-save" type="submit">Save price</button></form><section aria-label="Collector view" class="record-panel"><h2>Collector view</h2><strong>$1,000.00</strong><?php render_shipping_pricing_summary($work);?></section></main></body></html>
