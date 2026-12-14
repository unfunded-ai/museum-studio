<?php
declare(strict_types=1);
// Owner rule (5 Oct 2026): a design or a template never adds words the artist did not write. The old Contact "Show this email" switch and its separate
// email box are gone. An email address now appears on a page only when the artist writes it in their own words and makes it a link (Insert link, mailto:).
// This test keeps it that way: it stores an email in the website's settings, switches it "visible" the old way, and goes through every design and every
// layout to check that nothing puts that address on a page by itself, and that the artist's own mailto link still works.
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
$pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
function db():PDO{return $GLOBALS['pdo'];}
function current_user():?array{return null;}
function config(string $key,mixed $fallback=null):mixed{return $key==='app_key'?str_repeat('fixture-',8):$fallback;}
function public_artworks(int $id):array{return [];}
function public_versioned_image_url(string $path,mixed $at=''):string{return $path;}
function public_artwork_link(array $art,array $extra=[]):string{return url('public-artwork',['studio'=>'artist-one','id'=>$art['id']]+$extra);}
function studio_setting(int $id,string $key,mixed $default=''):mixed{return $GLOBALS['test_settings'][$id][$key]??$default;}
function studio_artist_plan_key(int $id):string{return 'paid';}
function render_public_gallery_body(array $studio,array $extra=[]):void{echo '<main class="gallery-shell"></main>';}
require __DIR__.'/../public/app/microsite_data.php';
require __DIR__.'/../public/app/microsite_public.php';
$GLOBALS['test_settings'][1]=['profile_photo_path'=>'uploads/1/profile/portrait.jpg'];
$root=dirname(__DIR__);
$email='stored-only@example.com';

// 1. The controls and the words that described them are gone from the editor, the yellow help and the source.
$source=(string)file_get_contents($root.'/frontend/microsite/editor.jsx');
$built=(string)file_get_contents($root.'/public/assets/microsite-editor.js');
$purpose=(string)file_get_contents($root.'/public/assets/studio-page-purpose.js');
$publicSrc=(string)file_get_contents($root.'/public/app/microsite_public.php');
foreach(['Show this email in contact invitation sections','Email to show on your website','Add your public email'] as $words){
    check(!str_contains($source,$words)&&!str_contains($built,$words),'the editor no longer offers "'.$words.'"');
}
check(!str_contains($purpose,'Show this email')&&!str_contains($purpose,'Two switches')&&str_contains($purpose,'as a link in your words'),'the yellow help for Contact says an email is a link in the artist\'s own words');
check(!str_contains($source,'StudioEmail')&&!str_contains($source,'public_email_visible'),'the editor canvas has no email of its own to draw');
check(!str_contains($publicSrc,'public_email')&&!str_contains($publicSrc,'artist-contact-email')&&!str_contains($publicSrc,'rowan_contact_inquiry'),'the public page code never reads the stored email');

