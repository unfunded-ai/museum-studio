<?php
declare(strict_types=1);

require_once __DIR__.'/import_remote_fetch.php';

/** Decode within the worker's memory/time limit and discard source metadata. */
function migration_media_clean_image(string $bytes): array
{
    if(strlen($bytes)>MUSEUM_IMPORT_FETCH_MAX_BYTES)throw new InvalidArgumentException('Images must be 10 MB or smaller.');
    $image=museum_import_validate_image_bytes($bytes);
    if($image['width']*$image['height']>40000000)throw new InvalidArgumentException('Images must be 40 megapixels or smaller.');
    $raster=@imagecreatefromstring($bytes);
    if(!$raster)throw new InvalidArgumentException('The linked image could not be decoded.');
    try{
        // GD can decode grayscale PNGs into a palette. Keep the clean output in
        // the already supported truecolor format without changing its pixels.
        if(!imageistruecolor($raster)&&!imagepalettetotruecolor($raster))throw new RuntimeException('The linked image could not be prepared.');
        if($image['mime_type']==='image/jpeg'&&function_exists('exif_read_data')){
            $source=tmpfile();if(!$source)throw new RuntimeException('Image orientation could not be read.');
            try{fwrite($source,$bytes);rewind($source);$orientation=(int)(@exif_read_data($source)['Orientation']??1);}finally{fclose($source);}
            if(in_array($orientation,[2,4,5,7],true))imageflip($raster,in_array($orientation,[4,5],true)?IMG_FLIP_VERTICAL:IMG_FLIP_HORIZONTAL);
            $angle=match($orientation){3=>180,5,6=>-90,7,8=>90,default=>0};
            if($angle!==0){$rotated=imagerotate($raster,$angle,0);if(!$rotated)throw new RuntimeException('Image orientation could not be preserved.');imagedestroy($raster);$raster=$rotated;}
        }
        imagealphablending($raster,false);imagesavealpha($raster,true);
        ob_start();
        try{
            $ok=match($image['mime_type']){'image/jpeg'=>imagejpeg($raster,null,90),'image/png'=>imagepng($raster,null,6),'image/webp'=>function_exists('imagewebp')&&imagewebp($raster,null,90)};
            $clean=ob_get_contents();
        }finally{ob_end_clean();}
        if(!$ok||!is_string($clean)||strlen($clean)>MUSEUM_IMPORT_FETCH_MAX_BYTES)throw new InvalidArgumentException('The prepared image exceeds 10 MB.');
        return ['bytes'=>$clean,'image'=>museum_import_validate_image_bytes($clean)];
    }finally{imagedestroy($raster);}
}

/** Small, bounded subprocess protocol. No shell, secrets in argv, or inherited environment. */
function migration_media_process(array $command, string $input, float $seconds): array
{
    if (!function_exists('proc_open')) throw new RuntimeException('The private image worker is unavailable.');
    $stdin=tmpfile();if(!$stdin)throw new RuntimeException('The image worker input is unavailable.');
    try {
        if(fwrite($stdin,$input)!==strlen($input)||!rewind($stdin))throw new RuntimeException('The image worker input is incomplete.');
        $environment=[];foreach(['SystemRoot','TEMP','TMP','TMPDIR']as$name){$value=getenv($name);if(is_string($value))$environment[$name]=$value;}
        $process=proc_open($command,[$stdin,['pipe','w'],['pipe','w']],$pipes,__DIR__,$environment,['bypass_shell'=>true]);
        if(!is_resource($process))throw new RuntimeException('The image worker could not start.');
        $output='';$errors='';$deadline=microtime(true)+$seconds;
        try {
            stream_set_blocking($pipes[1],false);stream_set_blocking($pipes[2],false);
            do {
                $output.=stream_get_contents($pipes[1])?:'';$errors.=stream_get_contents($pipes[2])?:'';
                if(strlen($output)>8192||strlen($errors)>8192||microtime(true)>$deadline)throw new RuntimeException('The private image worker exceeded its limits.');
                $status=proc_get_status($process);if(!$status['running'])break;usleep(10000);
            }while(true);
            $output.=stream_get_contents($pipes[1])?:'';
            if($status['exitcode']!==0)throw new RuntimeException('The private image worker could not safely complete.');
            $result=json_decode($output,true,16,JSON_THROW_ON_ERROR);
            if(!is_array($result))throw new RuntimeException('Invalid private image worker result.');
            return $result;
        }finally{
            if(proc_get_status($process)['running'])proc_terminate($process,9);
            fclose($pipes[1]);fclose($pipes[2]);proc_close($process);
        }
    }finally{fclose($stdin);}
}

