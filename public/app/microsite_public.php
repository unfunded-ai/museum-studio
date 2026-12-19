<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/microsite_contact.php';
require_once __DIR__.'/microsite_design.php';
require_once __DIR__.'/sample_website_provenance.php';

/** Exact demo identities recorded in docs/ORDER_470_ALEXROWANFIVE.md. */
function microsite_is_search_demo(array $site,array $studio):bool
{
    $demos=['alexrowan'=>16,'alexrowanone'=>18,'alexrowantwo'=>19,'alexrowanthree'=>20,'alexrowanfive'=>34];
    $expected=$demos[$site['slug']??'']??null;
    return $expected!==null&&(int)($site['studio_id']??0)===$expected&&(int)($studio['id']??0)===$expected;
}

/** A deliberately content-free public response while the artist's whole site is offline. */
function microsite_render_offline(array $site,array $studio):void
{
    if((int)($site['studio_id']??0)!==(int)($studio['id']??0))throw new InvalidArgumentException('Website tenant is unavailable.');
    $artist=trim((string)studio_setting((int)$studio['id'],'public_artist_name',(string)($studio['display_name']??$studio['name']??'')));
    if($artist==='')$artist='Artist';
    $studioName=trim((string)($studio['name']??''));if($studioName==='')$studioName=$artist.' Studio';
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex, follow, noarchive"><meta name="referrer" content="no-referrer"><title><?=h($artist)?> — Coming soon</title><link rel="stylesheet" href="<?=h(asset_url('assets/microsite-offline.css'))?>"></head><body><div class="offline-page"><header class="offline-header"><div class="offline-identity"><h1><?=h($artist)?></h1><p><?=h($studioName)?></p></div><p class="offline-state">Website in preparation</p></header><main class="offline-main"><h2>A selection<br>of work<br>is coming<br>soon.</h2><aside class="offline-note" aria-label="Website notice"><p class="offline-note-label">Opening soon</p><p><?=h($artist)?> is preparing this studio website. Please visit again soon.</p></aside></main><footer class="offline-footer"><span><?=h($studioName)?></span><a class="offline-credit" href="https://unfunded.ai/museum-studio/"><strong>Museum.Studio</strong></a></footer></div></body></html><?php
}

