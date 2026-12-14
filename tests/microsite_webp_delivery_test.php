<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
require __DIR__.'/../public/app/microsite_images.php';
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
$dir=sys_get_temp_dir().'/museum-webp-'.bin2hex(random_bytes(8));mkdir($dir,0700);
$path=$dir.'/photo.png';$im=imagecreatetruecolor(500,300);imagealphablending($im,false);imagesavealpha($im,true);
for($y=0;$y<300;$y++)for($x=0;$x<500;$x++)imagesetpixel($im,$x,$y,imagecolorallocatealpha($im,($x*13+$y*3)%256,($x*7+$y*19)%256,($x*11+$y*23)%256,$x<10?127:0));
imagepng($im,$path,0);imagedestroy($im);$original=hash_file('sha256',$path);
try{
 check(filesize($path)>65536,'fixture exercises a heavy PNG');
 $delivery=microsite_image_webp_delivery($path,0);
 check(is_string($delivery)&&is_file($delivery),'large PNG receives a reusable WebP copy');
 $info=getimagesize($delivery);check($info[2]===IMAGETYPE_WEBP&&$info[0]===500&&$info[1]===300,'WebP preserves dimensions without cropping');
 check(filesize($delivery)<filesize($path),'WebP reduces download bytes');
 $decoded=imagecreatefromwebp($delivery);check((imagecolorat($decoded,0,0)>>24)===127,'transparent pixels survive delivery');imagedestroy($decoded);
 check(hash_file('sha256',$path)===$original,'original PNG remains byte-identical');
 touch($delivery,time()-100);clearstatcache(true,$delivery);$mtime=filemtime($delivery);
 check(microsite_image_webp_delivery($path,0)===$delivery&&filemtime($delivery)===$mtime,'next visit reuses the copy without rebuilding it');
 $rotated=microsite_image_webp_delivery($path,90);$ri=getimagesize($rotated);
 check($ri[2]===IMAGETYPE_WEBP&&$ri[0]===300&&$ri[1]===500,'rotation is converted once with the correct orientation');
 foreach([90=>[150,0,150,499],180=>[499,150,0,150],270=>[150,499,150,0]]as$turn=>$points){
  $turned=microsite_image_webp_delivery($path,$turn);$decoded=imagecreatefromwebp($turned);
  check((imagecolorat($decoded,$points[0],$points[1])>>24)===127&&(imagecolorat($decoded,$points[2],$points[3])>>24)===0,'rotation '.$turn.' preserves direction and transparency');imagedestroy($decoded);
 }
 check(microsite_image_webp_delivery($delivery,0)===null,'existing WebP is not recompressed');
 $small=$dir.'/small.png';$im=imagecreatetruecolor(10,10);imagepng($im,$small);imagedestroy($im);
 check(microsite_image_webp_delivery($small,0)===null,'tiny PNG avoids unnecessary conversion');
 $bad=$dir.'/bad.png';file_put_contents($bad,str_repeat('invalid',12000));
 check(microsite_image_webp_delivery($bad,0)===null,'invalid image safely retains the existing response path');
 check(microsite_image_webp_delivery($path,45)===null,'unsupported rotation cannot create a derivative');
 $im=imagecreatefrompng($path);imagefilledrectangle($im,0,0,250,150,imagecolorallocate($im,220,10,30));imagepng($im,$path,0);imagedestroy($im);clearstatcache(true,$path);
 $updated=microsite_image_webp_delivery($path,0);
 check(is_string($updated)&&$updated!==$delivery,'changed source cannot reuse a stale derivative');
 $source=(string)file_get_contents(__DIR__.'/../public/app/microsite_images.php');$route=substr($source,strpos($source,'function microsite_route_image():void'));
 check(strpos($route,'$delivery=microsite_image_webp_delivery')>strpos($route,'sample_media_file_is_sample($path)'), 'delivery runs only after the route visibility and sample checks');
 check(str_contains($route,"!isset(\$_GET['draft'])&&\$token===''") ,'private previews keep their existing image path');
 $locked=dirname($updated).'/'.hash_file('sha256',$path).'-180-q90-v1.webp.lock';$handle=fopen($locked,'c');flock($handle,LOCK_EX);
 try{check(microsite_image_webp_delivery($path,180)===null,'simultaneous cold request uses the original instead of duplicate conversion');}finally{flock($handle,LOCK_UN);fclose($handle);}
 $dense=$dir.'/dense.png';$im=imagecreate(1000,1000);imagecolorallocate($im,0,0,0);imagecolorallocate($im,255,255,255);mt_srand(123);
 for($y=0;$y<1000;$y++)for($x=0;$x<1000;$x++)imagesetpixel($im,$x,$y,mt_rand(0,1));imagepng($im,$dense,9);imagedestroy($im);
 check(filesize($dense)>65536&&microsite_image_webp_delivery($dense,0)===null,'a larger WebP is rejected in favor of the smaller PNG');
 $skip=$dir.'/.webp-delivery/'.hash_file('sha256',$dense).'-0-q90-v1.webp.skip';
 check(is_file($skip),'unhelpful conversion records a reusable decision');
 touch($skip,time()-100);clearstatcache(true,$skip);$mtime=filemtime($skip);
 check(microsite_image_webp_delivery($dense,0)===null&&filemtime($skip)===$mtime,'unhelpful conversion is not rebuilt on the next visit');
}finally{
 foreach(glob($dir.'/.webp-delivery/*')?:[]as$file)unlink($file);
 if(is_dir($dir.'/.webp-delivery'))rmdir($dir.'/.webp-delivery');
 foreach(glob($dir.'/*')?:[]as$file)if(is_file($file))unlink($file);rmdir($dir);
}
