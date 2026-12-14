<?php
declare(strict_types=1);
// No design gets special treatment, part 2 (owner rule, 5 Oct 2026).
// Three more choices of the website builder are switches that work in EVERY design:
//   - the menu button on computers ("Hamburger menu on computers too"), with a full-screen menu in the website's own colors,
//   - the type filters on the Work page,
//   - "Also available" under each artwork.
// A design only decides where a switch STARTS. The artist's saved choice is what the website shows.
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
function public_artworks(int $id):array{return [];}
function public_versioned_image_url(string $path,mixed $at=''):string{return $path;}
function public_artwork_link(array $art,array $extra=[]):string{return url('public-artwork',['studio'=>'artist-one','id'=>$art['id']]+$extra);}
function studio_setting(int $id,string $key,mixed $default=''):mixed{return $GLOBALS['test_settings'][$id][$key]??$default;}
function studio_artist_plan_key(int $id):string{return 'paid';}
function render_public_gallery_body(array $studio,array $extra=[]):void{echo '<main class="gallery-shell"></main>';}
require __DIR__.'/../public/app/microsite_data.php';
require __DIR__.'/../public/app/microsite_public.php';
$root=dirname(__DIR__);
$GLOBALS['test_settings'][1]=['profile_photo_path'=>'uploads/1/profile/portrait.jpg'];

$designs=array_keys(microsite_design_presets());
$switches=['desktop_hamburger','show_work_filters','show_also_available'];
check(count($designs)>=5&&in_array('rowan',$designs,true)&&in_array('classic',$designs,true),'every pre-made design is covered by this test');

// 1. Every design says where each switch starts, as a plain On or Off. Only Spatial Restraint suggests anything unusual.
foreach(microsite_design_presets() as $key=>$preset)foreach($switches as $switch)check(is_bool($preset['settings'][$switch]??null),"$key starts $switch On or Off");
$rowan=microsite_design_presets()['rowan']['settings'];
check($rowan['desktop_hamburger']===true&&$rowan['show_work_filters']===false&&$rowan['show_also_available']===false,'Spatial Restraint SUGGESTS the menu button on computers, no type filters, no Also available');
foreach(array_diff($designs,['rowan']) as $key){$p=microsite_design_presets()[$key]['settings'];check($p['desktop_hamburger']===false&&$p['show_work_filters']===true&&$p['show_also_available']===true,"$key SUGGESTS the plain starting position");}

// 2. Websites saved before these switches existed look exactly as they did. A design fills only what was never saved.
$legacy=static fn(string $style,array $extra=[])=>microsite_normalize_snapshot(['schema_version'=>1,'settings'=>array_replace(['design_style'=>$style],$extra),'navigation'=>[],'pages'=>[]])['settings'];
$oldRowan=$legacy('rowan');
check($oldRowan['desktop_hamburger']===true&&$oldRowan['show_work_filters']===false&&$oldRowan['show_also_available']===false,'a Spatial Restraint website saved earlier keeps its menu button, no filters and no Also available');
foreach(['classic','editorial','nocturne','panorama'] as $style){$o=$legacy($style);check($o['desktop_hamburger']===false&&$o['show_work_filters']===true&&$o['show_also_available']===true,"a $style website saved earlier keeps its look");}
$won=$legacy('rowan',['desktop_hamburger'=>false,'show_work_filters'=>true,'show_also_available'=>true]);
check($won['desktop_hamburger']===false&&$won['show_work_filters']===true&&$won['show_also_available']===true,'in Spatial Restraint the saved choices win: the artist decides, not the design');
$won=$legacy('classic',['desktop_hamburger'=>true,'show_work_filters'=>false,'show_also_available'=>false]);
check($won['desktop_hamburger']===true&&$won['show_work_filters']===false&&$won['show_also_available']===false,'in Original gallery the saved choices win too');