/** Called only after the route has resolved the active tenant and verified preview authorization. */
function microsite_set_public_context(array $site,array $studio,bool $preview=false,string $token=''):void
{
    if((int)($site['studio_id']??0)!==(int)($studio['id']??0)||(int)($studio['id']??0)<1||($studio['status']??'')!=='active'||($studio['account_kind']??'artist')!=='artist')throw new InvalidArgumentException('Website tenant is unavailable.');
    $snapshot=$preview?($site['draft']??null):($site['published']??null);
    if(!is_array($snapshot))throw new RuntimeException('This website is not published.');
    $snapshot=sample_website_public_snapshot($snapshot,$studio,$preview);
    $GLOBALS['microsite_public_context']=['site'=>$site,'studio'=>$studio,'snapshot'=>$snapshot,'preview'=>$preview,'token'=>$token];
    if(function_exists('studio_format_for_public_studio'))studio_format_for_public_studio((int)($studio['id']??0));
    $GLOBALS['public_studio_slug']=(string)$studio['slug'];
}
function microsite_public_context():?array{return $GLOBALS['microsite_public_context']??null;}
/** Resolve the same design for direct artwork links and the Your Works preview. */
function microsite_attach_public_design(array $studio,bool $ownerPreview=false):void
{
    if($context=microsite_public_context()){
        if($ownerPreview&&$context['preview'])$GLOBALS['microsite_public_context']['owner_artwork_preview']=true;
        return;
    }
    if(($studio['account_kind']??'')!=='artist'||!(db() instanceof PDO))return;
    $site=microsite_get(db(),(int)$studio['id']);if(!$site)return;
    $preview=false;$token='';
    if($ownerPreview){
        $viewer=current_user();
        try{microsite_assert_actor(db(),(int)$studio['id'],(int)($viewer['id']??0));$preview=true;}
        catch(RuntimeException){/* A viewer without website-editing access only sees the published design. */}
    }
    if(!$preview&&$site['published']===null)return;
    if($preview)$token=microsite_preview_token($site,microsite_preview_secret(),time());
    microsite_set_public_context($site,$studio,$preview,$token);
    if($preview)$GLOBALS['microsite_public_context']['owner_artwork_preview']=true;
}
function microsite_public_artist_name():string
{
    $c=microsite_public_context();$studio=$c['studio'];
    return trim((string)studio_setting((int)$studio['id'],'public_artist_name',''))?:trim((string)($studio['display_name']??''))?:(string)$studio['name'];
}
function microsite_public_link(string $page,array $extra=[]):string
{
    $c=microsite_public_context();if(!$c)throw new RuntimeException('Website context is missing.');
    if(!in_array($page,['home','work','about','exhibitions','press','contact'],true))throw new InvalidArgumentException('Unknown website page.');
    return url('microsite-public',['site'=>$c['site']['slug'],'site_page'=>$page]+microsite_public_link_context()+$extra);
}
function microsite_public_link_context():array
{
    $c=microsite_public_context();if(!$c)return [];
    return ['site'=>$c['site']['slug']]+($c['preview']&&$c['token']!==''?['site_preview'=>$c['token']]:[])+(!empty($c['owner_artwork_preview'])?['preview'=>1]:[]);
}
/** Start the checkout session on the same configured main origin used by provider returns. */
function microsite_checkout_handoff_url(array $artwork):string
{
    $link=public_artwork_link($artwork);
    if(str_starts_with($link,'./'))$link=studio_base_path().'/'.substr($link,2);
    if($link===''||$link[0]!=='/')throw new RuntimeException('Artwork checkout address is unavailable.');
    // Lands straight on the checkout step: one Acquire click, never two.
    return rtrim(payment_provider_public_origin(),'/').$link.(str_contains($link,'?')?'&':'?').'buy=1';
}
function microsite_public_media(?array $media,int $studioId):?array
{
    if(!$media)return null;
    if(($media['kind']??'')==='upload'){
        try{$id=microsite_image_reference($studioId,$media['id']??null);}catch(InvalidArgumentException){return null;}
        $c=microsite_public_context();if(!$c||(int)$c['studio']['id']!==$studioId)return null;
        if(!sample_website_examples_allowed($studioId,(bool)$c['preview'])&&sample_website_photo_is_sample($studioId,$id))return null;
        return ['url'=>microsite_image_url($c['site'],$id,$c['preview'],$c['token']),'alt'=>''];
    }
    if(($media['kind']??'')==='upload'){
        try{$id=microsite_image_reference($studioId,$media['id']??null);}catch(InvalidArgumentException){return null;}
        $c=microsite_public_context();if(!$c||(int)$c['studio']['id']!==$studioId)return null;
        if(!sample_website_examples_allowed($studioId,(bool)$c['preview'])&&sample_website_photo_is_sample($studioId,$id))return null;
        return ['url'=>microsite_image_url($c['site'],$id,$c['preview'],$c['token']),'alt'=>''];
    }
    if(($media['kind']??'')==='artwork')foreach(public_artworks($studioId) as $art){if((int)$art['id']===(int)($media['id']??0)&&!empty($art['primary_image']))return ['url'=>public_versioned_image_url((string)$art['primary_image'],$art['updated_at']??''),'alt'=>(string)$art['title']];}
    if(($media['kind']??'')==='portrait'){$path=(string)studio_setting($studioId,'profile_photo_path','');if(!sample_website_examples_allowed($studioId,(bool)(microsite_public_context()['preview']??true))&&sample_media_path_is_sample($path))return null;$valid=preg_match('~^(?:private/'.$studioId.'/profile/[a-f0-9]{40}\.(?:jpg|png|webp)|uploads/'.$studioId.'/profile/[a-zA-Z0-9._-]+\.(?:jpg|jpeg|png|webp))$~D',$path)===1;if($path!==''&&$valid&&!str_contains($path,'..'))return ['url'=>function_exists('media_profile_url')?media_profile_url($studioId,$path):$path,'alt'=>'Artist portrait'];}
    return null;
}
/** Neutral images exist only in an authenticated, unsaved layout preview. */
function microsite_layout_placeholder(string $shape='portrait'):string
{
    return asset_url('assets/microsite-placeholder-'.(in_array($shape,['portrait','landscape','square','spread'],true)?$shape:'portrait').'.svg');
}
function microsite_is_layout_preview():bool
{
    $c=microsite_public_context();return !empty($c['preview'])&&!empty($c['site']['_layout_preview']);
}
function microsite_public_label(string $page):string
{
    $c=microsite_public_context();foreach($c['snapshot']['navigation']??[] as $item)if($item['page']===$page)return (string)$item['label'];return ucfirst($page);
}
function microsite_public_head(string $title,string $page,array $share=[]):void
{
    $c=microsite_public_context();$s=$c['snapshot']['settings'];$artist=microsite_public_artist_name();$private=(bool)$c['preview'];
    $robots=($private||!empty($share['private']))?'noindex,nofollow,noarchive':(microsite_is_search_demo($c['site'],$c['studio'])?'noindex,follow':'');
    $headerTitle=$page==='work'?(string)studio_setting((int)$c['studio']['id'],'gallery_heading','Available works'):($page==='artwork'?microsite_public_label('work'):$title);
    $GLOBALS['microsite_public_context']['page_title']=$headerTitle;
    $GLOBALS['microsite_public_context']['page_key']=$page;
    $logo=$private&&!empty($c['site']['_preview_logo'])?$c['site']['_preview_logo']:(($s['header']??'name')==='logo'?microsite_logo_url($c['site'],$private,$c['token']):'');
    if(!headers_sent()){header('Referrer-Policy: no-referrer');if($private)header('Cache-Control: private, no-store');if($robots!=='')header('X-Robots-Tag: '.$robots);}
    $documentTitle=(string)($share['document_title']??'');if($documentTitle==='')$documentTitle=$page==='home'?(trim((string)($s['search_title']??''))?:$artist):$title.' — '.$artist;
    $description=(string)($share['description']??$s['search_description']??'');$media=microsite_public_media($s['social_image']??null,(int)$c['studio']['id']);$favicon=microsite_public_media($s['favicon']??null,(int)$c['studio']['id']);
    $canonical=$private?'':absolute_url($page==='artwork'?(string)($share['url']??''):microsite_public_link($page));
    // A painting's link previews as that painting. Every other page uses the website's own Sharing image.
    $cardImage=$media?absolute_url($media['url']):'';$cardTitle=$documentTitle;$cardType='website';
    if($page==='artwork'){
        $workImage=trim((string)($share['image']??''));if($workImage!==''&&!$private)$cardImage=absolute_url($workImage);
        $workTitle=trim((string)($share['title']??''));if($workTitle!=='')$cardTitle=$workTitle;
        $cardType='article';
    }
    $classes=['artist','artist-style-'.($s['design_style']??'classic'),'artist-page-'.(in_array($page,['home','about','exhibitions','press','contact','work','artwork'],true)?$page:'other')];foreach(['palette'=>array_keys(microsite_palette_choices()),'typography'=>['sans','serif'],'template'=>['gallery','journal'],'navigation_alignment'=>['left','right','center']] as $key=>$allowed){$v=$s[$key]??$allowed[0];$prefix=['palette'=>'palette','typography'=>'type','template'=>'template','navigation_alignment'=>'nav'][$key];$classes[]='artist-'.$prefix.'-'.(in_array($v,$allowed,true)?$v:$allowed[0]);}
    $columnCount=(string)($s['columns']??'3');$classes[]='artist-columns-'.(in_array($columnCount,['1','2','3','4'],true)?$columnCount:'3');
    if(!empty($s['sticky_header']))$classes[]='artist-header-sticky';
    // The menu button on computers is the artist's choice in every design. A design only decides where the switch starts.
    if(!empty($s['desktop_hamburger']))$classes[]='artist-menu-hamburger';
    // The type filters on the Work page are the artist's choice too. The page says so, so no look can show a row the artist switched off.
    if(($s['show_work_filters']??true)===false)$classes[]='artist-work-filters-off';
    $layout=$c['snapshot']['pages'][$page]['root']['props']['layout']??'classic';
    if(in_array($page,['home','about','exhibitions','press','contact'],true)&&in_array($layout,microsite_layout_ids(),true))$classes[]='artist-layout-'.$layout;
    $hidePageHeading=$page==='home'||($s['show_page_headings']??true)===false;
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="no-referrer"><title><?=h($documentTitle)?></title><?php if($robots!==''):?><meta name="robots" content="<?=h($robots)?>"><?php endif?><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600&family=Source+Code+Pro:wght@400;500&family=Newsreader:ital,opsz,wght@1,6..72,400&display=swap" rel="stylesheet"><link rel="stylesheet" href="<?=h(asset_url('assets/app.css'))?>"><link rel="stylesheet" href="<?=h(asset_url('assets/microsite-public.css'))?>"><link rel="stylesheet" href="<?=h(asset_url('assets/microsite-layouts.css'))?>"><?php $designSheet=microsite_design_stylesheets((string)($s['design_style']??''))[0]??'';if($designSheet!==''):?><link rel="stylesheet" href="<?=h(asset_url($designSheet))?>"><?php endif?><script defer src="<?=h(asset_url('assets/microsite-public.js'))?>"></script><?php $fontCss=microsite_font_stylesheet([$s['heading_font'],$s['body_font'],($s['name_font']??'heading')==='heading'?$s['heading_font']:$s['name_font']]);if($fontCss!==''):?><link rel="stylesheet" href="<?=h($fontCss)?>"><?php endif?><meta name="description" content="<?=h($description)?>"><meta property="og:title" content="<?=h($cardTitle)?>"><meta property="og:description" content="<?=h($description)?>"><meta property="og:type" content="<?=h($cardType)?>"><meta property="og:site_name" content="<?=h($artist)?>"><?php if($cardImage!==''):?><meta property="og:image" content="<?=h($cardImage)?>"><?php endif?><meta name="twitter:card" content="<?=$cardImage!==''?'summary_large_image':'summary'?>"><?php if($canonical!==''):?><link rel="canonical" href="<?=h($canonical)?>"><meta property="og:url" content="<?=h($canonical)?>"><?php endif?><?php if($favicon):?><link rel="icon" href="<?=h(absolute_url($favicon['url']))?>"><?php if(!$private):?><link rel="apple-touch-icon" href="<?=h(absolute_url($favicon['url']))?>"><?php endif?><?php endif?></head><body data-museum-artist-site="1" class="<?=h(implode(' ',$classes))?> artist-button-<?=h(isset(microsite_button_choices()[$s['button_style']??'solid'])?($s['button_style']??'solid'):'solid')?>" style="<?=h(microsite_design_style($s))?>"><div class="artist-inner"><header class="artist-header artist-site-header<?=$private?' has-preview':''?>"><div class="artist-heading"><a class="artist-name<?=$logo!==''?' artist-logo-link':''?>" href="<?=h(microsite_public_link('home'))?>"><?php if($logo!==''):?><img class="artist-logo" src="<?=h($logo)?>" alt="<?=h($artist)?>"><?php else:?><?=h($artist)?><?php endif?></a></div><?php if($private):?><span class="artist-preview-chip" role="status" title="Messages and checkout are disabled in preview.">Preview mode</span><?php endif?><button class="artist-menu-toggle" type="button" aria-label="Open menu" aria-expanded="false" aria-controls="artist-site-menu"><svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="<?=($s['design_style']??'')==='rowan'?'M2 9h20M2 15h20':'M3 6h18M3 12h18M3 18h18'?>" class="artist-menu-bars"/><path d="m5 5 14 14M5 19 19 5" class="artist-menu-close"/></svg></button><nav id="artist-site-menu" class="artist-nav" aria-label="Website"><?php foreach($c['snapshot']['navigation'] as $item):if(!$item['visible'])continue;?><a href="<?=h(microsite_public_link($item['page']))?>"<?=($page===$item['page']||($page==='artwork'&&$item['page']==='work'))?' aria-current="page"':''?>><?=h($item['label'])?></a><?php endforeach?></nav></header><div class="artist-page-heading<?=$hidePageHeading?' artist-page-heading-hidden':''?>"><h1 class="artist-page-title"><?=h($headerTitle)?></h1></div><?php
}
/** The footer can be switched off. */
function microsite_public_footer(string $page=''):void
{
    $c=microsite_public_context();$settings=$c['snapshot']['settings'];
    $footerOn=($settings['show_footer']??true)!==false;
    // Back to top is a switch in every design. When it is on, a quiet link floats at the right of a computer screen once a visitor is about
    // two screens down, and rests above the footer at the end of the page, whether the footer is on or off.
    // It starts hidden: the page script shows it only after that long scroll, so a short page looks as it always did.
    if(!empty($settings['back_to_top']))echo '<div class="artist-back-to-top" hidden><a href="#top">Back to top</a></div>';
    // The artist chooses where the social links appear: the Contact page or the footer. They are never shown in both.
    $social=microsite_social_items($settings);
    if($social&&!empty($settings['contact_socials'])){
        if($page==='contact')$social=[];
        foreach($c['snapshot']['navigation']??[] as $item)if(($item['page']??'')==='contact'&&!empty($item['visible']))$social=[];
    }
    if(!$footerOn){
        echo '</div>';return;
    }
    ?><footer class="artist-footer"><span class="artist-footer-lead"><a class="artist-footer-name" href="<?=h(microsite_public_link('home'))?>">© <?=date('Y')?> <?=h(microsite_public_artist_name())?></a></span><?php if($social):?><nav class="artist-socials" aria-label="Social media"><?php foreach($social as$item):?><a href="<?=h($item['url'])?>" target="_blank" rel="noopener noreferrer" aria-label="<?=h($item['label'])?> (opens in a new tab)"><?=h($item['label'])?></a><?php endforeach?></nav><?php endif?></footer></div><?php
}
/** Plain text with optional bullet lines; no user HTML is interpreted. */
function microsite_public_paragraphs(string $body,array $links=[]):void
{
    try{$links=microsite_text_links($links,$body);}catch(InvalidArgumentException $e){$links=[];}
    $inline=static function(string $text,int $start)use($links):string{
        $out='';$cursor=$start;$end=$start+mb_strlen($text);
        foreach($links as $link){$from=max($start,$link['start']);$to=min($end,$link['end']);if($to<=$from)continue;
            $out.=h(mb_substr($text,$cursor-$start,$from-$cursor)).'<a class="artist-inline-link" href="'.h($link['url']).'"'.(microsite_email_link_url($link['url'])?'':' target="_blank" rel="noopener noreferrer" title="Opens in a new tab"').'>'.h(mb_substr($text,$from-$start,$to-$from)).'</a>';$cursor=$to;
        }
        return $out.h(mb_substr($text,$cursor-$start));
    };
    $paragraph=[];$items=[];$blankLines=0;$hasContent=false;$offset=0;
    $space=static function(int $count):void{if($count>0)echo '<div class="artist-text-space" aria-hidden="true" style="--blank-lines:'.$count.'"></div>';};
    if(trim($body)===''){$space(max(0,count(preg_split('/\R/',$body)?:[])-1));return;}
    $flushParagraph=static function()use(&$paragraph):void{if($paragraph){echo '<p>'.implode("<br />\n",$paragraph).'</p>';$paragraph=[];}};
    $flushList=static function()use(&$items):void{if($items){echo '<ul class="artist-bullets">';foreach($items as $item)echo '<li>'.$item.'</li>';echo '</ul>';$items=[];}};
    $tokens=preg_split('/(\R)/u',$body,-1,PREG_SPLIT_DELIM_CAPTURE)?:[];
    for($i=0;$i<count($tokens);$i+=2){$line=$tokens[$i];$start=$offset;$offset+=mb_strlen($line)+mb_strlen($tokens[$i+1]??'');
        if(trim($line)===''){$flushParagraph();$flushList();$blankLines++;continue;}
        $space(max(0,$blankLines-($hasContent?1:0)));$blankLines=0;$hasContent=true;
        if(preg_match('/^\s*[-•]\s+(.+)$/u',$line,$match)){$flushParagraph();$items[]=$inline($match[1],$start+mb_strlen($line)-mb_strlen($match[1]));}
        else{$flushList();$paragraph[]=$inline($line,$start);}
    }
    $flushParagraph();$flushList();$space($blankLines);
}
function microsite_image_artwork_link(array $props,int $studioId):?array
{
    if(($props['image_link']??'none')!=='artwork'||($props['media']['kind']??'')!=='artwork')return null;
    foreach(public_artworks($studioId)as$work)if((int)$work['id']===(int)($props['media']['id']??0))return ['href'=>public_artwork_link($work),'label'=>'View '.$work['title']];
    return null;
}
function microsite_copy_alignment(array $props):string {return in_array($props['text_align']??'', ['left','center','right'],true)?$props['text_align']:'left';}
function microsite_text_layout(array $props):string {return in_array($props['text_layout']??'', ['reading','wide','columns'],true)?$props['text_layout']:'reading';}
function microsite_text_style(array $props,string $field='text_style'):string {return ($props[$field]??'standard')==='quote'?'quote':'standard';}
function microsite_secondary_alignment(array $props):string {return in_array($props['secondary_align']??'', ['left','center','right'],true)?$props['secondary_align']:'';}
function microsite_secondary_position(array $props):string {return in_array($props['secondary_position']??'after',['before','after','lower','bottom'],true)?($props['secondary_position']??'after'):'after';}
function microsite_render_secondary_copy(array $props,string $position):void {
    $align=microsite_secondary_alignment($props);
    echo '<div class="artist-copy-follow artist-text-style-'.microsite_text_style($props,'secondary_style').($align!==''?' artist-copy-'.$align:'').' artist-follow-position-'.$position.'">';
    if(($props['secondary_heading']??'')!=='')echo '<h2>'.h($props['secondary_heading']).'</h2>';
    microsite_public_paragraphs((string)($props['secondary_body']??''),$props['secondary_body_links']??[]);echo '</div>';
}
function microsite_image_presentation(array $props):string {
    $width=max(20,min(100,(int)($props['image_width']??100)));
    $align=in_array($props['image_align']??'', ['left','center','right'],true)?$props['image_align']:'center';
    $fit=in_array($props['image_fit']??'', ['natural','square','portrait','landscape'],true)?$props['image_fit']:'natural';
    return ' class="artist-media artist-media-'.$align.' artist-fit-'.$fit.'" style="--artist-image-width:'.$width.'%"';
}
/** Spatial Restraint's first pages were made from the original layout plus special rules: an exhibition list read as one record, a short second line turned into
 * a caption, and some pictures left out.
 * Those rules still serve a page that has the original layout (or no layout). A page with any other layout, Spatial Restraint's own pages included,
 * shows exactly what the artist wrote, in the order they wrote it. */
