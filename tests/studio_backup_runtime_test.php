<?php

declare(strict_types=1);

require dirname(__DIR__).'/public/app/studio_backup_lib.php';
function backup_test(bool $value,string $message):void{if(!$value)throw new RuntimeException($message);}
if(!function_exists('openssl_encrypt')){echo "Studio backup runtime test skipped: OpenSSL is unavailable.\n";exit(0);}
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'museum-backup-test-'.bin2hex(random_bytes(8));$media=$root.DIRECTORY_SEPARATOR.'media';$restored=$root.DIRECTORY_SEPARATOR.'restored';$destination=$root.DIRECTORY_SEPARATOR.'destination';mkdir($media.DIRECTORY_SEPARATOR.'7'.DIRECTORY_SEPARATOR.'artworks',0750,true);file_put_contents($media.DIRECTORY_SEPARATOR.'7'.DIRECTORY_SEPARATOR.'artworks'.DIRECTORY_SEPARATOR.'image.jpg','safe fixture bytes');
$plain=$root.DIRECTORY_SEPARATOR.'plain';$encrypted=$root.DIRECTORY_SEPARATOR.'encrypted';$decrypted=$root.DIRECTORY_SEPARATOR.'decrypted';$key=random_bytes(32);
try{
    $binary="\x00\xff\x10token";backup_test(studio_backup_decode_row(studio_backup_encode_row(['secret'=>$binary]))['secret']===$binary,'Binary database values did not survive encoding.');
    $manifest=studio_backup_build_plain($plain,null,$media,['fixture'=>['schema'=>'CREATE TABLE fixture (id INTEGER PRIMARY KEY, name TEXT)','rows'=>[['id'=>1,'name'=>'Artwork']]]]);backup_test(($manifest['rows']['fixture']??0)===1,'Fixture database rows were not archived.');
    $receipt=studio_backup_encrypt($plain,$encrypted,$key);backup_test(strlen($receipt['sha256'])===64,'Encrypted object hash is missing.');
    $wrong=false;try{studio_backup_decrypt($encrypted,$root.DIRECTORY_SEPARATOR.'wrong',random_bytes(32));}catch(RuntimeException){$wrong=true;}backup_test($wrong,'A wrong wrapping key decrypted the backup.');
    $tampered=$root.DIRECTORY_SEPARATOR.'tampered';copy($encrypted,$tampered);$handle=fopen($tampered,'r+b');fseek($handle,-20,SEEK_END);$byte=fread($handle,1);fseek($handle,-1,SEEK_CUR);fwrite($handle,chr(ord($byte)^1));fclose($handle);$blocked=false;try{studio_backup_decrypt($tampered,$root.DIRECTORY_SEPARATOR.'tampered-plain',$key);}catch(RuntimeException){$blocked=true;}backup_test($blocked,'A tampered backup was accepted.');
    studio_backup_decrypt($encrypted,$decrypted,$key);$result=studio_backup_restore_plain($decrypted,null,$restored);backup_test(($result['rows']['fixture']??0)===1,'Restore row counts do not match.');$restoredFile=$restored.DIRECTORY_SEPARATOR.'7'.DIRECTORY_SEPARATOR.'artworks'.DIRECTORY_SEPARATOR.'image.jpg';backup_test(is_file($restoredFile)&&hash_file('sha256',$restoredFile)===hash('sha256','safe fixture bytes'),'Restored media hash does not match.');
    $published=studio_backup_publish_local($encrypted,$destination,$receipt);backup_test(hash_file('sha256',$published)===$receipt['sha256']&&is_file($published.'.receipt.json'),'Published backup readback was not verified.');
    $files=[['path'=>'daily','date'=>'2026-10-01'],['path'=>'aug-new','date'=>'2026-08-01'],['path'=>'aug-old','date'=>'2026-08-15'],['path'=>'ancient','date'=>'2024-01-01'],['path'=>'june','date'=>'2026-06-15']];$remove=studio_backup_retention_candidates($files,new DateTimeImmutable('2026-10-13',new DateTimeZone('UTC')));$paths=array_column($remove,'path');backup_test(in_array('aug-new',$paths,true)&&in_array('ancient',$paths,true)&&in_array('june',$paths,true)&&!in_array('daily',$paths,true)&&!in_array('aug-old',$paths,true),'Retention did not keep 30 daily and one monthly recovery point for three months.');
    $unsafe=false;try{studio_backup_safe_relative('../outside');}catch(RuntimeException){$unsafe=true;}backup_test($unsafe,'Restore path traversal was accepted.');
}finally{$iterator=is_dir($root)?new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST):[];foreach($iterator as$file){$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());}if(is_dir($root))rmdir($root);}
echo "Studio encrypted backup and restore runtime test passed.\n";