// 3. The data layer accepts plain On or Off for every design and nothing else.
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
$pdo=new PDO('sqlite::memory:',null,null,$options);
$pdo->exec("CREATE TABLE studios(id INTEGER PRIMARY KEY AUTOINCREMENT,slug VARCHAR(160),status VARCHAR(20),account_kind VARCHAR(20) DEFAULT 'artist',owner_user_id BIGINT,name VARCHAR(160),country_code VARCHAR(2),currency_code VARCHAR(3),created_at VARCHAR(30),updated_at VARCHAR(30))");
$pdo->exec("CREATE TABLE users(id INTEGER PRIMARY KEY AUTOINCREMENT,status VARCHAR(20),email VARCHAR(254) UNIQUE,password_hash VARCHAR(255),display_name VARCHAR(120),created_at VARCHAR(30),updated_at VARCHAR(30))");
$pdo->exec("CREATE TABLE studio_memberships(studio_id BIGINT,user_id BIGINT,role VARCHAR(30),status VARCHAR(20),version INT,created_at VARCHAR(30),updated_at VARCHAR(30))");
$pdo->exec("CREATE TABLE artworks(id BIGINT PRIMARY KEY,studio_id BIGINT,record_status VARCHAR(20),public_site_visible INT,catalogue_status VARCHAR(20),is_sample INTEGER NOT NULL DEFAULT 0,deleted_at VARCHAR(30) NULL)");
$pdo->exec("CREATE TABLE studio_settings(studio_id BIGINT,setting_key VARCHAR(120),setting_value TEXT)");
$pdo->exec("INSERT INTO studios(id,slug,status,account_kind) VALUES(1,'artist-one','active','artist')");
$pdo->exec("INSERT INTO users(id,status) VALUES(11,'active')");
$pdo->exec("INSERT INTO studio_memberships(studio_id,user_id,role,status) VALUES(1,11,'owner','active')");
microsite_ensure_schema($pdo);
$site=microsite_ensure($pdo,1,['artist_name'=>'Real Artist','artwork_ids'=>[]]);
check($site['draft']['settings']['desktop_hamburger']===false&&$site['draft']['settings']['show_work_filters']===true&&$site['draft']['settings']['show_also_available']===true,'a new website starts with the plain suggestions');
foreach($switches as $switch)foreach(['yes',1,0,'false',null,[]] as $bad){$d=$site['draft'];$d['settings'][$switch]=$bad;rejects(fn()=>microsite_validate_draft($pdo,1,$d),"$switch refuses a value that is not plainly On or Off");}
foreach($designs as $design){
    $d=$site['draft'];$d['settings']=array_replace($d['settings'],microsite_design_presets()[$design]['settings']);
    foreach([true,false] as $a)foreach([true,false] as $b)foreach([true,false] as $c){
        $d['settings']['desktop_hamburger']=$a;$d['settings']['show_work_filters']=$b;$d['settings']['show_also_available']=$c;
        $valid=microsite_validate_draft($pdo,1,$d)['settings'];
        if($valid['desktop_hamburger']!==$a||$valid['show_work_filters']!==$b||$valid['show_also_available']!==$c)throw new RuntimeException("FAIL: $design lost a switch while saving");
    }
    echo "PASS: $design saves every combination of the menu button, type filters and Also available switches\n";
}

