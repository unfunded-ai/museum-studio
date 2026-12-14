<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__.'/sample_media_provenance.php';
require_once __DIR__.'/shipping_pricing.php';

require_once __DIR__.'/tax/government_tax_engine.php';
require_once __DIR__.'/payment_provider_factory.php';
require_once __DIR__.'/tax/studio_tax_service.php';

interface PaymentCheckoutStore
{
    public function loadCheckout(int $studioId,string $checkoutId):?array;
    public function loadCheckoutByIdempotency(int $studioId,string $idempotencyKey):?array;
    public function createCheckout(array $checkout):void;
    public function saveCheckout(array $checkout):void;
    public function finalizeCheckoutSale(array $checkout,array $providerTruth,DateTimeImmutable $now):array;
    public function reconcileCheckoutAfterSale(array $checkout,array $providerTruth,DateTimeImmutable $now):array;
}

/** @return array<string,mixed> */
/** @return array{tax_profile_ready:bool,tax_profile_reason:string} */
function payment_checkout_tax_readiness_view(array $readiness):array
{
    $reason=trim((string)($readiness['reason_code']??''));
    $ready=!empty($readiness['ready'])&&$reason==='ready';
    return['tax_profile_ready'=>$ready,'tax_profile_reason'=>$ready?'ready':($reason!==''?$reason:'government_tax_data_needed')];
}

function payment_checkout_tax_ready(array $readiness):bool
{
    return payment_checkout_tax_readiness_view($readiness)['tax_profile_ready'];
}

function payment_checkout_shipping_terms(array $artwork):array
{
    $mode=(string)($artwork['shipping_price_mode']??'not_set');
    if($mode==='studio'){
        // The shipping price list (issue #686): the delivery country picks the area, the size picks the row.
        $destination=strtoupper(trim((string)($artwork['shipping_destination_country']??'')));
        if($destination!==''){
            $terms=artwork_shipping_for_destination($artwork,$destination);
            if($terms['mode']==='ask')throw new ShippingAskMeException(shipping_ask_me_line((string)($artwork['shipping_artist_name']??''),$destination));
            return ['mode'=>$terms['mode'],'charge_minor'=>(int)$terms['charge_minor']];
        }
        // Before an address: checkout is open when at least one area has a price, the artist's own area first.
        foreach(artwork_shipping_by_area($artwork) as $cell){
            if($cell==='free')return ['mode'=>'included','charge_minor'=>0];
            if(is_int($cell))return ['mode'=>'separate','charge_minor'=>$cell];
        }
    }
    if($mode==='included')return ['mode'=>'included','charge_minor'=>0];
    if($mode==='separate'&&isset($artwork['shipping_charge_minor'])&&(int)$artwork['shipping_charge_minor']>=0)return ['mode'=>'separate','charge_minor'=>(int)$artwork['shipping_charge_minor']];
    throw new InvalidArgumentException('Set a fixed buyer shipping price or include shipping before enabling checkout for this artwork.');
}

function payment_checkout_shipping_minor(array $artwork):int
{
    return payment_checkout_shipping_terms($artwork)['charge_minor'];
}

