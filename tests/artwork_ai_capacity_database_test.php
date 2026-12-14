<?php
declare(strict_types=1);
// AI writing capacity guard: at most four drafts at once, slots always freed, refusals and service failures never use the artist's allowance.
// Disposable, local-only fixture. Never contacts an AI provider.
if(PHP_SAPI!=='cli')exit;
define('STUDIO_OPS',true);const APP_VERSION='artwork-ai-local-proof';
$root=dirname(__DIR__);
function public_path(string $path=''):string{return dirname(__DIR__).'/public/'.ltrim($path,'/');}
function db():PDO{return $GLOBALS['pdo'];}
function config(string $key,mixed $default=null):mixed{return $default;}
function audit_event(string $event,?int $userId=null,?int $studioId=null,array $data=[]):void{}
require $root.'/public/app/schema.php';
require $root.'/public/app/platform.php';
require $root.'/public/app/artworks.php';
require $root.'/public/app/record.php';
require $root.'/public/app/ai.php';
function check(bool $passed,string $name):void{if(!$passed)throw new RuntimeException('FAIL: '.$name);echo 'PASS: '.$name."\n";}
function rejects(callable $call,string $name):void{try{$call();}catch(InvalidArgumentException $e){echo 'PASS: '.$name."\n";return;}throw new RuntimeException('FAIL: '.$name);}
$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3311);
if(!in_array($port,[3311,3306],true))throw new RuntimeException('Use the disposable local MySQL server.');
$dbName='studio_ops_artwork_ai_capacity_test';$password=getenv('STUDIO_TEST_DB_PASSWORD');
$password=$password===false?'root':$password;
$server=new PDO("mysql:host=127.0.0.1;port=$port;charset=utf8mb4",'root',$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS $dbName");$server->exec("CREATE DATABASE $dbName CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo=new PDO("mysql:host=127.0.0.1;port=$port;dbname=$dbName;charset=utf8mb4",'root',$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
// A real session, started before any output so the command line behaves like a web request.
$sessionDir=sys_get_temp_dir().'/artwork-ai-capacity-sessions-'.bin2hex(random_bytes(4));mkdir($sessionDir,0700);
ini_set('session.use_cookies','0');ini_set('session.cache_limiter','');session_save_path($sessionDir);
session_id(bin2hex(random_bytes(16)));session_start();$_SESSION['kept']='yes';
function client_ip():string{return '127.0.0.1';}
$migrated=false;
migrate($pdo);
$pdo->prepare("INSERT INTO users (email,password_hash,display_name,status,created_at,updated_at) VALUES (?,?,?,'active',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute(['capacity@example.test',password_hash('Local-capacity-review-2026',PASSWORD_DEFAULT),'Capacity local review']);
$userId=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO studios (owner_user_id,name,slug,country_code,currency_code,status,created_at,updated_at) VALUES (?,'Capacity Local Review','capacity-local','US','USD','active',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute([$userId]);
$studioId=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO studio_memberships (studio_id,user_id,role,status,created_at,updated_at) VALUES (?,?,'owner','active',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute([$studioId,$userId]);
$user=['id'=>$userId,'studio_id'=>$studioId,'account_kind'=>'artist','studio_role'=>'owner','currency_code'=>'USD'];
$artworks=[];
foreach(['Quiet Signal','Loud Signal'] as $n=>$title){
    $id=create_artwork_record($user,['title'=>$title,'category'=>'Painting','year_created'=>2026,'height'=>'24','width'=>'30','depth'=>'2','dimension_unit'=>'in','medium_materials'=>'Acrylic on canvas','price'=>'1250','concept_note'=>'Interruption and the difficulty of finding a quiet moment, number '.$n.'.','edition_text'=>'Unique','weight'=>'4','weight_unit'=>'lb'],[]);
    $dir=public_path("uploads/$studioId/$id");if(!is_dir($dir))mkdir($dir,0755,true);
    $path="uploads/$studioId/$id/ai-fixture.webp";copy(__DIR__.'/fixtures/test-images/test-image-5.webp',public_path($path));$size=getimagesize(public_path($path));
    $pdo->prepare('INSERT INTO artwork_images (artwork_id,image_role,sort_order,storage_path,original_name,mime_type,size_bytes,pixel_width,pixel_height,is_public,created_at) VALUES (?,?,?,?,?,?,?,?,?,1,UTC_TIMESTAMP())')->execute([$id,'primary',0,$path,'main.webp','image/webp',filesize(public_path($path)),$size[0],$size[1]]);
    $artworks[]=$id;
}
[$artA,$artB]=$artworks;
$output=validate_ai_completion_output(['catalog_caption'=>'Angular shapes overlap against a warm, pale ground, with dark lines separating bright color and quieter open space.',
 'public_description'=>'Dark lines divide a field of overlapping forms, holding areas of saturated color against a quieter background. The composition moves between dense marks and passages with room to breathe.',
 'keywords'=>['layered forms','color','abstract painting','line','contrast'],'slug'=>'quiet-signal','seo_title'=>'Quiet Signal | Painting',
 'seo_description'=>'A painting of layered forms and contrasting areas of color, with an artist note about interruption and finding quiet.',
 'visual_interpretation'=>'The main image shows overlapping forms and dark linear divisions. Material, dimensions, weight and intended meaning cannot be established from this image alone.',
 'readiness_checks'=>[],'warnings'=>[]]);
$calls=0;
$good=static function(array $request,string $key)use(&$calls,$output):array{$calls++;return ['output'=>$output,'response_id'=>'fixture','input_tokens'=>2000,'output_tokens'=>800,'reasoning_tokens'=>0,'cost_microusd'=>5100];};
$timeout=static function():array{throw new ArtworkAiProviderFailure('provider_timeout','Simulated timeout');};
$unknown=static function():array{throw new RuntimeException('Simulated unknown failure');};
putenv('STUDIO_ARTWORK_AI_ENABLED=1');putenv('STUDIO_ARTWORK_AI_API_KEY=local-fixture-never-sent');putenv('STUDIO_ARTWORK_AI_MONTHLY_LIMIT=300');putenv('STUDIO_ARTWORK_AI_MONTHLY_BUDGET_USD=50');putenv('STUDIO_ARTWORK_AI_TOTAL_BUDGET_USD=100');
$slots=static fn():int=>(int)$pdo->query('SELECT COUNT(*) FROM artwork_ai_slots')->fetchColumn();
$drafts=static fn():int=>(int)$pdo->query('SELECT COUNT(*) FROM artwork_ai_drafts')->fetchColumn();
$key=static fn():string=>bin2hex(random_bytes(16));
$fill=static function(int $n,string $expires='DATE_ADD(UTC_TIMESTAMP(),INTERVAL 60 SECOND)')use($pdo):void{for($i=0;$i<$n;$i++)$pdo->exec("INSERT INTO artwork_ai_slots (slot_token,started_at,expires_at) VALUES ('".bin2hex(random_bytes(16))."',UTC_TIMESTAMP(),$expires)");};

check(ARTWORK_AI_MAX_RUNNING===4&&ARTWORK_AI_TIMEOUT_SECONDS<60&&ARTWORK_AI_SLOT_SECONDS>ARTWORK_AI_TIMEOUT_SECONDS+ARTWORK_AI_CONNECT_SECONDS,'four at once; timeout shorter than before; a slot outlives the longest wait');

// Slot released after success.
$id1=artwork_ai_request($user,$artA,$key(),true,$good);
check($id1>0&&$slots()===0&&$calls===1,'slot released after a successful draft');

// Slot released after a service failure and after an unknown failure.
rejects(fn()=>artwork_ai_request($user,$artB,$key(),true,$timeout),'timed-out draft reports a calm failure');
check($slots()===0,'slot released after a timeout');
rejects(fn()=>artwork_ai_request($user,$artB,$key(),true,$unknown),'unknown failure reports a calm failure');
check($slots()===0,'slot released after an unknown failure');

// Four running: the fifth is turned away before any draft is recorded or the writing service is contacted.
$fill(3);
$before=$drafts();$callsBefore=$calls;
$inner=null;
$holder=static function(array $request,string $k)use(&$inner,$user,$artB,$key,$good,$slots):array{
    // While this draft runs it holds the fourth slot; a fifth request must be refused.
    $GLOBALS['slotsWhileRunning']=$slots();
    try{artwork_ai_request($user,$artB,$key(),true,$good);$inner='accepted';}catch(ArtworkAiBusyException $e){$inner=$e->getMessage();}
    return ['output'=>$GLOBALS['output'],'response_id'=>'fixture','input_tokens'=>2000,'output_tokens'=>800,'reasoning_tokens'=>0,'cost_microusd'=>5100];
};
$GLOBALS['output']=$output;
artwork_ai_request($user,$artB,$key(),true,$holder);
check($GLOBALS['slotsWhileRunning']===4,'a running draft holds one of the four slots');
check($inner==='Lots of artists are writing right now. Try again in a moment. This did not use one of your drafts.','fifth request gets the calm busy message');
check($calls===$callsBefore&&$drafts()===$before+1,'the refused request recorded no draft and never contacted the writing service');
check($slots()===3,'only the running draft gave its slot back');
$pdo->exec('DELETE FROM artwork_ai_slots');

// Refusal leaves the allowance exactly as it was.
$pdo->exec('DELETE FROM artwork_ai_drafts');
putenv('STUDIO_ARTWORK_AI_MONTHLY_LIMIT=1');
$fill(4);
$countBefore=$drafts();
$busy=null;try{artwork_ai_request($user,$artB,$key(),true,$good);}catch(ArtworkAiBusyException $e){$busy=$e;}
check($busy instanceof InvalidArgumentException&&$drafts()===$countBefore&&$slots()===4,'refusal does not count against the allowance and does not touch the slots');
check((int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE event_type='".ARTWORK_AI_BUSY_EVENT."'")->fetchColumn()>=2,'each refusal is noted in the activity log for the owner alert');
$pdo->exec('DELETE FROM artwork_ai_slots');
// With the app free again the artist can still use their only draft.
$id2=artwork_ai_request($user,$artA,$key(),true,$good);
check($id2>0,'after a refusal the artist still has their draft');
putenv('STUDIO_ARTWORK_AI_MONTHLY_LIMIT=300');

// Crash safe: slots left behind by dead requests expire on their own.
$fill(4,'DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND)');
check(artwork_ai_request($user,$artB,$key(),true,$good)>0&&$slots()===0,'expired slots from crashed requests never block anyone');

// Allowance: service failures are free, unknown failures still count, refusals never count.
$pdo->exec("DELETE FROM artwork_ai_drafts");
putenv('STUDIO_ARTWORK_AI_MONTHLY_LIMIT=1');
rejects(fn()=>artwork_ai_request($user,$artB,$key(),true,$timeout),'first attempt times out');
check(artwork_ai_request($user,$artB,$key(),true,$good)>0,'a timed-out draft did not use the artist\'s only draft');
rejects(fn()=>artwork_ai_request($user,$artA,$key(),true,$good),'that one successful draft now fills the allowance');
$pdo->exec("DELETE FROM artwork_ai_drafts");
rejects(fn()=>artwork_ai_request($user,$artB,$key(),true,$unknown),'unknown failure');
rejects(fn()=>artwork_ai_request($user,$artB,$key(),true,$good),'an unknown failure still counts (cautious default)');
check((int)$pdo->query("SELECT reserved_microusd FROM artwork_ai_drafts WHERE status='failed' LIMIT 1")->fetchColumn()===50000,'the money reservation is kept for every failure');
$pdo->exec("DELETE FROM artwork_ai_drafts");
// A request that died mid-way (still "running" after ten minutes) stops counting.
$k=$key();
$pdo->prepare("INSERT INTO artwork_ai_drafts (studio_id,artwork_id,requested_by_user_id,request_key,input_hash,source_hash,primary_image_hash,model,status,reserved_microusd,consent_version,created_at) VALUES (?,?,?,?,?,?,?,'x','running',50000,'x',DATE_SUB(UTC_TIMESTAMP(),INTERVAL 11 MINUTE))")
    ->execute([$studioId,$artB,$userId,$k,str_repeat('a',64),str_repeat('b',64),str_repeat('c',64)]);
check(artwork_ai_request($user,$artA,$key(),true,$good)>0,'a draft stuck "running" for over ten minutes does not use the allowance');
$pdo->exec("DELETE FROM artwork_ai_drafts");
$pdo->prepare("INSERT INTO artwork_ai_drafts (studio_id,artwork_id,requested_by_user_id,request_key,input_hash,source_hash,primary_image_hash,model,status,reserved_microusd,consent_version,created_at) VALUES (?,?,?,?,?,?,?,'x','running',50000,'x',UTC_TIMESTAMP())")
    ->execute([$studioId,$artB,$userId,$key(),str_repeat('a',64),str_repeat('b',64),str_repeat('c',64)]);
rejects(fn()=>artwork_ai_request($user,$artA,$key(),true,$good),'a draft running right now does use the allowance');
putenv('STUDIO_ARTWORK_AI_MONTHLY_LIMIT=300');$pdo->exec("DELETE FROM artwork_ai_drafts");

// The artist's session is unlocked while the writing service works, then reopened for the result message.
$during=null;
$watch=static function(array $request,string $k)use(&$during,$output):array{$during=session_status();return ['output'=>$output,'response_id'=>'fixture','input_tokens'=>2000,'output_tokens'=>800,'reasoning_tokens'=>0,'cost_microusd'=>5100];};
artwork_ai_request($user,$artA,$key(),true,$watch);
check($during===PHP_SESSION_NONE,'session lock is released while the writing service works');
check(session_status()===PHP_SESSION_ACTIVE&&($_SESSION['kept']??'')==='yes','session is reopened afterwards with its contents');
$_SESSION['flash'][]=['type'=>'success','message'=>'still works'];check(($_SESSION['flash'][0]['message']??'')==='still works','the result message can be shown after the draft');
$during=null;
rejects(fn()=>artwork_ai_request($user,$artB,$key(),true,static function():array{$GLOBALS['during']=session_status();throw new ArtworkAiProviderFailure('provider_timeout','x');}),'failed draft with a session');
check($during===PHP_SESSION_NONE&&session_status()===PHP_SESSION_ACTIVE,'session is also reopened after a failed draft');
session_write_close();array_map('unlink',glob($sessionDir.'/*')?:[]);rmdir($sessionDir);
check($slots()===0,'no slot left behind at the end');
echo "AI writing capacity guard test passed.\n";