// 4. The public website follows the saved choice, whichever design is in use.
function parity_site(string $design,array $over):array{
    $settings=array_replace(microsite_settings_defaults([]),microsite_design_presets()[$design]['settings'],['public_email'=>'alex@example.com','public_email_visible'=>true,'contact_form_enabled'=>true],$over);
    $nav=[['page'=>'work','label'=>'Work','visible'=>true],['page'=>'about','label'=>'About','visible'=>true],['page'=>'exhibitions','label'=>'Exhibitions','visible'=>true],['page'=>'contact','label'=>'Contact','visible'=>true]];
    $pages=[];foreach(['home','about','exhibitions','press','contact'] as $p)$pages[$p]=['root'=>['props'=>[]],'content'=>[['type'=>'Text','props'=>['id'=>$p.'-text','hidden'=>false,'heading'=>ucfirst($p),'body'=>'Words for '.$p]]]];
    $content=['schema_version'=>1,'settings'=>$settings,'navigation'=>$nav,'pages'=>$pages];
    return ['studio_id'=>1,'slug'=>'artist-one','revision'=>1,'is_online'=>true,'draft'=>$content,'published'=>$content];
}
$studio=['id'=>1,'name'=>'Alex Rowan','slug'=>'artist-one','status'=>'active','account_kind'=>'artist','display_name'=>'Alex Rowan'];
function parity_page(array $site,array $studio,string $page):string{ob_start();microsite_render_public($site,$studio,$page,false);return (string)ob_get_clean();}
foreach($designs as $design)foreach([true,false] as $hamburger)foreach([true,false] as $filters){
    $label="$design, menu button on computers ".($hamburger?'on':'off').', type filters '.($filters?'on':'off');
    $html=parity_page(parity_site($design,['desktop_hamburger'=>$hamburger,'show_work_filters'=>$filters]),$studio,'work');
    check(preg_match('~<body[^>]*class="[^"]*\bartist-menu-hamburger\b~',$html)===($hamburger?1:0),"$label: the menu button follows the switch");
    check(preg_match('~<body[^>]*class="[^"]*\bartist-work-filters-off\b~',$html)===($filters?0:1),"$label: the page says when the type filters are off");
    check(str_contains($html,'class="artist-menu-toggle"')&&str_contains($html,'id="artist-site-menu"'),"$label: the menu button and the menu links are always on the page");
    check(preg_match('~<nav id="artist-site-menu" class="artist-nav"[^>]*>.*?>Work<.*?>Contact<.*?</nav>~s',$html)===1,"$label: the menu links are in the page");
}

// 5. The code that makes these switches work knows nothing about individual designs.
$publicSource=(string)file_get_contents($root.'/public/app/microsite_public.php');
$functionBody=static function(string $source,string $name):string{if(!preg_match('~\nfunction '.preg_quote($name,'~').'\(.*?\n}\n~s',$source,$m))throw new RuntimeException('FAIL: function '.$name.' not found');return $m[0];};
check(str_contains($publicSource,"if(!empty(\$s['desktop_hamburger']))\$classes[]='artist-menu-hamburger';"),'the menu button on computers is a class chosen by the switch alone');
check(str_contains($publicSource,"if((\$s['show_work_filters']??true)===false)\$classes[]='artist-work-filters-off';"),'the Work page type filters are a class chosen by the switch alone');
$gallerySource=(string)file_get_contents($root.'/public/app/public_gallery.php');
$workBody=(string)preg_replace('~^\s*//.*$~m','',$functionBody($gallerySource,'render_public_gallery_body'));
check(str_contains($workBody,"['show_work_filters']")&&!str_contains($workBody,'rowan'),'the Work page asks the type filters switch and never a design name');
$artworkBody=(string)preg_replace('~^\s*//.*$~m','',$functionBody($gallerySource,'render_public_artwork'));
check(str_contains($artworkBody,"['show_also_available']")&&!str_contains($artworkBody,"'rowan'"),'an artwork page asks the Also available switch and never a design name (notes in comments do not count)');
$publicJs=(string)file_get_contents($root.'/public/assets/microsite-public.js');
check(str_contains($publicJs,"const everywhere = document.body.classList.contains('artist-menu-hamburger');"),'the menu opens on every screen when the switch is on, in any design');
check(!preg_match("~classList\\.contains\\('artist-style-~",$publicJs),'the menu script never asks which design is in use');
check(str_contains($publicJs,"header.classList.toggle('has-mobile-menu', mobile.matches)"),'the menu button is used on phones and wherever the switch asks for it');
// A page whose script arrives late must never show the full-screen menu fading away. Moving into button mode is instant.
check(preg_match("~nav\\.style\\.transition = 'none';\\s*header\\.classList\\.toggle\\('has-mobile-menu', mobile\\.matches\\);\\s*void nav\\.offsetWidth;\\s*nav\\.style\\.transition = '';~",$publicJs)===1,'moving into button mode never animates, so a slow connection never shows the menu layer blinking');

