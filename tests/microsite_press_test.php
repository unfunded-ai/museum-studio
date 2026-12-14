<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
require __DIR__.'/../public/app/microsite_data.php';
require __DIR__.'/../public/app/microsite_public.php';
function h(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function ok(bool $v,string $s):void{if(!$v)throw new RuntimeException($s);echo "PASS $s\n";}
function invalid(callable $f,string $s):void{try{$f();}catch(InvalidArgumentException $e){echo "PASS $s\n";return;}throw new RuntimeException($s);}
$pdo=new PDO('sqlite::memory:');
$draft=microsite_default_draft(['artist_name'=>'Carmen Lee']);
ok(count($draft['pages'])===5&&array_column($draft['navigation'],'page')===['work','about','exhibitions','press','contact'],'five editable pages, five stable navigation destinations');
ok($draft['navigation'][3]['visible']===true,'new studio Press visible');
$legacy=$draft;unset($legacy['pages']['press']);array_splice($legacy['navigation'],3,1);$legacy['navigation'][1]['label']='Press';$bytes=microsite_json($legacy);
$normalized=microsite_normalize_snapshot($legacy);ok(microsite_json($legacy)===$bytes,'read normalization leaves input bytes unchanged');
ok($normalized['navigation'][3]['visible']===false,'legacy Press hidden');
microsite_validate_draft($pdo,1,$normalized);ok(true,'legacy custom Press menu remains saveable');
foreach(['PressQuote','PressCoverage','PressKit'] as $type){
 $index=array_search($type,array_column($draft['pages']['press']['content'],'type'));
 foreach(['','https://example.test/press.pdf?x=1&y=2'] as $url){$d=$draft;$d['pages']['press']['content'][$index]['props']['url']=$url;microsite_validate_draft($pdo,1,$d);ok(true,"$type accepts empty or valid HTTPS");}
 foreach(['http://example.test','https://user:pass@example.test/a','https:///bad','javascript:alert(1)','https://example.test/ bad',[],42] as $url){$d=$draft;$d['pages']['press']['content'][$index]['props']['url']=$url;invalid(fn()=>microsite_validate_draft($pdo,1,$d),"$type rejects unsafe/invalid destination");}
}
foreach($draft['pages']['press']['content'] as $node){foreach($node['props'] as $field=>$value){if(in_array($field,['id','hidden','url','mentions']))continue;$d=$draft;$i=array_search($node['type'],array_column($d['pages']['press']['content'],'type'));$d['pages']['press']['content'][$i]['props'][$field]='<script>alert(1)</script>';invalid(fn()=>microsite_validate_draft($pdo,1,$d),$node['type'].' rejects HTML in '.$field);}}
$d=$draft;$d['pages']['press']['content'][2]['props']['mentions']=array_fill(0,41,'Journal');invalid(fn()=>microsite_validate_draft($pdo,1,$d),'mention count bounded');
$d=$draft;$d['pages']['press']['content'][2]['props']['mentions']=[str_repeat('x',121)];invalid(fn()=>microsite_validate_draft($pdo,1,$d),'mention length bounded');
$package=json_decode(file_get_contents(__DIR__.'/../public/app/signup-samples.json'),true,64,JSON_THROW_ON_ERROR);ok($package['website_version']===4,'sample version 4');
foreach(['PressQuote','PressCoverage','PressKit'] as $type){
 $node=$draft['pages']['press']['content'][array_search($type,array_column($draft['pages']['press']['content'],'type'))];
 foreach(['','http://example.test','https://u:p@example.test','https:///bad','javascript:alert(1)','https://example.test/a?x=1&y=2'] as $url){
  $node['props']['url']=$url;ob_start();microsite_render_block($node,1);$html=ob_get_clean();
  $valid=$url==='https://example.test/a?x=1&y=2';ok(str_contains($html,'<a ')===$valid,"$type public action only for valid HTTPS");
  if($valid)ok(str_contains($html,'target="_blank" rel="noopener noreferrer"')&&str_contains($html,'x=1&amp;y=2'),"$type safe new tab and escaped URL");
 }
}
echo "Press contracts passed.\n";
