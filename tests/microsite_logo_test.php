<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
require __DIR__.'/../public/app/microsite_data.php';
function check(bool $ok,string $label):void {if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
function rejects(callable $fn,string $label):void {try{$fn();}catch(InvalidArgumentException|RuntimeException){echo "PASS: $label\n";return;}throw new RuntimeException('FAIL: '.$label);}
check(function_exists('microsite_logo_encode'),'safe logo decoder exists');
$image=imagecreatetruecolor(800,200);imagealphablending($image,false);imagesavealpha($image,true);imagefill($image,0,0,imagecolorallocatealpha($image,0,0,0,127));imagefilledrectangle($image,20,20,780,180,imagecolorallocate($image,35,45,40));ob_start();imagepng($image);$png=ob_get_clean();imagedestroy($image);
$safe=microsite_logo_encode($png.'<?php echo "PAYLOAD"; ?><script>alert(1)</script>');
check(str_starts_with($safe,"\x89PNG\r\n\x1a\n")&&!str_contains($safe,'PAYLOAD')&&!str_contains($safe,'<script>'),'image re-encoding removes appended executable content');
$size=getimagesizefromstring($safe);check($size[0]===800&&$size[1]===200,'wide logo proportions retained');
$decoded=imagecreatefromstring($safe);check((imagecolorat($decoded,0,0)>>24)===127,'transparent background retained');imagedestroy($decoded);
$webp=imagecreatetruecolor(120,80);ob_start();imagewebp($webp);$webpBytes=ob_get_clean();imagedestroy($webp);check(getimagesizefromstring(microsite_logo_encode($webpBytes))[2]===IMAGETYPE_PNG,'WebP accepted and rewritten as PNG');
$huge=imagecreatetruecolor(4100,1);ob_start();imagepng($huge);$hugeBytes=ob_get_clean();imagedestroy($huge);rejects(fn()=>microsite_logo_encode($hugeBytes),'oversized pixel dimensions rejected before decoding');
foreach(['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>','<?php phpinfo(); ?>',"\x89PNG\r\n\x1a\nnot-an-image",str_repeat('A',3145729)] as $bad)rejects(fn()=>microsite_logo_encode($bad),'reject non-raster, fake and oversized input');
$tall=imagecreatetruecolor(100,1000);ob_start();imagejpeg($tall);$jpeg=ob_get_clean();imagedestroy($tall);$size=getimagesizefromstring(microsite_logo_encode($jpeg));check($size[0]===22&&$size[1]===224,'tall logo reduced proportionally within fixed output bounds');
foreach(['../x','https://evil.test/logo.png',['id'=>'x'],str_repeat('a',31)] as $bad)rejects(fn()=>microsite_logo_reference(1,$bad),'reject invalid logo reference');
check(microsite_settings_defaults()['header']==='name'&&microsite_settings_defaults()['logo']===null,'artist name remains the default');
echo "Logo encoding and reference checks passed.\n";
