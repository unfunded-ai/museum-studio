<?php

declare(strict_types=1);

const STUDIO_BACKUP_MAGIC = "MUSEUM-STUDIO-BACKUP-1\n";
const STUDIO_BACKUP_PLAIN_MAGIC = "MUSEUM-STUDIO-PLAIN-1\n";
const STUDIO_BACKUP_CHUNK_BYTES = 1048576;

function studio_backup_key_from_hex(string $hex): string
{
    if(preg_match('/^[a-f0-9]{64}$/D',$hex)!==1)throw new RuntimeException('The backup wrapping key must be exactly 64 lowercase hexadecimal characters.');
    $key=hex2bin($hex);if($key===false||strlen($key)!==32)throw new RuntimeException('The backup wrapping key is invalid.');return $key;
}

function studio_backup_safe_relative(string $path): string
{
    $path=str_replace('\\','/',trim($path));
    if($path===''||str_starts_with($path,'/')||str_contains($path,"\0")||str_contains('/'.$path.'/','/../')||preg_match('~^[A-Za-z]:~',$path))throw new RuntimeException('The backup contains an unsafe path.');
    return $path;
}

function studio_backup_encode_row(array $row): array
{
    foreach ($row as $column => $value) {
        if (is_string($value) && preg_match('//u', $value) !== 1) {
            $row[$column] = ['__museum_binary_v1' => base64_encode($value)];
        }
    }
    return $row;
}

function studio_backup_decode_row(array $row): array
{
    foreach ($row as $column => $value) {
        if (is_array($value) && count($value) === 1 && isset($value['__museum_binary_v1']) && is_string($value['__museum_binary_v1'])) {
            $decoded = base64_decode($value['__museum_binary_v1'], true);
            if ($decoded === false) throw new RuntimeException('A binary database value in the backup is invalid.');
            $row[$column] = $decoded;
        }
    }
    return $row;
}

function studio_backup_write_record($stream,array $record):void
{
    $json=json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);$length=str_pad(dechex(strlen($json)),16,'0',STR_PAD_LEFT);
    if(fwrite($stream,$length."\n".$json."\n")!==18+strlen($json))throw new RuntimeException('The backup archive could not be written.');
}

function studio_backup_read_record($stream):?array
{
    $lengthLine=fgets($stream);if($lengthLine===false)return null;$lengthLine=rtrim($lengthLine,"\r\n");
    if(preg_match('/^[a-f0-9]{16}$/D',$lengthLine)!==1)throw new RuntimeException('The backup record length is invalid.');$length=hexdec($lengthLine);if($length<2||$length>32*1024*1024)throw new RuntimeException('The backup record is outside safe bounds.');
    $json='';while(strlen($json)<$length&&!feof($stream)){$part=fread($stream,$length-strlen($json));if($part===false||$part==='')break;$json.=$part;}
    if(strlen($json)!==$length||fread($stream,1)!=="\n")throw new RuntimeException('The backup record is truncated.');$record=json_decode($json,true,64,JSON_THROW_ON_ERROR);if(!is_array($record))throw new RuntimeException('The backup record is invalid.');return $record;
}

function studio_backup_database_tables(PDO $pdo):array
{
    $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if($driver==='mysql')return array_map('strval',$pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
    if($driver==='sqlite')return array_map('strval',$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN));
    throw new RuntimeException('This database driver is not supported by Studio backup.');
}

function studio_backup_table_schema(PDO $pdo,string $table):string
{
    if(preg_match('/^[A-Za-z0-9_]+$/D',$table)!==1)throw new RuntimeException('Unsafe table name.');$driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if($driver==='mysql'){$row=$pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM);return (string)($row[1]??'');}
    $q=$pdo->prepare("SELECT sql FROM sqlite_master WHERE type='table' AND name=?");$q->execute([$table]);return (string)$q->fetchColumn();
}

