<?php
declare(strict_types=1);
// One private data folder: where it is, that it is shielded, and that every part lands inside it.
define('STUDIO_OPS',true);
$tmp=sys_get_temp_dir().'/private_data_test_'.bin2hex(random_bytes(4));
$site=$tmp.'/home/public_html';
mkdir($site,0777,true);
function public_path(string $path=''):string{global $site;return $path===''?$site:$site.'/'.ltrim($path,'/');}
$GLOBALS['studio_ops_config']=[];
function config(string $key,mixed $default=null):mixed{$v=$GLOBALS['studio_ops_config'];foreach(explode('.',$key) as $s){if(!is_array($v)||!array_key_exists($s,$v))return $default;$v=$v[$s];}return $v;}
require __DIR__.'/../public/app/private_data.php';
function expect_pd(bool $ok,string $label):void{if(!$ok){fwrite(STDERR,"FAIL: $label\n");exit(1);}}
$htaccess="<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n";

// Default root: next to the website folder.
$root=$tmp.'/home/museum-studio-data';
expect_pd(private_data_path()===$root,'default root sits beside the website folder');
expect_pd(private_data_path('sessions')===$root.'/sessions','sub path joins under the root');
expect_pd(is_dir($root),'root is created on first use');
expect_pd(file_get_contents($root.'/.htaccess')===$htaccess,'.htaccess refuses all web requests');
expect_pd(is_file($root.'/index.html')&&filesize($root.'/index.html')===0,'empty index.html is written');

// Shield files come back when they go missing.
unlink($root.'/.htaccess');unlink($root.'/index.html');
private_data_path();
expect_pd(file_get_contents($root.'/.htaccess')===$htaccess&&is_file($root.'/index.html'),'shield is re-written when deleted');

// Every part lands under the root.
foreach(['sessions','studio-media','microsite-images','microsite-logos','account-deletions','imports','incidents','public-page-cache','media-accel.json','demo-studios.json'] as $part){
    expect_pd(str_starts_with(private_data_path($part),$root.'/'),"$part is under the root");
}
expect_pd(private_data_imports_root()===realpath($root.'/imports')&&(fileperms($root.'/imports')&0077)===0,'imports folder is owner-only inside the root');

// The real helpers land there too (loaded after config is available).
require_once __DIR__.'/../public/app/media.php';
require_once __DIR__.'/../public/app/microsite_images.php';
require_once __DIR__.'/../public/app/microsite_logo.php';
require_once __DIR__.'/../public/app/public_page_cache.php';
expect_pd(media_storage_root()===$root.'/studio-media','original photos');
expect_pd(str_starts_with(microsite_image_path(1,str_repeat('a',32),'png'),$root.'/microsite-images/1/'),'website photos');
expect_pd(microsite_logo_path(1,str_repeat('b',32))===$root.'/microsite-logos/1/'.str_repeat('b',32).'.png','website logo');
expect_pd(public_page_cache_directory()===$root.'/public-page-cache','page cache');
expect_pd(studio_crash_incident_dir_for_test($root),'crash reports');
function studio_crash_incident_dir_for_test(string $root):bool{require_once __DIR__.'/../public/app/crash_error.php';return studio_crash_incident_dir()===$root.'/incidents';}

// An explicit root wins; an explicit media path still wins over it.
$other=$tmp.'/elsewhere';
$GLOBALS['studio_ops_config']=['storage'=>['private_root'=>$other.'/']];
expect_pd(private_data_path('sessions')===$other.'/sessions'&&is_file($other.'/.htaccess'),'configured root wins and is shielded');
$GLOBALS['studio_ops_config']['media']=['storage_path'=>$tmp.'/photos'];
expect_pd(media_storage_root()===$tmp.'/photos','explicit media.storage_path still wins');
$GLOBALS['studio_ops_config']['imports']=['private_root'=>$tmp.'/imp'];
expect_pd(private_data_imports_root()===$tmp.'/imp','explicit imports.private_root still wins');

// Nothing was written above the home folder or into the website folder.
expect_pd(scandir($site)===['.','..'],'nothing written into the website folder');
$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
foreach($it as $f)$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());
rmdir($tmp);
echo "ok\n";
