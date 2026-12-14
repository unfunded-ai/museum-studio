<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__.'/secondary_currency.php';
require_once __DIR__.'/selling_settings.php';

function approved_setting_sections(): array
{
    return ['profile'=>'You','studio'=>'Studio','appearance'=>'Appearance','selling'=>'Selling','shipping'=>'Shipping','account'=>'Account'];
}

/** Regional and Sales tax became Selling on 13 October 2026. Old links still land there. */
function approved_setting_section(string $section): string
{
    return in_array($section,['regional','tax'],true)?'selling':$section;
}

function handle_approved_settings(array $user): void
{
    if($_SERVER['REQUEST_METHOD']!=='POST')return;verify_csrf();$section=approved_setting_section((string)($_POST['section']??'profile'));if(!isset(approved_setting_sections()[$section]))$section='profile';$studioId=(int)$user['studio_id'];$now=gmdate('Y-m-d H:i:s');$pdo=db();$profileCleanupQueued=false;$newProfilePath='';
    try{if($section!=='account')$pdo->beginTransaction();if(function_exists('optimistic_claim_settings'))optimistic_claim_settings($pdo,$studioId,optimistic_expected_version($_POST,'settings_revision'));
        if($section==='profile'){
            $display=trim((string)($_POST['public_artist_name']??''));if($display==='')throw new InvalidArgumentException('Enter your name.');$membershipCount=$pdo->prepare("SELECT COUNT(*) FROM studio_memberships WHERE user_id=? AND status='active'");$membershipCount->execute([$user['id']]);if((int)$membershipCount->fetchColumn()<=1)$pdo->prepare('UPDATE users SET display_name=:display_name,updated_at=:updated_at WHERE id=:id')->execute(['display_name'=>$display,'updated_at'=>$now,'id'=>$user['id']]);save_studio_setting($pdo,$studioId,'profile_display_name',$display);
            if(array_key_exists('address_line1',$_POST)){
                // The business address now lives here. Keep the collecting state and
                // the declared rate exactly where they are, they belong to Sales tax.
                // The address country is the one chosen under Regional.
                $regionalCountry=strtoupper(trim((string)($user['country_code']??'')));
                if(preg_match('/^[A-Z]{2}$/',$regionalCountry)===1){$_POST['country_code']=$regionalCountry;if($regionalCountry!=='US')$_POST['state_code']='';}
                $_SESSION['studio_tax_form_draft']=studio_tax_normalize_address_input($_POST);
                $addressPost=$_POST;unset($addressPost['declared_tax_rate']);
                $registered=studio_tax_registered_state($pdo,$studioId);
                if($registered!==null){$addressPost['declared_tax_state']=$registered;$addressPost['home_state_registered']='1';}
                studio_tax_save_settings($pdo,$user,$addressPost,new DateTimeImmutable($now,new DateTimeZone('UTC')));
                unset($_SESSION['studio_tax_form_draft']);
            }
            foreach(['public_artist_name','profile_phone','profile_born','profile_city','profile_country','profile_website','profile_instagram','profile_other_shop','profile_represented_by','artist_statement'] as $key)save_studio_setting($pdo,$studioId,$key,trim((string)($_POST[$key]??'')));
            $currentProfilePhotoPath=trim((string)studio_setting($studioId,'profile_photo_path',''));
            if(isset($_POST['remove_profile_photo'])){
                save_studio_setting($pdo,$studioId,'profile_photo_path','');
                if($currentProfilePhotoPath!==''){queue_media_cleanup($pdo,$studioId,$currentProfilePhotoPath,'profile-photo-replaced');$profileCleanupQueued=true;}
            }elseif((int)($_FILES['profile_photo']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
                $profilePhoto=normalize_upload($_FILES['profile_photo']??[]);
                $storedProfilePhoto=store_profile_photo($studioId,$profilePhoto);
                $newProfilePath=(string)$storedProfilePhoto['path'];save_studio_setting($pdo,$studioId,'profile_photo_path',$newProfilePath);
                if($currentProfilePhotoPath!==''&&$currentProfilePhotoPath!==$newProfilePath){queue_media_cleanup($pdo,$studioId,$currentProfilePhotoPath,'profile-photo-replaced');$profileCleanupQueued=true;}
            }
        }elseif($section==='studio'){
            $name=trim((string)($_POST['studio_name']??''));if($name==='')throw new InvalidArgumentException('Enter the studio name.');$pdo->prepare('UPDATE studios SET name=:name,updated_at=:updated_at WHERE id=:id')->execute(['name'=>$name,'updated_at'=>$now,'id'=>$studioId]);
            foreach(['studio_address','studio_city','studio_region','studio_postal','studio_email','studio_phone','ships_within','measurement_unit'] as $key)save_studio_setting($pdo,$studioId,$key,trim((string)($_POST[$key]??'')));
            // Time zone moved here from the former Regional tab. Dates now sit next to Numbers under Selling; a date style posted here is still accepted.
            if(array_key_exists('time_zone',$_POST))save_studio_setting($pdo,$studioId,'time_zone',studio_validate_timezone((string)$_POST['time_zone']));
            if(in_array($_POST['date_format']??null,studio_date_styles(),true))save_studio_setting($pdo,$studioId,'date_format',(string)$_POST['date_format']);
            save_studio_setting($pdo,$studioId,'certificate_enabled',isset($_POST['certificate_enabled']));
            {$includeShipping=isset($_POST['shipping_included']);save_studio_setting($pdo,$studioId,'shipping_included',$includeShipping);$currentShippingMode=(string)studio_setting($studioId,'shipping_mode','Ask me for a quote');if($includeShipping)save_studio_setting($pdo,$studioId,'shipping_mode','Included in the price');elseif($currentShippingMode==='Included in the price')save_studio_setting($pdo,$studioId,'shipping_mode','Ask me for a quote');}
        }elseif($section==='appearance'){
            foreach(['price','status','year','medium','dimensions'] as $field){save_studio_setting($pdo,$studioId,'show_gallery_'.$field,isset($_POST['show_gallery_'.$field]));save_studio_setting($pdo,$studioId,'show_page_'.$field,isset($_POST['show_page_'.$field]));}
        }elseif($section==='selling'){
            handle_selling_settings($pdo,$user,$_POST,$now);
        }elseif($section==='shipping'){
            $shippingMode=in_array($_POST['shipping_mode']??'', ['Included in the price','Worked out per order','Ask me for a quote'],true)?(string)$_POST['shipping_mode']:'Ask me for a quote';save_studio_setting($pdo,$studioId,'shipping_mode',$shippingMode);save_studio_setting($pdo,$studioId,'shipping_included',$shippingMode==='Included in the price');save_studio_setting($pdo,$studioId,'ships_from',trim((string)($_POST['shipping_origin']??'')));foreach(['shipping_origin','shipping_destinations','shipping_carriers','freight_threshold','default_packaging','packed_size_add','packed_weight_add','customs_description','tariff_code'] as $key)save_studio_setting($pdo,$studioId,$key,trim((string)($_POST[$key]??'')));
            foreach(['full_insurance','signature_required'] as $key)save_studio_setting($pdo,$studioId,$key,isset($_POST[$key]));
        }elseif($section==='account'){
            $newEmail=strtolower(trim((string)($_POST['new_account_email']??'')));$password=(string)($_POST['current_password']??'');
            foreach(['email_new_sale','email_inquiry'] as $key)save_studio_setting($pdo,$studioId,$key,isset($_POST[$key]));
            // The sign-in email change comes last, so a refused change drops none of the fields above.
            if($newEmail!==''&&$newEmail!==strtolower((string)$user['email'])){
                try{
                    request_account_email_change($pdo,$user,$newEmail,$password);
                }catch(Throwable $emailStep){
                    // What was saved above stays saved, is audited as any save, and is still said beside the refusal.
                    audit_event('settings.updated',(int)$user['id'],$studioId,['section'=>$section]);
                    if(isset($GLOBALS['settings_saved_message']))flash('success',(string)$GLOBALS['settings_saved_message']);
                    throw $emailStep;
                }
            }
        }
        if($pdo->inTransaction())$pdo->commit();if($profileCleanupQueued)run_media_cleanup_jobs($pdo,5);
        audit_event('settings.updated',(int)$user['id'],$studioId,['section'=>$section]);
        // A changed address paused checkout: one email, sent once the save is kept
        // and the tax check has run, so it names the real next step (issue #736).
        if(in_array($section,['profile','selling'],true))checkout_pause_send_email($pdo,$studioId);
        flash('success',(string)($GLOBALS['settings_saved_message']??approved_setting_sections()[$section].' settings saved.'));
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();if($newProfilePath!==''){try{queue_media_cleanup($pdo,$studioId,$newProfilePath,'profile-save-rolled-back');run_media_cleanup_jobs($pdo,1);}catch(Throwable $cleanupError){error_log('Profile cleanup queue error: '.get_class($cleanupError));}}if(!$e instanceof InvalidArgumentException&&!$e instanceof OptimisticLockException)error_log('Settings update error: '.get_class($e));flash('error',$e instanceof OptimisticLockException||$e instanceof InvalidArgumentException?$e->getMessage():'Those settings could not be saved.');}
    $return=(string)($_POST['return']??'dashboard');$allowed=['dashboard','artworks','artwork','artwork-new','contacts','private-prices','sales','getting-paid','lookbooks','storefront','support'];
    redirect(url(in_array($return,$allowed,true)?$return:'dashboard',['settings'=>1,'section'=>$section]));
}

function setting_selected(mixed $current,string $value): string{return (string)$current===$value?' selected':'';}

function render_website_appearance_summary(array $site,array $user):void
{
    $s=$site['draft']['settings'];$tokens=microsite_design_tokens($s);
    $published=is_array($site['published'])&&$site['published']['settings']===$s;
    $name=trim((string)studio_setting((int)$user['studio_id'],'public_artist_name',$user['display_name']));
    $fonts=microsite_font_stylesheet([$s['heading_font'],$s['body_font']]);
    ?><link rel="stylesheet" href="<?=h(asset_url('assets/microsite-public.css'))?>"><link rel="stylesheet" href="<?=h(asset_url('assets/microsite-appearance.css'))?>"><?php if($fonts!==''):?><link rel="stylesheet" href="<?=h($fonts)?>"><?php endif?>
    <section class="set-card ms-shared-design" aria-label="Your website style">
      <div class="set-card-head"><div><div class="set-lead">Your website style <?=field_help('Site Design is the single place for your website fonts, colors and buttons. Artwork previews use your saved draft; visitors see your published choices.','About your website style')?></div><div class="set-sub"><?=$published?'Published design':'Saved design draft'?></div></div><a class="set-btn" href="<?=h(url('microsite',['screen'=>'design']))?>">Edit Site Design</a></div>
      <p class="set-note">Shared by your website, Work page and individual artwork pages, including Preview in Your Works.</p>
      <div class="artist ms-appearance-sample artist-button-<?=h($s['button_style'])?>" style="<?=h(microsite_design_style($s))?>" aria-label="Saved Site Design sample">
        <h2><?=h($name)?></h2><p>Inquiries about the work are welcome.</p><div class="store"><span class="store-acquire">Inquire about this work</span></div>
      </div>
      <dl class="ms-design-facts"><div><dt>Heading font</dt><dd><?=h($s['heading_font'])?></dd></div><div><dt>Body font</dt><dd><?=h($s['body_font'])?></dd></div><div><dt>Button style</dt><dd><?=h(microsite_button_choices()[$s['button_style']])?></dd></div><div><dt>Background</dt><dd><?=h(microsite_palette_choices()[$s['palette']]['label'])?></dd></div><div><dt>Accent color</dt><dd><i style="background:<?=h($tokens['--gallery-accent'])?>"></i><?=h(strtoupper($tokens['--gallery-accent']))?></dd></div><div><dt>Link color</dt><dd><i style="background:<?=h($tokens['--gallery-link'])?>"></i><?=h(strtoupper($tokens['--gallery-link']))?></dd></div></dl>
      <?php if(!$published):?><p class="set-note">These saved choices appear in your artwork previews. Publish them in Site Design when you want visitors to see them.</p><?php endif?>
    </section><?php
}

function setting_toggle(string $name,bool $on,string $label,string $note='',bool $locked=false,string $help=''): string
{
    ob_start();?><label class="set-toggle<?=$locked?' is-locked':''?>"><input type="checkbox" name="<?=h($name)?>"<?=$on?' checked':''?><?=$locked?' disabled':''?>><span class="set-toggle-track"><span></span></span><span class="set-toggle-text"><span><?=h($label)?><?php if($help!==''):?> <?=field_help($help,'What does this setting do?')?><?php endif?></span><?php if($note!==''):?><small><?=h($note)?></small><?php endif?></span></label><?php return (string)ob_get_clean();
}

/** The number the next work will get, for display only. Two plain reads, no writes, no locks. */
function settings_next_inventory_number(int $studioId): int
{
    $seq=db()->prepare('SELECT `last_value` FROM inventory_sequences WHERE studio_id=:studio_id');
    $seq->execute(['studio_id'=>$studioId]);
    $counter=(int)$seq->fetchColumn();
    $used=db()->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING(inventory_id, 4) AS UNSIGNED)), 0) FROM artworks WHERE studio_id=:studio_id AND inventory_id REGEXP '^SO-[0-9]{1,15}$'");
    $used->execute(['studio_id'=>$studioId]);
    return max($counter,(int)$used->fetchColumn())+1;
}