function studio_backup_build_plain(string $output,?PDO $pdo,string $mediaRoot,array $fixtureTables=[],string $publicRoot=""):array
{
    $stream=fopen($output,'x+b');if($stream===false)throw new RuntimeException('The temporary backup archive could not be created.');@chmod($output,0600);$rows=[];$files=[];
    try{
        fwrite($stream,STUDIO_BACKUP_PLAIN_MAGIC);
        if($pdo!==null){
            foreach(studio_backup_database_tables($pdo)as$table){$schema=studio_backup_table_schema($pdo,$table);studio_backup_write_record($stream,['type'=>'table','name'=>$table,'schema'=>$schema]);$rows[$table]=0;$offset=0;
                do{$query=$pdo->query("SELECT * FROM `{$table}` LIMIT 250 OFFSET {$offset}");$batch=$query->fetchAll(PDO::FETCH_ASSOC);foreach($batch as$row){studio_backup_write_record($stream,['type'=>'row','table'=>$table,'data'=>studio_backup_encode_row($row)]);$rows[$table]++;}$offset+=count($batch);}while(count($batch)===250);
            }
        }else foreach($fixtureTables as$table=>$fixture){studio_backup_write_record($stream,['type'=>'table','name'=>$table,'schema'=>(string)($fixture['schema']??'')]);$rows[$table]=0;foreach((array)($fixture['rows']??[])as$row){studio_backup_write_record($stream,['type'=>'row','table'=>$table,'data'=>studio_backup_encode_row($row)]);$rows[$table]++;}}
        // Keep existing private paths stable. Public media restores beneath public/
        // in the isolated destination, never directly into a running website.
        $roots=[''=>$mediaRoot];$publicCanonical=null;
        if($publicRoot!==''){
            $publicCanonical=realpath($publicRoot);
            if($publicCanonical===false||!is_dir($publicCanonical))throw new RuntimeException('The public media root does not exist.');
            $roots['public/uploads']=rtrim($publicRoot,'/\\').'/uploads';
            $roots['public/assets/signup-samples']=rtrim($publicRoot,'/\\').'/assets/signup-samples';
        }
        foreach($roots as $prefix=>$sourceRoot){
        if(is_link($sourceRoot))throw new RuntimeException('A media root is a symbolic link; backup stopped.');
        $root=realpath($sourceRoot);
        if($prefix!==''&&$root!==false&&!str_starts_with($root.DIRECTORY_SEPARATOR,$publicCanonical.DIRECTORY_SEPARATOR))throw new RuntimeException('Public media resolves outside the public root.');
        if($root!==false){$iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS));foreach($iterator as$file){if($file->isLink())throw new RuntimeException('Private media contains a symbolic link; backup stopped.');if(!$file->isFile())continue;$relative=studio_backup_safe_relative(($prefix!==''?$prefix.'/':'').str_replace('\\','/',substr($file->getPathname(),strlen($root)+1)));if(isset($files[$relative]))throw new RuntimeException('Media roots contain a duplicate archive path.');$size=$file->getSize();$hash=hash_file('sha256',$file->getPathname());if($hash===false)throw new RuntimeException('A private media file could not be hashed.');$files[$relative]=['size'=>$size,'sha256'=>$hash];studio_backup_write_record($stream,['type'=>'file_begin','path'=>$relative,'size'=>$size,'sha256'=>$hash]);$input=fopen($file->getPathname(),'rb');if($input===false)throw new RuntimeException('A private media file could not be read.');while(!feof($input)){$chunk=fread($input,524288);if($chunk===false)throw new RuntimeException('A private media file could not be read.');if($chunk!=='')studio_backup_write_record($stream,['type'=>'file_chunk','data'=>base64_encode($chunk)]);}fclose($input);studio_backup_write_record($stream,['type'=>'file_end','path'=>$relative]);}}
        }
        $manifest=['format'=>1,'created_at'=>gmdate('c'),'rows'=>$rows,'files'=>$files];studio_backup_write_record($stream,['type'=>'manifest','data'=>$manifest]);fflush($stream);return $manifest;
    }finally{fclose($stream);}
}

