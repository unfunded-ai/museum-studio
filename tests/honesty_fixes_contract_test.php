<?php
declare(strict_types=1);
// Job #626 honesty fixes: what Studio prints or promises must be true.
if(PHP_SAPI!=='cli')exit;
define('STUDIO_OPS',true);
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
function studio_setting(int $id,string $key,mixed $default=''):mixed{return $GLOBALS['hf_settings'][$key]??$default;}
$root=dirname(__DIR__);
$src=static fn(string $f):string=>(string)file_get_contents($root.'/'.$f);
require $root.'/public/app/shipping_pricing.php';

// 1. Editions
$gallery=$src('public/app/public_gallery.php');
check(!str_contains($gallery,"?:'Unique, 1 of 1'"),'public page never invents "Unique, 1 of 1"');
$record=$src('public/app/record.php');
check(str_contains($record,'name="edition_text"')&&str_contains($record,"edition_text = :edition"),'Facts tab shows and saves the edition');

// 2. Inches or centimeters, never both
check(!str_contains($gallery,'2.54'),'public page adds no centimeter conversion');
check(!str_contains($src('public/app/settings_approved.php'),"'both'=>'Both'"),'Settings no longer offers Both');
$GLOBALS['hf_settings']=['measurement_unit'=>'both'];
require $root.'/public/app/studio_formats.php';
check(studio_measurement_unit(1,'DK')==='in','a studio saved as both keeps inches');

// 3. Contact page emails the artist
check(str_contains($src('public/app/microsite_contact.php'),'notify_contact_message('),'contact form emails the artist');
check(str_contains($src('public/app/mail.php'),'function notify_contact_message('),'mail.php has the contact notification');

// 4. Statistics currency
$modules=$src('public/app/modules.php');
preg_match('/function statistics_compact_money.*?\n}\n/s',$modules,$m);
check(isset($m[0])&&!str_contains($m[0],"return '$'"),'monthly bar amounts are not hard-coded to $');

// 5. Monthly summary switch hidden
check(!str_contains($src('public/app/settings_approved.php'),"'email_monthly_summary','Monthly summary"),'Monthly summary switch is hidden');

// 6. A self-hosted copy has nobody to review a closing request, so there is no such card
$settings=$src('public/app/settings_approved.php');
check(!str_contains($settings,'request_account_closing')&&!str_contains($settings,'Close your account'),'no close-account request card');

// 7. One "you keep" calculation
$GLOBALS['hf_settings']=[];
$work=['price_minor'=>100000,'shipping_cost_minor'=>20000,'shipping_price_mode'=>'separate','shipping_charge_minor'=>15000,'studio_id'=>1];
check(artwork_keep_minor($work)===95000,'you keep includes shipping charged to the buyer');
check(artwork_keep_minor(['price_minor'=>100000,'shipping_cost_minor'=>20000,'shipping_price_mode'=>'included','studio_id'=>1])===80000,'included shipping is not added');
check(str_contains($src('public/studio/index.php'),'artwork_keep_minor($artwork)')&&substr_count($record,'artwork_keep_minor(')>=2,'list and artwork page use the same calculation');

