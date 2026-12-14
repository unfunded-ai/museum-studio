<?php

declare(strict_types=1);

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/studio_backup_lib.php';
$destination=realpath(trim((string)getenv('STUDIO_BACKUP_DESTINATION')));if($destination===false||!is_dir($destination))throw new RuntimeException('The backup destination does not exist.');$execute=in_array('--execute',$argv,true);$files=[];
foreach(new DirectoryIterator($destination)as$file){if(!$file->isFile()||preg_match('/^studio-backup-(\d{8})-\d{6}-[a-f0-9]{12}\.fbs$/D',$file->getFilename(),$match)!==1)continue;$date=DateTimeImmutable::createFromFormat('!Ymd',$match[1],new DateTimeZone('UTC'));if($date)$files[]=['path'=>$file->getPathname(),'date'=>$date->format('Y-m-d')];}
$remove=studio_backup_retention_candidates($files,new DateTimeImmutable('now',new DateTimeZone('UTC')));if(!$execute){echo 'Dry run: '.count($remove)." expired backup(s) would be removed.\n";exit(0);}foreach($remove as$item){$resolved=realpath($item['path']);if($resolved===false||dirname($resolved)!==$destination)throw new RuntimeException('A retention target escaped the configured destination.');if(!unlink($resolved))throw new RuntimeException('An expired backup could not be removed.');$receipt=$resolved.'.receipt.json';if(is_file($receipt)&&dirname((string)realpath($receipt))===$destination)unlink($receipt);}echo 'Removed '.count($remove)." expired backup(s).\n";
