<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
require dirname(__DIR__) . '/public/app/payment_providers/provider.php';
require dirname(__DIR__) . '/public/app/payment_department.php';

function checkout_check(bool $condition,string $message):void
{
    if($condition)return;
    fwrite(STDERR,"Payment checkout service failed: {$message}\n");
    exit(1);
}

$source=dirname(__DIR__).'/public/app/payment_checkout.php';
checkout_check(is_file($source),'the unified checkout service is missing');
require $source;

final class CheckoutStore implements PaymentCheckoutStore
{
    public ?array $checkout=null;
    public int $finalizations=0;
    public int $reconciliations=0;
    public bool $artworkAvailable=true;

    public function loadCheckout(int $studioId,string $checkoutId):?array{return is_array($this->checkout)&&$this->checkout['studio_id']===$studioId&&$this->checkout['checkout_id']===$checkoutId?$this->checkout:null;}
    public function loadCheckoutByIdempotency(int $studioId,string $idempotencyKey):?array
    {
        return is_array($this->checkout)&&$this->checkout['studio_id']===$studioId&&$this->checkout['idempotency_key']===$idempotencyKey?$this->checkout:null;
    }
    public function loadCheckoutForWebhook(string $provider,string $environment,string $candidate):?array{return$this->checkout;}
    public function createCheckout(array $checkout):void{$this->checkout=$checkout;}
    public function saveCheckout(array $checkout):void{$this->checkout=$checkout;}
    public function recordWebhookEvent(array $event):bool{return true;}
    public function markWebhookEvent(array $event,string $state,?string $failureCode,DateTimeImmutable $now):void{}
    public function finalizeCheckoutSale(array $checkout,array $providerTruth,DateTimeImmutable $now):array
    {
        if(!$this->artworkAvailable)return array_replace($checkout,['checkout_state'=>'paid_unfulfilled','payment_state'=>'confirmed','failure_code'=>'artwork_unavailable_at_confirmation']);
        if(!empty($this->checkout['sale_id']))return $this->checkout;
        $this->finalizations++;
        return $this->checkout=array_replace($checkout,['sale_id'=>91,'checkout_state'=>'completed','payment_state'=>'confirmed','paid_at'=>$now->format('Y-m-d H:i:s')]);
    }
    public function reconcileCheckoutAfterSale(array $checkout,array $providerTruth,DateTimeImmutable $now):array{$this->reconciliations++;return$this->checkout=array_replace($checkout,array_intersect_key($providerTruth,array_flip(['refund_state','dispute_state','provider_refund_reference'])));}
}

final class CheckoutAdapter implements PaymentProviderAdapter,PaymentCheckoutTruthAdapter
{
    public int $creates=0;
    public int $refreshes=0;
    public array $lastCheckout=[];
    public function __construct(public array $truth=['payment_state'=>'confirmed','provider_payment_reference'=>'pi_checkout_17','amount_minor'=>279500,'currency_code'=>'USD','buyer_name'=>'Collector Name','buyer_email'=>'collector@example.test','shipping_address'=>'must not persist']){}
    public function configurationStatus(string $environment):array{return['configured'=>$environment==='test'];}
    public function beginAuthorization(array $studio,string $environment,array $returnContext):array{return[];}
    public function completeAuthorization(array $callback):array{return[];}
    public function refreshReadiness(array $connection):array{return[];}
    public function beginSafeTest(array $connection,array $attempt):array{return[];}
    public function refreshSafeTest(array $attempt):array{return[];}
    public function createCheckout(array $connection,array $checkout):array{$this->creates++;$this->lastCheckout=$checkout;return['provider_checkout_reference'=>'cs_test_17','redirect_url'=>'https://www.sandbox.paypal.com/checkoutnow?token=cs_test_17','checkout_state'=>'pending'];}
    public function refreshCheckout(array $connection,array $checkout):array{$this->refreshes++;return$this->truth;}
    public function verifyAndNormalizeWebhook(string $rawBody,array $headers):array{return[];}
    public function revoke(array $connection):array{return[];}
}

