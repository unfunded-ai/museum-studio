<?php
declare(strict_types=1);

// Runs inside migration_database_test's isolated database and owner fixtures.
require_once dirname(__DIR__).'/public/app/platform.php';
$imageOwner=['id'=>$studios[0]['user'],'studio_id'=>$studios[0]['studio'],'currency_code'=>'USD'];
$imageToken=bin2hex(random_bytes(32));$imageFingerprint=hash('sha256','twenty-image-fixture');
$pdo->prepare("INSERT INTO migration_batches (studio_id,created_by_user_id,product_scope,batch_token,source_type,matrix_row_id,preview_fingerprint,source_filename,status,headers_json,total_rows,created_at,updated_at) VALUES (?,?,'studio',?,'generic','GENERIC-CSV-XLSX',?,'Twenty fictional works.csv','uploaded',?,20,?,?)")
    ->execute([$imageOwner['studio_id'],$imageOwner['id'],hash('sha256',$imageToken),$imageFingerprint,'["Title","Year","Image URLs"]',$now,$now]);
$imageBatchId=(int)$pdo->lastInsertId();
$imageBatch=$pdo->query('SELECT * FROM migration_batches WHERE id='.$imageBatchId)->fetch();$imageBatch['batch_token']=$imageToken;
if(!migration_media_authorized($imageBatch))throw new RuntimeException('Owned image batch was not authorized.');
$pdo->prepare("UPDATE studio_memberships SET status='suspended' WHERE studio_id=? AND user_id=?")->execute([$imageOwner['studio_id'],$imageOwner['id']]);
if(migration_media_authorized($imageBatch))throw new RuntimeException('Revoked membership retained image worker access.');
$pdo->prepare("UPDATE studio_memberships SET status='active' WHERE studio_id=? AND user_id=?")->execute([$imageOwner['studio_id'],$imageOwner['id']]);
$wrongImageOwner=$imageOwner;$wrongImageOwner['id']=$studios[1]['user'];
$rejected=false;try{migration_media_prepare($wrongImageOwner,$imageBatch,['images'=>'Image URLs']);}catch(InvalidArgumentException){$rejected=true;}
if(!$rejected)throw new RuntimeException('Another user could prepare this image batch.');