function render_settings_drawer(array $user,string $section): void
{
    $sections=approved_setting_sections();$section=approved_setting_section($section);if(!isset($sections[$section]))$section='profile';
    $id=(int)$user['studio_id'];$v=static fn(string $key,mixed $default=''):mixed=>studio_setting($id,$key,$default);
    $return=drawer_return_current();$closeHref=drawer_current_url();
    $nextInventory=settings_next_inventory_number($id);
    ?>
    <a class="drawer-veil" href="<?=h($closeHref)?>" aria-label="Close settings" data-drawer-close tabindex="-1"></a>
    <aside class="drawer-panel" role="dialog" aria-modal="true" aria-labelledby="settings-drawer-title" data-drawer="settings">
      <header class="drawer-head">
        <div class="drawer-head-left">
          <div class="drawer-head-title"><?=icon('settings')?><div><h1 id="settings-drawer-title">Settings</h1></div></div>
        </div>
        <a class="drawer-close-round" href="<?=h($closeHref)?>" aria-label="Close settings" data-drawer-close><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg></a>
      </header>
      <nav class="drawer-tabs"><?php foreach($sections as $key=>$label):?><a class="<?=$key===$section?'is-active':''?>" href="<?=h(drawer_current_url(['settings'=>1,'section'=>$key]))?>"><?=h($label)?></a><?php endforeach?></nav>
      <div class="drawer-body">
      <form class="settings-approved module-form" method="post" enctype="multipart/form-data" action="<?=h(url('settings',['section'=>$section]))?>"><?=csrf_field()?><input type="hidden" name="settings_revision" value="<?=(int)$v('__settings_revision',1)?>"><input type="hidden" name="section" value="<?=h($section)?>"><input type="hidden" name="return" value="<?=h($return)?>">

<?php if($section==='profile'): $profilePhotoPath=trim((string)$v('profile_photo_path',''));$profileArtistName=(string)$v('public_artist_name',$user['display_name']); ?>
      <div class="set-stack">
        <?=checkout_pause_profile_notice(db(),$id,drawer_current_url(['settings'=>1,'section'=>'selling']))?>
        <div class="set-card">
          <div class="set-person">
            <div class="set-avatar"><?php if($profilePhotoPath!==''): ?><img src="<?=h(function_exists('media_profile_url')?media_profile_url($id,$profilePhotoPath):'/'.ltrim($profilePhotoPath,'/'))?>" alt="<?=h($profileArtistName)?>"><?php endif ?></div>
            <div>
              <div class="set-person-name"><?=h($profileArtistName)?></div>
              <div class="set-sub"><?=h(trim(($v('profile_city','')?:'').(($v('profile_city','')&&$v('profile_country',''))?', ':'').($v('profile_country','')?:''))?:'Add your city below')?></div>
              <div>
                <label class="set-btn set-btn--small set-photo-action"><?=$profilePhotoPath!==''?'Change photo':'Add photo'?><input class="set-photo-input" data-profile-photo-input type="file" name="profile_photo" accept="image/jpeg,image/png,image/webp"></label>
                <?php if($profilePhotoPath!==''): ?><button class="set-btn set-btn--small set-btn--danger set-photo-remove" type="submit" name="remove_profile_photo" value="1" data-destructive="remove" data-delete-label="your profile photo">Remove photo</button><?php endif ?>
              </div>
              <div class="set-sub set-gap-sm">Your optional artist portrait. It is not shown publicly unless you choose to add it to a Website page.</div>
              <small class="set-sub">Choose a JPG, PNG or WebP, then Save changes.</small>
            </div>
          </div>
          <div class="set-grid2">
            <label class="set-span2">Name you exhibit under <?=field_help('The public name printed on certificates, invoices and your gallery. It can be your legal name, an artist name or a studio name.','Where is this name used?')?><input name="public_artist_name" value="<?=h($v('public_artist_name',$user['display_name']))?>"></label>
            <label class="set-span2">Email<input value="<?=h($user['email'])?>" readonly><small>Change this under Account.</small></label>
            <label>Phone<input name="profile_phone" value="<?=h($v('profile_phone'))?>" data-phone placeholder="Phone number"></label>
            <label>Born <?=field_help('Usually the year you were born. Leave it empty if you do not want it used in biography material.','How is this used?')?><input name="profile_born" value="<?=h($v('profile_born'))?>" placeholder="Year"></label>
            <label>City<input name="profile_city" value="<?=h($v('profile_city'))?>"></label>
            <label>Country<input name="profile_country" value="<?=h($v('profile_country'))?>"></label>
          </div>
        </div>

        <div class="set-card">
          <div class="set-h16">Artist statement</div>
          <div class="set-sub set-gap"><?=h(t('settings.you.artist_statement_note','For your own reference. It is not published.'))?></div>
          <label class="set-bare"><textarea name="artist_statement" rows="5"><?=h($v('artist_statement'))?></textarea></label>
        </div>

        <div class="set-card">
          <div class="set-h16 set-gap">Where else you are</div>
          <div class="set-rows">
            <?php foreach([['profile_website','Website','yourstudio.com','Your main public website. This is profile information shown with your details.'],['profile_instagram','Instagram','@yourname','Your public Instagram name or profile address.'],['profile_other_shop','Other shop','Any other site you sell on','A marketplace or shop where collectors can also buy your work. This stays private until a public profile feature is connected.'],['profile_represented_by','Represented by','Gallery, if you have one','The gallery or dealer that represents you. Leave it empty if you are independent or representation is not current.']] as [$k,$lbl,$ph,$help]): ?>
            <div class="set-row"><span class="set-row-label"><?=h($lbl)?> <?=field_help($help,'What belongs here?')?></span><input name="<?=h($k)?>" value="<?=h($v($k))?>" placeholder="<?=h($ph)?>"></div>
            <?php endforeach ?>
          </div>
        </div>
      </div>

<?php elseif($section==='studio'): ?>
      <div class="set-stack">
        <div class="set-card">
          <div class="set-h16">Your studio</div>
          <div class="set-sub set-gap">This appears on certificates, invoices and your storefront.</div>
          <div class="set-grid2">
            <label class="set-span2">Studio name<input name="studio_name" value="<?=h($user['studio_name'])?>"></label>
            <label class="set-span2">Studio address <?=field_help('The return address on shipping paperwork. Invoices and receipts print your business address from Settings, Selling once it is filled in. Certificates print your city and website, never this address. It is not shown in your public artwork grid.','Where does this address appear?')?><input name="studio_address" value="<?=h($v('studio_address'))?>" placeholder="Return address for shipping"></label>
            <label>Reference numbers start with <?=field_help('The fixed letters at the start of every inventory ID. It is locked because changing it would break references on existing paperwork and records.','Why is this locked?')?><input name="inventory_prefix" value="SO" readonly><small>Existing numbers are never changed.</small></label>
            <label>Next number <?=field_help('The next automatic inventory number. Museum.Studio advances it when a new work is saved, and never reuses a number from a removed work.','Can I change this number?')?><input value="<?=h(str_pad((string)$nextInventory,6,'0',STR_PAD_LEFT))?>" readonly></label>
            <label>City<input name="studio_city" value="<?=h($v('studio_city'))?>"></label>
            <label>State or region<input name="studio_region" value="<?=h($v('studio_region'))?>"></label>
            <label><?=studio_format_country($id)==='US'?'ZIP code':'Postcode'?><input name="studio_postal" value="<?=h($v('studio_postal'))?>"></label>
            <label>Studio email<input name="studio_email" value="<?=h($v('studio_email',$user['email']))?>"></label>
            <label>Studio phone<input name="studio_phone" value="<?=h($v('studio_phone'))?>" data-phone placeholder="Phone number"></label>
          </div>
        </div>

        <div class="set-card">
          <div class="set-h16 set-gap">How things work by default</div>
          <div class="set-grid2">
            <label>Measurements <?=field_help('Only works you add from now on start in this unit. Works you already added keep the unit they were measured in, and their numbers are never converted. To change one, open the work and change Measured in on its Facts tab.','Does this change existing works?')?><select name="measurement_unit"><?php foreach(['in'=>'Inches','cm'=>'Centimeters'] as $k=>$lbl):?><option value="<?=h($k)?>"<?=setting_selected(studio_measurement_unit($id,(string)($user['country_code']??'')),$k)?>><?=h($lbl)?></option><?php endforeach?></select><small><?=h(t('settings.studio.measurements_note','New works start in this unit. Each work keeps the unit it was entered in.'))?></small></label>
            <label>Currency<select name="currency_display" disabled><option>Set under Selling</option></select></label>
            <label>Ships within <?=field_help('Your normal preparation time before the work leaves the studio, not the carrier\'s delivery time. Use a realistic promise such as 5 working days.','What time does this describe?')?><input name="ships_within" value="<?=h($v('ships_within'))?>" placeholder="For example, 5 working days"></label>
            <div class="set-readonly-field"><span class="set-sub">Ships from</span><p><?=h($v('ships_from',$v('shipping_origin','Not set')))?> <a class="text-link" href="<?=h(drawer_current_url(['settings'=>1,'section'=>'shipping']))?>">Edit in Shipping</a></p></div>
            <label>Time zone <?=field_help('Used for the dates and times shown in your Studio, such as when a message arrived or a sale was recorded.','What does the time zone change?')?><select name="time_zone"><?php foreach(timezone_identifiers_list() as $zone):?><option value="<?=h($zone)?>"<?=setting_selected($v('time_zone','UTC'),$zone)?>><?=h(str_replace('_',' ',$zone))?></option><?php endforeach?></select></label>
            <label><?=h(t('settings.studio.dates','Dates'))?><select name="date_display" disabled><option><?=h(t('settings.studio.set_under_selling','Set under Selling'))?></option></select></label>
          </div>
          <div class="set-checks">
            <?=setting_toggle('shipping_included',(bool)$v('shipping_included',false),'Include shipping in the price collectors see','',false,'When this is on, the public price is presented as including shipping. Make sure each artwork price can absorb its real packing, insurance and delivery cost.')?>
            <?=setting_toggle('certificate_enabled',(bool)$v('certificate_enabled',false),'Send a certificate of authenticity with every sale','Collectors are told this on your public artwork pages, so only switch it on if you really do.',false,'The certificate is generated from the artwork record. You still need to print and sign it, then include it with the work.')?>
          </div>
        </div>
      </div>

<?php elseif($section==='appearance'): ?>
      <?php $accent=(string)$v('accent_color','#7a8a76');$appearanceSite=function_exists('microsite_get')&&db() instanceof PDO&&($user['account_kind']??'artist')==='artist'?microsite_get(db(),$id):null; ?>
      <div class="set-stack">
        <?php if($appearanceSite)render_website_appearance_summary($appearanceSite,$user); ?>
        <div class="set-card">
          <div class="set-card-head"><div class="set-h">What shows under each work <?=field_help('Choose which artwork details visitors see. These switches apply to your Work page and individual artwork pages, They do not change fonts, colors or buttons.','About artwork details')?></div><span class="set-sub">Work / artwork page</span></div>
          <div class="set-showfields">
            <div class="set-showfields-head"><span></span><em>Gallery</em><em>Page</em></div>
            <?php foreach([['price','Price'],['status','Status'],['year','Year'],['medium','Medium'],['dimensions','Dimensions']] as $i=>[$k,$lbl]): ?>
            <div class="set-showfield">
              <span><?=h($lbl)?></span>
              <?=setting_toggle('show_gallery_'.$k,(bool)$v('show_gallery_'.$k,$i<3),'')?>
              <?=setting_toggle('show_page_'.$k,(bool)$v('show_page_'.$k,true),'')?>
            </div>
            <?php endforeach ?>
          </div>
        </div>

      </div>

<?php elseif($section==='selling'): ?>
      <?php render_selling_settings($user,db()); ?>

<?php elseif($section==='shipping'): ?>
      <?php $mode=(string)$v('shipping_mode','Ask me for a quote'); ?>
      <div class="set-stack">
        <div class="set-card">
        <div class="set-lead set-gap">How shipping is handled <?=field_help('Your default shipping message. You set prices and terms yourself. An artwork can use this default or have its own included/separate shipping choice on its Price tab.','How are these choices different?')?></div>
          <div class="set-segment">
            <?php foreach(['Included in the price','Worked out per order','Ask me for a quote'] as $o): $on=$mode===$o; ?>
            <label class="<?=$on?'is-on':''?>"><input type="radio" name="shipping_mode" value="<?=h($o)?>"<?=$on?' checked':''?>><?=h($o)?></label>
            <?php endforeach ?>
          </div>
          <div class="set-note set-gap set-measure">Choose your default message. On each artwork’s Price tab you can include shipping, add a separate charge and write your own terms. Museum.Studio does not calculate carrier prices or decide where you ship.</div>
        </div>

        <div class="set-card">
          <div class="set-h set-gap">Where it ships from, and to</div>
          <div class="set-grid2">
            <label>Ships from <?=field_help('The location collectors see and the starting point for shipping estimates. Use city, region and country.','How specific should this be?')?><input name="shipping_origin" value="<?=h(($v('shipping_origin')?:$v('ships_from')))?>" placeholder="City, region, country"></label>
            <label>Destinations you serve <?=field_help('Your default promise about where you are willing to ship. Selected countries is a reminder for you until the country picker is connected, so confirm destinations before accepting an order.','What does Selected countries do now?')?><select name="shipping_destinations"><option value="">Choose destinations</option><?php foreach(['My country and abroad','My country only','Selected countries'] as $o):?><option<?=setting_selected($v('shipping_destinations',''),$o)?>><?=h($o)?></option><?php endforeach?></select></label>
            <label>Carriers you use <?=field_help('The parcel, courier or art-freight companies you normally quote. Separate several names with commas. This is a studio default, not a live carrier connection.','Does this connect a carrier?')?><input name="shipping_carriers" value="<?=h($v('shipping_carriers'))?>" placeholder="FedEx, UPS, art freight"></label>
            <label>Crate or freight above <?=field_help('Your rule for when a work should stop being treated as an ordinary parcel, usually based on the longest packed side. For example, 40 in on the longest side.','What threshold should I enter?')?><input name="freight_threshold" value="<?=h($v('freight_threshold'))?>" placeholder="For example, 40 in on the longest side"></label>
          </div>
        </div>

        <div class="set-card">
          <div class="set-h set-gap">How work is packed by default</div>
          <div class="set-grid3">
            <label>Packaging <?=field_help('The normal container used when an artwork has no work-specific packing choice. A setting on the individual artwork record takes priority.','When is this default used?')?><select name="default_packaging"><?php foreach(['Rigid box','Crate','Tube, rolled'] as $o):?><option<?=setting_selected($v('default_packaging','Rigid box'),$o)?>><?=h($o)?></option><?php endforeach?></select></label>
            <label>Packed size adds <?=field_help('The extra space packing adds around the artwork, used to estimate the parcel dimensions. State the amount and unit clearly, for example 4 in on each side.','What measurement belongs here?')?><input name="packed_size_add" value="<?=h($v('packed_size_add'))?>" placeholder="For example, 4 in each side"></label>
            <label>Packed weight adds <?=field_help('The estimated weight of the box, crate and packing material, added to the artwork\'s measured weight. Enter an amount and unit, for example 6 lb.','What weight belongs here?')?><input name="packed_weight_add" value="<?=h($v('packed_weight_add'))?>" placeholder="For example, 6 lb"></label>
          </div>
          <div class="set-checks set-divider">
            <?=setting_toggle('full_insurance',(bool)$v('full_insurance',false),'Always insure for the full sale price','Collectors are told this on your public artwork pages, so only switch it on if every parcel really is insured.',false,'Use this only when every shipment is insured for the full amount the collector paid. Carrier liability without declared-value coverage is not the same thing.')?>
            <?=setting_toggle('signature_required',(bool)$v('signature_required',false),'Require a signature on delivery','',false,'The carrier must obtain a signature before leaving the work. This may add a fee and can prevent unattended delivery.')?>
          </div>
        </div>

        <div class="set-card">
          <div class="set-h set-gap">For international sales</div>
          <div class="set-grid2">
            <label>Customs description <?=field_help('A plain, accurate description for customs paperwork, for example Original acrylic painting on canvas. Do not use only Artwork, because carriers and customs authorities may reject vague wording.','What wording belongs here?')?><input name="customs_description" value="<?=h($v('customs_description'))?>" placeholder="Your customs description"></label>
            <label>Tariff code <?=field_help('The customs classification code that applies to the shipped work. Codes differ by material and destination, so confirm the code with the carrier or customs authority rather than guessing.','Where do I get this code?')?><input name="tariff_code" value="<?=h($v('tariff_code'))?>" placeholder="Use the code that applies to this work"></label>
          </div>
          <div class="set-sub set-gap-sm">Use the customs value and tariff code that apply to the shipment. Requirements vary by destination and carrier.</div>
        </div>
      </div>

<?php else: ?>
      <?php $pendingEmail=pending_account_email_change(db(),(int)$user['id']); ?>
      <div class="set-stack">
        <div class="set-card">
          <div class="set-h16">Bring your existing artwork into Museum.Studio</div>
          <div class="set-note set-gap set-measure">Already have artwork records somewhere else? Export them as CSV or XLSX, keep the original column headings, and include public HTTPS image links when possible. Museum.Studio will suggest the matches and let you check everything before anything is imported.</div>
          <div class="set-actions"><a class="set-btn set-btn--primary" href="<?=h(url('migrations'))?>">Import artwork into Museum.Studio</a></div>
          <div class="set-sub set-gap-sm">Imported works begin as private drafts. Existing works are never overwritten.</div>
        </div>

        <div class="set-card">
          <div class="set-h16 set-gap">Signing in</div>
          <div class="set-signin">
            <div class="set-signin-block">
              <span class="set-sub">Current sign-in email</span>
              <div class="set-person-name"><?=h($user['email'])?></div>
            </div>
            <div class="set-signin-block set-signin-split">
              <div><div class="set-field-title">Password</div><div class="set-sub">Password changes use a private one-hour email link.</div></div>
              <a class="set-btn" href="<?=h(url('forgot-password'))?>">Change password</a>
            </div>
            <div class="set-signin-block">
              <label class="set-signin-field">New sign-in email <?=field_help('We send a one-hour confirmation link to the new address and a warning to your current address. Nothing changes until the link is used.','How is my email changed?')?><input type="email" name="new_account_email" autocomplete="off" data-no-autofill data-1p-ignore data-lpignore="true" data-bwignore="true" placeholder="Leave blank to keep the current email" value=""></label>
            </div>
            <div class="set-signin-block">
              <label class="set-signin-field" for="set-current-password">Current password<span class="set-sub">Required only when changing your sign-in email.</span></label>
              <div class="field-with-eye field-with-eye--set">
                <input id="set-current-password" type="password" name="current_password" autocomplete="new-password" data-no-autofill data-1p-ignore data-lpignore="true" data-bwignore="true">
                <button type="button" class="field-eye field-eye--text" data-password-toggle="set-current-password" aria-label="Show or hide password" aria-pressed="false">Show</button>
              </div>
            </div>
          </div>
          <?php if($pendingEmail):?><div class="set-note set-gap-sm">Waiting for confirmation from <?=h($pendingEmail['new_email'])?>. The link expires in one hour.</div><?php endif?>
        </div>

        <div class="set-card">
          <div class="set-h16">Email preferences</div>
          <div class="set-sub set-gap"><?=h(mail_notification_preferences_summary())?></div>
          <div class="set-notifications">
            <?php foreach([['email_new_sale','Someone buys a work','You will want this one.',true,false],['email_inquiry','Someone asks about a work','From the form on your website.',true,false]] as [$k,$lbl,$note,$def,$locked]): ?>
            <?=setting_toggle($k,$locked||(bool)$v($k,$def),$lbl,$note,$locked)?>
            <?php endforeach ?>
          </div>
          <div class="set-sub set-gap-sm">Use Today to see what needs your attention, whether or not you receive an email.</div>
        </div>

        <div class="set-card">
          <div class="set-h16">Your records</div>
          <div class="set-sub set-gap">Your work is yours. Take a copy whenever you like.</div>
          <div class="set-actions">
            <a class="set-btn" href="<?=h(url('record-export',['kind'=>'records']))?>">Download everything as a spreadsheet</a>
            <a class="set-btn" href="<?=h(url('record-export',['kind'=>'images']))?>">Download all images</a>
          </div>
          <div class="set-sub set-gap-sm">Excel workbook: works, people, sales and offers. Image ZIP: one folder per artwork. Amounts use the currency shown on each record.</div>
        </div>
      </div>
<?php endif ?>

      <footer class="settings-save"><button class="button button--primary" type="submit"><?=$section==='appearance'&&$appearanceSite?'Save display options':'Save changes'?></button></footer></form>
      </div>
    </aside><?php
}
