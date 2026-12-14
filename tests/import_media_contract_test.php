<?php
declare(strict_types=1);
require __DIR__.'/import_media_image_test.php';
require __DIR__.'/import_remote_fetch_test.php';
$root=dirname(__DIR__);
$runtime=file_get_contents($root.'/public/app/import_media_runtime.php');
$migration=file_get_contents($root.'/public/app/migrations.php');
$dialog=file_get_contents($root.'/public/assets/destructive-alert-dialog.js');
foreach(['migration_media_authorized','museum_import_url_queue_decrypt_lease','GET_LOCK(?,0)','RELEASE_LOCK(?)','recent>=50','disk_free_space','memory_limit=256M','cleanup_pending']as$required){
    if(!str_contains($runtime,$required))throw new RuntimeException('Image delivery boundary missing: '.$required);
}
if(!str_contains($migration,'migration_image_snapshot')||!str_contains($dialog,"fieldValue(form, 'import_name')")||!str_contains($dialog,'Recently deleted for 30 days'))throw new RuntimeException('Named, recoverable import Undo protection missing.');
echo "Import image delivery and recoverable Undo contract passed.\n";
if(PHP_OS_FAMILY!=='Windows'){
    $process=proc_open(['/usr/bin/python3',__DIR__.'/import_media_store_test.py'],[STDIN,STDOUT,STDERR],$pipes);
    if(!is_resource($process)||proc_close($process)!==0)throw new RuntimeException('POSIX private image storage checks failed.');
}
