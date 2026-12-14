<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
require __DIR__.'/../public/app/microsite_images.php';
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
function url(string $page,array $query=[]):string{return '/?'.http_build_query(['page'=>$page]+$query);}
$source=imagecreatetruecolor(300,150);imagealphablending($source,false);imagesavealpha($source,true);
imagefill($source,0,0,imagecolorallocatealpha($source,0,0,0,127));
imagefilledrectangle($source,15,15,285,135,imagecolorallocate($source,15,55,65));
ob_start();imagewebp($source,null,80);$webp=ob_get_clean();
ob_start();imagepng($source);$png=ob_get_clean();imagedestroy($source);
$safe=microsite_image_encode($webp.'EXECUTABLE_PAYLOAD');$info=getimagesizefromstring($safe);
check($info[2]===IMAGETYPE_WEBP,'WebP upload remains WebP after safe re-encoding');
check($info[0]===300&&$info[1]===150,'WebP keeps complete image dimensions');
check(!str_contains($safe,'EXECUTABLE_PAYLOAD'),'WebP strips trailing payload');
$decoded=imagecreatefromstring($safe);check((imagecolorat($decoded,0,0)>>24)===127,'WebP transparency preserved');imagedestroy($decoded);
check(getimagesizefromstring(microsite_image_encode($png))[2]===IMAGETYPE_PNG,'existing PNG processing preserved');
$sid=999979;$webpId=bin2hex(random_bytes(16));$pngId=bin2hex(random_bytes(16));
$webpPath=microsite_image_path($sid,$webpId,'webp');$pngPath=microsite_image_path($sid,$pngId);
check(str_ends_with($webpPath,'.webp'),'new WebP stored with correct extension');
$dir=dirname($webpPath);if(!is_dir($dir))mkdir($dir,0700,true);
try{
 file_put_contents($webpPath,$safe);file_put_contents($pngPath,$png);
 check(microsite_image_path($sid,$webpId)===$webpPath,'existing WebP reference resolves');
 check(microsite_image_path($sid,$pngId)===$pngPath,'legacy PNG reference resolves');
 check(microsite_image_reference($sid,$webpId)===$webpId,'WebP reference accepted for owner');
 try{microsite_image_reference($sid+1,$webpId);throw new LogicException('Cross-tenant photo accepted');}catch(InvalidArgumentException){}
 check(count(microsite_image_library(['studio_id'=>$sid,'slug'=>'test']))===2,'library includes WebP and legacy PNG');
 check(count(microsite_image_files($sid))===2,'storage quota counts both formats');
 $rotated=microsite_image_response_bytes($webpPath,90);$rotatedInfo=getimagesizefromstring($rotated);
 check($rotatedInfo[2]===IMAGETYPE_WEBP&&$rotatedInfo[0]===150&&$rotatedInfo[1]===300,'rotated WebP stays WebP with correct dimensions');
 check(microsite_image_response_bytes($webpPath,0)===$safe,'unrotated WebP served without recompression');
 check(getimagesizefromstring(microsite_image_response_bytes($pngPath,90))[2]===IMAGETYPE_PNG,'legacy rotation stays PNG');
}finally{foreach([$webpPath,$pngPath] as $path)if(is_file($path))unlink($path);if(is_dir($dir))rmdir($dir);}