// Descriptor-relative no-follow I/O requires the same POSIX runtime as production.
if(PHP_OS_FAMILY==='Windows'){echo "Image worker ownership/revocation checks passed; POSIX image commit/Undo scenario requires Linux.\n";return;}
$GLOBALS['import_image_test_root']=sys_get_temp_dir().'/museum-import-images-'.bin2hex(random_bytes(12));
mkdir($GLOBALS['import_image_test_root'],0700);
function media_storage_root():string{return $GLOBALS['import_image_test_root'];}
$fixtureFiles=[];$fixtureDirs=[];
try{
    $raster=imagecreatetruecolor(16,12);imagefill($raster,0,0,imagecolorallocate($raster,190,80,45));ob_start();imagepng($raster);$imageBytes=ob_get_clean();imagedestroy($raster);$imageHash=hash('sha256',$imageBytes);
    for($index=1;$index<=20;$index++){
        $cells=migration_media_enqueue(['Title'=>'Fictional imported study '.$index,'Year'=>'2026','Image URLs'=>'https://images.example.test/study-'.$index.'.png?token=private-source-token'],migration_media_binding($imageBatch,$index+1),str_repeat('k',32),$now);
        if(str_contains(json_encode($cells),'private-source-token')||str_contains(json_encode($cells),'https://'))throw new RuntimeException('Source URL escaped the encrypted queue.');
        $pdo->prepare('INSERT INTO migration_rows (studio_id,batch_id,source_row_number,raw_json,created_at,updated_at) VALUES (?,?,?,?,?,?)')->execute([$imageOwner['studio_id'],$imageBatchId,$index+1,json_encode($cells),$now,$now]);$imageRowId=(int)$pdo->lastInsertId();
        $path='private/'.$imageOwner['studio_id'].'/artworks/'.$imageRowId.'/'.bin2hex(random_bytes(20)).'.png';
        migration_media_file($path,$imageHash,$imageBytes);$fixtureFiles[]=media_storage_root().'/'.substr($path,8);$fixtureDirs[]=dirname(end($fixtureFiles));
        $pdo->prepare("INSERT INTO migration_media (studio_id,batch_id,created_by_user_id,product_scope,matrix_row_id,preview_fingerprint,source_row_number,source_order,source_reference_sha256,origin_host,staged_path,content_sha256,size_bytes,mime_type,pixel_width,pixel_height,state,created_at,updated_at) VALUES (?,?,?,'studio','GENERIC-CSV-XLSX',?,?,1,?,'images.example.test',?,?,?,'image/png',16,12,'ready',?,?)")
            ->execute([$imageOwner['studio_id'],$imageBatchId,$imageOwner['id'],$imageFingerprint,$index+1,hash('sha256',$cells['Image URLs']),$path,$imageHash,strlen($imageBytes),$now,$now]);
    }
    $pdo->prepare("UPDATE migration_url_queue SET status='ready',ciphertext=NULL,nonce=NULL,auth_tag=NULL WHERE batch_id=?")->execute([$imageBatchId]);
    $pdo->prepare("INSERT INTO artworks (studio_id,created_by_user_id,inventory_id,title,category,year_created,dimension_unit,medium_materials,price_minor,currency_code,record_status,availability_status,created_at,updated_at) VALUES (?,?,'EXISTING-CONTROL','Existing work stays','Painting',2026,'in','Oil',10000,'USD','draft','available',?,?)")->execute([$imageOwner['studio_id'],$imageOwner['id'],$now,$now]);$controlId=(int)$pdo->lastInsertId();
    migration_analyze($imageOwner,$imageBatch,['title'=>'Title','year_created'=>'Year','images'=>'Image URLs']);
    $imageBatch=migration_batch($imageOwner,$imageToken);
    if((int)$imageBatch['ready_rows']!==20)throw new RuntimeException('Twenty image rows did not reach preview.');
    migration_commit($imageOwner,$imageBatch);migration_commit($imageOwner,$imageBatch);
    $imageBatch=migration_batch($imageOwner,$imageToken);
    $q=$pdo->prepare("SELECT a.id,i.id image_id,i.original_name FROM migration_rows r JOIN artworks a ON a.id=r.result_artwork_id JOIN artwork_images i ON i.artwork_id=a.id WHERE r.batch_id=? AND a.record_status='draft' AND a.deleted_at IS NULL AND i.storage_path LIKE 'private/%' ORDER BY a.id");$q->execute([$imageBatchId]);$createdImages=$q->fetchAll();
    if(count($createdImages)!==20)throw new RuntimeException('Commit or replay failed to create exactly20 private images.');
    $firstImage=$createdImages[0];
    $pdo->prepare("UPDATE artwork_images SET original_name='Edited image name' WHERE id=?")->execute([$firstImage['image_id']]);
    $rejected=false;try{migration_undo($imageOwner,$imageBatch);}catch(InvalidArgumentException){$rejected=true;}
    if(!$rejected)throw new RuntimeException('Undo removed a subsequently edited image.');
    $q->execute([$imageBatchId]);if(count($q->fetchAll())!==20)throw new RuntimeException('Rejected Undo partially removed works.');
    $pdo->prepare('UPDATE artwork_images SET original_name=? WHERE id=?')->execute([$firstImage['original_name'],$firstImage['image_id']]);
    migration_undo($imageOwner,$imageBatch);migration_undo($imageOwner,$imageBatch);
    if((int)$pdo->query('SELECT COUNT(*) FROM artworks WHERE id='.$controlId.' AND deleted_at IS NULL')->fetchColumn()!==1)throw new RuntimeException('Undo touched pre-existing work.');
    $ids=implode(',',array_map(static fn(array $r):int=>(int)$r['id'],$createdImages));
    if((int)$pdo->query("SELECT COUNT(*) FROM artworks WHERE id IN ($ids) AND deleted_at IS NOT NULL AND delete_purge_after=DATE_ADD(deleted_at,INTERVAL 30 DAY)")->fetchColumn()!==20)throw new RuntimeException('Undo did not preserve20 recoverable records.');
    if((int)$pdo->query("SELECT COUNT(*) FROM artwork_images WHERE artwork_id IN ($ids)")->fetchColumn()!==20)throw new RuntimeException('Undo discarded recoverable images.');
    echo "Twenty private image imports, replay, edited-image refusal and exact recoverable Undo passed.\n";
}finally{
    foreach($fixtureFiles as$file)if(is_file($file))unlink($file);
    foreach(array_unique($fixtureDirs)as$directory)if(is_dir($directory))rmdir($directory);
    $parent=media_storage_root().'/'.$imageOwner['studio_id'].'/artworks';if(is_dir($parent))rmdir($parent);
    $parent=media_storage_root().'/'.$imageOwner['studio_id'];if(is_dir($parent))rmdir($parent);
    rmdir(media_storage_root());
}