function payment_checkout_quote(array $artwork,array $preference,array $connection,bool $collectTax,DateTimeImmutable $now,array $taxReadiness=[],?array $taxDecision=null):array
{
    $studioId=(int)($artwork['studio_id']??0);$provider=(string)($connection['provider']??'');$currency=strtoupper((string)($artwork['currency_code']??''));
    if(demo_studio_requires_test($studioId))throw new InvalidArgumentException('A demo studio does not take real payments.');
    if(sample_artwork_is_sample($artwork)||$studioId<1||(int)($artwork['id']??0)<1
        ||(string)($artwork['record_status']??'')!=='published'||(int)($artwork['public_site_visible']??0)!==1
        ||(string)($artwork['catalogue_status']??'')!=='active'||(string)($artwork['availability_status']??'')!=='available'
        ||(string)($artwork['purchase_mode']??'site')!=='site'||(int)($artwork['price_minor']??0)<1
        ||preg_match('/^[A-Z]{3}$/',$currency)!==1)throw new InvalidArgumentException('This artwork is not available for checkout.');
    // A work out on rental stays for sale, by inquiry only, until it is back (owner decision, 15 October 2026).
    if(function_exists('studio_artwork_open_rental')&&(string)(studio_artwork_open_rental($studioId,(int)$artwork['id'])['status']??'')==='out')throw new InvalidArgumentException('This artwork is on loan until it returns. Ask the artist about it instead.');
    if((int)($preference['studio_id']??0)!==$studioId||(string)($preference['selected_provider']??'')!==$provider
        ||$provider===''||$provider==='no_checkout'||(string)($preference['environment']??'')!==(string)($connection['environment']??'')
        ||(int)($preference['active_connection_id']??0)!==(int)($connection['id']??-1)||empty($preference['checkout_enabled'])
        ||strtoupper((string)($preference['currency_code']??''))!==$currency)throw new InvalidArgumentException('Checkout is not enabled for this artwork.');
    if(($connection['environment']??'')!=='live'||empty($connection['capabilities']['production_authorized']))throw new InvalidArgumentException('The PayPal connection is not ready.');
    if((int)($connection['studio_id']??0)!==$studioId||(string)($connection['lifecycle_state']??'')!=='enabled'
        ||trim((string)($connection['restriction_code']??''))!==''||preg_match('/^[a-f0-9]{64}$/',(string)($connection['evidence_hash']??''))!==1)throw new InvalidArgumentException('The payment connection is not ready for checkout.');
    if(!payment_checkout_tax_ready($taxReadiness))throw new InvalidArgumentException('Complete and verify Business & tax location under Settings before checkout.');
    $shippingTerms=payment_checkout_shipping_terms($artwork);
    $shippingMode=$shippingTerms['mode'];
    $shipping=$shippingTerms['charge_minor'];
    $artworkMinor=(int)$artwork['price_minor'];
    if($taxDecision===null){
        if($collectTax)throw new InvalidArgumentException('Enter the delivery address so Museum.Studio can calculate tax before payment.');
        $legacyJson=json_encode(['snapshot_version'=>'government-tax-v1','tax_reason_code'=>'collection_disabled','artwork_minor'=>$artworkMinor,'shipping_minor'=>$shipping,'tax_minor'=>0,'amount_minor'=>$artworkMinor+$shipping],JSON_THROW_ON_ERROR);
        $taxDecision=['buyer_country_code'=>'US','buyer_state_code'=>null,'buyer_address_line1'=>'','buyer_city'=>'','buyer_postal_code'=>'','buyer_postal_fingerprint'=>hash('sha256','collection-disabled'),'artwork_tax_minor'=>0,'shipping_tax_minor'=>0,'tax_rate_millionths'=>0,'tax_reason_code'=>'collection_disabled','tax_rule_version'=>'government-tax-v1','tax_source_version_ids_json'=>'[]','tax_snapshot_json'=>$legacyJson,'tax_snapshot_sha256'=>hash('sha256',$legacyJson),'tax_minor'=>0,'amount_minor'=>$artworkMinor+$shipping];
    }
    foreach(['buyer_country_code','buyer_address_line1','buyer_city','buyer_postal_code','buyer_postal_fingerprint','artwork_tax_minor','shipping_tax_minor','tax_rate_millionths','tax_reason_code','tax_rule_version','tax_source_version_ids_json','tax_snapshot_json','tax_snapshot_sha256','tax_minor','amount_minor']as$field)if(!array_key_exists($field,$taxDecision))throw new InvalidArgumentException('The tax calculation is incomplete. Nothing was charged.');
    // A studio abroad: the shown price already includes the artist's tax (issue #676). The record
    // keeps the price without it plus the tax inside, so the total is still what the buyer pays.
    if(!empty($taxDecision['price_includes_tax'])){
        if((int)($taxDecision['listed_artwork_minor']??-1)!==$artworkMinor||(int)($taxDecision['listed_shipping_minor']??-1)!==$shipping)throw new InvalidArgumentException('The tax calculation does not match this checkout. Nothing was charged.');
        $artworkMinor=(int)$taxDecision['artwork_minor'];$shipping=(int)$taxDecision['shipping_minor'];
    }
    if((int)$taxDecision['amount_minor']!==$artworkMinor+$shipping+(int)$taxDecision['tax_minor']||(int)$taxDecision['tax_minor']!==(int)$taxDecision['artwork_tax_minor']+(int)$taxDecision['shipping_tax_minor']||hash('sha256',(string)$taxDecision['tax_snapshot_json'])!==(string)$taxDecision['tax_snapshot_sha256'])throw new InvalidArgumentException('The tax calculation does not match this checkout. Nothing was charged.');
    if(trim((string)$taxDecision['buyer_address_line1'])!==''){$boundAddress=government_tax_normalize_delivery_address(['address_line1'=>$taxDecision['buyer_address_line1'],'city'=>$taxDecision['buyer_city'],'state_code'=>$taxDecision['buyer_state_code']??'','postal_code'=>$taxDecision['buyer_postal_code'],'country_code'=>$taxDecision['buyer_country_code']]);if(!hash_equals((string)$taxDecision['buyer_postal_fingerprint'],government_tax_delivery_fingerprint($boundAddress)))throw new InvalidArgumentException('The delivery address does not match the tax calculation. Nothing was charged.');}
    $taxFields=array_intersect_key($taxDecision,array_flip(['buyer_country_code','buyer_state_code','buyer_address_line1','buyer_city','buyer_postal_code','buyer_postal_fingerprint','artwork_tax_minor','shipping_tax_minor','tax_rate_millionths','tax_reason_code','tax_rule_version','tax_source_version_ids_json','tax_snapshot_json','tax_snapshot_sha256','tax_minor','amount_minor']));
    return array_replace(['studio_id'=>$studioId,'artwork_id'=>(int)$artwork['id'],'inventory_id'=>payment_checkout_truncate((string)($artwork['inventory_id']??''),40),'item_title'=>payment_checkout_truncate(trim((string)($artwork['title']??'Artwork')),255),'artwork_minor'=>$artworkMinor,'shipping_minor'=>$shipping,'shipping_price_mode'=>$shippingMode,'shipping_terms_note'=>payment_checkout_truncate(trim((string)($artwork['shipping_terms_note']??'')),1000),'currency_code'=>$currency,'provider'=>$provider,'connection_id'=>(int)$connection['id'],'environment'=>(string)$connection['environment'],'connection_evidence_hash'=>(string)$connection['evidence_hash']],!empty($artwork['private_price_id'])?['private_price_id'=>(int)$artwork['private_price_id']]:[],$taxFields);
}

