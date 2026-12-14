<?php
declare(strict_types=1);
// Disposable, local-only integration fixture. Never contacts an AI provider.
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
$dbName='studio_ops_artwork_ai_safety_test';$password=getenv('STUDIO_TEST_DB_PASSWORD');
$password=$password===false?'root':$password;
$server=new PDO("mysql:host=127.0.0.1;port=$port;charset=utf8mb4",'root',$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS $dbName");$server->exec("CREATE DATABASE $dbName CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo=new PDO("mysql:host=127.0.0.1;port=$port;dbname=$dbName;charset=utf8mb4",'root',$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
migrate($pdo);
$pdo->prepare("INSERT INTO users (email,password_hash,display_name,status,created_at,updated_at) VALUES (?,?,?,'active',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute(['artwork-ai@example.test',password_hash('Local-artwork-review-2026',PASSWORD_DEFAULT),'Artwork AI local review']);
$userId=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO studios (owner_user_id,name,slug,country_code,currency_code,status,created_at,updated_at) VALUES (?,'Artwork AI Local Review','artwork-ai-local','US','USD','active',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute([$userId]);
$studioId=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO studio_memberships (studio_id,user_id,role,status,created_at,updated_at) VALUES (?,?,'owner','active',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute([$studioId,$userId]);
$user=['id'=>$userId,'studio_id'=>$studioId,'account_kind'=>'artist','studio_role'=>'owner','currency_code'=>'USD'];
$input=['title'=>'Quiet Signal — keep EXACTLY','category'=>'Painting','year_created'=>2026,'height'=>'24','width'=>'30','depth'=>'2','dimension_unit'=>'in','medium_materials'=>'Acrylic on canvas','price'=>'1250','concept_note'=>'Interruption and the difficulty of finding a quiet moment.','edition_text'=>'Unique','weight'=>'4','weight_unit'=>'lb'];
$artworkId=create_artwork_record($user,$input,[]);
$dir=public_path("uploads/$studioId/$artworkId");if(!is_dir($dir))mkdir($dir,0755,true);
foreach(['test-image-5.webp','test-image-6.webp'] as $index=>$sample){
    $path="uploads/$studioId/$artworkId/ai-fixture-$index.webp";copy(__DIR__.'/fixtures/test-images/'.$sample,public_path($path));$size=getimagesize(public_path($path));
    $pdo->prepare('INSERT INTO artwork_images (artwork_id,image_role,sort_order,storage_path,original_name,mime_type,size_bytes,pixel_width,pixel_height,is_public,created_at) VALUES (?,?,?,?,?,?,?,?,?,1,UTC_TIMESTAMP())')->execute([$artworkId,$index?'additional':'primary',$index,$path,$index?'ADDITIONAL_PRIVATE_CANARY.webp':'main.webp','image/webp',filesize(public_path($path)),$size[0],$size[1]]);
}
$artwork=get_artwork($studioId,$artworkId);$image=artwork_ai_primary_image($artwork);$payload=artwork_ai_request_payload($artwork,$image);
$encoded=json_encode($payload);
check(substr_count($encoded,'"type":"input_image"')===1&&!str_contains($encoded,'ADDITIONAL_PRIVATE_CANARY')&&!str_contains($encoded,'inventory_id')&&!str_contains($encoded,'125000'),'one main image only; no inventory, price or additional-image metadata sent');
check($image['width']<=1024&&$image['height']<=1024&&hash_file('sha256',public_path($artwork['images'][0]['storage_path']))===$image['sha256'],'bounded image copy; original unchanged');
check($payload['store']===false&&$payload['text']['format']['strict']===true,'provider storage disabled and strict editorial schema');
$output=['catalog_caption'=>'Angular shapes overlap against a warm, pale ground, with dark lines separating areas of bright colour and quieter open space.',
 'public_description'=>'Dark lines divide a field of overlapping forms, holding areas of saturated colour against a quieter background. The composition moves between dense marks and passages with room to breathe.'."\n\n".'The artist describes the work as a response to interruption and the difficulty of finding a quiet moment. The visible shifts in pace give that note a concrete setting without resolving it into a single story.',
 'keywords'=>['layered forms','colour','abstract painting','line','contrast'],'slug'=>'quiet-signal',
 'seo_title'=>'Quiet Signal: keep EXACTLY | Painting','seo_description'=>'A painting of layered forms and contrasting areas of colour, with an artist note about interruption and finding quiet.',
 'visual_interpretation'=>'The main image shows overlapping forms and dark linear divisions. Material, dimensions, weight and intended meaning cannot be established from this image alone.',
 'readiness_checks'=>['Check the description against the main image.','Confirm the artwork facts before publishing.'],'warnings'=>[]];
$output=validate_ai_completion_output($output);$calls=0;
$provider=static function(array $request,string $key)use(&$calls,$output):array{$calls++;return ['output'=>$output,'response_id'=>'fixture-response','input_tokens'=>2000,'output_tokens'=>800,'reasoning_tokens'=>0,'cost_microusd'=>5100];};
putenv('STUDIO_ARTWORK_AI_ENABLED=1');putenv('STUDIO_ARTWORK_AI_API_KEY=local-fixture-never-sent');putenv('STUDIO_ARTWORK_AI_MONTHLY_LIMIT=20');putenv('STUDIO_ARTWORK_AI_MONTHLY_BUDGET_USD=1');putenv('STUDIO_ARTWORK_AI_TOTAL_BUDGET_USD=1');
rejects(fn()=>artwork_ai_request($user,$artworkId,str_repeat('1',32),false,$provider),'consent enforced before provider call');
rejects(fn()=>artwork_ai_request(array_replace($user,['account_kind'=>'gallery']),$artworkId,str_repeat('1',32),true,$provider),'Gallery blocked');
$before=get_artwork($studioId,$artworkId);
$draftId=artwork_ai_request($user,$artworkId,str_repeat('1',32),true,$provider);
check($before===get_artwork($studioId,$artworkId),'generation leaves every artwork field unchanged');
check($draftId===artwork_ai_request($user,$artworkId,str_repeat('1',32),true,$provider)&&$draftId===artwork_ai_request($user,$artworkId,str_repeat('2',32),true,$provider)&&$calls===1,'replayed request and identical input reuse the paid result');
rejects(fn()=>artwork_ai_apply($user,$artworkId,$draftId,['use_fields'=>['title'],'reviewed'=>'1','draft_title'=>'Wrong']),'factual-field injection rejected');
rejects(fn()=>artwork_ai_apply($user,$artworkId,$draftId,['use_fields'=>['public_description'],'draft_public_description'=>'Text']),'artist review required');
foreach(['catalog_caption'=>250,'public_description'=>1000] as $field=>$max){
    record_validate_public_writing([$field=>str_repeat('é',$max)]);
    rejects(fn()=>record_validate_public_writing([$field=>str_repeat('é',$max+1)]),'manual '.$field.' limit enforced');
    rejects(fn()=>artwork_ai_apply($user,$artworkId,$draftId,['reviewed'=>'1','use_fields'=>[$field],'draft_'.$field=>str_repeat('é',$max+1)]),'review '.$field.' limit enforced');
}
check(get_artwork($studioId,$artworkId)===$before,'overlong writing did not change the saved artwork');
rejects(fn()=>artwork_ai_apply(array_replace($user,['studio_id'=>999999]),$artworkId,$draftId,['reviewed'=>'1','use_fields'=>['catalog_caption'],'draft_catalog_caption'=>'Text']),'cross-studio draft inaccessible');
$posted=['reviewed'=>'1','use_fields'=>array_keys(ARTWORK_AI_FIELDS)];
foreach(ARTWORK_AI_FIELDS as $field=>$label)$posted['draft_'.$field]=is_array($output[$field])?implode($field==='keywords'?', ':"\n",$output[$field]):$output[$field];
artwork_ai_apply($user,$artworkId,$draftId,$posted);
$applied=get_artwork($studioId,$artworkId);
foreach(['title','height','width','medium_materials','weight','price_minor','edition_text','availability_status','inventory_id','record_status','slug'] as $field)check($applied[$field]===$before[$field],'protected '.$field);
check($applied['public_description']===$output['public_description']&&$applied['ai_status']==='reviewed','reviewed writing persisted');
check((int)$pdo->query('SELECT COUNT(*) FROM artwork_revisions')->fetchColumn()===1,'previous writing recoverable in History');
artwork_ai_apply($user,$artworkId,$draftId,$posted);
check((int)$pdo->query('SELECT COUNT(*) FROM artwork_revisions')->fetchColumn()===1,'applying the same draft twice does not duplicate history');
$pdo->prepare("UPDATE artworks SET record_status='published',public_site_visible=1 WHERE id=?")->execute([$artworkId]);
$published=get_artwork($studioId,$artworkId);$next=artwork_ai_request($user,$artworkId,str_repeat('3',32),true,$provider);
check($published===get_artwork($studioId,$artworkId),'rerun never changes published writing');
$pdo->prepare("UPDATE artworks SET public_description='Concurrent artist edit' WHERE id=?")->execute([$artworkId]);
rejects(fn()=>artwork_ai_apply($user,$artworkId,$next,$posted),'concurrent edit protected from stale draft');
artwork_ai_discard($user,$artworkId,$next);
$failure=static function():array{throw new RuntimeException('Simulated ambiguous timeout');};
rejects(fn()=>artwork_ai_request($user,$artworkId,str_repeat('4',32),true,$failure),'provider failure preserves saved artwork');
check((int)$pdo->query("SELECT reserved_microusd FROM artwork_ai_drafts WHERE request_key='".str_repeat('4',32)."'")->fetchColumn()===50000,'ambiguous timeout retains conservative cost reservation');
putenv('STUDIO_ARTWORK_AI_MONTHLY_BUDGET_USD=0.10');
rejects(fn()=>artwork_ai_request($user,$artworkId,str_repeat('5',32),true,$provider),'global budget stops a request before provider call');
putenv('STUDIO_ARTWORK_AI_MONTHLY_BUDGET_USD=1');putenv('STUDIO_ARTWORK_AI_MONTHLY_LIMIT=3');
rejects(fn()=>artwork_ai_request($user,$artworkId,str_repeat('5',32),true,$provider),'monthly studio quota enforced');
putenv('STUDIO_ARTWORK_AI_MONTHLY_LIMIT=20');putenv('STUDIO_ARTWORK_AI_TOTAL_BUDGET_USD=0.10');
rejects(fn()=>artwork_ai_request($user,$artworkId,str_repeat('5',32),true,$provider),'all-time cap prevents monthly reset from expanding approved test budget');
putenv('STUDIO_ARTWORK_AI_TOTAL_BUDGET_USD=1');
putenv('STUDIO_ARTWORK_AI_MONTHLY_LIMIT=20');
$pdo->prepare("UPDATE artworks SET record_status='draft',public_site_visible=0,public_description=NULL,concept_note='Interruption and the difficulty of finding a quiet moment.' WHERE id=?")->execute([$artworkId]);
$reviewId=artwork_ai_request($user,$artworkId,str_repeat('6',32),true,$provider);
check((int)$reviewId>0,'review fixture ready for browser pass');
echo json_encode(['fixture'=>'LOCAL SIMULATED OUTPUT — not external AI evidence','studio_id'=>$studioId,'artwork_id'=>$artworkId,'draft_id'=>$reviewId,'database'=>$dbName],JSON_THROW_ON_ERROR)."\n";
