<?php
declare(strict_types=1);
// Refuse to attach test requests to any unrelated server.
$probe=@stream_socket_client('tcp://127.0.0.1:8919',$socketError,$socketMessage,.2);
if($probe){fclose($probe);throw new RuntimeException('Acceptance port 8919 is occupied; no fixture was changed.');}
require __DIR__.'/sample_runtime_fixture.php';
$_SERVER['REQUEST_METHOD']='GET';
$email='website-editor-acceptance@example.test';$password='Isolated-editor-check-2026!';
$uid=create_artist_account($email,$password,'Alex Rowan','Alex Rowan Studio',signup_options(['terms_accepted'=>'1','display_name'=>'Alex Rowan','samples'=>'yes','payment'=>'none','currency'=>'USD']));
$q=db()->prepare('SELECT u.*,s.id studio_id,s.account_kind,s.currency_code,m.role studio_role FROM users u JOIN studios s ON s.owner_user_id=u.id JOIN studio_memberships m ON m.studio_id=s.id AND m.user_id=u.id WHERE u.id=?');$q->execute([$uid]);$user=$q->fetch();
signup_restore_samples($user);
$sid=(int)$user['studio_id'];
$visualFixtureFiles=[];
register_shutdown_function(static function()use($sid,$sampleConfigPath,$sampleConfigBackup,$sampleServer,$sampleDatabase,&$visualFixtureFiles):void{
 foreach($visualFixtureFiles as $file){
  $mediaRoot=realpath(media_storage_root());$real=realpath($file);
  if($real===false)continue;
  if($mediaRoot===false||!str_starts_with($real,$mediaRoot.DIRECTORY_SEPARATOR.$sid.DIRECTORY_SEPARATOR)||is_link($file))throw new RuntimeException('Unexpected visual fixture image retained');
  unlink($real);$parent=dirname($real);
  while(str_starts_with($parent,$mediaRoot.DIRECTORY_SEPARATOR.$sid)&&is_dir($parent)&&count(scandir($parent))===2){rmdir($parent);$parent=dirname($parent);}
 }
 $configRestored=(is_file($sampleConfigPath)?file_get_contents($sampleConfigPath):null)===$sampleConfigBackup;
 $q=$sampleServer->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=?');$q->execute([$sampleDatabase]);$databaseRemoved=(int)$q->fetchColumn()===0;
 $root=realpath(dirname(__DIR__).'/museum-studio-data/microsite-images');$dir=$root===false?false:realpath($root.'/'.$sid);$removed=0;
 if($dir!==false){
  if($root===false||$dir!==$root.DIRECTORY_SEPARATOR.$sid||is_link($dir))throw new RuntimeException('Refusing unexpected fixture media path');
  $files=array_map(static fn($name)=>$dir.DIRECTORY_SEPARATOR.$name,array_values(array_diff(scandir($dir),['.','..'])));foreach($files as $file){if(!is_file($file)||is_link($file)||(basename($file)!=='.upload.lock'&&!preg_match('/^[a-f0-9]{32}\.png$/D',basename($file))))throw new RuntimeException('Unexpected fixture media retained');}
  foreach($files as $file){if(!unlink($file))throw new RuntimeException('Fixture media cleanup failed');$removed++;}if(!rmdir($dir))throw new RuntimeException('Fixture directory cleanup failed');
 }
 file_put_contents(dirname(__DIR__).'/docs/microsite-evidence/website-editor-rebuild-20260920/environment-restoration.json',json_encode(['at'=>gmdate('c'),'config_restored'=>$configRestored,'disposable_database_removed'=>$databaseRemoved,'synthetic_media_removed'=>$removed],JSON_PRETTY_PRINT));
 if(!$configRestored||!$databaseRemoved)throw new RuntimeException('Fixture environment restoration failed');
 echo "PASS original configuration restored, disposable database removed and fixture media cleaned\n";
});

