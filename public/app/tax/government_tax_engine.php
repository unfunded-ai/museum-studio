<?php

declare(strict_types=1);

defined('STUDIO_OPS')||exit;

require_once __DIR__.'/government_tax_address.php';
require_once __DIR__.'/price_tax_area.php';

final class GovernmentTaxQuoteException extends RuntimeException
{
    public function __construct(private readonly string $taxReasonCode,string $message)
    {
        parent::__construct($message);
    }

    public function reasonCode():string{return$this->taxReasonCode;}
}

function government_tax_normalize_delivery_address(array $input):array
{
    $clean=static function(mixed$value):string{return trim((string)preg_replace('/\s+/u',' ',trim((string)$value)));};
    $country=strtoupper($clean($input['country_code']??''));
    $state=strtoupper($clean($input['state_code']??''));
    $postal=strtoupper($clean($input['postal_code']??''));
    $line1=$clean($input['address_line1']??'');$city=$clean($input['city']??'');
    if(preg_match('/^[A-Z]{2}$/',$country)!==1||$line1===''||$city===''||$postal==='')throw new GovernmentTaxQuoteException('delivery_address_invalid','Enter the complete delivery address before checkout.');
    if($country==='US'&&(preg_match('/^[A-Z]{2}$/',$state)!==1||preg_match('/^\d{5}(?:-\d{4})?$/',$postal)!==1))throw new GovernmentTaxQuoteException('delivery_address_invalid','Enter a valid US state and ZIP code before checkout.');
    if(strlen($line1)>255||strlen($city)>120||strlen($postal)>16)throw new GovernmentTaxQuoteException('delivery_address_invalid','The delivery address is too long.');
    return['address_line1'=>$line1,'city'=>$city,'state_code'=>$state,'postal_code'=>$postal,'country_code'=>$country];
}

function government_tax_delivery_fingerprint(array $address):string
{
    return hash('sha256',implode("\n",[
        strtoupper((string)$address['address_line1']),strtoupper((string)$address['city']),
        (string)$address['state_code'],preg_replace('/\s+/','',(string)$address['postal_code']),(string)$address['country_code'],
    ]));
}

function government_tax_minor_amount(int $taxableMinor,int $rateMillionths):int
{
    if($taxableMinor<0||$rateMillionths<0||$rateMillionths>1000000)throw new GovernmentTaxQuoteException('tax_calculation_invalid','The tax calculation inputs are invalid.');
    return intdiv(($taxableMinor*$rateMillionths)+500000,1000000);
}

