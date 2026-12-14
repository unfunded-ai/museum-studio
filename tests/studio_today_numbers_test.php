<?php
declare(strict_types=1);define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/studio_time.php';
require dirname(__DIR__).'/public/app/artwork_sale_state.php';
require dirname(__DIR__).'/public/app/studio_today.php';
function studio_setting(int $id,string $key,mixed $default=null):mixed{return 'America/Los_Angeles';}
function check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
$works=[['id'=>1,'availability_status'=>'available','record_status'=>'published','price_minor'=>100,'shipping_cost_minor'=>10],['id'=>2,'availability_status'=>'available','record_status'=>'draft','price_minor'=>250,'shipping_cost_minor'=>20],['id'=>3,'availability_status'=>'reserved','record_status'=>'published','price_minor'=>900]];
$sales=[['artwork_id'=>1,'status'=>'paid','refunded_minor'=>0,'sold_on'=>null,'created_at'=>'2027-01-01 01:00:00','category'=>'painting','artwork_minor'=>100,'fee_minor'=>10],['artwork_id'=>3,'status'=>'unpaid','artwork_minor'=>900,'shipping_minor'=>20,'tax_minor'=>80]];
$inventory=studio_today_inventory($works,$sales);
check($inventory['counts']['sold']===1,'Recorded sale counts despite stale artwork status');
check(count($inventory['available'])===1 && $inventory['asking']===250,'Value and named count use identical available set');
check($inventory['shipping']===20,'Shipping uses same available set');
// Issue 647: every "for sale" number on Today is one set, published, shown on the site and available.
$forSaleWorks=[['id'=>11,'availability_status'=>'available','record_status'=>'published','public_site_visible'=>1,'price_minor'=>10,'shipping_cost_minor'=>0],['id'=>12,'availability_status'=>'available','record_status'=>'published','public_site_visible'=>0,'price_minor'=>20,'shipping_cost_minor'=>0],['id'=>13,'availability_status'=>'available','record_status'=>'draft','public_site_visible'=>1,'price_minor'=>30,'shipping_cost_minor'=>0]];
$forSaleInventory=studio_today_inventory($forSaleWorks,[]);
check(array_column($forSaleInventory['for_sale'],'id')===[11] && $forSaleInventory['counts']['available']===1,'Works for sale and For sale read the same set');
check(count($forSaleInventory['available'])===3 && $forSaleInventory['counts']['draft']===2,'Hidden and draft works stay in the value but not in For sale');
$data=studio_today_sales($sales,2026,2026,'USD',25);
check($data['money']['paid_sales']===1 && $data['months'][11]['painting']['value_minor']===100,'UTC January sale belongs to artist December');
check($data['money']['after_fees_minor']===90 && $data['money']['pending_minor']===1000,'Money totals retain paid/pending meanings');
$sales[0]['sold_on']='2027-01-01';$data=studio_today_sales($sales,2026,2026,'USD',25);
check($data['money']['paid_sales']===0 && in_array(2027,$data['years'],true),'Explicit civil date governs sale year');
$sales[0]['sold_on']=null;$sales[0]['shipping_cost_minor']=null;$sales[0]['shipping_minor']=0;
$sales[1]+=['sold_on'=>'2026-02-02','created_at'=>'2026-02-02 10:00:00','shipping_cost_minor'=>0,'fee_minor'=>0,'refunded_minor'=>0];
$stats=studio_statistics_calendar($sales,2026,25);
check($stats['kept'][12]===90 && $stats['totals']['c']===1 && $stats['week']['a']==='2026-12-31','Statistics uses same local sale date');
echo "Today numbers: 7 checks passed\n";
echo "Today numbers, one for-sale set (issue 647): 2 checks passed\n";