// Public layout acceptance needs genuine synthetic images, not relabeled sample bytes.
// Keep original aspect ratios so the layout/geometry assertions retain their meaning.
$images=db()->query('SELECT i.* FROM artwork_images i JOIN artworks a ON a.id=i.artwork_id WHERE a.studio_id='.$sid)->fetchAll();
foreach($images as $image){
 $w=max(1,(int)$image['pixel_width']);$h=max(1,(int)$image['pixel_height']);$scale=min(1,640/max($w,$h));$w=max(1,(int)round($w*$scale));$h=max(1,(int)round($h*$scale));
 $canvas=imagecreatetruecolor($w,$h);imagefill($canvas,0,0,imagecolorallocate($canvas,55,83,104));imagefilledrectangle($canvas,(int)($w*.2),(int)($h*.2),(int)($w*.8),(int)($h*.8),imagecolorallocate($canvas,188,155,94));
 $tmp=tempnam(sys_get_temp_dir(),'layout-image-');imagepng($canvas,$tmp);imagedestroy($canvas);
 try{$stored=media_store_uploaded_image($sid,'artworks/'.(int)$image['artwork_id'],['tmp_name'=>$tmp,'mime'=>'image/png']);}finally{unlink($tmp);}
 $visualFixtureFiles[]=$stored['absolute_path'];
 db()->prepare('UPDATE artwork_images SET storage_path=?,mime_type=?,size_bytes=?,pixel_width=?,pixel_height=? WHERE id=?')->execute([$stored['path'],$stored['mime'],$stored['size'],$stored['width'],$stored['height'],$image['id']]);
}
db()->prepare("UPDATE artworks SET is_sample=0,record_status='published',public_site_visible=1,published_at=? WHERE studio_id=?")->execute([gmdate('Y-m-d H:i:s'),$sid]);
if(count(public_artworks($sid))!==20)throw new RuntimeException('Visual acceptance must start with twenty genuine synthetic published artworks');
$site=microsite_get(db(),$sid);$imageMap=[];
foreach(microsite_image_files($sid) as $file){
 $dimensions=getimagesize($file);$w=$dimensions[0];$h=$dimensions[1];$scale=min(1,640/max($w,$h));$w=max(1,(int)round($w*$scale));$h=max(1,(int)round($h*$scale));
 $canvas=imagecreatetruecolor($w,$h);imagefill($canvas,0,0,imagecolorallocate($canvas,66,91,111));imagefilledellipse($canvas,(int)($w/2),(int)($h/2),(int)($w*.7),(int)($h*.7),imagecolorallocate($canvas,177,139,87));
 ob_start();imagepng($canvas);$bytes=(string)ob_get_clean();imagedestroy($canvas);
 $id=bin2hex(random_bytes(16));file_put_contents(microsite_image_path($sid,$id,'png'),microsite_image_encode($bytes));$imageMap[pathinfo($file,PATHINFO_FILENAME)]=$id;
}
$authorFixture=function(array $value,string $context='website')use(&$authorFixture,$imageMap):array{
 if(($value['kind']??'')==='upload'&&isset($imageMap[$value['id']??'']))$value['id']=$imageMap[$value['id']];
 foreach($value as $key=>$item){
  if(is_array($item))$value[$key]=$authorFixture($item,$context.' '.$key);
  elseif(is_string($item)&&$item!==''&&in_array($key,['body','secondary_body','quote','summary','description','title','publication','author','date','alt','caption'],true))$value[$key]=in_array($key,['body','secondary_body','quote','summary','description'],true)?'Original visual acceptance writing. The artist describes a personally authored studio study for this layout check.':'Original fixture '.$key;
 }
 return $value;
};
$site['draft']=$authorFixture($site['draft']);
db()->prepare('UPDATE microsite_sites SET draft_json=? WHERE studio_id=?')->execute([microsite_json($site['draft']),$sid]);
$site=microsite_get(db(),$sid);$site=microsite_publish(db(),$sid,$site['revision'],$uid);$site=microsite_set_online(db(),$sid,$site['revision'],$uid,true);
$row=db()->query('SELECT * FROM microsite_sites WHERE studio_id='.$sid)->fetch();
$versions=db()->query('SELECT * FROM microsite_versions WHERE studio_id='.$sid.' ORDER BY id')->fetchAll();
$fixture=tempnam(sys_get_temp_dir(),'website-editor-');file_put_contents($fixture,json_encode(['origin'=>'http://127.0.0.1:8919','artist'=>['email'=>$email,'password'=>$password],'studio_id'=>$sid,'slug'=>$site['slug'],'lookbook_ids'=>array_values(sample_content_state($user)['maps']['lookbooks']),'sale_ids'=>array_values(sample_content_state($user)['maps']['sales'])]));
$purposeFixture=tempnam(sys_get_temp_dir(),'website-purpose-');file_put_contents($purposeFixture,json_encode(['ids'=>array_values(sample_content_state($user)['maps']['artworks']),'lookbook_id'=>array_values(sample_content_state($user)['maps']['lookbooks'])[0],'studios'=>[['slug'=>db()->query('SELECT slug FROM studios WHERE id='.$sid)->fetchColumn()]]]));
putenv('PURPOSE_TEST_WEBSITE_ONLY=1');
putenv('PURPOSE_TEST_FIXTURE='.$purposeFixture);putenv('VISIT_TEST_URL=http://127.0.0.1:8919');putenv('PURPOSE_TEST_EMAIL='.$email);putenv('PURPOSE_TEST_PASSWORD='.$password);
putenv('MICROSITE_TEST_EMAIL='.$email);putenv('MICROSITE_TEST_PASSWORD='.$password);putenv('MICROSITE_QA_FIXTURE='.$fixture);putenv('MICROSITE_EMAIL='.$email);putenv('MICROSITE_PASSWORD='.$password);
$out=dirname(__DIR__).'/docs/microsite-evidence/website-editor-rebuild-20260920';
$server=proc_open([PHP_BINARY,'-S','127.0.0.1:8919','-t',dirname(__DIR__).'/public'],[0=>['pipe','r'],1=>['file',$out.'/php-server.txt','a'],2=>['file',$out.'/php-server.txt','a']],$pipes,dirname(__DIR__));
try{
 $ready=false;for($attempt=0;$attempt<30;$attempt++){if(!proc_get_status($server)['running'])throw new RuntimeException('Acceptance server did not start');$connection=@stream_socket_client('tcp://127.0.0.1:8919',$socketError,$socketMessage,.1);if($connection){fclose($connection);$ready=true;break;}usleep(100000);}if(!$ready)throw new RuntimeException('Acceptance server did not become ready');$exit=0;$runs=[];foreach((getenv('WEBSITE_TESTS')?explode(',',getenv('WEBSITE_TESTS')):(getenv('WEBSITE_FULL_ACCEPTANCE')?['microsite_page_templates_browser_test.cjs','microsite_press_browser_test.cjs','microsite_work_name_browser_test.cjs','microsite_page_photos_browser_test.cjs','microsite_contact_browser_test.cjs','alex_rowan_full_demo_browser_test.cjs','studio_page_purpose_browser_test.cjs']:['microsite_page_templates_browser_test.cjs','microsite_press_browser_test.cjs','microsite_work_name_browser_test.cjs'])) as $test){passthru('node '.escapeshellarg(__DIR__.'/'.$test),$code);$runs[$test]=$code;if($code)$exit=1;}file_put_contents($out.'/real-suite-results.json',json_encode($runs,JSON_PRETTY_PRINT));
}finally{
 proc_terminate($server);proc_close($server);unlink($fixture);unlink($purposeFixture);
 // Restore every original site column and publication-version row, including revision and dates.
 db()->prepare('DELETE FROM microsite_versions WHERE studio_id=?')->execute([$sid]);
 foreach($versions as $version){$keys=array_keys($version);db()->prepare('INSERT INTO microsite_versions (`'.implode('`,`',$keys).'`) VALUES ('.implode(',',array_fill(0,count($keys),'?')).')')->execute(array_values($version));}
 $keys=array_keys($row);db()->prepare('UPDATE microsite_sites SET '.implode(',',array_map(static fn($k)=>'`'.$k.'`=?',$keys)).' WHERE studio_id=?')->execute([...array_values($row),$sid]);
 $after=db()->query('SELECT * FROM microsite_sites WHERE studio_id='.$sid)->fetch();$afterVersions=db()->query('SELECT * FROM microsite_versions WHERE studio_id='.$sid.' ORDER BY id')->fetchAll();
 $restored=$after===$row&&$afterVersions===$versions;
 file_put_contents($out.'/persistence-restoration.json',json_encode(['at'=>gmdate('c'),'before'=>hash('sha256',serialize([$row,$versions])),'after'=>hash('sha256',serialize([$after,$afterVersions])),'restored'=>$restored,'browser_exit'=>$exit??null],JSON_PRETTY_PRINT));
 if(!$restored)throw new RuntimeException('Exact fixture restoration failed');
 echo "PASS byte-exact site/publication fixture restoration\n";
}
exit($exit??1);
