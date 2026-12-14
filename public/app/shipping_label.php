<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

function render_shipping_label(array $user, array $sale, int $artworkId): void
{
    $studioId=(int)$user['studio_id'];
    $from=[(string)$user['studio_name'],(string)studio_setting($studioId,'studio_address',''),trim(implode(' ',array_filter([studio_setting($studioId,'studio_city',''),studio_setting($studioId,'studio_region',''),studio_setting($studioId,'studio_postal','')])) )];
    $to=[(string)($sale['contact_name']??''),(string)($sale['address_line1']??''),(string)($sale['address_line2']??''),trim(implode(' ',array_filter([$sale['city']??'',$sale['region']??'',$sale['postal_code']??'']))),(string)($sale['country_code']??'')];
    $missing=trim($from[1])===''||trim($to[0])===''||trim($to[1])==='';
    render_head('Shipping label','shipping-label-page');
    ?><link rel="stylesheet" href="<?=h(site_base_path())?>/assets/shipping-label.css"><?php if(studio_paper($studioId,(string)($user['country_code']??''))==='A4'):?><style>@page{size:A4;margin:12mm}</style><?php endif?>
    <div class="label-tools"><a href="<?=h(url('artwork',['id'=>$artworkId,'tab'=>'paperwork','sale_id'=>$sale['id']]))?>">Back to paperwork</a><button type="button" data-print>Print shipping label</button><p>Print on ordinary paper at 100% size, cut around the border and attach to your box. Address label only; add your courier’s postage label separately.</p><?php if($missing):?><p role="alert"><strong>Address incomplete.</strong> Update the collector in People or your studio address in Settings before sending.</p><?php endif?></div>
    <main class="shipping-address-label"><section class="label-from"><h1>From</h1><?php foreach(array_filter($from,static fn($v)=>trim($v)!=='') as $line):?><div><?=h($line)?></div><?php endforeach?></section><section class="label-to"><h2>To</h2><?php foreach(array_filter($to,static fn($v)=>trim($v)!=='') as $line):?><div><?=h($line)?></div><?php endforeach?></section><?php if($missing):?><p class="label-incomplete">ADDRESS INCOMPLETE — update before sending</p><?php endif?></main>
    </body></html><?php
}
