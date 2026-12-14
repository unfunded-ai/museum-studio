<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
define('STUDIO_OPS', true);
define('APP_VERSION', 'microsite-data-test');
$module=__DIR__.'/../public/app/microsite_data.php';
$moduleSource=is_file($module)?(string)file_get_contents($module):'';
if (is_file($module)) require $module;
require_once __DIR__.'/../public/app/microsite_domains.php';
function check(bool $ok,string $label):void { if(!$ok)throw new RuntimeException('FAIL: '.$label); echo "PASS: $label\n"; }
check(function_exists('microsite_ensure_schema'),'microsite storage API exists');
check(str_contains($moduleSource,"apply_versioned_migration(\$pdo,'0023_microsite_site_status'")&&str_contains($moduleSource,'ADD COLUMN IF NOT EXISTS is_online')&&str_contains($moduleSource,'published_json IS NOT NULL AND is_online=0'),'whole-site status uses a rerunnable MySQL migration and idempotent legacy backfill');
function rejects(callable $fn,string $label):void { try{$fn();}catch(InvalidArgumentException|RuntimeException $e){echo "PASS: $label\n";return;}throw new RuntimeException('FAIL: '.$label); }
/** Schedules a real SQL write at the vulnerable post-UPDATE read boundary. */
class MicrositeRacePDO extends PDO {
    public bool $failPublication=false;
    public ?Closure $scheduledWrite=null;
    private bool $afterUpdate=false;
    public function prepare(string $query,array $options=[]):PDOStatement|false {
        if($this->failPublication && str_starts_with($query,'INSERT INTO microsite_versions'))throw new RuntimeException('Simulated publication-history write failure.');
        if($this->afterUpdate && str_starts_with($query,'SELECT * FROM microsite_sites')) $this->runScheduledWrite();
        if($this->scheduledWrite && str_starts_with($query,'UPDATE microsite_sites SET draft_json=')) $this->afterUpdate=true;
        return parent::prepare($query,$options);
    }
    public function runScheduledWrite():void {$fn=$this->scheduledWrite;$this->scheduledWrite=null;$this->afterUpdate=false;if($fn)$fn($this);}
}
$driver=$argv[1]??'sqlite';
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
if($driver==='mysql'){
 $port=(int)(getenv('STUDIO_TEST_DB_PORT')?:59118); $password=getenv('STUDIO_TEST_DB_PASSWORD');$password=$password===false?'root':$password;
 $server=new MicrositeRacePDO("mysql:host=127.0.0.1;port=$port;charset=utf8mb4",'root',$password,$options);
 $database='microsite_data_test_'.bin2hex(random_bytes(4));$server->exec("CREATE DATABASE $database CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
 $pdo=new MicrositeRacePDO("mysql:host=127.0.0.1;port=$port;dbname=$database;charset=utf8mb4",'root',$password,$options);
 register_shutdown_function(function()use($server,$database){$server->exec("DROP DATABASE $database");});
}else{$pdo=new MicrositeRacePDO('sqlite::memory:',null,null,$options);}
$auto=$driver==='mysql'?'BIGINT PRIMARY KEY AUTO_INCREMENT':'INTEGER PRIMARY KEY AUTOINCREMENT';
$pdo->exec("CREATE TABLE studios(id $auto,slug VARCHAR(160),status VARCHAR(20),account_kind VARCHAR(20) DEFAULT 'artist',owner_user_id BIGINT,name VARCHAR(160),country_code VARCHAR(2),currency_code VARCHAR(3),created_at VARCHAR(30),updated_at VARCHAR(30))");
$pdo->exec("CREATE TABLE users(id $auto,status VARCHAR(20),email VARCHAR(254) UNIQUE,password_hash VARCHAR(255),display_name VARCHAR(120),created_at VARCHAR(30),updated_at VARCHAR(30))");
$pdo->exec("CREATE TABLE studio_memberships(studio_id BIGINT,user_id BIGINT,role VARCHAR(30),status VARCHAR(20),version INT,created_at VARCHAR(30),updated_at VARCHAR(30))");
$pdo->exec("CREATE TABLE artworks(id BIGINT PRIMARY KEY,studio_id BIGINT,record_status VARCHAR(20),public_site_visible INT,catalogue_status VARCHAR(20),is_sample INTEGER NOT NULL DEFAULT 0,deleted_at VARCHAR(30) NULL)");
$pdo->exec("CREATE TABLE studio_settings(studio_id BIGINT,setting_key VARCHAR(120),setting_value TEXT)");
$pdo->exec("INSERT INTO studios(id,slug,status,account_kind) VALUES(1,'artist-one','active','artist'),(2,'artist-two','active','artist'),(3,'gallery-three','active','gallery')");
$pdo->exec("INSERT INTO users(id,status) VALUES(11,'active'),(22,'active'),(33,'active')");
$pdo->exec("INSERT INTO studio_memberships(studio_id,user_id,role,status) VALUES(1,11,'owner','active'),(2,22,'owner','active'),(3,33,'owner','active')");
$pdo->exec("INSERT INTO artworks(id,studio_id,record_status,public_site_visible,catalogue_status) VALUES(101,1,'published',1,'active'),(102,1,'draft',0,'active'),(201,2,'published',1,'active')");
microsite_ensure_schema($pdo);microsite_ensure_schema($pdo);
$s=microsite_ensure($pdo,1,['artist_name'=>'Real Artist','artwork_ids'=>[101]]);$two=microsite_ensure($pdo,2);
check($s['slug']==='realartist','initial website address joins the artist name without hyphens or internal studio suffix');
check($two['slug']==='artisttwo','fallback address also omits hyphens');
check(microsite_ensure($pdo,1,['artist_name'=>'Changed Name'])['slug']==='realartist','existing address remains unchanged');
check($s['published']===null && $s['is_online']===false && $s['revision']===1,'new site starts offline with revision 1');
rejects(fn()=>microsite_ensure($pdo,3),'Gallery provisioning rejected');
rejects(fn()=>microsite_publish($pdo,1,1,22),'cross tenant publication rejected');
$d=$s['draft'];$d['navigation'][1]['label']=' Bio ';$saved=microsite_save_draft($pdo,1,1,$d,11);
check($saved['draft']['navigation'][1]['label']==='Bio' && $saved['revision']===2,'label is trimmed without changing page identity');
rejects(fn()=>microsite_save_draft($pdo,1,1,$d,11),'stale save rejected');
$published=microsite_publish($pdo,1,2,11);check($published['published']['navigation'][1]['label']==='Bio','published snapshot stored');
check($published['is_online']===false,'publishing changes does not silently put an offline website online');
$live=microsite_set_online($pdo,1,$published['revision'],11,true);
check($live['is_online']===true&&$live['published']===$published['published'],'website can go online without changing its published version');
$d=$live['draft'];$d['navigation'][1]['label']='Biography';$saved=microsite_save_draft($pdo,1,$live['revision'],$d,11);
check($saved['published']['navigation'][1]['label']==='Bio','draft changes never alter live snapshot');
$offline=microsite_set_online($pdo,1,$saved['revision'],11,false);
check($offline['is_online']===false&&$offline['published']===$saved['published']&&$offline['draft']===$saved['draft'],'taking a website offline keeps its draft and published version');
$saved=microsite_set_online($pdo,1,$offline['revision'],11,true);
check($saved['is_online']===true&&$saved['published']['navigation'][1]['label']==='Bio'&&$saved['draft']['navigation'][1]['label']==='Biography','putting a website online again restores the last published version without publishing newer draft changes');
rejects(fn()=>microsite_set_online($pdo,1,$offline['revision'],11,false),'stale website status change rejected');
foreach(['duplicate','hostile','private','foreign','extra'] as $case){$bad=$saved['draft'];
 if($case==='duplicate')$bad['navigation'][1]['label']='WORK';
 if($case==='hostile')$bad['pages']['home']['content'][]=['type'=>'HTML','props'=>['id'=>'evil','html'=>'<script>x</script>']];
 if($case==='private'||$case==='foreign')$bad['pages']['home']['content'][]=['type'=>'Image','props'=>['id'=>'image','hidden'=>false,'media'=>['kind'=>'artwork','id'=>$case==='private'?102:201],'alt'=>'','caption'=>'']];
 if($case==='extra')$bad['settings']['css']='body{}';
 rejects(fn()=>microsite_save_draft($pdo,1,$saved['revision'],$bad,11),"rejects $case content");
}
$mobile=$saved['draft'];$mobile['pages']['home']['content'][]=['type'=>'Divider','props'=>['id'=>'added','hidden'=>false]];
rejects(fn()=>microsite_save_draft($pdo,1,$saved['revision'],$mobile,11,'mobile'),'phone structural modification rejected');
$mobile=$saved['draft'];$mobile['navigation'][1]['label']='My bio';$saved=microsite_save_draft($pdo,1,$saved['revision'],$mobile,11,'mobile');
check($saved['draft']['navigation'][1]['label']==='My bio','phone label change allowed');
$token=microsite_preview_token($saved,str_repeat('s',32),1000);
check(microsite_verify_preview($saved,$token,str_repeat('s',32),1001),'valid preview accepted');
check(microsite_verify_preview($saved,$token,str_repeat('s',32),1000+86400),'preview remains usable the next day');
check(microsite_verify_preview($saved,$token,str_repeat('s',32),1000+604799),'preview remains usable through the review week');
check(!microsite_verify_preview($saved,$token,str_repeat('s',32),1000+604800),'expired preview rejected after seven days');
check(!microsite_verify_preview($two,$token,str_repeat('s',32),1001),'cross tenant preview rejected');
check(!microsite_verify_preview($saved,$token.'x',str_repeat('s',32),1001),'modified signature rejected');
$changed=$saved;$changed['revision']++;check(!microsite_verify_preview($changed,$token,str_repeat('s',32),1001),'old revision preview rejected');
$before=microsite_get($pdo,1);$pdo->exec('DROP TABLE microsite_versions');
rejects(fn()=>microsite_publish($pdo,1,$before['revision'],11),'database publication failure surfaced');
check(microsite_get($pdo,1)===$before,'failed publish preserves previous live and revision');
microsite_ensure_schema($pdo);$p=microsite_publish($pdo,1,$before['revision'],11);
$version=(int)$pdo->query('SELECT id FROM microsite_versions WHERE studio_id=1')->fetchColumn();
rejects(fn()=>microsite_restore($pdo,2,$version,$two['revision'],22),'foreign version restore rejected');
$r=microsite_restore($pdo,1,$version,$p['revision'],11);check($r['published']===$p['published'] && $r['revision']===$p['revision']+1,'restore creates draft without altering publication');
$pdo->exec("UPDATE artworks SET public_site_visible=0 WHERE id=101");
rejects(fn()=>microsite_publish($pdo,1,$r['revision'],11),'publish rechecks currently public artwork');


// The persisted format must stay directly consumable by Puck, not an array for root.props.
$wire=json_decode(microsite_json(microsite_default_draft()),false,64,JSON_THROW_ON_ERROR);
check(is_object($wire->pages->home->root->props),'Puck root props serialized as an object');

$pdo->exec("UPDATE studio_memberships SET status='inactive' WHERE studio_id=2");
rejects(fn()=>microsite_save_draft($pdo,2,$two['revision'],$two['draft'],22),'revoked membership cannot write');
$pdo->exec("UPDATE studio_memberships SET status='active',role='viewer' WHERE studio_id=2");
rejects(fn()=>microsite_publish($pdo,2,$two['revision'],22),'read only membership cannot publish');
$pdo->exec("UPDATE studio_memberships SET role='owner' WHERE studio_id=2");
$pdo->exec("UPDATE users SET status='inactive' WHERE id=22");
rejects(fn()=>microsite_publish($pdo,2,$two['revision'],22),'inactive user cannot publish');
$pdo->exec("UPDATE users SET status='active' WHERE id=22");
$pdo->exec("UPDATE studios SET status='suspended' WHERE id=2");
rejects(fn()=>microsite_publish($pdo,2,$two['revision'],22),'suspended studio cannot publish');
check(!microsite_verify_preview($saved,$token,str_repeat('s',32),999),'future issued preview rejected');


$pdo->exec("INSERT INTO studios(id,slug,status,account_kind) VALUES(4,'former-address','active','artist')");
$pdo->exec("INSERT INTO microsite_slug_history VALUES('formeraddress',1,'2026-09-08'),('formeraddress4',1,'2026-09-08')");
microsite_release_former_addresses($pdo);
$four=microsite_ensure($pdo,4);
check($four['slug']==='formeraddress','an address another artist gave up can be used by the next artist');
$q=$pdo->prepare('SELECT studio_id FROM microsite_slug_history WHERE slug=?');$q->execute([$four['slug']]);
check((int)$q->fetchColumn()===4,'new addresses reserved in the shared address ledger');



$pdo->exec("INSERT INTO studios(id,slug,status,account_kind) VALUES(5,'onboarding-five','active','artist')");
$pdo->beginTransaction();microsite_ensure($pdo,5);check($pdo->inTransaction(),'provisioning preserves caller onboarding transaction');$pdo->rollBack();
check(microsite_get($pdo,5)===null,'onboarding rollback removes provisioned draft');
check(microsite_slug_available($pdo,'onboarding-five',0),'onboarding rollback releases unused address reservation');


$pdo->exec("UPDATE studios SET status='active' WHERE id=2");
$mine=$two['draft'];$mine['navigation'][1]['label']='My save';
$other=$two['draft'];$other['navigation'][1]['label']='Other window';
$pdo->scheduledWrite=static function(PDO $conn)use($other):void { $conn->exec('UPDATE microsite_sites SET revision=revision+1,draft_json='.$conn->quote(microsite_json($other)).' WHERE studio_id=2'); };
$ownSave=microsite_save_draft($pdo,2,$two['revision'],$mine,22);$pdo->runScheduledWrite();
check($ownSave['revision']===$two['revision']+1 && $ownSave['draft']['navigation'][1]['label']==='My save','save response identifies its own revision during concurrent later write');
rejects(fn()=>microsite_publish($pdo,2,$ownSave['revision'],22),'save then publish cannot publish a different windows later draft');

// Restore a different draft from an immutable publication without changing the live snapshot.
$beforeRestore=microsite_get($pdo,2);$beforeRestore=microsite_publish($pdo,2,$beforeRestore['revision'],22);
$versionQuery=$pdo->query('SELECT id,snapshot_json FROM microsite_versions WHERE studio_id=2');$versionRow=$versionQuery->fetch(PDO::FETCH_ASSOC);$versionQuery->closeCursor();
$changedDraft=$beforeRestore['draft'];$changedDraft['navigation'][1]['label']='Unsaved history';
$changedSite=microsite_save_draft($pdo,2,$beforeRestore['revision'],$changedDraft,22);
$restored=microsite_restore($pdo,2,(int)$versionRow['id'],$changedSite['revision'],22);
check($restored['draft']['navigation'][1]['label']==='Other window' && $restored['published']===$beforeRestore['published'],'restore replaces the draft only with selected publication');
$readVersion=$pdo->query('SELECT snapshot_json FROM microsite_versions WHERE studio_id=2')->fetchColumn();
check($readVersion===$versionRow['snapshot_json'],'restoring does not modify publication history');
foreach(['root','content','node','props','id','top'] as $malformed){
    $bad=$restored['draft'];
    if($malformed==='root')$bad['pages']['home']['root']='broken';
    if($malformed==='content')$bad['pages']['home']['content']=['arbitrary'=>'not a list'];
    if($malformed==='node')$bad['pages']['home']['content']=[42];
    if($malformed==='props')$bad['pages']['home']['content']=[['type'=>'Text','props'=>'raw']];
    if($malformed==='id')$bad['pages']['home']['content']=[['type'=>'Text','props'=>['id'=>['bad']]]];
    if($malformed==='top')$bad['published']=null;
    rejects(fn()=>microsite_save_draft($pdo,2,$restored['revision'],$bad,22),"malformed $malformed does not bypass validation");
}
check(microsite_get($pdo,2)===$restored,'malformed drafts cannot unpublish or mutate site');
require_once __DIR__.'/../public/app/auth.php';
require_once __DIR__.'/../public/app/schema.php';
function db():PDO {return $GLOBALS['pdo'];}
function installed():bool {return false;}
// This standalone storage fixture isolates the microsite transaction. The real
// identity service is exercised against MySQL by mm_lifecycle_release_test.php.
function account_lifecycle_identity(PDO $pdo,int $studioId):array {return ['studio_id'=>$studioId];}
// Actual account creation must roll back all records if website storage is unavailable.
$q->closeCursor();
$pdo->exec('DROP TABLE microsite_sites');
rejects(fn()=>create_artist_account('signup-failure@example.test','Local-test-password-2026','Signup Test','Signup Test Studio'),'website provisioning failure surfaces during signup');
check((int)$pdo->query("SELECT COUNT(*) FROM users WHERE email='signup-failure@example.test'")->fetchColumn()===0,'failed website provisioning rolls back the account');


microsite_ensure_schema($pdo);
$newUserId=create_artist_account('signup-success@example.test','Local-test-password-2026','New Artist','New Artist Studio');
$newStudioQuery=$pdo->prepare('SELECT id FROM studios WHERE owner_user_id=?');$newStudioQuery->execute([$newUserId]);$newStudioId=(int)$newStudioQuery->fetchColumn();$newStudioQuery->closeCursor();
$newSite=microsite_get($pdo,$newStudioId);
check($newSite!==null && $newSite['published']===null && !$pdo->inTransaction(),'successful signup includes private website in committed account');

$firstOnline=microsite_set_online($pdo,$newStudioId,$newSite['revision'],$newUserId,true);
check($firstOnline['is_online']===true&&$firstOnline['published']===$firstOnline['draft'],'putting a never-published website online publishes its saved draft atomically');
$newSite=$firstOnline;

if($driver==='sqlite'){
 $legacyPdo=new PDO('sqlite::memory:',null,null,$options);
 $legacyPdo->exec('CREATE TABLE microsite_sites (studio_id INTEGER PRIMARY KEY, slug VARCHAR(63) NOT NULL UNIQUE, revision INTEGER NOT NULL, draft_json TEXT NOT NULL, published_json TEXT NULL, published_at VARCHAR(30) NULL, created_at VARCHAR(30) NOT NULL, updated_at VARCHAR(30) NOT NULL)');
 $legacyDraft=microsite_json(microsite_default_draft());$at=gmdate('Y-m-d H:i:s');
 $insert=$legacyPdo->prepare('INSERT INTO microsite_sites VALUES(?,?,?,?,?,?,?,?)');
 $insert->execute([71,'legacy-live',4,$legacyDraft,$legacyDraft,$at,$at,$at]);
 $insert->execute([72,'legacy-draft',2,$legacyDraft,null,null,$at,$at]);
 microsite_ensure_schema($legacyPdo);microsite_ensure_schema($legacyPdo);
 check(microsite_get($legacyPdo,71)['is_online']===true,'legacy published website remains online after status migration');
 check(microsite_get($legacyPdo,72)['is_online']===false,'legacy draft-only website remains offline after status migration');
}


// Legacy draft and publication snapshots must acquire identical defaults without a write.
$legacy=$newSite['draft'];$designFields=['heading_font','body_font','accent','spacing','content_width','columns','button_style','link_tone'];
foreach($designFields as $field)unset($legacy['settings'][$field]);
$legacy['settings']['typography']='serif';$legacy['settings']['search_description']='Keep this existing description.';
$legacyJson=microsite_json($legacy);$pdo->prepare('UPDATE microsite_sites SET draft_json=?,published_json=? WHERE studio_id=?')->execute([$legacyJson,$legacyJson,$newStudioId]);
$old=microsite_get($pdo,$newStudioId);
check(($old['draft']['settings']['heading_font']??null)==='Georgia','old serif snapshots derive Georgia heading font');
check($old['draft']===$old['published'],'old draft and publication normalize identically');
check($old['draft']['settings']['search_description']==='Keep this existing description.','normalization preserves existing settings');
$raw=$pdo->prepare('SELECT published_json FROM microsite_sites WHERE studio_id=?');$raw->execute([$newStudioId]);check($raw->fetchColumn()===$legacyJson,'reading defaults does not rewrite published bytes');$raw->closeCursor();
$expectedDefaults=['body_font'=>'Inter','accent'=>'sage','spacing'=>'roomy','content_width'=>'standard','columns'=>'3','button_style'=>'solid','link_tone'=>'accent'];
check(array_intersect_key($old['draft']['settings'],$expectedDefaults)===$expectedDefaults,'legacy snapshots receive approved shared design defaults');
$mobile=microsite_save_draft($pdo,$newStudioId,$old['revision'],$legacy,$newUserId,'mobile');
check($mobile['draft']===$mobile['published'],'legacy mobile save accepts defaults without false unpublished changes');
$changed=$mobile['draft'];$changed['settings']['heading_font']='Helvetica';
rejects(fn()=>microsite_save_draft($pdo,$newStudioId,$mobile['revision'],$changed,$newUserId,'mobile'),'mobile still rejects an actual site font change');
$designEnums=['heading_font'=>['Inter','Helvetica','DM Sans','Manrope','Georgia','Newsreader','Libre Baskerville','Cormorant Garamond','Outfit','Source Sans 3','Lora','Playfair Display'],'body_font'=>['Inter','Helvetica','DM Sans','Manrope','Georgia','Newsreader','Libre Baskerville','Cormorant Garamond','Outfit','Source Sans 3','Lora','Playfair Display'],'accent'=>['black','sage','slate','brown','zinc'],'spacing'=>['roomy','normal','tight'],'content_width'=>['standard','wide'],'columns'=>['2','3','4'],'button_style'=>['solid','soft','pill','outlined','outlined-pill','raised','text','double'],'heading_size'=>['small','medium','large'],'body_size'=>['small','medium','large'],'header_size'=>['small','medium','large'],'link_tone'=>['text','accent','sage','slate','brown','zinc']];
foreach($designEnums as $field=>$values){
 foreach($values as $value){$d=$mobile['draft'];$d['settings'][$field]=$value;$valid=microsite_validate_draft($pdo,$newStudioId,$d);if($valid['settings'][$field]!==$value)throw new RuntimeException('FAIL: enum changed');}
 check(true,"all approved $field options accepted");
 $bad=$mobile['draft'];$bad['settings'][$field]='url(javascript:bad)';rejects(fn()=>microsite_save_draft($pdo,$newStudioId,$mobile['revision'],$bad,$newUserId),"unapproved $field injection rejected");
}
$bad=$mobile['draft'];$bad['settings']['columns']=3;rejects(fn()=>microsite_validate_draft($pdo,$newStudioId,$bad),'columns remains a strict string enum');
// Spatial Restraint: a fifth whole-site design with its own name font, one-column Work and a footer switch.
$fine=microsite_design_presets()['rowan']['settings'];
check($fine['design_style']==='rowan'&&$fine['name_font']==='Jost'&&$fine['columns']==='1'&&$fine['show_footer']===false,'Spatial Restraint preset: Futura-style name font, one column and no footer');
check(count(microsite_design_presets())===5,'there are five starting designs');
check(array_keys(microsite_design_presets())[1]==='rowan','Spatial Restraint is the second starting design from the left');
$fineDraft=$mobile['draft'];$fineDraft['settings']=array_replace($fineDraft['settings'],$fine);
$fineValid=microsite_validate_draft($pdo,$newStudioId,$fineDraft);
check($fineValid['settings']['design_style']==='rowan'&&$fineValid['settings']['show_footer']===false&&$fineValid['settings']['name_font']==='Jost'&&$fineValid['settings']['columns']==='1','Spatial Restraint settings validate and keep their values');
foreach(['heading','Jost','Cormorant Garamond'] as $nameFont){$d=$mobile['draft'];$d['settings']['name_font']=$nameFont;check(microsite_validate_draft($pdo,$newStudioId,$d)['settings']['name_font']===$nameFont,"name font accepted: $nameFont");}
$bad=$mobile['draft'];$bad['settings']['name_font']='url(javascript:bad)';rejects(fn()=>microsite_validate_draft($pdo,$newStudioId,$bad),'unapproved name font rejected');
$bad=$mobile['draft'];$bad['settings']['show_footer']='no';rejects(fn()=>microsite_validate_draft($pdo,$newStudioId,$bad),'footer switch must be true or false');
$old=$mobile['draft'];unset($old['settings']['show_footer'],$old['settings']['name_font']);$oldValid=microsite_validate_draft($pdo,$newStudioId,$old);
check($oldValid['settings']['show_footer']===true&&$oldValid['settings']['name_font']==='heading','websites saved before these choices keep their footer and heading-font name');
$published=microsite_publish($pdo,$newStudioId,$mobile['revision'],$newUserId);
check($published['draft']===$published['published']&&$published['published']['settings']['heading_font']==='Georgia','publishing normalized legacy design preserves intended appearance and clean state');
$pdo->prepare('INSERT INTO microsite_versions(studio_id,revision,snapshot_json,published_by,created_at) VALUES(?,?,?,?,?)')->execute([$newStudioId,777,$legacyJson,$newUserId,gmdate('c')]);$legacyVersionId=(int)$pdo->lastInsertId();
$restoredLegacy=microsite_restore($pdo,$newStudioId,$legacyVersionId,$published['revision'],$newUserId);
check($restoredLegacy['draft']===$published['published'],'restoring legacy design normalizes without changing live publication');
$read=$pdo->prepare('SELECT snapshot_json FROM microsite_versions WHERE id=?');$read->execute([$legacyVersionId]);check($read->fetchColumn()===$legacyJson,'legacy publication history remains byte immutable');$read->closeCursor();
$legacySans=$legacy;$legacySans['settings']['typography']='sans';
check(microsite_normalize_snapshot($legacySans)['settings']['heading_font']==='Inter','old sans snapshot derives Inter heading font');
$explicit=$legacy;$explicit['settings']['heading_font']='Helvetica';
check(microsite_normalize_snapshot($explicit)['settings']['heading_font']==='Helvetica','normalization never replaces an explicit heading font');
$oldWidth=$legacy;$oldWidth['settings']['content_width']='wide';
check(microsite_normalize_snapshot($oldWidth)['settings']['content_width']==='wide','wide choice survives snapshot normalization');
$oldWidth['settings']['content_width']='narrow';check(microsite_normalize_snapshot($oldWidth)['settings']['content_width']==='standard','obsolete narrow snapshot remains readable');
foreach(['narrow','2000px','100%;color:red'] as $width){$bad=$mobile['draft'];$bad['settings']['content_width']=$width;rejects(fn()=>microsite_validate_draft($pdo,$newStudioId,$bad),'unapproved width rejected: '.$width);}
require_once __DIR__.'/../public/app/microsite_design.php';
check(microsite_design_tokens(['content_width'=>'wide'])['--gallery-max-width']==='1440px'&&microsite_design_tokens(['content_width'=>'standard'])['--gallery-max-width']==='1200px','shared design exposes the two approved widths');
check(microsite_design_tokens(['content_width'=>'extra'])['--gallery-max-width']==='1760px','shared design also exposes Extra wide');
$extraWidth=$mobile['draft'];$extraWidth['settings']['content_width']='extra';check(microsite_validate_draft($pdo,$newStudioId,$extraWidth)['settings']['content_width']==='extra','Extra wide is an approved website width');
$oldButton=$mobile['draft'];$oldButton['settings']['button_style']='arrow';check(microsite_validate_draft($pdo,$newStudioId,$oldButton)['settings']['button_style']==='pill','old arrow treatment migrates to an arrow-free pill');
foreach(['#A24932'=>'#a24932','abc'=>'#aabbcc','#04F'=>'#0044ff']as $input=>$expected){$custom=$mobile['draft'];$custom['settings']['accent']=$input;$custom['settings']['link_tone']=$input;$valid=microsite_validate_draft($pdo,$newStudioId,$custom);check($valid['settings']['accent']===$expected&&$valid['settings']['link_tone']===$expected,'custom hex colours normalize safely: '.$input);}
foreach(['#123456;display:none','red','url(https://example.test)',[]]as $input){$custom=$mobile['draft'];$custom['settings']['accent']=$input;rejects(fn()=>microsite_validate_draft($pdo,$newStudioId,$custom),'invalid custom colour rejected');}
$customTokens=microsite_design_tokens(['accent'=>'#123456','link_tone'=>'#abcdef','palette'=>'charcoal']);
check($customTokens['--gallery-accent']==='#123456'&&$customTokens['--gallery-link']==='#abcdef','chosen hex colours reach rendering unchanged on dark palette');
check(microsite_settings_defaults()['contact_form_enabled']===true,'contact form starts enabled');
check(microsite_settings_defaults()['contact_form_heading']==='Send a message','existing contact form heading remains the default');
$headingDefaults=microsite_settings_defaults();
check(($headingDefaults['show_page_headings']??null)===true,'page headings start switched on for existing and new websites');
$headings=$mobile['draft'];$headings['settings']['show_page_headings']=false;
check(microsite_validate_draft($pdo,$newStudioId,$headings)['settings']['show_page_headings']===false,'artist can switch page headings off for the whole website');
$headings['settings']['show_page_headings']='0';rejects(fn()=>microsite_validate_draft($pdo,$newStudioId,$headings),'page heading switch requires a real boolean');
$contact=$mobile['draft'];$contact['settings']['contact_form_enabled']=false;
check(microsite_validate_draft($pdo,$newStudioId,$contact)['settings']['contact_form_enabled']===false,'artist can opt out of the contact form');
$contact['settings']['contact_form_heading']='Ask about a painting';
check(microsite_validate_draft($pdo,$newStudioId,$contact)['settings']['contact_form_heading']==='Ask about a painting','artist can change the form heading');
microsite_assert_mobile($mobile['draft'],$contact);
check(true,'phone editor can change the form heading and visibility');
$invalidHeading=$contact;$invalidHeading['settings']['contact_form_heading']=' ';
rejects(fn()=>microsite_validate_draft($pdo,$newStudioId,$invalidHeading),'blank form heading is rejected');
$invalidHeading['settings']['contact_form_heading']='<script>alert(1)</script>';
rejects(fn()=>microsite_validate_draft($pdo,$newStudioId,$invalidHeading),'markup cannot be saved as a form heading');
$contact['settings']['public_email']='example@example.test';$contact['settings']['public_email_visible']=true;
microsite_assert_mobile($mobile['draft'],microsite_validate_draft($pdo,$newStudioId,$contact));
check(true,'phone editor can update optional public contact details');
$contact['settings']['heading_font']=$mobile['draft']['settings']['heading_font']==='Georgia'?'Inter':'Georgia';
rejects(fn()=>microsite_assert_mobile($mobile['draft'],$contact),'phone contact choices cannot bypass website design restrictions');
$contact['settings']['public_email']='javascript:alert(1)';
rejects(fn()=>microsite_validate_draft($pdo,$newStudioId,$contact),'phone contact details retain email validation');
$contact['settings']['contact_form_enabled']='false';rejects(fn()=>microsite_validate_draft($pdo,$newStudioId,$contact),'contact form switch requires a real boolean');
// Hostile editor payloads must never change the persisted draft.
$safeDraft=microsite_default_draft();
check($safeDraft['pages']['home']['content'][0]['type']==='FeaturedWorks','empty default starts with selected works');
$textLayouts=['reading','wide','columns'];
foreach($textLayouts as $layout){
 $textDraft=$safeDraft;
 $textDraft['pages']['exhibitions']['content']=[['type'=>'Text','props'=>['id'=>'layout','hidden'=>false,'heading'=>'Heading','body'=>'Body','text_layout'=>$layout]]];
 check(microsite_validate_draft($pdo,1,$textDraft)['pages']['exhibitions']['content'][0]['props']['text_layout']===$layout,'Text sections accept the shared '.$layout.' layout');
}
$badTextLayout=$safeDraft;
$badTextLayout['pages']['exhibitions']['content']=[['type'=>'Text','props'=>['id'=>'layout','hidden'=>false,'heading'=>'Heading','body'=>'Body','text_layout'=>'position:fixed']]];
rejects(fn()=>microsite_validate_draft($pdo,1,$badTextLayout),'Text layout rejects arbitrary presentation values');
$quoteDraft=$safeDraft;
$quoteDraft['pages']['home']['content']=[['type'=>'Text','props'=>['id'=>'quote','hidden'=>false,'heading'=>'','body'=>'A studio sentence.','text_style'=>'quote']]];
check(microsite_validate_draft($pdo,1,$quoteDraft)['pages']['home']['content'][0]['props']['text_style']==='quote','Text sections accept the shared Quote style');
$quoteDraft['pages']['about']['content']=[['type'=>'ImageWithText','props'=>['id'=>'quote-note','hidden'=>false,'heading'=>'About','body'=>'Biography','media'=>null,'alt'=>'','position'=>'left','secondary_heading'=>'','secondary_body'=>'Studio note','secondary_style'=>'quote','secondary_align'=>'center','secondary_position'=>'lower']]];
$validatedQuote=microsite_validate_draft($pdo,1,$quoteDraft)['pages']['about']['content'][0]['props'];
check($validatedQuote['secondary_style']==='quote','Image-and-text secondary copy accepts the shared Quote style');
check($validatedQuote['secondary_align']==='center','Image-and-text secondary copy accepts an independent alignment');
check($validatedQuote['secondary_position']==='lower','Image-and-text secondary copy can use the lower space beside its image');
foreach(['before','after','lower','bottom'] as $position){
    $quoteDraft['pages']['about']['content'][0]['props']['secondary_position']=$position;
    check(microsite_validate_draft($pdo,1,$quoteDraft)['pages']['about']['content'][0]['props']['secondary_position']===$position,'Quote position '.$position.' survives validation');
}
$badSecondaryAlign=$quoteDraft;$badSecondaryAlign['pages']['about']['content'][0]['props']['secondary_align']='position:fixed';
rejects(fn()=>microsite_validate_draft($pdo,1,$badSecondaryAlign),'Secondary text alignment rejects arbitrary presentation values');
$badSecondaryPosition=$quoteDraft;$badSecondaryPosition['pages']['about']['content'][0]['props']['secondary_position']='url(javascript:bad)';
rejects(fn()=>microsite_validate_draft($pdo,1,$badSecondaryPosition),'Secondary text placement rejects arbitrary presentation values');
$badTextStyle=$safeDraft;
$badTextStyle['pages']['home']['content']=[['type'=>'Text','props'=>['id'=>'quote','hidden'=>false,'heading'=>'','body'=>'Body','text_style'=>'position:fixed']]];
rejects(fn()=>microsite_validate_draft($pdo,1,$badTextStyle),'Text style rejects arbitrary presentation values');
$workLinks=$safeDraft;$workLinks['pages']['home']['content'][0]['props']['link_to']='work';
check(microsite_validate_draft($pdo,1,$workLinks)['pages']['home']['content'][0]['props']['link_to']==='work','featured works can open the Work page');
check(microsite_validate_draft($pdo,1,$safeDraft)['pages']['home']['content'][0]['props']['link_to']==='artwork','existing featured works keep their artwork destination');
$workLinks['pages']['home']['content'][0]['props']['link_to']='javascript:alert(1)';
rejects(fn()=>microsite_validate_draft($pdo,1,$workLinks),'featured works reject arbitrary link destinations');
check($safeDraft['settings']['menu_size']==='default','existing menu text size remains the default');
foreach(['default','larger','largest'] as $size){$menuDraft=$safeDraft;$menuDraft['settings']['menu_size']=$size;$menuDraft['settings']['navigation_alignment']='center';check(microsite_validate_draft($pdo,1,$menuDraft)['settings']['menu_size']===$size,'centered menu accepts '.$size.' text');}
$badMenu=$safeDraft;$badMenu['settings']['menu_size']='99px; color:red';rejects(fn()=>microsite_validate_draft($pdo,1,$badMenu),'menu size rejects CSS injection');
foreach(['small','medium','large'] as $legacySize){$legacyName=$safeDraft;$legacyName['settings']['header_size']=$legacySize;unset($legacyName['settings']['name_size']);check(microsite_validate_draft($pdo,1,$legacyName)['settings']['name_size']===$legacySize,'a site saved before the name size choice keeps its '.$legacySize.' artist name');}
foreach(['small','medium','large','xlarge','xxlarge'] as $size){$nameDraft=$safeDraft;$nameDraft['settings']['name_size']=$size;check(microsite_validate_draft($pdo,1,$nameDraft)['settings']['name_size']===$size,'artist name accepts the '.$size.' size');}
$bigNameKeepsHeader=$safeDraft;$bigNameKeepsHeader['settings']['name_size']='xxlarge';$bigNameKeepsHeader['settings']['header_size']='small';$validBig=microsite_validate_draft($pdo,1,$bigNameKeepsHeader);check($validBig['settings']['name_size']==='xxlarge'&&$validBig['settings']['header_size']==='small','artist name size and header size are saved separately');
$badName=$safeDraft;$badName['settings']['name_size']='99px; color:red';rejects(fn()=>microsite_validate_draft($pdo,1,$badName),'artist name size rejects CSS injection');
$nameTokens=microsite_design_tokens(array_replace(microsite_settings_defaults(),['name_size'=>'xxlarge','header_size'=>'small']));check(str_contains($nameTokens['--artist-brand-size'],'56px')&&$nameTokens['--artist-header-height']==='60px','largest artist name keeps the compact header height');
foreach(['<script>alert(1)</script>','<svg/onload=alert(1)>','<img src=x onerror=alert(1)>',"text\0hidden"] as $payload){
 foreach(['body','heading','menu','search','alt'] as $field){
  $attack=$safeDraft;
  if($field==='menu')$attack['navigation'][1]['label']=$payload;
  elseif($field==='search')$attack['settings']['search_description']=$payload;
  elseif($field==='alt')$attack['pages']['about']['content']=[['type'=>'Image','props'=>['id'=>'attack','media'=>null,'alt'=>$payload,'caption'=>'']]];
  else $attack['pages']['about']['content']=[['type'=>'Text','props'=>['id'=>'attack','heading'=>'','body'=>'',$field=>$payload]]];
  rejects(fn()=>microsite_validate_draft($pdo,1,$attack),'hostile '.$field.' rejected');
 }
}
foreach(['html','onClick','style','__proto__'] as $field){$attack=$safeDraft;$attack['pages']['about']['content']=[['type'=>'Text','props'=>['id'=>'attack','heading'=>'','body'=>'',$field=>'alert(1)']]];rejects(fn()=>microsite_validate_draft($pdo,1,$attack),'unapproved '.$field.' field rejected');}
$attack=$safeDraft;$attack['settings']['header']='logo';rejects(fn()=>microsite_validate_draft($pdo,1,$attack),'logo header requires an owned upload');
// One-click design publication includes unsaved settings, with all-or-nothing history.
$before=microsite_get($pdo,$newStudioId);$submitted=$before['draft'];$submitted['settings']['accent']='#a15131';
$direct=microsite_publish($pdo,$newStudioId,$before['revision'],$newUserId,$submitted);
check($direct['draft']===$direct['published']&&$direct['published']['settings']['accent']==='#a15131','direct publication atomically saves and publishes current settings');
rejects(fn()=>microsite_publish($pdo,$newStudioId,$before['revision'],$newUserId,$submitted),'stale direct publication rejected');
$bad=$direct['draft'];$bad['settings']['accent']='red;position:fixed';
rejects(fn()=>microsite_publish($pdo,$newStudioId,$direct['revision'],$newUserId,$bad),'invalid direct publication rejected');
check(microsite_get($pdo,$newStudioId)===$direct,'rejected direct publication preserves both snapshots and revision');
$submitted['settings']['accent']='#b26242';$pdo->failPublication=true;
rejects(fn()=>microsite_publish($pdo,$newStudioId,$direct['revision'],$newUserId,$submitted),'publication-history failure is reported');$pdo->failPublication=false;
check(microsite_get($pdo,$newStudioId)===$direct&&!$pdo->inTransaction(),'failed publication rolls back draft, public snapshot and revision');
$pdo->exec("INSERT INTO artworks(id,studio_id,record_status,public_site_visible,catalogue_status) VALUES(103,1,'published',1,'active')");
$imageDraft=microsite_default_draft();$imageDraft['pages']['home']['content']=[['type'=>'Image','props'=>['id'=>'linked-image','media'=>['kind'=>'artwork','id'=>103],'image_link'=>'artwork','alt'=>'Example','caption'=>'','hidden'=>false]]];
check(microsite_validate_draft($pdo,1,$imageDraft)['pages']['home']['content'][0]['props']['image_link']==='artwork','owned artwork can be linked from an image section');
$imageDraft['pages']['home']['content'][0]['props']['image_link']='javascript:alert(1)';rejects(fn()=>microsite_validate_draft($pdo,1,$imageDraft),'image destination cannot inject an arbitrary URL');
$pdo->exec("INSERT INTO studios(id,slug,status,account_kind) VALUES(40,'john-doe','active','artist'),(41,'john-doe-copy','active','artist'),(42,'legacy-studio','active','artist')");
$john=microsite_ensure($pdo,40,['artist_name'=>'John Doe']);
$duplicate=microsite_ensure($pdo,41,['artist_name'=>'John Doe']);
check($john['slug']==='johndoe'&&$duplicate['slug']==='johndoe41','duplicate generated names receive an unhyphenated unique suffix');
$spacedDraft=$quoteDraft;
$spacedDraft['pages']['about']['content'][0]['props']['body']="Biography\n\n";
$spacedDraft['pages']['about']['content'][0]['props']['secondary_body']="Studio note\n\n";
$spacedValidated=microsite_validate_draft($pdo,1,$spacedDraft);
check($spacedValidated['pages']['about']['content'][0]['props']['body']==="Biography\n\n",'Main body retains deliberate trailing blank lines');
check($spacedValidated['pages']['about']['content'][0]['props']['secondary_body']==="Studio note\n\n",'Quote body retains deliberate trailing blank lines');
$linkDraft=$spacedDraft;
$linkDraft['pages']['about']['content'][0]['props']['body_links']=[['start'=>0,'end'=>9,'url'=>'https://example.com/lookbook?x=1&y=2']];
$linkDraft['pages']['about']['content'][0]['props']['secondary_body_links']=[['start'=>0,'end'=>6,'url'=>'https://example.com/contact']];
$currentSite=microsite_ensure($pdo,1);
$linkSaved=microsite_save_draft($pdo,1,$currentSite['revision'],$linkDraft,11);
$linkPublished=microsite_publish($pdo,1,$linkSaved['revision'],11);
check(microsite_get($pdo,1)['published']['pages']['about']['content'][0]['props']['body_links']===$linkDraft['pages']['about']['content'][0]['props']['body_links'],'Text links survive save, publish and reopen');
check($linkPublished['published']['pages']['about']['content'][0]['props']['secondary_body_links']===$linkDraft['pages']['about']['content'][0]['props']['secondary_body_links'],'Quote links survive publication');
$unsafeLink=$linkDraft;$unsafeLink['pages']['about']['content'][0]['props']['body_links'][0]['url']='javascript:alert(1)';
rejects(fn()=>microsite_validate_draft($pdo,1,$unsafeLink),'Unsafe text link blocked by draft validation');
// Reading pre-Press storage adds a hidden page in memory without migrating saved bytes.
$rawBefore=$pdo->query('SELECT draft_json,published_json,revision FROM microsite_sites WHERE studio_id=1')->fetch(PDO::FETCH_ASSOC);
$oldDraft=$linkPublished['draft'];unset($oldDraft['pages']['press']);$oldDraft['navigation']=array_values(array_filter($oldDraft['navigation'],static fn($n)=>$n['page']!=='press'));
$oldJson=json_encode($oldDraft,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
$pdo->prepare('UPDATE microsite_sites SET draft_json=?,published_json=? WHERE studio_id=1')->execute([$oldJson,$oldJson]);
$legacyRead=microsite_get($pdo,1);
check(isset($legacyRead['draft']['pages']['press'])&&isset($legacyRead['published']['pages']['press']),'legacy snapshots expose normalized Press in memory');
$pressNavigation=array_values(array_filter($legacyRead['draft']['navigation'],static fn($n)=>$n['page']==='press'));
check(count($pressNavigation)===1&&!$pressNavigation[0]['visible'],'legacy Press stays hidden');
$rawAfter=$pdo->query('SELECT draft_json,published_json,revision FROM microsite_sites WHERE studio_id=1')->fetch(PDO::FETCH_ASSOC);
check($rawAfter['draft_json']===$oldJson&&$rawAfter['published_json']===$oldJson&&$rawAfter['revision']===$rawBefore['revision'],'legacy read preserves exact stored JSON bytes and revision');
$pdo->prepare('UPDATE microsite_sites SET draft_json=?,published_json=? WHERE studio_id=1')->execute([$rawBefore['draft_json'],$rawBefore['published_json']]);
// Earlier race/legacy fixtures deliberately rewind the site row; resume above their history.
$pdo->exec('UPDATE microsite_sites SET revision=(SELECT COALESCE(MAX(revision),0)+1 FROM microsite_versions WHERE studio_id=1) WHERE studio_id=1');
foreach(['classic','editorial','showcase','folio','journal','panorama','home-letterbox','home-story','home-editorial','black','about-portrait','about-staggered','exhibitions-opening','exhibitions-ledger','contact-letterbox'] as $layout){
 $template=$safeDraft;$template['pages']['about']['root']['props']=['layout'=>$layout];$template['pages']['about']['content']=[['type'=>'ImageWithText','props'=>['id'=>'template-image','heading'=>'My story','body'=>'Preserved copy','position'=>'above']]];
 $validated=microsite_validate_draft($pdo,1,$template);
 check($validated['pages']['about']['root']['props']['layout']===$layout&&$validated['pages']['about']['content'][0]['props']['position']==='above','page layout '.$layout.' and image-above survive validation');
 $current=microsite_get($pdo,1);$saved=microsite_save_draft($pdo,1,$current['revision'],$validated,11);
 check($saved['published']===$current['published'],'template draft leaves published content untouched');
 $published=microsite_publish($pdo,1,$saved['revision'],11);
 check($published['published']['pages']['about']['root']['props']['layout']===$layout,'page layout '.$layout.' persists through publication');
}
foreach([['layout'=>'bad'],['layout'=>['showcase']],['layout'=>'showcase','style'=>'injection']] as $props){$bad=$safeDraft;$bad['pages']['about']['root']['props']=$props;rejects(fn()=>microsite_validate_draft($pdo,1,$bad),'reject unapproved page layout/root properties');}
check(microsite_validate_draft($pdo,1,$safeDraft)['pages']['about']['root']['props']===[],'legacy empty page root stays unchanged');
$legacyMobile=$safeDraft;$legacyMobile['pages']['about']['root']['props']=['layout'=>'showcase'];rejects(fn()=>microsite_assert_mobile($safeDraft,$legacyMobile),'legacy restricted mobile mode cannot bypass structure guard with page layout');

$originalDraft=$safeDraft;$originalDraft['pages']['about']['content']=[['type'=>'ImageWithText','props'=>['id'=>'recover-original','heading'=>'Current words','position'=>'right','image_width'=>60,'image_align'=>'left','text_align'=>'right']]];
$originalDraft=microsite_validate_draft($pdo,1,$originalDraft);$baseline=microsite_capture_page_layout($originalDraft['pages']['about']);
$site=microsite_get($pdo,1);$saved=microsite_save_draft($pdo,1,$site['revision'],$originalDraft,11);$published=microsite_publish($pdo,1,$saved['revision'],11);
$legacyChoice=$originalDraft;$legacyChoice['pages']['about']['root']['props']['layout']='showcase';$legacyChoice['pages']['about']['content'][0]['props']['position']='above';
$saved=microsite_save_draft($pdo,1,$published['revision'],$legacyChoice,11);$published=microsite_publish($pdo,1,$saved['revision'],11);
$beforeRecovery=$pdo->query('SELECT draft_json,published_json,revision FROM microsite_sites WHERE studio_id=1')->fetch(PDO::FETCH_ASSOC);
check(microsite_original_page_layout($pdo,1,$published,'about')===$baseline,'already-published legacy template recovers true original presentation from history');
check($beforeRecovery===$pdo->query('SELECT draft_json,published_json,revision FROM microsite_sites WHERE studio_id=1')->fetch(PDO::FETCH_ASSOC),'original recovery does not write or rewind stored content');
$withOriginal=$legacyChoice;$withOriginal['pages']['about']['root']['props']['template_original']=$baseline;
$withOriginal['pages']['about']['content'][0]['props']['body']='Writing after choosing a template';
$saved=microsite_save_draft($pdo,1,$published['revision'],$withOriginal,11);$published=microsite_publish($pdo,1,$saved['revision'],11);
check(microsite_get($pdo,1)['draft']['pages']['about']['root']['props']['template_original']===$baseline,'presentation baseline persists through save/publish/reopen');
check(microsite_original_page_layout($pdo,1,$published,'about')===$baseline,'saved baseline remains authoritative after later publication');
$foreign=microsite_get($pdo,41);$foreign['draft']['pages']['about']=$legacyChoice['pages']['about'];
check(microsite_original_page_layout($pdo,41,$foreign,'about')===null,'original recovery never reads another studio history');
foreach(['body'=>'old words','media'=>['kind'=>'upload','id'=>'secret'],'image_width'=>999,'position'=>'evil'] as $key=>$value){$bad=$withOriginal;$bad['pages']['about']['root']['props']['template_original']['sections'][0]['props'][$key]=$value;rejects(fn()=>microsite_validate_draft($pdo,1,$bad),'original snapshot rejects content or invalid presentation: '.$key);}
$bad=$withOriginal;$bad['pages']['about']['root']['props']['template_original']['sections']=array_fill(0,31,$baseline['sections'][0]);rejects(fn()=>microsite_validate_draft($pdo,1,$bad),'original snapshot is bounded');
echo "All microsite data tests passed ($driver).\n";
