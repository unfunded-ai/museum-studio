<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
function url(string $page='dashboard',array $params=[]):string{return './?'.http_build_query(['page'=>$page]+$params);}
function csrf_field():string{return '<input type="hidden" name="csrf_token" value="test">';}
function icon(string $name):string{return '<svg data-icon="'.htmlspecialchars($name,ENT_QUOTES,'UTF-8').'"></svg>';}
function h(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
if(!is_file(__DIR__.'/../public/app/microsite_admin.php')) {fwrite(STDERR,"FAIL: authenticated microsite entrypoint absent\n");exit(1);}
require __DIR__.'/../public/app/microsite_admin.php';
$indexSource=(string)file_get_contents(__DIR__.'/../public/studio/index.php');
function check(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
check(microsite_page_titles()===['home'=>'Home','about'=>'About','exhibitions'=>'Exhibitions','press'=>'Press','contact'=>'Contact'],'Editable list must have five stable identities and no Work');
check(microsite_allowed_screen('work')==='work','Work opens its menu-name-only screen');
check(microsite_allowed_screen('about')==='about','About opens canonical editor');
check(microsite_allowed_screen('../../settings')==='pages','Unknown screen stays within page list');
foreach(['studio_id','email','profile_phone'] as $private){check(!array_key_exists($private,microsite_public_seed(['id'=>1,'display_name'=>'Artist','email'=>'secret@example.com'],[])),'Seed leaks private field');}
check(function_exists('microsite_header_controls'),'shared Studio header controls exist');
$offline=microsite_header_controls(['slug'=>'alex-rowan','revision'=>4,'is_online'=>false],['studio_id'=>1,'id'=>2]);
check(str_contains($offline,'Website offline')&&str_contains($offline,'aria-checked="false"')&&str_contains($offline,'Preview website'),'offline header has the red-state switch and global preview action');
check(!str_contains($offline,'YOUR STUDIO')&&!str_contains($offline,'Logged in as')&&!str_contains($offline,'ms-dot'),'header omits the redundant eyebrow, login identity and separate status dot');
$online=microsite_header_controls(['slug'=>'alex-rowan','revision'=>5,'is_online'=>true],['studio_id'=>1,'id'=>2]);
check(str_contains($online,'Website online')&&str_contains($online,'aria-checked="true"'),'online header exposes the green-state switch');
check(str_contains($indexSource,'Website status unavailable')&&str_contains($indexSource,"error_log('Studio website header unavailable:"),'header infrastructure failures are logged and shown explicitly');
check(!array_key_exists('work',microsite_page_titles()),'Work must not become a page-content editor');
$workSite=['published'=>['pages'=>[],'navigation'=>[['page'=>'work','label'=>'Gallery','visible'=>true]],'settings'=>[]],'draft'=>['pages'=>[],'navigation'=>[['page'=>'work','label'=>'Gallery','visible'=>true]],'settings'=>[]]];
check(microsite_page_is_live($workSite,'work'),'Work publication status must not require a stored content page');
$workSite['draft']['navigation'][0]['label']='Art';check(!microsite_page_is_live($workSite,'work'),'Work label edits remain unpublished');
// An uploaded Sharing image or Site icon must show in the editor after saving. The editor has no public page, so it uses the private draft address.
require_once __DIR__.'/../public/app/microsite_images.php';$pictureStudio=987654;$pictureId=bin2hex(random_bytes(16));$pictureDir=dirname(microsite_image_path($pictureStudio,$pictureId));
if(!is_dir($pictureDir))mkdir($pictureDir,0700,true);file_put_contents(microsite_image_path($pictureStudio,$pictureId,'png'),base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
try{
    $pictureSite=['slug'=>'picture-test','studio_id'=>$pictureStudio];
    $shownPicture=microsite_admin_media(['kind'=>'upload','id'=>$pictureId],$pictureSite,$pictureStudio);
    check(is_array($shownPicture)&&str_contains($shownPicture['url'],'asset='.$pictureId)&&str_contains($shownPicture['url'],'draft=1'),'A saved upload shows in the editor through the private draft address');
    check(microsite_admin_media(['kind'=>'upload','id'=>str_repeat('a',32)],$pictureSite,$pictureStudio)===null,'A missing upload shows nothing instead of a broken picture');
    check(microsite_admin_media(null,$pictureSite,$pictureStudio)===null,'No picture chosen shows nothing');
}finally{@unlink(microsite_image_path($pictureStudio,$pictureId,'png'));@rmdir($pictureDir);}
echo "PASS: microsite page routing and private seed boundaries.\n";
