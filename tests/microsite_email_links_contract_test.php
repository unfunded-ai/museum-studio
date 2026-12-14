<?php
declare(strict_types=1);
// Email links (owner rule, 5 Oct 2026): any words on any page can link to an email address, with the same Insert link box as every other
// link. A mailto: link is saved, published and shown like a web link, but it opens the visitor's email program, never a new tab.
// Press and press-kit addresses stay https only. The editor test (microsite_email_links_test.mjs) reads the same cases.
define('STUDIO_OPS',true);
$pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
function db():PDO{return $GLOBALS['pdo'];}
function current_user():?array{return null;}
function config(string $key,mixed $fallback=null):mixed{return $key==='app_key'?str_repeat('fixture-',8):$fallback;}
function h(mixed $s):string{return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
function rejects(callable $f,string $label):void{try{$f();}catch(InvalidArgumentException $e){echo "PASS: $label\n";return;}throw new RuntimeException($label);}
require __DIR__.'/../public/app/microsite_data.php';
require __DIR__.'/../public/app/microsite_public.php';
$cases=json_decode((string)file_get_contents(__DIR__.'/fixtures/email-link-cases.json'),true,16,JSON_THROW_ON_ERROR);
$body="Write to me at the studio any time.\n";

// 1. The same cases as the editor: what the editor stores, the server accepts; what the editor refuses, the server refuses.
foreach($cases['accepted'] as $case){
    check(microsite_email_link_url($case['stored'])&&microsite_text_link_target($case['stored']),'accepted as saved: '.$case['stored']);
    check(microsite_text_links([['start'=>0,'end'=>5,'url'=>$case['stored']]],$body)===[['start'=>0,'end'=>5,'url'=>$case['stored']]],'a link to '.$case['stored'].' is kept exactly');
}
foreach($cases['rejected'] as $input){
    check(!microsite_email_link_url($input),'not an email link: '.json_encode($input));
    rejects(fn()=>microsite_text_links([['start'=>0,'end'=>5,'url'=>$input]],$body),'the save refuses '.json_encode($input));
}
foreach($cases['web_still_works'] as $case)check(microsite_text_link_url($case['stored']),'web address still accepted: '.$case['stored']);
foreach($cases['still_refused'] as $url)rejects(fn()=>microsite_text_links([['start'=>0,'end'=>5,'url'=>$url]],$body),'still refused: '.$url);

// 2. Email links appear on the public page as ordinary links that open the email program, in the same words the artist chose.
$links=[['start'=>0,'end'=>8,'url'=>'mailto:alex@example.com'],['start'=>22,'end'=>28,'url'=>'https://example.com/studio']];
ob_start();microsite_public_paragraphs($body,$links);$html=ob_get_clean();
check(str_contains($html,'<a class="artist-inline-link" href="mailto:alex@example.com">Write to</a>'),'an email link is a plain link to the address, with no new tab');
check(!str_contains(substr($html,0,strpos($html,'</a>')),'target='),'an email link does not ask for a new tab');
check(str_contains($html,'href="https://example.com/studio" target="_blank" rel="noopener noreferrer" title="Opens in a new tab">'),'a web link still opens in a new tab');
ob_start();microsite_public_paragraphs('Mail me',[['start'=>0,'end'=>4,'url'=>'mailto:alex@example.com?bcc=x@example.com']]);$unsafe=ob_get_clean();
check(!str_contains($unsafe,'href='),'an unsafe email link is dropped when drawing the page');

// 3. A whole page saves with an email link in its words, and the same page is refused with an unsafe one.
microsite_ensure_schema($pdo);
$draft=microsite_default_draft(['artist_name'=>'Real Artist','artwork_ids'=>[]]);
$draft['pages']['home']['content'][0]['props']['body']='Write to me at the studio.';
$draft['pages']['home']['content'][0]['props']['body_links']=[['start'=>0,'end'=>8,'url'=>'mailto:alex@example.com']];
$saved=microsite_validate_draft($pdo,1,$draft);
check($saved['pages']['home']['content'][0]['props']['body_links']===[['start'=>0,'end'=>8,'url'=>'mailto:alex@example.com']],'a page with an email link in its words saves');
$draft['pages']['home']['content'][0]['props']['body_links']=[['start'=>0,'end'=>8,'url'=>'javascript:alert(1)']];
rejects(fn()=>microsite_validate_draft($pdo,1,$draft),'a page with an unsafe link is refused');

// 4. Press and press-kit addresses stay https only: the email rule is for the artist's own words.
check(microsite_public_https_url('mailto:alex@example.com')===null,'a press link cannot be an email link');
check(microsite_public_https_url('https://example.com/review')==='https://example.com/review','a press link can still be https');
$press=microsite_default_draft(['artist_name'=>'Real Artist','artwork_ids'=>[]]);
$press['pages']['press']['content'][0]['props']['url']='mailto:alex@example.com';
rejects(fn()=>microsite_validate_draft($pdo,1,$press),'the press source link refuses an email address');

// 5. The Insert link box tells people how.
$dialog=(string)file_get_contents(dirname(__DIR__).'/frontend/microsite/link-dialog.jsx');
check(str_contains($dialog,'mailto:you@example.com')&&str_contains($dialog,'For an email link, type mailto:'),'the Insert link box says how to make an email link');
check(str_contains((string)file_get_contents(dirname(__DIR__).'/public/assets/microsite-editor.js'),'For an email link, type mailto:'),'the built editor includes it');
echo "PASS: email links work in any words, and nothing else about links changed.\n";
