<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
function render_shipping_document_details(array $sale,array $art): void
{
    $recorded=static fn($value)=>trim((string)$value)!==''?(string)$value:'Not recorded';
    $date=static fn($value)=>!empty($value)?studio_format_date('M j, Y',(string)$value,isset($sale['studio_id'])?(int)$sale['studio_id']:null):'Not recorded';
    $statuses=['not_started'=>'Not shipped','unfulfilled'=>'Not shipped','pending'=>'Not shipped','packing'=>'Being packed','shipped'=>'Shipped','delivered'=>'Delivered','collected'=>'Collected'];
    $packed=[];foreach(['packed_height','packed_width','packed_depth'] as $field){if(empty($art[$field])){$packed=[];break;}$packed[]=decimal_display($art[$field]);}
    $charge=($sale['shipping_price_mode']??'')==='included'?'Included in the artwork price':(($sale['shipping_price_mode']??'')==='not_set'?'Not recorded':format_money((int)$sale['shipping_minor'],$sale['currency_code']));
    $groups=[
        'Shipment'=>['Sale reference'=>$sale['sale_number']??$sale['id'],'Status'=>$statuses[$sale['fulfillment_status']??'']??$recorded($sale['fulfillment_status']??''),'Courier'=>$recorded($sale['carrier']??''),'Tracking number'=>$recorded($sale['tracking_number']??''),'Shipped on'=>$date($sale['shipped_at']??null),'Delivered on'=>$date($sale['delivered_at']??null)],
        'Packing details'=>['Container'=>$recorded(ucfirst((string)($art['packing_type']??''))),'Packed size'=>$packed?implode(' × ',$packed).' '.$art['dimension_unit']:'Not recorded','Artwork weight'=>!empty($art['weight'])?decimal_display($art['weight']).' '.($art['weight_unit']??'lb'):'Not recorded','Pieces in this artwork'=>(string)max(1,(int)($art['panel_count']??1))],
        'Value and charges'=>['Artwork value'=>format_money((int)$sale['artwork_minor'],$sale['currency_code']),'Shipping charged to collector'=>$charge],
    ];
    ?><div class="shipping-document-details"><?php foreach($groups as $title=>$rows):?><section><h2><?=h($title)?></h2><dl><?php foreach($rows as $label=>$value):?><div><dt><?=h($label)?></dt><dd><?=h((string)$value)?></dd></div><?php endforeach?></dl></section><?php endforeach?></div><p class="shipping-document-note">Packed size includes the packaging. Artwork weight does not. Confirm the final parcel weight and insurance with your courier before sending.</p><?php
}
