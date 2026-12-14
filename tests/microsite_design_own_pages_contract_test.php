<?php
declare(strict_types=1);
// Every design has its own page for every screen (5 Oct 2026). A theme is the house, the artist's words and pictures are the furniture:
// a theme never hides, rewrites or adds content on any page. This test goes through every screen of every design, from the one table the editor and the
// save both read, and checks that the page shows every word the artist wrote exactly as written, and nothing the artist did not write.
// It names no design and no layout, so a design added tomorrow is held to the same rule.
if(PHP_SAPI!=='cli')exit;
define('STUDIO_OPS',true);
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
function rejects(callable $f,string $label):void{try{$f();}catch(InvalidArgumentException $e){echo "PASS: $label\n";return;}throw new RuntimeException('FAIL: '.$label);}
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
function public_artworks(int $id):array{return $GLOBALS['test_works']??[];}
function public_versioned_image_url(string $path,mixed $at=''):string{return $path;}
function public_artwork_link(array $art,array $extra=[]):string{return url('public-artwork',['studio'=>'artist-one','id'=>$art['id']]+$extra);}
function studio_setting(int $id,string $key,mixed $default=''):mixed{return $GLOBALS['test_settings'][$id][$key]??$default;}
function studio_artist_plan_key(int $id):string{return 'paid';}
function render_public_gallery_body(array $studio,array $extra=[]):void{echo '<main class="gallery-shell"></main>';}
require __DIR__.'/../public/app/microsite_data.php';
require __DIR__.'/../public/app/microsite_public.php';
$GLOBALS['test_settings'][1]=['profile_photo_path'=>'uploads/1/profile/portrait.jpg'];
// The studio has two published works, so a Featured works section has something to show under the artist's heading.
$GLOBALS['test_works']=[['id'=>11,'title'=>'First work title','year_created'=>'2025','primary_image'=>'uploads/1/works/one.jpg','updated_at'=>'2026-01-02 10:00:00','created_at'=>'2026-01-02 10:00:00'],['id'=>12,'title'=>'Second work title','year_created'=>'2024','primary_image'=>'uploads/1/works/two.jpg','updated_at'=>'2026-01-01 10:00:00','created_at'=>'2026-01-01 10:00:00']];
$root=dirname(__DIR__);
$SCREENS=['home','about','exhibitions','press','contact'];

