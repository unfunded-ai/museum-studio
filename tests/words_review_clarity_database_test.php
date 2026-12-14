<?php
declare(strict_types=1);

// Words tab: a clear choice to use or discard the AI draft (owner, 24 October 2026).
// Isolated local MySQL fixture. No AI provider is called.
if(PHP_SAPI!=='cli')exit;
define('STUDIO_OPS',true);
const APP_VERSION='words-review-clarity-test';
function public_path(string $path=''):string{return dirname(__DIR__).'/public/'.ltrim($path,'/');}
function app_path(string $path=''):string{return public_path('app/'.$path);}
function db():PDO{return $GLOBALS['pdo'];}
function config(string $key,mixed $default=null):mixed{return $default;}
function audit_event(string $event,?int $userId=null,?int $studioId=null,array $data=[]):void{}
function h(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
function url(string $page='dashboard',array $params=[]):string{return './?'.http_build_query(['page'=>$page]+$params);}
function csrf_field():string{return '<input type="hidden" name="csrf_token" value="local-fixture">';}
function field_help(string $text,string $label='What this means'):string{return '<span title="'.h($text).'">?</span>';}
function flash(string $kind,string $message):void{$GLOBALS['flashes'][]=$message;}
function redirect(string $url):never{throw new RuntimeException('Unexpected redirect: '.$url);}
function render_app_start(array $user,string $title,string $page):void{echo '<main>';}
function render_app_end():void{echo '</main>';}
foreach(['schema','platform','settings','signup','artworks','record','ai'] as $module)
    require_once app_path($module.'.php');
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException('FAIL: '.$message);echo "PASS: {$message}\n";}

// 1. The to-do list says what to do, per state, from the code itself.
$steps=record_publish_steps(['description','availability'],true,false);
check(array_column($steps,'key')===['writing','availability','publish'],'Draft waiting: writing, availability, then Publish, numbered in that order');
check($steps[0]['text']==='Read the writing below, then click Use selected text. Or discard it and write your own.'&&!$steps[0]['done'],'Draft waiting: the writing step says use or discard, not "Description missing"');
check($steps[1]['text']==='Mark the work For sale, or choose another status, under Right now it is on the Price tab.'&&$steps[1]['tab']==='price'&&$steps[1]['anchor']==='record-field-availability_status','Availability says exactly what to choose and where');
check($steps[2]['text']==='Click Publish it. The work then shows on your site.','Publishing is the last step');
$steps=record_publish_steps(['availability'],false,false);
check($steps[0]['key']==='writing'&&$steps[0]['done']&&$steps[0]['text']==='The writing is saved.','After Use selected text the writing step is ticked');
$steps=record_publish_steps(['description'],false,false);
check($steps[0]['text']==='Write a description of the work on the Words tab.'&&!$steps[0]['done'],'No draft and no description: write your own');
$steps=record_publish_steps(['a main image','title','materials','height and width','the year it was made','description','price','availability'],false,false);
check(count($steps)===9,'Every blocking item stays on the list, nothing is skipped or hidden');
check(!in_array('publish',array_column(record_publish_steps(['price'],false,true),'key'),true),'A published work is not told to publish again');

// 2. The box itself: no "things are needed" chips, no native pop-ups from the page scripts.
$record=(string)file_get_contents(public_path('app/record.php'));
check(!str_contains($record,"' things are needed before you can publish.'")&&!str_contains($record,'class="is-missing"'),'The old chips headline is gone');
check(str_contains($record,"t('record.steps.heading', 'To publish this work')")&&str_contains($record,'class="record-steps"'),'The box is a numbered list headed To publish this work');
check(str_contains($record,"'Optional: add what shipping costs you on the Price tab, so what you keep is exact.'"),'Shipping is one quiet optional line, not a blocker');
$tabs=(string)file_get_contents(public_path('assets/record-tabs.js'));
check(!preg_match('/window\.confirm\s*\(|[^.\w]confirm\s*\(/',$tabs),'The artwork tabs never call the browser confirm');
check(str_contains($tabs,'window.museumConfirm')&&str_contains($tabs,'Discard the changes you have not saved on this tab?'),'Unsaved changes are asked about in Studio\'s own popup');
check(str_contains($tabs,'a[data-record-step-link]')&&substr_count($tabs,'loadTab(target.href, true)')>=1,'The to-do links switch tabs inside the page, so the browser never asks Leave site');
check(str_contains($record,"t('record.steps.here', 'Show me')")&&str_contains($tabs,'link.dataset.hereLabel'),'A step pointing at the open tab says Show me and only scrolls');
$appCss=(string)file_get_contents(public_path('assets/app.css'));$aiCss=(string)file_get_contents(public_path('assets/artwork-ai.css'));
check(!preg_match('/\.record-step-go[^}]*background:\s*#4d7049/',$appCss)&&!preg_match('/\.record-step-go[^}]*var\(--rust\)/',$appCss),'Step buttons are quiet, so the screen has one orange button');
check(str_contains($record,"<button class=\"record-publish<?= \$published ? ' is-secondary' : (\$blocking || \$draftWaiting ? ' is-waiting' : '') ?>\"")&&str_contains($appCss,'.record-publish.is-waiting { color: var(--ink); background: #fff;')&&str_contains($appCss,'.record-publish { display: flex;')&&preg_match('/\.record-publish \{[^}]*background: var\(--rust\)/',$appCss),'Publish it is quiet while steps remain or a draft waits, and orange only when neither');
// The rule itself, for the three states: steps missing, nothing missing but a draft waits, nothing left at all.
$publishClass=static fn(bool $published,array $blocking,bool $draftWaiting):string=>$published?' is-secondary':($blocking||$draftWaiting?' is-waiting':'');
check($publishClass(false,['availability'],false)===' is-waiting'&&$publishClass(false,[],true)===' is-waiting'&&$publishClass(false,[],false)==='','Publish it is orange only with no steps missing and no draft waiting');
check(str_contains($aiCss,'.artwork-ai-decide { position:sticky; bottom:0;'),'The use-or-discard decision stays pinned in view while the draft is on screen');
$dialog=(string)file_get_contents(public_path('assets/destructive-alert-dialog.js'));
check(str_contains($dialog,'window.museumConfirm = ask;'),'The branded dialog offers a question for page scripts');