function studio_backup_encrypt(string $plain,string $encrypted,string $wrappingKey):array
{
    if(!function_exists('openssl_encrypt'))throw new RuntimeException('The OpenSSL extension is required for encrypted Studio backups.');
    $input=fopen($plain,'rb');$output=fopen($encrypted,'x+b');if($input===false||$output===false)throw new RuntimeException('The encrypted backup could not be opened.');@chmod($encrypted,0600);
    try{$dataKey=random_bytes(32);$backupId=gmdate('Ymd-His').'-'.bin2hex(random_bytes(8));$wrapNonce=random_bytes(12);$wrapTag='';$wrapped=openssl_encrypt($dataKey,'aes-256-gcm',$wrappingKey,OPENSSL_RAW_DATA,$wrapNonce,$wrapTag,$backupId,16);if($wrapped===false)throw new RuntimeException('The backup key could not be wrapped.');$noncePrefix=random_bytes(8);$header=['backup_id'=>$backupId,'created_at'=>gmdate('c'),'cipher'=>'AES-256-GCM-chunks','chunk_bytes'=>STUDIO_BACKUP_CHUNK_BYTES,'wrapped_key'=>base64_encode($wrapped),'wrap_nonce'=>base64_encode($wrapNonce),'wrap_tag'=>base64_encode($wrapTag),'nonce_prefix'=>base64_encode($noncePrefix)];$headerJson=json_encode($header,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);fwrite($output,STUDIO_BACKUP_MAGIC.pack('N',strlen($headerJson)).$headerJson);$counter=0;while(!feof($input)){$plainChunk=fread($input,STUDIO_BACKUP_CHUNK_BYTES);if($plainChunk===false)throw new RuntimeException('The backup source could not be read.');if($plainChunk==='')break;$nonce=$noncePrefix.pack('N',$counter);$tag='';$cipher=openssl_encrypt($plainChunk,'aes-256-gcm',$dataKey,OPENSSL_RAW_DATA,$nonce,$tag,$backupId.'|'.$counter,16);if($cipher===false)throw new RuntimeException('A backup chunk could not be encrypted.');fwrite($output,pack('N',strlen($cipher)).$cipher.$tag);$counter++;}fwrite($output,pack('N',0));fflush($output);$hash=hash_file('sha256',$encrypted);if($hash===false)throw new RuntimeException('The encrypted backup could not be hashed.');return ['backup_id'=>$backupId,'sha256'=>$hash,'bytes'=>filesize($encrypted),'chunks'=>$counter];}finally{fclose($input);fclose($output);}
}

function studio_backup_decrypt(string $encrypted,string $plain,string $wrappingKey):array
{
    if(!function_exists('openssl_decrypt'))throw new RuntimeException('The OpenSSL extension is required for Studio restore drills.');
    $input=fopen($encrypted,'rb');$output=fopen($plain,'x+b');if($input===false||$output===false)throw new RuntimeException('The restore drill could not open its files.');@chmod($plain,0600);
    try{if(fread($input,strlen(STUDIO_BACKUP_MAGIC))!==STUDIO_BACKUP_MAGIC)throw new RuntimeException('This is not a Museum.Studio backup.');$lengthRaw=fread($input,4);if(strlen($lengthRaw)!==4)throw new RuntimeException('The backup header is truncated.');$length=unpack('N',$lengthRaw)[1];if($length<2||$length>65536)throw new RuntimeException('The backup header is invalid.');$header=json_decode((string)fread($input,$length),true,32,JSON_THROW_ON_ERROR);$backupId=(string)($header['backup_id']??'');$wrapped=base64_decode((string)($header['wrapped_key']??''),true);$wrapNonce=base64_decode((string)($header['wrap_nonce']??''),true);$wrapTag=base64_decode((string)($header['wrap_tag']??''),true);$noncePrefix=base64_decode((string)($header['nonce_prefix']??''),true);if($wrapped===false||$wrapNonce===false||$wrapTag===false||$noncePrefix===false||strlen($noncePrefix)!==8)throw new RuntimeException('The backup key header is invalid.');$dataKey=openssl_decrypt($wrapped,'aes-256-gcm',$wrappingKey,OPENSSL_RAW_DATA,$wrapNonce,$wrapTag,$backupId);if($dataKey===false||strlen($dataKey)!==32)throw new RuntimeException('The backup key is wrong or the backup was altered.');$counter=0;while(true){$raw=fread($input,4);if(strlen($raw)!==4)throw new RuntimeException('The encrypted backup is truncated.');$chunkLength=unpack('N',$raw)[1];if($chunkLength===0)break;if($chunkLength>STUDIO_BACKUP_CHUNK_BYTES+32)throw new RuntimeException('An encrypted backup chunk is too large.');$cipher='';while(strlen($cipher)<$chunkLength){$part=fread($input,$chunkLength-strlen($cipher));if($part===false||$part==='')break;$cipher.=$part;}$tag=fread($input,16);if(strlen($cipher)!==$chunkLength||strlen($tag)!==16)throw new RuntimeException('The encrypted backup is truncated.');$plainChunk=openssl_decrypt($cipher,'aes-256-gcm',$dataKey,OPENSSL_RAW_DATA,$noncePrefix.pack('N',$counter),$tag,$backupId.'|'.$counter);if($plainChunk===false)throw new RuntimeException('The backup is damaged or has been tampered with.');fwrite($output,$plainChunk);$counter++;}if(!feof($input)&&fread($input,1)!==false&&!feof($input))throw new RuntimeException('The backup has unexpected trailing data.');fflush($output);return ['backup_id'=>$backupId,'chunks'=>$counter];}catch(Throwable $exception){fclose($output);$output=null;if(is_file($plain))unlink($plain);throw $exception;}finally{fclose($input);if(is_resource($output))fclose($output);}
}

