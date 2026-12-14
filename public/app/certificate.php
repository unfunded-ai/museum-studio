<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

/*
 * Certificate of Authenticity: one page, the same design as the free maker at
 * museum.studio/certificate (owner decision 15 October 2026). The artist's name in
 * black capitals, studio and website smaller in grey, the photograph and the facts
 * from the artwork record, a blank line to sign by hand and the place and date the
 * artist types, printed on its own line. No automatic certificate date.
 * Paper follows the studio's country (US Letter or A4). The artist chooses portrait
 * or landscape on the page. Paid certificates carry no Museum.Studio mark.
 */
/**
 * The web address printed under the artist's name.
 * 1. The Website the artist typed in Settings, You: their own site, wherever it is hosted.
 * 2. Otherwise the address of this install, once their website is online.
 * 3. Otherwise nothing. A printed address must always open.
 */
function certificate_website(int $studioId): string
{
    $typed=trim((string)studio_setting($studioId,'profile_website',''));
    if($typed!=='')return (string)preg_replace('~^https?://~i','',rtrim($typed,'/'));
    if(!function_exists('microsite_get')||!function_exists('microsite_install_host')||!function_exists('db'))return '';
    try{
        $site=microsite_get(db(),$studioId);
        if($site===null)return '';
        if(empty($site['is_online'])||$site['published']===null)return '';
        return microsite_install_host();
    }catch(Throwable){return '';}
}

function render_artwork_certificate(array $user, array $art): void
{
    $studioId=(int)$user['studio_id'];
    $artist=trim((string)studio_setting($studioId,'public_artist_name',studio_setting($studioId,'profile_display_name',$user['display_name'])));
    $studio=trim((string)($user['studio_name']??''));
    if(strcasecmp($studio,$artist)===0)$studio='';
    $website=certificate_website($studioId);
    $city=trim((string)studio_setting($studioId,'studio_city',studio_setting($studioId,'profile_city','')));
    $dateExample=studio_format_date('F j, Y',time(),$studioId);
    $image=null;
    foreach($art['images'] as $candidate){if($image===null||$candidate['image_role']==='primary')$image=$candidate;if($candidate['image_role']==='primary')break;}
    $dimensions=decimal_display($art['height']).' × '.decimal_display($art['width']).(!empty($art['depth'])?' × '.decimal_display($art['depth']):'').' '.$art['dimension_unit'];
    $inventory=trim((string)($art['inventory_id']??''));
    $facts=[[t('certificate.artwork','Artwork'),(string)$art['title']]];
    if($inventory!=='')$facts[]=[t('certificate.inventory','Inventory'),$inventory];
    $facts[]=[t('certificate.year','Year'),(string)($art['year_created']??'')];
    $facts[]=[t('certificate.medium','Medium'),(string)($art['medium_materials']??'')];
    if(trim((string)($art['support_materials']??''))!=='')$facts[]=[t('certificate.materials','Materials'),(string)$art['support_materials']];
    if(trim((string)($art['edition_text']??''))!=='')$facts[]=[t('certificate.edition','Edition'),(string)$art['edition_text']];
    $facts[]=[t('certificate.dimensions','Dimensions'),$dimensions];
    $facts[]=[t('certificate.artist','Artist'),$artist];
    $coaA4=studio_paper($studioId,(string)($user['country_code']??''))==='A4';
    $placeDate=t('certificate.place_and_date','Place and date');
    $dateOnly=t('certificate.date','Date');
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=h(t('certificate.page_title','Certificate of Authenticity · {title}',['title'=>(string)$art['title']]))?></title><link rel="stylesheet" href="<?=h(asset_url('assets/certificate.css'))?>"><?php if($coaA4):?><style>@page{size:A4;margin:0}</style><?php endif?><style data-coa-page-size></style><script src="<?=h(asset_url('assets/csp-actions.js'))?>" defer></script></head><body class="coa-document<?=$coaA4?' coa-a4':''?>" data-paper="<?=$coaA4?'A4':'Letter'?>">
    <nav class="coa-tools" aria-label="<?=h(t('certificate.tools','Certificate choices'))?>">
      <div class="coa-tools__set">
        <fieldset class="coa-choice"><legend><?=h(t('certificate.orientation','Orientation'))?></legend><div><label><input type="radio" name="coa-orient" value="portrait" checked data-coa-orient><span><?=h(t('certificate.portrait','Portrait'))?></span></label><label><input type="radio" name="coa-orient" value="landscape" data-coa-orient><span><?=h(t('certificate.landscape','Landscape'))?></span></label></div></fieldset>
        <label class="coa-field"><span><?=h(t('certificate.city','City'))?></span><input type="text" value="<?=h($city)?>" maxlength="80" autocomplete="off" data-coa-city></label>
        <label class="coa-field"><span><?=h($dateOnly)?></span><input type="text" value="" maxlength="40" autocomplete="off" placeholder="<?=h($dateExample)?>" data-coa-date></label>
      </div>
      <div class="coa-tools__go"><button type="button" data-print data-coa-print><?=h(t('certificate.print','Print or save as PDF'))?></button><a href="<?=h(url('artwork',['id'=>(int)$art['id'],'tab'=>'paperwork']))?>"><?=h(t('certificate.back','Back to artwork'))?></a></div>
      <p class="coa-tools__msg" role="alert" data-coa-msg data-need-date="<?=h(t('certificate.need_date','Type the date first. It prints on the line beside your signature.'))?>"></p>
    </nav>
    <main class="coa-stage" data-coa-stage>
      <section class="coa-page coa-first" data-coa-page>
        <div class="coa-content" data-coa-content>
        <header class="coa-head"><div><p class="coa-artist"><?=h($artist)?></p><?php if($studio!==''||$website!==''):?><div class="coa-sub"><?php if($studio!==''):?><p><?=h($studio)?></p><?php endif?><?php if($website!==''):?><p><?=h($website)?></p><?php endif?></div><?php endif?></div><div class="coa-right"><h1 class="coa-doc"><?=h(t('certificate.title','Certificate of Authenticity'))?></h1><?php if($inventory!==''):?><p class="coa-inv"><?=h(t('certificate.inventory_line','Inventory {number}',['number'=>$inventory]))?></p><?php endif?></div></header>
        <div class="coa-body"><div class="coa-media"><?php if($image):?><img src="<?=h(public_versioned_image_url((string)$image['storage_path'],$art['updated_at']??''))?>" alt="<?=h($art['title'])?>"><?php endif?></div><div class="coa-text"><p class="coa-kicker"><?=h(t('certificate.kicker','Original work'))?></p><h2 class="coa-name"><?=h($art['title'])?></h2>
        <table class="coa-facts"><tbody><?php foreach($facts as [$label,$value]):?><tr><th scope="row"><?=h($label)?></th><td><?=h($value)?></td></tr><?php endforeach?></tbody></table>
        <p class="coa-statement"><?=h(t('certificate.statement','This document certifies that the work described above is an original artwork by {artist}.',['artist'=>$artist]))?></p></div></div>
        <div class="coa-sign"><div><p class="coa-line"></p><p class="coa-lab"><?=h($artist)?></p></div><div><p class="coa-line" data-coa-place><?=h($city)?></p><p class="coa-lab" data-coa-place-label data-place-date="<?=h($placeDate)?>" data-date-only="<?=h($dateOnly)?>"><?=h($placeDate)?></p></div></div>
        </div>
      </section>
    </main><script src="<?=h(asset_url('assets/certificate.js'))?>"></script></body></html><?php
}
