<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

function microsite_page_titles(): array { return ['home'=>'Home','about'=>'About','exhibitions'=>'Exhibitions','press'=>'Press','contact'=>'Contact']; }
function microsite_page_is_live(array $site,string $page):bool {
    return is_array($site['published'])&&($page==='work'||($site['published']['pages'][$page]??null)===$site['draft']['pages'][$page])
        &&$site['published']['navigation']===$site['draft']['navigation']&&$site['published']['settings']===$site['draft']['settings'];
}
function microsite_allowed_screen(string $screen): string { return in_array($screen,['pages','home','work','about','exhibitions','press','contact','design','address','sharing'],true)?$screen:'pages'; }
function microsite_public_seed(array $user,array $works):array {
    return ['artist_name'=>trim((string)($user['display_name']??'')), 'artwork_ids'=>array_map(static fn(array $w):int=>(int)$w['id'],array_slice($works,0,10))];
}
/** The owner editor can show its private samples without changing public visibility. */
function microsite_owner_artworks(array $user):array {
    $studioId=(int)$user['studio_id'];
    microsite_assert_actor(db(),$studioId,(int)$user['id']);
    $works=public_artworks($studioId);
    $samples=db()->prepare('SELECT a.*,i.storage_path primary_image FROM artworks a LEFT JOIN artwork_images i ON i.artwork_id=a.id AND i.sort_order=0 AND i.is_public=1 WHERE a.studio_id=? AND a.is_sample=1 AND a.deleted_at IS NULL');
    $samples->execute([$studioId]);
    return array_values(array_column([...$works,...$samples->fetchAll()],null,'id'));
}
function microsite_owner_site(array $user):array {
    microsite_assert_actor(db(),(int)$user['studio_id'],(int)$user['id']);
    $site=microsite_get(db(),(int)$user['studio_id']);
    if($site!==null)return $site;
    $seed=microsite_public_seed($user,public_artworks((int)$user['studio_id']));
    $seed['artist_name']=(string)studio_setting((int)$user['studio_id'],'public_artist_name',$seed['artist_name']);
    return microsite_ensure(db(),(int)$user['studio_id'],$seed);
}
function microsite_preview_secret():string {
    $secret=(string)config('app_key','');
    if(strlen($secret)<32)throw new RuntimeException('Website preview needs the application signing key configured.');
    return hash_hmac('sha256','museum-microsite-preview-v1',$secret);
}
function microsite_admin_preview_url(array $site,string $page='home'):string {
    return url('microsite-public',['site'=>$site['slug'],'site_page'=>$page,'site_preview'=>microsite_preview_token($site,microsite_preview_secret(),time())]);
}
function microsite_header_return_payload():string {
    $allowed=array_flip(['page','id','tab','settings','stats','screen','section','gallery_return','gallery_artist','kind','status','sort','search','q']);$query=[];
    foreach(array_intersect_key($_GET,$allowed) as $key=>$value)if(is_string($value)||is_int($value))$query[$key]=substr((string)$value,0,500);
    return rtrim(strtr(base64_encode(json_encode($query,JSON_THROW_ON_ERROR)),'+/','-_'),'=');
}
function microsite_header_return_url(string $payload):string {
    if(strlen($payload)>4000||!preg_match('/^[A-Za-z0-9_-]*$/D',$payload))return url();
    $json=base64_decode(strtr($payload,'-_','+/'),true);$query=is_string($json)?json_decode($json,true):null;
    if(!is_array($query))return url();
    $page=(string)($query['page']??'dashboard');unset($query['page']);
    $allowedPages=['dashboard','artworks','artwork','artwork-new','migrations','contacts','private-prices','sales','getting-paid','lookbooks','storefront','gallery','microsite','document','support','account'];
    if(!in_array($page,$allowedPages,true))return url();
    $allowed=array_flip(['id','tab','settings','stats','screen','section','gallery_return','gallery_artist','kind','status','sort','search','q']);$params=[];
    foreach(array_intersect_key($query,$allowed) as $key=>$value)if(is_string($value)&&strlen($value)<=500)$params[$key]=$value;
    return url($page,$params);
}
function microsite_header_controls(array $site,array $user,?string $previewUrl=null):string {
    if(function_exists('account_emergency_apply_site')&&function_exists('db'))$site=account_emergency_apply_site(db(),(int)$user['studio_id'],$site);
    $online=(bool)($site['is_online']??false);$state=$online?'online':'offline';$target=$online?'offline':'online';
    if($previewUrl===null)$previewUrl=function_exists('config')?microsite_admin_preview_url($site):url('microsite');
    ob_start();?><div class="global-studio-identity"><div class="studio-site-status is-<?=$state?>"><span>Website <?=$state?></span><form method="post" action="<?=h(url('microsite-status'))?>"><?=csrf_field()?><input type="hidden" name="revision" value="<?=(int)$site['revision']?>"><input type="hidden" name="website_state" value="<?=$target?>"><input type="hidden" name="return" value="<?=h(microsite_header_return_payload())?>"><button class="studio-site-switch" type="submit" role="switch" aria-checked="<?=$online?'true':'false'?>" aria-label="Turn website <?=$target?>"<?=$online?' data-destructive="website-offline"':''?>><span aria-hidden="true"></span></button></form></div><p class="studio-name"><?=h((string)($user['studio_name']??''))?></p></div><div class="global-topbar-actions"><a class="global-preview-button" data-ms-site-preview href="<?=h($previewUrl)?>" target="_blank" rel="noopener noreferrer"><?=icon('eye')?><span>Preview website</span></a></div><?php return (string)ob_get_clean();
}
function microsite_handle_status(array $user):never {
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')redirect(url());verify_csrf();
    $return=microsite_header_return_url((string)($_POST['return']??''));
    try{
        $site=microsite_owner_site($user);$state=(string)($_POST['website_state']??'');
        if(!in_array($state,['online','offline'],true))throw new InvalidArgumentException('Choose whether your website is online or offline.');
        $online=$state==='online';microsite_set_online(db(),(int)$user['studio_id'],(int)($_POST['revision']??-1),(int)$user['id'],$online);
        flash('success',$online?'Your website is online. Visitors can now see its published version.':'Your website is offline. Visitors now see your coming-soon page. Your pages, published version and address have been kept.');
    }catch(Throwable $e){flash('error',microsite_safe_error($e));}
    redirect($return);
}
/** Unsaved previews belong to this signed-in session, expire, and never modify either saved snapshot. */
function microsite_unsaved_preview_url(array $site,array $draft,string $page,bool $layoutPreview=false,string $previewLogo=''):string {
    $items=$_SESSION['microsite_editor_previews']??[];
    foreach($items as $key=>$item)if(($item['expires']??0)<time())unset($items[$key]);
    while(count($items)>=5)array_shift($items);
    $token='editor-'.bin2hex(random_bytes(24));
    $items[$token]=['studio_id'=>(int)$site['studio_id'],'draft'=>$draft,'expires'=>time()+3600,'layout_preview'=>$layoutPreview,'preview_logo'=>$previewLogo];
    $_SESSION['microsite_editor_previews']=$items;
    return url('microsite-public',['site'=>$site['slug'],'site_page'=>$page,'site_preview'=>$token]);
}
/**
 * Owner, 30 Oct 2026: a preview is for the artist only. Someone who is not signed in as the artist (or an
 * administrator) but holds a valid signed preview link is answered "not found": nothing of the draft, no hint
 * that a draft exists. An expired or forged link still answers with the expired page, as before.
 */
