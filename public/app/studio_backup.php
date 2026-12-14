<?php

declare(strict_types=1);

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/studio_backup_lib.php';
if(!installed())throw new RuntimeException('Museum.Studio is not installed.');
$key=studio_backup_key_from_hex((string)getenv('STUDIO_BACKUP_WRAP_KEY_HEX'));
$destination=trim((string)getenv('STUDIO_BACKUP_DESTINATION'));if($destination==='')throw new RuntimeException('STUDIO_BACKUP_DESTINATION is not configured.');
$destinationRoot=is_dir($destination)?realpath($destination):realpath(dirname($destination));
if($destinationRoot===false)throw new RuntimeException('The parent of STUDIO_BACKUP_DESTINATION must already exist.');
$destinationCandidate=str_replace('\\','/',is_dir($destination)?$destinationRoot:$destinationRoot.DIRECTORY_SEPARATOR.basename($destination));
foreach([public_path(),media_storage_root()]as$restricted){$resolved=realpath($restricted);if($resolved===false)continue;$candidateLower=strtolower(rtrim($destinationCandidate,'/'));$resolvedLower=strtolower(rtrim(str_replace('\\','/',$resolved),'/'));if($candidateLower===$resolvedLower||str_starts_with($candidateLower.'/',$resolvedLower.'/'))throw new RuntimeException('Backups must be stored outside the public site and outside live media storage.');}
$temporary=sys_get_temp_dir().DIRECTORY_SEPARATOR.'museum-studio-backup-'.bin2hex(random_bytes(10));if(!mkdir($temporary,0700))throw new RuntimeException('The private backup workspace could not be created.');$plain=$temporary.DIRECTORY_SEPARATOR.'archive.plain';$encrypted=$temporary.DIRECTORY_SEPARATOR.'archive.fbs';$mediaLock=null;$snapshot=false;$pdo=db();
try{
    $mediaLock=media_maintenance_lock(LOCK_SH);
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'&&!$pdo->inTransaction()){$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');$snapshot=true;}
    try{$manifest=studio_backup_build_plain($plain,$pdo,media_storage_root(),[],public_path());if($snapshot){$pdo->commit();$snapshot=false;}}finally{media_maintenance_unlock($mediaLock);$mediaLock=null;}
    $receipt=studio_backup_encrypt($plain,$encrypted,$key);$target=studio_backup_publish_local($encrypted,$destination,$receipt+['manifest_hash'=>hash('sha256',json_encode($manifest,JSON_THROW_ON_ERROR))]);echo 'Backup verified: '.basename($target).' ('.$receipt['sha256'].")\n";
}finally{if($snapshot&&$pdo->inTransaction())$pdo->rollBack();media_maintenance_unlock($mediaLock);foreach([$plain,$encrypted]as$file)if(is_file($file))unlink($file);@rmdir($temporary);}
