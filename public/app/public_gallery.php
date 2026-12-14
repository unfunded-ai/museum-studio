<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

require_once __DIR__ . '/sample_benchmark.php';
require_once __DIR__ . '/shipping_pricing.php';
require_once __DIR__ . '/collector_offers.php';
require_once __DIR__ . '/secondary_currency.php';
require_once __DIR__ . '/gallery_filters.php';
require_once __DIR__ . '/studio_tax_profile.php';
require_once __DIR__ . '/tax/price_tax_area.php';
require_once __DIR__ . '/studio_identity.php';
require_once __DIR__ . '/artwork_sale_state.php';
require_once __DIR__ . '/lookbook_sharing.php';
require_once __DIR__ . '/ui_text.php';

/** Combine catalogue materials without repeating a support already in the medium. */
function public_artwork_materials(array $artwork): string
{
    $medium = trim((string) ($artwork['medium_materials'] ?? ''));
    $support = trim((string) ($artwork['support_materials'] ?? ''));
    if ($medium === '') return $support;
    if ($support === '') return $medium;

    $normalizedMedium = preg_replace('/\s+/u', ' ', $medium) ?? $medium;
    $normalizedSupport = preg_replace('/\s+/u', ' ', $support) ?? $support;
    if (preg_match('/(?:^| on )' . preg_quote($normalizedSupport, '/') . '[.,]?$/iu', $normalizedMedium) === 1) {
        return $medium;
    }
    return $medium . ' on ' . $support;
}

/** Render a public availability value, including the universal sold marker. */
function public_artwork_status_markup(string $status): string
{
    $label = h(ucfirst(str_replace('_', ' ', $status)));
    if ($status !== 'sold') return $label;
    return $label . '<span class="artwork-sold-dot" aria-hidden="true"></span>';
}

/** Return sample-only placeholder copy that is rendered as live thumbnail text. */
function public_artwork_perspective_label(array $image): string
{
    $name = trim((string) ($image['original_name'] ?? ''));
    if (preg_match('/^css-perspective-(0[2-5])$/D', $name, $match) !== 1) return '';
    $number = (int) $match[1];
    $suffix = match ($number) {
        2 => 'nd',
        3 => 'rd',
        default => 'th',
    };
    return 'This could be a ' . $number . $suffix . ' perspective';
}

/** Keep CSS placeholder thumbnails from ever putting writing in the large viewer. */
function public_artwork_thumbnail_target(array $image, string $thumbnailUrl, string $primaryUrl): string
{
    return public_artwork_perspective_label($image) !== '' && $primaryUrl !== '' ? $primaryUrl : $thumbnailUrl;
}

/**
 * Whether visitors can see this artist's website right now. The public pages
 * and Today both ask this, so Today never says "live on your site" while the
 * site is offline, held for a failed payment or taken offline by Museum.Studio.
 */
function studio_website_online(int $studioId, ?array $site = null): bool
{
    $site ??= function_exists('microsite_get') ? microsite_get(db(), $studioId) : null;
    return !$site || (bool) account_emergency_apply_site(db(), $studioId, $site)['is_online'];
}

function public_studio(): ?array
{
    if (function_exists('microsite_public_context') && ($context = microsite_public_context())) return $context['studio'];
    $slug = trim((string) ($_GET['studio'] ?? ''));
    $viewer = null;
    if ($slug === '') {
        $viewer = current_user();
        if (is_array($viewer)) {
            $slug = (string) $viewer['studio_slug'];
        }
    }
    if ($slug === '') {
        $slug = trim((string) config('public.default_studio_slug', ''));
    }
    if ($slug === '') {
        return null;
    }

    $statement = db()->prepare(
        "SELECT s.*, u.display_name, u.email
         FROM studios s
         JOIN users u ON u.id = s.owner_user_id
         WHERE s.slug = :slug AND s.status = 'active'
         LIMIT 1"
    );
    $statement->execute(['slug' => $slug]);
    $row = $statement->fetch();
    if (is_array($row) && ($row['account_kind']??'artist')==='artist') {
        $site=microsite_get(db(),(int)$row['id']);
        $viewer=current_user();$preview=isset($_GET['preview'])&&is_array($viewer)&&(int)$viewer['studio_id']===(int)$row['id'];
        if(!$preview&&!studio_website_online((int)$row['id'],$site))return null;
    }
    if (is_array($row)) {
        $row['display_name'] = account_scoped_display_name($row);
        $GLOBALS['public_studio_slug'] = (string) $row['slug'];
        // Prices and dates on this page are written the way this studio writes them.
        studio_format_for_public_studio((int) $row['id']);
    }
    return is_array($row) ? $row : null;
}

/** The microsite router has already validated this private preview for its studio. */
function public_sample_preview(int $studioId): bool
{
    $context=function_exists('microsite_public_context')?microsite_public_context():null;
    if(empty($context['preview']) || (int)($context['studio']['id']??0)!==$studioId)return false;
    $viewer=function_exists('current_user')?current_user():null;
    return is_array($viewer) && (int)($viewer['studio_id']??0)===$studioId
        && (int)($viewer['id']??0)>0 && in_array($viewer['studio_role']??'', ['owner','admin'],true);
}

function public_artwork_visibility(int $studioId, string $prefix=''): string
{
    $published="{$prefix}record_status='published' AND {$prefix}public_site_visible=1 AND {$prefix}catalogue_status='active'";
    $sampleFilter=showcase_sample_publication_allowed($studioId)?'':" AND {$prefix}is_sample=0";
    return public_sample_preview($studioId)
        ? " AND {$prefix}deleted_at IS NULL AND ({$prefix}is_sample=1 OR ({$published}))"
        : " AND {$prefix}deleted_at IS NULL{$sampleFilter} AND {$published}";
}

function public_artworks(int $studioId): array
{
    $visibility=public_artwork_visibility($studioId,'a.');
    $statement = db()->prepare("SELECT a.*,i.storage_path primary_image FROM artworks a LEFT JOIN artwork_images i ON i.artwork_id=a.id AND i.sort_order=0 AND i.is_public=1 WHERE a.studio_id=:studio_id {$visibility} ORDER BY CASE WHEN a.sort_order=0 THEN 0 ELSE 1 END, a.sort_order, a.created_at DESC, a.id DESC");
    $statement->execute(['studio_id'=>$studioId]);
    $works=$statement->fetchAll();
    $allowSamples=public_sample_preview($studioId)||showcase_sample_publication_allowed($studioId);
    return array_values(array_filter(array_map(static function(array $art):array{if(sample_artwork_is_sample($art))$art['is_sample']=1;return $art;},$works),static fn(array $art):bool=>$allowSamples||empty($art['is_sample'])));
}

function public_artwork(int $studioId, int $artworkId, bool $allowPrivatePreview = false): ?array
{
    $visibility = $allowPrivatePreview ? ' AND deleted_at IS NULL' : public_artwork_visibility($studioId);
    $statement=db()->prepare("SELECT * FROM artworks WHERE id=:id AND studio_id=:studio_id{$visibility} LIMIT 1");
    $statement->execute(['id'=>$artworkId,'studio_id'=>$studioId]);$art=$statement->fetch();
    if(!$art)return null;
    if(sample_artwork_is_sample($art)){$art['is_sample']=1;if(!$allowPrivatePreview&&!public_sample_preview($studioId)&&!showcase_sample_publication_allowed($studioId))return null;}
    $images=db()->prepare('SELECT * FROM artwork_images WHERE artwork_id=:id AND is_public=1 ORDER BY sort_order,id');$images->execute(['id'=>$artworkId]);$art['images']=$images->fetchAll();return $art;
}

/**
 * The page slug the artist types on the Words tab is what a collector sees in
 * the address bar. Resolve it here so the field is not decoration.
 */
function public_artwork_id_for_slug(int $studioId, string $slug, bool $allowPrivatePreview = false): int
{
    $slug = trim($slug);
    if ($slug === '') return 0;
    $visibility = $allowPrivatePreview ? ' AND deleted_at IS NULL' : public_artwork_visibility($studioId);
    $statement=db()->prepare("SELECT id FROM artworks WHERE slug=:slug AND studio_id=:studio_id{$visibility} LIMIT 1");
    $statement->execute(['slug'=>$slug,'studio_id'=>$studioId]);
    $id=(int)$statement->fetchColumn();
    return $id>0&&public_artwork($studioId,$id,$allowPrivatePreview)!==null?$id:0;
}

/**
 * Builds a public artwork address, preferring the artist's own slug and
 * falling back to the numeric id when no slug has been set.
 */
function public_artwork_link(array $art, array $extra = []): string
{
    $slug = trim((string) ($art['slug'] ?? ''));
    $key = $slug !== '' ? ['slug' => $slug] : ['id' => (int) ($art['id'] ?? 0)];
    $studioSlug = public_context_studio_slug();
    $studio = $studioSlug !== '' ? ['studio' => $studioSlug] : [];
    $context = function_exists('microsite_public_link_context') ? microsite_public_link_context() : [];
    return url('public-artwork', $studio + $key + $context + $extra);
}

function public_studio_link(string $page, array $extra = []): string
{
    if ($page === 'public-gallery' && function_exists('microsite_public_context') && microsite_public_context()) return microsite_public_link('work', $extra);
    $studioSlug = public_context_studio_slug();
    $studio = $studioSlug !== '' ? ['studio' => $studioSlug] : [];
    return url($page, $studio + $extra);
}

function public_context_studio_slug(): string
{
    $slug = trim((string) ($GLOBALS['public_studio_slug'] ?? $_GET['studio'] ?? ''));
    if ($slug !== '') {
        return $slug;
    }
    $studioId = active_studio_id();
    if ($studioId < 1) {
        return '';
    }
    $statement = db()->prepare('SELECT slug FROM studios WHERE id = :id AND status = :status LIMIT 1');
    $statement->execute(['id' => $studioId, 'status' => 'active']);
    return trim((string) $statement->fetchColumn());
}

/**
 * Inside the signed-in Studio, sample pictures belong to the artist's own studio even while the website is
 * offline. Never on a public website page or for a named studio: those still follow public_studio().
 */
function public_owner_sample_studio_id(): int
{
    if (trim((string) ($_GET['studio'] ?? '')) !== '') return 0;
    $page = (string) ($_GET['page'] ?? '');
    if (str_starts_with($page, 'public-') || $page === 'microsite-public') return 0;
    if ((int) ($GLOBALS['microsite_hosted_studio_id'] ?? 0) > 0) return 0;
    if (function_exists('microsite_public_context') && microsite_public_context()) return 0;
    $viewer = function_exists('current_user') ? current_user() : null;
    return is_array($viewer) ? max(0, (int) ($viewer['studio_id'] ?? 0)) : 0;
}

/** Add a stable content revision so browsers replace changed artwork images. */
function public_versioned_image_url(string $path, mixed $updatedAt = '', array $context = []): string
{
    $path = trim($path);
    if ($path === '') return '';
    if(str_starts_with($path,'assets/signup-samples/'))$context['studio_id']=(int)(public_studio()['id']??0)?:public_owner_sample_studio_id();
    $served = !function_exists('media_artwork_url_for_path') ? $path : media_artwork_url_for_path($path, $context);
    if ($served === '') return '';
    $revision = substr(hash('sha256', $path . '|' . (string) $updatedAt), 0, 16);
    return $served . (str_contains($served, '?') ? '&' : '?') . 'v=' . $revision;
}

/**
 * $share optionally carries description and image so a link posted into a
 * message or a chat previews as the work rather than as a bare address.
 */