final class PublicCheckoutStore implements PaymentDepartmentStore
{
    public function __construct(private array $preference, private array $connection) {}
    public function loadPreference(int $studioId): ?array { return $this->preference; }
    public function loadConnections(int $studioId,string $environment): array { return $environment==='live'?['paypal'=>$this->connection]:[]; }
    public function savePreference(array $preference,int $expectedVersion): void {}
    public function appendEvent(array $event): void {}
}

$now=new DateTimeImmutable('2026-08-31 23:00:00',new DateTimeZone('UTC'));
$artwork=['id'=>31,'studio_id'=>8,'inventory_id'=>'ST-0031','title'=>'Quiet Signal','price_minor'=>267000,'currency_code'=>'USD','record_status'=>'published','public_site_visible'=>1,'catalogue_status'=>'active','availability_status'=>'available','purchase_mode'=>'site','shipping_price_mode'=>'separate','shipping_charge_minor'=>12500,'shipping_terms_note'=>'Insured delivery'];
$preference=['studio_id'=>8,'selected_provider'=>'paypal','environment'=>'live','active_connection_id'=>21,'checkout_enabled'=>true,'currency_code'=>'USD'];
$connection=['id'=>21,'studio_id'=>8,'provider'=>'paypal','environment'=>'live','capabilities'=>['production_authorized'=>true],'lifecycle_state'=>'enabled','restriction_code'=>null,'evidence_expires_at'=>'2026-09-01 23:00:00','evidence_hash'=>str_repeat('a',64)];
$taxReady=['ready'=>true,'reason_code'=>'ready','seller_state'=>'CA','verified_at'=>'2026-08-31 22:55:00','source_version'=>'2026-Q3'];
$taxDecision=government_tax_snapshot(['address_line1'=>'100 Main Street','city'=>'Los Angeles','state_code'=>'CA','postal_code'=>'90012','country_code'=>'US'],267000,12500,19358,0,72500,'registered_destination_taxed',[41],'government-tax-v1:ca-v1:fine-art:shipping-exempt',['state:CA']);
checkout_check(($taxDecision['buyer_address_line1']??'')==='100 Main Street'&&($taxDecision['buyer_city']??'')==='Los Angeles'&&($taxDecision['buyer_postal_code']??'')==='90012','the checkout must retain the verified delivery address for fulfillment');
$zeroTaxDecision=government_tax_zero_quote(['address_line1'=>'100 Main Street','city'=>'New York','state_code'=>'NY','postal_code'=>'10001','country_code'=>'US'],267000,12500,'destination_not_registered');

$quote=payment_checkout_quote($artwork,$preference,$connection,false,$now,$taxReady);
checkout_check($quote['artwork_minor']===267000&&$quote['shipping_minor']===12500&&$quote['amount_minor']===279500&&$quote['currency_code']==='USD','checkout must disclose a server-side artwork, shipping and currency snapshot');
$taxedQuote=payment_checkout_quote($artwork,$preference,$connection,true,$now,$taxReady,$taxDecision);
checkout_check($taxedQuote['tax_minor']===19358&&$taxedQuote['amount_minor']===298858&&$taxedQuote['tax_snapshot_sha256']===$taxDecision['tax_snapshot_sha256'],'checkout must freeze the canonical tax result into the provider total');

$storedPreference=$preference;
unset($storedPreference['environment']);
checkout_check(payment_checkout_public_is_enabled(new PublicCheckoutStore($storedPreference,$connection),8,$artwork,false,$now,$taxReady),'public eligibility must attach the selected connection environment before quoting');
checkout_check(payment_checkout_public_is_enabled(new PublicCheckoutStore($storedPreference,$connection),8,$artwork,false,$now,$taxReady),'An enabled preference with the actual saved test-passed connection must allow checkout');
checkout_check(!payment_checkout_public_is_enabled(new PublicCheckoutStore(array_replace($storedPreference,['checkout_enabled'=>false]),$connection),8,$artwork,false,$now,$taxReady),'A passed test alone must never enable checkout');
checkout_check(!payment_checkout_public_is_enabled(new PublicCheckoutStore($storedPreference,$connection),8,$artwork,false,$now),'public eligibility must stay closed until the studio tax location is verified');

