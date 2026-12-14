<?php
declare(strict_types=1);
// Reset option (owner rule, 5 Oct 2026). Every pre-made design says, in ONE table, which page it starts each screen with.
// The Templates list of every screen of every design offers that page first, so a visitor who ruins a page can return to it.
// Pictures and words never change. Nothing here names a particular design's layout, so a design can be given better pages later.
define('STUDIO_OPS',true);
$pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
function db():PDO{return $GLOBALS['pdo'];}
function current_user():?array{return null;}
function config(string $key,mixed $fallback=null):mixed{return $key==='app_key'?str_repeat('fixture-',8):$fallback;}
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
require __DIR__.'/../public/app/microsite_data.php';
require __DIR__.'/../public/app/microsite_public.php';
require __DIR__.'/../public/app/microsite_admin.php';
$root=dirname(__DIR__);
$screens=['home','about','exhibitions','press','contact'];
$rules=json_decode((string)file_get_contents($root.'/public/assets/microsite-layout-rules.json'),true,32,JSON_THROW_ON_ERROR);
$functionBody=static function(string $source,string $name):string{
    $start=strpos($source,'function '.$name.'(');if($start===false)return '';
    $next=strpos($source,"\nfunction ",$start+10);return substr($source,$start,$next===false?null:$next-$start);
};

// 1. One table, complete for every design in the chooser.
$table=microsite_design_layouts();$designs=array_keys(microsite_design_presets());
check(count(array_diff($designs,array_keys($table)))===0&&count(array_diff(array_keys($table),$designs))===0,'the table has a starting page for every design in the chooser and no design that is not in the chooser');
foreach($table as $key=>$pages){
    check(!array_diff($screens,array_keys($pages))&&!array_diff(array_keys($pages),$screens),"$key says what its Home, About, Exhibitions, Press and Contact start with");
    foreach($pages as $screen=>$layout)check(is_string($layout)&&isset($rules[$layout]),"$key / $screen starts with a page layout the editor and the website both know");
    check(microsite_design_layouts($key)===$pages,"asking for $key alone gives the same pages");
}
check(microsite_design_layouts('not-a-design')===[],'an unknown design has no starting pages');

// 2. Choosing a design applies exactly that table, and only changes the arrangement, never the words or pictures.
$arrangement=['position','text_align','text_layout','image_width','image_align'];
$wordsOnly=static function(array $page)use($arrangement):array{
    return array_map(static fn($node)=>['type'=>$node['type'],'props'=>array_diff_key($node['props'],array_flip($arrangement))],$page['content']);
};
$base=microsite_default_draft(['artist_name'=>'Real Artist','artwork_ids'=>[]]);
foreach($designs as $key){
    $result=microsite_apply_design_layouts($pdo,1,['draft'=>$base,'published'=>null],$base,$key);
    foreach($screens as $screen){
        if(!isset($base['pages'][$screen]))continue;
        check(($result['pages'][$screen]['root']['props']['layout']??null)===$table[$key][$screen],"choosing $key gives $screen the page its table names");
        check($wordsOnly($result['pages'][$screen])===$wordsOnly($base['pages'][$screen]),"choosing $key leaves every picture and every word on $screen as it was");
        check(isset($result['pages'][$screen]['root']['props']['template_original']),"choosing $key keeps the artist's own layout from before, so it can still be restored on $screen");
    }
}

// 3. The editor receives the design and its table, from the same function, and the Templates list shows the Reset card first.
$adminSource=(string)file_get_contents($root.'/public/app/microsite_admin.php');
$apply=$functionBody($adminSource,'microsite_apply_design_layouts');
check(str_contains($apply,'microsite_design_layouts()'),'saving a design reads the table');
check(!str_contains($apply,"'about'=>")&&!str_contains($apply,"'home'=>")&&!str_contains($apply,'array_fill_keys'),'the save keeps no second copy of the pages each design starts with');
check(str_contains($adminSource,"'design'=>['key'=>\$designKey,'name'=>microsite_design_presets()[\$designKey]['name'],'layouts'=>microsite_design_layouts(\$designKey)]"),'the editor is told which design the website uses and which page that design starts each screen with');
$editor=(string)file_get_contents($root.'/frontend/microsite/editor.jsx');
check(str_contains($editor,'design={boot.design}'),'the Templates list receives the design');
$templates=(string)file_get_contents($root.'/frontend/microsite/page-templates.jsx');
check(str_contains($templates,'designReset(page,design)')&&str_contains($templates,'className="ms-template-reset"'),'the Templates list draws the Reset card');
check(strpos($templates,'ms-template-reset')<strpos($templates,'choices.map('),'the Reset card comes before every other layout');
check(str_contains($templates,'Preview your layout from before templates')&&str_contains($templates,'ms-template-restore'),'the older way back, to the layout from before templates, is still offered');
$model=(string)file_get_contents($root.'/frontend/microsite/page-templates.mjs');
check(str_contains($model,'Back to the page this design was made with. Your pictures and words stay.'),'the Reset card says what it does in plain words');
$bundle=(string)file_get_contents($root.'/public/assets/microsite-editor.js');
check(str_contains($bundle,'ms-template-reset')&&str_contains($bundle,'Back to the page this design was made with'),'the built editor includes the Reset card');
check(str_contains((string)file_get_contents($root.'/public/assets/microsite-editor.css'),'.ms-template-reset'),'the built editor styles the Reset card');
echo "PASS: every design offers its own page as Reset on every screen, and Reset keeps your pictures and words.\n";