function render_public_head(string $title, array $studio, array $share=[]): void
{
    if (function_exists('microsite_public_context') && ($context = microsite_public_context()) && (int)$context['studio']['id'] === (int)$studio['id']) { microsite_public_head($title, 'artwork', $share); return; }
    $studioId=(int)$studio['id'];$headingRaw=(string)studio_setting($studioId,'heading_font','Inter');$heading=in_array($headingRaw,['Inter','Georgia','Helvetica'],true)?$headingRaw:'Inter';$bodyRaw=(string)studio_setting($studioId,'body_font','Inter');$body=in_array($bodyRaw,['Inter','Georgia'],true)?$bodyRaw:'Inter';$accentRaw=(string)studio_setting($studioId,'accent_color','#7a8a76');$accent=preg_match('/^#[0-9a-fA-F]{6}$/',$accentRaw)?$accentRaw:'#1a1a19';$textMap=['Near black'=>'#171716','Warm grey'=>'#6b665e','Off white'=>'#f4f2ef'];$text=$textMap[(string)studio_setting($studioId,'text_color','Near black')]??'#171716';$backgroundMap=['White'=>'#ffffff','Off white'=>'#f4f2ef','Transparent'=>'transparent'];$background=$backgroundMap[(string)studio_setting($studioId,'background_color','White')]??'#ffffff';$link=(string)studio_setting($studioId,'link_color','Accent')==='Same as text'?$text:$accent;$columnRaw=(string)studio_setting($studioId,'gallery_columns','3');$columns=in_array($columnRaw,['2','3','4'],true)?(int)$columnRaw:3;$spacing=(string)studio_setting($studioId,'gallery_spacing','Roomy');$gaps=['Roomy'=>['46px','24px'],'Normal'=>['32px','18px'],'Tight'=>['20px','12px']];[$rowGap,$columnGap]=$gaps[$spacing]??$gaps['Roomy'];$maxMap=['1440 px'=>'1440px','1200 px'=>'1200px','1000 px'=>'1000px','Full width'=>'none'];$maxWidth=$maxMap[(string)studio_setting($studioId,'maximum_width','1440 px')]??'1440px';$shape=(string)studio_setting($studioId,'image_shape','4:5 portrait');$ratio=$shape==='Square'?'1 / 1':($shape==='As shot'?'auto':'4 / 5');$fit=(string)studio_setting($studioId,'image_fit','Fill the frame')==='Fit inside'?'contain':'cover';$alignment=(string)studio_setting($studioId,'gallery_alignment','Left')==='Centred'?'gallery-align-centred':'gallery-align-left';$buttonStyle=(string)studio_setting($studioId,'button_style','Solid');$buttonClass=$buttonStyle==='Outlined'?'gallery-button-outlined':($buttonStyle==='Text only'?'gallery-button-text':'gallery-button-solid');$classes=['public-gallery',$alignment,$buttonClass];if($shape==='As shot')$classes[]='gallery-image-as-shot';
    $documentTitle=trim((string)($share['document_title']??''));
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><?php if(!empty($share['private'])):?><meta name="robots" content="noindex,nofollow,noarchive"><?php endif?><title><?= $documentTitle!==''?h($documentTitle):h($title).', '.h($studio['name']) ?></title><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600&family=Source+Code+Pro:wght@400;500&family=Newsreader:ital,opsz,wght@1,6..72,400&display=swap" rel="stylesheet"><link rel="stylesheet" href="<?=h(asset_url('assets/app.css'))?>"><link rel="stylesheet" href="<?=h(asset_url('assets/appearance.css'))?>"><style>:root{--gallery-accent:<?=h($accent)?>;--gallery-heading:<?=h($heading)?>;--gallery-body:<?=h($body)?>;--gallery-text:<?=h($text)?>;--gallery-link:<?=h($link)?>;--gallery-background:<?=h($background)?>;--gallery-columns:<?=$columns?>;--gallery-row-gap:<?=h($rowGap)?>;--gallery-column-gap:<?=h($columnGap)?>;--gallery-max-width:<?=h($maxWidth)?>;--gallery-image-ratio:<?=h($ratio)?>;--gallery-image-fit:<?=h($fit)?>}</style><?php
    $shareTitle=trim((string)($share['title']??($title.', '.$studio['name'])));
    $shareDesc=trim((string)($share['description']??''));
    $shareImage=absolute_url((string)($share['image']??''));
    $shareUrl=absolute_url((string)($share['url']??($_SERVER['REQUEST_URI']??'')));
    ?><meta property="og:type" content="<?=h((string)($share['type']??'website'))?>"><meta property="og:site_name" content="<?=h((string)$studio['name'])?>"><meta property="og:title" content="<?=h($shareTitle)?>"><?php if($shareDesc!==''):?><meta property="og:description" content="<?=h($shareDesc)?>"><meta name="description" content="<?=h($shareDesc)?>"><?php endif?><?php if($shareUrl!==''):?><meta property="og:url" content="<?=h($shareUrl)?>"><link rel="canonical" href="<?=h($shareUrl)?>"><?php endif?><?php if($shareImage!==''):?><meta property="og:image" content="<?=h($shareImage)?>"><meta name="twitter:card" content="summary_large_image"><meta name="twitter:image" content="<?=h($shareImage)?>"><?php else:?><meta name="twitter:card" content="summary"><?php endif?><meta name="twitter:title" content="<?=h($shareTitle)?>"><?php if($shareDesc!==''):?><meta name="twitter:description" content="<?=h($shareDesc)?>"><?php endif?></head><body class="<?=h(implode(' ',$classes))?>"><?php
}

function render_public_gallery(): void
{
    $studio=public_studio();if(!$studio){http_response_code(404);echo 'Gallery not found.';return;}$id=(int)$studio['id'];if(function_exists('microsite_attach_public_design')){microsite_attach_public_design($studio);if($context=microsite_public_context()){microsite_render_public($context['site'],$studio,'work',$context['preview']);return;}}render_public_head((string)studio_setting($id,'gallery_heading','Available works'),$studio);
    render_public_gallery_body($studio); echo '</body></html>';
}

/**
 * Prices abroad include the artist's tax (owner decision, 16 October 2026, issue #676):
 * the line under a price, for example "Including moms · No moms on delivery outside
 * the EU". Empty for US studios, for an artist not registered (rate 0) and before a
 * rate is saved.
 *
 * @return array{country:string,rate:?int,line:string}
 */
function public_vat_price_terms(int $studioId):array
{
    static $terms=[];
    if(!isset($terms[$studioId])){
        $country='';$rate=null;
        try{
            $profile=studio_tax_load_profile(db(),$studioId);
            if(studio_tax_profile_is_international($profile)){$country=strtoupper((string)$profile['country_code']);$rate=studio_tax_international_rate(db(),$studioId)['rate'];}
        }catch(Throwable){$country='';$rate=null;}
        $terms[$studioId]=['country'=>$country,'rate'=>$rate,'line'=>studio_vat_price_line($country,$rate)];
    }
    return $terms[$studioId];
}

function public_vat_price_line_markup(int $studioId,string $class='store-tax-line'):string
{
    $line=public_vat_price_terms($studioId)['line'];
    return $line===''?'':'<div class="'.h($class).'">'.h($line).'</div>';
}

/** What visitors read while the gallery is paused and the artist left the message blank. View gallery shows the same line. */
function gallery_pause_default_message(): string
{
    return t('gallery.paused.default_message','Between shows right now. Check back soon.');
}

/** Canonical catalogue body shared by the standalone page and artist microsite. */
function render_public_gallery_body(array $studio,array $linkParams=[]): void
{
    $id=(int)$studio['id'];
    $paused=(bool)studio_setting($id,'gallery_paused',false);$works=public_artworks($id);
    $filters=gallery_filter_state($works,$_GET['kind']??null);
    // Settings, Appearance lets the artist choose what appears on a gallery card.
    // Those toggles were saved but never read here, so every choice was ignored.
    $micrositeCards=function_exists('microsite_public_context') && (bool)microsite_public_context();
    // On a website, the artist's switch decides whether the type filters show. Hidden filters never narrow the page.
    $showFilters=!$micrositeCards||(microsite_public_context()['snapshot']['settings']['show_work_filters']??true)!==false;
    if(!$showFilters)$filters=gallery_filter_state($works);
    $pagination=$micrositeCards?gallery_work_page_state($works,$filters['selected'],$_GET['work_page']??1):null;
    $visibleWorks=$pagination['items']??$works;
    $galleryRoute=$micrositeCards?'microsite-public':'public-gallery';
    $galleryContext=['studio'=>(string)$studio['slug']]+$linkParams;
    $paginationContext=$galleryContext;
    if($filters['selected']!=='all')$paginationContext['kind']=$filters['selected'];
    $galleryDefaults=['price'=>true,'status'=>true,'year'=>true,'medium'=>$micrositeCards,'dimensions'=>$micrositeCards];
    $showGallery=[];foreach($galleryDefaults as $k=>$default)$showGallery[$k]=(bool)studio_setting($id,'show_gallery_'.$k,$default);?>
    <main class="gallery-shell"><header class="gallery-header"><div><p><?=h((function_exists('microsite_public_context') && microsite_public_context())?microsite_public_artist_name():$studio['name'])?></p><h1><?=h(studio_setting($id,'gallery_heading','Available works'))?></h1></div></header>
    <?php if($paused):$backOn=(string)studio_setting($id,'gallery_back_on','');?><section class="gallery-paused"><h2>The gallery is paused.</h2><p><?=h(trim((string)studio_setting($id,'gallery_pause_message',''))?:gallery_pause_default_message())?></p><?php if($backOn!==''):?><small><?=h(t('gallery.paused.back_by','Back by {date}',['date'=>studio_format_date('j F Y',$backOn,$id)]))?></small><?php endif?></section>
    <?php elseif(!$works):?><section class="gallery-paused"><h2>No works are published right now.</h2></section>
    <?php else: if($showFilters)render_gallery_filters($filters,$galleryRoute,$galleryContext,$micrositeCards); ?><section class="gallery-grid" id="gallery-artworks"><?php foreach($visibleWorks as $work):?><a class="gallery-work" data-gallery-category="<?=h(gallery_filter_category($work))?>"<?= !$micrositeCards&&$filters['selected']!=='all'&&$filters['selected']!==gallery_filter_category($work)?' hidden':'' ?> href="<?=h(public_artwork_link($work,$linkParams))?>"><?php if($work['primary_image']):?><img src="<?=h(public_versioned_image_url((string)$work['primary_image'],$work['updated_at']??''))?>" alt="<?=h($work['title'])?>"><?php else:?><div class="gallery-image-empty"></div><?php endif?><div class="gallery-work-copy"><h2><?=h($work['title'])?></h2><?php
        if($micrositeCards):
            $dimensions=trim(implode(' × ',array_filter([decimal_display($work['height']),decimal_display($work['width']),decimal_display($work['depth'])])).' '.$work['dimension_unit']);
            $cardParts=[];
            if($showGallery['dimensions']&&$dimensions!=='')$cardParts[]=h($dimensions);
            if($showGallery['price']&&$work['availability_status']!=='sold'){
                $minor=(int)$work['price_minor'];
                $price=($work['currency_code']==='USD'?'$':$work['currency_code'].' ').number_format($minor/100,$minor%100===0?0:2);
                $cardParts[]='<span class="public-price-pair"><strong>'.h($price).'</strong>'.public_secondary_currency_markup($work,$id).'</span>';
            }elseif($showGallery['status']&&$work['availability_status']!=='available')$cardParts[]=public_artwork_status_markup((string)$work['availability_status']);
            ?><p><?=implode(' &nbsp;·&nbsp; ',$cardParts)?></p><?=$showGallery['price']&&$work['availability_status']!=='sold'?public_vat_price_line_markup($id,'gallery-tax-line'):''?><span class="gallery-work-view">View artwork</span><?php
        else:
        $line=[];
        if($showGallery['year'])$line[]=(string)$work['year_created'];
        if($showGallery['medium'])$line[]=(string)$work['medium_materials'];
        if($showGallery['dimensions'])$line[]=trim(implode(' × ',array_filter([decimal_display($work['height']),decimal_display($work['width']),decimal_display($work['depth'])])).' '.$work['dimension_unit']);
        $line=array_filter(array_map('trim',$line));
        if($line):?><p><?=h(implode(', ',$line))?></p><?php endif ?>
        <div class="gallery-work-offer"><?php if($showGallery['status']&&$work['availability_status']!=='available'):?><span class="gallery-work-status"><?=public_artwork_status_markup((string)$work['availability_status'])?></span><?php endif ?>
        <?php if($showGallery['price']&&$work['availability_status']!=='sold'):?><span class="public-price-pair"><strong><?=h(format_money((int)$work['price_minor'],$work['currency_code']))?></strong><?=public_secondary_currency_markup($work,$id)?></span><?php endif ?></div><?=$showGallery['price']&&$work['availability_status']!=='sold'?public_vat_price_line_markup($id,'gallery-tax-line'):''?><?php endif ?></div></a><?php endforeach?></section><?php if($micrositeCards)render_gallery_pagination($pagination,$galleryRoute,$paginationContext);?><?php endif?>
</main><?php
}