/** @return array<string,mixed> */
function payment_checkout_begin(PaymentCheckoutStore $store,PaymentProviderAdapter $adapter,array $artwork,array $preference,array $connection,bool $collectTax,string $requestToken,DateTimeImmutable $now,array $providerContext,array $taxReadiness=[],?array $taxDecision=null):array
{
    if(preg_match('/^[a-f0-9]{32,128}$/',$requestToken)!==1)throw new InvalidArgumentException('The checkout request expired. Reload the artwork page and try again.');
    $quote=payment_checkout_quote($artwork,$preference,$connection,$collectTax,$now,$taxReadiness,$taxDecision);
    if(trim((string)$quote['buyer_address_line1'])===''||trim((string)$quote['buyer_city'])===''||trim((string)$quote['buyer_postal_code'])==='')throw new InvalidArgumentException('Enter the complete delivery address before checkout.');
    $idempotency='studio-checkout-'.hash('sha256',$quote['studio_id'].':'.$quote['artwork_id'].':'.$quote['connection_id'].':'.$requestToken);
    $existing=$store->loadCheckoutByIdempotency((int)$quote['studio_id'],$idempotency);
    if(is_array($existing)&&($existing['failure_code']??null)!=='provider_start_failed'){$existing['redirect_url']=payment_checkout_validate_redirect((string)($existing['provider_redirect_url']??$existing['redirect_url']??''),(array)($providerContext['allowed_redirect_hosts']??[]));return$existing;}
    $stamp=$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $checkout=$existing??array_replace($quote,[
        'checkout_id'=>bin2hex(random_bytes(16)),'idempotency_key'=>$idempotency,'provider_checkout_reference'=>null,'provider_redirect_url'=>null,'provider_payment_reference'=>null,'provider_refund_reference'=>null,
        'checkout_state'=>'created','payment_state'=>'pending','refund_state'=>'not_started','dispute_state'=>'none','failure_code'=>null,'sale_id'=>null,
        'expires_at'=>$now->setTimezone(new DateTimeZone('UTC'))->modify('+30 minutes')->format('Y-m-d H:i:s'),'paid_at'=>null,'refunded_at'=>null,'created_at'=>$stamp,'updated_at'=>$stamp,
    ]);
    if($existing===null)$store->createCheckout($checkout);
    try{
        $result=$adapter->createCheckout($connection,array_replace($checkout,$providerContext));
        $reference=trim((string)($result['provider_checkout_reference']??''));if($reference===''||strlen($reference)>191)throw new RuntimeException('The provider returned incomplete checkout evidence.');
        $redirect=payment_checkout_validate_redirect((string)($result['redirect_url']??''),(array)($providerContext['allowed_redirect_hosts']??[]));
        $checkout['provider_checkout_reference']=$reference;$checkout['provider_redirect_url']=$redirect;$checkout['redirect_url']=$redirect;$checkout['checkout_state']='pending';$checkout['failure_code']=null;$checkout['updated_at']=$stamp;$store->saveCheckout($checkout);return$checkout;
    }catch(Throwable$fault){$checkout['failure_code']='provider_start_failed';$checkout['updated_at']=$stamp;$store->saveCheckout($checkout);throw$fault;}
}

function payment_checkout_validate_redirect(string $url,array $allowedHosts):string
{
    $parts=parse_url($url);$host=strtolower((string)($parts['host']??''));$allowed=array_map(static fn(mixed$v):string=>strtolower(trim((string)$v)),$allowedHosts);
    if(($parts['scheme']??'')!=='https'||$host===''||!in_array($host,$allowed,true)||isset($parts['user'],$parts['pass'],$parts['fragment']))throw new RuntimeException('The provider returned an unsafe checkout address.');
    return$url;
}

/** @return array<string,mixed> */
function payment_checkout_browser_return(array $checkout):array
{
    $checkout['needs_provider_refresh']=true;return$checkout;
}