// What the artist wrote, on every screen. The shapes are chosen to set off every rule a design has ever used to move words around: a short second line
// under a portrait, two bullet lists with a note, a long second part, a Press page with every kind of entry, and a Contact page with an email address.
$written=[
  'home'=>[
    ['type'=>'Text','props'=>['id'=>'h1','hidden'=>false,'heading'=>'Home heading words','body'=>"Home words one.\n\nHome words two."]],
    ['type'=>'FeaturedWorks','props'=>['id'=>'h2','hidden'=>false,'heading'=>'Home works words','selection'=>'recent','artwork_ids'=>[]]],
  ],
  'about'=>[
    ['type'=>'ImageWithText','props'=>['id'=>'a1','hidden'=>false,'media'=>['kind'=>'portrait'],'alt'=>'Portrait','heading'=>'About biography words','body'=>"First biography words.\n\nSecond biography words.",'secondary_heading'=>'','secondary_body'=>'Oslo · Since 2011','text_align'=>'left']],
    ['type'=>'ImageWithText','props'=>['id'=>'a2','hidden'=>false,'media'=>['kind'=>'portrait'],'alt'=>'Studio','heading'=>'About method words','body'=>'Method words here.','secondary_heading'=>'About collections words','secondary_body'=>'Collections words here, long enough to be a section of its own.','text_align'=>'left']],
  ],
  'exhibitions'=>[
    ['type'=>'Text','props'=>['id'=>'e0','hidden'=>false,'heading'=>'Exhibitions intro words','body'=>'Intro words about showing the work.']],
    ['type'=>'Text','props'=>['id'=>'e1','hidden'=>false,'heading'=>'Solo exhibitions','body'=>"- 2026 · Open Ground — Harbor Gallery, Oslo.\n- 2024 · Low Tide — Pier Room, Lisbon.\n\nA note about the solo shows."]],
    ['type'=>'Text','props'=>['id'=>'e2','hidden'=>false,'heading'=>'Group exhibitions','body'=>"- 2025 · Second Light — North Hall, Berlin.\n\nA note about the group shows."]],
    ['type'=>'FeaturedWorks','props'=>['id'=>'e3','hidden'=>false,'heading'=>'Exhibitions works words','selection'=>'recent','artwork_ids'=>[]]],
  ],
  'press'=>[
    ['type'=>'PressQuote','props'=>['id'=>'p1','hidden'=>false,'quote'=>'Press quote words here.','publication'=>'Press Quarterly','author'=>'Press Author','date'=>'March 2026']],
    ['type'=>'PressCoverage','props'=>['id'=>'p2','hidden'=>false,'publication'=>'Review Weekly','date'=>'May 2025','format'=>'Review','title'=>'Review title words','summary'=>'Review summary words.','link_label'=>'Read the review','url'=>'https://example.com/review']],
    ['type'=>'PressMentions','props'=>['id'=>'p3','hidden'=>false,'heading'=>'Also written about words','mentions'=>['First mention words','Second mention words']]],
    ['type'=>'PressKit','props'=>['id'=>'p4','hidden'=>false,'heading'=>'Press kit words','description'=>'Press kit description words.','link_label'=>'Download the kit','url'=>'https://example.com/kit']],
  ],
  'contact'=>[
    ['type'=>'Text','props'=>['id'=>'c1','hidden'=>false,'heading'=>'Studio location words','body'=>'Studio location address words.']],
    ['type'=>'ContactInvitation','props'=>['id'=>'c2','hidden'=>false,'heading'=>'Contact invitation words','body'=>'Contact invitation body words.']],
  ],
];
// The words the renderer is allowed to show besides what the artist wrote: the email address the artist typed in Settings, shown as its own link text.
$email='alex@example.com';
$workWords=['First work title','Second work title','2025','2024'];
$fieldNames=['heading','secondary_heading','body','secondary_body','quote','publication','author','date','format','title','summary','link_label','description','mentions'];
function words_of(array $nodes,array $fields):array
{
    $out=[];
    foreach($nodes as $node)foreach($node['props'] as $key=>$value){
        if(!in_array($key,$fields,true))continue;
        foreach((array)$value as $text)if(is_string($text))foreach(preg_split('/\R+/u',$text)?:[] as $line){$line=trim(preg_replace('/^[-*•]\s+/u','',trim($line)));if($line!=='')$out[]=$line;}
    }
    return $out;
}
function plain(string $text):string{$text=html_entity_decode($text,ENT_QUOTES|ENT_HTML5,'UTF-8');$text=str_replace(["\u{2018}","\u{2019}","\u{201C}","\u{201D}","\u{00A0}"],["'","'",'"','"',' '],$text);return mb_strtolower(trim((string)preg_replace('/\s+/u',' ',$text)));}
/** The words on the page, one entry for each piece of text, taken from the page's own frame (the part the artist's words go in). */
function page_words(string $html):array
{
    if(!preg_match('~<main\b[^>]*>(.*?)</main>~s',$html,$m))throw new RuntimeException('The page has no frame for the artist\'s words.');
    $doc=new DOMDocument();$previous=libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="frame">'.$m[1].'</div>');libxml_clear_errors();libxml_use_internal_errors($previous);
    $words=[];$walk=function(DOMNode $node)use(&$walk,&$words):void{
        foreach($node->childNodes as $child){
            if($child instanceof DOMText){$text=plain($child->textContent);if($text!=='')$words[]=$text;}
            elseif($child instanceof DOMElement&&!in_array($child->tagName,['script','style','svg'],true))$walk($child);
        }
    };
    $walk($doc->getElementById('frame'));return $words;
}
function page_html(array $settings,array $nav,array $pages,string $screen):string
{
    $content=['schema_version'=>1,'settings'=>$settings,'navigation'=>$nav,'pages'=>$pages];
    $site=['studio_id'=>1,'slug'=>'artist-one','revision'=>1,'is_online'=>true,'draft'=>$content,'published'=>$content];
    $studio=['id'=>1,'name'=>'Alex Rowan','slug'=>'artist-one','status'=>'active','account_kind'=>'artist','display_name'=>'Alex Rowan'];
    ob_start();microsite_render_public($site,$studio,$screen,false);return (string)ob_get_clean();
}
$nav=[['page'=>'work','label'=>'Work','visible'=>true],['page'=>'about','label'=>'About','visible'=>true],['page'=>'exhibitions','label'=>'Exhibitions','visible'=>true],['page'=>'press','label'=>'Press','visible'=>true],['page'=>'contact','label'=>'Contact','visible'=>true]];
function pages_with(array $written,array $layouts):array
{
    $pages=[];foreach($written as $screen=>$nodes)$pages[$screen]=['root'=>['props'=>['layout'=>$layouts[$screen]??'']],'content'=>$nodes];return $pages;
}
/** Everything on the page that the artist did not write. */
function foreign_words(string $html,array $written,string $screen,string $email,array $fields):array
{
    $source=array_map('plain',array_merge(words_of($written[$screen],$fields),[$email],$GLOBALS['workWords']));$foreign=[];
    foreach(page_words($html) as $words){$found=false;foreach($source as $line)if($line!==''&&(str_contains($line,$words)||str_contains($words,$line)))$found=true;if(!$found)$foreign[]=$words;}
    return $foreign;
}
function missing_words(string $html,array $written,string $screen,array $fields):array
{
    $page=implode(' ',page_words($html));$missing=[];
    foreach(words_of($written[$screen],$fields) as $line)if(!str_contains($page,plain($line)))$missing[]=$line;
    return $missing;
}