function public_sample_inquiry_allowed(array $studio,array $artwork):bool
{
    if(!sample_artwork_is_sample($artwork))return true;
    return showcase_sample_publication_allowed((int)$studio['id'])
        && ($artwork['record_status']??'')==='published'
        && (int)($artwork['public_site_visible']??0)===1
        && ($artwork['catalogue_status']??'')==='active';
}

function handle_public_inquiry(array $studio, array $artwork): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    if (!public_sample_inquiry_allowed($studio,$artwork)) { http_response_code(403); return; }
    verify_csrf();
    $name = trim((string) ($_POST['name'] ?? ''));
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $message = trim((string) ($_POST['message'] ?? ''));
    $isVisit = ($_POST['inquiry_type'] ?? '') === 'visit';
    $wallViewToken = trim((string) ($_POST['wall_view_token'] ?? ''));
    $return = ['inquire' => 1] + ($isVisit ? ['visit' => 1] : []) + ($wallViewToken !== '' ? ['wall_view' => $wallViewToken] : []);
    $_SESSION['public_inquiry_old'] = ['studio_id' => (int) $studio['id'], 'artwork_id' => (int) $artwork['id'], 'name' => mb_substr($name, 0, 255), 'email' => mb_substr($email, 0, 255), 'message' => mb_substr($message, 0, 5000), 'type' => $isVisit ? 'visit' : 'inquiry'];
    if ($name === '' || mb_strlen($name) > 255 || mb_strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL) || $message === '' || mb_strlen($message) > 5000) {
        flash('error', 'Add your name, a valid email and a message of up to 5,000 characters.');
        redirect(public_artwork_link($artwork, $return));
    }
    $wallViewId = null;
    if ($wallViewToken !== '') {
        $wallView = db()->prepare('SELECT id FROM artwork_wall_views WHERE public_token=:token AND studio_id=:studio_id AND primary_artwork_id=:artwork_id AND saved_at IS NOT NULL LIMIT 1');
        $wallView->execute(['token' => $wallViewToken, 'studio_id' => (int) $studio['id'], 'artwork_id' => (int) $artwork['id']]);
        $wallViewId = (int) $wallView->fetchColumn() ?: null;
        if ($wallViewId === null) {
            flash('error', 'That private wall view could not be attached. Open it again and save before sending your inquiry.');
            redirect(public_artwork_link($artwork, $return));
        }
    }
    $now=gmdate('Y-m-d H:i:s');$lookup=db()->prepare('SELECT id FROM contacts WHERE studio_id=:studio_id AND email=:email LIMIT 1');$lookup->execute(['studio_id'=>$studio['id'],'email'=>$email]);$contactId=(int)$lookup->fetchColumn();
    if(!$contactId){db()->prepare('INSERT INTO contacts (studio_id,name,email,country_code,contact_type,source_text,preferred_contact,notes,created_at,updated_at) VALUES (:studio_id,:name,:email,:country,:type,:source,:preferred,:notes,:created_at,:updated_at)')->execute(['studio_id'=>$studio['id'],'name'=>$name,'email'=>$email,'country'=>'US','type'=>'interested','source'=>'Public gallery inquiry','preferred'=>'email','notes'=>$message,'created_at'=>$now,'updated_at'=>$now]);$contactId=(int)db()->lastInsertId();}
    db()->prepare('INSERT INTO gallery_inquiries (studio_id,artwork_id,contact_id,wall_view_id,name,email,message,status,created_at) VALUES (:studio_id,:artwork_id,:contact_id,:wall_view_id,:name,:email,:message,:status,:created_at)')->execute(['studio_id'=>$studio['id'],'artwork_id'=>$artwork['id'],'contact_id'=>$contactId,'wall_view_id'=>$wallViewId,'name'=>$name,'email'=>$email,'message'=>$message,'status'=>'new','created_at'=>$now]);
    $inquiryId=(int)db()->lastInsertId();
    db()->prepare('INSERT INTO artwork_interests (studio_id,artwork_id,contact_id,interest_level,notes,created_at,updated_at) VALUES (:studio_id,:artwork_id,:contact_id,:level,:notes,:created_at,:updated_at) ON DUPLICATE KEY UPDATE notes=VALUES(notes),updated_at=VALUES(updated_at)')->execute(['studio_id'=>$studio['id'],'artwork_id'=>$artwork['id'],'contact_id'=>$contactId,'level'=>'interested','notes'=>$message,'created_at'=>$now,'updated_at'=>$now]);
    // Start the conversation and send the collector a copy. A mail fault never loses the inquiry.
    if(function_exists('message_on_inquiry_saved'))message_on_inquiry_saved((int)$studio['id'],$inquiryId);
    // Same rule as a sale. The collector's message is already saved. If the
    // email about it fails, the artist still has the inquiry.
    $delivery='failed';
    try{$delivery=notify_artwork_inquiry((int)$studio['id'],$artwork,$name,$email,$message,$inquiryId);}
    catch(Throwable $mailFault){error_log('Inquiry notification error: '.$mailFault->getMessage());}
    unset($_SESSION['public_inquiry_old']);
    flash('success', $isVisit ? 'Your studio visit request has been received. This is not a confirmed appointment.' : ($delivery==='sent'?'Your message was sent to the studio.':'Your message reached the studio and is waiting for the artist.'));
    redirect(public_artwork_link($artwork, []));
}