// 8. Help text
$purpose=$src('public/assets/studio-page-purpose.js');
check(!str_contains($purpose,'export buttons are not available yet'),'Account help no longer denies the exports');
check(!str_contains($settings,'reference for future artwork descriptions'),'artist statement help no longer says the writer reads it');
// 9. Supervisor review of 51f3855
check(studio_chart_money(770000,'DKK','4.500,00')==='kr 7,7k'&&studio_chart_money(770000,'USD','4,500.00')==='$7.7k','chart labels use one short money format');
$dashboardJs=$src('public/assets/studio-dashboard.js');
check(str_contains($dashboardJs,'dashboardData?.chart_symbol')&&!str_contains($dashboardJs,'narrowSymbol')&&substr_count($src('public/studio/studio-dashboard-data.php'),"studio_currency_short_symbol(\$currency)")===2,'Today chart uses the same short symbol as Statistics');
check(str_contains($modules,'function statistics_week_range(')&&!str_contains($modules,"date('j',\$weekA)"),'busiest week is a real date range');
check(!str_contains($settings,"'email_ai_done','Museum.Studio has finished a description'")&&!str_contains($settings,"'email_drafts_ready','Your drafts are ready to review'"),'unfinished description and draft email switches are hidden');
check(str_contains($record,'placeholder="For example, 2/10"')&&str_contains($record,"'What do I write here?')?> <span class=\"optional\">"),'edition example and label spacing');
check(!str_contains($src('public/app/shipping_pricing.php'),'—'),'shipping choices carry no em dash');
check(!str_contains($src('public/studio/index.php'),'start your catalogue')&&!str_contains($record,'In my catalogue it is'),'US spelling: catalog');
check(str_contains($settings,"'ZIP code':'Postcode'"),'Studio address uses ZIP code like Selling');
check(str_contains($settings,'Only works you add from now on start in this unit'),'Measurements help says it applies to new works only');
// 10. Second picture review of c822068
$index=$src('public/studio/index.php');
check(!str_contains($index,'YOUR CATALOGUE')&&str_contains($index,'YOUR CATALOG<'),'Your works heading says catalog');
check(!str_contains($index,'Unique, 1 of 1 or 2/10')&&str_contains($index,'name="edition_text" maxlength="120" value="<?= h($old[\'edition_text\'] ?? \'\') ?>" placeholder="For example, 2/10"'),'Add a work edition example matches the Facts tab');
check(str_contains($index,'form-grid--year-unit')&&str_contains($src('public/assets/mobile.css'),'.form-grid.form-grid--year-unit{grid-template-columns:repeat(2,minmax(0,1fr))}'),'phone unit box has room for Centimeters');
check(substr_count($record,'<span class="record-checkbox-text">')===2&&str_contains($src('public/assets/app.css'),'.record-checkbox-text { flex: 1 1 0; min-width: 0; }'),'Price tab tick boxes sit beside their words');
check(str_contains($record,"\$shipping = (int) (\$artwork['shipping_cost_minor'] ?? 0) > 0 ?"),'empty shipping cost box stays empty');
check(!str_contains($record,'M12 2v20M17 6H9.5')&&!str_contains($dashboardJs,'M12 5.5v13'),'no dollar icons on Today or the record');
check(str_contains($index,"t('today.prices.between','{low} to {high}'")&&!str_contains($index,"'1k to 2.5k'")&&studio_chart_money(100000,'DKK','4.500,00')==='kr 1k'&&studio_chart_money(250000,'DKK','4.500,00')==='kr 2,5k','price spread uses the short money format');
check(!str_contains($record,'goes straight to the state')&&str_contains($record,"'{tax} is never in these numbers. Checkout adds it on top of the price.'")&&str_contains($record,'studio_sale_tax_name($countryCode)'),'Price tab tax line uses the studio\'s own tax word');
check(str_contains($dashboardJs,'const W = Math.max(280, Math.min(920, hostWidth));')&&str_contains($dashboardJs,"window.addEventListener('resize'"),'Today chart is drawn at its real width on a phone');
check(str_contains($settings,'New works start in this unit. Each work keeps the unit it was entered in.'),'Measurements says in plain words what it changes');
// 11. Third picture review of 8bb266f
$selling=$src('public/app/selling_settings.php');
check(str_contains($selling,'function studio_sale_tax_name(')&&!str_contains($index,'passed straight to the state')&&str_contains($index,"'{tax} is not in either number. Checkout adds it on top of the price.',['tax'=>studio_sale_tax_name("),'Today keep card uses the studio\'s own tax name');
check(str_contains($record,"<span>Shipping costs you</span><b><?= \$shipping > 0 ? h(format_money(\$shipping, \$currency)) : 'Not set' ?></b>")&&!str_contains($record,"'nothing yet'"),'record side card says Not set, never a zero shipping cost');
check(str_contains($index,"<span class=\"table-label\">Shipping</span><?=(int)\$artwork['shipping_cost_minor']>0?")&&str_contains($index,":'Not set'?></div>"),'Your works says Not set, never a zero shipping cost');
check(studio_money_input_value(267000,'4.500,00')==='2.670,00'&&studio_money_input_value(267000,'4,500.00')==='2,670.00'&&studio_money_input_value(267000,'4 500,00')==='2 670,00','price boxes show the studio\'s number style');
check(studio_money_input_plain('2.670,00','4.500,00')==='2670.00'&&studio_money_input_plain('2670.50','4.500,00')==='2670.50'&&studio_money_input_plain('2 670,5','4 500,00')==='2670.5'&&studio_money_input_plain('2,670.00','4,500.00')==='2,670.00'&&studio_money_input_plain('','4.500,00')==='','price boxes read back in the studio\'s number style');
check(str_contains($record,"\$priceRaw = studio_money_input_plain(")&&str_contains($record,"studio_money_input_value((int) \$artwork['price_minor'])"),'asking price box uses the studio\'s number style');
check(str_contains($index,'form-grid--three form-grid--sizes')&&str_contains($src('public/assets/mobile.css'),'.app-page .form-grid.form-grid--sizes{align-items:end}'),'phone Add a work size boxes line up');
echo "Honesty fixes contract passed.\n";
