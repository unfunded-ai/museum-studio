<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__.'/sample_media_provenance.php';

// The name the buyer types on the checkout page. It is kept outside the payment
// record, read once when the sale is created, then deleted.
function payment_checkout_remember_recipient(PDO $pdo,int $studioId,string $checkoutId,string $name,DateTimeImmutable $now):void
{
    $name=mb_substr(trim($name),0,255);if($name===''||preg_match('/^[a-f0-9]{32}$/',$checkoutId)!==1)return;
    $pdo->prepare('INSERT INTO payment_checkout_recipients (checkout_id,studio_id,recipient_name,created_at) VALUES (:checkout_id,:studio_id,:name,:created_at) ON DUPLICATE KEY UPDATE recipient_name=VALUES(recipient_name)')->execute(['checkout_id'=>$checkoutId,'studio_id'=>$studioId,'name'=>$name,'created_at'=>$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
}

function payment_checkout_recipient_name(PDO $pdo,int $studioId,string $checkoutId):string
{
    try{$q=$pdo->prepare('SELECT recipient_name FROM payment_checkout_recipients WHERE studio_id=:studio_id AND checkout_id=:checkout_id');$q->execute(['studio_id'=>$studioId,'checkout_id'=>$checkoutId]);return trim((string)$q->fetchColumn());}catch(PDOException){return '';}
}

function payment_checkout_forget_recipient(PDO $pdo,int $studioId,string $checkoutId):void
{
    try{$pdo->prepare('DELETE FROM payment_checkout_recipients WHERE studio_id=:studio_id AND checkout_id=:checkout_id')->execute(['studio_id'=>$studioId,'checkout_id'=>$checkoutId]);}catch(PDOException){}
}

final class PdoPaymentDepartmentStore implements PaymentDepartmentStore, PaymentCheckoutStore, PaymentRecoveryStore
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Serialize token rotation with reconnect and disconnect before any remote call. */
    public function withLockedCredentialRefresh(array $connection,callable $refresh):array
    {
        $ownTransaction=!$this->pdo->inTransaction();
        if($ownTransaction)$this->pdo->beginTransaction();
        try{
            $lock=$this->pdo->prepare('SELECT studio_id FROM studio_payment_preferences WHERE studio_id=? FOR UPDATE');$lock->execute([(int)$connection['studio_id']]);
            $lock=$this->pdo->prepare('SELECT row_version FROM payment_connections WHERE id=? AND studio_id=? FOR UPDATE');$lock->execute([(int)$connection['id'],(int)$connection['studio_id']]);
            if((int)$lock->fetchColumn()!==(int)$connection['row_version'])throw new RuntimeException('The payment connection changed before its credentials could be refreshed.');
            $result=$refresh();
            if($ownTransaction)$this->pdo->commit();
            return $result;
        }catch(Throwable $fault){if($ownTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw $fault;}
    }

    /** @return array<string,mixed> */
    public function upsertConnection(array $connection): array
    {
        $sql='INSERT INTO payment_connections (studio_id,provider,environment,lifecycle_state,provider_account_reference,display_label,country_code,currencies_json,granted_scopes_json,capabilities_json,restriction_code,restriction_message,authorized_at,last_checked_at,evidence_expires_at,token_expires_at,connected_at,evidence_hash,row_version,created_at,updated_at) VALUES (:studio_id,:provider,:environment,:lifecycle_state,:provider_account_reference,:display_label,:country_code,:currencies_json,:granted_scopes_json,:capabilities_json,:restriction_code,:restriction_message,:authorized_at,:last_checked_at,:evidence_expires_at,:token_expires_at,:connected_at,:evidence_hash,1,:created_at,:updated_at) ON DUPLICATE KEY UPDATE lifecycle_state=VALUES(lifecycle_state),provider_account_reference=VALUES(provider_account_reference),display_label=VALUES(display_label),country_code=VALUES(country_code),currencies_json=VALUES(currencies_json),granted_scopes_json=VALUES(granted_scopes_json),capabilities_json=VALUES(capabilities_json),restriction_code=VALUES(restriction_code),restriction_message=VALUES(restriction_message),authorized_at=COALESCE(authorized_at,VALUES(authorized_at)),last_checked_at=VALUES(last_checked_at),evidence_expires_at=VALUES(evidence_expires_at),token_expires_at=VALUES(token_expires_at),connected_at=COALESCE(connected_at,VALUES(connected_at)),evidence_hash=VALUES(evidence_hash),row_version=row_version+1,updated_at=VALUES(updated_at)';
        $json=static fn(mixed$v):?string=>$v===null?null:json_encode($v,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $this->pdo->prepare($sql)->execute([
            'studio_id'=>$connection['studio_id'],'provider'=>$connection['provider'],'environment'=>$connection['environment'],'lifecycle_state'=>$connection['lifecycle_state']??'started','provider_account_reference'=>$connection['provider_account_reference']??null,'display_label'=>$connection['display_label']??null,'country_code'=>$connection['country_code']??null,'currencies_json'=>$json($connection['currencies']??null),'granted_scopes_json'=>$json($connection['granted_scopes']??null),'capabilities_json'=>$json($connection['capabilities']??null),'restriction_code'=>$connection['restriction_code']??null,'restriction_message'=>$connection['restriction_message']??null,'authorized_at'=>$connection['authorized_at']??null,'last_checked_at'=>$connection['last_checked_at']??null,'evidence_expires_at'=>$connection['evidence_expires_at']??null,'token_expires_at'=>$connection['token_expires_at']??null,'connected_at'=>$connection['connected_at']??null,'evidence_hash'=>$connection['evidence_hash']??null,'created_at'=>$connection['created_at'],'updated_at'=>$connection['updated_at'],
        ]);
        $all=$this->loadConnections((int)$connection['studio_id'],(string)$connection['environment']);return $all[(string)$connection['provider']];
    }

    public function saveCredentialBundle(int $studioId,int $connectionId,array $bundle,string $now): void
    {
        $sql='INSERT INTO payment_connection_credentials (connection_id,studio_id,encrypted_access_token,encrypted_refresh_token,access_token_nonce,refresh_token_nonce,key_version,access_expires_at,refresh_expires_at,created_at,rotated_at,quarantined_at) VALUES (:connection_id,:studio_id,:encrypted_access_token,:encrypted_refresh_token,:access_token_nonce,:refresh_token_nonce,:key_version,:access_expires_at,:refresh_expires_at,:created_at,NULL,NULL) ON DUPLICATE KEY UPDATE encrypted_access_token=VALUES(encrypted_access_token),encrypted_refresh_token=VALUES(encrypted_refresh_token),access_token_nonce=VALUES(access_token_nonce),refresh_token_nonce=VALUES(refresh_token_nonce),key_version=VALUES(key_version),access_expires_at=VALUES(access_expires_at),refresh_expires_at=VALUES(refresh_expires_at),rotated_at=VALUES(created_at),quarantined_at=NULL';
        $this->pdo->prepare($sql)->execute(['connection_id'=>$connectionId,'studio_id'=>$studioId,'encrypted_access_token'=>$bundle['encrypted_access_token'],'encrypted_refresh_token'=>$bundle['encrypted_refresh_token']??null,'access_token_nonce'=>$bundle['access_token_nonce'],'refresh_token_nonce'=>$bundle['refresh_token_nonce']??null,'key_version'=>$bundle['key_version'],'access_expires_at'=>$bundle['access_expires_at']??null,'refresh_expires_at'=>$bundle['refresh_expires_at']??null,'created_at'=>$now]);
    }

    public function loadCredentialBundle(int $studioId,int $connectionId): ?array
    {
        $q=$this->pdo->prepare('SELECT * FROM payment_connection_credentials WHERE studio_id=:studio_id AND connection_id=:connection_id LIMIT 1');$q->execute(['studio_id'=>$studioId,'connection_id'=>$connectionId]);$r=$q->fetch(PDO::FETCH_ASSOC);return is_array($r)?$r:null;
    }

    public function saveConnectionRecoveryState(array $connection,int $expectedVersion):void
    {
        $q=$this->pdo->prepare('UPDATE payment_connections SET lifecycle_state=:state,restriction_code=:code,restriction_message=:message,evidence_expires_at=:expires,restricted_at=:restricted,disconnected_at=:disconnected,row_version=row_version+1,updated_at=:updated WHERE studio_id=:studio AND id=:id AND row_version=:version');$q->execute(['state'=>$connection['lifecycle_state'],'code'=>$connection['restriction_code']??null,'message'=>$connection['restriction_message']??null,'expires'=>$connection['evidence_expires_at']??null,'restricted'=>$connection['restricted_at']??null,'disconnected'=>$connection['disconnected_at']??null,'updated'=>$connection['updated_at'],'studio'=>$connection['studio_id'],'id'=>$connection['id'],'version'=>$expectedVersion]);if($q->rowCount()!==1)throw new RuntimeException('The payment connection changed during recovery.');
    }

    public function saveConnectionReadinessState(array $connection,int $expectedVersion):void
    {
        $json=static fn(mixed$value):?string=>$value===null?null:json_encode($value,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);$q=$this->pdo->prepare('UPDATE payment_connections SET lifecycle_state=:state,provider_account_reference=:account,display_label=:label,country_code=:country,currencies_json=:currencies,granted_scopes_json=:scopes,capabilities_json=:capabilities,restriction_code=:code,restriction_message=:message,last_checked_at=:checked,evidence_expires_at=:expires,token_expires_at=:token_expires,evidence_hash=:evidence,row_version=row_version+1,updated_at=:updated WHERE studio_id=:studio AND id=:id AND row_version=:version');$q->execute(['state'=>$connection['lifecycle_state'],'account'=>$connection['provider_account_reference']??null,'label'=>$connection['display_label']??null,'country'=>$connection['country_code']??null,'currencies'=>$json($connection['currencies']??null),'scopes'=>$json($connection['granted_scopes']??null),'capabilities'=>$json($connection['capabilities']??null),'code'=>$connection['restriction_code']??null,'message'=>$connection['restriction_message']??null,'checked'=>$connection['last_checked_at']??null,'expires'=>$connection['evidence_expires_at']??null,'token_expires'=>$connection['token_expires_at']??null,'evidence'=>$connection['evidence_hash']??null,'updated'=>$connection['updated_at'],'studio'=>$connection['studio_id'],'id'=>$connection['id'],'version'=>$expectedVersion]);if($q->rowCount()!==1)throw new RuntimeException('The payment connection changed during readiness refresh.');
    }

    public function quarantineCredentialBundle(int $studioId,int $connectionId,string $now):void{$this->pdo->prepare('UPDATE payment_connection_credentials SET quarantined_at=COALESCE(quarantined_at,:now) WHERE studio_id=:studio AND connection_id=:connection')->execute(['now'=>$now,'studio'=>$studioId,'connection'=>$connectionId]);}
    public function deleteCredentialBundle(int $studioId,int $connectionId):void{$this->pdo->prepare('DELETE FROM payment_connection_credentials WHERE studio_id=:studio AND connection_id=:connection')->execute(['studio'=>$studioId,'connection'=>$connectionId]);}

    public function loadCheckout(int $studioId,string $checkoutId):?array
    {
        $q=$this->pdo->prepare('SELECT * FROM payment_checkouts WHERE studio_id=:studio_id AND checkout_id=:checkout_id LIMIT 1');$q->execute(['studio_id'=>$studioId,'checkout_id'=>$checkoutId]);$row=$q->fetch(PDO::FETCH_ASSOC);return is_array($row)?$row:null;
    }

    public function loadCheckoutByIdempotency(int $studioId,string $idempotencyKey):?array
    {
        $q=$this->pdo->prepare('SELECT * FROM payment_checkouts WHERE studio_id=:studio_id AND idempotency_key=:idempotency_key LIMIT 1');$q->execute(['studio_id'=>$studioId,'idempotency_key'=>$idempotencyKey]);$row=$q->fetch(PDO::FETCH_ASSOC);return is_array($row)?$row:null;
    }

    /** Checkouts still waiting for PayPal's word that were started at least $minAgeSeconds ago, newest window first. */
    public function loadRecoverableCheckouts(int $studioId,?int $artworkId,DateTimeImmutable $now,int $minAgeSeconds,int $maxAgeSeconds,int $limit):array
    {
        $utc=new DateTimeZone('UTC');$sql="SELECT * FROM payment_checkouts WHERE studio_id=:studio_id AND checkout_state IN ('created','pending') AND payment_state='pending' AND sale_id IS NULL AND provider_checkout_reference IS NOT NULL AND created_at<=:newest AND created_at>:oldest".($artworkId!==null?' AND artwork_id=:artwork_id':'').' ORDER BY created_at LIMIT '.max(1,min(20,$limit));
        $params=['studio_id'=>$studioId,'newest'=>$now->setTimezone($utc)->modify('-'.$minAgeSeconds.' seconds')->format('Y-m-d H:i:s'),'oldest'=>$now->setTimezone($utc)->modify('-'.$maxAgeSeconds.' seconds')->format('Y-m-d H:i:s')];
        if($artworkId!==null)$params['artwork_id']=$artworkId;
        $q=$this->pdo->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Closes checkouts PayPal never got approval for. They never held the artwork and never moved money. */
    public function expireStaleCheckouts(int $studioId,DateTimeImmutable $now,int $olderThanSeconds):int
    {
        $utc=new DateTimeZone('UTC');
        $q=$this->pdo->prepare("UPDATE payment_checkouts SET checkout_state='expired',failure_code=COALESCE(failure_code,'never_approved'),updated_at=:now WHERE studio_id=:studio_id AND checkout_state IN ('created','pending') AND payment_state='pending' AND sale_id IS NULL AND created_at<=:before");
        $q->execute(['now'=>$now->setTimezone($utc)->format('Y-m-d H:i:s'),'studio_id'=>$studioId,'before'=>$now->setTimezone($utc)->modify('-'.$olderThanSeconds.' seconds')->format('Y-m-d H:i:s')]);return $q->rowCount();
    }

    public function createCheckout(array $checkout):void
    {
        $keys=['checkout_id','studio_id','artwork_id','connection_id','sale_id','provider','environment','checkout_state','payment_state','refund_state','dispute_state','connection_evidence_hash','inventory_id','item_title','artwork_minor','shipping_minor','shipping_price_mode','shipping_terms_note','tax_minor','buyer_country_code','buyer_state_code','buyer_address_line1','buyer_city','buyer_postal_code','buyer_postal_fingerprint','artwork_tax_minor','shipping_tax_minor','tax_rate_millionths','tax_reason_code','tax_rule_version','tax_source_version_ids_json','tax_snapshot_json','tax_snapshot_sha256','amount_minor','currency_code','idempotency_key','provider_checkout_reference','provider_redirect_url','provider_payment_reference','provider_refund_reference','failure_code','expires_at','paid_at','refunded_at','created_at','updated_at'];
        // An agreed private price remembers which price it pays for (issue #657).
        if(!empty($checkout['private_price_id']))$keys[]='private_price_id';
        $sql='INSERT INTO payment_checkouts ('.implode(',',$keys).') VALUES (:'.implode(',:',$keys).')';$this->pdo->prepare($sql)->execute(array_intersect_key($checkout,array_flip($keys)));
    }

    public function saveCheckout(array $checkout):void
    {
        $q=$this->pdo->prepare('UPDATE payment_checkouts SET checkout_state=:checkout_state,payment_state=:payment_state,refund_state=:refund_state,dispute_state=:dispute_state,provider_checkout_reference=:provider_checkout_reference,provider_redirect_url=:provider_redirect_url,provider_payment_reference=:provider_payment_reference,provider_refund_reference=:provider_refund_reference,failure_code=:failure_code,paid_at=:paid_at,refunded_at=:refunded_at,updated_at=:updated_at WHERE studio_id=:studio_id AND checkout_id=:checkout_id');
        $keys=['checkout_state','payment_state','refund_state','dispute_state','provider_checkout_reference','provider_redirect_url','provider_payment_reference','provider_refund_reference','failure_code','paid_at','refunded_at','updated_at','studio_id','checkout_id'];$q->execute(array_intersect_key($checkout,array_flip($keys)));if($q->rowCount()>1)throw new RuntimeException('The checkout update was not isolated.');
    }

    public function finalizeCheckoutSale(array $checkout,array $providerTruth,DateTimeImmutable $now):array
    {
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $lock=$this->pdo->prepare('SELECT * FROM payment_checkouts WHERE studio_id=:studio_id AND checkout_id=:checkout_id FOR UPDATE');$lock->execute(['studio_id'=>(int)$checkout['studio_id'],'checkout_id'=>(string)$checkout['checkout_id']]);$current=$lock->fetch(PDO::FETCH_ASSOC);if(!is_array($current))throw new RuntimeException('The checkout intent no longer exists.');
            if((int)($current['sale_id']??0)>0){if($ownsTransaction)$this->pdo->commit();return$current;}
            $art=$this->pdo->prepare('SELECT id,studio_id,is_sample,availability_status,record_status,public_site_visible,catalogue_status,shipping_cost_minor FROM artworks WHERE studio_id=:studio_id AND id=:artwork_id AND deleted_at IS NULL FOR UPDATE');$art->execute(['studio_id'=>(int)$current['studio_id'],'artwork_id'=>(int)$current['artwork_id']]);$artwork=$art->fetch(PDO::FETCH_ASSOC);
            $stamp=$now->format('Y-m-d H:i:s');$paymentReference=(string)($providerTruth['provider_payment_reference']??'');
            // A work held for one collector by their accepted private price may be paid by that collector only.
            $privatePriceId=(int)($current['private_price_id']??0);$heldForThisPrice=false;
            if($privatePriceId>0&&is_array($artwork)&&(string)$artwork['availability_status']==='reserved'){$held=$this->pdo->prepare("SELECT COUNT(*) FROM private_prices WHERE id=:id AND studio_id=:studio_id AND artwork_id=:artwork_id AND status='accepted'");$held->execute(['id'=>$privatePriceId,'studio_id'=>(int)$current['studio_id'],'artwork_id'=>(int)$current['artwork_id']]);$heldForThisPrice=(int)$held->fetchColumn()===1;}
            $available=!demo_studio_requires_test((int)$current['studio_id'],$this->pdo)&&is_array($artwork)&&!sample_artwork_is_sample($artwork,$this->pdo)&&((string)$artwork['availability_status']==='available'||$heldForThisPrice)&&(string)$artwork['record_status']==='published'&&(int)$artwork['public_site_visible']===1&&(string)$artwork['catalogue_status']==='active';
            if(!$available){$this->pdo->prepare("UPDATE payment_checkouts SET checkout_state='paid_unfulfilled',payment_state='confirmed',provider_payment_reference=:payment,failure_code='artwork_unavailable_at_confirmation',paid_at=:paid_at,updated_at=:updated_at WHERE studio_id=:studio_id AND checkout_id=:checkout_id")->execute(['payment'=>$paymentReference,'paid_at'=>$stamp,'updated_at'=>$stamp,'studio_id'=>(int)$current['studio_id'],'checkout_id'=>(string)$current['checkout_id']]);if($ownsTransaction)$this->pdo->commit();return array_replace($current,['checkout_state'=>'paid_unfulfilled','payment_state'=>'confirmed','provider_payment_reference'=>$paymentReference,'failure_code'=>'artwork_unavailable_at_confirmation','paid_at'=>$stamp]);}
            $owner=$this->pdo->prepare('SELECT owner_user_id FROM studios WHERE id=:studio_id');$owner->execute(['studio_id'=>(int)$current['studio_id']]);$ownerId=(int)$owner->fetchColumn();if($ownerId<1)throw new RuntimeException('The Studio owner record is unavailable.');
            $contactId=null;$email=(string)($providerTruth['buyer_email']??'');$name=payment_checkout_recipient_name($this->pdo,(int)$current['studio_id'],(string)$current['checkout_id']);if($name==='')$name=(string)($providerTruth['buyer_name']??'');
            if($email!==''){$find=$this->pdo->prepare('SELECT id FROM contacts WHERE studio_id=:studio_id AND email=:email ORDER BY id LIMIT 1');$find->execute(['studio_id'=>(int)$current['studio_id'],'email'=>$email]);$contactId=(int)$find->fetchColumn()?:null;}
            $contactValues=['studio_id'=>(int)$current['studio_id'],'name'=>$name!==''?$name:'Collector','email'=>$email!==''?$email:null,'address_line1'=>(string)$current['buyer_address_line1'],'city'=>(string)$current['buyer_city'],'region'=>$current['buyer_state_code']!==null?(string)$current['buyer_state_code']:null,'postal_code'=>(string)$current['buyer_postal_code'],'country_code'=>(string)$current['buyer_country_code'],'updated_at'=>$stamp];
            if($contactId===null){$insert=$this->pdo->prepare("INSERT INTO contacts (studio_id,name,email,address_line1,city,region,postal_code,country_code,contact_type,source_text,preferred_contact,personal_updates,newsletter_consent,created_at,updated_at) VALUES (:studio_id,:name,:email,:address_line1,:city,:region,:postal_code,:country_code,'collector','Provider checkout','email',0,0,:created_at,:updated_at)");$insert->execute(array_replace($contactValues,['created_at'=>$stamp]));$contactId=(int)$this->pdo->lastInsertId();}
            else{$contactValues['id']=$contactId;$this->pdo->prepare('UPDATE contacts SET name=:name,email=:email,address_line1=:address_line1,city=:city,region=:region,postal_code=:postal_code,country_code=:country_code,updated_at=:updated_at WHERE studio_id=:studio_id AND id=:id')->execute($contactValues);}
            $saleUuid=payment_checkout_uuid();$sale=$this->pdo->prepare("INSERT INTO sales (studio_id,artwork_id,contact_id,private_price_id,sale_uuid,status,payment_provider,provider_reference,artwork_minor,shipping_minor,shipping_price_mode,shipping_terms_note,shipping_cost_minor,tax_minor,currency_code,fulfillment_status,sold_on,paid_at,created_at,updated_at) VALUES (:studio_id,:artwork_id,:contact_id,:private_price_id,:sale_uuid,'paid',:provider,:provider_reference,:artwork_minor,:shipping_minor,:shipping_mode,:shipping_note,:shipping_cost,:tax_minor,:currency,'not_started',:sold_on,:paid_at,:created_at,:updated_at)");$sale->execute(['studio_id'=>(int)$current['studio_id'],'artwork_id'=>(int)$current['artwork_id'],'contact_id'=>$contactId,'private_price_id'=>$privatePriceId>0?$privatePriceId:null,'sale_uuid'=>$saleUuid,'provider'=>(string)$current['provider'],'provider_reference'=>$paymentReference,'artwork_minor'=>(int)$current['artwork_minor'],'shipping_minor'=>(int)$current['shipping_minor'],'shipping_mode'=>(string)$current['shipping_price_mode'],'shipping_note'=>$current['shipping_terms_note'],'shipping_cost'=>(int)($artwork['shipping_cost_minor']??0),'tax_minor'=>(int)$current['tax_minor'],'currency'=>(string)$current['currency_code'],'sold_on'=>$now->format('Y-m-d'),'paid_at'=>$stamp,'created_at'=>$stamp,'updated_at'=>$stamp]);$saleId=(int)$this->pdo->lastInsertId();
            $this->pdo->prepare("INSERT INTO sale_payments (studio_id,sale_id,amount_minor,currency_code,source,provider,provider_reference,status,paid_on,cleared_at,entered_by_user_id,created_at) VALUES (:studio_id,:sale_id,:amount,:currency,'provider',:provider,:reference,'received',:paid_on,:cleared_at,:user_id,:created_at)")->execute(['studio_id'=>(int)$current['studio_id'],'sale_id'=>$saleId,'amount'=>(int)$current['amount_minor'],'currency'=>(string)$current['currency_code'],'provider'=>(string)$current['provider'],'reference'=>$paymentReference,'paid_on'=>$now->format('Y-m-d'),'cleared_at'=>$stamp,'user_id'=>$ownerId,'created_at'=>$stamp]);
            $sold=$this->pdo->prepare("UPDATE artworks SET availability_status='sold',updated_at=:updated_at WHERE studio_id=:studio_id AND id=:artwork_id AND deleted_at IS NULL AND availability_status=".($heldForThisPrice?"'reserved'":"'available'"));$sold->execute(['updated_at'=>$stamp,'studio_id'=>(int)$current['studio_id'],'artwork_id'=>(int)$current['artwork_id']]);if($sold->rowCount()!==1)throw new RuntimeException('The artwork changed during checkout confirmation.');
            if($contactId!==null)$this->pdo->prepare("INSERT INTO artwork_interests (studio_id,artwork_id,contact_id,interest_level,notes,created_at,updated_at) VALUES (:studio_id,:artwork_id,:contact_id,'purchased',:notes,:created_at,:updated_at) ON DUPLICATE KEY UPDATE interest_level='purchased',notes=VALUES(notes),updated_at=VALUES(updated_at)")->execute(['studio_id'=>(int)$current['studio_id'],'artwork_id'=>(int)$current['artwork_id'],'contact_id'=>$contactId,'notes'=>'Provider checkout sale '.$saleId,'created_at'=>$stamp,'updated_at'=>$stamp]);
            $this->pdo->prepare("UPDATE payment_checkouts SET sale_id=:sale_id,checkout_state='completed',payment_state='confirmed',provider_payment_reference=:payment,failure_code=NULL,paid_at=:paid_at,updated_at=:updated_at WHERE studio_id=:studio_id AND checkout_id=:checkout_id AND sale_id IS NULL")->execute(['sale_id'=>$saleId,'payment'=>$paymentReference,'paid_at'=>$stamp,'updated_at'=>$stamp,'studio_id'=>(int)$current['studio_id'],'checkout_id'=>(string)$current['checkout_id']]);
            payment_checkout_forget_recipient($this->pdo,(int)$current['studio_id'],(string)$current['checkout_id']);
            if($ownsTransaction)$this->pdo->commit();return array_replace($current,['sale_id'=>$saleId,'checkout_state'=>'completed','payment_state'=>'confirmed','provider_payment_reference'=>$paymentReference,'failure_code'=>null,'paid_at'=>$stamp,'updated_at'=>$stamp]);
        }catch(Throwable$fault){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw$fault;}
    }

    public function reconcileCheckoutAfterSale(array $checkout,array $providerTruth,DateTimeImmutable $now):array
    {
        $ownsTransaction=!$this->pdo->inTransaction();if($ownsTransaction)$this->pdo->beginTransaction();
        try{
            $lock=$this->pdo->prepare('SELECT * FROM payment_checkouts WHERE studio_id=:studio_id AND checkout_id=:checkout_id FOR UPDATE');$lock->execute(['studio_id'=>(int)$checkout['studio_id'],'checkout_id'=>(string)$checkout['checkout_id']]);$current=$lock->fetch(PDO::FETCH_ASSOC);if(!is_array($current)||(int)($current['sale_id']??0)<1)throw new RuntimeException('The completed checkout is unavailable for reconciliation.');
            $refund=array_key_exists('refund_state',$providerTruth)?(string)$providerTruth['refund_state']:(string)$current['refund_state'];$dispute=array_key_exists('dispute_state',$providerTruth)?(string)$providerTruth['dispute_state']:(string)$current['dispute_state'];$refunded=array_key_exists('refunded_minor',$providerTruth)?(int)$providerTruth['refunded_minor']:null;
            if($refunded!==null&&($refunded<0||$refunded>(int)$current['amount_minor']))throw new RuntimeException('The provider refunded amount exceeds the checkout snapshot.');
            if($refund==='confirmed'&&$refunded!==(int)$current['amount_minor'])throw new RuntimeException('A confirmed full refund must match the checkout snapshot.');
            $stamp=$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');$refundReference=array_key_exists('provider_refund_reference',$providerTruth)?$providerTruth['provider_refund_reference']:$current['provider_refund_reference'];
            $this->pdo->prepare('UPDATE payment_checkouts SET refund_state=:refund,dispute_state=:dispute,provider_refund_reference=:reference,refunded_at=:refunded_at,updated_at=:updated_at WHERE studio_id=:studio_id AND checkout_id=:checkout_id')->execute(['refund'=>$refund,'dispute'=>$dispute,'reference'=>$refundReference,'refunded_at'=>$refund==='confirmed'?$stamp:$current['refunded_at'],'updated_at'=>$stamp,'studio_id'=>(int)$current['studio_id'],'checkout_id'=>(string)$current['checkout_id']]);
            if($refunded!==null){$saleStatus=$refund==='confirmed'?'refunded':null;$this->pdo->prepare('UPDATE sales SET refunded_minor=:refunded,status=COALESCE(:status,status),updated_at=:updated_at WHERE studio_id=:studio_id AND id=:sale_id')->execute(['refunded'=>$refunded,'status'=>$saleStatus,'updated_at'=>$stamp,'studio_id'=>(int)$current['studio_id'],'sale_id'=>(int)$current['sale_id']]);}
            if($ownsTransaction)$this->pdo->commit();return array_replace($current,['refund_state'=>$refund,'dispute_state'=>$dispute,'provider_refund_reference'=>$refundReference,'refunded_at'=>$refund==='confirmed'?$stamp:$current['refunded_at'],'updated_at'=>$stamp]);
        }catch(Throwable$fault){if($ownsTransaction&&$this->pdo->inTransaction())$this->pdo->rollBack();throw$fault;}
    }

    /** @return array<string,mixed> */
    public function initializePreference(
        int $studioId,
        string $currencyCode,
        string $selectedProvider,
        string $now
    ): array {
        if ($studioId < 1 || !isset(payment_provider_registry()[$selectedProvider])) {
            throw new InvalidArgumentException('Invalid payment preference context.');
        }
        $currencyCode = strtoupper(trim($currencyCode));
        if (!preg_match('/^[A-Z]{3}$/', $currencyCode)) {
            throw new InvalidArgumentException('Invalid payment currency.');
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO studio_payment_preferences
                (studio_id, selected_provider, active_connection_id, checkout_enabled, currency_code, row_version, created_at, updated_at)
             VALUES
                (:studio_id, :selected_provider, NULL, 0, :currency_code, 1, :created_at, :updated_at)
             ON DUPLICATE KEY UPDATE studio_id = VALUES(studio_id)'
        );
        $statement->execute([
            'studio_id' => $studioId,
            'selected_provider' => $selectedProvider,
            'currency_code' => $currencyCode,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $preference = $this->loadPreference($studioId);
        if (!is_array($preference)) {
            throw new RuntimeException('Payment preference initialization failed.');
        }
        return $preference;
    }

    public function loadPreference(int $studioId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT studio_id, selected_provider, active_connection_id, checkout_enabled,
                    currency_code, row_version, created_at, updated_at
             FROM studio_payment_preferences
             WHERE studio_id = :studio_id
             LIMIT 1'
        );
        $statement->execute(['studio_id' => $studioId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $row['studio_id'] = (int) $row['studio_id'];
        $row['active_connection_id'] = $row['active_connection_id'] === null ? null : (int) $row['active_connection_id'];
        $row['checkout_enabled'] = (bool) $row['checkout_enabled'];
        $row['row_version'] = (int) $row['row_version'];
        return $row;
    }

    public function loadConnections(int $studioId, string $environment): array
    {
        if (!in_array($environment, ['test', 'live'], true)) {
            throw new InvalidArgumentException('Invalid payment environment.');
        }
        $statement = $this->pdo->prepare(
            'SELECT id, studio_id, provider, environment, lifecycle_state,
                    provider_account_reference, display_label, country_code,
                    currencies_json, granted_scopes_json, capabilities_json,
                    restriction_code, restriction_message, authorized_at,
                    last_checked_at, evidence_expires_at, token_expires_at,
                    connected_at, restricted_at, disconnected_at, evidence_hash,
                    row_version, created_at, updated_at
             FROM payment_connections
             WHERE studio_id = :studio_id AND environment = :environment
             ORDER BY id ASC'
        );
        $statement->execute(['studio_id' => $studioId, 'environment' => $environment]);
        $connections = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $row['id'] = (int) $row['id'];
            $row['studio_id'] = (int) $row['studio_id'];
            $row['row_version'] = (int) $row['row_version'];
            foreach(['currencies_json'=>'currencies','granted_scopes_json'=>'granted_scopes','capabilities_json'=>'capabilities'] as$jsonField=>$field){
                $decoded=json_decode((string)($row[$jsonField]??''),true);$row[$field]=is_array($decoded)?$decoded:[];unset($row[$jsonField]);
            }
            $connections[(string) $row['provider']] = $row;
        }
        return $connections;
    }

    public function savePreference(array $preference, int $expectedVersion): void
    {
        $studioId = (int) ($preference['studio_id'] ?? 0);
        $provider = (string) ($preference['selected_provider'] ?? '');
        $currencyCode = strtoupper(trim((string) ($preference['currency_code'] ?? '')));
        $newVersion = (int) ($preference['row_version'] ?? 0);
        if ($studioId < 1
            || !isset(payment_provider_registry()[$provider])
            || !preg_match('/^[A-Z]{3}$/', $currencyCode)
            || $expectedVersion < 1
            || $newVersion !== $expectedVersion + 1) {
            throw new InvalidArgumentException('Invalid payment preference update.');
        }
        $updatedAt = trim((string) ($preference['updated_at'] ?? ''));
        if ($updatedAt === '') {
            $updatedAt = gmdate('Y-m-d H:i:s');
        }

        $statement = $this->pdo->prepare(
            'UPDATE studio_payment_preferences
             SET selected_provider = :selected_provider,
                 active_connection_id = :active_connection_id,
                 checkout_enabled = :checkout_enabled,
                 currency_code = :currency_code,
                 row_version = :new_version,
                 updated_at = :updated_at
             WHERE studio_id = :studio_id AND row_version = :expected_version'
        );
        $statement->execute([
            'selected_provider' => $provider,
            'active_connection_id' => $preference['active_connection_id'] ?? null,
            'checkout_enabled' => !empty($preference['checkout_enabled']) ? 1 : 0,
            'currency_code' => $currencyCode,
            'new_version' => $newVersion,
            'updated_at' => $updatedAt,
            'studio_id' => $studioId,
            'expected_version' => $expectedVersion,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Payment preferences changed concurrently. Reload and try again.');
        }
    }

    public function appendEvent(array $event): void
    {
        $studioId = (int) ($event['studio_id'] ?? 0);
        $toState = trim((string) ($event['to_state'] ?? ''));
        $correlationId = trim((string) ($event['correlation_id'] ?? ''));
        if ($studioId < 1 || $toState === '' || !preg_match('/^[a-f0-9]{32}$/', $correlationId)) {
            throw new InvalidArgumentException('Invalid payment connection event.');
        }
        $statement = $this->pdo->prepare(
            'INSERT INTO payment_connection_events
                (studio_id, connection_id, actor_type, actor_id, from_state, to_state,
                 reason_code, evidence_at, evidence_hash, correlation_id, created_at)
             VALUES
                (:studio_id, :connection_id, :actor_type, :actor_id, :from_state, :to_state,
                 :reason_code, :evidence_at, :evidence_hash, :correlation_id, :created_at)'
        );
        $statement->execute([
            'studio_id' => $studioId,
            'connection_id' => $event['connection_id'] ?? null,
            'actor_type' => (string) ($event['actor_type'] ?? 'system'),
            'actor_id' => $event['actor_id'] ?? null,
            'from_state' => $event['from_state'] ?? null,
            'to_state' => $toState,
            'reason_code' => $event['reason_code'] ?? null,
            'evidence_at' => $event['evidence_at'] ?? null,
            'evidence_hash' => $event['evidence_hash'] ?? null,
            'correlation_id' => $correlationId,
            'created_at' => (string) ($event['created_at'] ?? gmdate('Y-m-d H:i:s')),
        ]);
    }
}