$presets=microsite_design_presets();$table=microsite_design_layouts();
check(count($presets)>=5&&array_keys($presets)===array_keys($table)||array_diff(array_keys($presets),array_keys($table))===[],'every design is in the table of pages each design starts with');
$rules=json_decode((string)file_get_contents($root.'/public/assets/microsite-layout-rules.json'),true,16,JSON_THROW_ON_ERROR);

foreach($presets as $design=>$preset){
    $layouts=$table[$design]??[];
    check(array_keys($layouts)===$SCREENS,$design.': the design has its own page for every screen');
    $settings=array_replace(microsite_settings_defaults([]),$preset['settings'],['public_email'=>$email,'public_email_visible'=>true,'contact_socials'=>false,'social_links'=>[]]);
    foreach($SCREENS as $screen){
        $layout=$layouts[$screen];$label=$design.' / '.$screen.' ('.$layout.')';
        check(in_array($layout,microsite_layout_ids(),true),$label.': the saved page may use it');
        check(isset($rules[$layout])&&isset($rules[$layout]['text_align'],$rules[$layout]['position'],$rules[$layout]['image_width']),$label.': Reset knows how to lay its sections out');
        $html=page_html($settings,$nav,pages_with($written,$layouts),$screen);
        check(str_contains($html,'artist-layout-'.$layout),$label.': the page wears its own layout');
        check(!str_contains($html,'artist-exhibition-record')&&!str_contains($html,'artist-contact-inquiry')&&!str_contains($html,'artist-text-secondary'),$label.': no rule moves the artist\'s words into another arrangement');
        $missing=missing_words($html,$written,$screen,$fieldNames);
        check($missing===[],$label.': every word the artist wrote is on the page'.($missing?' — missing: '.implode(' | ',$missing):''));
        $foreign=foreign_words($html,$written,$screen,$email,$fieldNames);
        check($foreign===[],$label.': nothing the artist did not write is on the page'.($foreign?' — added: '.implode(' | ',$foreign):''));
    }
}

// The check itself works: a page from before designs had pages of their own, with its words moved around, is caught.
$legacyCaught=0;
foreach($presets as $design=>$preset){
    if(microsite_design_stylesheets($design)===[])continue;
    $settings=array_replace(microsite_settings_defaults([]),$preset['settings'],['public_email'=>$email,'public_email_visible'=>true,'contact_socials'=>false,'social_links'=>[]]);
    foreach($SCREENS as $screen){
        $html=page_html($settings,$nav,pages_with($written,array_fill_keys($SCREENS,'')),$screen);
        if(foreign_words($html,$written,$screen,$email,$fieldNames)!==[]||str_contains($html,'artist-text-secondary'))$legacyCaught++;
    }
}
check($legacyCaught>=2,'the check catches words that a design moves or adds on the older pages ('.$legacyCaught.' found)');

// A design's own pages are saved and published like any other layout, and an unknown name is still refused.
microsite_ensure_schema($pdo);
foreach($table as $design=>$layouts){
    foreach($SCREENS as $screen){
        $draft=microsite_default_draft(['artist_name'=>'Real Artist','artwork_ids'=>[]]);
        $draft['pages'][$screen]['root']['props']['layout']=$layouts[$screen];
        $saved=microsite_validate_draft($pdo,1,$draft);
        check(($saved['pages'][$screen]['root']['props']['layout']??'')===$layouts[$screen],$design.' / '.$screen.': the page saves with its own layout');
    }
}
$draft=microsite_default_draft(['artist_name'=>'Real Artist','artwork_ids'=>[]]);$draft['pages']['about']['root']['props']['layout']='no-such-page-design';
rejects(fn()=>microsite_validate_draft($pdo,1,$draft),'a layout name nobody made is still refused');

// A design with a stylesheet of its own: the website loads one file, the editor loads a copy made from it, and both are in the repository.
foreach(array_keys($presets) as $design){
    $sheets=microsite_design_stylesheets($design);if($sheets===[])continue;
    check(count($sheets)===2&&is_file($root.'/public/'.$sheets[0])&&is_file($root.'/public/'.$sheets[1]),$design.': the website and editor stylesheets both exist');
    $settings=array_replace(microsite_settings_defaults([]),$presets[$design]['settings']);
    check(str_contains(page_html($settings,$nav,pages_with($written,$table[$design]),'about'),$sheets[0]),$design.': the website page loads its stylesheet');
}
echo "PASS: every design's own page shows what the artist wrote, as written, and nothing else.\n";