/** Recover a server-owned checkout using authenticated provider truth, never browser payment claims. */
function payment_checkout_refresh_from_provider(PaymentCheckoutStore $store,PaymentCheckoutTruthAdapter $adapter,array $connection,array $checkout,DateTimeImmutable $now):array
{
    if((int)($connection['id']??0)!==(int)($checkout['connection_id']??-1)||(int)($connection['studio_id']??0)!==(int)($checkout['studio_id']??-1)
        ||(string)($connection['provider']??'')!==(string)($checkout['provider']??'')||(string)($connection['environment']??'')!==(string)($checkout['environment']??''))throw new InvalidArgumentException('The checkout connection evidence does not match.');
    $truth=payment_checkout_normalize_provider_truth($adapter->refreshCheckout($connection,$checkout));
    if((int)($truth['amount_minor']??-1)!==(int)$checkout['amount_minor']||strtoupper((string)($truth['currency_code']??''))!==(string)$checkout['currency_code'])throw new RuntimeException('The provider payment amount or currency does not match the checkout snapshot.');
    $checkout['provider_payment_reference']=$truth['provider_payment_reference']??$checkout['provider_payment_reference']??null;
    $checkout['payment_state']=$truth['payment_state'];$checkout['updated_at']=$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    if(!empty($checkout['sale_id']))return$store->reconcileCheckoutAfterSale($checkout,$truth,$now->setTimezone(new DateTimeZone('UTC')));
    if($truth['payment_state']!=='confirmed'){$checkout['checkout_state']=match($truth['payment_state']){'failed'=>'failed','cancelled'=>'cancelled','expired'=>'expired',default=>'pending'};$store->saveCheckout($checkout);return$checkout;}
    $finalized=$store->finalizeCheckoutSale($checkout,$truth,$now->setTimezone(new DateTimeZone('UTC')));
    // The collector's "thank you, here is what happens next". Once per sale, and a mail fault never undoes a payment.
    if(!empty($finalized['sale_id'])&&function_exists('message_on_sale_paid')){try{message_on_sale_paid((int)$finalized['studio_id'],(int)$finalized['sale_id']);}catch(Throwable$mailFault){error_log('Thank you email error: '.$mailFault->getMessage());}}
    return$finalized;
}

/**
 * A buyer who pays at PayPal but never comes back leaves a checkout waiting. PayPal does not take the money
 * until this app captures the approved order, so nothing is charged until we ask. This asks PayPal about each
 * waiting checkout (never the browser), captures an approved order, records the sale only if PayPal confirms it,
 * and closes checkouts that were never approved. The artwork is never held by a waiting checkout.
 * Returns how many checkouts it looked at. A PayPal fault is logged by class only and never stops the caller.
 */
function payment_checkout_recover_pending(PdoPaymentDepartmentStore $store,int $studioId,?int $artworkId,DateTimeImmutable $now,int $limit=5,?PaymentHttpTransport $http=null):int
{
    $looked=0;
    try{
        $store->expireStaleCheckouts($studioId,$now,3*3600);
        foreach($store->loadRecoverableCheckouts($studioId,$artworkId,$now,120,3*3600,$limit) as $checkout){
            $looked++;
            try{
                $connection=$store->loadConnections($studioId,(string)$checkout['environment'])[(string)$checkout['provider']]??null;
                if(!is_array($connection)||(int)$connection['id']!==(int)$checkout['connection_id']||(string)$connection['lifecycle_state']!=='enabled')continue;
                $connection=payment_recovery_hydrate_connection($store,$connection,false);$adapter=payment_adapter_for_saved_connection($connection,$http);
                $returned=payment_checkout_refresh_from_provider($store,$adapter,$connection,$checkout,$now);
                if(function_exists('studio_tax_service_reconcile'))studio_tax_service_reconcile(db(),$returned);
            }catch(Throwable $fault){error_log('Pending checkout recovery failed for studio '.$studioId.': '.get_class($fault));}
        }
    }catch(Throwable $fault){error_log('Pending checkout recovery stopped for studio '.$studioId.': '.get_class($fault));}
    return $looked;
}

/** @return array<string,mixed> */
function payment_checkout_normalize_provider_truth(array $result):array
{
    $state=(string)($result['payment_state']??'');if(!in_array($state,['pending','confirmed','failed','cancelled','expired'],true))throw new RuntimeException('The provider returned invalid checkout state.');
    $normalized=['payment_state'=>$state,'provider_payment_reference'=>isset($result['provider_payment_reference'])?trim((string)$result['provider_payment_reference']):null,'amount_minor'=>(int)($result['amount_minor']??-1),'currency_code'=>strtoupper(trim((string)($result['currency_code']??'')))];
    if(is_array($result['provider_tax_receipt']??null))$normalized['provider_tax_receipt']=$result['provider_tax_receipt'];
    if($normalized['provider_payment_reference']!==null&&strlen($normalized['provider_payment_reference'])>191)throw new RuntimeException('The provider returned an invalid payment reference.');
    if(array_key_exists('provider_refund_reference',$result)){$reference=trim((string)$result['provider_refund_reference']);$normalized['provider_refund_reference']=$reference!==''?$reference:null;if($reference!==''&&strlen($reference)>191)throw new RuntimeException('The provider returned an invalid refund reference.');}
    if(array_key_exists('refund_state',$result)){$refund=(string)$result['refund_state'];if(!in_array($refund,['not_started','pending','partial','confirmed','failed'],true))throw new RuntimeException('The provider returned invalid refund state.');$normalized['refund_state']=$refund;}
    if(array_key_exists('refunded_minor',$result)){$refunded=(int)$result['refunded_minor'];if($refunded<0)throw new RuntimeException('The provider returned an invalid refunded amount.');$normalized['refunded_minor']=$refunded;}
    if(array_key_exists('dispute_state',$result)){$dispute=(string)$result['dispute_state'];if(!in_array($dispute,['none','open','won','lost'],true))throw new RuntimeException('The provider returned invalid dispute state.');$normalized['dispute_state']=$dispute;}
    $name=trim((string)($result['buyer_name']??''));$email=strtolower(trim((string)($result['buyer_email']??'')));
    if($name!=='')$normalized['buyer_name']=payment_checkout_truncate($name,255);
    if($email!==''&&filter_var($email,FILTER_VALIDATE_EMAIL)!==false)$normalized['buyer_email']=payment_checkout_truncate($email,254);
    return$normalized;
}

