<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
function h(mixed $s):string{return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
require __DIR__.'/../public/app/microsite_public.php';
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function rejects(callable $f):void{try{$f();}catch(InvalidArgumentException $e){return;}throw new RuntimeException('Unsafe links accepted');}
$body="🎨 Read lookbook & more\n\n• Visit the studio\n\n";
$links=[['start'=>7,'end'=>15,'url'=>'https://example.com/book?one=1&two=2'],['start'=>25,'end'=>30,'url'=>'https://example.com/studio']];
check(microsite_text_links($links,$body)===$links,'Unicode ranges preserve URLs');
ob_start();microsite_public_paragraphs($body,$links);$html=ob_get_clean();
check(str_contains($html,'href="https://example.com/book?one=1&amp;two=2"')&&str_contains($html,'target="_blank" rel="noopener noreferrer" title="Opens in a new tab">lookbook</a>'),'Escaped public link opens separately from the preview');
check(str_contains($html,'<ul class="artist-bullets">')&&str_contains($html,'artist-text-space'),'Bullets and trailing spacing preserved');
foreach(['javascript:alert(1)','data:text/html,Hi','//example.com','https://a:b@example.com',"https://example.com/\nx",'https://example.com/\\evil'] as $url)rejects(fn()=>microsite_text_links([['start'=>7,'end'=>14,'url'=>$url]],$body));
foreach([[['start'=>-1,'end'=>3,'url'=>'https://example.com']],[['start'=>7,'end'=>999,'url'=>'https://example.com']],[['start'=>0,'end'=>24,'url'=>'https://example.com']],[...$links,$links[0]]] as $bad)rejects(fn()=>microsite_text_links($bad,$body));
ob_start();microsite_public_paragraphs('<script>alert(1)</script> & "words"',[['start'=>0,'end'=>8,'url'=>'javascript:alert(1)']]);$unsafe=ob_get_clean();
check(!str_contains($unsafe,'<script>')&&!str_contains($unsafe,'href='),'Renderer defensively escapes untrusted text and discards unsafe links');
echo "PASS public text links, escaping, URL/range validation and spacing\n";
