<?php
declare(strict_types=1);
// Synthetic settings only: no database or provider calls.
$shippingSettings=[8=>['shipping_included'=>true],9=>['shipping_mode'=>'Ask me for a quote']];
function studio_setting(int $studioId,string $key,mixed $default=null):mixed {
    global $shippingSettings;
    return $shippingSettings[$studioId][$key]??$default;
}
define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/payment_checkout.php';
function checkout_check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$now=new DateTimeImmutable('2026-09-25 12:00:00',new DateTimeZone('UTC'));
$artwork=['id'=>31,'studio_id'=>8,'title'=>'Synthetic work','price_minor'=>100,'currency_code'=>'USD','record_status'=>'published','public_site_visible'=>1,'catalogue_status'=>'active','availability_status'=>'available','purchase_mode'=>'site'];
$preference=['studio_id'=>8,'selected_provider'=>'paypal','environment'=>'live','active_connection_id'=>21,'checkout_enabled'=>true,'currency_code'=>'USD'];
$connection=['id'=>21,'studio_id'=>8,'provider'=>'paypal','environment'=>'live','capabilities'=>['production_authorized'=>true],'lifecycle_state'=>'enabled','restriction_code'=>null,'evidence_expires_at'=>'2026-09-26 12:00:00','evidence_hash'=>str_repeat('a',64)];
$taxReady=['ready'=>true,'reason_code'=>'ready'];
$inherited=array_replace($artwork,['shipping_price_mode'=>'studio','shipping_charge_minor'=>null]);
$quote=payment_checkout_quote($inherited,$preference,$connection,false,$now,$taxReady);
checkout_check($quote['shipping_minor']===0&&$quote['shipping_price_mode']==='included'&&$quote['amount_minor']===$artwork['price_minor'],'Studio-included shipping must produce a zero-shipping checkout snapshot');
checkout_check(payment_checkout_shipping_minor($inherited)===0,'delivery tax calculation must resolve the same Studio shipping default');
$shippingSettings[8]['shipping_mode']='Ask me for a quote';
$blocked=false;try{payment_checkout_quote($inherited,$preference,$connection,false,$now,$taxReady);}catch(InvalidArgumentException){$blocked=true;}
checkout_check($blocked,'quoted Studio shipping must still refuse checkout');
checkout_check(payment_checkout_shipping_minor(array_replace($inherited,['shipping_price_mode'=>'included']))===0,'explicit included shipping overrides Studio quote default');
checkout_check(payment_checkout_shipping_minor(array_replace($inherited,['shipping_price_mode'=>'separate','shipping_charge_minor'=>4500]))===4500,'explicit buyer shipping price overrides Studio default');
foreach([['shipping_price_mode'=>'not_set'],['shipping_price_mode'=>'separate','shipping_charge_minor'=>-1],['shipping_price_mode'=>'separate','shipping_charge_minor'=>null]] as $bad){
    $blocked=false;try{payment_checkout_shipping_minor(array_replace($inherited,$bad));}catch(InvalidArgumentException){$blocked=true;}
    checkout_check($blocked,'unknown or invalid shipping must remain blocked');
}
$shippingSettings[8]['shipping_mode']='Included in the price';
checkout_check(payment_checkout_shipping_minor($inherited)===0,'explicit Studio included setting is honored');
$blocked=false;try{payment_checkout_shipping_minor(array_replace($inherited,['studio_id'=>9]));}catch(InvalidArgumentException){$blocked=true;}
checkout_check($blocked,'shipping defaults are read for the artwork studio only');
fwrite(STDOUT,"PASS: inherited shipping, explicit overrides, invalid prices and studio isolation.\n");