function payment_checkout_truncate(string $value,int $length):string
{
    return function_exists('mb_substr')?mb_substr($value,0,$length):substr($value,0,$length);
}

function payment_checkout_uuid():string
{
    $bytes=random_bytes(16);$bytes[6]=chr((ord($bytes[6])&0x0f)|0x40);$bytes[8]=chr((ord($bytes[8])&0x3f)|0x80);$hex=bin2hex($bytes);return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
}

function payment_checkout_allowed_redirect_hosts(string $provider,array $connection):array
{
    return $provider==='paypal'?['www.paypal.com']:[];
}

function payment_checkout_public_artwork_url(string $studioSlug,int $artworkId,array $extra=[]):string
{
    // A collector lands on the artist's website page for the work (/work/<name>), which is the plain address of this install.
    try{
        $q=db()->prepare('SELECT a.slug FROM artworks a JOIN studios s ON s.id=a.studio_id WHERE a.id=? AND s.slug=?');$q->execute([$artworkId,$studioSlug]);$row=$q->fetch(PDO::FETCH_ASSOC);
        $first=(int)db()->query("SELECT id FROM studios WHERE status='active' AND account_kind='artist' ORDER BY id LIMIT 1")->fetchColumn();
        $own=db()->prepare('SELECT 1 FROM studios WHERE slug=? AND id=?');$own->execute([$studioSlug,$first]);
        if($row&&$own->fetchColumn())return website_url('artwork',$extra,trim((string)$row['slug']),$artworkId);
    }catch(Throwable){/* fall back to the studio address below */}
    return url('public-artwork',['studio'=>$studioSlug,'id'=>$artworkId]+$extra);
}

/** Attach the environment selected by the authoritative connection to a stored preference. */
function payment_checkout_preference_for_connection(array $preference,array $connection):array
{
    $environment=(string)($connection['environment']??'');
    if(!in_array($environment,['test','live'],true))throw new InvalidArgumentException('The payment connection environment is unavailable.');
    $preference['environment']=$environment;
    return$preference;
}

/**
 * Why the Buy button closed, in one server log line (issue #1017), named like the
 * demo-checkout check names its conditions. Never keys, account references, emails
 * or names. At most one line a minute per studio and condition. Always returns false.
 * Silent for a studio that is not trying to sell (plan, switches, no payment company:
 * the gate returns false before calling this) and for a work that is not for sale.
 */
function payment_checkout_gate_closed(int $studioId,?array $artwork,string $condition,?Throwable $error=null):bool
{
    static $last=[];
    if(is_array($artwork)&&(string)($artwork['availability_status']??'')!=='available')return false;
    $now=time();$key=$studioId.':'.$condition;
    if(($last[$key]??0)>$now-60)return false;
    $marker=sys_get_temp_dir().'/studio-checkout-gate-'.$studioId.'-'.substr(sha1($condition),0,8);
    $seen=@filemtime($marker);$last[$key]=is_int($seen)&&$seen>$now-60?$seen:$now;
    if($last[$key]!==$now)return false;
    @touch($marker);
    $artworkId=is_array($artwork)?(int)($artwork['id']??0):0;
    $line='checkout-gate closed studio='.$studioId.' artwork='.($artworkId>0?(string)$artworkId:'none').' condition='.$condition;
    if($error!==null)$line.=' error='.get_class($error).': '.payment_checkout_gate_redact($error->getMessage());
    error_log($line);
    return false;
}

/** An error message without emails or anything that looks like a key or account reference (last 4 characters kept). */
function payment_checkout_gate_redact(string $message):string
{
    $message=(string)preg_replace('/[^\s@"\']+@[^\s@"\']+/','[email]',$message);
    $message=(string)preg_replace_callback('/(?=[A-Za-z_\-]*[0-9])[A-Za-z0-9_\-]{12,}/',static fn(array $m):string=>'****'.substr($m[0],-4),$message);
    return substr(trim((string)preg_replace('/\s+/',' ',str_replace('"',"'",$message))),0,300);
}

