<?php
declare(strict_types=1);
// No design gets special treatment (owner rule, 5 Oct 2026).
// Every feature of the website builder is a switch that works in EVERY design. A design only decides where a
// switch STARTS; the artist's saved choice is what the website shows. This test protects that rule for the
// header at the top, the footer, social links on the Contact page and the contact form.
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
function render_public_gallery_body(array $studio,array $extra=[]):void{echo '<main class="gallery-shell"></main>';}
require __DIR__.'/../public/app/microsite_data.php';
require __DIR__.'/../public/app/microsite_public.php';
$root=dirname(__DIR__);
$GLOBALS['test_settings'][1]=['profile_photo_path'=>'uploads/1/profile/portrait.jpg'];

$designs=array_keys(microsite_design_presets());
$switches=['sticky_header','show_footer','contact_socials','show_page_headings'];
check(count($designs)>=5&&in_array('rowan',$designs,true)&&in_array('classic',$designs,true),'every pre-made design is covered by this test');

// 1. Every design says where each switch starts, as a plain On or Off. None leaves a switch to chance.
foreach(microsite_design_presets() as $key=>$preset)foreach($switches as $switch)check(is_bool($preset['settings'][$switch]??null),"$key starts $switch On or Off");
check(microsite_design_presets()['rowan']['settings']['sticky_header']===true&&microsite_design_presets()['rowan']['settings']['show_footer']===false&&microsite_design_presets()['rowan']['settings']['contact_socials']===true,'Spatial Restraint SUGGESTS header at the top, no footer, social links on Contact');
foreach(array_diff($designs,['rowan']) as $key)check(microsite_design_presets()[$key]['settings']['sticky_header']===false&&microsite_design_presets()[$key]['settings']['show_footer']===true&&microsite_design_presets()[$key]['settings']['contact_socials']===false,"$key SUGGESTS the plain starting position");

// 2. Websites saved before these switches existed look exactly as they did. A design fills only what was never saved.
$legacy=static fn(string $style,array $extra=[])=>microsite_normalize_snapshot(['schema_version'=>1,'settings'=>array_replace(['design_style'=>$style],$extra),'navigation'=>[],'pages'=>[]])['settings'];
check($legacy('rowan')['sticky_header']===true&&$legacy('rowan')['contact_socials']===true,'a Spatial Restraint website saved earlier keeps its header and Contact links');
check($legacy('classic')['sticky_header']===false&&$legacy('classic')['contact_socials']===false,'an Original gallery website saved earlier keeps its look');
check($legacy('rowan',['sticky_header'=>false,'contact_socials'=>false])['sticky_header']===false&&$legacy('rowan',['sticky_header'=>false,'contact_socials'=>false])['contact_socials']===false,'in Spatial Restraint a saved Off stays Off: the artist decides, not the design');
check($legacy('classic',['sticky_header'=>true,'contact_socials'=>true])['sticky_header']===true&&$legacy('classic',['sticky_header'=>true,'contact_socials'=>true])['contact_socials']===true,'in Original gallery a saved On stays On');
check($legacy('editorial')['show_footer']===true,'the footer is On unless the artist turned it Off');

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
check($site['draft']['settings']['sticky_header']===false&&$site['draft']['settings']['contact_socials']===false&&$site['draft']['settings']['show_footer']===true,'a new website starts with the plain suggestions');
foreach(['sticky_header','contact_socials','show_footer'] as $switch)foreach(['yes',1,0,'false',null,[]] as $bad){$d=$site['draft'];$d['settings'][$switch]=$bad;rejects(fn()=>microsite_validate_draft($pdo,1,$d),"$switch refuses a value that is not plainly On or Off");}
foreach($designs as $design){
    $d=$site['draft'];$d['settings']=array_replace($d['settings'],microsite_design_presets()[$design]['settings']);
    foreach([true,false] as $a)foreach([true,false] as $b)foreach([true,false] as $c){
        $d['settings']['sticky_header']=$a;$d['settings']['contact_socials']=$b;$d['settings']['show_footer']=$c;
        $valid=microsite_validate_draft($pdo,1,$d)['settings'];
        if($valid['sticky_header']!==$a||$valid['contact_socials']!==$b||$valid['show_footer']!==$c)throw new RuntimeException("FAIL: $design lost a switch while saving");
    }
    echo "PASS: $design saves every combination of the header, Contact links and footer switches\n";
}

