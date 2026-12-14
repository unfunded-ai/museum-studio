<?php
declare(strict_types=1);
define('STUDIO_OPS', true);
require dirname(__DIR__).'/public/app/import_image_validator.php';
require dirname(__DIR__).'/public/app/import_media_runtime.php';

$image=imagecreatetruecolor(24,18);imagefill($image,0,0,imagecolorallocate($image,180,83,47));
ob_start();imagepng($image);$png=ob_get_clean();imagedestroy($image);
$metadata="Comment\0private source metadata";
$chunk=pack('N',strlen($metadata)).'tEXt'.$metadata.pack('N',crc32('tEXt'.$metadata));
$png=substr($png,0,-12).$chunk.substr($png,-12);
$clean=migration_media_clean_image($png);
if(str_contains($clean['bytes'],'private source metadata'))throw new RuntimeException('Image metadata was retained.');
if($clean['image']['width']!==24||$clean['image']['height']!==18)throw new RuntimeException('Image geometry changed.');
if(!hash_equals($clean['image']['sha256'],hash('sha256',$clean['bytes'])))throw new RuntimeException('Stored content hash is not bound.');
foreach(['<svg xmlns="http://www.w3.org/2000/svg"></svg>',$png.'trailing payload']as$unsafe){
    $rejected=false;try{migration_media_clean_image($unsafe);}catch(InvalidArgumentException){$rejected=true;}
    if(!$rejected)throw new RuntimeException('Unsafe image accepted.');
}
echo "Import image metadata removal, geometry, digest and malformed-file checks passed.\n";