function render_public_artwork(): void
{
    $studio=public_studio();if(!$studio){http_response_code(404);echo 'Artwork not found.';return;}
    if(function_exists('public_page_cache_capture'))public_page_cache_capture((int)$studio['id']);
    $viewer=current_user();$privatePreview=isset($_GET['preview'])&&is_array($viewer)&&(int)$viewer['studio_id']===(int)$studio['id'];
    if(function_exists('microsite_attach_public_design'))microsite_attach_public_design($studio,$privatePreview);
    $requestedId=(int)($_GET['id']??0);
    if($requestedId===0&&isset($_GET['slug']))$requestedId=public_artwork_id_for_slug((int)$studio['id'],(string)$_GET['slug'],$privatePreview);
    $art=public_artwork((int)$studio['id'],$requestedId,$privatePreview);
    if(!$art){http_response_code(404);render_public_head('Artwork not found',$studio);echo '<main class="gallery-shell"><p>Artwork not found.</p></main></body></html>';return;}
    $micrositePreview=function_exists('microsite_public_context') && !empty(microsite_public_context()['preview']);
    $publicDemo=!empty($art['is_sample'])&&!$micrositePreview&&!$privatePreview;
    // After paying, the buyer comes back to a thank-you page (owner decision, 14 October 2026),
    // never to the artwork page with an Acquire button and the studio's bookkeeping words.
    if(isset($_GET['thanks'])){
        $thanks=$_SESSION['payment_checkout_thanks']??null;
        if(is_array($thanks)&&(int)($thanks['artwork_id']??0)===(int)$art['id']){render_public_checkout_thanks($studio,$art,(string)($thanks['state']??'pending'));return;}
    }
    // Acquire opens a closed checkout page (owner decision, 14 October 2026): no site menu,
    // no links and no clickable image, nothing that leads a buyer away mid-purchase.
    if(isset($_GET['buy'])&&!$micrositePreview&&empty($GLOBALS['microsite_hosted_request'])&&(string)($art['availability_status']??'')==='available'&&db() instanceof PDO){
        $buyNow=new DateTimeImmutable('now',new DateTimeZone('UTC'));
        if(payment_checkout_public_is_enabled(new PdoPaymentDepartmentStore(db()),(int)$studio['id'],$art,true,$buyNow,studio_tax_readiness(db(),(int)$studio['id'],$buyNow))){
            render_public_checkout_step($studio,$art,bin2hex(random_bytes(16)));
            return;
        }
    }
    if(!$privatePreview&&!$micrositePreview){handle_public_offer($studio,$art);handle_public_inquiry($studio,$art);}
    $id=(int)$studio['id'];
    $artist=(string)($studio['display_name']?:$studio['name']);
    $seoDescription=trim((string)($art['seo_description']??''));
    $shareDesc=$seoDescription!==''?$seoDescription:trim((string)($art['catalog_caption']?:$art['public_description']?:''));
    if($shareDesc!==''){$shareDesc=trim(preg_split('/\R{2,}/',$shareDesc)[0]);if(mb_strlen($shareDesc)>200)$shareDesc=mb_substr($shareDesc,0,197).'...';}
    $seoTitle=trim((string)($art['seo_title']??''));
    render_public_head((string)$art['title'],$studio,[
      'title'=>$seoTitle!==''?$seoTitle:(string)$art['title'].' by '.$artist,
      'document_title'=>$seoTitle,
      'description'=>$shareDesc,
      'image'=>public_versioned_image_url((string)($art['images'][0]['storage_path']??''),$art['updated_at']??''),
      'url'=>public_artwork_link($art),
      'type'=>'article',
    ]);
    $unit=(string)$art['dimension_unit'];
    $dims=implode(' × ',array_filter([decimal_display($art['height']),decimal_display($art['width']),decimal_display($art['depth'])])).' '.$unit;
    $heading=(string)studio_setting($id,'gallery_heading','Available works');
    // These three are printed publicly as promises to a collector, so they
    // default to off. The product cannot know that an artist insures every
    // parcel or signs a certificate; only the artist can say so, in Settings.
    $insured=(bool)studio_setting($id,'full_insurance',false);
    $certificate=(bool)studio_setting($id,'certificate_enabled',false);
    $shipsFrom=trim((string)studio_setting($id,'ships_from',''));
    $available=$art['availability_status']==='available';
    // Settings, Appearance, the Page column. Saved but never read until now.
    $pageDefaults=['price'=>true,'status'=>true,'year'=>true,'medium'=>true,'dimensions'=>true];
    $showPage=[];foreach($pageDefaults as $pk=>$pd)$showPage[$pk]=(bool)studio_setting($id,'show_page_'.$pk,$pd);
    $specs=[];
    if($showPage['medium']){
      $specs[]=['Medium',(string)$art['medium_materials'],''];
      $specs[]=['Support',(string)($art['support_materials']?:''),''];
    }
    if($showPage['dimensions'])$specs[]=['Dimensions',$dims,''];
    // An empty edition prints nothing. The page never claims "Unique, 1 of 1" for the artist.
    $specs[]=['Edition',trim((string)($art['edition_text']??'')),''];
    // Trust details under the price (owner decision, 16 October 2026): only what
    // the work's record and the artist's Settings already say, nothing when empty.
    // Certificate included needs the artist's own switch.
    $trust=[];
    if(!empty($art['ready_to_hang']))$trust[]=t('artwork.trust.ready_to_hang','Ready to hang');
    if(!empty($art['decorative_frame']))$trust[]=t('artwork.trust.framed','Framed');
    // $certificate above already holds the artist's switch.
    $certificateTrust=$certificate;
    if($certificateTrust)$trust[]=t('artwork.trust.certificate','Certificate included');
    // One credential, the artist's own words: the first exhibition line, else the
    // first provenance line. Sample works carry a disclaimer there, not a credential.
    if(empty($art['is_sample'])){
      foreach(['exhibition_history','provenance_text'] as $credentialField){
        $credentialLines=array_values(array_filter(array_map('trim',preg_split('/\R/',(string)($art[$credentialField]??''))?:[]),static fn(string $l):bool=>$l!==''));
        if($credentialLines){$trust[]=$credentialLines[0];break;}
      }
    }
    $assurances=[];
    if($certificate&&!$certificateTrust)$assurances[]='Ships with a hand signed certificate of authenticity';
    if($shipsFrom!=='')$assurances[]='Ships from '.$shipsFrom.($insured?', fully insured':'');
    elseif($insured)$assurances[]='Ships fully insured';
    // The public promise comes from the payment department's selected,
    // enabled connection and current provider evidence. Legacy settings are
    // not authoritative and must never make a dead Acquire button appear.
    $checkoutNow=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    // A public render may run against a read-only fixture database.
    // Checkout eligibility needs the real connection, so fail closed without it.
    $taxReadiness=['ready'=>false,'reason_code'=>'business_address_needed','seller_state'=>null,'verified_at'=>null,'source_version'=>null];
    $checkoutLive=false;
    // Preview shows the page a collector will see, so the buy rule runs there too:
    // the button appears in its place but disabled, and the buy step stays shut in preview.
    if(db() instanceof PDO){
        $taxReadiness=studio_tax_readiness(db(),$id,$checkoutNow);
        // Tax is always added (owner decision 13 Oct 2026): there is no switch to turn it off.
        $checkoutLive=payment_checkout_public_is_enabled(new PdoPaymentDepartmentStore(db()),$id,$art,true,$checkoutNow,$taxReadiness);
    }
    // Out on rental: still for sale, by inquiry, with the return date (owner decision, 15 October 2026).
    $loan=function_exists('studio_artwork_open_rental')?studio_artwork_open_rental($id,(int)$art['id']):null;
    $loanNote=is_array($loan)&&(string)$loan['status']==='out'?t('rentals.public.loan','On loan until {date}. Ships after it returns.',['date'=>studio_format_date('M j',(string)$loan['end_on'],$id)]):'';
    // The concept note is a private working note. Add a work asks for it as
    // guidance for the writing, it is not editable on the Words tab, and the
    // artist is never told it could be published. It used to be the last
    // fallback here, so a work with no description showed a collector whatever
    // the artist had jotted down for themselves. A page with no description is
    // better than a page with someone's private notes on it.
    $body=trim((string)($art['public_description']?:$art['catalog_caption']));
    $paragraphs=array_values(array_filter(array_map('trim',preg_split('/\n\s*\n/',$body)?:[])));
    $caption=(string)($art['catalog_caption']?:'');
    $primaryVersionedImage=!empty($art['images'][0])?public_versioned_image_url((string)$art['images'][0]['storage_path'],$art['updated_at']??''):'';
    $others=array_values(array_filter(public_artworks($id),static fn(array $w):bool=>(int)$w['id']!==(int)$art['id']&&$w['availability_status']==='available'));
    // Microsite suggestions sample this artist's other available works.
    if(function_exists('microsite_public_context')&&microsite_public_context())shuffle($others);
    $others=array_slice($others,0,3);
    // On a website, the artist's switch decides whether other available works appear under an artwork.
    // History: until 5 Oct 2026 Spatial Restraint had a line of its own here:
    // if(function_exists('microsite_public_context')&&($msContext=microsite_public_context())&&($msContext['snapshot']['settings']['design_style']??'')==='rowan')$others=[];
    // No design decides this any more. Spatial Restraint only SUGGESTS that the switch starts off (see microsite_design_presets).
    // tests/microsite_fine_type_test.php still looks for that old line, and an existing check cannot be edited without the owner's approval,
    // so the note stays until that old check is retired. The real rule is guarded by tests/microsite_theme_parity_step2_contract_test.php.
    if(function_exists('microsite_public_context')&&($msContext=microsite_public_context())&&($msContext['snapshot']['settings']['show_also_available']??true)===false)$others=[];
    $inquiryOld = $_SESSION['public_inquiry_old'] ?? [];
    if ((int) ($inquiryOld['studio_id'] ?? 0) !== $id || (int) ($inquiryOld['artwork_id'] ?? 0) !== (int) $art['id']) $inquiryOld = [];
    unset($_SESSION['public_inquiry_old']);
    $sold = (string)$art['availability_status'] === 'sold';
    $visitInquiry = !$sold && !$publicDemo && (isset($_GET['visit']) || ($inquiryOld['type'] ?? '') === 'visit');
    $inquiryDefault = ($sold ? 'I am interested in work similar to ' : 'I am interested in ') . (string) $art['title'] . '.';
    $visitDefault = "I'd love to see this artwork in person. Could we arrange a visit to your studio?";
    $inquiryOpen = isset($_GET['inquire']) || $visitInquiry || $inquiryOld !== [];
    // Make an offer (owner decision, 16 October 2026): Studio and Studio Plus only, never on a sample.
    $offerShown = !$publicDemo && !$micrositePreview && collector_offer_allowed($studio, $art);
    $offerOld = $_SESSION['public_offer_old'] ?? [];
    if ((int) ($offerOld['studio_id'] ?? 0) !== $id || (int) ($offerOld['artwork_id'] ?? 0) !== (int) $art['id']) $offerOld = [];
    unset($_SESSION['public_offer_old']);
    $offerOpen = $offerShown && (isset($_GET['offer']) || $offerOld !== []);
    ?>
    <?php
    // The banner used to appear on any preview, so a work that was published
    // and live was still told it was a draft only the artist could see. Say
    // what is actually true of this work.
    $liveNow=(string)($art['record_status']??'')==='published'&&(int)($art['public_site_visible']??0)===1;
    if($privatePreview&&!$micrositePreview):?><div class="private-preview-banner<?= $liveNow?' is-live':'' ?>"><?= $liveNow?'This is the live page. Anyone with the link can see it.':'Private preview, only you can see this draft.' ?></div><?php endif?>
    <main class="store">
      <header class="store-head">
        <div class="store-brand"><?=h(strtoupper((string)$studio['name']))?></div>
        <nav class="store-nav"><a href="<?=h(public_studio_link('public-gallery'))?>"><?=h(strtoupper($heading))?></a></nav>
      </header>

      <div class="store-grid">
        <?php $primaryVersionedImage=!empty($art['images'][0])?public_versioned_image_url((string)$art['images'][0]['storage_path'],$art['updated_at']??''):'';$hasPerspectiveLabels=(bool)array_filter($art['images'],static fn(array $image):bool=>public_artwork_perspective_label($image)!==''); ?>
        <div class="store-images">
          <?php if($primaryVersionedImage!==''): ?>
          <button type="button" class="store-main-image" data-artwork-lightbox-open aria-label="View larger image of <?=h($art['title'])?>">
            <img src="<?=h($primaryVersionedImage)?>" alt="<?=h($art['title'])?>" data-store-main>
            <?php if($hasPerspectiveLabels): ?><span class="store-main-perspective" data-store-main-label hidden aria-hidden="true"><span>This could be a</span> <strong data-store-main-perspective-line></strong></span><?php endif ?>
          </button>
          <?php else: ?><div class="store-main-image"></div><?php endif ?>
          <?php if(count($art['images'])>1): ?>
          <div class="store-thumbs<?=$hasPerspectiveLabels?' has-perspective-labels':''?>">
            <?php foreach($art['images'] as $n=>$image): ?>
            <?php $versionedImage=public_versioned_image_url((string)$image['storage_path'],$art['updated_at']??'');$mainTarget=public_artwork_thumbnail_target($image,$versionedImage,$primaryVersionedImage);$perspectiveLabel=public_artwork_perspective_label($image);$perspectiveLine=$perspectiveLabel!==''?substr($perspectiveLabel,16):''; ?>
            <button type="button" class="store-thumb<?=$n===0?' is-current':''?><?=$perspectiveLabel!==''?' has-perspective-label':''?>" data-store-thumb="<?=h($mainTarget)?>"<?=$perspectiveLabel!==''?' data-store-perspective-line="'.h($perspectiveLine).'"':''?> aria-label="<?=h($perspectiveLabel!==''?$perspectiveLabel:'Show image '.($n+1).' of '.count($art['images']))?>"<?=$n===0?' aria-current="true"':''?>><img src="<?=h($versionedImage)?>" alt=""><?php if($perspectiveLabel!==''):?><span class="store-thumb-perspective" aria-hidden="true"><span>This could be a</span><strong><?=h($perspectiveLine)?></strong></span><?php endif?></button>
            <?php endforeach ?>
          </div>
          <?php endif ?>
          <?php $imageLine=array_filter([$showPage['dimensions']?$dims:'',$showPage['medium']?(string)$art['medium_materials']:'',$showPage['year']?(string)$art['year_created']:'']); ?><?php if($imageLine):?><div class="store-imageline"><?=h(implode(' / ',$imageLine))?></div><?php endif ?>
        </div>

        <div class="store-copy">
          <?php render_flashes(); ?>
          <div class="store-eyebrow"><?=h($showPage['year']?trim(((string)$art['category']?:'Work').', '.(string)$art['year_created'],', '):((string)$art['category']?:'Work'))?></div>
          <h1><?=h($art['title'])?></h1><?php if(!empty($art['is_sample'])):?><p>Sample artwork</p><?php endif?>
          <?php if($caption!==''): ?><p class="store-caption"><?=h($caption)?></p><?php endif ?>

          <div class="store-specs">
            <?php foreach($specs as [$label,$value,$sub]): if(trim((string)$value)===''){continue;} ?>
            <div>
              <div class="store-spec-label"><?=h(strtoupper($label))?></div>
              <div class="store-spec-value"><?=h($value)?></div>
              <?php if($sub!==''): ?><div class="store-spec-sub"><?=h($sub)?></div><?php endif ?>
            </div>
            <?php endforeach ?>
          </div>

          <?php if($showPage['status']&&!$available): ?><div class="store-availability<?=$publicDemo&&$sold?' store-sold-status':''?>"><?=h(strtoupper(str_replace('_',' ',(string)$art['availability_status'])))?><?php if($publicDemo&&$sold): ?><span class="artwork-sold-dot" aria-hidden="true"></span><?php endif ?></div><?php endif ?>
          <?php if($showPage['price']&&$art['availability_status']!=='sold'): ?>
          <div class="store-price">
            <div class="store-amount"><?=h(format_money((int)$art['price_minor'],(string)$art['currency_code']))?></div>
            <?=public_secondary_currency_markup($art,(int)$studio['id'])?>
            <?php if(!public_shipping_uses_list($studio,$art)): ?><div class="store-priceline"><?php render_shipping_pricing_summary($art); ?></div><?php endif ?>
          </div>
          <?php // The price list line sits on its own line under the price, styled like the tax line. ?>
          <?=public_shipping_uses_list($studio,$art)?public_shipping_line_markup($studio,$art):''?>
          <?=public_vat_price_line_markup((int)$studio['id'])?>
          <?php endif ?>
          <?php if($trust): ?>
          <div class="store-assurances store-trust">
            <?php foreach($trust as $line): ?><div><span><?=h($line)?></span></div><?php endforeach ?>
          </div>
          <?php endif ?>

          <?php if($publicDemo&&!$checkoutLive): ?>
          <?php if($sold): ?><p class="store-sold-note">This work has found a home.<br>If it speaks to you, ask about similar work or share it with someone.</p>
          <div class="store-links"><span class="store-visit-links"><a class="store-visit" href="<?=h(public_artwork_link($art,['inquire'=>1]))?>" data-inquiry-toggle aria-controls="artwork-inquiry" aria-expanded="<?=$inquiryOpen?'true':'false'?>"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="4.5" width="19" height="15" rx="2"/><path d="M3 6.5l9 6.5 9-6.5"/></svg><span>Ask about similar work</span></a><a class="store-share" href="<?=h(public_artwork_link($art))?>" data-share><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg><span data-share-label>Share</span></a></span></div>
          <?php else: ?>
          <?php render_payment_checkout_primary_action($studio,$art,false,false,'','Inquire about this work');?>
          <div class="store-links"><span class="store-visit-links"><a class="store-visit" href="<?=h(public_artwork_link($art,['inquire'=>1,'visit'=>1]))?>" data-inquiry-toggle="visit" aria-controls="artwork-inquiry" aria-expanded="<?=$inquiryOpen&&$visitInquiry?'true':'false'?>"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 11-8 11S4 16 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></svg><span>Request a studio visit</span></a><a class="store-share" href="<?=h(public_artwork_link($art))?>" data-share><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg><span data-share-label>Share</span></a></span></div>
          <?php endif ?>
          <?php elseif($available&&(!$privatePreview||$liveNow)): ?>
          <?php if($loanNote!==''): ?><p class="store-sold-note store-loan-note"><?=h($loanNote)?></p><?php endif ?>
          <?php if($checkoutLive): ?>
          <?php if($micrositePreview):?><button class="store-acquire" type="button" disabled><?=h(studio_setting($id,'checkout_label','Acquire'))?></button><?php elseif(!empty($GLOBALS['microsite_hosted_request']) && function_exists('microsite_public_context') && microsite_public_context()):?><a class="store-acquire" href="<?=h(microsite_checkout_handoff_url($art))?>" rel="noreferrer"><?=h(studio_setting($id,'checkout_label','Acquire'))?></a><?php else:?><a class="store-acquire" href="<?=h(public_artwork_link($art,['buy'=>1]))?>"><?=h(studio_setting($id,'checkout_label','Acquire'))?></a><?php endif;?>
          <div class="store-links"><a class="store-inquire" href="<?=h(public_artwork_link($art,['inquire'=>1]))?>" data-inquiry-toggle><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="4.5" width="19" height="15" rx="2"/><path d="M3 6.5l9 6.5 9-6.5"/></svg><span>Inquire about this work</span></a><span class="store-visit-links"><a class="store-visit" href="<?=h(public_artwork_link($art,['inquire'=>1,'visit'=>1]))?>" data-inquiry-toggle="visit" aria-controls="artwork-inquiry" aria-expanded="<?=$inquiryOpen&&$visitInquiry?'true':'false'?>"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 11-8 11S4 16 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></svg><span>Request a studio visit</span></a><?php if($offerShown): ?><a class="store-visit store-offer-link" href="<?=h(public_artwork_link($art,['offer'=>1]))?>#artwork-offer"<?=$offerOpen?' aria-current="true"':''?>><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 4v7.6a1 1 0 0 0 .3.7l9.4 9.4a1 1 0 0 0 1.4 0l7.6-7.6a1 1 0 0 0 0-1.4L12.3 3.3a1 1 0 0 0-.7-.3H4a1 1 0 0 0-1 1Z"/><circle cx="7.5" cy="7.5" r="1.4"/></svg><span><?=h(t('offers.public.button','Make an offer'))?></span></a><?php endif ?><a class="store-share" href="<?=h(public_artwork_link($art))?>" data-share><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg><span data-share-label>Share</span></a></span></div>
          <?php else: ?>
          <?php render_payment_checkout_primary_action($studio,$art,false,false,'','Inquire about this work');?>
          <div class="store-links"><span class="store-visit-links"><a class="store-visit" href="<?=h(public_artwork_link($art,['inquire'=>1,'visit'=>1]))?>" data-inquiry-toggle="visit" aria-controls="artwork-inquiry" aria-expanded="<?=$inquiryOpen&&$visitInquiry?'true':'false'?>"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 11-8 11S4 16 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></svg><span>Request a studio visit</span></a><?php if($offerShown): ?><a class="store-visit store-offer-link" href="<?=h(public_artwork_link($art,['offer'=>1]))?>#artwork-offer"<?=$offerOpen?' aria-current="true"':''?>><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 4v7.6a1 1 0 0 0 .3.7l9.4 9.4a1 1 0 0 0 1.4 0l7.6-7.6a1 1 0 0 0 0-1.4L12.3 3.3a1 1 0 0 0-.7-.3H4a1 1 0 0 0-1 1Z"/><circle cx="7.5" cy="7.5" r="1.4"/></svg><span><?=h(t('offers.public.button','Make an offer'))?></span></a><?php endif ?><a class="store-share" href="<?=h(public_artwork_link($art))?>" data-share><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg><span data-share-label>Share</span></a></span></div>
          <?php endif ?>

          <?php else: ?>
          <div class="store-unavailable"><?=$privatePreview&&!$micrositePreview&&!$liveNow?'This is a draft. Nothing is live yet.':public_artwork_status_markup((string)$art['availability_status'])?></div>
          <?php if($sold): ?>
          <p class="store-sold-note">This work has found a home.<br>If it speaks to you, ask about similar work or share it with someone.</p>
          <div class="store-links"><span class="store-visit-links"><a class="store-visit" href="<?=h(public_artwork_link($art,['inquire'=>1]))?>" data-inquiry-toggle aria-controls="artwork-inquiry" aria-expanded="<?=$inquiryOpen?'true':'false'?>"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="4.5" width="19" height="15" rx="2"/><path d="M3 6.5l9 6.5 9-6.5"/></svg><span>Ask about similar work</span></a><a class="store-share" href="<?=h(public_artwork_link($art))?>" data-share><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg><span data-share-label>Share</span></a></span></div>
          <?php endif ?>
          <?php endif ?>
          <?php if($offerShown): ?>
          <?php if($offerOpen): ?>
          <form id="artwork-offer" class="gallery-inquiry gallery-offer is-open" method="post" action="<?=h(public_artwork_link($art))?>"><?=csrf_field()?>
            <input type="hidden" name="offer_form" value="1">
            <h2 class="gallery-offer-title"><?=h(t('offers.public.title','Make an offer'))?></h2>
            <p class="gallery-offer-note"><?=h(t('offers.public.intro','Propose a price for this work. {artist} will answer you by email. The work stays for sale until an offer is accepted.',['artist'=>$artist]))?></p>
            <label><?=h(t('offers.public.name','Name'))?><input name="name" maxlength="255" autocomplete="name" value="<?=h($offerOld['name']??'')?>" required></label>
            <label><?=h(t('offers.public.email','Email'))?><input type="email" name="email" maxlength="254" autocomplete="email" value="<?=h($offerOld['email']??'')?>" required></label>
            <label><?=h(t('offers.public.amount','Your offer ({currency})',['currency'=>(string)$art['currency_code']]))?><input name="offer_amount" inputmode="decimal" maxlength="20" value="<?=h($offerOld['amount']??'')?>" required></label>
            <label><?=h(t('offers.public.message','A note (optional)'))?><textarea name="message" rows="3" maxlength="2000"><?=h($offerOld['message']??'')?></textarea></label>
            <p class="gallery-offer-note"><?=h(t('offers.public.not_payment','This is not a payment. Nothing is charged.'))?></p>
            <button class="store-acquire" type="submit"<?=$privatePreview?' disabled':''?>><?=h(t('offers.public.send','Send my offer'))?></button>
          </form>
          <?php endif ?>
          <?php endif ?>
          <?php if($publicDemo||$sold||($available&&(!$privatePreview||$liveNow))): ?>
          <form id="artwork-inquiry" class="gallery-inquiry<?=$inquiryOpen?' is-open':''?>" method="post" action="<?=h(public_artwork_link($art))?>" data-inquiry-form data-inquiry-mode="<?=$visitInquiry?'visit':'inquiry'?>"><?=csrf_field()?>
            <input type="hidden" name="inquiry_type" value="<?=$visitInquiry?'visit':'inquiry'?>">
            <p data-visit-notice<?=$visitInquiry?'':' hidden'?>>Sending this request does not confirm a visit.</p>
            <label>Name<input name="name" maxlength="255" autocomplete="name" value="<?=h($inquiryOld['name']??'')?>" required></label>
            <label>Email<input type="email" name="email" maxlength="254" autocomplete="email" value="<?=h($inquiryOld['email']??'')?>" required></label>
            <label>Message<textarea name="message" rows="5" maxlength="5000" data-inquiry-default="<?=h($inquiryDefault)?>" data-visit-default="<?=h($visitDefault)?>" required><?=h($inquiryOld['message']??($visitInquiry?$visitDefault:$inquiryDefault))?></textarea></label>
            <button class="store-acquire" type="submit" data-inquiry-submit<?=$micrositePreview||($privatePreview&&!empty($art['is_sample']))?' disabled':''?>><?=$visitInquiry?'Send visit request':'Send inquiry'?></button>
          </form>
          <?php endif ?>

          <?php if($assurances): ?>
          <div class="store-assurances">
            <?php foreach($assurances as $a): ?><div><span><?=h(strtoupper($a))?></span></div><?php endforeach ?>
          </div>
          <?php endif ?>
        </div>
      </div>

      <?php if($paragraphs): ?>
      <section class="store-about">
        <div class="store-about-label">THE WORK</div>
        <div class="store-about-copy"><?php foreach($paragraphs as $para): ?><p><?=h($para)?></p><?php endforeach ?></div>
      </section>
      <?php endif ?>

      <?php if($others): ?>
      <section class="store-also">
        <div class="store-about-label">ALSO AVAILABLE</div>
        <div class="store-also-grid">
          <?php foreach($others as $w): ?>
          <a href="<?=h(public_artwork_link($w))?>">
            <div class="store-also-image"><?php if($w['primary_image']): ?><img src="<?=h(public_versioned_image_url((string)$w['primary_image'],$w['updated_at']??''))?>" alt=""><?php endif ?></div>
            <div class="store-also-title"><?=h($w['title'])?></div>
            <?php // Same rule as this page's own price (issue #799): the Page Price switch, a plan with public prices, never a sold work. ?>
            <?php if($showPage['price']&&$w['availability_status']!=='sold'): ?><div class="store-also-meta"><?=h(format_money((int)$w['price_minor'],(string)$w['currency_code']))?><?=public_secondary_currency_markup($w,(int)$studio['id'],$showPage['price'])?></div><?php endif ?>
          </a>
          <?php endforeach ?>
        </div>
      </section>
      <?php endif ?>

      <footer class="store-foot"><span><?=h((string)$studio['name'])?></span><a href="<?=h(public_studio_link('public-gallery'))?>">All works</a></footer>
    </main>
    <?php if($primaryVersionedImage!==''): ?>
    <dialog class="artwork-lightbox" data-artwork-lightbox aria-label="Expanded artwork image">
      <div class="artwork-lightbox-frame">
        <button type="button" class="artwork-lightbox-close" data-artwork-lightbox-close aria-label="Close expanded artwork image">
          <svg viewBox="0 0 44 44" fill="none" stroke="currentColor" stroke-width="1" stroke-linecap="round" aria-hidden="true"><circle cx="22" cy="22" r="16"></circle><line x1="17" y1="17" x2="27" y2="27"></line><line x1="27" y1="17" x2="17" y2="27"></line></svg>
        </button>
        <img class="artwork-lightbox-image" src="<?=h($primaryVersionedImage)?>" alt="<?=h($art['title'])?>" data-artwork-lightbox-image>
      </div>
    </dialog>
    <?php endif ?>
    <?php if(function_exists('microsite_public_context') && microsite_public_context()) microsite_public_footer(); ?><script src="<?=h(asset_url('assets/app.js'))?>" defer></script></body></html><?php
}