// 4. The public website follows the saved choice, whichever design is in use.
function parity_site(string $design,array $over,array $nav=null):array{
    $settings=array_replace(microsite_settings_defaults([]),microsite_design_presets()[$design]['settings'],['public_email'=>'alex@example.com','public_email_visible'=>true,'social_links'=>['instagram'=>'https://instagram.com/alexrowan','threads'=>'https://threads.com/@alexrowan'],'contact_form_enabled'=>true],$over);
    $nav??=[['page'=>'work','label'=>'Work','visible'=>true],['page'=>'about','label'=>'About','visible'=>true],['page'=>'exhibitions','label'=>'Exhibitions','visible'=>true],['page'=>'contact','label'=>'Contact','visible'=>true]];
    $pages=[];foreach(['home','about','exhibitions','press','contact'] as $p)$pages[$p]=['root'=>['props'=>[]],'content'=>[['type'=>'Text','props'=>['id'=>$p.'-text','hidden'=>false,'heading'=>ucfirst($p),'body'=>'Words for '.$p]]]];
    $content=['schema_version'=>1,'settings'=>$settings,'navigation'=>$nav,'pages'=>$pages];
    return ['studio_id'=>1,'slug'=>'artist-one','revision'=>1,'is_online'=>true,'draft'=>$content,'published'=>$content];
}
$studio=['id'=>1,'name'=>'Alex Rowan','slug'=>'artist-one','status'=>'active','account_kind'=>'artist','display_name'=>'Alex Rowan'];
function parity_page(array $site,array $studio,string $page,bool $preview=false):string{ob_start();microsite_render_public($site,$studio,$page,$preview);return (string)ob_get_clean();}
function footer_socials(string $html):bool{return (bool)preg_match('~<footer class="artist-footer">.*?class="artist-socials".*?</footer>~s',$html);}
foreach($designs as $design){
    foreach([true,false] as $sticky)foreach([true,false] as $footer)foreach([true,false] as $onContact){
        $label="$design, header ".($sticky?'pinned':'free').', footer '.($footer?'on':'off').', links '.($onContact?'on Contact':'in footer');
        $site=parity_site($design,['sticky_header'=>$sticky,'show_footer'=>$footer,'contact_socials'=>$onContact]);
        $work=parity_page($site,$studio,'work');$contact=parity_page($site,$studio,'contact');
        check(str_contains($work,'artist-header-sticky')===$sticky,"$label: header at the top follows the switch");
        check(str_contains($work,'<footer class="artist-footer">')===$footer,"$label: footer follows the switch");
        check(footer_socials($work)===($footer&&!$onContact),"$label: social links sit in the footer unless moved to Contact");
        check(str_contains($contact,'class="artist-contact-socials"')===$onContact,"$label: Contact shows social links only when chosen");
        check(!(footer_socials($contact)&&str_contains($contact,'class="artist-contact-socials"')),"$label: social links never appear twice on Contact");
        check(str_contains($contact,'artist-contact-form'),"$label: the contact form is shown when it is On");
    }
    $off=parity_page(parity_site($design,['contact_form_enabled'=>false,'contact_socials'=>false]),$studio,'contact');
    check(!str_contains($off,'artist-contact-form'),"$design: the contact form is hidden when it is Off");
    // A Contact page hidden from the menu cannot show the links to visitors, so they stay in the footer.
    $hiddenNav=[['page'=>'work','label'=>'Work','visible'=>true],['page'=>'contact','label'=>'Contact','visible'=>false]];
    $hidden=parity_site($design,['show_footer'=>true,'contact_socials'=>true],$hiddenNav);
    check(footer_socials(parity_page($hidden,$studio,'work')),"$design: with Contact hidden from the menu, links stay in the footer");
    // The artist can still look at that hidden page in a private preview, where the links must show only once.
    $previewContact=parity_page($hidden,$studio,'contact',true);
    check(!footer_socials($previewContact)&&str_contains($previewContact,'artist-contact-socials'),"$design: in a private preview of a hidden Contact page the links show once");
}
// A Spatial Restraint website saved before the switches existed still shows what it showed.
$old=parity_site('rowan',[]);unset($old['published']['settings']['sticky_header'],$old['published']['settings']['contact_socials']);
$old['published']=microsite_normalize_snapshot(array_replace_recursive($old['published'],['settings'=>['design_style'=>'rowan','show_footer'=>false]]));$old['draft']=$old['published'];
$oldWork=parity_page($old,$studio,'work');$oldContact=parity_page($old,$studio,'contact');
check(str_contains($oldWork,'artist-header-sticky')&&!str_contains($oldWork,'<footer')&&str_contains($oldContact,'artist-contact-socials'),'a Spatial Restraint website saved earlier looks the same as before');

