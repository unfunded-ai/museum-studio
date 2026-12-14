<?php
declare(strict_types=1);
ob_start();
require __DIR__.'/plan_access_requests_database_test.php';
$owner+=['display_name'=>'Fixture Artist','email'=>'fixture@example.test','country_code'=>'US','studio_name'=>'Fixture Studio','account_kind'=>'artist'];
foreach([['20',2000],['15',3500]] as [$amount,$expected]){
    $r=plan_request(['handler'=>'sales','owner'=>$owner,'post'=>['module_action'=>'refund','sale_id'=>$sale,'refund_confirmed'=>'yes','refund_kind'=>'partial','refund_amount'=>$amount,'refund_previous_minor'=>$expected-(int)round((float)$amount*100),'make_available'=>'1']]);
    $q=db()->prepare('SELECT status,refunded_minor FROM sales WHERE id=?');$q->execute([$sale]);$row=$q->fetch();
    request_check($row['status']==='paid'&&(int)$row['refunded_minor']===$expected,'Partial refund accumulates '.$amount.' without cancelling sale');
    request_check(get_artwork($sid,$sold)['availability_status']==='sold','Partial refund preserves sold inventory at capacity');
}
$r=plan_request(['handler'=>'sales','owner'=>$owner,'post'=>['module_action'=>'refund','sale_id'=>$sale,'refund_confirmed'=>'yes','refund_kind'=>'partial','refund_amount'=>'999','refund_previous_minor'=>3500]]);
request_check(str_contains(json_encode($r['flashes']),'less than the amount'),'Excess refund refused');
$r=plan_request(['handler'=>'sales','owner'=>$owner,'post'=>['module_action'=>'refund','sale_id'=>$sale,'refund_confirmed'=>'yes','refund_kind'=>'partial','refund_amount'=>'15','refund_previous_minor'=>2000]]);
request_check(str_contains(json_encode($r['flashes']),'record changed')&&(int)db()->query('SELECT refunded_minor FROM sales WHERE id='.(int)$sale)->fetchColumn()===3500,'Repeated partial refund submission is refused without changing the balance');
$r=plan_request(['handler'=>'sales','owner'=>$owner,'post'=>['module_action'=>'fulfillment','sale_id'=>$sale,'fulfillment_status'=>'shipped','carrier'=>'Fixture Carrier','tracking_number'=>'TEST-123']]);
$q=db()->prepare('SELECT tracking_number,carrier,fulfillment_status FROM sales WHERE id=?');$q->execute([$sale]);$row=$q->fetch();request_check($row['tracking_number']==='TEST-123'&&$row['fulfillment_status']==='shipped','Shipping request retains entered tracking');
request_check(signup_personalize('Hi Alex, welcome to Alex Rowan studio.','Jamie')==='Hi Jamie, welcome to Jamie studio.','Sample greeting uses artist name');
request_check(record_readiness_target('availability')[0]==='price'&&record_readiness_target('description')[0]==='words','Readiness links target actual editor tabs');
$refused=false;try{artwork_price_to_minor('9999999999999999999999999999');}catch(InvalidArgumentException $e){$refused=str_contains($e->getMessage(),'artwork price');}request_check($refused,'Oversized artwork price refused before integer conversion');
request_check(artwork_price_to_minor('99,999,999.99')===9999999999,'Valid ceiling price remains exact');
$_GET=['id'=>$contact];ob_start();render_contacts_page($owner);$html=(string)ob_get_clean();request_check(str_contains($html,'Purchases and offers')&&str_contains($html,'Private offers'),'Person record renders purchases and offers');
$_GET=[];ob_start();sample_content_controls('dashboard',['has_samples'=>true,'missing'=>false,'removable'=>0,'kept_artworks'=>4]);$html=(string)ob_get_clean();request_check(!str_contains($html,'Remove sample content'),'No removal button when nothing removable');
ob_start();sample_content_controls('dashboard',['has_samples'=>true,'missing'=>false,'removable'=>3,'kept_artworks'=>4]);$html=(string)ob_get_clean();request_check(str_contains($html,'data-sample-retained="4"'),'Confirmation carries retained artwork count');
// Allow full refund without the earlier capacity fixture blocking its inventory transition.
save_studio_setting(db(),$sid,'artist_plan_key','artist');
$r=plan_request(['handler'=>'sales','owner'=>$owner,'post'=>['module_action'=>'refund','sale_id'=>$sale,'refund_confirmed'=>'yes']]);
$q=db()->prepare('SELECT status,refunded_minor FROM sales WHERE id=?');$q->execute([$sale]);$row=$q->fetch();request_check($row['status']==='refunded'&&(int)$row['refunded_minor']===10000,'Full refund completes remaining balance only');
foreach(['receipt','certificate'] as $type){$_GET=['type'=>$type,'sale_id'=>$sale];ob_start();render_document_page($owner);$html=(string)ob_get_clean();request_check(str_contains($html,'fully refunded')&&http_response_code()===409,'Direct '.$type.' route blocked after full refund: '.http_response_code().' '.substr($html,0,160));}
$_GET=[];if(!is_dir($root.'/var'))mkdir($root.'/var',0777,true);
ob_start();render_sales_page($owner);$html=(string)ob_get_clean();file_put_contents($root.'/var/audit-polish-sales.html',$html);
file_put_contents($root.'/var/audit-fixture.json',json_encode(compact('sid','owner','real','sold','contact','sale','offer','token','database')));
echo "Polish request/render checks passed; retained database $database\n";ob_end_flush();