function payment_checkout_public_is_enabled(PaymentDepartmentStore $store,int $studioId,?array $artwork,bool $collectTax,DateTimeImmutable $now,array $taxReadiness=[]):bool
{
    $closed=static fn(string $condition,?Throwable $error=null):bool=>payment_checkout_gate_closed($studioId,$artwork,$condition,$error);
    if(function_exists('studio_setting')&&!(bool)studio_setting($studioId,payment_provider_choice_setting_key(),false))return false;
    $condition='Tax ready';
    try{
        if(!payment_checkout_tax_ready($taxReadiness))return $closed($condition);
        $condition='Checkout switched on in Getting paid';
        $preference=$store->loadPreference($studioId);if(!is_array($preference)||empty($preference['checkout_enabled']))return false;
        $condition='Provider chosen';
        $provider=(string)($preference['selected_provider']??'no_checkout');if($provider==='no_checkout'||$provider==='')return false;
        $condition='Connection for the chosen provider exists';
        $connections=$store->loadConnections($studioId,payment_environment_for_studio($studioId));$connection=$connections[$provider]??null;
        $condition='Demo studios take no payments';
        if(demo_studio_requires_test($studioId))return $closed($condition);
        if(!is_array($connection))return $closed('Connection for the chosen provider exists');
        if((int)($connection['id']??0)!==(int)($preference['active_connection_id']??-1))return $closed('Connection is the active one');
        if((string)($connection['lifecycle_state']??'')!=='enabled')return $closed('Connection state enabled');
        if(trim((string)($connection['restriction_code']??''))!=='')return $closed('No restriction');
        if(preg_match('/^[a-f0-9]{64}$/',(string)($connection['evidence_hash']??''))!==1)return $closed('Evidence hash present');
        $condition='Artwork checkout quote (price, currency, shipping, rental)';
        $preference=payment_checkout_preference_for_connection($preference,$connection);
        if($artwork!==null)payment_checkout_quote($artwork,$preference,$connection,false,$now,$taxReadiness);
        return true;
    }catch(Throwable $error){return $closed($condition,$error);}
}

function payment_checkout_public_status_copy(string $state):array
{
    return match($state){
        'completed'=>['success','Payment is confirmed. The artwork is now recorded as sold.'],
        'paid_unfulfilled'=>['error','Payment was confirmed after the artwork became unavailable. The studio must review and resolve the payment.'],
        'failed'=>['error','The payment company did not confirm payment. The artwork has not been recorded as sold.'],
        'cancelled','expired'=>['notice',t('checkout.canceled_or_expired', 'Checkout was canceled or expired. The artwork has not been recorded as sold.')],
        default=>['notice','Payment confirmation is pending. The artwork remains available until the payment company confirms it.'],
    };
}

function render_payment_checkout_primary_action(array $studio,array $artwork,bool $checkoutLive,bool $embed,string $requestToken,string $label):void
{
    if($embed){?><a class="store-acquire" href="<?=h(public_artwork_link($artwork,$checkoutLive?['buy'=>1]:['inquire'=>1]))?>" target="_blank" rel="noopener"><?=h($checkoutLive?'Continue securely to purchase':'Continue securely to inquire')?></a><?php return;}
    if($checkoutLive){?><form method="post" action="<?=h(url('payment-checkout-start'))?>" class="store-checkout-form"><?=csrf_field()?><input type="hidden" name="studio_slug" value="<?=h((string)$studio['slug'])?>"><input type="hidden" name="artwork_id" value="<?=(int)$artwork['id']?>"><input type="hidden" name="checkout_request_token" value="<?=h($requestToken)?>"><fieldset class="store-delivery"><legend>Delivery address</legend><label>Address<input name="delivery_address_line1" autocomplete="shipping street-address" maxlength="255" required></label><label>City<input name="delivery_city" autocomplete="shipping address-level2" maxlength="120" required></label><label>US state (2 letters)<input name="delivery_state_code" autocomplete="shipping address-level1" maxlength="2" placeholder="CA"></label><label>Postal code<input name="delivery_postal_code" autocomplete="shipping postal-code" maxlength="16" required></label><label>Country (2 letters)<input name="delivery_country_code" autocomplete="shipping country" maxlength="2" value="<?=h(preg_match('/^[A-Z]{2}$/',(string)($studio['country_code']??''))===1?(string)$studio['country_code']:'US')?>" aria-describedby="checkout-country-help" required></label></fieldset><p class="store-checkout-note" id="checkout-country-help">Use US for the United States, CA for Canada or GB for the United Kingdom. Your address is saved for delivery and used to calculate tax before you continue to the payment company.</p><button class="store-acquire" type="submit"><?=h($label)?></button></form><?php return;}
    ?><button class="store-acquire" type="button" data-inquiry-toggle>Inquire about this work</button><?php
}

/** How the tax shows on the payment page, for example Moms 25%. Uses the artist's own word from Settings, Selling; empty prints Sales tax. */
function payment_checkout_tax_line_label(int $studioId,array $taxDecision):string
{
    $label=trim((string)studio_setting($studioId,'tax_label',''));
    $label=$label===''?'Sales tax':payment_checkout_truncate($label,40);
    $rate=(int)($taxDecision['tax_rate_millionths']??0);
    return $rate>0?$label.' '.rtrim(rtrim(number_format($rate/10000,4,'.',''),'0'),'.').'%':$label;
}