// 5. The code that makes these switches work knows nothing about individual designs.
$publicSource=(string)file_get_contents($root.'/public/app/microsite_public.php');
$functionBody=static function(string $source,string $name):string{if(!preg_match('~\nfunction '.preg_quote($name,'~').'\(.*?\n}\n~s',$source,$m))throw new RuntimeException('FAIL: function '.$name.' not found');return $m[0];};
foreach(['microsite_public_footer','microsite_contact_socials'] as $name)check(!str_contains($functionBody($publicSource,$name),'rowan'),"$name does not mention any individual design");
check(str_contains($publicSource,"if(!empty(\$s['sticky_header']))\$classes[]='artist-header-sticky';"),'the pinned header is a class chosen by the switch alone');
$publicCss=(string)file_get_contents($root.'/public/assets/microsite-public.css');
check(preg_match('~(?<selector>[^{}]*)\{[^{}]*position:\s*sticky~',$publicCss,$sticky)===1&&str_contains($sticky['selector'],'.artist-header-sticky')&&!str_contains($sticky['selector'],'artist-style-'),'the stylesheet pins the header for the switch, not for one design');
foreach(glob($root.'/public/assets/*.css') as $css)if(basename($css)!=='microsite-public.css'&&str_contains((string)file_get_contents($css),'artist-header-sticky')===false)check(!preg_match('~artist-(style|layout)-[a-z-]+[^{}]*\{[^{}]*position:\s*sticky~',(string)file_get_contents($css)),basename($css).' has no design-only pinned header');
// A design's own look may place the header, but only while the header-at-the-top switch is Off (the artist's choice wins over any look).
foreach(glob($root.'/public/assets/*.css') as $css){
    if(basename($css)==='microsite-public.css')continue;
    preg_match_all('~([^{}]+)\{([^{}]*)\}~',(string)preg_replace('~/\*.*?\*/~s','',(string)file_get_contents($css)),$rules,PREG_SET_ORDER);
    foreach($rules as $rule){
        if(!preg_match('~position\s*:\s*(absolute|fixed|sticky)~',$rule[2]))continue;
        foreach(explode(',',$rule[1]) as $selector){
            $selector=trim($selector);$parts=preg_split('#[\s>+~]+#',$selector);$subject=(string)end($parts);
            if(preg_match('~\.artist-(site-)?header(?![\w-])~',$subject)&&preg_match('~artist-(style|layout)-~',$selector))
                check(str_contains($selector,'artist-header-sticky'),basename($css).': "'.substr($selector,0,90).'" places the header only while the pinned-header switch allows it');
        }
    }
}