// 2. Nothing puts a stored email on any page by itself: every design, every screen, every layout.
$written=[
  'home'=>[['type'=>'Text','props'=>['id'=>'h1','hidden'=>false,'heading'=>'Home heading words','body'=>'Home body words.']]],
  'about'=>[['type'=>'ImageWithText','props'=>['id'=>'a1','hidden'=>false,'media'=>['kind'=>'portrait'],'alt'=>'Portrait','heading'=>'About heading words','body'=>'About body words.','text_align'=>'left']]],
  'exhibitions'=>[['type'=>'Text','props'=>['id'=>'e1','hidden'=>false,'heading'=>'Exhibitions heading words','body'=>'Exhibitions body words.']]],
  'press'=>[['type'=>'PressQuote','props'=>['id'=>'p1','hidden'=>false,'quote'=>'Press quote words here.','publication'=>'Press Quarterly','author'=>'Press Author','date'=>'March 2026']]],
  'contact'=>[
    ['type'=>'ImageWithText','props'=>['id'=>'c0','hidden'=>false,'media'=>['kind'=>'portrait'],'alt'=>'Studio','heading'=>'Contact heading words','body'=>'Contact body words.','text_align'=>'left']],
    ['type'=>'ContactInvitation','props'=>['id'=>'c2','hidden'=>false,'heading'=>'Invitation heading words','body'=>'Invitation body words.']],
  ],
];
$nav=[['page'=>'work','label'=>'Work','visible'=>true],['page'=>'about','label'=>'About','visible'=>true],['page'=>'exhibitions','label'=>'Exhibitions','visible'=>true],['page'=>'press','label'=>'Press','visible'=>true],['page'=>'contact','label'=>'Contact','visible'=>true]];
function page_html(array $settings,array $nav,array $pages,string $screen):string
{
    $content=['schema_version'=>1,'settings'=>$settings,'navigation'=>$nav,'pages'=>$pages];
    $site=['studio_id'=>1,'slug'=>'artist-one','revision'=>1,'is_online'=>true,'draft'=>$content,'published'=>$content];
    $studio=['id'=>1,'name'=>'Alex Rowan','slug'=>'artist-one','status'=>'active','account_kind'=>'artist','display_name'=>'Alex Rowan'];
    ob_start();microsite_render_public($site,$studio,$screen,false);return (string)ob_get_clean();
}
function pages_for(array $written,string $layout):array
{
    $pages=[];foreach($written as $screen=>$nodes)$pages[$screen]=['root'=>['props'=>['layout'=>$layout]],'content'=>$nodes];return $pages;
}
$presets=microsite_design_presets();$table=microsite_design_layouts();$screens=array_keys($written);
$count=0;
foreach($presets as $design=>$preset){
    foreach([false,true] as $form){
        $settings=array_replace(microsite_settings_defaults([]),$preset['settings'],['public_email'=>$email,'public_email_visible'=>true,'contact_form_enabled'=>$form,'contact_socials'=>false,'social_links'=>[]]);
        foreach($screens as $screen){
            $own=$table[$design][$screen]??'classic';
            $pages=pages_for($written,'');$pages[$screen]['root']['props']['layout']=$own;
            $html=page_html($settings,$nav,$pages,$screen);$count++;
            check(!str_contains($html,$email)&&!str_contains($html,'mailto:'),$design.' / '.$screen.' (form '.($form?'on':'off').'): a stored email never shows by itself');
        }
    }
}
// Every layout a Contact page can be given, including the one that used to add the email.
$contactLayouts=microsite_layout_ids();
$settings=array_replace(microsite_settings_defaults([]),['public_email'=>$email,'public_email_visible'=>true,'contact_form_enabled'=>false,'contact_socials'=>false,'social_links'=>[]]);
$bad=[];
foreach($contactLayouts as $layout){
    $html=page_html($settings,$nav,pages_for($written,$layout),'contact');
    if(str_contains($html,$email)||str_contains($html,'mailto:'))$bad[]=$layout;
}
check($bad===[]&&count($contactLayouts)>=10,'no Contact layout adds the stored email ('.count($contactLayouts).' layouts checked'.($bad?'; adds it: '.implode(', ',$bad):'').')');
check($count>=10,'every design and screen was checked ('.$count.' pages)');

// 3. What the artist writes and links is shown, as the artist wrote it.
$line='Email Alex Rowan';$body="Say hello.\n\n".$line;$start=mb_strlen("Say hello.\n\n");
$mine=$written;$mine['contact']=[['type'=>'Text','props'=>['id'=>'c1','hidden'=>false,'heading'=>'Contact','body'=>$body,'body_links'=>[['start'=>$start,'end'=>$start+mb_strlen($line),'url'=>'mailto:alex@example.com']]]]];
foreach(array_keys($presets) as $design){
    $settings=array_replace(microsite_settings_defaults([]),$presets[$design]['settings'],['public_email'=>'','public_email_visible'=>false,'contact_form_enabled'=>false]);
    $pages=pages_for($mine,'');$pages['contact']['root']['props']['layout']=$table[$design]['contact']??'classic';
    $html=page_html($settings,$nav,$pages,'contact');
    check(preg_match('~<a\b[^>]*href="mailto:alex@example\.com"[^>]*>\s*Email Alex Rowan\s*</a>~',$html)===1,$design.': the artist\'s own email link is shown on Contact');
}

// 4. Older saved websites that still carry the two old settings keep saving and publishing.
microsite_ensure_schema($pdo);
$draft=microsite_default_draft(['artist_name'=>'Real Artist','artwork_ids'=>[]]);
$draft['settings']['public_email']='alex.rowan@example.com';$draft['settings']['public_email_visible']=true;
$saved=microsite_validate_draft($pdo,1,$draft);
check($saved['settings']['public_email']==='alex.rowan@example.com'&&$saved['settings']['public_email_visible']===true,'an older website that still stores the two old settings is kept exactly as saved');
echo "No added email passed\n";
