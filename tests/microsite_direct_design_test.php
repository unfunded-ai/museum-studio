<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
$pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
function db():PDO{return $GLOBALS['pdo'];}
function current_user():?array{return $GLOBALS['viewer']??null;}
function config(string $key,mixed $fallback=null):mixed{return $key==='app_key'?str_repeat('fixture-',8):$fallback;}
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
require __DIR__.'/../public/app/microsite_data.php';
require __DIR__.'/../public/app/microsite_public.php';
require __DIR__.'/../public/app/microsite_admin.php';
$pdo->exec("CREATE TABLE studios(id INTEGER PRIMARY KEY,status TEXT,account_kind TEXT);CREATE TABLE users(id INTEGER PRIMARY KEY,status TEXT);CREATE TABLE studio_memberships(studio_id INTEGER,user_id INTEGER,role TEXT,status TEXT);INSERT INTO studios VALUES(1,'active','artist'),(2,'active','artist'),(3,'active','gallery');INSERT INTO users VALUES(11,'active'),(22,'active');INSERT INTO studio_memberships VALUES(1,11,'owner','active'),(2,22,'owner','active')");
microsite_ensure_schema($pdo);
$published=microsite_default_draft();$published['settings']['accent']='#334433';$published['settings']['button_style']='pill';
$draft=$published;$draft['settings']['accent']='#a43824';$draft['settings']['button_style']='outlined';
$insert=$pdo->prepare('INSERT INTO microsite_sites(studio_id,slug,revision,draft_json,published_json,created_at,updated_at) VALUES(?,?,?,?,?,?,?)');
$insert->execute([1,'first-artist',1,json_encode($draft),json_encode($published),'now','now']);$insert->execute([2,'second-artist',1,json_encode($draft),null,'now','now']);
$studio=['id'=>1,'slug'=>'studio-one','status'=>'active','account_kind'=>'artist'];
$reset=static function(?array $viewer=null,array $query=[]):void{$GLOBALS['microsite_public_context']=null;$GLOBALS['viewer']=$viewer;$_GET=$query;};
$reset();microsite_attach_public_design($studio);$c=microsite_public_context();check($c['snapshot']['settings']['accent']==='#334433'&&!$c['preview'],'Direct visitor links use published design, never the different draft');
$reset(['id'=>11,'studio_id'=>1]);microsite_attach_public_design($studio,true);$c=microsite_public_context();check($c['snapshot']['settings']['accent']==='#a43824'&&$c['snapshot']['settings']['button_style']==='outlined'&&$c['preview'],'Your Works owner preview uses changed saved Site Design');check(microsite_verify_preview($c['site'],$c['token'],microsite_preview_secret(),time()),'Owner preview navigation has a valid site-bound preview token');
$reset(['id'=>22,'studio_id'=>2]);microsite_attach_public_design($studio,true);check(!microsite_public_context()['preview'],'Another artist cannot obtain draft design');
$reset();microsite_attach_public_design(['id'=>3,'account_kind'=>'gallery']+$studio);check(microsite_public_context()===null,'Gallery product never receives Studio microsite design');
$second=['id'=>2,'slug'=>'studio-two']+$studio;$reset();microsite_attach_public_design($second);check(microsite_public_context()===null,'Unpublished site never supplies draft design to visitors');
$reset(['id'=>22,'studio_id'=>2]);microsite_attach_public_design($second,true);check(microsite_public_context()['preview'],'Owner can preview Site Design before first publication');
$reset();microsite_set_public_context(microsite_get($pdo,1),$studio,true,'existing-unsaved-context');microsite_attach_public_design($studio);check(microsite_public_context()['token']==='existing-unsaved-context','Explicit authorized website preview retains its own snapshot');
$reset();microsite_attach_public_design(['id'=>99,'slug'=>'no-site']+$studio);check(microsite_public_context()===null,'Artist without a microsite retains existing display');