function studio_backup_restore_plain(string $plain,?PDO $pdo,string $targetMedia):array
{
    if(file_exists($targetMedia)){if(!is_dir($targetMedia)||count(scandir($targetMedia))>2)throw new RuntimeException('The restore media destination must be a new empty directory.');}elseif(!mkdir($targetMedia,0750,true))throw new RuntimeException('The restore media destination could not be created.');
    $stream=fopen($plain,'rb');if($stream===false)throw new RuntimeException('The decrypted backup could not be opened.');$observedRows=[];$observedFiles=[];$fileState=null;$manifest=null;
    try{if(fread($stream,strlen(STUDIO_BACKUP_PLAIN_MAGIC))!==STUDIO_BACKUP_PLAIN_MAGIC)throw new RuntimeException('The decrypted archive format is invalid.');if($pdo&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET FOREIGN_KEY_CHECKS=0');while(($record=studio_backup_read_record($stream))!==null){$type=(string)($record['type']??'');if($type==='table'){$name=(string)$record['name'];if(preg_match('/^[A-Za-z0-9_]+$/D',$name)!==1)throw new RuntimeException('Unsafe table in backup.');if($pdo)$pdo->exec((string)$record['schema']);$observedRows[$name]=0;}elseif($type==='row'){$table=(string)$record['table'];$data=$record['data']??null;if(!isset($observedRows[$table])||!is_array($data))throw new RuntimeException('A database row is out of order.');$data=studio_backup_decode_row($data);if($pdo){$columns=array_keys($data);foreach($columns as$column)if(preg_match('/^[A-Za-z0-9_]+$/D',$column)!==1)throw new RuntimeException('Unsafe column in backup.');$sql='INSERT INTO `'.$table.'` (`'.implode('`,`',$columns).'`) VALUES ('.implode(',',array_fill(0,count($columns),'?')).')';$pdo->prepare($sql)->execute(array_values($data));}$observedRows[$table]++;}elseif($type==='file_begin'){$relative=studio_backup_safe_relative((string)$record['path']);$target=rtrim($targetMedia,'/\\').DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$relative);if(!is_dir(dirname($target))&&!mkdir(dirname($target),0750,true)&&!is_dir(dirname($target)))throw new RuntimeException('A restore folder could not be created.');$handle=fopen($target.'.partial','x+b');if($handle===false)throw new RuntimeException('A restore file could not be created.');@chmod($target.'.partial',0600);$fileState=['path'=>$relative,'target'=>$target,'handle'=>$handle,'hash'=>hash_init('sha256'),'size'=>0,'expected_size'=>(int)$record['size'],'expected_hash'=>(string)$record['sha256']];}elseif($type==='file_chunk'){if(!is_array($fileState))throw new RuntimeException('A file chunk is out of order.');$bytes=base64_decode((string)($record['data']??''),true);if($bytes===false)throw new RuntimeException('A file chunk is invalid.');fwrite($fileState['handle'],$bytes);hash_update($fileState['hash'],$bytes);$fileState['size']+=strlen($bytes);}elseif($type==='file_end'){if(!is_array($fileState)||(string)$record['path']!==$fileState['path'])throw new RuntimeException('A restored file ended unexpectedly.');fclose($fileState['handle']);$hash=hash_final($fileState['hash']);if($fileState['size']!==$fileState['expected_size']||!hash_equals($fileState['expected_hash'],$hash)){unlink($fileState['target'].'.partial');throw new RuntimeException('A restored media file failed verification.');}rename($fileState['target'].'.partial',$fileState['target']);$observedFiles[$fileState['path']]=['size'=>$fileState['size'],'sha256'=>$hash];$fileState=null;}elseif($type==='manifest'){$manifest=$record['data']??null;}else throw new RuntimeException('The backup contains an unknown record.');}if($pdo&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET FOREIGN_KEY_CHECKS=1');if(!is_array($manifest)||($manifest['rows']??null)!==$observedRows||($manifest['files']??null)!==$observedFiles)throw new RuntimeException('The restored counts or hashes do not match the authenticated manifest.');return ['rows'=>$observedRows,'files'=>$observedFiles];}finally{if(is_array($fileState)&&is_resource($fileState['handle']))fclose($fileState['handle']);fclose($stream);}
}