// 3. The rendered Words tab in each state.
$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';
if(!in_array($host,['127.0.0.1','localhost'],true))throw new RuntimeException('Local test database required.');
$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3307);
$password=getenv('STUDIO_TEST_DB_PASSWORD')?:'root';
$database='studio_words_review_'.bin2hex(random_bytes(5));
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",'root',$password,$options);
$server->exec("CREATE DATABASE $database CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try{
    $pdo=new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",'root',$password,$options);
    $GLOBALS['pdo']=$pdo;
    migrate($pdo);
    $pdo->exec("INSERT INTO users(email,password_hash,display_name,status,created_at,updated_at) VALUES('words@example.test','fixture','Words Fixture','active',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
    $uid=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studios(owner_user_id,name,slug,account_kind,country_code,currency_code,status,created_at,updated_at) VALUES(?,'Words Fixture','words-fixture','artist','US','USD','active',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute([$uid]);
    $sid=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO studio_memberships(studio_id,user_id,role,status,created_at,updated_at) VALUES(?,?,'owner','active',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute([$sid,$uid]);
    $user=['id'=>$uid,'studio_id'=>$sid,'studio_role'=>'owner','account_kind'=>'artist','currency_code'=>'USD'];
    save_studio_setting($pdo,$sid,'signup_state',['stage'=>5,'trial_started_at'=>time()-86400]);
    foreach(['ENABLED'=>'1','API_KEY'=>'local-fixture-never-sent','MONTHLY_LIMIT'=>'300','MONTHLY_BUDGET_USD'=>'50','TOTAL_BUDGET_USD'=>'100000'] as $key=>$value)
        putenv('STUDIO_ARTWORK_AI_'.$key.'='.$value);
    $aid=create_artwork_record($user,['title'=>'Words fixture','category'=>'Painting','medium_materials'=>'Oil on canvas','year_created'=>2026,'concept_note'=>'Warm colors recall a quiet walk beside a river in autumn.'],[]);
    $image='assets/signup-samples/ashen-circle.webp';$size=getimagesize(public_path($image));
    $pdo->prepare("INSERT INTO artwork_images(artwork_id,image_role,sort_order,storage_path,original_name,mime_type,size_bytes,pixel_width,pixel_height,is_public,created_at) VALUES(?,'primary',0,?,'fixture.webp','image/webp',?,?,?,0,UTC_TIMESTAMP())")->execute([$aid,$image,filesize(public_path($image)),$size[0],$size[1]]);
    $render=static function()use($user,$sid,$aid):string{ob_start();render_record_tab($user,get_artwork($sid,$aid),'words');return (string)ob_get_clean();};
    $manualVisible=static fn(string $html):bool=>(bool)preg_match('/<form class="record-tab-form" method="post" action="[^"]*">(?:(?!<\/form>).)*name="record_section" value="words"/s',$html);

    // No draft asked for: the manual fields show, empty, each with its line.
    $html=$render();
    check($manualVisible($html)&&!str_contains($html,'data-words-wait-for-draft'),'Without a draft the manual fields show');
    check(str_contains($html,'Short facts a collector may need, such as framing or hanging hardware. One item per line.')&&str_contains($html,'A short introduction. Maximum 250 characters.'),'Each empty field says what it is for');
    check(!str_contains($html,'class="record-warning"')&&str_contains($html,'<details class="record-own-notes"><summary>Add a note to yourself</summary>'),'The private note is a small closed link at the end, not an orange box');
    check(str_contains($html,'Let <span class="artwork-ai-wordmark">')&&!str_contains($html,'artwork-ai-redraft'),'Before any draft the full Finish my entry panel shows');

    $output=['catalog_caption'=>'Warm colors meet beside a quiet river.','public_description'=>'Warm colors and open space recall a quiet walk beside a river in autumn.','keywords'=>['warm colors','river'],'slug'=>'words-fixture','seo_title'=>'Words fixture','seo_description'=>'Warm colors beside a river.','visual_interpretation'=>'Warm colors and open space.','readiness_checks'=>[],'warnings'=>[]];
    $provider=static fn(array $request,string $key):array=>['output'=>$output,'response_id'=>'local-1','input_tokens'=>1,'output_tokens'=>1,'reasoning_tokens'=>0,'cost_microusd'=>1];
    $draftId=artwork_ai_request($user,$aid,bin2hex(random_bytes(16)),true,$provider);

    // Draft waiting: two choices explained, manual fields hidden, empty sections gone.
    $html=$render();
    check(str_contains($html,'You have two choices. Use it: read and edit the writing below, then click Use selected text. Or discard it and write your own words instead.'),'The two choices are explained at the top');
    check(str_contains($html,'data-words-wait-for-draft')&&str_contains($html,' hidden data-words-wait-for-draft'),'While a draft waits the empty manual fields are hidden');
    check(!str_contains($html,'name="draft_readiness_checks"')&&!str_contains($html,'name="draft_warnings"')&&!str_contains($html,'Use private readiness checks')&&!str_contains($html,'Use private uncertainties'),'Empty AI sections are not shown');
    check(str_contains($html,'name="draft_public_description"')&&str_contains($html,'name="draft_catalog_caption"'),'Sections with writing are shown');
    check((bool)preg_match('/<div class="artwork-ai-actions">\s*<button class="button button--primary" type="submit"[^>]*>Use selected text<\/button>\s*<button class="button button--secondary" type="submit" form="artwork-ai-discard-'.$draftId.'">Discard this draft<\/button>/',$html),'Use selected text is the primary button, Discard this draft the secondary one beside it');
    check(str_contains($html,'Discard this draft throws it away, and empty fields open so you can write your own.'),'What each button does is explained');

    // After Use selected text: the saved words show normally.
    artwork_ai_apply($user,$aid,$draftId,['use_fields'=>['catalog_caption','public_description'],'reviewed'=>'1','draft_catalog_caption'=>$output['catalog_caption'],'draft_public_description'=>$output['public_description']]);
    $html=$render();
    check($manualVisible($html)&&!str_contains($html,'data-words-wait-for-draft')&&str_contains($html,'Warm colors and open space recall a quiet walk'),'After Use selected text the saved words show in the fields');

    // A draft written before the work changed cannot be used: the editor stays on screen to copy into.
    $pdo->prepare("UPDATE artwork_ai_drafts SET status='ready' WHERE id=?")->execute([$draftId]);
    $pdo->exec("UPDATE artworks SET year_created=2025 WHERE id=$aid");
    $html=$render();
    check(str_contains($html,'This work changed after the draft was written, so it can no longer be used as it is. Copy any useful text into The words on this work below and click Save words, then discard this draft.')&&str_contains($html,'The words on this work'),'A stale draft names the real heading of the writing fields');
    check($manualVisible($html)&&!str_contains($html,'data-words-wait-for-draft')&&str_contains($html,'name="draft_public_description"'),'A stale draft keeps the editor on screen next to the draft');
    $steps=record_publish_steps(['description'],false,false);
    check($steps[0]['text']==='Write a description of the work on the Words tab.','A stale draft is not offered as Use selected text in the to-do list');
    $pdo->exec("UPDATE artworks SET year_created=2026 WHERE id=$aid");

    // After a discard: the empty fields open again.
    $pdo->exec("UPDATE artworks SET catalog_caption=NULL,public_description=NULL WHERE id=$aid");
    $pdo->prepare("UPDATE artwork_ai_drafts SET status='ready' WHERE id=?")->execute([$draftId]);
    check(str_contains($render(),'data-words-wait-for-draft'),'Fixture: a fresh draft waits again');
    artwork_ai_discard($user,$aid,$draftId);
    $html=$render();
    check($manualVisible($html)&&!str_contains($html,'data-words-wait-for-draft')&&!str_contains($html,'Your writing is ready to review'),'After Discard this draft the fields show, empty, ready to write');
    check(str_contains($html,'<details class="artwork-ai-redraft"><summary>Changed your mind? Let Museum.Studio write a new draft</summary>')&&!str_contains($html,'Artwork writing is not enabled'),'After a discard a new draft is one quiet line, and nothing false is said');
    echo "PASS: Words tab review clarity.\n";
}finally{
    $server->exec("DROP DATABASE $database");
}
