<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
define('STUDIO_OPS',true);
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
function rejects(callable $fn,string $label):void{try{$fn();}catch(InvalidArgumentException|RuntimeException $e){echo "PASS: $label\n";return;}throw new RuntimeException('FAIL: '.$label);}
function h(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function url(string $page,array $params=[]):string{return './?'.http_build_query(['page'=>$page]+$params);}
function asset_url(string $path):string{return './'.$path;}
function absolute_url(string $path):string{return 'https://artist.example/'.ltrim($path,'./');}
function csrf_token():string{return 'test-session-token';}
function csrf_field():string{return '<input name="csrf_token" value="test-session-token" type="hidden">';}
$_SESSION=[];$_POST=[];
function public_artworks(int $id):array{return $id===1?[['id'=>101,'studio_id'=>1,'title'=>'Real painting','primary_image'=>'uploads/artwork.jpg','slug'=>'real-painting','updated_at'=>'2026-09-08','public_description'=>'A short artwork story drawn from the artist’s own Work record.']]:[];}
function public_versioned_image_url(string $path,mixed $at=''):string{return $path;}
function public_artwork_link(array $art,array $extra=[]):string{return url('public-artwork',['studio'=>'artist-one','id'=>$art['id']]+$extra);}
function studio_setting(int $id,string $key,mixed $default=''):mixed{return $GLOBALS['test_settings'][$id][$key]??$default;}
function render_public_gallery_body(array $studio,array $extra=[]):void{echo '<div data-canonical-catalogue="'.(int)$studio['id'].'">Real catalogue</div>';}
$module=__DIR__.'/../public/app/microsite_public.php';if(is_file($module))require $module;
check(function_exists('microsite_render_public'),'public renderer exists');
check(function_exists('microsite_render_offline'),'offline website renderer exists');
// The coming-soon page keeps the studio identity.
$GLOBALS['test_settings'][1]['profile_photo_path']='uploads/2/profile/portrait.jpg';check(microsite_public_media(['kind'=>'portrait'],1)===null,'live portrait rejects foreign studio path');
$GLOBALS['test_settings'][1]['profile_photo_path']='uploads/1/profile/portrait.jpg';check(microsite_public_media(['kind'=>'portrait'],1)!==null,'live portrait permits own profile directory');
$settings=['template'=>'gallery','palette'=>'white','typography'=>'sans','header'=>'name','navigation_alignment'=>'right','search_title'=>'','search_description'=>'','social_image'=>null,'favicon'=>null,'public_email'=>'','public_email_visible'=>false];
$content=['schema_version'=>1,'settings'=>$settings,'navigation'=>[['page'=>'work','label'=>'Work','visible'=>true],['page'=>'about','label'=>'Bio','visible'=>true],['page'=>'exhibitions','label'=>'CV','visible'=>true],['page'=>'contact','label'=>'Say Hello','visible'=>true]],'pages'=>[]];
foreach(['home','about','exhibitions','contact'] as $p)$content['pages'][$p]=['root'=>['props'=>[]],'content'=>[['type'=>'Text','props'=>['id'=>$p.'-text','hidden'=>false,'heading'=>ucfirst($p),'body'=>'Published text']]]];
$site=['studio_id'=>1,'slug'=>'artist-one','revision'=>1,'is_online'=>true,'draft'=>$content,'published'=>$content];$studio=['id'=>1,'name'=>'Alex Rowan Studio','slug'=>'artist-one','status'=>'active','account_kind'=>'artist','email'=>'private@example.test','display_name'=>'Alex Rowan'];
check(str_contains((string)file_get_contents(dirname(__DIR__).'/public/app/microsite_public.php'),'data-museum-artist-site="1"'),'public artist pages carry the monitor content marker');
function output(array $site,array $studio,string $page,bool $preview=false):string{ob_start();microsite_render_public($site,$studio,$page,$preview);return ob_get_clean();}
$offline=$site;$offline['is_online']=false;ob_start();microsite_render_offline($offline,$studio);$offlineHtml=ob_get_clean();
check(str_contains($offlineHtml,'Alex Rowan')&&str_contains($offlineHtml,'A selection')&&str_contains($offlineHtml,'is coming')&&str_contains($offlineHtml,'soon.'),'offline page uses the approved artist-specific coming-soon message');
check(str_contains($offlineHtml,'Alex Rowan Studio')&&!str_contains($offlineHtml,'artist-one.example.com'),'offline page keeps the studio identity without the public address');
check(str_contains($offlineHtml,'noindex, follow, noarchive')&&!str_contains($offlineHtml,'nofollow'),'offline page stays out of search results while its link can be followed');
foreach(['Real painting','Published text','Bio</a>','Say Hello','private@example.test','artist-contact-form'] as $privateContent)check(!str_contains($offlineHtml,$privateContent),'offline page hides public-site content: '.$privateContent);
foreach(['home','work','about','exhibitions','contact'] as $page){$html=output($site,$studio,$page);check(str_contains($html,'Bio')&&str_contains($html,'Say Hello')&&str_contains($html,'CV'),'renamed navigation on '.$page);check(str_contains($html,'microsite-public.css'),'shared CSS on '.$page);check(!str_contains($html,'private@example.test'),'private owner email absent on '.$page);}
$headingSite=$site;
check(!str_contains(output($headingSite,$studio,'about'),'artist-page-heading-hidden'),'legacy websites keep visible page headings');
$headingSite['published']['settings']['show_page_headings']=false;
foreach(['work','about','exhibitions','contact'] as $page){
    $html=output($headingSite,$studio,$page);
    check(str_contains($html,'artist-page-heading artist-page-heading-hidden'),'one site-wide switch hides the visible heading on '.$page);
    check(str_contains($html,'class="artist-page-title"'),'hidden visual heading remains available to assistive technology on '.$page);
}
check(str_contains(output($headingSite,$studio,'home'),'artist-page-heading artist-page-heading-hidden'),'home uses the same no-heading flow as the switched-off pages');
microsite_set_public_context($headingSite,$studio,false,'');ob_start();microsite_public_head('Real painting','artwork');$artworkHead=ob_get_clean();
check(str_contains($artworkHead,'artist-page-heading artist-page-heading-hidden'),'site-wide switch also hides the individual artwork page heading');
$columnSite=$site;
$columnSite['published']['pages']['exhibitions']['content']=[['type'=>'Text','props'=>['id'=>'exhibitions-introduction','hidden'=>false,'heading'=>'Twenty years of showing the work','body'=>"First paragraph.\n\nSecond paragraph.",'text_layout'=>'columns']]];
$columnHtml=output($columnSite,$studio,'exhibitions');
check(str_contains($columnHtml,'artist-text-layout-columns'),'Text sections can render the shared two-column layout');
check(str_contains($columnHtml,'class="artist-text-flow"'),'Two-column text keeps its heading outside a shared paragraph flow');
$quoteSite=$site;
$quoteSite['published']['pages']['home']['content']=[['type'=>'Text','props'=>['id'=>'home-quote','hidden'=>false,'heading'=>'','body'=>'A studio sentence.','text_align'=>'center','text_style'=>'quote']]];
check(str_contains(output($quoteSite,$studio,'home'),'artist-text-style-quote'),'Text sections can render the shared Quote style');
$quoteSite['published']['pages']['about']['content']=[['type'=>'ImageWithText','props'=>['id'=>'about-note','hidden'=>false,'media'=>['kind'=>'artwork','id'=>101],'heading'=>'About','body'=>'Biography','secondary_heading'=>'','secondary_body'=>'My original studio note','secondary_style'=>'quote','secondary_align'=>'center','secondary_position'=>'lower','position'=>'left']]];
$quoteHtml=output($quoteSite,$studio,'about');
check(str_contains($quoteHtml,'has-lower-follow'),'Lower secondary copy keeps the text column available beside the image');
check(str_contains($quoteHtml,'artist-copy-follow artist-text-style-quote artist-copy-center artist-follow-position-lower'),'Image-and-text secondary copy can independently use Quote, Centre and Lower beside image');
foreach(['before','after','lower','bottom'] as $position){
    $quoteSite['published']['pages']['about']['content'][0]['props']['secondary_position']=$position;
    $html=output($quoteSite,$studio,'about');
    check(str_contains($html,'artist-follow-position-'.$position),'Public quote keeps the selected '.$position.' placement');
    check((strpos($html,'My original studio note')<strpos($html,'Biography'))===($position==='before'),'Quote reading order matches '.$position.' placement');
    check(substr_count($html,'My original studio note')===1,'Quote is rendered exactly once at '.$position);
}
check(str_contains(output($site,$studio,'work'),'data-canonical-catalogue="1"'),'Work delegates canonical catalogue');
$contactSite=$site;$contactSite['published']['pages']['contact']['content']=[['type'=>'ImageWithText','props'=>['id'=>'contact-photo','media'=>['kind'=>'artwork','id'=>101],'heading'=>'Contact heading','body'=>'Long introduction','position'=>'left']]];
$contactHtml=output($contactSite,$studio,'contact');
check(substr_count($contactHtml,'class="artist-contact-form"')===1&&str_contains($contactHtml,'artist-contact-media'),'contact form sits below the leading image exactly once');
check(str_contains($contactHtml,'<h2>Send a message</h2>'),'existing contact pages retain their original form heading');
$contactSite['published']['settings']['contact_form_heading']='Ask about a painting & more';
$contactSite['draft']['settings']['contact_form_heading']='Private draft heading';
$contactHtml=output($contactSite,$studio,'contact');
check(str_contains($contactHtml,'<h2>Ask about a painting &amp; more</h2>')&&!str_contains($contactHtml,'Private draft heading'),'published form uses the saved public heading and escapes it');
check(str_contains(output($contactSite,$studio,'contact',true),'<h2>Private draft heading</h2>'),'private preview uses the draft form heading');
check(strpos($contactHtml,'artist-contact-form')<strpos($contactHtml,'Long introduction'),'contact text follows the media and form column in markup');
$contactSite['published']['settings']['contact_form_enabled']=false;
check(!str_contains(output($contactSite,$studio,'contact'),'artist-contact-form'),'disabled contact form is omitted from image layout');
$contactSite['published']['settings']['contact_form_enabled']=true;
$contactSite['published']['pages']['contact']['content'][0]['props']['media']=null;
$contactHtml=output($contactSite,$studio,'contact');check(substr_count($contactHtml,'class="artist-contact-form"')===1&&!str_contains($contactHtml,'artist-contact-media'),'missing image uses the single fallback form');
$contactSite['published']['pages']['contact']['content'][0]['props']['hidden']=true;
check(substr_count(output($contactSite,$studio,'contact'),'class="artist-contact-form"')===1,'hidden first section does not hide the enabled contact form');
$contactSite=$site;$contactSite['published']['pages']['contact']['root']['props']=['layout'=>'folio'];$contactSite['published']['pages']['contact']['content']=[['type'=>'ImageWithText','props'=>['id'=>'contact-photo','media'=>['kind'=>'artwork','id'=>101],'heading'=>'Contact heading','body'=>'Long introduction','position'=>'left']]];$contactSite['published']['settings']['public_email_visible']=true;$contactSite['published']['settings']['public_email']='hello@example.test';
$studioDoor=output($contactSite,$studio,'contact');
check(!str_contains($studioDoor,'artist-contact-form')&&!str_contains($studioDoor,'mailto:')&&!str_contains($studioDoor,'hello@example.test'),'The studio door omits the message form and adds no email of its own');
$contactSite['published']['pages']['contact']['root']['props']=['layout'=>'contact-letterbox'];$letterboxContact=output($contactSite,$studio,'contact');
check(substr_count($letterboxContact,'class="artist-contact-form"')===1&&str_contains($letterboxContact,'artist-layout-contact-letterbox'),'Across the studio retains exactly one form');
$linkedSite=$site;$linkedSite['published']['pages']['home']['content']=[['type'=>'FeaturedWorks','props'=>['id'=>'selected','heading'=>'Selected work','selection'=>'selected','artwork_ids'=>[101],'limit'=>3,'link_to'=>'work']]];
$linkedHtml=output($linkedSite,$studio,'home');check(str_contains($linkedHtml,'site_page=work')&&!str_contains($linkedHtml,'page=public-artwork'),'selected Work destination uses the canonical microsite Work page');
check(str_contains($linkedHtml,'class="artist-section artist-featured-works"'),'Featured works exposes its shared phone-layout scope');
$linkedSite['published']['pages']['home']['root']['props']=['layout'=>'home-story'];$storyHtml=output($linkedSite,$studio,'home');
check(str_contains($storyHtml,'class="artist-work-story"'),'Visual-story Home places artwork copy between its images');
check(!str_contains(output($linkedSite,$studio,'work'),'artist-featured-works'),'canonical Work page does not receive the Featured works phone layout');
unset($linkedSite['published']['pages']['home']['content'][0]['props']['link_to']);
check(str_contains(output($linkedSite,$studio,'home'),'page=public-artwork'),'existing featured works retain individual artwork links');
$linkedSite['published']['pages']['home']['content']=[['type'=>'Image','props'=>['id'=>'hero','media'=>['kind'=>'artwork','id'=>101],'image_link'=>'artwork','alt'=>'Painting','caption'=>'']]];
$heroHtml=output($linkedSite,$studio,'home');check(str_contains($heroHtml,'class="artist-media-link"')&&str_contains($heroHtml,'id=101'),'chosen hero image opens its own public artwork');
$linkedSite['published']['pages']['home']['content'][0]['props']['image_link']='none';check(!str_contains(output($linkedSite,$studio,'home'),'class="artist-media-link"'),'unlinked images remain unlinked');
check(microsite_image_artwork_link(['media'=>['kind'=>'artwork','id'=>999],'image_link'=>'artwork'],1)===null,'foreign or unavailable work cannot become an image link');
ob_start();microsite_public_paragraphs("Intro\n\n- First show\n• <script>alert(1)</script>\n\nAfter");$bullets=ob_get_clean();
check(substr_count($bullets,'<li>')===2&&str_contains($bullets,'<p>Intro</p>')&&str_contains($bullets,'<p>After</p>'),'plain-text bullets keep surrounding paragraphs');
check(!str_contains($bullets,'<script>')&&str_contains($bullets,'&lt;script&gt;'),'bullet text is escaped rather than interpreted as HTML');
$aboutPair=$site;
$aboutPair['published']['pages']['about']['content']=[
    ['type'=>'ImageWithText','props'=>['id'=>'method','media'=>['kind'=>'artwork','id'=>101],'heading'=>'Material and method','body'=>'Method copy','secondary_heading'=>'Exhibitions, collections and current work','secondary_body'=>'Exhibitions copy','position'=>'right']],
];
$aboutPairHtml=output($aboutPair,$studio,'about');
check(substr_count($aboutPairHtml,'artist-copy-follow')===1,'image-and-text sections can include an editor-controlled second text block');
check(
    strpos($aboutPairHtml,'Material and method')<strpos($aboutPairHtml,'Exhibitions, collections and current work')
        && strpos($aboutPairHtml,'Exhibitions, collections and current work')<strpos($aboutPairHtml,'</section>'),
    'Second heading and copy render inside the same text column'
);
$site['draft']['pages']['about']['content'][0]['props']['body']='Draft-only words';check(!str_contains(output($site,$studio,'about'),'Draft-only words'),'draft does not leak to live');check(str_contains(output($site,$studio,'about',true),'Draft-only words'),'preview displays saved draft');
$site['published']['pages']['home']['content'][0]['props']['body']='<script>alert(1)</script>';check(!str_contains(output($site,$studio,'home'),'<script>alert(1)</script>'),'content HTML escaped');
$site['published']['navigation'][2]['visible']=false;check(!str_contains(output($site,$studio,'home'),'>CV</a>'),'hidden optional page removed from navigation');
rejects(fn()=>output($site,['id'=>2]+$studio,'home'),'tenant mismatch rejected');
check(function_exists('microsite_slug_normalize'),'address API exists');
check(microsite_slug_normalize(' Artist-One ')==='artist-one','slug normalized');
foreach(['studio','gallery','support','www','admin','a/b','a.b','-artist'] as $slug)rejects(fn()=>microsite_slug_normalize($slug),'reject slug '.$slug);
foreach(["Biography\n"=>1,"Biography\n\n"=>2,"First\n\n\nSecond"=>1,"\n\nFirst"=>2] as $copy=>$blankLines){
    ob_start();microsite_public_paragraphs($copy);$spacingHtml=ob_get_clean();
    check(str_contains($spacingHtml,'class="artist-text-space"')&&str_contains($spacingHtml,'--blank-lines:'.$blankLines),'Intentional blank lines render: '.json_encode($copy));
}
ob_start();microsite_public_paragraphs("First\n\nSecond");$normalParagraphs=ob_get_clean();
check($normalParagraphs==='<p>First</p><p>Second</p>','Normal existing paragraph spacing is unchanged');
ob_start();microsite_public_paragraphs("- First\n- Second\n\n");$spacedList=ob_get_clean();
check(str_contains($spacedList,'<li>First</li><li>Second</li>')&&str_contains($spacedList,'--blank-lines:2'),'Blank lines after a list preserve the list and space');
foreach(['classic','editorial','showcase','folio','journal','panorama','home-letterbox','home-story','home-editorial','black','about-portrait','about-staggered','exhibitions-opening','exhibitions-ledger','contact-letterbox'] as $layout){$layoutSite=$site;$layoutSite['published']['pages']['about']['root']['props']=['layout'=>$layout];check(str_contains(output($layoutSite,$studio,'about'),'artist-layout-'.$layout),'public page renders '.$layout.' layout');check(!str_contains(output($layoutSite,$studio,'work'),'artist-layout-'.$layout),'Work catalogue does not inherit page template');}
$layoutSite['published']['pages']['about']['root']['props']['layout']='evil" onclick="bad';check(!str_contains(output($layoutSite,$studio,'about'),'onclick="bad'),'public layout class is allowlisted');
ob_start();microsite_render_block(['type'=>'ImageWithText','props'=>['heading'=>'Preserved','body'=>'My story','position'=>'above']],1);$above=ob_get_clean();check(str_contains($above,'is-image-above')&&str_contains($above,'My story'),'stacked image layout preserves public story');
// Share card: the address a website gives other apps is the clean one people type.
$cardHtml=output($site,$studio,'home');
foreach(['<meta property="og:type" content="website">','<meta property="og:site_name" content="Alex Rowan">','<meta name="twitter:card" content="summary">','<meta property="og:title"','<meta property="og:description"'] as $tag)check(str_contains($cardHtml,$tag),'share card carries '.$tag);
check(!str_contains(output($site,$studio,'home',true),'rel="canonical"'),'private previews still give other apps no address');
// A painting's link previews as that painting, not as the website's general picture.
$cardSite=$site;$cardSite['published']['settings']['social_image']=['kind'=>'artwork','id'=>101];
output($cardSite,$studio,'home');
ob_start();microsite_public_head('Real painting','artwork',['title'=>'Real painting by Alex Rowan','description'=>'A short note about the painting.','image'=>'uploads/artwork.jpg','url'=>'./?page=public-artwork&id=101','type'=>'article']);$workHtml=ob_get_clean();
check(str_contains($workHtml,'<meta property="og:image" content="https://artist.example/uploads/artwork.jpg">'),'a painting link previews with that painting');
check(str_contains($workHtml,'<meta property="og:title" content="Real painting by Alex Rowan">')&&str_contains($workHtml,'<meta property="og:type" content="article">'),'a painting link carries its own title and type');
check(str_contains($workHtml,'<meta name="twitter:card" content="summary_large_image">'),'a painting link asks for a large picture card');
ob_start();microsite_public_head('Home','home',[]);$homeHtml=ob_get_clean();
check(str_contains($homeHtml,'<meta property="og:type" content="website">')&&!str_contains($homeHtml,'Real painting by Alex Rowan'),'other pages keep the website card, not a painting card');
echo "Public microsite focused runtime checks passed.\n";
// Spatial Restraint, the fifth whole-site design, has its own check file; running it here keeps it in the release gate.
$fineTypeOutput=[];exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/microsite_fine_type_test.php').' 2>&1',$fineTypeOutput,$fineTypeCode);
check($fineTypeCode===0,'Spatial Restraint design checks pass'.($fineTypeCode===0?'':': '.implode(' | ',array_slice($fineTypeOutput,-3))));