// 6. In the builder each switch sits in the section it belongs to, and is the same for every design.
$adminSource=(string)file_get_contents($root.'/public/app/microsite_admin.php');
check(str_contains($functionBody($adminSource,'microsite_render_header_choices'),"microsite_switch('sticky_header'"),'Keep the header at the top is a switch in Your header');
check(str_contains($functionBody($adminSource,'microsite_render_footer_choices'),"microsite_switch('show_footer'")&&str_contains($functionBody($adminSource,'microsite_render_footer_choices'),"microsite_switch('contact_socials'"),'Show footer and the Contact links switch are in Your footer');
check(!str_contains($adminSource,"data-footer-switch")||substr_count($adminSource,"microsite_switch('show_footer'")===1,'Show footer exists once, not twice');
foreach(['sticky_header','show_footer','contact_socials','show_page_headings'] as $switch)check(preg_match("~microsite_switch\\('$switch','[^']+','[^']{30,}'~",$adminSource)===1,"$switch has a title and a (?) card that explains it");
check(!preg_match("~if\\(\\\$design==='[a-z]+'\\)\\\$draft\\['settings'\\]\\['(sticky_header|contact_socials|show_footer)'\\]~",$adminSource),'choosing a design never forces these switches after the artist has set them');
// 7. The footer preview in the builder tells the truth: dimmed when the footer is off, links dropped when they moved to Contact.
$footerChoices=$functionBody($adminSource,'microsite_render_footer_choices');
check(str_contains($footerChoices,'data-footer-off-note')&&str_contains($footerChoices,'data-contact-visible'),'the footer preview knows when the footer is off and when the links moved to Contact');
$adminJs=(string)file_get_contents($root.'/public/assets/microsite-admin.js');
check(str_contains($adminJs,"footerPreview.classList.toggle('is-off',!footerOn)")&&str_contains($adminJs,"[name=contact_socials]"),'the footer preview follows both switches as the artist moves them');
check(str_contains((string)file_get_contents($root.'/public/assets/microsite-admin.css'),'.ms-footer-live.is-off'),'a footer that is off is shown dimmed in the preview');
echo "PASS: no design gets special treatment for the header, footer, Contact links or contact form.\n";