function microsite_rowan_original_page(array $settings,string $layout):bool
{
    return ($settings['design_style']??'')==='rowan'&&in_array($layout,['','classic'],true);
}
function microsite_render_block(array $node,int $studioId,bool $hero=false,?array $contactForm=null):void
{
    $p=$node['props']??[];if(!empty($p['hidden']))return;$type=$node['type']??'';$heading=(string)($p['heading']??'');$body=(string)($p['body']??'');$tag='h2';
    if($hero&&$heading===(microsite_public_context()['page_title']??null))$heading='';
    if($type==='Divider'){echo '<hr class="artist-divider">';return;}
    if($type==='PressQuote'){
        $url=microsite_public_https_url($p['url']??'');echo '<section class="artist-press-quote"><blockquote>“'.h((string)($p['quote']??'')).'”</blockquote><p class="artist-press-meta">';
        if($url)echo '<a href="'.h($url).'" target="_blank" rel="noopener noreferrer">';echo '<cite>'.h((string)($p['publication']??'')).'</cite>';if($url)echo '</a>';
        foreach(['author','date']as$field)if(trim((string)($p[$field]??''))!=='')echo '<span>'.h($p[$field]).'</span>';echo '</p></section>';return;
    }
    if($type==='PressCoverage'){
        $url=microsite_public_https_url($p['url']??'');echo '<article class="artist-press-coverage"><div class="artist-press-source"><strong>'.h((string)($p['publication']??'')).'</strong><small>'.h(trim((string)($p['date']??'')).(trim((string)($p['format']??''))!==''?' · '.trim((string)$p['format']):'')).'</small></div><div><h2>'.h((string)($p['title']??'')).'</h2>';
        if(trim((string)($p['summary']??''))!=='')echo '<p>'.h($p['summary']).'</p>';if($url)echo '<a class="artist-press-link" href="'.h($url).'" target="_blank" rel="noopener noreferrer">'.h(trim((string)($p['link_label']??''))?:'Read more').'</a>';echo '</div></article>';return;
    }
    if($type==='PressMentions'){
        echo '<section class="artist-press-mentions">';if($heading!=='')echo '<h2>'.h($heading).'</h2>';echo '<ul>';foreach($p['mentions']??[]as$item)echo '<li>'.h((string)$item).'</li>';echo '</ul></section>';return;
    }
    if($type==='PressKit'){
        $url=microsite_public_https_url($p['url']??'');echo '<section class="artist-press-kit"><div>';if($heading!=='')echo '<h2>'.h($heading).'</h2>';if(trim((string)($p['description']??''))!=='')echo '<p>'.h($p['description']).'</p>';if(trim((string)($p['updated']??''))!=='')echo '<small>Updated '.h($p['updated']).'</small>';echo '</div>';
        if($url)echo '<a class="artist-press-kit-action" href="'.h($url).'" target="_blank" rel="noopener noreferrer">'.h(trim((string)($p['link_label']??''))?:'Open press kit').(trim((string)($p['file_detail']??''))!==''?'<small>'.h($p['file_detail']).'</small>':'').'</a>';echo '</section>';return;
    }
    if(in_array($type,['Heading','Text'],true)){
        $layoutClass=$type==='Text'?' artist-text-layout-'.microsite_text_layout($p).' artist-text-style-'.microsite_text_style($p):'';
        echo '<section class="artist-text artist-copy-'.microsite_copy_alignment($p).$layoutClass.'">';if($heading!=='')echo '<'.$tag.'>'.h($heading).'</'.$tag.'>';
        if($type==='Text')echo '<div class="artist-text-flow">';microsite_public_paragraphs($body,$p['body_links']??[]);if($type==='Text')echo '</div>';
        echo '</section>';return;
    }
    if(in_array($type,['Image','ImageWithText'],true)){
        $layoutPreview=microsite_is_layout_preview();$context=microsite_public_context();$layout=$context['snapshot']['pages'][$context['page_key']]['root']['props']['layout']??'';$shape=$layout==='about-diptych'?'spread':($type==='ImageWithText'?(($context['page_key']??'')==='about'?'portrait':'square'):($layout==='exhibitions-ledger'?'portrait':'landscape'));$image=$layoutPreview?['url'=>microsite_layout_placeholder($shape),'alt'=>'Image placeholder']:microsite_public_media($p['media']??null,$studioId);if(!$layoutPreview&&$image&&($p['media']['kind']??'')==='upload'&&in_array($p['image_rotation']??0,[90,180,270],true))$image['url'].='&turn='.$p['image_rotation'];$class=$type==='Image'?'artist-image':'artist-hero'.(($p['position']??'left')==='right'?' is-image-right':(($p['position']??'left')==='above'?' is-image-above':''));if($contactForm!==null)$class.=' artist-contact-lead';echo '<section class="'.$class.'">';if($contactForm!==null)echo '<div class="artist-contact-media">';
        // Spatial Restraint sets a short second line under the picture as its caption and any longer second part as its own section.
        $fineSecondary=$type==='ImageWithText'&&microsite_rowan_original_page($context['snapshot']['settings']??[],(string)$layout)&&(($p['secondary_heading']??'')!==''||($p['secondary_body']??'')!=='');
        $fineCaption=$fineSecondary&&$image&&($p['secondary_heading']??'')===''&&mb_strlen((string)($p['secondary_body']??''))<=140;
        $captionHtml=$fineCaption?str_replace(["\r\n","\n"],'<br>',h(trim(trim((string)($p['caption']??''))."\n".str_replace(' · ',"\n",(string)$p['secondary_body'])))):(!empty($p['caption'])?h($p['caption']):'');
        if($image){$link=microsite_image_artwork_link($p,$studioId);echo '<figure'.microsite_image_presentation($p).'><div class="artist-media-box">'.($link?'<a class="artist-media-link" href="'.h($link['href']).'" aria-label="'.h($link['label']).'">':'').'<img src="'.h($image['url']).'" alt="'.h($layoutPreview?'Image placeholder':(trim((string)($p['alt']??''))?:$image['alt'])).'">'.($link?'</a>':'').'</div>'.($captionHtml!==''?'<figcaption>'.$captionHtml.'</figcaption>':'').'</figure>';}
        if($contactForm!==null){microsite_render_contact_form($contactForm);echo '</div>';}
        if($type==='ImageWithText'){
            $hasSecondary=(($p['secondary_heading']??'')!==''||($p['secondary_body']??'')!=='')&&!$fineSecondary;$secondaryPosition=microsite_secondary_position($p);
            echo '<div class="artist-copy-stack artist-copy-'.microsite_copy_alignment($p).($hasSecondary&&in_array($secondaryPosition,['lower','bottom'],true)?' has-lower-follow':'').'">';
            if($hasSecondary&&$secondaryPosition==='before')microsite_render_secondary_copy($p,$secondaryPosition);
            if($heading!=='')echo '<'.$tag.'>'.h($heading).'</'.$tag.'>';microsite_public_paragraphs($body,$p['body_links']??[]);
            if($hasSecondary&&$secondaryPosition!=='before')microsite_render_secondary_copy($p,$secondaryPosition);
            echo '</div>';
        }
        echo '</section>';
        if($fineSecondary&&!$fineCaption){echo '<section class="artist-text artist-text-secondary">';if(($p['secondary_heading']??'')!=='')echo '<h2>'.h($p['secondary_heading']).'</h2>';echo '<div class="artist-text-flow">';microsite_public_paragraphs((string)($p['secondary_body']??''),$p['secondary_body_links']??[]);echo '</div></section>';}
        return;
    }
    if($type==='FeaturedWorks'){
        $works=public_artworks($studioId);if(($p['selection']??'latest')==='selected'){$index=array_column($works,null,'id');$works=[];foreach($p['artwork_ids']??[] as $id)if(isset($index[$id]))$works[]=$index[$id];}else usort($works,static fn($a,$b)=>strcmp((string)($b['created_at']??$b['updated_at']??''),(string)($a['created_at']??$a['updated_at']??'')));
        $storyLayout=(microsite_public_context()['page_key']??'')==='home'&&(microsite_public_context()['snapshot']['pages']['home']['root']['props']['layout']??'')==='home-story';
        $works=array_slice($works,0,max(1,min(12,(int)($p['limit']??10))));if(!$works)return;echo '<section class="artist-section artist-featured-works">';if($heading!=='')echo '<h2 class="artist-section-title">'.h($heading).'</h2>';echo '<div class="artist-grid">';foreach($works as $work){echo '<a href="'.h(($p['link_to']??'artwork')==='work'?microsite_public_link('work'):public_artwork_link($work)).'">';if(!empty($work['primary_image']))echo '<img loading="lazy" src="'.h(microsite_is_layout_preview()?microsite_layout_placeholder('portrait'):public_versioned_image_url((string)$work['primary_image'],$work['updated_at']??'')).'" alt="'.h(microsite_is_layout_preview()?'Image placeholder':$work['title']).'">';echo '<h2>'.h($work['title']).'</h2>';if(!empty($work['is_sample']))echo '<p>Sample artwork</p>';if(!empty($work['year_created']))echo '<p>'.h($work['year_created']).'</p>';if($storyLayout){$story=trim((string)($work['public_description']??$work['catalog_caption']??''));$story=(preg_split('/\R\s*\R/u',$story,2)?:[''])[0];if($story!=='')echo '<p class="artist-work-story">'.h($story).'</p>';}echo '</a>';}echo '</div></section>';return;
    }
    if($type==='ExhibitionHighlight'){echo '<section class="artist-text artist-event artist-copy-'.microsite_copy_alignment($p).'">';if($heading!=='')echo '<h2>'.h($heading).'</h2>';if(!empty($p['title']))echo '<h3>'.h($p['title']).'</h3>';foreach(['venue','dates'] as $field)if(!empty($p[$field]))echo '<p>'.h($p[$field]).'</p>';microsite_public_paragraphs($body,$p['body_links']??[]);echo '</section>';return;}
    if($type==='ContactInvitation'){
        echo '<section class="artist-text artist-copy-'.microsite_copy_alignment($p).'">';if($heading!=='')echo '<'.$tag.'>'.h($heading).'</'.$tag.'>';microsite_public_paragraphs($body,$p['body_links']??[]);echo '</section>';
    }
}
/** Owner-requested spacing for the protected black showcase; no shared layout changes. */
function microsite_showcase_quote_spacing(array $site,string $page,string $layout,array $node,bool $alreadySpaced):bool
{
    return !$alreadySpaced && (int)($site['studio_id']??0)===19 && ($site['slug']??'')==='alexrowantwo'
        && $page==='home' && $layout==='black' && ($node['type']??'')==='Text' && ($node['props']['text_style']??'')==='quote'
        && function_exists('showcase_sample_publication_allowed') && showcase_sample_publication_allowed(19);
}
/** Spatial Restraint reads each saved exhibition line ("2026 · Title — Venue, City") as one record. Anything else stays as written. */
function microsite_rowan_exhibition_record(array $nodes):?array
{
    $entries=[];$skip=[];$first=null;$notes=[];
    foreach($nodes as $i=>$node){
        if(($node['type']??'')!=='Text')continue;$p=$node['props']??[];$heading=(string)($p['heading']??'');
        if(!preg_match('/\b(solo|group)\b/i',$heading,$kind))continue;
        $lines=preg_split('/\R/u',(string)($p['body']??''))?:[];$parsed=[];$extra=[];
        foreach($lines as $line){
            if(trim($line)==='')continue;
            if(!preg_match('/^\s*[-•]\s+(\d{4})\s*·\s*(.+?)\s+—\s+(.+?)\.?\s*$/u',$line,$m)){$extra[]=trim($line);continue;}
            $place=$m[3];$venue=$place;$city='';
            if(($cut=mb_strrpos($place,','))!==false){$venue=trim(mb_substr($place,0,$cut));$city=trim(mb_substr($place,$cut+1));}
            $parsed[]=['year'=>(int)$m[1],'kind'=>mb_strtoupper($kind[1]),'title'=>trim($m[2]),'venue'=>$venue,'city'=>$city];
        }
        if(!$parsed)continue;
        $entries=array_merge($entries,$parsed);$notes=array_merge($notes,$extra);$skip[]=$i;if($first===null)$first=$i;
    }
    if(!$entries)return null;
    usort($entries,static fn($a,$b)=>$b['year']<=>$a['year']);
    return ['entries'=>$entries,'notes'=>$notes,'skip'=>$skip,'first'=>$first];
}
function microsite_rowan_render_exhibition_record(array $entries):void
{
    echo '<section class="artist-exhibition-record"><ol>';
    foreach($entries as $e){
        echo '<li><p class="artist-exhibition-meta">'.h((string)$e['year']).' · '.h($e['kind']).'</p><h2>'.h($e['title']).'</h2><p class="artist-exhibition-place">'.h($e['venue']).($e['city']!==''?'<br>'.h($e['city']):'').'</p></li>';
    }
    echo '</ol></section>';
}
/** Social links on the Contact page, as quiet type beneath the contact details, when the artist chooses to show them there. */
function microsite_contact_socials(array $settings):void
{
    if(empty($settings['contact_socials']))return;
    $social=microsite_social_items($settings);if(!$social)return;
    echo '<nav class="artist-contact-socials" aria-label="Social media">';
    foreach($social as $item)echo '<a href="'.h($item['url']).'" target="_blank" rel="noopener noreferrer" aria-label="'.h($item['label']).' (opens in a new tab)">'.h($item['label']).'</a>';
    echo '</nav>';
}
function microsite_render_public(array $site,array $studio,string $page,bool $preview=false):void
{
    $old=microsite_public_context();$token=($old&&$old['site']['studio_id']===$site['studio_id'])?(string)$old['token']:'';microsite_set_public_context($site,$studio,$preview,$token);$c=microsite_public_context();
    if(!in_array($page,['home','work','about','exhibitions','press','contact'],true))throw new InvalidArgumentException('Unknown website page.');
    $visible=$page==='home';foreach($c['snapshot']['navigation'] as $item)if($item['page']===$page)$visible=(bool)$item['visible'];
    if(!$visible&&!$preview){http_response_code(404);microsite_public_head('Page unavailable',$page);echo '<main class="artist-text"><h1>Page unavailable</h1></main>';microsite_public_footer();echo '</body></html>';return;}
    $contactResult=[];
    if($page==='contact'&&($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&($_POST['action']??'')==='contact'){
        try{if(($c['snapshot']['settings']['contact_form_enabled']??true)===false){http_response_code(403);throw new InvalidArgumentException('This artist has turned off the contact form.');}$contactResult=microsite_contact_submit(db(),$studio,$_POST,$_SESSION,csrf_token(),time(),$preview);}
        catch(InvalidArgumentException|RuntimeException $e){$contactResult=['sent'=>false,'message'=>$e instanceof PDOException?'Your message could not be saved. Please try again.':$e->getMessage()];}
    }
    if($page==='contact'&&!headers_sent())header('Cache-Control: private, no-store');
    microsite_public_head($page==='home'?microsite_public_artist_name():microsite_public_label($page),$page);
    $pageLayout=$c['snapshot']['pages'][$page]['root']['props']['layout']??'';
    $studioDoor=$page==='contact'&&$pageLayout==='folio';
    $contactEnabled=$page==='contact'&&!$studioDoor&&($c['snapshot']['settings']['contact_form_enabled']??true)!==false;$formInLead=false;
    if($page==='work')render_public_gallery_body($studio,microsite_public_link_context()+['site_page'=>'work']);else{
        $composed=in_array($pageLayout,microsite_composed_layout_ids(),true);
        echo '<main class="'.($page==='press'?'artist-press ':'').($composed?'artist-page-content':'').'">';if($page==='press'&&($c['snapshot']['settings']['show_page_headings']??true)===false)echo '<p class="artist-press-kicker">Press</p>';$nodes=array_values(array_filter($c['snapshot']['pages'][$page]['content']??[],static fn($node)=>empty($node['props']['hidden'])));
        $lead=$nodes[0]??null;$formInLead=$contactEnabled&&($lead['type']??'')==='ImageWithText'&&(microsite_is_layout_preview()||microsite_public_media($lead['props']['media']??null,(int)$studio['id'])!==null);
        $quoteSpaced=false;
        $fineType=microsite_rowan_original_page($c['snapshot']['settings'],(string)$pageLayout);
        $exhibitionRecord=$fineType&&$page==='exhibitions'?microsite_rowan_exhibition_record($nodes):null;
        // Spatial Restraint leads with the record itself; the artist's own introduction follows it.
        if($exhibitionRecord)microsite_rowan_render_exhibition_record($exhibitionRecord['entries']);
        foreach($nodes as $i=>$node){
            if($exhibitionRecord&&in_array($i,$exhibitionRecord['skip'],true))continue;
            $quoteSpace=microsite_showcase_quote_spacing($site,$page,$pageLayout,$node,$quoteSpaced);
            if($quoteSpace)$quoteSpaced=true;
            if($composed)echo '<div class="artist-page-item'.($quoteSpace?' artist-showcase-home-quote-space':'').'" data-block="'.h($node['type']).'" data-style="'.h($node['props']['text_style']??'').'">';
            microsite_render_block($node,(int)$studio['id'],$i===0,$formInLead&&$i===0?$contactResult:null);
            if($composed)echo '</div>';
        }
        if($exhibitionRecord&&$exhibitionRecord['notes']){echo '<div class="artist-exhibition-notes">';foreach($exhibitionRecord['notes'] as $note)echo '<p>'.h($note).'</p>';echo '</div>';}
        if($page==='contact')microsite_contact_socials($c['snapshot']['settings']);
        echo '</main>';
    }
    if($contactEnabled&&!$formInLead)microsite_render_contact_form($contactResult);
    microsite_public_footer($page);echo '</body></html>';
}