function government_tax_snapshot(array $address,int $artworkMinor,int $shippingMinor,int $artworkTax,int $shippingTax,int $rate,string $reason,array $sourceVersionIds,string $ruleVersion,array $jurisdictions=[],array $extra=[]):array
{
    sort($sourceVersionIds,SORT_NUMERIC);sort($jurisdictions,SORT_STRING);
    $tax=$artworkTax+$shippingTax;$postalFingerprint=government_tax_delivery_fingerprint($address);
    $snapshot=[
        'snapshot_version'=>'government-tax-v1','buyer_country_code'=>$address['country_code'],'buyer_state_code'=>$address['state_code']!==''?$address['state_code']:null,
        'buyer_postal_fingerprint'=>$postalFingerprint,'artwork_minor'=>$artworkMinor,'shipping_minor'=>$shippingMinor,
        'artwork_tax_minor'=>$artworkTax,'shipping_tax_minor'=>$shippingTax,'tax_minor'=>$tax,'amount_minor'=>$artworkMinor+$shippingMinor+$tax,
        'tax_rate_millionths'=>$rate,'tax_reason_code'=>$reason,'tax_rule_version'=>$ruleVersion,'tax_source_version_ids'=>$sourceVersionIds,'jurisdiction_references'=>$jurisdictions,
    ]+$extra;
    $json=json_encode($snapshot,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    return$snapshot+[
        'buyer_address_line1'=>$address['address_line1'],'buyer_city'=>$address['city'],'buyer_postal_code'=>$address['postal_code'],
        'buyer_postal_fingerprint'=>$postalFingerprint,'tax_source_version_ids_json'=>json_encode($sourceVersionIds,JSON_THROW_ON_ERROR),
        'tax_snapshot_json'=>$json,'tax_snapshot_sha256'=>hash('sha256',$json),
    ];
}

/** The widest combined rate any United States jurisdiction publishes is under 12 per cent. */
const GOVERNMENT_TAX_DECLARED_RATE_CEILING_MILLIONTHS=120000;

function government_tax_declared_rate_is_valid(int $rateMillionths):bool
{
    return$rateMillionths>=0&&$rateMillionths<=GOVERNMENT_TAX_DECLARED_RATE_CEILING_MILLIONTHS;
}

/**
 * Fallback for a registered state whose official data this app does not yet include.
 * The studio supplies the rate its own state issued at registration; the artwork is
 * taxed at that rate and separately stated shipping is not. The decision records that
 * the studio, not a government file, is the source.
 *
 * @return array<string,mixed>
 */
function government_tax_declared_rate_quote(array $address,int $studioId,int $artworkMinor,int $shippingMinor,int $rateMillionths):array
{
    if(!government_tax_declared_rate_is_valid($rateMillionths))throw new GovernmentTaxQuoteException('declared_tax_rate_invalid','The sales tax rate saved for this studio is outside the range any United States jurisdiction publishes. Nothing was charged.');
    $artworkTax=government_tax_minor_amount($artworkMinor,$rateMillionths);
    return government_tax_snapshot($address,$artworkMinor,$shippingMinor,$artworkTax,0,$rateMillionths,'registered_destination_declared_rate',[],'studio-declared-rate-v1:artwork_taxable:separately_stated_shipping_exempt',['studio:'.$studioId.':'.(string)$address['state_code']]);
}

/**
 * A studio outside the United States (owner decision, 16 October 2026, issue
 * #676; replaces the 13 October "added on top" rule). The price the artist
 * typed already includes their own tax or VAT. Delivered inside the home area
 * (the EU for an EU artist, otherwise the artist's own country) the buyer pays
 * exactly that price and the tax inside it is recorded. Delivered outside, the
 * tax comes off the artwork and the separately charged shipping. Rate 0 records
 * no tax. The studio, not a government file, is recorded as the source.
 *
 * The record keeps each amount without tax plus the tax inside it, so the
 * total is still artwork + shipping + tax and equals what the buyer pays.
 *
 * @return array<string,mixed>
 */
function government_tax_international_declared_quote(PDO $pdo,int $studioId,array $buyerAddress,int $artworkMinor,int $shippingMinor,bool $collectTax):array
{
    if($studioId<1||$artworkMinor<1||$shippingMinor<0)throw new GovernmentTaxQuoteException('tax_calculation_invalid','The checkout amount is invalid.');
    $address=government_tax_normalize_delivery_address($buyerAddress);
    $query=$pdo->prepare('SELECT country_code,declared_rate_millionths FROM studio_tax_profiles WHERE studio_id=:studio_id LIMIT 1');$query->execute(['studio_id'=>$studioId]);$profile=$query->fetch(PDO::FETCH_ASSOC);
    $country=strtoupper((string)($profile['country_code']??''));
    if(!is_array($profile)||$country==='US'||preg_match('/^[A-Z]{2}$/',$country)!==1)throw new GovernmentTaxQuoteException('seller_tax_profile_not_verified','The studio business address must be saved before checkout.');
    if(!$collectTax)return government_tax_zero_quote($address,$artworkMinor,$shippingMinor,'collection_disabled');
    if($profile['declared_rate_millionths']===null)throw new GovernmentTaxQuoteException('declared_tax_rate_needed','The studio has not set its tax rate yet. Nothing was charged.');
    $rate=(int)$profile['declared_rate_millionths'];
    if($rate<0||$rate>300000)throw new GovernmentTaxQuoteException('declared_tax_rate_invalid','The tax rate saved for this studio is invalid. Nothing was charged.');
    // Stored in payment_checkouts.tax_rule_version, VARCHAR(80): keep every rule label within 80 characters.
    $ruleVersion='studio-declared-vat-v2:home_area_buyers:price_includes_vat:removed_outside';
    $artworkTax=studio_vat_inside_minor($artworkMinor,$rate);$shippingTax=studio_vat_inside_minor($shippingMinor,$rate);
    $inside=studio_vat_delivered_in_home_area($country,$address['country_code']);
    $extra=['price_includes_tax'=>true,'seller_country_code'=>$country,'home_area'=>studio_vat_home_area($country),'listed_artwork_minor'=>$artworkMinor,'listed_shipping_minor'=>$shippingMinor,'declared_rate_millionths'=>$rate,'tax_removed_minor'=>$inside?0:$artworkTax+$shippingTax];
    $references=['studio:'.$studioId.':'.$country];
    if(!$inside)return government_tax_snapshot($address,$artworkMinor-$artworkTax,$shippingMinor-$shippingTax,0,0,0,'delivery_outside_home_area',[],$ruleVersion,$references,$extra);
    return government_tax_snapshot($address,$artworkMinor-$artworkTax,$shippingMinor-$shippingTax,$artworkTax,$shippingTax,$rate,'home_area_price_includes_tax',[],$ruleVersion,$references,$extra);
}

/**
 * A US studio selling through PayPal: the artist typed their sales
 * tax rate once. Buyers in the studio's own state pay it on the artwork;
 * separately stated shipping is not taxed, as with the other US typed rate.
 * Buyers in other states or countries pay none (owner decision, 14 October 2026).
 *
 * @return array<string,mixed>
 */
function government_tax_us_typed_rate_quote(PDO $pdo,int $studioId,array $buyerAddress,int $artworkMinor,int $shippingMinor,bool $collectTax):array
{
    if($studioId<1||$artworkMinor<1||$shippingMinor<0)throw new GovernmentTaxQuoteException('tax_calculation_invalid','The checkout amount is invalid.');
    $address=government_tax_normalize_delivery_address($buyerAddress);
    $query=$pdo->prepare('SELECT country_code,state_code,declared_rate_millionths FROM studio_tax_profiles WHERE studio_id=:studio_id LIMIT 1');$query->execute(['studio_id'=>$studioId]);$profile=$query->fetch(PDO::FETCH_ASSOC);
    $state=strtoupper((string)($profile['state_code']??''));
    if(!is_array($profile)||strtoupper((string)($profile['country_code']??''))!=='US'||preg_match('/^[A-Z]{2}$/',$state)!==1)throw new GovernmentTaxQuoteException('seller_tax_profile_not_verified','The studio business address must be saved before checkout.');
    if(!$collectTax)return government_tax_zero_quote($address,$artworkMinor,$shippingMinor,'collection_disabled');
    if($profile['declared_rate_millionths']===null)throw new GovernmentTaxQuoteException('declared_tax_rate_needed','The studio has not set its sales tax rate yet. Nothing was charged.');
    $rate=(int)$profile['declared_rate_millionths'];
    if(!government_tax_declared_rate_is_valid($rate))throw new GovernmentTaxQuoteException('declared_tax_rate_invalid','The sales tax rate saved for this studio is invalid. Nothing was charged.');
    // Stored in payment_checkouts.tax_rule_version, VARCHAR(80): keep every rule label within 80 characters.
    $ruleVersion='studio-typed-us-rate-v1:seller_state_buyers:artwork_taxable:shipping_exempt';
    if($address['country_code']!=='US'||$address['state_code']!==$state)return government_tax_snapshot($address,$artworkMinor,$shippingMinor,0,0,0,'buyer_outside_seller_state',[],$ruleVersion,['studio:'.$studioId.':US-'.$state]);
    $artworkTax=government_tax_minor_amount($artworkMinor,$rate);
    return government_tax_snapshot($address,$artworkMinor,$shippingMinor,$artworkTax,0,$rate,'seller_state_declared_rate',[],$ruleVersion,['studio:'.$studioId.':US-'.$state]);
}

function government_tax_zero_quote(array $address,int $artworkMinor,int $shippingMinor,string $reason):array
{
    return government_tax_snapshot($address,$artworkMinor,$shippingMinor,0,0,0,$reason,[],'government-tax-v1');
}

/** @return array<string,mixed> */
function government_tax_quote(PDO $pdo,int $studioId,array $buyerAddress,int $artworkMinor,int $shippingMinor,bool $collectTax,DateTimeImmutable $now):array
{
    if($studioId<1||$artworkMinor<1||$shippingMinor<0)throw new GovernmentTaxQuoteException('tax_calculation_invalid','The checkout amount is invalid.');
    $address=government_tax_normalize_delivery_address($buyerAddress);
    $profileQuery=$pdo->prepare('SELECT state_code,country_code,verification_state FROM studio_tax_profiles WHERE studio_id=:studio_id LIMIT 1');$profileQuery->execute(['studio_id'=>$studioId]);$profile=$profileQuery->fetch(PDO::FETCH_ASSOC);
    if(!is_array($profile)||(string)($profile['country_code']??'')!=='US'||(string)($profile['verification_state']??'')!=='verified')throw new GovernmentTaxQuoteException('seller_tax_profile_not_verified','The studio business and tax address must be verified before checkout.');
    if(!$collectTax)return government_tax_zero_quote($address,$artworkMinor,$shippingMinor,'collection_disabled');
    if($address['country_code']!=='US')return government_tax_zero_quote($address,$artworkMinor,$shippingMinor,'international_destination');
    $registration=$pdo->prepare("SELECT declared_rate_millionths FROM studio_tax_registrations WHERE studio_id=:studio_id AND state_code=:state_code AND registration_state='confirmed' LIMIT 1");$registration->execute(['studio_id'=>$studioId,'state_code'=>$address['state_code']]);
    $registrationRow=$registration->fetch(PDO::FETCH_ASSOC);
    if(!is_array($registrationRow))return government_tax_zero_quote($address,$artworkMinor,$shippingMinor,'destination_not_registered');
    $declaredRate=($registrationRow['declared_rate_millionths']??null)===null?null:(int)$registrationRow['declared_rate_millionths'];

    $stamp=$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $versionQuery=$pdo->prepare("SELECT v.id,v.source_key,v.artifact_sha256,v.parser_version,r.source_format,r.boundary_method FROM tax_source_versions v JOIN tax_source_registry r ON r.source_key=v.source_key WHERE r.jurisdiction_code=:state AND v.validation_state='promoted' AND v.effective_from<=:moment AND (v.effective_to IS NULL OR v.effective_to>:moment) AND v.expires_at>:moment ORDER BY v.id DESC LIMIT 1");
    $versionQuery->execute(['state'=>$address['state_code'],'moment'=>$stamp]);
    $version=$versionQuery->fetch(PDO::FETCH_ASSOC);
    if(!is_array($version)){
        $known=$pdo->prepare("SELECT 1 FROM tax_source_versions v JOIN tax_source_registry r ON r.source_key=v.source_key WHERE r.jurisdiction_code=:state AND v.validation_state='promoted' LIMIT 1");$known->execute(['state'=>$address['state_code']]);
        $hasOfficialHistory=$known->fetchColumn()!==false;
        if(!$hasOfficialHistory&&$declaredRate!==null)return government_tax_declared_rate_quote($address,$studioId,$artworkMinor,$shippingMinor,$declaredRate);
        throw new GovernmentTaxQuoteException($hasOfficialHistory?'government_tax_data_stale':'government_tax_data_needed','Current official tax data is unavailable for this registered destination. Nothing was charged.');
    }
    $versionId=(int)$version['id'];$boundaryMethod=(string)$version['boundary_method'];
    $product=government_tax_effective_rule($pdo,'tax_product_rules',$versionId,$address['state_code'],$stamp,"product_category='fine_art'");
    if(!is_array($product)||(string)$product['taxability_state']==='unsupported')throw new GovernmentTaxQuoteException('product_tax_rule_unsupported','The official fine-art tax rule is unavailable for this destination. Nothing was charged.');
    $shipping=$shippingMinor===0?['shipping_taxability'=>'exempt','reason_code'=>'no_shipping_charge']:government_tax_effective_rule($pdo,'tax_shipping_rules',$versionId,$address['state_code'],$stamp,'1=1');
    if(!is_array($shipping)||in_array((string)$shipping['shipping_taxability'],['unsupported','conditional'],true))throw new GovernmentTaxQuoteException('shipping_tax_rule_unsupported','The official shipping tax rule is unavailable for this destination. Nothing was charged.');

    $jurisdictionIds=government_tax_destination_jurisdiction_ids($pdo,$versionId,$address,$boundaryMethod,$stamp);
    if($jurisdictionIds===[])throw new GovernmentTaxQuoteException('delivery_jurisdiction_unresolved','The official tax jurisdiction could not be resolved from this address. Nothing was charged.');
    $placeholders=implode(',',array_fill(0,count($jurisdictionIds),'?'));
    $rates=$pdo->prepare("SELECT r.jurisdiction_id,r.rate_millionths,j.source_jurisdiction_id FROM tax_rates r JOIN tax_jurisdictions j ON j.id=r.jurisdiction_id AND j.version_id=r.version_id WHERE r.version_id=? AND r.jurisdiction_id IN ({$placeholders}) AND r.effective_from<=? AND (r.effective_to IS NULL OR r.effective_to>?) ORDER BY r.jurisdiction_id");
    $rates->execute([$versionId,...$jurisdictionIds,$stamp,$stamp]);$rateRows=$rates->fetchAll(PDO::FETCH_ASSOC);
    if(count($rateRows)!==count(array_unique($jurisdictionIds)))throw new GovernmentTaxQuoteException('government_tax_rate_missing','A current official rate is missing for this destination. Nothing was charged.');
    $combined=0;$references=[];foreach($rateRows as$row){$combined+=(int)$row['rate_millionths'];$references[]=(string)$row['source_jurisdiction_id'];}
    if($combined>1000000)throw new GovernmentTaxQuoteException('government_tax_rate_invalid','The official tax rate is invalid. Nothing was charged.');
    $artworkTax=(string)$product['taxability_state']==='taxable'?government_tax_minor_amount($artworkMinor,$combined):0;
    $shippingTax=(string)$shipping['shipping_taxability']==='taxable'?government_tax_minor_amount($shippingMinor,$combined):0;
    $ruleVersion='government-tax-v1:'.(string)$version['parser_version'].':'.(string)$product['reason_code'].':'.(string)$shipping['reason_code'];
    return government_tax_snapshot($address,$artworkMinor,$shippingMinor,$artworkTax,$shippingTax,$combined,'registered_destination_taxed',[$versionId],$ruleVersion,$references);
}

function government_tax_effective_rule(PDO $pdo,string $table,int $versionId,string $state,string $stamp,string $extraWhere):?array
{
    if(!in_array($table,['tax_product_rules','tax_shipping_rules'],true))throw new LogicException('Unsupported tax rule table.');
    $query=$pdo->prepare("SELECT * FROM {$table} WHERE version_id=:version_id AND state_code=:state AND {$extraWhere} AND effective_from<=:moment AND (effective_to IS NULL OR effective_to>:moment) ORDER BY CASE WHEN jurisdiction_id IS NULL THEN 1 ELSE 0 END,id DESC LIMIT 1");
    $query->execute(['version_id'=>$versionId,'state'=>$state,'moment'=>$stamp]);$row=$query->fetch(PDO::FETCH_ASSOC);return is_array($row)?$row:null;
}

/** @return list<int> */
function government_tax_destination_jurisdiction_ids(PDO $pdo,int $versionId,array $address,string $boundaryMethod,string $stamp):array
{
    if(in_array($boundaryMethod,['none','state_rule','district_rule'],true)){
        $query=$pdo->prepare("SELECT id FROM tax_jurisdictions WHERE version_id=:version_id AND state_code=:state AND jurisdiction_level='state' ORDER BY id");$query->execute(['version_id'=>$versionId,'state'=>$address['state_code']]);return array_map('intval',$query->fetchAll(PDO::FETCH_COLUMN));
    }
    $postalDigits=preg_replace('/\D/','',(string)$address['postal_code']);$zip=substr($postalDigits,0,5);$plus4=strlen($postalDigits)>=9?substr($postalDigits,5,4):null;
    $street=government_tax_parse_street_address((string)$address['address_line1']);
    if($street!==null){
        $query=$pdo->prepare("SELECT jurisdiction_id,address_low,address_high,parity,street_predirectional,street_name,street_suffix,street_postdirectional,secondary_abbreviation,secondary_low,secondary_high,secondary_parity,plus4 FROM tax_address_boundaries WHERE version_id=:version_id AND state_code=:state AND postal_code=:zip AND UPPER(city_name)=:city AND effective_from<=:moment AND (effective_to IS NULL OR effective_to>:moment) ORDER BY jurisdiction_id");
        $query->execute(['version_id'=>$versionId,'state'=>$address['state_code'],'zip'=>$zip,'city'=>strtoupper((string)$address['city']),'moment'=>$stamp]);$exact=[];$unitExact=[];
        foreach($query->fetchAll(PDO::FETCH_ASSOC)as$row){
            if(!government_tax_address_boundary_matches($row,$street,$plus4))continue;
            $exact[]=(int)$row['jurisdiction_id'];
            if(government_tax_address_boundary_is_secondary($row))$unitExact[]=(int)$row['jurisdiction_id'];
        }
        $resolved=$unitExact!==[]?$unitExact:$exact;
        $resolved=array_values(array_unique($resolved));sort($resolved,SORT_NUMERIC);if($resolved!==[])return$resolved;
    }
    if(in_array($boundaryMethod,['official_address','official_local_destination'],true))return[];
    $sql="SELECT DISTINCT jurisdiction_id FROM tax_postal_boundaries WHERE version_id=:version_id AND state_code=:state AND postal_code<=:zip AND postal_code_high>=:zip AND effective_from<=:moment AND (effective_to IS NULL OR effective_to>:moment)";
    $params=['version_id'=>$versionId,'state'=>$address['state_code'],'zip'=>$zip,'moment'=>$stamp];
    if($plus4!==null){$sql.=' AND (plus4_low IS NULL OR (plus4_low<=:plus4 AND plus4_high>=:plus4))';$params['plus4']=$plus4;}else{$sql.=' AND plus4_low IS NULL';}
    $query=$pdo->prepare($sql.' ORDER BY jurisdiction_id');$query->execute($params);return array_map('intval',$query->fetchAll(PDO::FETCH_COLUMN));
}

