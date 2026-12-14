<?php
declare(strict_types=1);
require __DIR__.'/sample_runtime_fixture.php';
function conversion_check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);echo "PASS $message\n";}
$uid=create_artist_account('conversion-'.bin2hex(random_bytes(5)).'@example.test','Isolated-preview-2026!','Conversion Artist','Conversion Studio');
$q=db()->prepare('SELECT u.*,s.id studio_id,s.account_kind,s.currency_code,m.role studio_role FROM users u JOIN studios s ON s.owner_user_id=u.id JOIN studio_memberships m ON m.studio_id=s.id AND m.user_id=u.id WHERE u.id=?');$q->execute([$uid]);$user=$q->fetch();signup_restore_samples($user);
$sid=(int)$user['studio_id'];$aid=(int)db()->query('SELECT id FROM artworks WHERE studio_id='.$sid.' LIMIT 1')->fetchColumn();$art=get_artwork($sid,$aid);
conversion_check(!sample_artwork_images_are_original(db(),$sid,$aid),'Bundled sample images cannot convert');
$copy=duplicate_artwork_record($user,$art);
conversion_check((int)get_artwork($sid,$copy)['is_sample']===1,'Copied example retains sample identity');
conversion_check(!sample_artwork_images_are_original(db(),$sid,$copy),'Private copies of packaged image bytes cannot convert');
db()->prepare("UPDATE artworks SET is_sample=0,record_status='published',public_site_visible=1,catalogue_status='active' WHERE id=?")->execute([$copy]);
$historical=get_artwork($sid,$copy);
conversion_check(sample_artwork_is_sample($historical),'Historical copy with lost sample flag retains effective sample identity');
conversion_check(public_artwork($sid,$copy)===null&&!in_array($copy,array_column(public_artworks($sid),'id')),'Historical copy stays out of public detail and catalogue');
try{payment_checkout_quote($historical,[],[],false,new DateTimeImmutable());throw new RuntimeException('Historical sample checkout accepted');}catch(InvalidArgumentException $e){conversion_check($e->getMessage()==='This artwork is not available for checkout.','Historical sample copy cannot enter checkout');}
$images=get_artwork($sid,$copy)['images'];
$replaceImage=static function(array $image)use($sid,$copy):void{
 $path=media_private_relative_path($sid,'artworks/'.$copy,'png');$file=media_absolute_path($path);
 $canvas=imagecreatetruecolor(2,2);imagefill($canvas,0,0,imagecolorallocate($canvas,12,34,56));imagepng($canvas,$file);imagedestroy($canvas);
 db()->prepare('UPDATE artwork_images SET storage_path=? WHERE id=?')->execute([$path,$image['id']]);
};
$replaceImage($images[0]);
conversion_check(!sample_artwork_images_are_original(db(),$sid,$copy),'Replacing only primary cannot launder remaining example images');
foreach(array_slice($images,1) as $image)$replaceImage($image);
conversion_check(sample_artwork_images_are_original(db(),$sid,$copy),'All genuinely replaced image bytes permit deliberate conversion');
conversion_check(!sample_artwork_images_are_original(db(),$sid+1,$copy),'Other tenant cannot convert record');