foreach([
    [array_replace($artwork,['is_sample'=>1]),$preference,$connection,false,'sample work'],
    [array_replace($artwork,['availability_status'=>'sold']),$preference,$connection,false,'sold work'],
    [array_replace($artwork,['shipping_price_mode'=>'not_set']),$preference,$connection,false,'unknown shipping'],
    [$artwork,$preference,array_replace($connection,['lifecycle_state'=>'restricted']),false,'restricted connection'],
    [$artwork,array_replace($preference,['selected_provider'=>'no_checkout','checkout_enabled'=>false]),$connection,false,'No checkout'],
] as [$badArtwork,$badPreference,$badConnection,$tax,$label]){
    $blocked=false;try{payment_checkout_quote($badArtwork,$badPreference,$badConnection,$tax,$now,$taxReady);}catch(InvalidArgumentException){$blocked=true;}
    checkout_check($blocked,$label.' must fail closed before provider use');
}

foreach ([
    [],
    ['ready'=>false,'reason_code'=>'business_address_needed'],
    ['ready'=>false,'reason_code'=>'address_verification_needed'],
    ['ready'=>false,'reason_code'=>'address_verification_stale'],
    ['ready'=>false,'reason_code'=>'address_verification_failed'],
    ['ready'=>false,'reason_code'=>'government_tax_data_needed'],
] as $blockedTax) {
    $blocked=false;try{payment_checkout_quote($artwork,$preference,$connection,false,$now,$blockedTax);}catch(InvalidArgumentException){$blocked=true;}
    checkout_check($blocked,'checkout started without current seller tax evidence');
}

$store=new CheckoutStore();$adapter=new CheckoutAdapter();$request=str_repeat('b',32);
$started=payment_checkout_begin($store,$adapter,$artwork,$preference,$connection,false,$request,$now,['success_url'=>'https://studio.example.com/?page=payment-checkout-return','cancel_url'=>'https://studio.example.com/?page=public-artwork&id=31','webhook_url'=>'https://studio.example.com/?page=payment-webhook-stripe','allowed_redirect_hosts'=>['www.sandbox.paypal.com']],$taxReady,$zeroTaxDecision);
checkout_check($adapter->creates===1&&$started['provider_checkout_reference']==='cs_test_17'&&$started['redirect_url']==='https://www.sandbox.paypal.com/checkoutnow?token=cs_test_17','a valid snapshot must create one hosted checkout');
checkout_check(($adapter->lastCheckout['tax_snapshot_sha256']??'')===$started['tax_snapshot_sha256'],'the immutable tax snapshot identity must be sent with the exact provider total');
checkout_check(array_key_exists('provider_refund_reference',$started),'New checkout binds its nullable refund column');
$same=payment_checkout_begin($store,$adapter,$artwork,$preference,$connection,false,$request,$now->modify('+1 minute'),['allowed_redirect_hosts'=>['www.sandbox.paypal.com']],$taxReady,$zeroTaxDecision);
checkout_check($same['checkout_id']===$started['checkout_id']&&$adapter->creates===1,'duplicate public submits must resume one idempotent checkout intent');

$returned=payment_checkout_browser_return($started);
checkout_check(empty($returned['sale_id'])&&$returned['checkout_state']==='pending'&&$store->finalizations===0,'a browser success return must never create a sale');

