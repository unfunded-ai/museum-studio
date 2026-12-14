<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
define('STUDIO_OPS',true);
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
function h(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function url(string $page,array $params=[]):string{return './?'.http_build_query(['page'=>$page]+$params);}
function asset_url(string $path):string{return './'.$path;}
function absolute_url(string $path):string{return 'https://artist.example/'.ltrim($path,'./');}
function csrf_token():string{return 'test-session-token';}
function csrf_field():string{return '<input name="csrf_token" value="test-session-token" type="hidden">';}
$_SESSION=[];$_POST=[];
function public_artworks(int $id):array{return [];}
function public_versioned_image_url(string $path,mixed $at=''):string{return $path;}
function public_artwork_link(array $art,array $extra=[]):string{return url('public-artwork',['studio'=>'artist-one','id'=>$art['id']]+$extra);}
function studio_setting(int $id,string $key,mixed $default=''):mixed{return $GLOBALS['test_settings'][$id][$key]??$default;}
function render_public_gallery_body(array $studio,array $extra=[]):void{echo '<main class="gallery-shell"></main>';}
require __DIR__.'/../public/app/microsite_data.php';
require __DIR__.'/../public/app/microsite_public.php';
$GLOBALS['test_settings'][1]=['profile_photo_path'=>'uploads/1/profile/portrait.jpg'];
$root=dirname(__DIR__);
$css=(string)file_get_contents($root.'/public/assets/microsite-fine-type.css');
$js=(string)file_get_contents($root.'/public/assets/microsite-public.js');

$fine=microsite_design_presets()['rowan']['settings'];
$settings=array_replace(microsite_settings_defaults([]),$fine,['public_email'=>'alex@example.com','public_email_visible'=>true,'social_links'=>['instagram'=>'https://instagram.com/alexrowan']]);
$about=[
  ['type'=>'ImageWithText','props'=>['id'=>'a1','hidden'=>false,'media'=>['kind'=>'portrait'],'alt'=>'Portrait','heading'=>'Biography','body'=>'First words.','secondary_heading'=>'','secondary_body'=>"Oslo · Since 2011",'text_align'=>'left']],
  ['type'=>'ImageWithText','props'=>['id'=>'a2','hidden'=>false,'media'=>['kind'=>'portrait'],'alt'=>'Studio','heading'=>'Material and method','body'=>'Method words.','secondary_heading'=>'Exhibitions and collections','secondary_body'=>'Collections words.','text_align'=>'left']],
];
$exhibitions=[
  ['type'=>'Text','props'=>['id'=>'e1','hidden'=>false,'heading'=>'Solo exhibitions','body'=>"- 2026 · Open Ground — Harbor Gallery, Oslo.\n- 2024 · Low Tide — Pier Room, Lisbon.\n\nA note about the solo shows."]],
  ['type'=>'Text','props'=>['id'=>'e2','hidden'=>false,'heading'=>'Group exhibitions','body'=>"- 2025 · Second Light — North Hall, Berlin."]],
];
$contact=[['type'=>'Text','props'=>['id'=>'c1','hidden'=>false,'heading'=>'Studio location','body'=>'Oslo, Norway']]];
$nav=[['page'=>'work','label'=>'Work','visible'=>true],['page'=>'about','label'=>'About','visible'=>true],['page'=>'exhibitions','label'=>'Exhibitions','visible'=>true],['page'=>'contact','label'=>'Contact','visible'=>true]];
function fine_site(array $settings,array $nav,array $about,array $exhibitions,array $contact):array{
  $pages=['home'=>['root'=>['props'=>[]],'content'=>[]],'about'=>['root'=>['props'=>[]],'content'=>$about],'exhibitions'=>['root'=>['props'=>[]],'content'=>$exhibitions],'contact'=>['root'=>['props'=>[]],'content'=>$contact]];
  $content=['schema_version'=>1,'settings'=>$settings,'navigation'=>$nav,'pages'=>$pages];
  return ['studio_id'=>1,'slug'=>'artist-one','revision'=>1,'is_online'=>true,'draft'=>$content,'published'=>$content];
}
$studio=['id'=>1,'name'=>'Alex Rowan','slug'=>'artist-one','status'=>'active','account_kind'=>'artist','display_name'=>'Alex Rowan'];
function fine_page(array $site,array $studio,string $page):string{ob_start();microsite_render_public($site,$studio,$page,false);return (string)ob_get_clean();}
$site=fine_site($settings,$nav,$about,$exhibitions,$contact);

// The design, its stylesheet and its name font.
$home=fine_page($site,$studio,'home');
check(str_contains($home,'artist-style-rowan')&&str_contains($home,'artist-columns-1'),'Spatial Restraint page carries its design and one-column classes');
check(str_contains($home,'assets/microsite-fine-type.css')&&str_contains($home,'family=Jost'),'Spatial Restraint loads its stylesheet and the Jost name font');
check(str_contains($home,'--artist-name-font:Jost'),'the artist name font is set from the saved choice');
check(str_contains($home,'M2 9h20M2 15h20')&&!str_contains($home,'M3 6h18M3 12h18M3 18h18'),'Spatial Restraint uses two thin lines for the menu button');
$classicSettings=array_replace($settings,microsite_design_presets()['classic']['settings'],['show_footer'=>true]);
$classic=fine_page(fine_site($classicSettings,$nav,$about,$exhibitions,$contact),$studio,'home');
check(!str_contains($classic,'microsite-fine-type.css')&&str_contains($classic,'M3 6h18M3 12h18M3 18h18'),'the other designs do not load Spatial Restraint or change their menu button');
check(str_contains($classic,'<footer class="artist-footer">'),'the other designs keep their footer');

// Footer: the whole footer can be turned off, 
check(!str_contains($home,'<footer'),'Spatial Restraint with the footer off prints no footer on a paid plan');
$on=$site;$on['published']['settings']['show_footer']=true;$on['draft']=$on['published'];
$onHome=fine_page($on,$studio,'home');
check(str_contains($onHome,'<footer class="artist-footer">')&&str_contains($onHome,'©'),'turning the footer on prints it');
check(!str_contains($onHome,'artist-socials'),'Spatial Restraint never repeats social links in the footer');

// Exhibitions: one record, newest first, nothing the artist wrote is lost.
$ex=fine_page($site,$studio,'exhibitions');
check(str_contains($ex,'artist-exhibition-record')&&!str_contains($ex,'Solo exhibitions')&&!str_contains($ex,'Group exhibitions'),'Solo and Group lists become one record');
check(strpos($ex,'Open Ground')<strpos($ex,'Second Light')&&strpos($ex,'Second Light')<strpos($ex,'Low Tide'),'the record is ordered newest first');
check(str_contains($ex,'2026 · SOLO')&&str_contains($ex,'2025 · GROUP')&&str_contains($ex,'Harbor Gallery<br>Oslo'),'each entry shows year, kind, venue and city');
check(str_contains($ex,'A note about the solo shows.'),'the artist’s own notes under the lists are kept');
check(!str_contains(fine_page(fine_site($classicSettings,$nav,$about,$exhibitions,$contact),$studio,'exhibitions'),'artist-exhibition-record'),'other designs keep their exhibition lists');

// About: a short second line is the picture caption, a longer second part is its own section.
$ab=fine_page($site,$studio,'about');
check(str_contains($ab,'<figcaption>Oslo<br>Since 2011</figcaption>'),'a short second line becomes the caption under the picture');
check(str_contains($ab,'artist-text-secondary')&&str_contains($ab,'Exhibitions and collections')&&str_contains($ab,'Collections words.'),'a longer second part becomes its own section');

// Contact: a plain email link, social links as quiet type, no hover.
$co=fine_page($site,$studio,'contact');
check(!str_contains($co,'>Email Alex Rowan</a>')&&!str_contains($co,'mailto:')&&!str_contains($co,'artist-contact-inquiry'),'Contact adds no email link of its own, even when an email is stored in the settings');
check(str_contains($co,'artist-contact-socials')&&str_contains($co,'>Instagram</a>'),'social links are printed on the Contact page');
check(strpos($co,'artist-contact-socials')<strpos($co,'</main>'),'social links sit inside the page, not in a footer');

// The stylesheet.
check(str_contains($css,'rgba(255,255,255,.42)')&&str_contains($css,'blur(8px)'),'the menu is a softly veiled centered layer');
check(preg_match('/artist-page-contact[^{]*artist-link:hover\{[^}]*opacity:1;text-decoration:none/',$css)===1,'the Contact email link has no hover effect');
check(preg_match('/\.gallery-grid[^{]*\{display:flex;flex-direction:column/',$css)===1,'Work shows a single column');
check(substr_count($css,'!important')<=1,'the stylesheet does not fight other rules with !important');
check(str_contains($js,"artist-style-rowan")&&str_contains($js,'everywhere'),'the menu opens the same way on every screen size for Spatial Restraint');

// Pages follow the approved references: words only on Exhibitions, Press and Contact, one small bio portrait.
check(($fine['content_width']??'')==='extra'&&($fine['link_tone']??'')==='#171716','Spatial Restraint starts on Extra wide with a real link color');
check(preg_match('/\.artist-inner\{max-width:var\(--gallery-max-width,1760px\)/',$css)===1,'the page width follows the Website width choice');
check(preg_match('/artist-page-exhibitions :is\([^)]*artist-image[^)]*artist-section[^)]*\)\{display:none\}/',$css)===1,'Exhibitions shows no pictures');
check(preg_match('/artist-page-contact :is\([^)]*artist-media[^)]*\)\{display:none\}/',$css)===1,'Contact shows no pictures');
check(str_contains($css,'artist-page-about main>.artist-hero~.artist-hero figure{display:none}'),'only the first bio picture is shown');
check(preg_match('/--fine-portrait:clamp\(\d+px,[\d.]+vw,(\d+)px\)/',$css,$portrait)===1&&(int)$portrait[1]<=300,'the bio portrait stays small');
check(preg_match('/\.gallery-filters\{display:none\}/',$css)===1,'Work shows no filter row');
$introEx=array_merge([['type'=>'Text','props'=>['id'=>'e0','hidden'=>false,'heading'=>'Years of showing','body'=>'An introduction in the artist’s own words.']]],$exhibitions);
$ex2=fine_page(fine_site($settings,$nav,$about,$introEx,$contact),$studio,'exhibitions');
check(strpos($ex2,'Open Ground')<strpos($ex2,'An introduction in the artist')&&str_contains($ex2,'A note about the solo shows.'),'the exhibition record comes first, then the artist’s own words and notes');
$adminJs=(string)file_get_contents($root.'/public/assets/microsite-admin.js');
check(str_contains($adminJs,"typeof value==='boolean'")&&str_contains($adminJs,'data.delete(key)'),'previewing a design sends on/off switches the way the form does');
$rowanPreset=microsite_design_presets()['rowan']['settings'];
check($rowanPreset['heading_font']==='Newsreader','Spatial Restraint sets its titles in Newsreader, the serif of the approved screenshots');
$fineCss=(string)file_get_contents($root.'/public/assets/microsite-fine-type.css');
check(str_contains($fineCss,'--fine-pad:clamp(22px,7.2vw,132px)')&&str_contains($fineCss,'--fine-top:clamp(30px,7.7vw,150px)'),'header margins follow the measured Home screenshot');
check(str_contains($fineCss,'max-width:min(61vw,100%);max-height:max(240px,min(41.8vw,69vh))'),'Work pieces sit at the approved, slightly smaller share of the screen');
check(str_contains($fineCss,'width:min(100%,37.2vw)'),'the About portrait keeps the measured small size');
check(str_contains($fineCss,'--fine-home-room:min(49.1vh,'),'the Home painting keeps the measured height and stays centered');
$mailLink=fine_page(fine_site(array_replace($settings,['public_email'=>'alex@example.com','public_email_visible'=>true,'contact_form_enabled'=>false]),$nav,$about,$exhibitions,$contact),$studio,'contact');
check(!str_contains($mailLink,'mailto:')&&!str_contains($mailLink,'alex@example.com')&&!str_contains($mailLink,'artist-contact-form'),'with the form off, Contact shows no form and adds no email of its own');
check(!preg_match('/artist-contact-inquiry[^{]*:hover[^}]*(color|opacity|underline)/',$fineCss)&&str_contains($fineCss,'.artist-link:hover{opacity:1;text-decoration:none}'),'the Email link has no hover effect');
$adminSrc=(string)file_get_contents($root.'/public/app/microsite_admin.php');
check(str_contains($adminSrc,"if(\$design==='rowan')\$draft['settings']['contact_form_enabled']=false;"),'choosing Spatial Restraint starts with the contact form off');
$galleryTemplate=(string)file_get_contents($root.'/public/app/public_gallery.php');
check(str_contains($galleryTemplate,"['design_style']??'')==='rowan')\$others=[];"),'Spatial Restraint artwork pages show no suggested paintings underneath');
check(str_contains($fineCss,'.store-about{margin-top:clamp(56px,7.8vw,150px)}')&&str_contains($fineCss,'main.store{padding-bottom:clamp(120px,17vw,300px)}'),'the written description on an artwork page sits a little closer beneath the details');
check(str_contains($fineCss,'html:has(body.artist-style-rowan){background:#fff}'),'the page behind Spatial Restraint is pure white');
check(str_contains($fineCss,'Phone only (owner decisions, 4 Oct)')&&str_contains($fineCss,'The desktop site is not touched'),'the phone changes are written for a phone only, so the desktop site is untouched');
check(str_contains($fineCss,'main{padding-left:var(--fine-indent);padding-right:var(--fine-indent)}')&&str_contains($fineCss,'.artist-page-press main{padding-right:0}'),'on a phone every page has the same margin left and right, except Exhibitions and Press');
check(str_contains($fineCss,'.artist-page-work .artist-page-heading{position:absolute;width:1px;height:1px'),'on a phone the Work page shows no header');
check(str_contains($fineCss,'.store-caption,.store-about-copy){text-align:left}'),'on a phone the artwork descriptions start at the left of a centered column');
check(str_contains($fineCss,'.artist-contact-inquiry,')&&str_contains($fineCss,'.artist-contact-socials{justify-content:center;margin-inline:calc(-1 * var(--fine-indent))}'),'on a phone the Contact header, email line and social links are centered');
check(str_contains($fineCss,'.artist-page-about .artist-hero img{width:100%;max-width:100%}'),'the About portrait takes the width of its column on a phone');
check(str_contains($fineCss,'.artist-page-exhibitions main,.artist.artist-style-rowan.artist-style-rowan.artist-style-rowan.artist-page-press main{padding-right:var(--fine-indent)}'),'on a phone Exhibitions and Press have the same margin on the right as on the left');
check(str_contains($fineCss,':is(.artist-exhibition-notes,.artist-press-kit) p{color:var(--fine-ink);font-size:var(--artist-responsive-body-size,var(--artist-body-size,15px))}'),'on a phone the notes under Exhibitions and the Press text match the paragraph above them in colour and size');
check(str_contains($fineCss,'Desktop only (owner decisions, 5 Oct)')&&str_contains($fineCss,'@media(min-width:701px){'),'the computer changes are written for a computer screen only');
check(str_contains($fineCss,'.artist-header{position:absolute;top:0;left:0;right:0;box-sizing:border-box;height:var(--fine-header-h);'),'on a computer the header is a band at the top of the page that scrolls away with the page');
check(str_contains($fineCss,'--fine-lead:var(--fine-header-h)'),'on a computer every page starts a short step under the header');
// ---- Computer only (5 Oct): these rules must sit inside the computer block and never in the phone part ----
$desktopCss=substr($fineCss,(int)strpos($fineCss,'Desktop only (owner decisions, 5 Oct)'));
$phoneCss=substr($fineCss,0,(int)strpos($fineCss,'Desktop only (owner decisions, 5 Oct)'));
check(str_contains($desktopCss,'--fine-line:calc(var(--artist-responsive-body-size,var(--artist-body-size,15px)) * 1.75)')&&!str_contains($phoneCss,'--fine-line'),'on a computer a line of text is the unit for the gaps between the parts of a page, and the phone never uses it');
check(str_contains($desktopCss,'.artist-page-about .artist-hero img{width:min(100%,18.6vw)}'),'on a computer the About portrait is half its former size and stays at the left');
check(str_contains($desktopCss,'--fine-rest-about:calc(var(--fine-line) * 4)'),'on a computer the About sections follow each other at four lines of text, not at a fixed number of pixels');
check(str_contains($desktopCss,':is(.artist-exhibition-notes,.artist-press-kit) p{color:var(--fine-ink)'),'on a computer the Exhibitions notes are as black as the paragraph above them');
check(str_contains($desktopCss,'--fine-press-gap:.75')&&str_contains($desktopCss,'.artist-press-coverage{margin-bottom:calc((var(--fine-rest) + .8vw) * var(--fine-press-gap))}'),'on a computer every gap on Press is a quarter smaller');
check(str_contains($desktopCss,'.artist-page-contact main{padding-top:calc(var(--fine-line) * 3);padding-bottom:var(--fine-line)}')&&str_contains($desktopCss,'.artist-page-contact .artist-copy-stack p{text-align:left}'),'on a computer Contact fits one screen and its paragraphs start at the left of their centered column');
check(str_contains($desktopCss,':is(.store-caption,.store-about-copy){text-align:left}'),'on a computer the artwork description and the longer text start at the left of their centered column');
check(str_contains($desktopCss,'html:has(body.artist-style-rowan){background:#fff}'),'on a computer a short page shows white below its ending, not the grey of the browser');
// ---- Computer only (5 Oct, later): every page starts at the same height as Contact ----
check(str_contains($desktopCss,'--fine-start:calc(var(--fine-line) * 3)')&&!str_contains($phoneCss,'--fine-start'),'on a computer every page starts three lines of text under the header, where Contact starts, and the phone never uses that distance');
check(str_contains($desktopCss,'artist-style-rowan .artist-inner{padding-top:var(--fine-header-h)}'),'on a computer the only room above the first words of a page is the header band');
check(str_contains($desktopCss,':is(.artist-page-press,.artist-page-contact) .artist-page-heading-hidden+main{padding-top:var(--fine-start)}')&&str_contains($desktopCss,':is(.artist-page-about,.artist-page-artwork) .artist-page-heading-hidden+main{padding-top:calc(var(--fine-start) + var(--fine-optical))}'),'on a computer Press, Contact, About and an artwork page begin on the same line');
check(str_contains($desktopCss,':is(.artist-page-work,.artist-page-exhibitions) .artist-page-heading,')&&str_contains($desktopCss,'.artist-page-heading:not(.artist-page-heading-hidden){margin-top:var(--fine-start)}'),'on a computer Work and Exhibitions begin on the same line, and so does a page whose headline is switched on');
// ---- Keeping the approved look when a shared website switch arrives (5 Oct, later) ----
check(str_contains($fineCss,'.artist.artist-style-rowan .artist-contact-socials a{display:inline;align-items:normal;min-height:auto}'),'the Contact links stay a quiet line of small capitals, not tall tap boxes, so the Contact page keeps its height');
check(str_contains($phoneCss,'artist-header-sticky .artist-header{position:relative;top:auto;background:transparent;box-shadow:none}')&&!str_contains($desktopCss,'artist-header-sticky .artist-header{position:relative'),'on a phone the header keeps scrolling away with the page, as approved, even when the switch that pins the header is on');
// ---- Slim header and Back to top on a computer (5 Oct, owner said go) ----
check(str_contains($desktopCss,'.artist-header-sticky .artist-header.is-scrolled{height:var(--fine-header-slim)}')&&str_contains($desktopCss,'--fine-header-slim:clamp(60px,4.4vw,84px)'),'on a computer a header held at the top slims down once the page has scrolled');
check(!str_contains($phoneCss,'is-scrolled')&&!str_contains($phoneCss,'--fine-header-slim'),'the phone never slims its header');
check(str_contains($desktopCss,'.artist-back-to-top{display:block;')&&str_contains($phoneCss,'.artist-back-to-top{display:none}')&&!str_contains($phoneCss,'.artist-back-to-top{display:block'),'on a computer the Back to top link is a quiet line of small capitals, and the approved phone never shows it');
check(str_contains($desktopCss,'.artist-back-to-top[hidden]{display:none}'),'a page that fits on one screen keeps its link hidden');
foreach(['about','work','exhibitions','press','artwork'] as $p)check(str_contains($desktopCss,'.artist-page-'.$p.':has(.artist-back-to-top)'),$p.' ends four lines of text above the link when the link is on');
preg_match_all('~([^{}]+)\{[^{}]*var\(--fine-end\)[^{}]*\}~',$desktopCss,$endRules);
check(count($endRules[1])>=4&&count(array_filter($endRules[1],static fn(string $selector):bool=>!str_contains($selector,':has(.artist-back-to-top)')))===0,'the shared page ending only applies while the Back to top link is on');
check(str_contains($js,"header.classList.toggle('is-scrolled'")&&str_contains($js,'const SHOW_AT = 2;'),'the page script marks a scrolled header and shows the link once a visitor is about two screens down');
check(str_contains($desktopCss,'--back-to-top-lift:calc(var(--fine-line) * 1.5)')&&!str_contains($desktopCss,'padding:0 0 calc(var(--fine-line) * 3);text-align:center'),'on a computer the link floats a line and a half above the bottom edge and no longer takes a block of room at the end of the page');
check(str_contains($desktopCss,'.artist-back-to-top a{padding:0 0 6px;border-bottom:1px solid var(--fine-ink);font:400 11px/1.6 var(--fine-label-font);letter-spacing:.28em;text-transform:uppercase'),'the floating link keeps its quiet line of small capitals with a fine underline');