/** The words on the payment page for a studio abroad whose price includes its tax (issue #676), for example Moms removed, delivery outside the EU · −DKK 476,19. */
function payment_checkout_tax_price_note(array $taxDecision,string $currency):string
{
    if(empty($taxDecision['price_includes_tax']))return '';
    $removed=(int)($taxDecision['tax_removed_minor']??0);
    return studio_vat_checkout_line((string)($taxDecision['seller_country_code']??''),isset($taxDecision['declared_rate_millionths'])?(int)$taxDecision['declared_rate_millionths']:null,(string)($taxDecision['buyer_country_code']??''),function_exists('format_money')?format_money($removed,$currency):number_format($removed/100,2));
}

function handle_payment_checkout_start():never
{
    $studioSlug=trim((string)($_POST['studio_slug']??''));$artworkId=(int)($_POST['artwork_id']??0);$fallback=payment_checkout_public_artwork_url($studioSlug,$artworkId,['buy'=>1]);
    try{
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')throw new InvalidArgumentException('Start checkout from the artwork page.');verify_csrf();
        if($studioSlug===''||$artworkId<1)throw new InvalidArgumentException('The artwork checkout link is incomplete.');
        $studioQuery=db()->prepare("SELECT * FROM studios WHERE slug=:slug AND status='active' LIMIT 1");$studioQuery->execute(['slug'=>$studioSlug]);$studio=$studioQuery->fetch(PDO::FETCH_ASSOC);if(!is_array($studio))throw new InvalidArgumentException('That studio is unavailable.');
        // Before looking at the work: an earlier buyer who paid but never came back may already have bought it.
        payment_checkout_recover_pending(new PdoPaymentDepartmentStore(db()),(int)$studio['id'],$artworkId,new DateTimeImmutable('now',new DateTimeZone('UTC')),3);
        // An agreed private price pays at that price, for that collector only (issue #657).
        $priceToken=trim((string)($_POST['private_price_token']??''));$privatePrice=null;
        if($priceToken!==''){$fallback=url('public-price',['token'=>$priceToken,'step'=>'pay']);$privatePrice=collector_offer_by_token((int)$studio['id'],$priceToken);$artwork=is_array($privatePrice)&&(int)$privatePrice['artwork_id']===$artworkId?collector_offer_checkout_artwork((int)$studio['id'],$privatePrice):null;if(!is_array($artwork))throw new InvalidArgumentException(t('offers.checkout.unavailable','This price cannot be paid online. The artist will be in touch to arrange payment.'));$artwork['private_price_id']=(int)$privatePrice['id'];}
        else $artwork=public_artwork((int)$studio['id'],$artworkId,false);
        if(!is_array($artwork))throw new InvalidArgumentException('That artwork is unavailable.');
        // A buyer who opened checkout before the work went out on rental gets the real reason, not a generic refusal.
        if(function_exists('studio_artwork_open_rental')&&(string)(studio_artwork_open_rental((int)$studio['id'],$artworkId)['status']??'')==='out')throw new InvalidArgumentException('This artwork is on loan until it returns. Ask the artist about it instead.');
        $store=new PdoPaymentDepartmentStore(db());$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));$collectTax=true;/* Tax is always added (owner decision 13 Oct 2026). */$taxReadiness=studio_tax_readiness(db(),(int)$studio['id'],$now);if(!payment_checkout_public_is_enabled($store,(int)$studio['id'],$artwork,$collectTax,$now,$taxReadiness))throw new InvalidArgumentException('Checkout is not enabled for this artwork.');$preference=$store->loadPreference((int)$studio['id']);if(!is_array($preference))throw new InvalidArgumentException('Checkout is not enabled for this studio.');$connections=$store->loadConnections((int)$studio['id'],payment_environment_for_studio((int)$studio['id']));$provider=(string)($preference['selected_provider']??'no_checkout');$connection=$connections[$provider]??null;
        if(!is_array($connection)||(int)($connection['id']??0)!==(int)($preference['active_connection_id']??-1))throw new InvalidArgumentException('Checkout is not enabled for this studio.');$preference=payment_checkout_preference_for_connection($preference,$connection);
        $buyerName=trim((string)($_POST['delivery_name']??''));
        $delivery=['address_line1'=>$_POST['delivery_address_line1']??'','city'=>$_POST['delivery_city']??'','state_code'=>$_POST['delivery_state_code']??'','postal_code'=>$_POST['delivery_postal_code']??'','country_code'=>$_POST['delivery_country_code']??''];
        if($buyerName==='')throw new InvalidArgumentException('Enter your full name.');
        // The delivery country picks the shipping area. An Ask me area stops here, before tax or payment.
        $artwork['shipping_seller_country']=(string)($studio['country_code']??'');$artwork['shipping_destination_country']=strtoupper(trim((string)$delivery['country_code']));$artwork['shipping_artist_name']=(string)($studio['name']??'');
        payment_checkout_shipping_terms($artwork);
        $taxDecision=studio_tax_service_quote(db(),(int)$studio['id'],$delivery,(int)$artwork['price_minor'],payment_checkout_shipping_minor($artwork),$collectTax,$now,(string)$artwork['currency_code'],(string)($_POST['checkout_request_token']??''));
        $connection['currency_code']=(string)($preference['currency_code']??$artwork['currency_code']??'');$connection=payment_recovery_hydrate_connection($store,$connection,false);$adapter=payment_adapter_for_saved_connection($connection);$origin=payment_provider_public_origin();
        $result=payment_checkout_begin($store,$adapter,$artwork,$preference,$connection,$collectTax,(string)($_POST['checkout_request_token']??''),$now,[
            'buyer_name'=>$buyerName,'tax_line_label'=>payment_checkout_tax_line_label((int)$studio['id'],$taxDecision),'tax_price_note'=>payment_checkout_tax_price_note($taxDecision,(string)$artwork['currency_code']),'success_url'=>$origin.'/studio/?'.http_build_query(['page'=>'payment-checkout-return'],'','&',PHP_QUERY_RFC3986),'cancel_url'=>is_array($privatePrice)?$origin.'/studio/?'.http_build_query(['page'=>'public-price','token'=>$priceToken],'','&',PHP_QUERY_RFC3986):$origin.payment_checkout_public_artwork_url($studioSlug,$artworkId,['checkout'=>'cancelled']),'allowed_redirect_hosts'=>payment_checkout_allowed_redirect_hosts($provider,$connection),
        ],$taxReadiness,$taxDecision);
        payment_checkout_remember_recipient(db(),(int)$studio['id'],(string)$result['checkout_id'],$buyerName,$now);
        $_SESSION['payment_checkout_last']=['studio_id'=>(int)$studio['id'],'studio_slug'=>$studioSlug,'artwork_id'=>$artworkId,'checkout_id'=>(string)$result['checkout_id']];redirect((string)$result['redirect_url']);
    }catch(ShippingAskMeException$askMe){
        // Ask me: the artist ships there on request. One calm line and this work's inquiry form.
        flash('notice',$askMe->getMessage());redirect($priceToken!==''?$fallback:payment_checkout_public_artwork_url($studioSlug,$artworkId,['inquire'=>1]).'#artwork-inquiry');
    }catch(Throwable$fault){error_log('Public payment checkout start failed: '.get_class($fault).': '.substr($fault->getMessage(),0,200));if(isset($delivery)&&$artworkId>0)$_SESSION['payment_checkout_delivery']=['artwork_id'=>$artworkId,'delivery'=>array_map(static fn($v):string=>substr(trim((string)$v),0,255),$delivery+['name'=>$buyerName??''])];flash('error',$fault instanceof InvalidArgumentException||$fault instanceof GovernmentTaxQuoteException?$fault->getMessage():'Secure checkout could not start. Nothing was charged.');redirect($fallback);}
}

