<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/private_data.php';
require_once __DIR__.'/studio_hosts.php';
require_once __DIR__.'/sample_benchmark.php';

/** Immutable identities outlive a deleted studio; receipts contain no account copy. */
function account_lifecycle_ensure(PDO $pdo):void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS account_lifecycle (account_id CHAR(32) PRIMARY KEY, studio_id BIGINT UNSIGNED NOT NULL UNIQUE, is_test TINYINT NOT NULL DEFAULT 0, state VARCHAR(20) NOT NULL DEFAULT 'active', operator_id VARCHAR(120) NULL, error_code VARCHAR(60) NULL, created_at DATETIME NOT NULL, deleted_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS account_welcome_events (account_id CHAR(32) PRIMARY KEY, payload_json TEXT NOT NULL, state VARCHAR(20) NOT NULL DEFAULT 'queued', created_at DATETIME NOT NULL, acknowledged_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS account_service_nonces (nonce CHAR(32) PRIMARY KEY, expires_at BIGINT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    account_emergency_ensure($pdo);
}

final class AccountLifecycleOperationException extends RuntimeException
{
    public function __construct(public readonly string $reason,string $message,int $code=0,?Throwable $previous=null){parent::__construct($message,$code,$previous);}
}

/** Owner-only incident controls. They do not alter saved website content or billing records. */
function account_emergency_ensure(PDO $pdo):void
{
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $tail=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
    $eventId=$mysql?'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS account_emergency_controls (account_id CHAR(32) PRIMARY KEY, website_forced_offline TINYINT NOT NULL DEFAULT 0, access_denied TINYINT NOT NULL DEFAULT 0, operator_id VARCHAR(120) NULL, updated_at DATETIME NULL)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS account_emergency_events (id $eventId, account_id CHAR(32) NOT NULL, control_name VARCHAR(40) NOT NULL, enabled TINYINT NOT NULL, operator_id VARCHAR(120) NOT NULL, created_at DATETIME NOT NULL)$tail");
}

function account_emergency_state(PDO $pdo,string $accountId):array
{
    $q=$pdo->prepare('SELECT website_forced_offline,access_denied,operator_id,updated_at FROM account_emergency_controls WHERE account_id=?');$q->execute([$accountId]);
    $row=$q->fetch(PDO::FETCH_ASSOC)?:[];
    return ['website_forced_offline'=>(bool)($row['website_forced_offline']??false),'access_denied'=>(bool)($row['access_denied']??false),'operator_id'=>$row['operator_id']??null,'updated_at'=>$row['updated_at']??null];
}

function account_emergency_unset_state():array
{
    return ['website_forced_offline'=>false,'access_denied'=>false,'operator_id'=>null,'updated_at'=>null];
}

function account_emergency_table_is_uninitialized(PDOException $error):bool
{
    $driverCode=(int)($error->errorInfo[1]??0);
    return $error->getCode()==='42S02'||$driverCode===1146||($error->getCode()==='HY000'&&str_contains(strtolower($error->getMessage()),'no such table'));
}

function account_emergency_state_for_studio(PDO $pdo,int $studioId):array
{
    if($studioId<1)return account_emergency_unset_state();
    try{
        $q=$pdo->prepare('SELECT l.account_id FROM account_lifecycle l WHERE l.studio_id=?');$q->execute([$studioId]);$accountId=$q->fetchColumn();
        return is_string($accountId)?account_emergency_state($pdo,$accountId):account_emergency_unset_state();
    }catch(PDOException $error){
        if(account_emergency_table_is_uninitialized($error))return account_emergency_unset_state();
        throw $error;
    }
}

function account_emergency_access_denied(PDO $pdo,int $studioId):bool
{
    return account_emergency_state_for_studio($pdo,$studioId)['access_denied'];
}

function account_emergency_apply_site(PDO $pdo,int $studioId,array $site):array
{
    if(account_emergency_state_for_studio($pdo,$studioId)['website_forced_offline'])$site['is_online']=false;
    return $site;
}

function account_emergency_set(PDO $pdo,string $accountId,string $operator,string $control,bool $enabled,string $confirmation):array
{
    if(!hash_equals('owner',$operator))throw new RuntimeException('Only the owner can use emergency account controls.');
    if(!preg_match('/^[a-f0-9]{32}$/D',$accountId)||!hash_equals($accountId,$confirmation))throw new InvalidArgumentException('Confirm the exact account before applying this emergency action.');
    if(!in_array($control,['website_forced_offline','access_denied'],true))throw new InvalidArgumentException('Choose an emergency action.');
    $owns=!$pdo->inTransaction();if($owns)$pdo->beginTransaction();
    try{
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$pdo->prepare('SELECT state FROM account_lifecycle WHERE account_id=?'.$lock);$q->execute([$accountId]);$state=$q->fetchColumn();
        if($state===false||$state==='deleted')throw new InvalidArgumentException('This account is no longer available.');
        $q=$pdo->prepare('SELECT account_id FROM account_emergency_controls WHERE account_id=?'.$lock);$q->execute([$accountId]);$exists=(bool)$q->fetchColumn();$now=gmdate('Y-m-d H:i:s');
        if(!$exists)$pdo->prepare('INSERT INTO account_emergency_controls(account_id,website_forced_offline,access_denied,operator_id,updated_at) VALUES(?,0,0,?,?)')->execute([$accountId,$operator,$now]);
        $pdo->prepare('UPDATE account_emergency_controls SET `'.$control.'`=?,operator_id=?,updated_at=? WHERE account_id=?')->execute([(int)$enabled,$operator,$now,$accountId]);
        $pdo->prepare('INSERT INTO account_emergency_events(account_id,control_name,enabled,operator_id,created_at) VALUES(?,?,?,?,?)')->execute([$accountId,$control,(int)$enabled,$operator,$now]);
        if($owns)$pdo->commit();return ['account_id'=>$accountId]+account_emergency_state($pdo,$accountId);
    }catch(Throwable $e){if($owns&&$pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function account_lifecycle_identity(PDO $pdo,int $studioId):array
{
    $q=$pdo->prepare('SELECT * FROM account_lifecycle WHERE studio_id=?');$q->execute([$studioId]);
    if($row=$q->fetch(PDO::FETCH_ASSOC))return $row;
    $q=$pdo->prepare("SELECT id FROM studios WHERE id=? AND account_kind='artist'");$q->execute([$studioId]);
    if(!$q->fetchColumn())throw new InvalidArgumentException('Artist account not found.');
    $pdo->prepare("INSERT IGNORE INTO account_lifecycle(account_id,studio_id,created_at) VALUES(?,?,?)")->execute([bin2hex(random_bytes(16)),$studioId,gmdate('Y-m-d H:i:s')]);
    $q=$pdo->prepare('SELECT * FROM account_lifecycle WHERE studio_id=?');$q->execute([$studioId]);return $q->fetch(PDO::FETCH_ASSOC);
}

/** The typed address for an owner test studio, or null. */
function account_lifecycle_owner_test_email(PDO $pdo,int $studioId):?string
{
    $t=$pdo->prepare("SELECT setting_value FROM studio_settings WHERE studio_id=? AND setting_key='owner_test_email' LIMIT 1");$t->execute([$studioId]);
    $email=json_decode((string)$t->fetchColumn(),true);
    return is_string($email)&&filter_var($email,FILTER_VALIDATE_EMAIL)?$email:null;
}

/** Latest real action by the artist in the studio (signing in does not count). Unix time, or 0. */
function account_lifecycle_last_activity(PDO $pdo,int $studioId):int
{
    $latest=0;
    foreach(["SELECT MAX(updated_at) FROM artworks WHERE studio_id=?","SELECT MAX(created_at) FROM artwork_history WHERE studio_id=?","SELECT MAX(updated_at) FROM contacts WHERE studio_id=?","SELECT MAX(updated_at) FROM sales WHERE studio_id=?","SELECT MAX(updated_at) FROM lookbooks WHERE studio_id=?","SELECT MAX(updated_at) FROM private_prices WHERE studio_id=?"] as $sql){
        try{$q=$pdo->prepare($sql);$q->execute([$studioId]);$value=$q->fetchColumn();}catch(Throwable){continue;}
        if(is_string($value)&&$value!==''){$time=strtotime($value.' UTC');if($time!==false&&$time>$latest)$latest=$time;}
    }
    return $latest;
}

function account_lifecycle_directory(PDO $pdo,int $after=0,bool $includeUsage=true):array
{
    $usage=$includeUsage?"
        (SELECT COUNT(*) FROM artworks a WHERE a.studio_id=s.id) artwork_count,
        (SELECT COUNT(*) FROM artwork_images i JOIN artworks a ON a.id=i.artwork_id WHERE a.studio_id=s.id) image_count,
        (SELECT COALESCE(SUM(i.size_bytes),0) FROM artwork_images i JOIN artworks a ON a.id=i.artwork_id WHERE a.studio_id=s.id) image_bytes
        ":'NULL artwork_count,NULL image_count,NULL image_bytes';
    $q=$pdo->prepare("SELECT s.id studio_id,s.name studio_name,s.created_at,s.status,u.email,u.display_name artist_name,m.slug,".$usage."
        FROM studios s JOIN users u ON u.id=s.owner_user_id LEFT JOIN microsite_sites m ON m.studio_id=s.id WHERE s.account_kind='artist' AND s.id>? ORDER BY s.id LIMIT 100");$q->execute([$after]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as &$row){$identity=account_lifecycle_identity($pdo,(int)$row['studio_id']);$row['account_id']=$identity['account_id'];$row['artist_name']=studio_scoped_display_name((int)$row['studio_id'],(string)$row['artist_name']);$row=protected_account_add_fields($row,(int)$row['studio_id']);$row['is_test']=(bool)$identity['is_test'];$row['lifecycle_state']=$identity['state'];$row['website_address']=$row['slug']?microsite_site_url(['slug'=>$row['slug']]):'';unset($row['slug']);}return $rows;
}

function account_lifecycle_classify(PDO $pdo,string $accountId,bool $isTest):void
{
    protected_account_require_internal_reclassification($pdo,$accountId);
    $q=$pdo->prepare("UPDATE account_lifecycle SET is_test=? WHERE account_id=? AND state='active'");$q->execute([(int)$isTest,$accountId]);
}

/** One named lock also used by authenticated Studio requests, so in-flight writes finish first. */
function account_lifecycle_lock(PDO $pdo,int $studioId):void
{
    $key='museum-account-'.substr(hash('sha256',(string)$pdo->query('SELECT DATABASE()')->fetchColumn()),0,16).'-'.$studioId;
    $q=$pdo->prepare('SELECT GET_LOCK(?,10)');$q->execute([$key]);if((int)$q->fetchColumn()!==1)throw new RuntimeException('The studio is busy. Please retry.');
}
function account_lifecycle_unlock(PDO $pdo,int $studioId):void
{
    $key='museum-account-'.substr(hash('sha256',(string)$pdo->query('SELECT DATABASE()')->fetchColumn()),0,16).'-'.$studioId;
    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
}

function account_lifecycle_request_lock(PDO $pdo,int $studioId):void
{
    static $held=[];
    if(isset($held[$studioId]))return;
    account_lifecycle_lock($pdo,$studioId);$held[$studioId]=true;
    register_shutdown_function(static function()use($pdo,$studioId){account_lifecycle_unlock($pdo,$studioId);});
}

function account_lifecycle_delete(PDO $pdo,string $accountId,string $operator,bool $testOnly=false):array
{
    if(!preg_match('/^[a-f0-9]{32}$/D',$accountId)||$operator===''||strlen($operator)>120)throw new InvalidArgumentException('Choose the exact account to delete.');
    protected_account_require_lifecycle_change($pdo,$accountId,$operator);
    $q=$pdo->prepare('SELECT * FROM account_lifecycle WHERE account_id=?');$q->execute([$accountId]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new InvalidArgumentException('Account not found.');
    if($row['state']==='deleted')return ['account_id'=>$accountId,'status'=>'deleted'];
    $sid=(int)$row['studio_id'];
    account_lifecycle_lock($pdo,$sid);
    try{
        $pdo->beginTransaction();
        $q=$pdo->prepare('SELECT * FROM account_lifecycle WHERE account_id=? FOR UPDATE');$q->execute([$accountId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if($row['state']==='deleted'){$pdo->commit();return ['account_id'=>$accountId,'status'=>'deleted'];}
        if($testOnly&&!$row['is_test'])throw new InvalidArgumentException('Bulk deletion is restricted to test accounts.');
        $q=$pdo->prepare('SELECT * FROM studios WHERE id=? FOR UPDATE');$q->execute([$sid]);$studio=$q->fetch(PDO::FETCH_ASSOC);
        if(!$studio||$studio['account_kind']!=='artist')throw new RuntimeException('Artist account unavailable.');
        // Live external payment state requires a separately recorded financial disposition.
        $columns=$pdo->query('SHOW COLUMNS FROM payment_connections')->fetchAll(PDO::FETCH_COLUMN);
        $environment=in_array('environment',$columns,true)?'environment':(in_array('mode',$columns,true)?'mode':null);
        if($environment){$q=$pdo->prepare("SELECT COUNT(*) FROM payment_connections WHERE studio_id=? AND `$environment`='live'");$q->execute([$sid]);if((int)$q->fetchColumn()>0)throw new AccountLifecycleOperationException('live_payment_connections','Live payment connections must be disconnected and billing settled before deletion.');}
        $pdo->prepare("UPDATE studios SET status='deleting' WHERE id=?")->execute([$sid]);
        $pdo->prepare("UPDATE account_lifecycle SET state='deleting',operator_id=?,error_code=NULL WHERE account_id=?")->execute([$operator,$accountId]);
        $pdo->prepare("UPDATE account_welcome_events SET state='cancelled',payload_json='{}' WHERE account_id=?")->execute([$accountId]);
        $pdo->commit();
        account_lifecycle_hide_uploads($sid);
        account_lifecycle_remove_imports($pdo,$sid);
        account_lifecycle_remove_files($sid);
        $pdo->beginTransaction();
        $userQuery=$pdo->prepare('SELECT user_id FROM studio_memberships WHERE studio_id=?');$userQuery->execute([$sid]);$userIds=array_unique(array_merge($userQuery->fetchAll(PDO::FETCH_COLUMN),[$studio['owner_user_id']]));
        account_lifecycle_remove_records($pdo,$sid,(bool)$row['is_test']);
        foreach($userIds as $uid){
            account_lifecycle_remove_unowned_user($pdo,(int)$uid);
        }
        $pdo->prepare('DELETE FROM account_welcome_events WHERE account_id=?')->execute([$accountId]);
        $pdo->prepare("UPDATE account_lifecycle SET state='deleted',deleted_at=?,error_code=NULL WHERE account_id=?")->execute([gmdate('Y-m-d H:i:s'),$accountId]);
        $pdo->commit();return ['account_id'=>$accountId,'status'=>'deleted'];
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        $pdo->prepare("UPDATE account_lifecycle SET error_code='cleanup_incomplete' WHERE account_id=? AND state='deleting'")->execute([$accountId]);
        throw $e;
    }finally{account_lifecycle_unlock($pdo,$sid);}
}

function account_lifecycle_remove_unowned_user(PDO $pdo,int $userId):void
{
    $q=$pdo->prepare('SELECT (SELECT COUNT(*) FROM studio_memberships WHERE user_id=?)+(SELECT COUNT(*) FROM studios WHERE owner_user_id=?)');$q->execute([$userId,$userId]);
    if((int)$q->fetchColumn()!==0)return;
    $pdo->prepare('DELETE FROM audit_log WHERE user_id=?')->execute([$userId]);
    $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$userId]);
}

/** Private import artifacts must be gone before any database ownership evidence is erased. */
function account_lifecycle_remove_imports(PDO $pdo,int $studioId):void
{
    $q=$pdo->prepare('SELECT batch_token,staged_images_json FROM migration_batches WHERE studio_id=?');$q->execute([$studioId]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $batch){
        $configured=private_data_imports_root(false);
        if(!is_dir($configured)){
            if((json_decode((string)$batch['staged_images_json'],true)?:[])!==[])throw new RuntimeException('Private import storage must be connected before cleanup can finish.');
            continue;
        }
        $root=museum_import_validate_private_root($configured,public_path());$token=(string)$batch['batch_token'];
        if(!preg_match('/^[a-f0-9]{48,64}$/D',$token))throw new RuntimeException('Import cleanup identity is invalid.');
        if(file_exists($root.DIRECTORY_SEPARATOR.$token)||glob($root.DIRECTORY_SEPARATOR.'.deleting-'.$token.'-*')){
            $python=(string)config('lifecycle.cleanup_python','');
            if(PHP_OS_FAMILY==='Windows'||$python===''||!is_file($python)||!is_executable($python)||!function_exists('proc_open'))throw new RuntimeException('Secure private import cleanup is not configured on this host.');
            // Argument arrays bypass the shell. The worker uses directory handles and
            // O_NOFOLLOW, shares the import batch lock, and accepts one exact token.
            $process=proc_open([$python,__DIR__.'/account_lifecycle_cleanup.py',$root,$token],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if(!is_resource($process))throw new RuntimeException('Secure private import cleanup could not start.');
            foreach($pipes as $pipe)fclose($pipe);
            if(proc_close($process)!==0)throw new RuntimeException('Secure private import cleanup is incomplete.');
            clearstatcache();
            if(file_exists($root.DIRECTORY_SEPARATOR.$token)||glob($root.DIRECTORY_SEPARATOR.'.deleting-'.$token.'-*'))throw new RuntimeException('Private import files remain after cleanup.');
        }
    }
}

/** Claim public uploads into private storage before a potentially interrupted cleanup. */
function account_lifecycle_hide_uploads(int $studioId):void
{
    $source=public_path('uploads').'/'.$studioId;
    if(!file_exists($source)&&!is_link($source))return;
    if($studioId<1||is_link($source)||realpath($source)===false||dirname(realpath($source))!==realpath(public_path('uploads')))throw new RuntimeException('Upload storage boundary could not be verified.');
    $base=private_data_path('account-deletions');
    if(!is_dir($base)&&!mkdir($base,0700,true))throw new RuntimeException('Private cleanup storage unavailable.');
    if(is_link($base)||dirname(realpath($base))!==realpath(private_data_path()))throw new RuntimeException('Private cleanup storage boundary could not be verified.');
    $destination=$base.'/'.$studioId;
    if(file_exists($destination)||!rename($source,$destination))throw new RuntimeException('Uploads could not be withdrawn for cleanup.');
}

/** Delete only explicitly tenant-owned roots. Never follow symbolic links. */
function account_lifecycle_remove_files(int $studioId):void
{
    if($studioId<1)throw new InvalidArgumentException('Invalid studio.');
    foreach([public_path('uploads'),private_data_path('account-deletions'),private_data_path('microsite-images'),private_data_path('microsite-logos')] as $base){
        $root=$base.'/'.$studioId;
        if(!file_exists($root)&&!is_link($root))continue;
        if(is_link($root))throw new RuntimeException('Account storage contains a link; cleanup stopped.');
        $resolved=realpath($root);$parent=realpath($base);
        if(!$resolved||!$parent||dirname($resolved)!==$parent)throw new RuntimeException('Account storage boundary could not be verified.');
        $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($iterator as $file){if($file->isLink())throw new RuntimeException('Account storage contains a link; cleanup stopped.');if($file->isDir()){if(!rmdir($file->getPathname()))throw new RuntimeException('Folder cleanup failed.');}elseif(!unlink($file->getPathname()))throw new RuntimeException('File cleanup failed.');}
        if(!rmdir($resolved))throw new RuntimeException('Folder cleanup failed.');
    }
}

/** Inventory current schema, including indirect ownership, without disabling foreign keys. */
function account_lifecycle_remove_records(PDO $pdo,int $studioId,bool $releaseAddress):void
{
    $columns=$pdo->query('SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_ASSOC);
    $owned=[];
    foreach($columns as $c)if($c['COLUMN_NAME']==='studio_id'&&!in_array($c['TABLE_NAME'],['account_lifecycle','microsite_slug_history'],true))$owned[$c['TABLE_NAME']]='studio_id='.(int)$studioId;
    if($releaseAddress)$owned['microsite_slug_history']='studio_id='.(int)$studioId;
    $owned['studios']='id='.(int)$studioId;
    $foreign=$pdo->query('SELECT TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC);
    do{$changed=false;foreach($foreign as $fk){$t=$fk['TABLE_NAME'];$p=$fk['REFERENCED_TABLE_NAME'];if(!isset($owned[$t])&&isset($owned[$p])&&$t!=='account_lifecycle'){$owned[$t]='`'.$fk['COLUMN_NAME'].'` IN (SELECT `'.$fk['REFERENCED_COLUMN_NAME'].'` FROM `'.$p.'` WHERE '.$owned[$p].')';$changed=true;}}}while($changed);
    // Children go first even for RESTRICT constraints; unknown cross-tenant references fail closed.
    while($owned){$progress=false;foreach($owned as $table=>$where){$child=false;foreach($foreign as $fk)if($fk['REFERENCED_TABLE_NAME']===$table&&$fk['TABLE_NAME']!==$table&&isset($owned[$fk['TABLE_NAME']])){$child=true;break;}if($child)continue;$pdo->exec('DELETE FROM `'.$table.'` WHERE '.$where);unset($owned[$table]);$progress=true;}if(!$progress)throw new RuntimeException('Cyclic ownership needs explicit cleanup: '.implode(',',array_keys($owned)));}
}

/** Owner-facing aggregates only: no customer contacts, private notes or provider secrets. */
function account_lifecycle_profile(PDO $pdo,string $id,bool $includeUsage=true):array
{
    if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new InvalidArgumentException('Choose an account.');
    $q=$pdo->prepare("SELECT l.account_id,l.is_test,l.state lifecycle_state,s.id studio_id,s.name studio_name,s.created_at,s.country_code,s.currency_code,s.updated_at studio_updated_at,u.id user_id,u.display_name artist_name,u.email,u.updated_at user_updated_at,u.last_login_at,m.slug,m.published_at,m.revision FROM account_lifecycle l JOIN studios s ON s.id=l.studio_id JOIN users u ON u.id=s.owner_user_id LEFT JOIN microsite_sites m ON m.studio_id=s.id WHERE l.account_id=? AND s.account_kind='artist'");$q->execute([$id]);$a=$q->fetch(PDO::FETCH_ASSOC);
    if($a)$a['artist_name']=studio_scoped_display_name((int)$a['studio_id'],(string)$a['artist_name']);
    if(!$a)throw new InvalidArgumentException('Account no longer available.');
    $sid=(int)$a['studio_id'];$a=protected_account_add_fields($a,$sid);$details=account_customer_details_state($pdo,$id);$a['details_revision']=$details['details_revision'];$a['pending_email']=$details['pending_email'];$a['is_test']=(bool)$a['is_test'];$a['website_address']=$a['slug']?microsite_site_url(['slug'=>$a['slug']]):null;$a['emergency']=account_emergency_state($pdo,$id);unset($a['slug'],$a['user_id'],$a['user_updated_at'],$a['studio_updated_at']);
    $a['usage_included']=$includeUsage;$a['usage']=null;$a['website_files']=null;$a['months']=null;$a['series']=null;
    if($includeUsage){
    $scalar=static function(string $sql)use($pdo,$sid):int{$q=$pdo->prepare($sql);$q->execute([$sid]);return (int)$q->fetchColumn();};
    $a['usage']=['artworks'=>$scalar('SELECT COUNT(*) FROM artworks WHERE studio_id=?'),'sample_artworks'=>$scalar('SELECT COUNT(*) FROM artworks WHERE studio_id=? AND is_sample=1'),'published_artworks'=>$scalar("SELECT COUNT(*) FROM artworks WHERE studio_id=? AND record_status='published'"),'draft_artworks'=>$scalar("SELECT COUNT(*) FROM artworks WHERE studio_id=? AND record_status='draft'"),'images'=>$scalar('SELECT COUNT(*) FROM artwork_images i JOIN artworks a ON a.id=i.artwork_id WHERE a.studio_id=?'),'image_bytes'=>$scalar('SELECT COALESCE(SUM(i.size_bytes),0) FROM artwork_images i JOIN artworks a ON a.id=i.artwork_id WHERE a.studio_id=?'),'contacts'=>$scalar('SELECT COUNT(*) FROM contacts WHERE studio_id=?'),'lookbooks'=>$scalar('SELECT COUNT(*) FROM lookbooks WHERE studio_id=?'),'sales_records'=>$scalar('SELECT COUNT(*) FROM sales WHERE studio_id=?'),'members'=>$scalar('SELECT COUNT(*) FROM studio_memberships WHERE studio_id=?')];
    }
    $signup=studio_setting($sid,'signup_state');
    $a['signup_complete']=is_array($signup)?(($signup['stage']??0)===5):null;
    if($includeUsage){
    $a['website_files']=['files'=>0,'bytes'=>0];
    foreach(['microsite-images','microsite-logos'] as $kind){$root=private_data_path($kind).'/'.$sid;if(is_dir($root)&&!is_link($root))foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $file){if(!$file->isLink()&&$file->isFile()){$a['website_files']['files']++;$a['website_files']['bytes']+=$file->getSize();}}}
    $months=[];$cursor=new DateTimeImmutable('first day of this month',new DateTimeZone('UTC'));$cursor=$cursor->modify('-11 months');for($i=0;$i<12;$i++){$months[]=$cursor->format('Y-m');$cursor=$cursor->modify('+1 month');}
    $a['months']=$months;$a['series']=[];
    foreach(['artworks'=>"SELECT DATE_FORMAT(created_at,'%Y-%m') month,COUNT(*) value FROM artworks WHERE studio_id=? GROUP BY month",'images'=>"SELECT DATE_FORMAT(i.created_at,'%Y-%m') month,COUNT(*) value FROM artwork_images i JOIN artworks a ON a.id=i.artwork_id WHERE a.studio_id=? GROUP BY month",'activity'=>"SELECT DATE_FORMAT(created_at,'%Y-%m') month,COUNT(*) value FROM audit_log WHERE studio_id=? GROUP BY month"] as $key=>$sql){$q=$pdo->prepare($sql);$q->execute([$sid]);$counts=array_column($q->fetchAll(PDO::FETCH_ASSOC),'value','month');$a['series'][$key]=array_map(static fn($month)=>$month<substr($a['created_at'],0,7)?null:(int)($counts[$month]??0),$months);}
    }
    $q=$pdo->prepare('SELECT event_type,created_at FROM audit_log WHERE studio_id=? ORDER BY created_at DESC,id DESC LIMIT 30');$q->execute([$sid]);$a['events']=$q->fetchAll(PDO::FETCH_ASSOC);
    $q=$pdo->prepare('SELECT provider,environment,lifecycle_state status FROM payment_connections WHERE studio_id=?');$q->execute([$sid]);$a['checkout_connections']=$q->fetchAll(PDO::FETCH_ASSOC);
    $a['observed_at']=time();return $a;
}
