<?php
declare(strict_types=1);
require dirname(__DIR__).'/public/app/studio_backup_lib.php';

function complete_media_check(bool $ok,string $message):void { if(!$ok)throw new RuntimeException($message); }
$root=sys_get_temp_dir().'/studio-backup-complete-'.bin2hex(random_bytes(8));
$private=$root.'/private';$public=$root.'/public';
$fixtures=[
    $private.'/25/artworks/871/new.jpg'=>'new private artwork',
    $public.'/uploads/studio-demo-20260827/old.jpg'=>'older uploaded artwork',
    $public.'/uploads/25/profile/portrait.jpg'=>'artist portrait',
    $public.'/assets/signup-samples/sample.jpg'=>'sample artwork',
];
try {
    foreach($fixtures as $path=>$bytes){if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);file_put_contents($path,$bytes);}
    file_put_contents($public.'/config.local.php','must never be included as media');
    $manifest=studio_backup_build_plain($root.'/plain',null,$private,[], $public);
    $expected=[
        '25/artworks/871/new.jpg'=>'new private artwork',
        'public/uploads/studio-demo-20260827/old.jpg'=>'older uploaded artwork',
        'public/uploads/25/profile/portrait.jpg'=>'artist portrait',
        'public/assets/signup-samples/sample.jpg'=>'sample artwork',
    ];
    complete_media_check(count($manifest['files'])===4,'Backup omitted legacy or sample media, or included unrelated server files.');
    $key=random_bytes(32);studio_backup_encrypt($root.'/plain',$root.'/encrypted',$key);
    studio_backup_decrypt($root.'/encrypted',$root.'/decrypted',$key);
    studio_backup_restore_plain($root.'/decrypted',null,$root.'/restored');
    foreach($expected as $path=>$bytes)complete_media_check(file_get_contents($root.'/restored/'.$path)===$bytes,'Restored image bytes do not match: '.$path);
    complete_media_check(!file_exists($root.'/restored/public/config.local.php'),'Public configuration was archived as media.');
    // Old archives keep their existing private-media paths and remain restorable.
    $legacy=studio_backup_build_plain($root.'/legacy',null,$private);
    complete_media_check(array_keys($legacy['files'])===['25/artworks/871/new.jpg'],'Legacy archive paths changed.');
    if(PHP_OS_FAMILY!=='Windows'){
        symlink($public.'/config.local.php',$public.'/uploads/escape.jpg');
        $rejected=false;try{studio_backup_build_plain($root.'/unsafe',null,$private,[],$public);}catch(RuntimeException){$rejected=true;}
        complete_media_check($rejected,'A symbolic link allowed a file outside the media root into the backup.');
        unlink($public.'/uploads/escape.jpg');
        mkdir($root.'/outside/signup-samples',0700,true);file_put_contents($root.'/outside/signup-samples/secret.jpg','outside data');
        rename($public.'/assets',$public.'/assets-saved');symlink($root.'/outside',$public.'/assets');
        $rejected=false;try{studio_backup_build_plain($root.'/unsafe-parent',null,$private,[],$public);}catch(RuntimeException){$rejected=true;}
        complete_media_check($rejected,'A linked parent directory escaped the public media root.');
    }
    echo "Complete Studio media backup and encrypted restore passed.\n";
} finally {
    if(is_dir($root)){
        $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($iterator as $file){$file->isDir()&&!$file->isLink()?rmdir($file->getPathname()):unlink($file->getPathname());}rmdir($root);
    }
}
