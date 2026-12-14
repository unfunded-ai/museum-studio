<?php

declare(strict_types=1);

// The one command the daily cron runs: make a verified encrypted backup, then
// prune expired ones. Settings come from a private file beside the site,
// never from the cron line, so the wrapping key is not shown in cPanel.
//
//   php <site>/app/studio_backup_daily.php
//
// Private settings file (created by the owner, permissions 600):
//   museum-studio-data/backup.env (the private data folder next to the website folder)
//     STUDIO_BACKUP_WRAP_KEY_HEX=<64 hex characters>
//   Optional: STUDIO_BACKUP_DESTINATION=<absolute path>
//   Default destination: <home>/studio-backups

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/studio_backup_lib.php';
require_once __DIR__.'/private_data.php';

// The site sits inside public_html on this host, so the account home is found
// from the system, never from the site's own folder.
$home=rtrim((string)getenv('HOME'),'/');
if($home===''&&function_exists('posix_getpwuid')&&function_exists('posix_geteuid'))$home=rtrim((string)(posix_getpwuid(posix_geteuid())['dir']??''),'/');
if($home===''||!is_dir($home))throw new RuntimeException('The account home folder could not be determined.');
if(str_contains(str_replace('\\','/',$home).'/','/public_html/'))throw new RuntimeException('The account home folder resolved inside public_html.');
$settings=studio_backup_load_settings(private_data_path('backup.env'));
$settings+=['STUDIO_BACKUP_DESTINATION'=>$home.'/studio-backups'];
if(($settings['STUDIO_BACKUP_WRAP_KEY_HEX']??'')==='')throw new RuntimeException('Backups are not activated: no wrapping key in '.private_data_path('backup.env').'.');
if(str_contains(str_replace('\\','/',$settings['STUDIO_BACKUP_DESTINATION']).'/','/public_html/'))throw new RuntimeException('Backups must never be stored inside public_html.');
foreach($settings as$name=>$value)putenv($name.'='.$value);
unset($settings);

ob_start();
require __DIR__.'/studio_backup.php';
$report=(string)ob_get_clean();echo $report;

// A harmless note for the daily GitHub alarm, which can only reach the site
// folder: the verified object's name and time. No key, data or path.
if(preg_match('/Backup verified: (studio-backup-\d{8}-\d{6}-[a-f0-9]{12}\.fbs)/',$report,$found)===1){
    $statusDir=dirname(__DIR__).'/storage';
    if(!is_dir($statusDir))@mkdir($statusDir,0750,true);
    if(is_dir($statusDir))@file_put_contents($statusDir.'/backup-status.txt','object='.$found[1]."\nverified_at=".gmdate('c')."\n",LOCK_EX);
}

$argv=['studio_backup_retention.php','--execute'];
require __DIR__.'/studio_backup_retention.php';
