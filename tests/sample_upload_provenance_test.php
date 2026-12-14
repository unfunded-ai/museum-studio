<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
$root=dirname(__DIR__);$temp=sys_get_temp_dir().'/sample-upload-'.bin2hex(random_bytes(8));
function config(string $key,mixed $fallback=null):mixed{return $key==='media.storage_path'?$GLOBALS['temp']:$fallback;}
function public_path(string $path=''):string{return $GLOBALS['root'].'/public/'.$path;}
require $root.'/public/app/media.php';require $root.'/public/app/microsite_images.php';require $root.'/public/app/microsite_logo.php';
$source=$root.'/public/assets/signup-samples/painting-01-main.webp';$sample=(string)file_get_contents($source);
foreach(['website photo'=>fn()=>microsite_image_encode($sample),'website logo'=>fn()=>microsite_logo_encode($sample),'artwork'=>fn()=>media_store_uploaded_image(777799,'artworks/1',['tmp_name'=>$source,'mime'=>'image/webp']),'profile'=>fn()=>media_store_uploaded_image(777799,'profile',['tmp_name'=>$source,'mime'=>'image/webp']),'room photo'=>fn()=>media_store_uploaded_image(777799,'wall-views/'.str_repeat('a',48),['tmp_name'=>$source,'mime'=>'image/webp'])] as $kind=>$upload){
 $blocked=false;try{$upload();}catch(InvalidArgumentException $e){$blocked=str_contains($e->getMessage(),'sample artwork');}
 if(!$blocked)throw new RuntimeException('Unchanged raw sample accepted as '.$kind);
 echo 'PASS unchanged raw sample rejected before encoding as '.$kind."\n";
}
$canvas=imagecreatetruecolor(2,2);imagefill($canvas,0,0,imagecolorallocate($canvas,71,93,115));ob_start();imagepng($canvas);$own=(string)ob_get_clean();imagedestroy($canvas);
if(array_slice(getimagesizefromstring(microsite_image_encode($own)),0,2)!==[2,2]||array_slice(getimagesizefromstring(microsite_logo_encode($own)),0,2)!==[2,2])throw new RuntimeException('Original image rejected');
echo "PASS original photo and logo still encode\n";

if(is_dir($temp))throw new RuntimeException('Rejected sample upload created a destination directory');
$ownUpload=tempnam(sys_get_temp_dir(),'own-upload-');file_put_contents($ownUpload,$own);$stored=null;
try{
 $stored=media_store_uploaded_image(777799,'artworks/1',['tmp_name'=>$ownUpload,'mime'=>'image/png']);
 if($stored['width']!==2||$stored['height']!==2||$stored['mime']!=='image/png')throw new RuntimeException('Genuine artwork upload changed dimensions or format');
 echo "PASS genuine artwork upload keeps dimensions and format\n";
}finally{
 unlink($ownUpload);
 if(is_array($stored)){unlink($stored['absolute_path']);$dir=dirname($stored['absolute_path']);while(str_starts_with($dir,$temp)&&is_dir($dir)){rmdir($dir);if($dir===$temp)break;$dir=dirname($dir);}}
}

foreach(glob($root.'/public/assets/signup-samples/website-*.png') as $photo){
    $bytes=(string)file_get_contents($photo);
    foreach(['photo'=>'microsite_image_encode','logo'=>'microsite_logo_encode'] as $kind=>$encoder){
        $blocked=false;try{$encoder($bytes);}catch(InvalidArgumentException $e){$blocked=str_contains($e->getMessage(),'sample artwork');}
        if(!$blocked)throw new RuntimeException('Starter photograph accepted as '.$kind);
    }
}
echo "PASS all packaged starter photographs blocked before upload transformation\n";
