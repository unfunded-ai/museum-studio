<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
require __DIR__.'/../public/app/microsite_data.php';
require __DIR__.'/../public/app/microsite_public.php';
function h(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function ok(bool $v,string $s):void{if(!$v)throw new RuntimeException($s);echo "PASS $s\n";}
/** A studio that never loaded the sample studio, with the built-in default website. */
$studio=['id'=>7,'display_name'=>'Carmen Lee','name'=>'Carmen Lee Studio'];
$draft=microsite_default_draft(['artist_name'=>'Carmen Lee']);
$public=sample_website_public_snapshot($draft,$studio,false);
$text=json_encode($public['pages'],JSON_UNESCAPED_UNICODE);
foreach(['rewards a second look','Example Arts Review','Sample Writer','March 2026','Inside Carmen Lee','fictional sample entry','Example Journal','Sample Quarterly','Add a public link'] as $needle)
 ok(!str_contains($text,$needle),"default Press example is not public: $needle");
foreach($public['pages']['press']['content'] as $node)ok(!empty($node['props']['hidden']),"empty default Press section {$node['type']} is not shown publicly");
ok($public['pages']['contact']['content']===$draft['pages']['contact']['content'],'default Contact invitation unchanged');
ok($draft['pages']['press']['content'][0]['props']['quote']==='Carmen Lee makes work that rewards a second look.','the editor still holds the example');
// The artist's own words are published as before.
$own=$draft;$own['pages']['press']['content'][0]['props']=array_replace($own['pages']['press']['content'][0]['props'],['quote'=>'My own sentence about the work.','publication'=>'Harbor Paper','author'=>'Jo Writer','date'=>'May 2026']);
$own['pages']['press']['content'][1]['props']=array_replace($own['pages']['press']['content'][1]['props'],['title'=>'My own feature','summary'=>'My own summary.','publication'=>'Harbor Paper']);
$text=json_encode(sample_website_public_snapshot($own,$studio,false)['pages']['press'],JSON_UNESCAPED_UNICODE);
foreach(['My own sentence about the work.','Harbor Paper','Jo Writer','My own feature','My own summary.'] as $needle)ok(str_contains($text,$needle),"own Press text is public: $needle");
foreach(['rewards a second look','Example Arts Review','Sample Writer','fictional sample entry','Example Journal','Add a public link'] as $needle)ok(!str_contains($text,$needle),"example still not public beside own text: $needle");
// The artist changed their name after the page was made: the old-name example lines still stay private.
$renamed=['id'=>7,'display_name'=>'C. Lee','name'=>'C. Lee Studio'];
$text=json_encode(sample_website_public_snapshot($draft,$renamed,false)['pages']['press'],JSON_UNESCAPED_UNICODE);
foreach(['rewards a second look','Inside Carmen Lee','Example Arts Review'] as $needle)ok(!str_contains($text,$needle),"example stays private after a name change: $needle");
// A real piece with its own publication keeps its title, even one that reads like the example.
$real=$draft;$real['pages']['press']['content'][1]['props']=array_replace($real['pages']['press']['content'][1]['props'],['publication'=>'Harbor Paper','title'=>"Inside Carmen Lee's studio",'summary'=>'A visit.']);
ok(str_contains(json_encode(sample_website_public_snapshot($real,$studio,false)['pages']['press'],JSON_UNESCAPED_UNICODE),"Inside Carmen Lee's studio"),'a real piece with its own publication keeps its title');
echo "Default examples stay private.\n";