function handle_payment_checkout_return():never
{
    $last=$_SESSION['payment_checkout_last']??null;if(!is_array($last))redirect(url('public-gallery'));
    $target=payment_checkout_public_artwork_url((string)($last['studio_slug']??''),(int)($last['artwork_id']??0),['thanks'=>1]);$state='pending';
    try{$store=new PdoPaymentDepartmentStore(db());$checkout=$store->loadCheckout((int)$last['studio_id'],(string)$last['checkout_id']);if(!is_array($checkout))throw new RuntimeException('Checkout receipt unavailable.');$connections=$store->loadConnections((int)$checkout['studio_id'],(string)$checkout['environment']);$connection=$connections[(string)$checkout['provider']]??null;if(!is_array($connection))throw new RuntimeException('Checkout connection unavailable.');$connection=payment_recovery_hydrate_connection($store,$connection,false);$adapter=payment_adapter_for_saved_connection($connection);if(!$adapter instanceof PaymentCheckoutTruthAdapter)throw new RuntimeException('Provider refresh unavailable.');$returned=payment_checkout_refresh_from_provider($store,$adapter,$connection,$checkout,new DateTimeImmutable('now',new DateTimeZone('UTC')));studio_tax_service_reconcile(db(),$returned);$state=(string)($returned['checkout_state']??'pending');}catch(Throwable$fault){error_log('Public payment checkout return failed: '.get_class($fault).': '.substr($fault->getMessage(),0,200));}
    // PayPal only sends a buyer back here after paying, so the buyer gets a
    // thank-you page. The sale itself is still recorded only from the payment company's own word.
    $_SESSION['payment_checkout_thanks']=['artwork_id'=>(int)($last['artwork_id']??0),'state'=>$state];
    redirect($target);
}

function payment_checkout_request_headers():array
{
    $headers=[];if(function_exists('getallheaders'))foreach((array)getallheaders()as$key=>$value)$headers[strtolower((string)$key)]=(string)$value;
    foreach($_SERVER as$key=>$value)if(str_starts_with((string)$key,'HTTP_'))$headers[strtolower(str_replace('_','-',substr((string)$key,5)))]=(string)$value;return$headers;
}

/** PayPal webhooks are not used: a payment is confirmed when the buyer returns, and by payment_checkout_recover_pending(). */
function handle_payment_checkout_webhook(string $provider):never
{
    // Nothing here can act on a webhook. A plain visit gets the usual "POST only"; a real webhook is told this address is not in use.
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Allow: POST'); http_response_code(405); exit; }
    http_response_code(410);
    exit;
}