// Style rules: a design may restyle the full-screen menu, but only the switch decides whether it exists.
$publicCss=(string)file_get_contents($root.'/public/assets/microsite-public.css');
check(preg_match('~\.artist\.artist-menu-hamburger \.artist-site-header\.has-mobile-menu \.artist-nav\{position:fixed;inset:0~',$publicCss)===1,'the full-screen menu belongs to the switch, not to a design');
check(str_contains($publicCss,'color-mix(in srgb,var(--gallery-background)')&&str_contains($publicCss,'var(--gallery-link)')&&str_contains($publicCss,'var(--artist-menu-font'),'the full-screen menu is drawn in the website\'s own background, link color and menu font');
check(str_contains($publicCss,'.artist.artist-work-filters-off .gallery-filters{display:none}'),'a page with the type filters off never shows the row');
foreach(glob($root.'/public/assets/*.css') as $css){
    if(basename($css)==='microsite-public.css')continue;
    preg_match_all('~([^{}]+)\{([^{}]*)\}~',(string)preg_replace('~/\*.*?\*/~s','',(string)file_get_contents($css)),$rules,PREG_SET_ORDER);
    foreach($rules as $rule){
        // No look may open the full-screen menu on its own. It has to wait for the artist's switch.
        if(preg_match('~position\s*:\s*fixed~',$rule[2])&&preg_match('~\.artist-nav(?![\w-])~',$rule[1])){
            foreach(explode(',',$rule[1]) as $selector)if(preg_match('~\.artist-nav(?![\w-])~',$selector))check(str_contains($selector,'artist-menu-hamburger'),basename($css).': "'.trim(substr($selector,0,90)).'" opens the full-screen menu only while the switch is on');
        }
        // No look may switch the type filter row off for itself.
        if(preg_match('~display\s*:\s*none~',$rule[2])&&preg_match('~\.gallery-filters\s*$~',trim($rule[1])))check(str_contains($rule[1],'artist-work-filters-off'),basename($css).': "'.trim(substr($rule[1],0,90)).'" hides the type filters only while the switch is off');
    }
}
$fineCss=(string)file_get_contents($root.'/public/assets/microsite-fine-type.css');
check(str_contains($fineCss,'.gallery-filter-chip')&&str_contains($fineCss,'.artist-site-header:not(.has-mobile-menu) .artist-nav'),'Spatial Restraint also has a quiet look for the filters and for the menu links across the top, so its switches work when turned the other way');

// 6. In the builder each switch sits in the section it belongs to, with a title and a (?) card, the same for every design.
$adminSource=(string)file_get_contents($root.'/public/app/microsite_admin.php');
check(str_contains($functionBody($adminSource,'microsite_render_header_choices'),"microsite_switch('desktop_hamburger'"),'Hamburger menu on computers too is a switch in Your header');
check(str_contains($adminSource,"microsite_switch('show_work_filters'")&&str_contains($adminSource,"microsite_switch('show_also_available'"),'the type filters and Also available are switches in Layout & navigation');
foreach($switches as $switch)check(preg_match("~microsite_switch\\('$switch','[^']+','[^']{30,}'~",$adminSource)===1,"$switch has a title and a (?) card that explains it");
check(str_contains($adminSource,"foreach(['show_work_filters','show_also_available','desktop_hamburger'] as \$switch)\$draft['settings'][\$switch]=isset(\$_POST[\$switch])"),'saving the design stores every one of these switches');
check(!preg_match("~if\\(\\\$design==='[a-z]+'\\)\\\$draft\\['settings'\\]\\['(desktop_hamburger|show_work_filters|show_also_available)'\\]~",$adminSource),'choosing a design never forces these switches after the artist has set them');
// 7. The small header preview in the builder shows the menu button when the switch is on.
check(str_contains($functionBody($adminSource,'microsite_render_header_choices'),'ms-header-live-button')&&str_contains($functionBody($adminSource,'microsite_render_header_choices'),"is-hamburger"),'the live header preview can show the menu button');
$adminJs=(string)file_get_contents($root.'/public/assets/microsite-admin.js');
check(str_contains($adminJs,"preview.classList.toggle('is-hamburger',document.querySelector('[name=desktop_hamburger]')?.checked===true)"),'the live header preview follows the switch as the artist moves it');
check(str_contains((string)file_get_contents($root.'/public/assets/microsite-admin.css'),'.ms-header-live.is-hamburger .ms-header-live-button'),'the header preview draws the menu button');
echo "PASS: no design gets special treatment for the menu button, the type filters or Also available.\n";