// 8. Back to top is a switch like the others (owner rule, 5 Oct 2026): every design says where it starts, the artist's saved choice wins,
// and the code that shows it knows nothing about individual designs.
foreach(microsite_design_presets() as $key=>$preset)check(is_bool($preset['settings']['back_to_top']??null),"$key starts Back to top On or Off");
// Owner decision, 5 Oct (later): the link starts On in every design. The artist can still switch it Off, and then it is gone completely.
foreach($designs as $key)check(microsite_design_presets()[$key]['settings']['back_to_top']===true,"$key starts with the Back to top link On");
check($legacy('rowan')['back_to_top']===true&&$legacy('classic')['back_to_top']===true,'a website saved before this switch existed starts with the link On, like every design');
foreach($designs as $key)check($legacy($key,['back_to_top'=>false])['back_to_top']===false,"$key: a saved Off stays Off");
check($legacy('rowan',['back_to_top'=>false])['back_to_top']===false&&$legacy('classic',['back_to_top'=>true])['back_to_top']===true,'a saved Back to top choice always wins over the design');
$fresh=microsite_ensure($pdo,1,['artist_name'=>'Real Artist','artwork_ids'=>[]]);
check($fresh['draft']['settings']['back_to_top']===true,'a new website starts with the Back to top link On');
foreach(['yes',1,0,'false',null,[]] as $bad){$d=$fresh['draft'];$d['settings']['back_to_top']=$bad;rejects(fn()=>microsite_validate_draft($pdo,1,$d),'back_to_top refuses a value that is not plainly On or Off');}
foreach($designs as $design)foreach([true,false] as $on){
    $d=$fresh['draft'];$d['settings']=array_replace($d['settings'],microsite_design_presets()[$design]['settings'],['back_to_top'=>$on]);
    if(microsite_validate_draft($pdo,1,$d)['settings']['back_to_top']!==$on)throw new RuntimeException("FAIL: $design lost the Back to top switch while saving");
}
echo "PASS: every design saves the Back to top switch On and Off\n";
foreach($designs as $design)foreach([true,false] as $on)foreach([true,false] as $footerOn){
    $html=parity_page(parity_site($design,['back_to_top'=>$on,'show_footer'=>$footerOn]),$studio,'work');
    $label="$design, link ".($on?'on':'off').', footer '.($footerOn?'on':'off');
    check(str_contains($html,'class="artist-back-to-top"')===$on,"$label: the Back to top link follows its switch alone");
    check(!$on||str_contains($html,'class="artist-back-to-top" hidden'),"$label: the link starts hidden, so a short page looks as it always did");
    check(!$on||!$footerOn||strpos($html,'artist-back-to-top')<strpos($html,'<footer class="artist-footer">'),"$label: the link ends the page above the footer");
}
$older=parity_site('rowan',[]);unset($older['published']['settings']['back_to_top']);
$older['published']=microsite_normalize_snapshot($older['published']);$older['draft']=$older['published'];
check(str_contains(parity_page($older,$studio,'work'),'artist-back-to-top'),'a Spatial Restraint website saved before this switch existed shows the link its design suggests');
$olderPlain=parity_site('classic',[]);unset($olderPlain['published']['settings']['back_to_top']);
$olderPlain['published']=microsite_normalize_snapshot($olderPlain['published']);$olderPlain['draft']=$olderPlain['published'];
check(str_contains(parity_page($olderPlain,$studio,'work'),'artist-back-to-top'),'an Original gallery website saved before this switch existed now starts with the link On, like every design');
// The shared script and stylesheet serve every design; nothing in them is for one design.
$publicJs=(string)file_get_contents($root.'/public/assets/microsite-public.js');
$sharedScript=substr($publicJs,(int)strpos($publicJs,'/* A pinned header says when the page has scrolled'));
check(str_contains($sharedScript,'artist-back-to-top')&&str_contains($sharedScript,'is-scrolled'),'the shared page script handles the slim header and the Back to top link');
check(!str_contains($sharedScript,'rowan')&&!str_contains($sharedScript,'artist-style-'),'the script for the slim header and the Back to top link names no individual design');
preg_match_all('~([^{}]*artist-back-to-top[^{}]*)\{~',$publicCss,$backRules);
check(count($backRules[1])>=3&&!preg_grep('~artist-style-|artist-layout-~',$backRules[1]),'the shared stylesheet gives the Back to top link its look for every design');
// In the builder it sits in Your footer, once, with a title and a (?) card.
check(str_contains($functionBody($adminSource,'microsite_render_footer_choices'),"microsite_switch('back_to_top'")&&substr_count($adminSource,"microsite_switch('back_to_top'")===1,'Back to top link is a switch in Your footer, once');
check(preg_match("~microsite_switch\\('back_to_top','[^']+','[^']{30,}'~",$adminSource)===1,'back_to_top has a title and a (?) card that explains it');
check(str_contains($adminSource,"foreach(['sticky_header','contact_socials','back_to_top'] as \$switch)"),'the builder saves the Back to top switch together with the other switches');
// Owner decision, 5 Oct (later): the link floats at the right once a visitor is about two screens down, on a computer only.
check(str_contains($sharedScript,'const SHOW_AT = 2;')&&str_contains($sharedScript,"classList.toggle('is-shown'"),'the shared page script shows the Back to top link once a visitor is about two screens down');
check(str_contains($publicCss,'.artist .artist-back-to-top{position:sticky;bottom:0;z-index:60;height:0;margin:0;padding:0;')&&str_contains($publicCss,'.artist .artist-back-to-top.is-shown{opacity:1;visibility:visible'),'in every design the link floats at the bottom of the screen, takes no room in the page, and fades in when the page script says so');
check(str_contains($publicCss,'.artist .artist-back-to-top a{position:absolute;right:0;'),'in every design the link sits at the right edge of the page column, in line with the menu');
check(str_contains($publicCss,'@media(max-width:700px){.artist .artist-back-to-top{display:none}}'),'no design shows the Back to top link on a phone');
echo "PASS: Back to top is a switch in every design, and no design gets special treatment.\n";