function migration_media_php(): string
{
    $candidate=PHP_SAPI==='cli'?PHP_BINARY:(string)config('imports.php_cli',PHP_BINDIR.'/php');
    if(!is_file($candidate)||!is_executable($candidate))throw new RuntimeException('The private image worker is not configured.');
    return $candidate;
}

/** Uses the host's existing descriptor-capable Python, as private cleanup does. */
function migration_media_file(string $path,string $sha,?string $bytes=null): array
{
    $python=(string)config('imports.storage_python',config('lifecycle.cleanup_python','/usr/bin/python3'));
    if(PHP_OS_FAMILY==='Windows'||!is_file($python)||!is_executable($python))throw new RuntimeException('Secure image storage is not configured on this host.');
    $root=media_storage_root();
    if(museum_import_path_inside(public_path(),$root)||realpath($root)!==$root)throw new RuntimeException('Private image storage must be outside the website.');
    if(!str_starts_with($path,'private/'))throw new RuntimeException('Invalid private import image.');
    return migration_media_process([$python,__DIR__.'/import_media_store.py',$bytes===null?'verify':'write',$root,substr($path,8),$sha],$bytes??'',10.0);
}

function migration_media_binding(array $batch,int $row): array
{
    return ['product'=>'studio','tenant_id'=>(int)$batch['studio_id'],'batch_id'=>(int)$batch['id'],'user_id'=>(int)$batch['created_by_user_id'],'matrix_row_id'=>(string)$batch['matrix_row_id'],'source_row_number'=>$row,'preview_fingerprint'=>(string)$batch['preview_fingerprint']];
}

/** Fresh membership and capability checks, including before every outbound connection. */
function migration_media_authorized(array $batch): bool
{
    $q=db()->prepare("SELECT m.role FROM migration_batches b JOIN studio_memberships m ON m.studio_id=b.studio_id AND m.user_id=b.created_by_user_id JOIN users u ON u.id=m.user_id JOIN studios s ON s.id=m.studio_id WHERE b.id=? AND b.studio_id=? AND b.created_by_user_id=? AND b.product_scope='studio' AND b.preview_fingerprint=? AND b.status='uploaded' AND m.status='active' AND u.status='active' AND s.status='active'");
    $q->execute([(int)$batch['id'],(int)$batch['studio_id'],(int)$batch['created_by_user_id'],(string)$batch['preview_fingerprint']]);$role=$q->fetchColumn();
    return is_string($role)&&user_can(['studio_role'=>$role],'artworks.manage');
}

function migration_media_queue_record(array $row): array
{
    foreach(['studio_id'=>'tenant_id','created_by_user_id'=>'user_id','product_scope'=>'product']as$from=>$to)$row[$to]=$row[$from];
    foreach(['tenant_id','user_id','batch_id','source_row_number','url_order','attempt_count','lease_version']as$key)$row[$key]=(int)$row[$key];
    return $row;
}

/** Persist all source URLs as encrypted queue entries; ordinary row data holds opaque references only. */
function migration_media_enqueue(array $values,array $binding,string $key,string $now): array
{
    $extracted=museum_import_url_queue_extract($values,$binding,$key);
    $insert=db()->prepare("INSERT INTO migration_url_queue (studio_id,batch_id,created_by_user_id,product_scope,matrix_row_id,source_row_number,url_order,preview_fingerprint,opaque_reference,ciphertext,nonce,auth_tag,aad_hash,url_sha256,origin_host,status,created_at,updated_at) VALUES (?,?,?,'studio',?,?,?,?,?,?,?,?,?,?,?,'queued',?,?)");
    foreach($extracted['records']as$r)$insert->execute([$r['tenant_id'],$r['batch_id'],$r['user_id'],$r['matrix_row_id'],$r['source_row_number'],$r['url_order'],$r['preview_fingerprint'],$r['opaque_reference'],$r['ciphertext'],$r['nonce'],$r['auth_tag'],$r['aad_hash'],$r['url_sha256'],$r['origin_host'],$now,$now]);
    return $extracted['cells'];
}

