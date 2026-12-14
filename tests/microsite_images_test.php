<?php
declare(strict_types=1);define('STUDIO_OPS',true);
require __DIR__.'/../public/app/microsite_data.php';
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
function rejects(callable $fn,string $label):void{try{$fn();}catch(InvalidArgumentException|RuntimeException){echo "PASS $label\n";return;}throw new RuntimeException('FAIL '.$label);}
$im=imagecreatetruecolor(3000,1500);imagefill($im,0,0,imagecolorallocate($im,210,180,140));ob_start();imagepng($im);$input=ob_get_clean();imagedestroy($im);
$safe=microsite_image_encode($input.'<?php echo "EXECUTABLE_PAYLOAD"; ?><script>alert(1)</script>');$size=getimagesizefromstring($safe);
check($size[0]===2400&&$size[1]===1200,'photograph scales proportionally without cropping');
check(!str_contains($safe,'EXECUTABLE_PAYLOAD')&&!str_contains($safe,'<script>'),'re-encoding strips appended executable data');
foreach(['<svg onload="alert(1)"/>','<?php phpinfo(); ?>',"\x89PNG\r\n\x1a\ninvalid",str_repeat('A',2097153)] as $bad)rejects(fn()=>microsite_image_encode($bad),'non-raster, fake or oversized upload rejected');
$large=imagecreatetruecolor(6001,1);ob_start();imagepng($large);$bytes=ob_get_clean();imagedestroy($large);rejects(fn()=>microsite_image_encode($bytes),'dimensions bounded before decode');
$id=bin2hex(random_bytes(16));$path=microsite_image_path(999981,$id);if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);file_put_contents($path,$safe);
try{
 check(microsite_image_reference(999981,$id)===$id,'owner image reference accepted');
 rejects(fn()=>microsite_image_reference(999982,$id),'another studio cannot reference the photograph');
 foreach(['../image','https://example.test/a.png',[$id],str_repeat('a',31)] as $bad)rejects(fn()=>microsite_image_reference(999981,$bad),'untrusted image references rejected');
 $snapshot=['navigation'=>[['page'=>'about','visible'=>true]],'pages'=>['about'=>['content'=>[['props'=>['media'=>['id'=>$id,'kind'=>'upload'],'hidden'=>false]]]]]];
 check(microsite_image_is_visible($snapshot,$id),'published image authorization does not depend on JSON key order');
 $snapshot['pages']['about']['content'][0]['props']['hidden']=true;check(!microsite_image_is_visible($snapshot,$id),'hidden section does not expose photo');
 $snapshot['pages']['about']['content'][0]['props']['hidden']=false;$snapshot['navigation'][0]['visible']=false;check(!microsite_image_is_visible($snapshot,$id),'hidden page does not expose photo');
 check(!microsite_image_is_visible([],$id),'unused upload is private');
}finally{unlink($path);rmdir(dirname($path));}