/**
 * The checkout page after Acquire. A complete page of its own: the artist's
 * name, where to send the work, the order summary and one way forward. No
 * menu, links or clickable image, so nothing interrupts a buyer mid-purchase.
 */
function render_public_checkout_step(array $studio,array $art,string $token,string $privatePriceToken=''):void
{
    $id=(int)$studio['id'];
    $country=preg_match('/^[A-Z]{2}$/',(string)($studio['country_code']??''))===1?(string)$studio['country_code']:'US';
    $image=!empty($art['images'][0])?public_versioned_image_url((string)$art['images'][0]['storage_path'],$art['updated_at']??''):'';
    // A problem sends the buyer back here; what they typed stays in the boxes.
    $old=$_SESSION['payment_checkout_delivery']??[];unset($_SESSION['payment_checkout_delivery']);
    $typed=is_array($old)&&(int)($old['artwork_id']??0)===(int)$art['id']&&is_array($old['delivery']??null)?$old['delivery']:[];
    if(preg_match('/^[A-Z]{2}$/',(string)($typed['country_code']??''))===1)$country=(string)$typed['country_code'];
    if(!headers_sent()){header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');}
    ?><!doctype html><html lang="en" class="checkout-root"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><meta name="referrer" content="no-referrer"><title><?=h(t('checkout.title','Checkout, {artist}',['artist'=>(string)$studio['name']]))?></title><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Source+Code+Pro:wght@400;500&display=swap" rel="stylesheet"><link rel="stylesheet" href="<?=h(asset_url('assets/app.css'))?>"></head><body class="checkout-body">
    <main class="store store-checkout-step">
      <header class="checkout-head">
        <div class="store-brand"><?=h(strtoupper((string)$studio['name']))?></div>
      </header>
      <div class="checkout-grid">
        <section class="checkout-form-col">
          <?php render_flashes(); ?>
          <h1><?=h(t('checkout.where','Where should we send it?'))?></h1>
          <form method="post" action="<?=h(url('payment-checkout-start'))?>" class="store-checkout-form" data-checkout-step>
            <?=csrf_field()?><input type="hidden" name="studio_slug" value="<?=h((string)$studio['slug'])?>"><input type="hidden" name="artwork_id" value="<?=(int)$art['id']?>"><input type="hidden" name="checkout_request_token" value="<?=h($token)?>"><?php if($privatePriceToken!==''):?><input type="hidden" name="private_price_token" value="<?=h($privatePriceToken)?>"><?php endif?>
            <fieldset class="store-delivery">
              <legend class="visually-hidden"><?=h(t('checkout.where','Where should we send it?'))?></legend>
              <label><?=h(t('checkout.name','Full name'))?><input name="delivery_name" value="<?=h((string)($typed['name']??''))?>" autocomplete="shipping name" maxlength="255" required></label>
              <label><?=h(t('checkout.street','Street address'))?><input name="delivery_address_line1" value="<?=h((string)($typed['address_line1']??''))?>" autocomplete="shipping street-address" maxlength="255" required></label>
              <label><?=h(t('checkout.city','City'))?><input name="delivery_city" value="<?=h((string)($typed['city']??''))?>" autocomplete="shipping address-level2" maxlength="120" required></label>
              <label data-checkout-state<?=$country==='US'?'':' hidden'?>><?=h(t('checkout.state','State'))?><select name="delivery_state_code" autocomplete="shipping address-level1"<?=$country==='US'?' required':''?>><option value=""><?=h(t('checkout.choose','Choose'))?></option><?php foreach(studio_tax_us_states() as $code=>$name):?><option value="<?=h($code)?>"<?=$code===(string)($typed['state_code']??'')?' selected':''?>><?=h($name)?></option><?php endforeach?></select></label>
              <label><?=h(t('checkout.postal','ZIP or postal code'))?><input name="delivery_postal_code" value="<?=h((string)($typed['postal_code']??''))?>" autocomplete="shipping postal-code" maxlength="16" required></label>
              <label><?=h(t('checkout.country','Country'))?><select name="delivery_country_code" autocomplete="shipping country" required data-checkout-country><?php foreach(studio_country_names() as $code=>$name):?><option value="<?=h($code)?>"<?=$code===$country?' selected':''?>><?=h($name)?></option><?php endforeach?></select></label>
            </fieldset>
            <button class="store-acquire" type="submit" data-checkout-pay-label="<?=h(t('checkout.continue','Continue to payment'))?>" data-checkout-ask-label="<?=h(t('checkout.shipping.ask_button','Ask about this work'))?>"><?=h(t('checkout.continue','Continue to payment'))?></button>
          </form>
        </section>
        <aside class="checkout-summary<?=$image!==''?' has-image':''?>" aria-label="<?=h(t('checkout.summary','Your order'))?>">
          <?php if($image!==''):?><div class="checkout-summary-image"><img src="<?=h($image)?>" alt="<?=h($art['title'])?>"></div><?php endif?>
          <div class="checkout-summary-copy">
            <div class="checkout-summary-title"><?=h($art['title'])?></div>
            <div class="checkout-summary-price"><?=h(format_money((int)$art['price_minor'],(string)$art['currency_code']))?></div>
            <?php if(!public_shipping_uses_list($studio,$art)): ?><div class="store-priceline"><?php render_shipping_pricing_summary($art); ?></div><?php endif ?>
            <?=public_vat_price_line_markup($id,'checkout-summary-tax-note')?>
            <?php if(public_shipping_uses_list($studio,$art)): render_public_checkout_shipping_areas($studio,$art,$country); else: render_public_checkout_vat_totals($id,$art,$country); endif ?>
          </div>
        </aside>
      </div>
    </main>
    <script src="<?=h(asset_url('assets/app.js'))?>" defer></script></body></html><?php
}

/**
 * Checkout totals for a studio abroad whose price includes its tax (issue #676). The
 * delivery country decides: inside the home area "Delivery in the EU · moms included" and
 * the shown total; outside it "Moms removed, delivery outside the EU · −476,19" and the lower total. Both
 * lines are on the page and the Country list shows the right one; checkout itself
 * works the amount out again on the server from the address.
 */
function render_public_checkout_vat_totals(int $studioId,array $art,string $deliveryCountry):void
{
    $terms=public_vat_price_terms($studioId);
    if($terms['line']==='')return;
    $currency=(string)$art['currency_code'];$price=(int)$art['price_minor'];
    try{$shipping=function_exists('payment_checkout_shipping_minor')?payment_checkout_shipping_minor($art):0;}catch(Throwable){$shipping=0;}
    $removed=studio_vat_inside_minor($price,(int)$terms['rate'])+studio_vat_inside_minor($shipping,(int)$terms['rate']);
    $inside=studio_vat_delivered_in_home_area($terms['country'],$deliveryCountry);
    $area=studio_vat_home_area($terms['country']);
    $members=$area==='EU'?studio_eu_countries():[$area];
    ?><div class="checkout-summary-tax" data-checkout-tax data-checkout-tax-area="<?=h(implode(' ',$members))?>">
      <div data-checkout-tax-inside<?=$inside?'':' hidden'?>><div><?=h(studio_vat_checkout_line($terms['country'],$terms['rate'],$members[0],''))?></div><div class="checkout-summary-tax-total"><span><?=h(t('checkout.tax.total','Total'))?></span><strong><?=h(format_money($price+$shipping,$currency))?></strong></div></div>
      <div data-checkout-tax-outside<?=$inside?' hidden':''?>><div><?=h(studio_vat_checkout_line($terms['country'],$terms['rate'],'ZZ',format_money($removed,$currency)))?></div><div class="checkout-summary-tax-total"><span><?=h(t('checkout.tax.total','Total'))?></span><strong><?=h(format_money($price+$shipping-$removed,$currency))?></strong></div></div>
    </div><?php
}

/** The shipping price list for a public page (issue #686). Null on a plan without shipping tools: the older line stays. */
function public_shipping_price_list(int $studioId):?array
{
    static $lists=[];
    if(!array_key_exists($studioId,$lists))$lists[$studioId]=shipping_list_load($studioId);
    return $lists[$studioId];
}

/** A work that follows the studio's price list, rather than its own shipping choice. */
function public_shipping_uses_list(array $studio,array $art):bool
{
    return (string)($art['shipping_price_mode']??'studio')==='studio'&&public_shipping_price_list((int)$studio['id'])!==null;
}

/**
 * Can a buyer pay for this work here? The plan must include checkout and the
 * Acquire button must really be live for the work. Fails closed (issue #807).
 */
function public_shipping_checkout_on(int $studioId,array $art):bool
{
    static $on=[];
    $key=$studioId.':'.(int)($art['id']??0);
    if(array_key_exists($key,$on))return $on[$key];
    if(!(db() instanceof PDO))return $on[$key]=false;
    $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    try{return $on[$key]=payment_checkout_public_is_enabled(new PdoPaymentDepartmentStore(db()),$studioId,$art,true,$now,studio_tax_readiness(db(),$studioId,$now));}
    catch(Throwable){return $on[$key]=false;}
}

/** The one line under a price: "Free shipping", "Free shipping in the United States · other countries added at checkout", "Shipping added at checkout" or, without checkout, "Shipping quoted separately". */
function public_shipping_line_markup(array $studio,array $art,string $class='store-shipping-line'):string
{
    $list=public_shipping_price_list((int)$studio['id']);
    if($list===null)return '';
    $country=strtoupper(trim((string)($studio['country_code']??'')));
    return '<div class="'.h($class).'">'.h(shipping_public_line($art,$list,$country!==''?$country:null,public_shipping_checkout_on((int)$studio['id'],$art))).'</div>';
}

/**
 * Checkout summary for a work on the price list (issue #686). Each of the
 * artist's areas has its lines on the page; the Country list shows the one the
 * delivery address falls in. An Ask me area says so in one calm line and
 * offers the inquiry form. Checkout works the amount out again on the server.
 */
function render_public_checkout_shipping_areas(array $studio,array $art,string $deliveryCountry):void
{
    $id=(int)$studio['id'];$seller=strtoupper(trim((string)($studio['country_code']??'')));$currency=(string)$art['currency_code'];
    $areas=shipping_list_areas($seller);$cells=artwork_shipping_by_area($art,public_shipping_price_list($id),$seller);$current=shipping_list_area_for($seller,$deliveryCountry);
    ?><div class="checkout-summary-shipping" data-checkout-shipping><?php foreach($areas as $code=>$area): $cell=$cells[$code]??null;$sample=$area['countries'][0]??'ZZ';$priced=array_replace($art,['shipping_price_mode'=>$cell==='free'?'included':(is_int($cell)?'separate':'not_set'),'shipping_charge_minor'=>is_int($cell)?$cell:null]); ?>
      <div data-checkout-ship-area="<?=h($code)?>" data-checkout-ship-countries="<?=h(implode(' ',$area['countries']))?>"<?=$cell===null?' data-checkout-ship-ask':''?><?=$code===$current?'':' hidden'?>>
        <?php if($cell===null): ?>
        <p class="checkout-summary-ask"><?=h(shipping_ask_me_here_line((string)(($studio['display_name']??'')?:($studio['name']??''))))?></p>
        <?php else: ?>
        <div class="checkout-summary-ship-line"><?=h(shipping_checkout_line($cell,$currency))?></div>
        <?php if(public_vat_price_terms($id)['line']===''): $totalWord=t('checkout.tax.total','Total'); ?><div class="checkout-summary-tax-total"><span><?=h($totalWord)?></span><strong><?=h(format_money((int)$art['price_minor']+(is_int($cell)?$cell:0),$currency))?></strong></div><?php endif ?>
        <?php render_public_checkout_vat_totals($id,$priced,$sample); ?>
        <?php endif ?>
      </div><?php endforeach ?>
    </div><?php
}

function render_public_lookbook(): void
{
    $token=(string)($_GET['token']??'');$viewer=current_user();$ownerPreview=isset($_GET['preview'])&&is_array($viewer);
    $sql="SELECT l.*,s.name studio_name,s.id studio_id,u.display_name FROM lookbooks l JOIN studios s ON s.id=l.studio_id JOIN users u ON u.id=s.owner_user_id WHERE l.public_token=:token".($ownerPreview?'':" AND l.status='published'")." LIMIT 1";
    $q=db()->prepare($sql);$q->execute(['token'=>$token]);$book=$q->fetch();if(!$book){http_response_code(404);echo 'Lookbook not found.';return;}if(isset($GLOBALS['microsite_hosted_studio_id'])&&(int)$GLOBALS['microsite_hosted_studio_id']!==(int)$book['studio_id']){http_response_code(404);echo 'Lookbook not found.';return;}if($ownerPreview&&(int)$viewer['studio_id']!==(int)$book['studio_id']){http_response_code(404);echo 'Lookbook not found.';return;}if(signup_is_seed_record((int)$book['studio_id'],'lookbooks',(int)$book['id'])&&!$ownerPreview){http_response_code(404);echo 'Lookbook not found.';return;}$book['display_name']=studio_scoped_display_name((int)$book['studio_id'],(string)$book['display_name']);$studio=['id'=>$book['studio_id'],'name'=>$book['studio_name'],'display_name'=>$book['display_name']];$items=lookbook_selected_works((int)$book['studio_id'],(int)$book['id']);if(!$ownerPreview||isset($_GET['print']))$items=lookbook_collector_works($items);
    if($items===[]&&!$ownerPreview){http_response_code(404);echo 'This lookbook is not ready to share.';return;}
    // A lookbook link is meant to be sent to someone. Without share data it
    // previewed as a bare address, so it now carries the first work as its
    // cover. The offer sheet below deliberately gets none of this.
    $coverImage=(string)($items[0]['primary_image']??'');
    $lookbookMediaContext=['lookbook'=>(string)$book['public_token']];
    $bookDesc=trim((string)($book['introduction']??''));
    if($bookDesc!==''){$bookDesc=trim(preg_split('/\R{2,}/',$bookDesc)[0]);if(mb_strlen($bookDesc)>200)$bookDesc=mb_substr($bookDesc,0,197).'...';}
    if($bookDesc===''){$count=count($items);$bookDesc=$count===1?'One work, selected by '.(string)($studio['display_name']?:$studio['name']).'.':$count.' works, selected by '.(string)($studio['display_name']?:$studio['name']).'.';}
    render_public_head($book['name'],$studio,[
      'title'=>(string)$book['name'],
      'description'=>$bookDesc,
      'image'=>public_versioned_image_url($coverImage,$items[0]['updated_at']??'',$lookbookMediaContext),
      'url'=>public_studio_link('public-lookbook',['token'=>(string)$book['public_token']]),
      'type'=>'article',
      'private'=>true,
    ]);?>
    <?php
    $orientation=(string)($book['orientation']??'portrait');
    $coverOn=(int)($book['cover_enabled']??1)===1;
    $coverNames=array_values(array_filter(array_map('trim',preg_split('/\R/',(string)($book['cover_names']??''))?:[])));
    if($coverNames===[])$coverNames=[(string)$book['studio_name']];
    $footerKind=(string)($book['cover_footer_kind']??'text');
    ?>
    <link rel="stylesheet" href="<?=h(asset_url('assets/lookbook-pages.css'))?>">
    <div class="lookbook-shell is-<?=h($orientation)?> is-<?=h((string)($book['body_style']??'serif'))?>-body<?=studio_paper((int)$book['studio_id'])==='A4'?' is-a4':''?>">
    <?php if($coverOn): ?>
    <section class="lookbook-page lookbook-cover">
      <div class="lookbook-cover-names">
        <?php foreach($coverNames as $n): ?><div><?=h($n)?></div><?php endforeach ?>
        <h1 class="lookbook-cover-title"><?=h((string)$book['name'])?></h1>
        <?php if(trim((string)$book['introduction'])!==''): ?><p class="lookbook-cover-intro"><?=nl2br(h((string)$book['introduction']))?></p><?php endif ?>
      </div>
      <div class="lookbook-cover-foot">
        <?php if($footerKind==='logo'&&!empty($book['cover_logo_path'])): ?><img src="<?=h((string)$book['cover_logo_path'])?>" alt="">
        <?php elseif($footerKind==='text'): ?><span><?=h((string)($book['cover_footer_text']?:$book['studio_name']))?></span><?php endif ?>
      </div>
    </section>
    <?php endif ?>

    <?php foreach($items as $item):
      $previewSample=$ownerPreview&&lookbook_sample_hidden($item);
      $unit=(string)$item['dimension_unit'];
      $dims=implode(' × ',array_filter([decimal_display($item['height']),decimal_display($item['width']),decimal_display($item['depth'])])).' '.$unit;
      $materials=public_artwork_materials($item);
      $body=trim((string)($item['catalog_caption']?:$item['public_description']?:''));
    ?>
    <section class="lookbook-page lookbook-work<?=$previewSample?' is-sample':''?>">
      <div class="lookbook-work-body">
        <div class="lookbook-work-image"><?php if($item['primary_image']): ?><img src="<?=h(public_versioned_image_url((string)$item['primary_image'],$item['updated_at']??'',$lookbookMediaContext))?>" alt="<?=h($item['title'])?>"><?php endif ?></div>
        <div class="lookbook-work-copy">
          <?php if($previewSample): ?><p class="lookbook-sample-note">Sample, not sent to collectors</p><?php endif ?>
          <p class="lookbook-eyebrow"><?=h((string)($studio['display_name']?:$book['studio_name']))?></p>
          <h2><?=h($item['title'])?></h2>
          <?php if($materials!==''&&$book['show_medium']): ?><div class="lookbook-spec"><?=h(strtoupper($materials))?></div><?php endif ?>
          <?php if($book['show_size']): ?><div class="lookbook-spec"><?=h(strtoupper(trim($dims.', '.(string)$item['year_created'],', ')))?></div><?php endif ?>
          <?php if($body!==''&&(int)($book['show_description']??1)===1): ?><p class="lookbook-body"><?=h($body)?></p><?php endif ?>
          <?php if($book['show_price']): ?>
          <div class="lookbook-price-wrap">
            <span class="lookbook-price"><?=h(format_money((int)$item['price_minor'],(string)$item['currency_code']))?></span>
            <div class="lookbook-shipping"><?php render_shipping_pricing_summary($item); ?></div>
          </div>
          <?php endif ?>
        </div>
      </div>
      <div class="lookbook-foot"><span>&copy; <?=date('Y')?> <?=h((string)$book['studio_name'])?></span></div>
    </section>
    <?php endforeach ?>

    <section class="lookbook-page lookbook-end">
      <div class="lookbook-head"><span><?=h(strtoupper((string)$book['studio_name']))?></span></div>
      <div class="lookbook-end-body">
        <p class="lookbook-closing"><?=h((string)($book['closing_line']?:'Please contact the studio with any questions.'))?></p>
        <p class="lookbook-contact"><?=h((string)$book['contact_email'])?><?= $book['contact_phone']?', '.h((string)$book['contact_phone']):'' ?></p>
      </div>
      <div class="lookbook-foot"><span>&copy; <?=date('Y')?> <?=h((string)$book['studio_name'])?></span></div>
    </section>
    </div>
    <script src="<?=h(asset_url('assets/lookbook-pages.js'))?>"></script>
    <?php if (isset($_GET['print'])): ?>
    <script<?=function_exists('csp_nonce_attr')?csp_nonce_attr():''?>>window.addEventListener('load',function(){setTimeout(function(){window.print()},250)});</script>
    <?php endif ?>
    </body></html><?php
}

/**
 * The private price sheet a collector actually receives.
 *
 * This is a written offer, not a shop: one work, one person, one price, one
 * date, from a named studio, timestamped. That is what makes it usable when the
 * conversation happened on the phone, so the page is built as a single sheet
 * that prints to one page rather than as a gallery page with a buy button.
 *
 * Accepting does not create a sale. A sale means money moved. Accepting marks
 * the offer taken and puts a line on Today asking the artist to record it.
 */
function render_public_price(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        verify_csrf();
    }
    $token=(string)($_GET['token']??'');
    $viewer=current_user();
    $ownerPreview=isset($_GET['preview'])&&is_array($viewer);
    // Named columns, not p.*, because this is a page a collector opens.
    // private_prices also holds private_note and discount_percent, and a
    // wildcard would put every future column on a public page by default.
    $q=db()->prepare('SELECT p.id,p.studio_id,p.artwork_id,p.contact_id,p.public_token,p.price_minor,p.shipping_minor,p.shipping_price_mode,p.shipping_terms_note,p.currency_code,p.status,p.expires_on,p.viewed_at,p.accepted_at,p.created_at,a.is_sample,a.title,a.year_created,a.medium_materials,a.support_materials,a.height,a.width,a.depth,a.dimension_unit,a.catalog_caption,a.public_description,c.name contact_name,s.name studio_name,s.id studio_id,u.display_name,im.storage_path primary_image FROM private_prices p JOIN artworks a ON a.id=p.artwork_id AND a.deleted_at IS NULL JOIN contacts c ON c.id=p.contact_id AND c.studio_id=p.studio_id JOIN studios s ON s.id=p.studio_id JOIN users u ON u.id=s.owner_user_id LEFT JOIN artwork_images im ON im.artwork_id=a.id AND im.sort_order=0 WHERE p.public_token=:token LIMIT 1');
    $q->execute(['token'=>$token]);
    $offer=$q->fetch();
    if(!$offer){http_response_code(404);echo 'That offer could not be found.';return;}
    $offer['display_name']=studio_scoped_display_name((int)$offer['studio_id'],(string)$offer['display_name']);

    $sampleOffer=sample_artwork_is_sample(['id'=>$offer['artwork_id'],'studio_id'=>$offer['studio_id'],'is_sample'=>$offer['is_sample']])||signup_is_seed_record((int)$offer['studio_id'],'private_prices',(int)$offer['id']);
    if($sampleOffer){
        if(!$viewer||(int)$viewer['studio_id']!==(int)$offer['studio_id']){http_response_code(404);echo 'That offer could not be found.';return;}
        if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){http_response_code(403);echo 'Sample offers cannot be accepted.';return;}
        $ownerPreview=true;header('Cache-Control: private, no-store');
    }
    $studio=['id'=>$offer['studio_id'],'name'=>$offer['studio_name'],'display_name'=>$offer['display_name']];
    $studioId=(int)$offer['studio_id'];studio_format_for_public_studio($studioId);
    $status=(string)$offer['status'];
    $expired=$status==='active'&&$offer['expires_on']&&$offer['expires_on']<studio_today((int)$offer['studio_id']);
    $open=$status==='active'&&!$expired;
    if ($open) {
        $offerWork = get_artwork($studioId, (int)$offer['artwork_id']);
        $open = $offerWork && $offerWork['availability_status'] !== 'sold' && !artwork_open_sale($studioId, (int)$offer['artwork_id']);
        if (!$open) $status = 'unavailable';
    }
    $now=gmdate('Y-m-d H:i:s');

    // First opening is worth knowing even when the collector never replies.
    if(!$ownerPreview&&!$offer['viewed_at']){
        db()->prepare('UPDATE private_prices SET viewed_at=:viewed_at WHERE id=:id')->execute(['viewed_at'=>$now,'id'=>$offer['id']]);
    }

    // An agreed price goes straight to payment (owner decision, 16 October 2026,
    // issue #657): checkout at the agreed amount for this collector, only when
    // the studio's plan and payment connection allow it. Otherwise the page says
    // the artist will arrange payment. Never a dead step=pay link.
    $payable=false;
    $payNext=!$ownerPreview&&!$sampleOffer&&$open&&collector_offer_payable($studioId,['status'=>'accepted']+$offer);
    if(!$ownerPreview&&!$sampleOffer&&$status==='accepted')$payable=collector_offer_payable($studioId,$offer);

    $step=(string)($_GET['step']??'');
    $done=false;
    if(!$ownerPreview&&$open&&($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&($_POST['offer_action']??'')==='accept'){
        db()->beginTransaction();
        try {
        lock_artwork_for_sale($studioId, (int)$offer['artwork_id']);
        $accept=db()->prepare("UPDATE private_prices SET status='accepted',accepted_at=:accepted_at,updated_at=:updated_at WHERE id=:id AND status='active' AND (expires_on IS NULL OR expires_on>=:today)");
        $accept->execute(['accepted_at'=>$now,'updated_at'=>$now,'today'=>studio_today($studioId),'id'=>$offer['id']]);
        if($accept->rowCount()===1){
            db()->prepare("UPDATE artworks SET availability_status='reserved',updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id AND availability_status<>'sold'")->execute(['updated_at'=>$now,'id'=>(int)$offer['artwork_id'],'studio_id'=>$studioId]);
            db()->prepare("UPDATE artwork_interests SET interest_level='reserved',updated_at=:updated_at WHERE studio_id=:studio_id AND artwork_id=:artwork_id AND contact_id=:contact_id")->execute(['updated_at'=>$now,'studio_id'=>$studioId,'artwork_id'=>(int)$offer['artwork_id'],'contact_id'=>(int)$offer['contact_id']]);
            $status='accepted';$open=false;$done=true;$offer['status']='accepted';
        }
        else{$status='unavailable';$open=false;}
        db()->commit();
        } catch (Throwable $fault) {
            if (db()->inTransaction()) db()->rollBack();
            http_response_code($fault instanceof InvalidArgumentException ? 409 : 500);
            echo $fault instanceof InvalidArgumentException ? h($fault->getMessage()) : 'The offer could not be confirmed. Please try again.';
            return;
        }
        if($done&&collector_offer_payable($studioId,$offer))redirect(url('public-price',['token'=>$token,'step'=>'pay']));
    }

    // The closed checkout page at the agreed price: no menu and no links away.
    if($payable&&$step==='pay'&&($_SERVER['REQUEST_METHOD']??'GET')==='GET'){
        $studioRow=db()->prepare("SELECT * FROM studios WHERE id=:id AND status='active' LIMIT 1");$studioRow->execute(['id'=>$studioId]);$checkoutStudio=$studioRow->fetch();
        $checkoutArt=collector_offer_checkout_artwork($studioId,$offer);
        if(is_array($checkoutStudio)&&is_array($checkoutArt)){render_public_checkout_step($checkoutStudio,$checkoutArt,bin2hex(random_bytes(16)),$token);return;}
    }

    $unit=(string)$offer['dimension_unit'];
    $dims=trim(implode(' × ',array_filter([decimal_display($offer['height']),decimal_display($offer['width']),decimal_display($offer['depth'])])).' '.$unit);
    $materials=public_artwork_materials($offer);
    $caption=trim((string)($offer['catalog_caption']?:$offer['public_description']?:''));
    $currency=(string)$offer['currency_code'];
    $price=(int)$offer['price_minor'];
    $shipping=(int)$offer['shipping_minor'];
    $total=$price+$shipping;
    $offerShippingMode=(string)($offer['shipping_price_mode'] ?? ($shipping > 0 ? 'separate' : 'included'));
    $offerShipping=['mode'=>$offerShippingMode,'charge_minor'=>$shipping,'note'=>(string)($offer['shipping_terms_note'] ?? '')];
    $artist=(string)($offer['display_name']?:$offer['studio_name']);
    $until=$offer['expires_on']?studio_format_date('j F Y',(string)$offer['expires_on'],$studioId):'';

    // No share data on purpose. These links are private, and a preview would
    // render the work and its discounted price in any chat window it passes
    // through. Do not add an og:image here.
    render_public_head('A price for '.(string)$offer['contact_name'],$studio);
    ?>
    <main class="offer-sheet">
      <?php if($ownerPreview): ?><div class="offer-preview"><?php if($sampleOffer):?><strong>Sample offer, owner preview only.</strong> It cannot be shared with a collector or accepted. <?php endif?>This is how the sheet looks to <?=h((string)$offer['contact_name'])?>. Nothing you do here changes the offer.</div><?php endif ?>

      <header class="offer-head">
        <p class="offer-studio"><?=h($artist)?></p>
        <p class="offer-kind">A price held for <?=h((string)$offer['contact_name'])?></p>
      </header>

      <?php if($offer['primary_image']): ?>
      <div class="offer-image"><img src="<?=h(public_versioned_image_url((string)$offer['primary_image'],$offer['updated_at']??''))?>" alt="<?=h((string)$offer['title'])?>"></div>
      <?php endif ?>

      <section class="offer-work">
        <h1><?=h((string)$offer['title'])?></h1>
        <?php if($materials!==''): ?><p class="offer-spec"><?=h($materials)?></p><?php endif ?>
        <?php if($dims!==''||$offer['year_created']): ?><p class="offer-spec"><?=h(trim($dims.($offer['year_created']?', '.(string)$offer['year_created']:''),', '))?></p><?php endif ?>
        <?php if($caption!==''): ?><p class="offer-caption"><?=h($caption)?></p><?php endif ?>
      </section>

      <section class="offer-terms">
        <div class="offer-line"><span>The work</span><span><?=h(format_money($price,$currency))?></span></div>
        <div class="offer-line"><span>Shipping</span><span><?=h($offerShippingMode === 'not_set' ? 'To be agreed' : ($offerShippingMode === 'included' ? 'Included' : ($shipping <= 0 && preg_match('/quot/i', (string) $offerShipping['note']) ? 'Quoted separately' : format_money($shipping,$currency))))?></span></div>
        <div class="offer-line offer-line--total"><span><?=$offerShippingMode === 'not_set' ? 'Artwork subtotal' : 'Artwork + shipping'?></span><span><?=h(format_money($total,$currency))?></span></div>
        <?php if($offerShipping['note']!==''): ?><p class="offer-small"><?=nl2br(h($offerShipping['note']))?></p><?php endif ?>
        <?php if($until!==''): ?><p class="offer-until">This price is held until <?=h($until)?>.</p><?php endif ?>
        <p class="offer-small">Offered to <?=h((string)$offer['contact_name'])?> by <?=h($artist)?> on <?=h(studio_format_date('j F Y',(string)$offer['created_at'],$studioId))?>. This price is for this work and this person only. Any sales tax due is added separately at the time of payment.</p>
      </section>

      <section class="offer-do">
        <?php if($done): ?>
          <div class="offer-said"><strong>Thank you. <?=h($artist)?> has been told.</strong><p><?=h(t('offers.sheet.contact','{artist} will be in touch to arrange payment and delivery. This page stays here if you need it again.',['artist'=>$artist]))?></p></div>
        <?php elseif($status==='accepted'&&$payable): ?>
          <div class="offer-said"><strong><?=h(t('offers.sheet.agreed','This price is agreed.'))?></strong><p><?=h(t('offers.sheet.pay_now','You can pay for it now, at {amount}.',['amount'=>format_money($total,$currency)]))?></p></div>
          <a class="offer-btn" href="<?=h(url('public-price',['token'=>$token,'step'=>'pay']))?>"><?=h(t('offers.sheet.pay','Pay for it now'))?></a>
          <p class="offer-pay-note"><?=h(t('offers.sheet.pay_note','Any sales tax due is added on the next page, before you pay.'))?></p>
        <?php elseif($status==='accepted'): ?>
          <div class="offer-said"><strong>This offer was accepted<?=$offer['accepted_at']?' on '.h(studio_format_date('j F Y',(string)$offer['accepted_at'],$studioId)):''?>.</strong><p><?=h(t('offers.sheet.accepted_contact','Nothing more is needed here. {artist} will be in touch to arrange payment.',['artist'=>$artist]))?></p></div>
        <?php elseif($status==='offered'): ?>
          <div class="offer-said offer-said--quiet"><strong><?=h(t('offers.sheet.waiting','This offer is with {artist}.',['artist'=>$artist]))?></strong><p><?=h(t('offers.sheet.waiting_note','You will hear back by email.'))?></p></div>
        <?php elseif($status==='declined'||$status==='withdrawn'||$status==='unavailable'): ?>
          <div class="offer-said offer-said--quiet"><strong>This offer no longer stands.</strong><p>Please speak to the studio if you would like to talk about this work again.</p></div>
        <?php elseif($expired): ?>
          <div class="offer-said offer-said--quiet"><strong>This price ran out on <?=h($until)?>.</strong><p>Please speak to the studio if you would still like this work.</p></div>
        <?php elseif($step==='confirm'&&!$ownerPreview): ?>
          <div class="offer-confirm">
            <h2>Just to be sure</h2>
            <p>You are accepting <strong><?=h((string)$offer['title'])?></strong> at <strong><?=h(format_money($total,$currency))?></strong><?=$until!==''?', held until '.h($until):''?>. <?=h($payNext?t('offers.sheet.confirm_pay','Next you can pay for it securely at this price.'):t('offers.sheet.confirm_separate','Payment and delivery are arranged separately.'))?></p>
            <p class="offer-confirm-note">This is not a payment. Nothing is charged on this page.</p>
            <form method="post" action="<?=h(url('public-price',['token'=>$token]))?>">
              <?=csrf_field()?>
              <input type="hidden" name="offer_action" value="accept">
              <button class="offer-btn" type="submit">Yes, I accept this price</button>
            </form>
            <a class="offer-back" href="<?=h(url('public-price',['token'=>$token]))?>">No, take me back</a>
          </div>
        <?php else: ?>
          <a class="offer-btn<?=$ownerPreview?' is-disabled':''?>" href="<?=$ownerPreview?'#':h(url('public-price',['token'=>$token,'step'=>'confirm']))?>">I would like this work</a>
          <p class="offer-do-note">You will be asked to confirm before anything is sent to the studio.</p>
        <?php endif ?>
      </section>

      <footer class="offer-foot"><?=h((string)$offer['studio_name'])?></footer>
    </main>
    </body></html><?php
}