/** Lease and process one image. Called only by the CLI worker. */
function migration_media_worker(int $queueId,int $userId): void
{
    if(PHP_SAPI!=='cli')throw new RuntimeException('Private worker only.');
    $pdo=db();$slot=null;$decoderSlot=null;
    foreach([1,2]as$number){$name='studio-import-image-worker-'.$number;$q=$pdo->prepare('SELECT GET_LOCK(?,0)');$q->execute([$name]);if((int)$q->fetchColumn()===1){$slot=$name;break;}}
    if($slot===null)throw new RuntimeException('Image preparation is busy.');
    try{
        // Two workers also bound decoder memory to 512 MiB and connections to
        // two globally. The conservative shared window bounds every narrower
        // user, tenant and origin window without trusting source metadata.
        $recent=(int)$pdo->query('SELECT COUNT(*) FROM migration_url_queue WHERE attempt_count>0 AND updated_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 60 SECOND)')->fetchColumn();
        if($recent>=50)throw new RuntimeException('Image preparation is paused until its download window resets.');
        $root=media_storage_root();$free=@disk_free_space($root);$total=@disk_total_space($root);
        if(!is_float($free)||!is_float($total)||$free-MUSEUM_IMPORT_FETCH_MAX_BYTES<max(5*1024*1024*1024,$total*0.10))throw new RuntimeException('Private image storage has insufficient reserve.');
        $decoderSlot=museum_import_acquire_decoder_slot(migration_private_root());
        migration_media_worker_execute($queueId,$userId);
    }finally{if($decoderSlot!==null)museum_import_release_decoder_slot($decoderSlot);$q=$pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$slot]);}
}

