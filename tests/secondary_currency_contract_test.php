<?php
declare(strict_types=1);
define('STUDIO_OPS', true);
require dirname(__DIR__).'/public/app/reference_rates_refresh.php';
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); echo 'PASS '.$message."\n"; }
function h(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function studio_setting(int $id, string $key, mixed $default = null): mixed { return $GLOBALS['settings'][$key] ?? $default; }
$now = strtotime('2026-10-13 16:00 UTC');
// Deliberately synthetic rates, never loaded into the live application cache.
$xml = '<gesmes:Envelope xmlns:gesmes="http://www.gesmes.org/xml/2002-08-01" xmlns="http://www.ecb.int/vocabulary/2002-08-01/eurofxref"><Cube><Cube time="2026-10-13"><Cube currency="USD" rate="1.25"/><Cube currency="DKK" rate="7.5"/><Cube currency="JPY" rate="150"/><Cube currency="CAD" rate="1.5"/></Cube></Cube></gesmes:Envelope>';
$rates = studio_reference_rates_parse($xml, $now);
check(studio_secondary_currency_estimate(10000,'EUR','USD',$rates,$now)==='USD 125.00','EUR to USD reference');
check(studio_secondary_currency_estimate(12500,'USD','DKK',$rates,$now)==='DKK 750.00','Cross rate uses the stored artwork currency');
check(studio_secondary_currency_estimate(12345,'EUR','JPY',$rates,$now)==='JPY 18,518','Zero decimal target rounds to actual minor unit');
check(studio_secondary_currency_estimate(123456,'EUR','USD',$rates,$now,'4.500,00')==='USD 1.543,20','Artist decimal and grouping choice');
check(studio_secondary_currency_estimate(123456,'EUR','USD',$rates,$now,'4 500,00')==='USD 1 543,20','Space grouping choice');
check(studio_secondary_currency_estimate(123456,'EUR','USD',$rates,$now,'4,500.00',true)==='USD 1,543','Public pages round the reference to whole units');
check(studio_secondary_currency_estimate(123456,'EUR','USD',$rates,$now,'4.500,00',true)==='USD 1.543','Whole units keep the artist grouping choice');
foreach ([['EUR','EUR',$rates,$now],['EUR','AED',$rates,$now],['EUR','USD',[],$now],['EUR','USD',$rates,strtotime('2026-10-12 UTC')]] as [$from,$to,$snapshot,$at]) check(studio_secondary_currency_estimate(10000,$from,$to,$snapshot,$at)===null,'Same/unsupported/missing/future rate omitted');
check(studio_secondary_currency_estimate(10000,'EUR','USD',$rates,strtotime('2027-10-13 UTC'))==='USD 125.00','Year-long outage retains last received rate');
check(studio_secondary_currency_estimate(20000,'EUR','USD',$rates,strtotime('2027-10-13 UTC'))==='USD 250.00','Changed main price recalculates using retained rate');
foreach (['<!DOCTYPE foo>'.$xml, str_replace('1.25','0',$xml),'<bad/>',str_replace('1.25','NaN',$xml)] as $invalid) {
    try { studio_reference_rates_parse($invalid,$now); throw new LogicException('Bad feed accepted'); } catch (RuntimeException $expected) { check(!$expected instanceof LogicException,'Invalid feed refused'); }
}
check(studio_secondary_currency_settings([], 'EUR')['secondary_currency_enabled']===false,'Off by default');
check(studio_secondary_currency_settings(['secondary_currency_enabled'=>'1','secondary_currency_code'=>'usd'],'EUR')===['secondary_currency_enabled'=>true,'secondary_currency_code'=>'USD'],'Enabled choice normalized');
try { studio_secondary_currency_settings(['secondary_currency_enabled'=>'1','secondary_currency_code'=>'EUR'],'EUR'); throw new LogicException('Same currency accepted'); } catch (InvalidArgumentException) { check(true,'Same primary and secondary rejected when enabled'); }
foreach (['USD','CAD','EUR','GBP','DKK','SEK','AED','JPY'] as $code) check(isset(studio_currency_choices()[$code]),'Catalog includes '.$code);
check(isset(studio_currency_choices('ZZZ')['ZZZ']),'Unknown saved legacy currency stays selectable');
$art=['record_status'=>'published','public_site_visible'=>1,'catalogue_status'=>'active','availability_status'=>'available','price_minor'=>10000,'currency_code'=>'EUR'];
$GLOBALS['settings']=['secondary_currency_enabled'=>true,'secondary_currency_code'=>'USD'];
foreach ([['record_status'=>'draft'],['public_site_visible'=>0],['catalogue_status'=>'archived'],['availability_status'=>'sold'],['availability_status'=>'returned'],['price_on_request'=>true]] as $patch) check(public_secondary_currency_markup(array_replace($art,$patch),1)==='','Hidden price never yields secondary markup');
check(public_secondary_currency_markup($art,1,false)==='','Main visibility switch gates estimate');
$root=dirname(__DIR__);$public=file_get_contents($root.'/public/app/public_gallery.php');
check(substr_count($public,'public_secondary_currency_markup(')===4,'Canonical gallery styles, detail and related works share display');
check(!str_contains(substr($public,strpos($public,'function render_public_price():')), 'public_secondary_currency_markup'),'Private offers retain their exact original amount');
check(str_contains(file_get_contents($root.'/public/app/public_page_cache.php'),'studio_reference_rates_valid'),'Cached public pages invalidate when reference rates change');
check(!str_contains(file_get_contents($root.'/public/app/secondary_currency.php'),'https://'),'Public display never fetches a network rate');
$file=sys_get_temp_dir().'/secondary-rates-'.bin2hex(random_bytes(6)).'.json';
try {
    studio_reference_rates_refresh($file,static fn():string=>$xml,$now);
    $before=file_get_contents($file);
    try { studio_reference_rates_refresh($file,static function():string{throw new RuntimeException('Network unavailable');},$now+86400); } catch(RuntimeException) {}
    check(file_get_contents($file)===$before,'Network failure preserves cache bytes and dates');
    try { studio_reference_rates_refresh($file,static fn():string=>'<bad/>',$now+86400); } catch(RuntimeException) {}
    check(file_get_contents($file)===$before,'Malformed refresh preserves last rate');
    $partial=str_replace(['2026-10-13','<Cube currency="USD" rate="1.25"/>'],['2026-10-14',''],$xml);
    $merged=studio_reference_rates_refresh($file,static fn():string=>$partial,$now+86400);
    check($merged['rates']['USD']==='1.25'&&$merged['rate_dates']['USD']==='2026-10-13','Omitted currency keeps last genuine rate and its original date');
    check(studio_secondary_currency_estimate(20000,'EUR','USD',$merged,$now+86400)==='USD 250.00','Partial feed preserves available pair conversion');

    $partialChanged=str_replace('rate="7.5"','rate="15"',$partial);
    $merged=studio_reference_rates_refresh($file,static fn():string=>$partialChanged,$now+86400);
    check(studio_secondary_currency_estimate(10000,'USD','DKK',$merged,$now+86400)==='DKK 600.00','New DKK observation cannot combine with an older USD observation');
    check(studio_secondary_currency_estimate(20000,'USD','DKK',$merged,$now+86400)==='DKK 1,200.00','Current main amount uses last coherent USD/DKK pair');
    check(studio_secondary_currency_estimate(10000,'EUR','DKK',$merged,$now+86400)==='DKK 1,500.00','New same-day EUR/DKK pair updates independently');
    check(studio_reference_rate_pair($merged,'USD','DKK')['date']==='2026-10-13','Retained pair keeps its honest common reference date');
    $usdOnly=studio_reference_rates_parse(str_replace(['<Cube currency="DKK" rate="7.5"/>','<Cube currency="JPY" rate="150"/>','<Cube currency="CAD" rate="1.5"/>'],'',$xml),$now);
    check(studio_secondary_currency_estimate(10000,'USD','DKK',$usdOnly,$now)===null,'Only one leg ever acquired leaves the pair pending');
    $separateLegs=studio_reference_rates_merge($usdOnly,studio_reference_rates_parse($partialChanged,$now+86400),$now+86400);
    check(studio_secondary_currency_estimate(10000,'USD','DKK',$separateLegs,$now+86400)===null,'Separate-day first observations keep a never-acquired cross-pair pending');
    $complete=str_replace(['2026-10-13','rate="7.5"'],['2026-10-14','rate="15"'],$xml);
    $updated=studio_reference_rates_merge($merged,studio_reference_rates_parse($complete,$now+86400),$now+86400);
    check(studio_secondary_currency_estimate(10000,'USD','DKK',$updated,$now+86400)==='DKK 1,200.00','Receiving both legs together updates the pair and date');
    check(studio_reference_rate_pair($updated,'USD','DKK')['date']==='2026-10-14','New coherent pair identifies its own reference day');
    $mixedLegacy=$rates;$mixedLegacy['rate_dates']['DKK']='2026-10-14';$mixedLegacy['rates']['DKK']='15';
    check(studio_secondary_currency_estimate(10000,'USD','DKK',$mixedLegacy,$now+86400)===null,'Legacy mixed-day observations never synthesize a cross-rate');
    check(studio_secondary_currency_estimate(10000,'USD','DKK',$rates,$now)==='DKK 600.00','Legacy coherent single-day snapshots remain compatible');
    $good=file_get_contents($file);
    $invalidDocuments=[
        '<unrelated><Cube time="2026-10-13"><wrong currency="USD" rate="99"/><wrong currency="ZZZ" rate="1"/></Cube></unrelated>',
        str_replace('currency="USD"','currency="ZZZ"',$xml),
        str_replace('<Cube currency="USD"','<wrong currency="USD"',$xml),
        str_replace('http://www.ecb.int/vocabulary/2002-08-01/eurofxref','https://example.test/not-ecb',$xml),
        str_replace('<Cube><Cube time=', '<Cube><wrong><Cube time=', str_replace('</Cube></Cube></gesmes:', '</Cube></wrong></Cube></gesmes:', $xml)),
        str_replace('rate="1.25"','rate="1e308"',str_replace('rate="7.5"','rate="1e-308"',$xml)),
    ];
    foreach($invalidDocuments as $invalidDocument){
        try{studio_reference_rates_refresh($file,static fn():string=>$invalidDocument,$now+86400);throw new LogicException('Invalid source replaced known-good rates');}catch(RuntimeException){}
        check(file_get_contents($file)===$good,'Unexpected ECB schema/currency/nonfinite pair preserves known-good cache');
    }
} finally { @unlink($file);@unlink($file.'.lock'); }
check(!isset(studio_reference_currency_choices()['AED']),'Second currency choices limited to ECB coverage');
echo "Secondary currency contract passed.\n";