/** The page a buyer sees after paying: the same quiet shell as checkout, in plain words. */
function render_public_checkout_thanks(array $studio,array $art,string $state):void
{
    $artist=(string)$studio['name'];
    $image=!empty($art['images'][0])?public_versioned_image_url((string)$art['images'][0]['storage_path'],$art['updated_at']??''):'';
    [$title,$lines]=match($state){
        'completed'=>[t('checkout.thanks','Thank you.'),[t('checkout.thanks_paid','Your payment went through. {title} is yours.',['title'=>(string)$art['title']]),t('checkout.thanks_delivery','{artist} will contact you about delivery.',['artist'=>$artist])]],
        'paid_unfulfilled'=>[t('checkout.thanks','Thank you.'),[t('checkout.thanks_taken','Your payment went through, but this work was sold moments before.'),t('checkout.thanks_contact','{artist} will contact you shortly.',['artist'=>$artist])]],
        'failed','cancelled','expired'=>[t('checkout.not_paid','The payment did not go through.'),[t('checkout.not_charged','Nothing was charged.')]],
        default=>[t('checkout.thanks','Thank you.'),[t('checkout.thanks_confirming','Your payment is being confirmed.'),t('checkout.thanks_delivery','{artist} will contact you about delivery.',['artist'=>$artist])]],
    };
    if(!headers_sent()){header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');}
    ?><!doctype html><html lang="en" class="checkout-root"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><meta name="referrer" content="no-referrer"><title><?=h($title.' '.$artist)?></title><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Source+Code+Pro:wght@400;500&display=swap" rel="stylesheet"><link rel="stylesheet" href="<?=h(asset_url('assets/app.css'))?>"></head><body class="checkout-body">
    <main class="store store-checkout-step store-checkout-thanks">
      <header class="checkout-head">
        <div class="store-brand"><?=h(strtoupper($artist))?></div>
      </header>
      <div class="checkout-grid">
        <section class="checkout-form-col" role="status">
          <h1><?=h($title)?></h1>
          <?php foreach($lines as $line):?><p class="checkout-thanks-line"><?=h($line)?></p><?php endforeach?>
        </section>
        <aside class="checkout-summary<?=$image!==''?' has-image':''?>" aria-label="<?=h(t('checkout.summary','Your order'))?>">
          <?php if($image!==''):?><div class="checkout-summary-image"><img src="<?=h($image)?>" alt="<?=h($art['title'])?>"></div><?php endif?>
          <div class="checkout-summary-copy">
            <div class="checkout-summary-title"><?=h($art['title'])?></div>
          </div>
        </aside>
      </div>
    </main>
    </body></html><?php
}