function studio_backup_publish_local(string $encrypted,string $destination,array $receipt):string
{
    if(!is_dir($destination)&&!mkdir($destination,0700,true)&&!is_dir($destination))throw new RuntimeException('The backup destination could not be created.');$name='studio-backup-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(6)).'.fbs';$target=rtrim($destination,'/\\').DIRECTORY_SEPARATOR.$name;$input=fopen($encrypted,'rb');$output=fopen($target,'x+b');if($input===false||$output===false)throw new RuntimeException('The immutable backup object could not be created.');@chmod($target,0600);stream_copy_to_stream($input,$output);fflush($output);fclose($input);fclose($output);$readback=hash_file('sha256',$target);if($readback===false||!hash_equals((string)$receipt['sha256'],$readback)){unlink($target);throw new RuntimeException('Backup readback verification failed.');}$receipt+=['object'=>$name,'verified_at'=>gmdate('c')];$receiptPath=$target.'.receipt.json';file_put_contents($receiptPath,json_encode($receipt,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),LOCK_EX);@chmod($receiptPath,0600);return $target;
}

function studio_backup_retention_candidates(array $files,DateTimeImmutable $now):array
{
    $keep=[];$monthly=[];usort($files,static fn($a,$b)=>strcmp($b['date'],$a['date']));foreach($files as$file){$date=new DateTimeImmutable($file['date'],new DateTimeZone('UTC'));$age=(int)$date->diff($now)->format('%r%a');if($age<=30){$keep[$file['path']]=true;continue;}$month=$date->format('Y-m');if($age<=90&&!isset($monthly[$month])){$monthly[$month]=true;$keep[$file['path']]=true;}}return array_values(array_filter($files,static fn($file)=>!isset($keep[$file['path']])));
}

/**
 * Reads the private backup settings file (KEY=value lines). Only the two
 * backup settings are accepted, and a real environment variable always wins,
 * so the key never has to appear in a cron line or a cron email.
 */
function studio_backup_load_settings(string $file):array
{
    $allowed=['STUDIO_BACKUP_WRAP_KEY_HEX','STUDIO_BACKUP_DESTINATION'];$settings=[];
    if(is_file($file)){
        $lines=file($file,FILE_IGNORE_NEW_LINES);if($lines===false)throw new RuntimeException('The private backup settings file could not be read.');
        foreach($lines as$line){$line=trim($line);if($line===''||$line[0]==='#'||!str_contains($line,'='))continue;[$name,$value]=array_map('trim',explode('=',$line,2));$value=trim($value,"\"' ");if(in_array($name,$allowed,true)&&$value!=='')$settings[$name]=$name==='STUDIO_BACKUP_WRAP_KEY_HEX'?strtolower($value):$value;}
    }
    foreach($allowed as$name){$env=getenv($name);if(is_string($env)&&trim($env)!=='')$settings[$name]=trim($env);}
    return $settings;
}