function microsite_preview_stranger(array $site,string $token):bool {
    if($token===''||str_starts_with($token,'editor-'))return false;
    if(!microsite_verify_preview($site,$token,microsite_preview_secret(),time()))return false;
    return microsite_authorized_preview_site($site,$token)===null;
}
function microsite_authorized_preview_site(array $site,string $token):?array {
    // Owner, 30 Oct 2026: a preview is for the artist only, never to share. A signed link works only for someone
    // signed in who may edit this website; anyone else who is given the link is refused.
    if(!str_starts_with($token,'editor-')){
        if(!microsite_verify_preview($site,$token,microsite_preview_secret(),time()))return null;
        $user=current_user();if(!$user)return null;
        try{microsite_assert_actor(db(),(int)$site['studio_id'],(int)$user['id']);}catch(Throwable){return null;}
        return $site;
    }
    if(!preg_match('/^editor-[a-f0-9]{48}$/D',$token))return null;
    $item=$_SESSION['microsite_editor_previews'][$token]??null;$user=current_user();
    if(!$user||!is_array($item)||($item['expires']??0)<time()||($item['studio_id']??0)!==(int)$site['studio_id'])return null;
    try{microsite_assert_actor(db(),(int)$site['studio_id'],(int)$user['id']);}catch(Throwable){return null;}
    $site['draft']=$item['draft'];$site['_layout_preview']=!empty($item['layout_preview']);$site['_preview_logo']=$item['preview_logo']??'';return $site;
}
function microsite_json_response(array $data,int $status=200):never {
    http_response_code($status);header('Content-Type: application/json; charset=utf-8');header('Cache-Control: private, no-store');
    echo json_encode($data,JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR);exit;
}
function microsite_safe_error(Throwable $error):string {
    error_log('Microsite: '.get_class($error).': '.$error->getMessage());
    if($error instanceof PDOException||$error instanceof Error||$error instanceof JsonException)return 'These changes could not be saved. Please try again. Your published website is unchanged.';
    return $error instanceof InvalidArgumentException||$error instanceof DomainException||get_class($error)===RuntimeException::class?$error->getMessage():'These changes could not be saved. Please try again.';
}
function microsite_handle_api():never {
    $user=current_user();if(!$user)microsite_json_response(['ok'=>false,'error'=>'Your session expired. Sign in again before saving.'],401);
    $setup=function_exists('signup_state')?signup_state($user):null;
    if($setup&&($setup['stage']??0)<5)microsite_json_response(['ok'=>false,'error'=>'Finish building your studio before editing your website.'],409);
    if($_SERVER['REQUEST_METHOD']!=='POST')microsite_json_response(['ok'=>false,'error'=>'Use the Website controls to save changes.'],405);
    try {
        if((int)($_SERVER['CONTENT_LENGTH']??0)>350000)throw new InvalidArgumentException('This page is too large to save.');
        $body=json_decode(file_get_contents('php://input',false,null,0,350001),true,64,JSON_THROW_ON_ERROR);
        if(!is_array($body)||!is_string($body['csrf']??null)||!hash_equals(csrf_token(),$body['csrf']))microsite_json_response(['ok'=>false,'error'=>'This form expired. Reload the page before saving.'],419);
        microsite_preview_secret(); // Fail before any durable change if previews cannot be signed.
        $site=microsite_owner_site($user);$revision=(int)($body['revision']??-1);$action=(string)($body['action']??'');$mode=(string)($body['mode']??'desktop');
        if(!in_array($action,['save','publish','preview'],true))throw new InvalidArgumentException('Unknown Website action.');
        if(!is_array($body['draft']??null))throw new InvalidArgumentException('No page changes were supplied.');
        $page=(string)($body['site_page']??'home');if(!isset(microsite_page_titles()[$page]))$page='home';
        if($action==='preview'){
            $draft=microsite_validate_draft(db(),(int)$user['studio_id'],$body['draft']);
            microsite_json_response(['ok'=>true,'preview_url'=>microsite_unsaved_preview_url($site,$draft,$page,($body['layout_preview']??false)===true)]);
        }
        // Save exactly the supplied whole draft under an optimistic revision; a stale editor cannot overwrite newer work.
        $site=microsite_save_draft(db(),(int)$user['studio_id'],$revision,$body['draft'],(int)$user['id'],$mode);
        if($action==='publish')$site=microsite_publish(db(),(int)$user['studio_id'],(int)$site['revision'],(int)$user['id']);
        $page=(string)($body['site_page']??'home');if(!isset(microsite_page_titles()[$page]))$page='home';
        microsite_json_response(['ok'=>true,'site'=>$site,'preview_url'=>microsite_admin_preview_url($site,$page)]);
    } catch(InvalidArgumentException|DomainException|JsonException $e) {microsite_json_response(['ok'=>false,'error'=>microsite_safe_error($e)],422);}
      catch(Throwable $e) {microsite_json_response(['ok'=>false,'error'=>microsite_safe_error($e)],409);}
}
function microsite_route_public():void {
    foreach(['site','site_page','site_preview','page']as$key)if(isset($_GET[$key])&&!is_string($_GET[$key])){http_response_code(400);echo 'Invalid website address.';return;}
    $slug=trim((string)($_GET['site']??''));
    if($slug===''||strlen($slug)>63){http_response_code(404);echo 'Website not found.';return;}
    $q=db()->prepare("SELECT s.*,u.display_name FROM studios s JOIN users u ON u.id=s.owner_user_id JOIN microsite_sites ms ON ms.studio_id=s.id WHERE ms.slug=? AND s.status='active' AND s.account_kind='artist'");$q->execute([$slug]);$studio=$q->fetch();if($studio)$studio['display_name']=studio_scoped_display_name((int)$studio['id'],(string)$studio['display_name']);
    if(!$studio){http_response_code(404);echo 'Website not found.';return;}
    $site=microsite_get(db(),(int)$studio['id']);$token=(string)($_GET['site_preview']??'');$preview=$token!=='';
    if($preview&&microsite_preview_stranger($site,$token)){http_response_code(404);header('Cache-Control: private, no-store');echo ($_GET['page']??'')==='public-artwork'?'Artwork not found.':'Page not found.';return;}
    if(!$preview&&function_exists('public_page_cache_capture'))public_page_cache_capture((int)$studio['id']);
    if($preview){$previewSite=microsite_authorized_preview_site($site,$token);if(!$previewSite){http_response_code(403);header('Cache-Control: private, no-store');echo '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.h(t('website.preview.expired_title','Preview expired')).'</title><h1>'.h(t('website.preview.expired_heading','This preview has expired')).'</h1><p>'.h(t('website.preview.expired_text','Previews are for the artist only. If this is your website, sign in to Studio and choose Preview website again.')).'</p>';return;}$site=$previewSite;}
    // Offline, or not published yet: the same Coming soon page, because the plain address of the install is this website.
    if(!$preview&&(!$site['is_online']||$site['published']===null)){http_response_code(200);header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, follow, noarchive');microsite_render_offline($site,$studio);return;}
    $page=(string)($_GET['site_page']??'home');if(!in_array($page,['home','work','about','exhibitions','press','contact'],true)){http_response_code(404);echo 'Page not found.';return;}
    if(!$preview&&!in_array($page,['home','work'],true)){
        $nav=array_column($site['published']['navigation'],null,'page');if(empty($nav[$page]['visible'])){http_response_code(404);echo 'Page not found.';return;}
    }
    if($preview){header('Cache-Control: private, no-store');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow, noarchive');}
    $_GET['studio']=$studio['slug'];
    microsite_set_public_context($site,$studio,$preview,$token);
    if(($_GET['page']??'')==='public-artwork')render_public_artwork();else microsite_render_public($site,$studio,$page,$preview);
}
function microsite_form_start(array $site,string $action,string $screen):void { ?><form method="post"<?=$action==='design'?' id="microsite-design-form" enctype="multipart/form-data"':''?> action="<?=h(url('microsite',['screen'=>$screen]))?>"><?=csrf_field()?><input type="hidden" name="action" value="<?=h($action)?>"><input type="hidden" name="revision" value="<?=(int)$site['revision']?>"><?php }
function microsite_handle_admin_post(array $user,array $site,string $screen):void {
    if($_SERVER['REQUEST_METHOD']!=='POST')return;verify_csrf();
    $newLogo=null;$previewLogo='';
    try {
        $id=(int)$user['studio_id'];$actor=(int)$user['id'];$revision=(int)($_POST['revision']??-1);$draft=$site['draft'];$action=(string)($_POST['action']??'');
        if($action==='publish')$site=microsite_publish(db(),$id,$revision,$actor);
        elseif($action==='restore')$site=microsite_restore(db(),$id,(int)($_POST['version_id']??0),$revision,$actor);
        else {
            if(in_array($action,['design','design-preview'],true)){
                if($revision!==$site['revision'])throw new RuntimeException('Your website changed in another window. Reload before saving.');
                if(!in_array($_POST['design_intent']??'draft',['draft','publish'],true))throw new InvalidArgumentException('Choose Save as draft or Publish changes.');
                foreach(['design_style','menu_font','template','palette','typography','header','navigation_alignment','name_font','heading_font','body_font','accent','link_tone','spacing','content_width','columns','button_style','heading_size','body_size','header_size','name_size','menu_size']as $key)$draft['settings'][$key]=(string)($_POST[$key]??$draft['settings'][$key]);
                $startingDesign=(string)($_POST['apply_design_layouts']??'');
                if($startingDesign!==''){
                    if($startingDesign!==$draft['settings']['design_style']||!isset(microsite_design_presets()[$startingDesign]))throw new InvalidArgumentException('Choose an available website design.');
                    $draft=microsite_apply_design_layouts(db(),$id,$site,$draft,$startingDesign);
                }
                if(isset($_POST['show_page_headings'])&&$_POST['show_page_headings']!=='1')throw new InvalidArgumentException('Choose whether to show page headlines.');
                $draft['settings']['show_page_headings']=isset($_POST['show_page_headings']);
                $draft['settings']['show_footer']=isset($_POST['show_footer'])&&!in_array((string)$_POST['show_footer'],['','0','false'],true);
                foreach(['sticky_header','contact_socials','back_to_top'] as $switch)$draft['settings'][$switch]=isset($_POST[$switch])&&!in_array((string)$_POST[$switch],['','0','false'],true);
                foreach(['show_work_filters','show_also_available','desktop_hamburger'] as $switch)$draft['settings'][$switch]=isset($_POST[$switch])&&!in_array((string)$_POST[$switch],['','0','false'],true);
                foreach(microsite_social_choices()as$key=>$choice)if(array_key_exists('social_'.$key,$_POST))$draft['settings']['social_links'][$key]=microsite_social_input_url($key,$_POST['social_'.$key]);
                if(isset($_POST['remove_logo'])){$draft['settings']['logo']=null;$draft['settings']['header']='name';}
                elseif(isset($_FILES['logo_file'])&&($_FILES['logo_file']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
                    if($action==='design-preview'){
                        $upload=$_FILES['logo_file'];
                        if(($upload['error']??-1)!==UPLOAD_ERR_OK||!is_string($upload['tmp_name']??null)||!is_uploaded_file($upload['tmp_name']))throw new InvalidArgumentException('Choose a PNG, JPEG or WebP logo under 2 MB and try again.');
                        $size=filesize($upload['tmp_name']);if($size===false||$size>2*1024*1024)throw new InvalidArgumentException('Choose a logo under 2 MB.');
                        $bytes=file_get_contents($upload['tmp_name']);if($bytes===false)throw new RuntimeException('The logo could not be read.');
                        $previewLogo='data:image/png;base64,'.base64_encode(microsite_logo_encode($bytes));
                        // Keep transient pixels outside validated/saved settings and immutable logo storage.
                        $draft['settings']['header']='name';
                    }else{$newLogo=microsite_logo_upload(db(),$id,$actor,$_FILES['logo_file']);$draft['settings']['logo']=$newLogo;$draft['settings']['header']='logo';}
                }
            }
            elseif($action==='sharing'){
                if(!in_array($_POST['sharing_intent']??'draft',['draft','publish'],true))throw new InvalidArgumentException('Choose Save as draft or Publish changes.');
                foreach(['search_title','search_description']as $key)$draft['settings'][$key]=trim((string)($_POST[$key]??''));
                foreach(['social_image','favicon']as $key){$raw=trim((string)($_POST[$key]??''));if(preg_match('/^upload:([a-f0-9]{32})$/D',$raw,$m))$draft['settings'][$key]=['kind'=>'upload','id'=>$m[1]];elseif(preg_match('/^(?:artwork:)?([0-9]+)$/D',$raw,$m)&&(int)$m[1]>0)$draft['settings'][$key]=['kind'=>'artwork','id'=>(int)$m[1]];else $draft['settings'][$key]=null;}
            }elseif($action==='navigation'){
                $page=(string)($_POST['page_type']??'');$index=array_search($page,array_column($draft['navigation'],'page'),true);
                if($index===false||$page==='work')throw new InvalidArgumentException('Choose an editable website page.');
                $direction=(string)($_POST['direction']??'');
                if(in_array($direction,['before','after'],true)){
                    $targetPage=(string)($_POST['target_page']??'');
                    if($targetPage==='work'||$targetPage===$page||!in_array($targetPage,array_column($draft['navigation'],'page'),true))throw new InvalidArgumentException('Choose another editable menu page.');
                    $moving=$draft['navigation'][$index];array_splice($draft['navigation'],$index,1);
                    $target=array_search($targetPage,array_column($draft['navigation'],'page'),true)+($direction==='after'?1:0);
                    array_splice($draft['navigation'],$target,0,[$moving]);
                }elseif(in_array($direction,['up','down'],true)){
                    $target=$index+($direction==='up'?-1:1);
                    if($target>=0&&$target<count($draft['navigation']))[$draft['navigation'][$index],$draft['navigation'][$target]]=[$draft['navigation'][$target],$draft['navigation'][$index]];
                }else throw new InvalidArgumentException('Choose how to move this menu page.');
            }elseif($action==='work-label'){
                if(!in_array($_POST['work_intent']??'draft',['draft','publish'],true))throw new InvalidArgumentException('Choose Save draft or Publish changes.');
                $draft['navigation'][array_search('work',array_column($draft['navigation'],'page'),true)]['label']=trim((string)($_POST['work_label']??''));
            }
            elseif($action==='contact'){$draft['settings']['contact_form_enabled']=isset($_POST['contact_form_enabled']);}
            else throw new InvalidArgumentException('Choose a Website action.');
            if($action==='design-preview'){
                $draft=microsite_validate_draft(db(),$id,$draft);
                microsite_json_response(['ok'=>true,'preview_url'=>microsite_unsaved_preview_url($site,$draft,'home',false,$previewLogo)]);
            }
            if(($action==='design'&&($_POST['design_intent']??'draft')==='publish')||($action==='work-label'&&($_POST['work_intent']??'draft')==='publish')||($action==='sharing'&&($_POST['sharing_intent']??'draft')==='publish')){
                $site=microsite_publish(db(),$id,$revision,$actor,$draft);$action='publish';
            }else $site=microsite_save_draft(db(),$id,$revision,$draft,$actor,'desktop');
        }
        flash('success',($action==='publish'?($site['is_online']?'Your website changes are published.':'Your website changes are published. Your website remains offline until you use the header switch.'):(in_array($action,['design','work-label','sharing'],true)?'Draft saved. Your published website is unchanged.':'Changes saved.')));
        redirect($action==='work-label'&&$screen!=='work'?url('gallery'):url('microsite',['screen'=>$screen]));
    } catch(Throwable $e){if($newLogo!==null){$failedPath=microsite_logo_path((int)$user['studio_id'],$newLogo);if(is_file($failedPath))unlink($failedPath);}if(($_POST['action']??'')==='design-preview')microsite_json_response(['ok'=>false,'error'=>microsite_safe_error($e)],422);$GLOBALS['microsite_form_error']=microsite_safe_error($e);}
}
function microsite_setup_items():array{
    return [['design','Site design','One considered look, everywhere.'],['pages','Your website pages','Edit what each page says and shows.'],['address','Web address','Where your website lives.'],['sharing','Search & sharing','Your first impression in a link.']];
}
function microsite_setup_thumb(string $key):string{
    $thumbs=[
        'pages'=>['th-pages','<span><i></i><em></em></span><span><i></i><em></em></span><span><i></i><em></em></span>'],
        'design'=>['th-grid','<i></i><i></i><i></i><i></i>'],
        'address'=>['th-address','<span><i></i><em></em></span><i class="blk"></i>'],
        'sharing'=>['th-link','<i class="img"></i><em></em><em class="s"></em>'],
    ];
    [$class,$inner]=$thumbs[$key]??['',''];
    return '<span class="ms-acc-icon '.$class.'" aria-hidden="true">'.$inner.'</span>';
}
function microsite_render_heading(array $site,string $screen,string $title,string $purpose,bool $editor=false):void {
    $actor=current_user();$sampleStudio=['id'=>(int)$site['studio_id'],'display_name'=>(string)($actor['display_name']??'')];
    $publicDraft=sample_website_public_snapshot($site['draft'],$sampleStudio);
    if($publicDraft!==$site['draft']){
        $examples=[];foreach($site['draft']['pages']??[] as $page=>$data){if($editor&&$page!==$screen)continue;foreach($data['content']??[] as $i=>$node)if($node!==($publicDraft['pages'][$page]['content'][$i]??null))$examples[]=$editor?(trim((string)($node['props']['heading']??''))?:trim((string)($node['props']['title']??''))?:trim((string)($node['props']['publication']??''))?:($node['type']??'section')):ucfirst($page);}
        echo '<p class="alert" role="status"><strong>Preview only:</strong> supplied example photos and fictional writing stay in your private preview. Your own content can be published.';
        if($examples)echo ' Example content appears in '.h(implode('; ',array_unique($examples))).'.';
        if(!empty($site['published']))echo ' <a href="'.h(url('microsite-public',['site'=>$site['slug'],'site_page'=>'home'])).'" target="_blank" rel="noopener">View public website</a>';
        echo '</p>';
    }

    if($editor){if(isset($GLOBALS['microsite_form_error']))echo '<p class="alert alert--error" role="alert">'.h($GLOBALS['microsite_form_error']).'</p>';return;}
    ?>
    <?php if(!in_array($screen,['pages','design','address','sharing'],true)):?><a class="ms-back" href="<?=h(url('microsite'))?>">← Your website pages</a><?php endif?>
    <?php if(in_array($screen,['pages','design','address','sharing'],true)):?>
    <div class="ms-heading ms-heading--settings"><div class="ms-settings-copy"><p class="eyebrow">YOUR WEBSITE</p><h1><?=h($title)?></h1><p class="ms-purpose"><?=h($purpose)?></p>
    <?php if($screen==='design'):?><div class="ms-desktop-settings"><?php microsite_render_design_actions($site,'top');?></div>
    <?php elseif($site['published']!==$site['draft']&&!in_array($screen,['sharing','address'],true)):?><div class="ms-actions"><?php microsite_form_start($site,'publish',$screen);?><button class="set-btn ms-black" type="submit">Publish changes</button></form></div><?php endif;?></div>
    <nav class="ms-setup-nav" aria-label="Website settings"><?php foreach(microsite_setup_items()as[$key,$name,$note]):?><?php if($key===$screen):?><div class="ms-setup-current" aria-current="page"><?=microsite_setup_thumb($key)?><span class="ms-setup-text"><strong><?=h($name)?></strong><small><?=h($note)?></small></span></div><?php else:?><a href="<?=h(url('microsite',$key==='pages'?[]:['screen'=>$key]))?>"><?=microsite_setup_thumb($key)?><span class="ms-setup-text"><strong><?=h($name)?> <span aria-hidden="true">→</span></strong><small><?=h($note)?></small></span></a><?php endif?><?php endforeach?></nav></div>
    <?php else:?>
    <div class="ms-heading"><div><p class="eyebrow">YOUR WEBSITE</p><h1><?=h($title)?></h1><p><?=h($purpose)?></p></div><?php if(!in_array($screen,['design','work'],true)&&$site['published']!==$site['draft']):?><div class="ms-actions"><?php microsite_form_start($site,'publish',$screen);?><button class="set-btn ms-black" type="submit">Publish changes</button></form></div><?php endif;?></div>
    <?php endif?>
    <?php if(isset($GLOBALS['microsite_form_error'])):?><p class="alert alert--error" role="alert"><?=h($GLOBALS['microsite_form_error'])?></p><?php endif;
}
function microsite_render_admin(array $user):void {
    try{$site=microsite_owner_site($user);}catch(Throwable $e){http_response_code(403);render_app_start($user,'Website','microsite');echo '<h1>Website is not available</h1><p>This area is available to artist studio owners and administrators.</p>';render_app_end();return;}
    $screen=microsite_allowed_screen((string)($_GET['screen']??'pages'));microsite_handle_admin_post($user,$site,$screen);
    $titles=microsite_page_titles();$editor=isset($titles[$screen]);$title=$titles[$screen]??['pages'=>'Your website pages','work'=>'Work','design'=>'Site design','address'=>'Web address','sharing'=>'Search & sharing'][$screen];
    $purposes=['pages'=>'Choose a page to make it your own.','home'=>'Shape the first page visitors see.','work'=>'Choose the name visitors see in your website menu.','about'=>'Tell visitors about you and your practice.','exhibitions'=>'Present your exhibitions and selected highlights.','press'=>'Share reviews, interviews and press resources.','contact'=>'Decide how visitors can reach you.','design'=>'One shared style for every page of your website.','address'=>'Give visitors a clear way to find you.','sharing'=>'Decide how your website is introduced in search results and links.'];
    render_app_start($user,$title,'microsite',true,'ms-admin'.($editor?' ms-page-editor':''));?><link rel="stylesheet" href="<?=h(asset_url('assets/microsite-admin.css'))?>"><link rel="stylesheet" href="<?=h(microsite_font_stylesheet(array_keys(microsite_font_choices())))?>"><?php
    microsite_render_heading($site,$screen,$title,$purposes[$screen],$editor);
    $works=microsite_owner_artworks($user);usort($works,static fn($a,$b)=>strcmp((string)($b['created_at']??$b['updated_at']??''),(string)($a['created_at']??$a['updated_at']??'')));$settings=$site['draft']['settings'];
    if($screen==='pages'){
        ?><div class="ms-status"><span class="ms-dot"></span><span><?=$site['published']===null?'Draft website':($site['published']===$site['draft']?'Live':'Changes not published')?></span><span><?=h(microsite_install_host())?></span></div><div class="ms-list"><?php
        $rows=[['page'=>'home','label'=>'Home','visible'=>true],...$site['draft']['navigation']];
        foreach($rows as $row){$p=$row['page'];$purpose=['home'=>'The first impression of your work.','work'=>'Menu name only. Artworks come from Your works.','about'=>'Your story and your practice.','exhibitions'=>'Your exhibitions and selected highlights.','press'=>'Reviews, interviews and resources for writers.','contact'=>'How visitors can reach you.'][$p];
            ?><div class="ms-row" data-site-page="<?=h($p)?>"><span class="ms-page-icon" aria-hidden="true"><?=icon('browser')?></span><div class="ms-row-copy"><h2><?=h($row['label'])?></h2><?php if($row['label']!==($titles[$p]??'Work')):?><small><?=h($titles[$p]??'Work')?></small><?php endif?><p><?=h($purpose)?></p></div><?php if($p!=='home'):?><span class="ms-tag"><?=$row['visible']?'Visible':'Hidden'?></span><?php endif?><span class="ms-tag"><?=$site['published']===null?'Not published':(microsite_page_is_live($site,$p)?'Live':'Changes not published')?></span><a class="set-btn set-btn--small" href="<?=h(url('microsite',['screen'=>$p]))?>">Edit page</a>
            <?php if(!in_array($p,['home','work'],true)):?><div class="ms-order"><?php microsite_form_start($site,'navigation','pages');?><input type="hidden" name="page_type" value="<?=h($p)?>"><button type="submit" name="direction" value="up" aria-label="Move <?=h($row['label'])?> up">↑</button><button type="submit" name="direction" value="down" aria-label="Move <?=h($row['label'])?> down">↓</button></form></div><?php endif?></div><?php }
        ?></div>
        <?php $versions=db()->prepare('SELECT id,revision,created_at FROM microsite_versions WHERE studio_id=? ORDER BY id DESC LIMIT 10');$versions->execute([(int)$user['studio_id']]);$history=$versions->fetchAll();if($history):?><details class="ms-history"><summary>Previous publications</summary><p>Restore a previous publication as a draft, then review it before publishing.</p><?php foreach($history as $v):microsite_form_start($site,'restore','pages');?><input type="hidden" name="version_id" value="<?=(int)$v['id']?>"><span><?=h($v['created_at'])?> UTC</span><button class="set-btn set-btn--small">Restore as draft</button></form><?php endforeach?></details><?php endif;
    }elseif($screen==='work'){
        microsite_render_work_name($site);
    }elseif($editor){

        $designKey=(string)($settings['design_style']??'classic');if(!isset(microsite_design_presets()[$designKey]))$designKey='classic';
        $boot=['design'=>['key'=>$designKey,'name'=>microsite_design_presets()[$designKey]['name'],'layouts'=>microsite_design_layouts($designKey)],'original_layout'=>microsite_original_page_layout(db(),(int)$user['studio_id'],$site,$screen),'images'=>microsite_image_library($site),'upload_endpoint'=>url('microsite-image-upload'),'site'=>$site,'page'=>$screen,'works'=>array_map(static fn($w)=>['id'=>(int)$w['id'],'title'=>$w['title'],'primary_image'=>public_versioned_image_url((string)$w['primary_image'],$w['updated_at']??''),'year_created'=>$w['year_created'],'public_description'=>(string)($w['public_description']??''),'catalog_caption'=>(string)($w['catalog_caption']??'')],$works),'portrait_url'=>(microsite_public_media(['kind'=>'portrait'],(int)$user['studio_id'])['url']??''),'artist_name'=>(string)studio_setting((int)$user['studio_id'],'public_artist_name',$user['display_name']),'csrf'=>csrf_token(),'endpoint'=>url('microsite-api'),'preview_url'=>microsite_admin_preview_url($site,$screen),'layouts_css'=>asset_url('assets/microsite-layouts.css'),'public_css'=>asset_url('assets/microsite-public.css'),'design_css'=>(($designSheets=microsite_design_stylesheets($designKey))[1]??'')!==''?asset_url($designSheets[1]):'','design_tokens'=>microsite_design_tokens($settings)];
        $boot['logo_url']=microsite_logo_url($site,true);
        // Unsaved editor changes are kept in the browser per studio and signed-in person only.
        $boot['keep_scope']=(int)$user['studio_id'].'-'.(int)($user['id']??0);
        $boot['social_links']=microsite_social_items($settings);
        $boot['site']['draft']=json_decode(microsite_json($site['draft']));
        ?><div id="microsite-editor"><p role="status">Opening your page editor…</p></div><noscript><p>Turn on JavaScript to edit your website. Your saved website is unchanged.</p></noscript><script id="microsite-editor-data" type="application/json"<?=function_exists('csp_nonce_attr')?csp_nonce_attr():''?>><?=json_encode($boot,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR)?></script><link rel="stylesheet" href="<?=h(asset_url('assets/microsite-editor.css'))?>"><script src="<?=h(asset_url('assets/microsite-editor.js'))?>" defer></script><?php
    }elseif($screen==='design'){
        microsite_render_design($user,$site,$works);
    }elseif($screen==='sharing'){
        microsite_render_sharing($user,$site,$works);
    }elseif($screen==='address'){
        microsite_render_address($user,$site);
    }
    ?><script src="<?=h(asset_url('assets/microsite-admin.js'))?>" defer></script><?php render_app_end();
}

/** Work is always the artwork catalogue; this form changes only its menu label. */
function microsite_render_work_name(array $site):void {
    $work=array_column($site['draft']['navigation'],null,'page')['work'];
    $label=isset($GLOBALS['microsite_form_error'])&&is_string($_POST['work_label']??null)?$_POST['work_label']:$work['label'];
    ?><section class="ms-fields ms-work-label"><p>Artworks on this page come from <a href="<?=h(url('artworks'))?>">Your works</a>. You can only change the name shown in your website menu here.</p>
    <?php microsite_form_start($site,'work-label','work');?><label for="ms-work-label">Name in your website menu<input id="ms-work-label" name="work_label" maxlength="24" required value="<?=h($label)?>" aria-describedby="ms-work-label-hint"></label><p id="ms-work-label-hint">For example, Work, Gallery or Paintings.</p>
    <div class="ms-work-label-actions"><button class="set-btn" type="submit" name="work_intent" value="draft">Save draft</button><button class="button button--primary ms-publish" type="submit" name="work_intent" value="publish">Publish changes</button></div><p class="ms-work-label-note">Save draft keeps the new name private. Publish changes updates your website, including any other saved page drafts.</p></form></section><?php
}

function microsite_accordion_summary(string $title,string $note,string $thumb,string $live=''):string
{
    $thumbs=[
        'grid'=>'<i></i><i></i><i></i><i></i>',
        'header'=>'<i class="th-name"></i><span><em></em><em></em><em></em></span>',
        'split'=>'<i class="th-img"></i><span><em></em><em></em><em class="s"></em></span>',
        'type'=>'<b>Aa</b><span><i></i><i></i><i></i></span>',
        'width'=>'<i class="th-page"></i><i class="th-rule"></i>',
        'nav'=>'<i class="th-name"></i><span><i></i><i></i><i></i></span>',
        'footer'=>'<span><em></em><em class="s"></em></span><i class="th-bar"></i>',
    ];
    $inner=$live!==''?$live:($thumbs[$thumb]??'');
    return '<summary><span class="ms-acc-icon th-'.h($thumb).'" aria-hidden="true">'.$inner.'</span><h2>'.str_replace('pre-made','<span class="nw">pre-made</span>',h($title)).'</h2><span class="ms-acc-note">'.h($note).'</span></summary>';
}

function microsite_design_label(string $label,string $help):string {
    return '<span class="ms-choice-label">'.h($label).' '.field_help($help,'About '.strtolower($label)).'</span>';
}
/** One On/Off switch card. Every switch in Site design looks and behaves the same, and its (?) card says what it does. */
function microsite_switch(string $name,string $title,string $help,string $detail,bool $on,string $inputAttr='',string $stateAttr=''):string {
    return '<label class="set-toggle ms-page-headings-toggle"><input type="checkbox" name="'.h($name).'" value="1" role="switch"'.($inputAttr!==''?' '.$inputAttr:'').($on?' checked':'').'><span class="set-toggle-track" aria-hidden="true"><span></span></span><span class="set-toggle-text"><span>'.h($title).' '.field_help($help,'About '.strtolower($title)).' <strong data-switch-state'.($stateAttr!==''?' '.$stateAttr:'').'>'.($on?'On':'Off').'</strong></span><small>'.h($detail).'</small></span></label>';
}
function microsite_render_design_actions(array $site,string $position):void {
    $pending=$site['published']!==$site['draft'];
    $status=$pending?'Changes saved privately':'No unpublished changes';
    ?><div class="ms-design-actions ms-design-actions-<?=h($position)?>" data-design-pending="<?=$pending?'true':'false'?>">
    <div class="ms-publication-state"><strong data-design-status role="status"><?=h($status)?></strong><small data-design-guidance><?=$pending?'Your live website has not changed. Publish when you are ready.':'Your saved design matches the published version.'?></small></div>
    <div class="ms-actions"><button class="set-btn ms-save-draft" form="microsite-design-form" type="submit" name="design_intent" value="draft">Save as draft</button><button class="button button--primary ms-publish" form="microsite-design-form" type="submit" name="design_intent" value="publish"<?=$pending?'':' disabled'?>>Publish changes</button></div></div><?php
}
function microsite_render_header_choices(array $site,array $user):void {
    $s=$site['draft']['settings'];$nameSize=(string)($s['name_size']??$s['header_size']??'medium');$logo=microsite_logo_url($site,true);$artist=(string)studio_setting((int)$user['studio_id'],'public_artist_name',$user['display_name']);
    ?><details class="ms-header-settings ms-design-accordion"><?=microsite_accordion_summary('Your header','Logo, artist name and menu.','header')?><div class="ms-accordion-body"><p>A consistent home for your name or logo and the pages you choose to show.</p>
    <div class="ms-header-controls"><fieldset class="ms-header-identity"><legend><?=microsite_design_label('Show in the header','Choose your artist name or a logo. This same identity appears at the top of every page.')?></legend><div class="ms-identity-options">
    <label><input type="radio" name="header" value="name"<?=$s['header']==='name'?' checked':''?>> Artist name</label><label><input type="radio" name="header" value="logo"<?=$s['header']==='logo'?' checked':''?>> Your logo</label></div>
    <label class="ms-logo-upload"><?=microsite_design_label('Upload a logo','Choose a PNG, JPEG or WebP file up to 2 MB. The whole logo fits within the header area without cropping or stretching. Uploading selects Your logo.')?><input type="file" name="logo_file" accept="image/png,image/jpeg,image/webp" aria-describedby="ms-logo-help"></label><small id="ms-logo-help">PNG, JPEG or WebP · up to 2 MB. Transparent PNG works especially well. Uploading selects your logo.</small>
    <small>We fit the whole logo inside a 220 px wide header area. Its height follows your header size, with no stretching or cropping.</small>
    <?php if($logo!==''):?><div class="ms-saved-logo"><img src="<?=h($logo)?>" alt="Your saved logo"><button type="submit" name="remove_logo" value="1" data-delete-label="your website logo" class="set-btn set-btn--small">Remove logo</button></div><?php endif?>
    </fieldset><fieldset class="ms-menu-options"><legend><?=microsite_design_label('Menu position','Place the menu at the right edge, beside your identity, or centered below a centered name or logo. On phones, visitors open the links with a menu button. If you turn on the hamburger menu below, computers use the button too.')?></legend><div class="ms-menu-grid"><?php foreach(['right'=>'Menu to the right','left'=>'Menu beside your identity','center'=>'Centered name or logo above menu'] as $position=>$label):?><label class="ms-menu-choice"><input type="radio" name="navigation_alignment" value="<?=$position?>"<?=$s['navigation_alignment']===$position?' checked':''?>><span class="ms-menu-preview ms-menu-<?=$position?>" aria-hidden="true"><span class="ms-mini-identity"><span data-header-name><?=h($artist)?></span><img data-header-logo src="<?=$logo!==''?h($logo):'data:,'?>" alt="" hidden><span data-header-placeholder hidden>Your logo</span></span><span class="ms-mini-nav"><i></i><i></i><i></i></span></span><strong><?=$label?></strong></label><?php endforeach?></div><small>On phones, a menu button opens your page links.</small></fieldset></div><div class="ms-header-switches"><?=microsite_switch('sticky_header','Keep the header at the top while scrolling','When on, your header stays fixed at the top of every page while visitors scroll down. When off, it scrolls away with the page. This applies to your whole website.','Your name and menu stay in view as visitors scroll.',!empty($s['sticky_header']))?><?=microsite_switch('desktop_hamburger','Hamburger menu on computers too','The hamburger is the small menu button. Phones always have one. When this is on, computers use it too, and your menu opens as a full-screen layer in your own colors. When off, computers show your menu links across the top of the page. This applies to your whole website.','Your menu opens from a small button on every screen. When off, computers show the links across the top.',!empty($s['desktop_hamburger']),'data-hamburger-switch')?></div><div class="ms-header-preview-top"><strong>Live header preview</strong><label>Menu font<select name="menu_font"><option value="body"<?=($s['menu_font']??'body')==='body'?' selected':''?>>Use body font</option><option value="heading"<?=($s['menu_font']??'body')==='heading'?' selected':''?>>Use heading font</option></select></label><label><?=microsite_design_label('Menu text size','Default keeps the current menu size. Larger adds 3 pixels and Largest adds 6 pixels on desktop. Phones use a smaller, readable scale and a menu button. The live header preview shows your desktop choice.')?><select name="menu_size"><?php foreach(['default'=>'Default','larger'=>'Larger','largest'=>'Largest'] as $key=>$label):?><option value="<?=$key?>"<?=$s['menu_size']===$key?' selected':''?>><?=$label?></option><?php endforeach?></select><small>Make navigation easier to read. The preview updates as you choose.</small></label><label><?=microsite_design_label('Artist name size','Sets how large your artist or studio name appears in the header. The two largest sizes give your name real presence, and the header grows to fit it. If you show a logo instead, its size follows Header size.')?><select name="name_size"><?php foreach(['small'=>'Small','medium'=>'Medium','large'=>'Large','xlarge'=>'Extra large','xxlarge'=>'Largest']as$key=>$name):?><option value="<?=$key?>"<?=$nameSize===$key?' selected':''?>><?=$name?></option><?php endforeach?></select><small>The same name size on every page.</small></label><label><?=microsite_design_label('Header size','Changes the height of the header and the size of your logo. Your name has its own size choice. It stays consistent on every page. Menu text size is a separate choice.')?><select name="header_size"><?php foreach(['small'=>'Compact','medium'=>'Balanced','large'=>'Generous']as$key=>$name):?><option value="<?=$key?>"<?=$s['header_size']===$key?' selected':''?>><?=$name?></option><?php endforeach?></select><small>The same header height on every page.</small></label></div><div class="ms-header-live artist artist-nav-<?=h($s['navigation_alignment'])?><?=!empty($s['desktop_hamburger'])?' is-hamburger':''?>" style="<?=h(microsite_design_style($s))?>"><div class="artist-inner"><header class="artist-header"><div class="artist-heading"><span class="artist-name" data-header-name><?=h($artist)?></span><span class="artist-name artist-logo-link" data-header-logo-wrap hidden><img class="artist-logo" data-header-logo alt="<?=h($artist)?>" hidden></span><span class="artist-name" data-header-placeholder hidden>Your logo</span></div><span class="ms-header-live-button" aria-hidden="true"><svg viewBox="0 0 24 24" width="24" height="24" focusable="false"><path d="M3 6h18M3 12h18M3 18h18"/></svg></span><nav class="artist-nav" aria-label="Header preview menu"><?php foreach($site['draft']['navigation'] as $item):if(!$item['visible'])continue;?><span><?=h($item['label'])?></span><?php endforeach?></nav></header><div class="artist-page-heading<?=($s['show_page_headings']??true)?'':' artist-page-heading-hidden'?>" data-page-heading-preview><h1 class="artist-page-title">Work</h1></div></div></div><p class="ms-header-note">Save as draft keeps these choices private. Publish changes applies them to your whole website.</p></div></details><?php
}
function microsite_render_width_choices(array $settings):void {
    ?><details class="ms-fields ms-width-settings ms-design-accordion"><?=microsite_accordion_summary('Website width','How wide your pages are.','width')?><div class="ms-accordion-body"><fieldset><legend><?=microsite_design_label('Website width','Standard keeps the existing 1200 px page width. Wide uses up to 1440 px for a larger canvas. Extra wide uses up to 1760 px, for designs that want a lot of air around the work. This applies to every page, including Work and artwork details. Smaller screens adapt automatically.')?></legend><div class="ms-width-grid"><?php foreach(['standard'=>['Standard','1200 px'],'wide'=>['Wide','1440 px'],'extra'=>['Extra wide','1760 px']]as$key=>$choice):?><label class="ms-width-choice"><input type="radio" name="content_width" value="<?=$key?>"<?=$settings['content_width']===$key?' checked':''?>><span class="ms-width-diagram width-<?=$key?>" aria-hidden="true"><span><i></i><b></b><em></em><em></em><em></em></span></span><strong><?=$choice[0]?></strong><small>Up to <?=$choice[1]?></small></label><?php endforeach?></div><p>One width for your whole website. Phones and smaller screens adapt automatically.</p></fieldset></div></details><?php
}
function microsite_render_footer_choices(array $site,array $user):void {
    $s=$site['draft']['settings'];$artist=(string)studio_setting((int)$user['studio_id'],'public_artist_name',$user['display_name']);
    // The preview below follows the same rule as the website: links chosen for Contact are not repeated in the footer.
    $contactShown=false;foreach($site['draft']['navigation']??[] as$item)if(($item['page']??'')==='contact'&&!empty($item['visible']))$contactShown=true;
    ?><details class="ms-fields ms-footer-settings ms-design-accordion"><?=microsite_accordion_summary('Your footer','Name and social links.','footer')?><div class="ms-accordion-body"><div class="ms-footer-switches"><?=microsite_switch('show_footer','Show footer','Turn this off to remove the footer from every page of your website. Free plans keep one small line, Museum.Studio. This applies to your whole website.','The line at the bottom of every page, with your name and copyright. When off, it disappears. Free plans keep one small line, Museum.Studio.',($s['show_footer']??true)!==false,'data-footer-switch','data-footer-state')?><?=microsite_switch('back_to_top','Back to top link','When on, a quiet Back to top link floats at the right of the screen once a visitor has scrolled down about two screens, and takes them back to the top. A short page never shows it, and neither does a phone. It works whether the footer is on or off. This applies to your whole website.','A small link at the right that appears after a long scroll. It stays even when the footer is off.',!empty($s['back_to_top']))?></div><p class="ms-footer-help"><?=microsite_design_label('Your footer','Your artist name stays at the bottom of every page, centered when there are no social links. Add only the profiles you want visitors to see. Blank fields are hidden. Save as draft to preview privately, then publish when ready.')?></p>
    <p>Your artist name is centered when no links are added. Add optional social profiles to place your name on the left and your links on the right.</p><div class="ms-design-options">
    <?php foreach(microsite_social_choices()as$key=>$choice):?><label><?=microsite_design_label($choice['label'],'Enter your '.$choice['label'].' handle, with or without @. You can also paste a full profile link. We supply the platform address. Leave blank to hide it.')?><span class="ms-social-input"><span aria-hidden="true"><?=h(microsite_social_prefix($key))?></span><input type="text" name="social_<?=h($key)?>" value="<?=h(microsite_social_input_value($key,$s['social_links'][$key]??''))?>" placeholder="yourname" maxlength="500" data-social-field="<?=h($key)?>" data-social-hosts="<?=h(json_encode($choice['hosts'],JSON_THROW_ON_ERROR))?>" spellcheck="false" autocomplete="off"></span></label><?php endforeach?>
    </div><div class="ms-footer-switches"><?=microsite_switch('contact_socials','Show my social links on the Contact page','When on, your social links appear on your Contact page instead of in the footer. When off, they appear in the footer, as long as your footer is on. Add the links in the boxes above.','Your links appear beneath your contact details and are not repeated in the footer.',!empty($s['contact_socials']))?></div><p class="ms-footer-note">Just enter your handle or paste a profile link. These website links are separate from your Studio profile.</p><strong class="ms-footer-preview-label">Live footer preview</strong><p class="ms-footer-off-note" data-footer-off-note<?=($s['show_footer']??true)!==false?' hidden':''?>>Your footer is off, so visitors will not see this.</p><div class="ms-footer-live artist<?=($s['show_footer']??true)!==false?'':' is-off'?>" data-contact-visible="<?=$contactShown?'1':'0'?>" style="<?=h(microsite_design_style($s))?>"><footer class="artist-footer"><span class="artist-footer-name">© <?=date('Y')?> <?=h($artist)?></span><nav class="artist-socials" aria-label="Footer preview social links"><?php foreach(microsite_social_choices()as$key=>$choice):?><span data-social-preview="<?=h($key)?>"<?=(empty($s['social_links'][$key])||(!empty($s['contact_socials'])&&$contactShown))?' hidden':''?>><?=h($choice['label'])?></span><?php endforeach?></nav></footer></div></div></details><?php
}

function microsite_render_design_presets(array $settings):void
{
    $current=$settings['design_style']??'classic';
    ?><details class="ms-fields ms-site-starting-designs ms-preset-accordion"><?=microsite_accordion_summary('Choose a pre-made design','A complete look to start from.','grid')?><div class="ms-accordion-body"><p>Choose a complete website design, including its colors, fonts and starting page layouts. Then make it yours: change any page layout while keeping your chosen website style. Your writing and pictures are kept.</p><input type="hidden" name="design_style" value="<?=h($current)?>"><input type="hidden" name="apply_design_layouts" value=""><div class="ms-site-design-grid">
    <?php foreach(microsite_design_presets() as $key=>$preset):$using=$key===$current;?><div class="ms-site-design-option"><button type="button" class="ms-site-design-card" data-site-design="<?=h($key)?>" data-current-design="<?=$using?'true':'false'?>" data-design-settings="<?=h(json_encode($preset['settings'],JSON_THROW_ON_ERROR))?>" aria-pressed="<?=$using?'true':'false'?>"><img src="<?=h(asset_url('assets/site-designs/'.$key.'.png'))?>" alt="Alex Rowan example of <?=h(strtolower($preset['name']))?>" width="480" height="360" loading="lazy"><strong><?=h($preset['name'])?></strong><span><?=h($preset['description'])?></span><small data-design-card-status><?=$using?'Currently using':'Use this design'?></small></button><button type="button" class="ms-preset-preview" data-preset-preview="<?=h($key)?>" aria-label="Preview <?=h($preset['name'])?>"><?=icon('eye')?> Preview</button></div><?php endforeach?>
    </div><p class="ms-design-selection" data-design-selection role="status">Preview any design before choosing. Your selection takes effect when you save.</p><dialog class="ms-preset-preview-dialog" aria-labelledby="ms-preset-preview-title"><header><strong id="ms-preset-preview-title">Design preview</strong><span>Private preview · Nothing saved</span><button type="button" data-preview-device="desktop" aria-pressed="true">Desktop</button><button type="button" data-preview-device="phone" aria-pressed="false">Phone</button><button type="button" data-close-preset-preview aria-label="Close design preview">Close</button></header><p data-preset-preview-message role="status" hidden></p><iframe title="Website design preview"></iframe></dialog></div></details><?php
}

/** Apply a starting arrangement once, on an explicit design choice, never on reads
 * or ordinary design saves. Keep every content/reference/visibility field intact. */
function microsite_apply_design_layouts(PDO $pdo,int $studioId,array $site,array $draft,string $design):array
{
    $layouts=microsite_design_layouts();
    if(!isset($layouts[$design]))throw new InvalidArgumentException('Choose an available website design.');
    // Spatial Restraint is set in type alone: it starts with the contact form off and the email link on. The Contact page editor still has the On/Off button.
    if($design==='rowan')$draft['settings']['contact_form_enabled']=false;
    foreach($layouts[$design] as $key=>$layout){
        if(!isset($draft['pages'][$key]))continue;
        $page=&$draft['pages'][$key];
        $original=microsite_original_page_layout($pdo,$studioId,$site,$key);
        if($original===null)$original=microsite_capture_page_layout($page);
        $page['root']['props']['template_original']=$original;
        $page['root']['props']['layout']=$layout;$imageIndex=0;$rule=microsite_page_layout_rules()[$layout];
        foreach($page['content'] as &$node){
            $p=&$node['props'];$type=$node['type'];
            $quote=$type==='Text'&&($p['text_style']??'standard')==='quote';
            if(in_array($type,['Heading','Text','ImageWithText','ExhibitionHighlight','ContactInvitation'],true))$p['text_align']=$quote?($rule['text_quote_align']??$rule['text_align']):$rule['text_align'];
            if($type==='Text')$p['text_layout']=$quote?($rule['quote_layout']??$rule['text_layout']):$rule['text_layout'];
            if($type==='ImageWithText'){
                $p['position']=$rule['position']==='alternate-right'?($imageIndex++%2?'left':'right'):$rule['position'];
            }
            if(in_array($type,['Image','ImageWithText'],true)){$p['image_width']=$rule['image_width'];$p['image_align']=$rule['image_align'];}
            unset($p);
        }
        unset($node,$page);
    }
    return $draft;
}

function microsite_render_design(array $user,array $site,array $works):void {
    $s=$site['draft']['settings'];$tokens=microsite_design_tokens($s);
    ?><link rel="stylesheet" href="<?=h(asset_url('assets/microsite-public.css'))?>"><div class="ms-desktop-note">Use a computer to change your site design. Preview the saved draft from the header.</div><div class="ms-desktop-settings">

    <?php microsite_form_start($site,'design','design'); microsite_render_design_presets($s);?><h2 class="ms-make-own">Make your own site</h2><?php microsite_render_header_choices($site,$user);?><details class="ms-fields ms-design-accordion"><?=microsite_accordion_summary('Image & text layout','Pictures and words together.','split')?><div class="ms-accordion-body"><fieldset class="ms-layout-options"><legend><?=microsite_design_label('Image & text layout','Only affects sections with an image beside text. Artwork focus gives the image about 58% of the available space; Image & introduction splits it equally. Standalone images and the Work grid keep their own layout. Both choices stack on phones.')?></legend><p>Choose how much room an image gets beside your words. This applies to image-and-text sections.</p><div class="ms-designs">
    <?php foreach(['gallery'=>'Artwork focus','journal'=>'Image & introduction']as$key=>$name):?><label class="ms-design-choice"><input type="radio" name="template" value="<?=$key?>"<?=$s['template']===$key?' checked':''?>>
    <span class="ms-design-preview ms-template-<?=$key?>" style="background:<?=h($tokens['--gallery-background'])?>;color:<?=h($tokens['--gallery-text'])?>;font-family:<?=h($tokens['--gallery-heading'])?>">
    <span class="ms-layout-image" aria-hidden="true"></span><span class="ms-layout-copy" aria-hidden="true"><i></i><i></i><i></i></span>
    <span class="ms-layout-allocation ms-layout-image-allocation">Image · <?=$key==='gallery'?'58%':'50%'?></span><span class="ms-layout-allocation">Text · <?=$key==='gallery'?'42%':'50%'?></span></span>
    <strong><?=$name?></strong><small><?=$key==='gallery'?'A wider image area, with a narrower column for your words.':'Two equal columns: one for the image, one for your words.'?></small></label><?php endforeach?></div><p class="ms-layout-note">Percentages show the space on each side, excluding the gap. Images always keep their original proportions.</p></fieldset></div></details>
    <details class="ms-fields ms-design-accordion"><?=microsite_accordion_summary('Fonts & colors','Type and palette.','type','<b style="font-family:'.h(microsite_font_css($s['heading_font'])).'">Aa</b><span><i style="background:'.h($tokens['--gallery-background']).'"></i><i style="background:'.h($tokens['--gallery-text']).'"></i><i style="background:'.h($tokens['--gallery-accent']).'"></i></span>')?><div class="ms-accordion-body"><div class="ms-design-options"><label><?=microsite_design_label('Heading font','The typeface for page titles, section headings and your artist name. The sample below and the live header preview update as you choose.')?><select name="heading_font"><?php foreach(microsite_font_choices()as$key=>$name):?><option value="<?=$key?>"<?=$s['heading_font']===$key?' selected':''?>><?=$name?></option><?php endforeach?></select><span class="ms-font-sample ms-font-heading" data-font-sample="heading_font" style="font-family:<?=h(microsite_font_css($s['heading_font']))?>">The art of seeing</span></label><label><?=microsite_design_label('Artist name font','The typeface for your name at the top of every page. Same as headings keeps the two matched. Jost is a clean, geometric face in the Futura style.')?><select name="name_font"><option value="heading"<?=($s['name_font']??'heading')==='heading'?' selected':''?>>Same as headings</option><?php foreach(microsite_font_choices()as$font=>$label):?><option value="<?=h($font)?>"<?=($s['name_font']??'heading')===$font?' selected':''?>><?=h($label)?></option><?php endforeach?></select></label><label><?=microsite_design_label('Body font','The typeface for paragraphs, artwork details and buttons throughout your website. Choose the menu font separately under Your header.')?><select name="body_font"><?php foreach(microsite_font_choices()as$font=>$label):?><option value="<?=h($font)?>"<?=$s['body_font']===$font?' selected':''?>><?=h($label)?></option><?php endforeach?></select><span class="ms-font-sample ms-font-body" data-font-sample="body_font" style="font-family:<?=h(microsite_font_css($s['body_font']))?>">A place for your work and the stories behind it.</span></label><label><?=microsite_design_label('Heading size','Changes page titles and section headings. Your artist name or logo is controlled separately by Header size.')?><select name="heading_size" data-size-sample="heading_font"><option value="small"<?=$s['heading_size']==='small'?' selected':''?>>Small</option><option value="medium"<?=$s['heading_size']==='medium'?' selected':''?>>Medium</option><option value="large"<?=$s['heading_size']==='large'?' selected':''?>>Large</option></select></label><label><?=microsite_design_label('Body text size','Changes paragraph and artwork-detail text. Text becomes smaller on phones while staying readable. Menu size follows this baseline, with optional larger steps under Menu text size.')?><select name="body_size" data-size-sample="body_font"><option value="small"<?=$s['body_size']==='small'?' selected':''?>>Small</option><option value="medium"<?=$s['body_size']==='medium'?' selected':''?>>Medium</option><option value="large"<?=$s['body_size']==='large'?' selected':''?>>Large</option></select></label><label><?=microsite_design_label('Color palette','Choose a background palette for every page, including Black. Accent and link colors are separate choices.')?><select name="palette" data-palettes="<?=h(json_encode(microsite_palette_choices(),JSON_THROW_ON_ERROR))?>"><?php foreach(microsite_palette_choices()as$key=>$choice):?><option value="<?=$key?>"<?=$s['palette']===$key?' selected':''?>><?=h($choice['label'])?></option><?php endforeach?></select><span class="ms-palette-sample" data-palette-sample style="background:<?=h($tokens['--gallery-background'])?>;color:<?=h($tokens['--gallery-text'])?>"><?=h(microsite_palette_choices()[$s['palette']]['label'])?></span></label><div class="ms-colour-field"><label for="ms-accent"><?=microsite_design_label('Accent color','Used for filled buttons and button borders. Enter an exact hex color, such as #8A4B32, or use the color picker.')?></label><div class="ms-colour-inputs"><input type="color" aria-label="Accent color picker" data-colour-picker="accent" value="<?=h($tokens['--gallery-accent'])?>"><input id="ms-accent" type="text" name="accent" value="<?=h($tokens['--gallery-accent'])?>" pattern="#?([a-fA-F0-9]{3}|[a-fA-F0-9]{6})" maxlength="7" spellcheck="false" autocomplete="off" required aria-describedby="ms-accent-hint"></div><small id="ms-accent-hint">Enter a hex color or use the picker.</small></div><div class="ms-colour-field"><label for="ms-link_tone"><?=microsite_design_label('Link color','Used for website links, including the menu. Enter a hex color or use the picker. The sample below tells you whether it is easy to read on your chosen background.')?></label><div class="ms-colour-inputs"><input type="color" aria-label="Link color picker" data-colour-picker="link_tone" value="<?=h($tokens['--gallery-link'])?>"><input id="ms-link_tone" type="text" name="link_tone" value="<?=h($tokens['--gallery-link'])?>" pattern="#?([a-fA-F0-9]{3}|[a-fA-F0-9]{6})" maxlength="7" spellcheck="false" autocomplete="off" required aria-describedby="ms-link_tone-hint"></div><small id="ms-link_tone-hint">Enter a hex color or use the picker.</small><span class="ms-link-sample" data-link-sample style="color:<?=h($tokens['--gallery-link'])?>;background:<?=h($tokens['--gallery-background'])?>">Example link →</span><small data-link-contrast aria-live="polite"></small></div></div></div></details>
    <?php microsite_render_width_choices($s); ?><details class="ms-fields ms-design-accordion"><?=microsite_accordion_summary('Layout & navigation','Spacing, columns and buttons.','nav')?><div class="ms-accordion-body"><p>The artist name and menu stay together in a consistent header.</p><div class="ms-design-options"><?=microsite_switch('show_page_headings','Show page headlines','A headline is the large title at the top of a page, such as Work or About. Turn this off to hide it on every page of your website.','One switch for Work, About, Exhibitions, Press, Contact and individual artwork pages. When off, content starts directly beneath the header divider.',($s['show_page_headings']??true)!==false,'data-page-headings-switch','data-page-headings-state')?><?=microsite_switch('show_work_filters','Show type filters on the Work page','The small row of links above your work, such as Show all, Paintings and Sculptures. Visitors use it to see one type of work at a time. Turn this off to hide it. This applies to your whole website.','Lets visitors see one type of work at a time. When off, the Work page shows everything together.',($s['show_work_filters']??true)!==false)?><?=microsite_switch('show_also_available','Show "Also available" under each artwork','A short row of up to three of your other available works, under each artwork. Turn this off to keep each artwork page to the one work. This applies to your whole website.','Shows up to three other available works under each artwork. When off, the page shows only that work.',($s['show_also_available']??true)!==false)?><label><?=microsite_design_label('Spacing','Controls the space between sections and artwork cards. Roomy gives them more breathing room; Compact brings them closer together. Choose website width separately.')?><select name="spacing"><?php foreach(['roomy'=>'Roomy','normal'=>'Balanced','tight'=>'Compact']as$key=>$name):?><option value="<?=$key?>"<?=$s['spacing']===$key?' selected':''?>><?=$name?></option><?php endforeach?></select></label><label><?=microsite_design_label('Works across on desktop','Choose 1, 2, 3 or 4 artwork columns on desktop. One shows each work alone, large and centered. Phones adapt automatically. The whole artwork remains visible without cropping.')?><select name="columns"><?php foreach(['1','2','3','4']as$n):?><option<?=$s['columns']===$n?' selected':''?>><?=$n?></option><?php endforeach?></select><small>Phones adapt automatically. Artwork images are never cropped.</small></label><fieldset class="ms-button-options" style="<?=h(microsite_design_style($s))?>"><legend><?=microsite_design_label('Button style','Choose one of eight shapes and treatments for contact and artwork-inquiry buttons. The examples use your accent color and body font.')?></legend><p>Choose the look of your message and artwork inquiry buttons.</p><div class="ms-button-grid"><?php foreach(microsite_button_choices()as$key=>$name):?><label class="ms-button-choice"><input type="radio" name="button_style" value="<?=$key?>"<?=$s['button_style']===$key?' checked':''?>><span class="ms-button-demo ms-button-<?=$key?>" aria-hidden="true">Send message</span><strong><?=$name?></strong></label><?php endforeach?></div></fieldset></div></div></details><?php microsite_render_footer_choices($site,$user);microsite_render_design_actions($site,'bottom');?></form></div><?php
}

function microsite_render_address(array $user,array $site):void {
    $url=microsite_site_url($site);
    ?><div class="ms-address-page">
    <section class="ms-fields ms-address-card"><div class="ms-card-head"><h2>Your website address</h2><p>Your website lives where Museum.Studio is installed, so this is the address visitors type to find it.</p></div>
    <div class="ms-address-link"><p><strong><?=h($url)?></strong><small>Paste it into a text or email and it opens as a link.</small></p><button type="button" class="set-btn" data-copy-text="<?=h($url)?>">Copy link</button></div></section></div><?php
}

/** A picture as its owner sees it in the editor. The public lookup needs a public page, which the editor is not, so an uploaded photo is shown through the private draft address. */
function microsite_admin_media(?array $media,array $site,int $studioId):?array {
    if(!$media)return null;
    if(($media['kind']??'')==='upload'){
        try{$id=microsite_image_reference($studioId,$media['id']??null);}catch(InvalidArgumentException){return null;}
        return ['url'=>microsite_image_url($site,$id,true),'alt'=>''];
    }
    return microsite_public_media($media,$studioId);
}

/** The Sharing image and the Site icon: a frame shaped like the real thing. Drop or upload a photo, or pick one of the works. */
function microsite_image_picker(string $key,string $label,?array $media,array $works,int $studioId,array $site):void {
    $isImage=$key==='social_image';
    $help=$isImage?'The picture shown when your link is shared in a message, email or on social media. A wide picture works best, about twice as wide as it is tall, such as 1200 by 630 pixels. Each service trims other shapes a little, so keep what matters in the middle. Use a PNG, JPG or WebP up to 2 MB.':'The small picture shown in the browser tab beside your site name, and sometimes in search results. Use a square picture, at least 512 by 512 pixels, with something simple that still reads when it is tiny. Crop your photo to a square first. Use a PNG, JPG or WebP up to 2 MB. You do not need an .ico file.';
    $line=$isImage?'The picture people see when your link is shared in a message, email or on social media.':'The tiny picture in the browser tab.';
    $spec=$isImage?'Best: a wide picture, about 1200 × 630 pixels. PNG, JPG or WebP, up to 2 MB.':'Best: square, at least 512 × 512 pixels. PNG, JPG or WebP, up to 2 MB. No .ico file needed.';
    $kind=(string)($media['kind']??'');$value=$kind==='upload'?'upload:'.(string)$media['id']:($kind==='artwork'?'artwork:'.(int)$media['id']:'');
    $shown=microsite_admin_media($media,$site,$studioId);$src=(string)($shown['url']??'');
    $chosen=$kind==='artwork'&&array_filter($works,static fn($w)=>$value==='artwork:'.(int)$w['id']);
    ?><div class="ms-picker" data-picker="<?=h($key)?>" data-upload="<?=h(url('microsite-image-upload'))?>" data-csrf="<?=h(csrf_token())?>" data-shape="<?=$isImage?'wide':'square'?>"><span class="ms-picker-title"><?=h($label)?> <?=field_help($help,'About '.strtolower($label))?></span><small><?=h($line)?></small>
    <div class="ms-drop ms-drop--<?=$isImage?'wide':'square'?><?=$src!==''?' is-filled':''?>" data-picker-drop><img data-picker-img src="<?=h($src)?>" alt=""<?=$src===''?' hidden':''?>><div class="ms-drop-empty" data-picker-empty<?=$src!==''?' hidden':''?>><strong>Drop a photo here</strong><span>or</span><button type="button" class="set-btn" data-picker-upload>Upload a photo</button></div></div>
    <div class="ms-picker-actions"><button type="button" class="set-btn" data-picker-change<?=$src===''?' hidden':''?>>Change photo</button><button type="button" class="ms-picker-remove" data-picker-remove<?=$src===''?' hidden':''?>>Remove</button><input type="file" accept="image/png,image/jpeg,image/webp" hidden data-picker-file></div>
    <small class="ms-picker-spec"><?=h($spec)?></small><small class="ms-picker-status" data-picker-status role="status" aria-live="polite"></small>
    <details class="ms-picker-works"<?=$chosen?' open':''?>><summary>Or choose one of your works</summary><select data-picker-works aria-label="<?=h($label)?>, choose one of your works"><option value="">None selected</option><?php foreach($works as$w):?><option value="artwork:<?=(int)$w['id']?>" data-image="<?=h(public_versioned_image_url((string)$w['primary_image'],$w['updated_at']??''))?>"<?=$value==='artwork:'.(int)$w['id']?' selected':''?>><?=h($w['title'])?></option><?php endforeach?></select></details>
    <input type="hidden" name="<?=h($key)?>" value="<?=h($value)?>" data-picker-value></div><?php
}

function microsite_render_sharing(array $user,array $site,array $works):void {
    $settings=$site['draft']['settings'];$artist=(string)studio_setting((int)$user['studio_id'],'public_artist_name',$user['display_name']);
    $image=microsite_admin_media($settings['social_image'],$site,(int)$user['studio_id']);
    microsite_form_start($site,'sharing','sharing');?><div class="ms-fields ms-sharing-layout"><div><h2>Your title and description</h2><p>What people read when they find your website.</p><label>Site title <?=field_help('The name shown in the browser tab, in search results and on a shared link. If you leave it empty, your artist name is used.','About your site title')?><input name="search_title" maxlength="80" data-share-title-input value="<?=h($settings['search_title'])?>" placeholder="<?=h($artist)?>"></label><label>Description <?=field_help('One or two sentences about you and your work. It appears under your site title in search results and on a shared link. Up to 200 characters.','About your description')?><textarea name="search_description" maxlength="200" rows="4" data-share-description-input><?=h($settings['search_description'])?></textarea></label><h2 class="ms-sharing-second">Your pictures</h2><p>Shown when your link is shared, and in the browser tab.</p><div class="ms-pictures"><?php foreach(['social_image'=>'Sharing image','favicon'=>'Site icon']as$k=>$label)microsite_image_picker($k,$label,$settings[$k],$works,(int)$user['studio_id'],$site);?></div></div>
    <aside class="ms-share-preview" aria-label="Previews"><?php $icon=microsite_admin_media($settings['favicon'],$site,(int)$user['studio_id']);$iconSrc=(string)($icon['url']??'');$title=trim((string)$settings['search_title'])?:$artist;$desc=trim((string)$settings['search_description']);$address=microsite_install_host();?>
    <p class="ms-prev-lead">What people see when your link is shared. Paste your website address into a text, email or social post and it turns into a card. These cards update as you make changes.</p>
    <div class="ms-prev-pair">
    <section class="ms-prev"><p class="eyebrow">YOUR WEBSITE</p><p class="ms-prev-cap">When someone shares your website address.</p><div class="ms-share-card"><div class="ms-share-media"><img data-share-image src="<?=h($image['url']??'')?>" alt=""<?=$image?'':' hidden'?>></div><div><small><?=h($address)?></small><h2 data-share-title data-default="<?=h($artist)?>"><?=h($title)?></h2><p data-share-description<?=$desc===''?' class="is-empty"':''?>><?=h($desc!==''?$desc:'Add a short description of your website.')?></p></div></div></section>
    <?php $newest=null;foreach($works as$w)if(!empty($w['primary_image'])){$newest=$w;break;}?>
    <section class="ms-prev"><p class="eyebrow">ONE PAINTING</p><p class="ms-prev-cap">When someone presses Share under a painting on your website.</p><?php if($newest):?><div class="ms-share-card"><div class="ms-share-media"><img src="<?=h(public_versioned_image_url((string)$newest['primary_image'],$newest['updated_at']??''))?>" alt=""></div><div><small><?=h($address)?></small><h2><?=h((string)$newest['title'].' by '.$artist)?></h2></div></div><p class="ms-prev-hint">Every painting shows its own picture. This one is your newest work.</p><?php else:?><p class="ms-prev-hint">Add a work and its link card will show here.</p><?php endif?></section>
    </div>
    <section class="ms-prev"><p class="eyebrow">ON GOOGLE</p><p class="ms-prev-cap">When your website shows up in a Google search. Google can take a few weeks to list a new site.</p><div class="ms-prev-card ms-prev-search"><div class="ms-prev-site"><span class="ms-icon-slot"><img data-share-icon src="<?=h($iconSrc)?>" alt=""<?=$iconSrc===''?' hidden':''?>></span><span><?=h($address)?></span></div><h3 data-share-title data-default="<?=h($artist)?>"><?=h($title)?></h3><p data-share-description<?=$desc===''?' class="is-empty"':''?>><?=h($desc!==''?$desc:'Add a short description of your website.')?></p></div></section>
    <section class="ms-prev"><p class="eyebrow">BROWSER TAB</p><p class="ms-prev-cap">The tab at the top of the browser while someone has your website open.</p><div class="ms-prev-tab"><span class="ms-icon-slot"><img data-share-icon src="<?=h($iconSrc)?>" alt=""<?=$iconSrc===''?' hidden':''?>></span><span class="ms-prev-tab-title" data-share-title data-default="<?=h($artist)?>"><?=h($title)?></span></div></section>
    <p class="ms-note">A guide to your shared link. Each service may display it a little differently.</p></aside><?php $pending=$site['published']!==$site['draft'];?><div class="ms-design-actions ms-design-actions-bottom ms-sharing-actions"><div class="ms-publication-state"><strong role="status"><?=$pending?'Changes saved privately':'No unpublished changes'?></strong><small><?=$pending?'Your live website has not changed. Publish when you are ready.':'Your saved settings match the published version.'?></small></div><div class="ms-actions"><button class="set-btn" type="submit" name="sharing_intent" value="draft">Save as draft</button><button class="button button--primary" type="submit" name="sharing_intent" value="publish">Publish changes</button></div></div></div></form><?php
}
