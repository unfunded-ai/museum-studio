<?php
declare(strict_types=1);
define('STUDIO_OPS', true);
require dirname(__DIR__) . '/public/app/artworks.php';
require dirname(__DIR__) . '/public/app/shipping_pricing.php';
function h(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function field_help(string $v, string $label=''): string { return '<span title="'.h($v).'">?</span>'; }
function studio_setting(int $id, string $key, mixed $default=null): mixed { return $default; }
$checks=0;
function shipping_check(bool $ok, string $message): void { global $checks; $checks++; if(!$ok)throw new RuntimeException($message); }
$work=['studio_id'=>1,'price_minor'=>100000,'shipping_cost_minor'=>7654321,'currency_code'=>'USD'];
shipping_check(artwork_shipping_pricing($work)['mode']==='not_set','Unset must not promise included shipping.');
shipping_check(shipping_pricing_line(artwork_shipping_pricing($work),'USD')==='Shipping not included','Unknown shipping uses plain collector-facing language.');
shipping_check(artwork_shipping_pricing($work,['mode'=>'Included in the price'])['charge_minor']===0,'Respect existing studio inclusion.');
shipping_check(artwork_shipping_pricing($work,['mode'=>'Worked out per order'])['charge_minor']===null,'Do not invent a per-order price.');
$included=$work+['shipping_price_mode'=>'included','shipping_charge_minor'=>8000,'shipping_terms_note'=>'Only my own terms'];
$quoted=$work+['shipping_price_mode'=>'not_set','shipping_charge_minor'=>8000];
shipping_check(artwork_shipping_pricing($quoted,['mode'=>'Included in the price'])['mode']==='not_set','Artwork quote-only choice overrides an included studio default.');
shipping_check(shipping_pricing_input(['shipping_price_mode'=>'not_set','shipping_charge'=>'8000'],$work)['charge_minor']===null,'Quote-only choice saves without a stale shipping charge.');
shipping_check(artwork_shipping_pricing($included)['charge_minor']===0,'Included shipping must not add a stale amount.');
$separate=$work+['shipping_price_mode'=>'separate','shipping_charge_minor'=>12500];
shipping_check(artwork_shipping_pricing($separate)['charge_minor']===12500,'Use subscriber charge, never private cost.');
shipping_check(artwork_shipping_pricing(array_replace($separate,['shipping_charge_minor'=>0]))['mode']==='separate','An explicit zero must not change the subscriber mode.');
shipping_check(artwork_shipping_pricing(array_replace($separate,['shipping_charge_minor'=>null]))['mode']==='not_set','Missing amount must not look free.');
$input=shipping_pricing_input(['shipping_price_mode'=>'separate','shipping_charge'=>'125.50','shipping_terms_note'=>'  Worldwide by my arrangement  '],$work);
shipping_check($input===['mode'=>'separate','charge_minor'=>12550,'note'=>'Worldwide by my arrangement'],'Validate but do not impose geographic rules.');
$saved=shipping_pricing_input([], $separate);
shipping_check($saved['mode']==='separate'&&$saved['charge_minor']===12500,'Older forms preserve newer shipping fields.');
shipping_check(shipping_pricing_input(['shipping_price_mode'=>'included','shipping_charge'=>'invalid'], $work)['charge_minor']===null,'Irrelevant charge must not block included shipping.');
foreach(['', '-1', '1e3', '1.234', '1..2', 'words', str_repeat('9',30), [], null] as $raw){
    try{shipping_pricing_input(['shipping_price_mode'=>'separate','shipping_charge'=>$raw],$work);shipping_check(false,'Accepted invalid amount');}catch(InvalidArgumentException){shipping_check(true,'Rejected invalid amount');}
}
foreach([['shipping_price_mode'=>'automatic'],['shipping_price_mode'=>[]],['shipping_price_mode'=>'included','shipping_terms_note'=>[]],['shipping_price_mode'=>'included','shipping_terms_note'=>str_repeat('ø',1001)]] as $bad){
    try{shipping_pricing_input($bad,$work);shipping_check(false,'Accepted invalid terms');}catch(InvalidArgumentException){shipping_check(true,'Rejected invalid terms');}
}
shipping_check(shipping_pricing_input(['shipping_price_mode'=>'included','shipping_terms_note'=>str_repeat('ø',1000)],$work)['note']===str_repeat('ø',1000),'Unicode note boundary.');
$agreement=shipping_pricing_agreement($included,'');
shipping_check($agreement['mode']==='included'&&$agreement['charge_minor']===0,'Default offer does not add private costs.');
shipping_check(shipping_pricing_agreement($included,'25')['charge_minor']===2500,'Subscriber may override an offer charge.');
shipping_check(shipping_pricing_agreement($work,'')['mode']==='not_set','Unknown shipping stays unknown.');
ob_start();render_shipping_pricing_summary($separate);$html=ob_get_clean();
shipping_check(str_contains($html,'$1,125.00')&&str_contains($html,'$125.00'),'Show exact artwork plus shipping.');
shipping_check(!str_contains($html,'76,543.21'),'Private cost must never appear.');
ob_start();render_shipping_pricing_summary(array_replace($included,['shipping_terms_note'=>'<script>alert(1)</script>']));$html=ob_get_clean();
shipping_check(!str_contains($html,'<script>')&&str_contains($html,'&lt;script&gt;'),'Escape subscriber notes.');
shipping_check(!str_contains($html,'Artwork + shipping:'),'Included price is not added twice.');
$root=dirname(__DIR__);
$modules=file_get_contents($root.'/public/app/modules.php');
shipping_check(!str_contains($modules,"? (int) \$artwork['shipping_cost_minor'] : money_to_minor"),'Buyer charges must not default from private costs.');
$record=file_get_contents($root.'/public/app/record.php');
shipping_check(substr_count($record,"'shipping_price_mode','shipping_charge_minor','shipping_terms_note'")===2,'Duplicate and restore preserve the shipping choice.');
shipping_check(str_contains($record,'shipping_pricing_input($_POST, $artwork)'),'Real save handler validates the input.');
$public=file_get_contents($root.'/public/app/public_gallery.php');
shipping_check(!str_contains($public,'render_shipping_pricing_summary($work, true)'), 'Catalogue cards keep shipping information on the individual artwork page.');
shipping_check(!str_contains($public,'render_shipping_pricing_summary($w, true)'), 'Related-work cards keep shipping information on the work itself.');
shipping_check(str_contains($public,"\$showGallery['price']&&\$work['availability_status']!=='sold'"), 'Sold catalogue works do not disclose prices.');
shipping_check(str_contains($public,"\$showPage['price']&&\$art['availability_status']!=='sold'"), 'Sold artwork pages do not disclose prices.');
shipping_check(str_contains($public,"\$showGallery['status']&&\$work['availability_status']!=='available'"), 'Available catalogue works do not need a status label.');
// The artist's saved order now takes precedence over availability. Mixed-state
// ordering is exercised against the actual query in catalogue_public_order_test.php.
shipping_check(!str_contains($public,"['shipping_cost_minor']"),'Public code must not read private estimates.');
shipping_check(str_contains($public,'p.shipping_price_mode,p.shipping_terms_note'),'Offers read frozen terms, not current artwork terms.');
echo "Shipping pricing contract: {$checks} checks passed.\n";