function migration_media_worker_execute(int $queueId,int $userId): void
{
    if(PHP_SAPI!=='cli')throw new RuntimeException('Private worker only.');
    $pdo=db();$q=$pdo->prepare('SELECT * FROM migration_url_queue WHERE id=? AND created_by_user_id=?');$q->execute([$queueId,$userId]);$r=$q->fetch();if(!$r)throw new RuntimeException('Image request not found.');
    $q=$pdo->prepare('SELECT * FROM migration_batches WHERE id=? AND studio_id=? AND created_by_user_id=?');$q->execute([$r['batch_id'],$r['studio_id'],$userId]);$batch=$q->fetch();if(!$batch)throw new RuntimeException('Import not found.');
    if(strtotime($batch['created_at'].' UTC')<time()-21600)throw new InvalidArgumentException('This image preparation has expired. Upload the spreadsheet again.');
    $authorized=static fn():bool=>migration_media_authorized($batch);
    $r=migration_media_queue_record($r);
    $lease=museum_import_url_queue_begin_lease($r,$authorized,static function(array $old,array $next)use($pdo):bool{
        $q=$pdo->prepare("UPDATE migration_url_queue SET status='leased',lease_token_hash=?,lease_expires_at=?,attempt_count=?,lease_version=?,updated_at=UTC_TIMESTAMP() WHERE id=? AND status=? AND lease_version=?");
        $q->execute([$next['lease_token_hash'],$next['lease_expires_at'],$next['attempt_count'],$next['lease_version'],$old['id'],$old['status'],$old['lease_version']]);return $q->rowCount()===1;
    });$r=$lease['record'];$token=$lease['lease_token'];
    $currentLease=static function(array $record,string $hash,int $version)use($pdo):bool{$q=$pdo->prepare("SELECT 1 FROM migration_url_queue WHERE id=? AND status='leased' AND lease_token_hash=? AND lease_version=? AND lease_expires_at>UTC_TIMESTAMP()");$q->execute([$record['id'],$hash,$version]);return(bool)$q->fetchColumn();};
    $status='failed';$mediaId=null;
    try{
        $opened=museum_import_url_queue_decrypt_lease($r,$token,migration_media_binding($batch,(int)$r['source_row_number']),migration_url_queue_key(),$authorized,$currentLease);
        $bytes=museum_import_fetch_https($opened['url'],static fn():bool=>$authorized()&&$currentLease($r,hash('sha256',$token),(int)$r['lease_version']));unset($opened);
        if(sample_media_bytes_are_sample($bytes))throw new InvalidArgumentException('Sample images cannot be imported as original work.');
        $clean=migration_media_clean_image($bytes);$bytes=$clean['bytes'];$image=$clean['image'];unset($clean);
        if(!$authorized())throw new RuntimeException('Import access changed.');
        $q=$pdo->prepare('SELECT id FROM migration_rows WHERE studio_id=? AND batch_id=? AND source_row_number=?');$q->execute([$batch['studio_id'],$batch['id'],$r['source_row_number']]);$rowId=(int)$q->fetchColumn();if(!$rowId)throw new RuntimeException('Import row missing.');
        $extension=match($image['mime_type']){'image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'};
        // Migration row IDs provide an allocated numeric storage slot before an artwork exists.
        // Access is always decided by the eventual image/artwork DB relationship, never this slot.
        $path=media_private_relative_path((int)$batch['studio_id'],'artworks/'.$rowId,$extension);
        $pdo->beginTransaction();
        $q=$pdo->prepare('SELECT id FROM migration_batches WHERE id=? AND studio_id=? FOR UPDATE');$q->execute([$batch['id'],$batch['studio_id']]);
        if(!$authorized()||!$currentLease($r,hash('sha256',$token),(int)$r['lease_version']))throw new RuntimeException('Import lease changed.');
        $q=$pdo->prepare("SELECT COALESCE(SUM(size_bytes),0) FROM migration_media WHERE studio_id=? AND batch_id=? AND state IN ('staging','ready','prepared')");$q->execute([$batch['studio_id'],$batch['id']]);
        if((int)$q->fetchColumn()+strlen($bytes)>512*1024*1024)throw new RuntimeException('Import image batch limit exceeded.');
        $q=$pdo->prepare("INSERT INTO migration_media (studio_id,batch_id,created_by_user_id,product_scope,matrix_row_id,preview_fingerprint,source_row_number,source_order,source_reference_sha256,origin_host,staged_path,content_sha256,size_bytes,mime_type,pixel_width,pixel_height,state,created_at,updated_at) VALUES (?,?,?,'studio',?,?,?,?,?,?,?,?,?,?,?,?,'staging',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
        $q->execute([$batch['studio_id'],$batch['id'],$userId,$batch['matrix_row_id'],$batch['preview_fingerprint'],$r['source_row_number'],$r['url_order'],hash('sha256',$r['opaque_reference']),$r['origin_host'],$path,$image['sha256'],$image['size'],$image['mime_type'],$image['width'],$image['height']]);$mediaId=(int)$pdo->lastInsertId();$pdo->commit();
        migration_media_file($path,$image['sha256'],$bytes);unset($bytes);
        if(!$authorized()||!$currentLease($r,hash('sha256',$token),(int)$r['lease_version']))throw new RuntimeException('Import access changed.');
        $pdo->prepare("UPDATE migration_media SET state='ready',updated_at=UTC_TIMESTAMP() WHERE id=? AND studio_id=? AND state='staging'")->execute([$mediaId,$batch['studio_id']]);
        $status='ready';
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        if($mediaId)$pdo->prepare("UPDATE migration_media SET state='cleanup_pending',error_code='image_preparation_failed',updated_at=UTC_TIMESTAMP() WHERE id=? AND studio_id=?")->execute([$mediaId,$batch['studio_id']]);
        if($mediaId&&isset($path)&&function_exists('queue_media_cleanup'))queue_media_cleanup($pdo,(int)$batch['studio_id'],$path,'import-preparation-failed');
        // Never copy remote URLs or provider responses into logs or row reports.
    }
    museum_import_url_queue_transition($r,$status,$token,static function(array $old,array $next,string $hash,int $version)use($pdo):bool{
        $q=$pdo->prepare('UPDATE migration_url_queue SET status=?,ciphertext=NULL,nonce=NULL,auth_tag=NULL,lease_token_hash=NULL,lease_expires_at=NULL,terminal_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=? AND status=\'leased\' AND lease_token_hash=? AND lease_version=? AND lease_expires_at>UTC_TIMESTAMP()');$q->execute([$next['status'],$old['id'],$hash,$version]);return$q->rowCount()===1;
    });
}

function migration_media_prepare(array $user,array $batch,array $mapping): array
{
    $header=(string)($mapping['images']??'');if($header==='')return [];
    if((int)$user['id']!==(int)$batch['created_by_user_id']||(int)$user['studio_id']!==(int)$batch['studio_id']||!migration_media_authorized($batch))throw new InvalidArgumentException('This import is no longer available to this account.');
    if(!in_array($header,json_decode((string)$batch['headers_json'],true)?:[],true))throw new InvalidArgumentException('Choose an image column from this spreadsheet.');
    $q=db()->prepare('SELECT source_row_number,raw_json FROM migration_rows WHERE studio_id=? AND batch_id=? ORDER BY id');$q->execute([$batch['studio_id'],$batch['id']]);$refs=[];
    foreach($q->fetchAll()as$row){$raw=json_decode($row['raw_json'],true)?:[];preg_match_all(MUSEUM_IMPORT_URL_REFERENCE_SCAN_PATTERN,(string)($raw[$header]??''),$matches);if(count($matches[0])>6)throw new InvalidArgumentException('Each work can have up to six linked images.');foreach($matches[0]as$ref)$refs[$ref]=(int)$row['source_row_number'];}
    $start=microtime(true);$images=[];
    foreach($refs as$ref=>$sourceRow){
        $q=db()->prepare('SELECT id,status,lease_expires_at FROM migration_url_queue WHERE studio_id=? AND batch_id=? AND created_by_user_id=? AND source_row_number=? AND opaque_reference=?');$q->execute([$batch['studio_id'],$batch['id'],$user['id'],$sourceRow,$ref]);$queue=$q->fetch();
        if(!$queue)throw new RuntimeException('Linked image request missing.');
        if($queue['status']==='leased'){
            if(strtotime($queue['lease_expires_at'].' UTC')>time())throw new InvalidArgumentException('Your images are being prepared. Choose Build the safe preview again shortly; nothing has been imported.');
            // A terminated worker is not retried against a possibly half-written file.
            db()->prepare("UPDATE migration_url_queue SET status='failed',ciphertext=NULL,nonce=NULL,auth_tag=NULL,lease_token_hash=NULL,lease_expires_at=NULL,terminal_at=UTC_TIMESTAMP() WHERE id=? AND status='leased' AND lease_expires_at<=UTC_TIMESTAMP()")->execute([$queue['id']]);
        }
        if(in_array($queue['status'],['queued','retry'],true)){
            if(microtime(true)-$start>15)throw new InvalidArgumentException('Your images are still being prepared. Choose Build the safe preview again to continue; nothing has been imported.');
            try{migration_media_process([migration_media_php(),'-d','memory_limit=256M',__DIR__.'/import_media_worker.php',(string)$queue['id'],(string)$user['id']],'',40.0);}catch(Throwable){throw new InvalidArgumentException('Image preparation was interrupted. Choose Build the safe preview again shortly; no works have been imported.');}
        }
        $q=db()->prepare("SELECT * FROM migration_media WHERE studio_id=? AND batch_id=? AND created_by_user_id=? AND source_reference_sha256=? AND state='ready'");$q->execute([$batch['studio_id'],$batch['id'],$user['id'],hash('sha256',$ref)]);$media=$q->fetch();
        if(!$media)throw new InvalidArgumentException('One linked image could not be prepared safely. Check that every image link is public HTTPS and points to a JPG, PNG or WebP under 10 MB, then upload a corrected spreadsheet. No works have been imported.');
        migration_media_file($media['staged_path'],$media['content_sha256']);
        $images[$ref]=['media_id'=>(int)$media['id'],'path'=>$media['staged_path'],'sha256'=>$media['content_sha256'],'original'=>'Linked image '.$sourceRow.'.'.$media['source_order'],'mime'=>$media['mime_type'],'width'=>(int)$media['pixel_width'],'height'=>(int)$media['pixel_height']];
    }
    return $images;
}