$event=['provider'=>'paypal','environment'=>'test','signature_verified'=>true,'resource_reference'=>'cs_test_17','external_event_id'=>'evt_17'];
$completed=payment_checkout_refresh_from_provider($store,$adapter,$connection,$started,$now->modify('+3 minutes'));
checkout_check($completed['sale_id']===91&&$store->finalizations===1&&$adapter->refreshes===1,'signed evidence plus a fresh provider read must create the sale exactly once');
checkout_check(array_intersect_key($completed,array_flip(['buyer_name','buyer_email']))===[],'buyer contact details must not be copied into the checkout receipt');
$again=payment_checkout_refresh_from_provider($store,$adapter,$connection,$completed,$now->modify('+4 minutes'));
checkout_check($again['sale_id']===91&&$store->finalizations===1&&$store->reconciliations===1,'later verified webhook delivery must reconcile the existing sale without creating another sale or payment');

$adapter->truth=['payment_state'=>'confirmed','provider_payment_reference'=>'pi_checkout_17','amount_minor'=>279500,'currency_code'=>'USD','provider_refund_reference'=>'re_checkout_17','refund_state'=>'confirmed','refunded_minor'=>279500,'dispute_state'=>'none'];
$refunded=payment_checkout_refresh_from_provider($store,$adapter,$connection,$again,$now->modify('+5 minutes'));
checkout_check($refunded['refund_state']==='confirmed'&&$refunded['provider_refund_reference']==='re_checkout_17'&&$store->finalizations===1&&$store->reconciliations===2,'verified refund truth must update the existing checkout instead of creating another sale');
$adapter->truth=['payment_state'=>'confirmed','provider_payment_reference'=>'pi_checkout_17','amount_minor'=>279500,'currency_code'=>'USD','refund_state'=>'confirmed','refunded_minor'=>279500,'dispute_state'=>'open'];
$disputed=payment_checkout_refresh_from_provider($store,$adapter,$connection,$refunded,$now->modify('+6 minutes'));
checkout_check($disputed['dispute_state']==='open'&&$store->finalizations===1,'verified dispute truth must remain attached to the existing checkout');

$raceStore=new CheckoutStore();$raceStore->artworkAvailable=false;$raceStore->checkout=$started;
$race=payment_checkout_refresh_from_provider($raceStore,new CheckoutAdapter(),$connection,$started,$now->modify('+7 minutes'));
checkout_check($race['checkout_state']==='paid_unfulfilled'&&empty($race['sale_id']),'a sold/reserved race must retain paid evidence without creating a second sale');

$wrongStore=new CheckoutStore();$wrongStore->checkout=$started;$wrongAdapter=new CheckoutAdapter(['payment_state'=>'confirmed','provider_payment_reference'=>'pi_checkout_18','amount_minor'=>100,'currency_code'=>'USD']);$wrong=false;
try{payment_checkout_refresh_from_provider($wrongStore,$wrongAdapter,$connection,$started,$now->modify('+8 minutes'));}catch(RuntimeException){$wrong=true;}
checkout_check($wrong&&$wrongStore->finalizations===0,'an underpaid or currency-mismatched provider result must never create a sale');

fwrite(STDOUT,"PASS: public checkout snapshots server truth, deduplicates intent creation, rejects browser-only success and finalizes one sale from signed provider evidence.\n");

$recoveryStore=new CheckoutStore();$recoveryAdapter=new CheckoutAdapter();
$recovered=payment_checkout_refresh_from_provider($recoveryStore,$recoveryAdapter,$connection,$started,$now);
checkout_check($recovered['sale_id']===91&&$recoveryAdapter->refreshes===1,'server-owned checkout recovery must consult authenticated provider truth');
$wrongConnection=$connection;$wrongConnection['studio_id']=99999;$blocked=false;
try{payment_checkout_refresh_from_provider($recoveryStore,$recoveryAdapter,$wrongConnection,$started,$now);}catch(InvalidArgumentException){$blocked=true;}
checkout_check($blocked&&$recoveryAdapter->refreshes===1,'recovery must reject a different studio before provider use');
