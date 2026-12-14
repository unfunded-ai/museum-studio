<?php

declare(strict_types=1);

require dirname(__DIR__).'/public/app/studio_backup_lib.php';
function settings_test(bool $value,string $message):void{if(!$value)throw new RuntimeException($message);}
putenv('STUDIO_BACKUP_WRAP_KEY_HEX');putenv('STUDIO_BACKUP_DESTINATION');
$file=sys_get_temp_dir().DIRECTORY_SEPARATOR.'museum-backup-settings-'.bin2hex(random_bytes(6)).'.env';
try{
    settings_test(studio_backup_load_settings($file)===[],'A missing settings file produced settings.');
    $fake=str_repeat('ab',32);
    file_put_contents($file,"# private\nSTUDIO_BACKUP_WRAP_KEY_HEX=\"$fake\"\nSTUDIO_BACKUP_DESTINATION = /home/x/studio-backups\nDB_PASSWORD=ignored\n\n");
    $s=studio_backup_load_settings($file);
    settings_test(($s['STUDIO_BACKUP_WRAP_KEY_HEX']??'')===$fake,'The wrapping key was not read.');
    settings_test(($s['STUDIO_BACKUP_DESTINATION']??'')==='/home/x/studio-backups','The destination was not read.');
    settings_test(!isset($s['DB_PASSWORD']),'An unrelated setting was accepted.');
    putenv('STUDIO_BACKUP_DESTINATION=/elsewhere');
    settings_test(studio_backup_load_settings($file)['STUDIO_BACKUP_DESTINATION']==='/elsewhere','The environment did not take precedence.');
    settings_test(strlen(studio_backup_key_from_hex($fake))===32,'A valid key was rejected.');
    $daily=(string)file_get_contents(dirname(__DIR__).'/public/app/studio_backup_daily.php');
    settings_test(str_contains($daily,"PHP_SAPI!=='cli'"),'The daily runner is reachable from the web.');
    echo "Studio backup settings test passed.\n";
}finally{putenv('STUDIO_BACKUP_DESTINATION');if(is_file($file))unlink($file);}
