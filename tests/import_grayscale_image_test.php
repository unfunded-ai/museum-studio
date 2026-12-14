<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
require dirname(__DIR__).'/public/app/import_image_validator.php';
require dirname(__DIR__).'/public/app/import_media_runtime.php';
function grayscale_chunk(string $type,string $data):string {return pack('N',strlen($data)).$type.$data.pack('H*',hash('crc32b',$type.$data));}
// A valid grayscale PNG, with four distinct gray pixels and no palette chunk.
$png="\x89PNG\r\n\x1a\n".grayscale_chunk('IHDR',pack('NNCCCCC',2,2,8,0,0,0,0)).grayscale_chunk('IDAT',gzcompress("\x00\x00\x55\x00\xaa\xff")).grayscale_chunk('IEND','');
$clean=migration_media_clean_image($png);
$image=imagecreatefromstring($clean['bytes']);
if(!$image||imagesx($image)!==2||imagesy($image)!==2)throw new RuntimeException('Grayscale import lost image geometry.');
foreach([[0,0,0],[1,0,85],[0,1,170],[1,1,255]] as [$x,$y,$value]){
    $color=imagecolorsforindex($image,imagecolorat($image,$x,$y));
    if($color['red']!==$value||$color['green']!==$value||$color['blue']!==$value)throw new RuntimeException('Grayscale pixel changed during import.');
}
imagedestroy($image);
if(str_contains($clean['bytes'],'PLTE'))throw new RuntimeException('Prepared image must use the already supported truecolor encoding.');
echo "PASS: grayscale PNG imports with unchanged dimensions and all four pixel values.\n";
