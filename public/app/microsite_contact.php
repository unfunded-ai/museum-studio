<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/microsite_data.php';

/** Session form state is tenant-bound; visitor IDs never choose the destination studio. */
function microsite_contact_form_state(array &$session,int $studioId,string $csrf,int $now):array
{
    $state=$session['microsite_contact_forms'][$studioId]??null;
    if(!is_array($state)||$now-(int)$state['issued']>1800||!empty($state['sent'])){
        $nonce=bin2hex(random_bytes(24));$state=['issued'=>$now,'token'=>hash_hmac('sha256','microsite-contact|'.$studioId.'|'.$nonce,$csrf),'sent'=>false];
        $session['microsite_contact_forms'][$studioId]=$state;
    }
    return $state;
}
/** Saves into the existing People/inquiry workflow and emails the artist, as an artwork inquiry does. */
function microsite_contact_submit(PDO $pdo,array $studio,array $input,array &$session,string $csrf,int $now,bool $preview):array
{
    $studioId=(int)($studio['id']??0);
    if($preview)throw new InvalidArgumentException('This is a private preview. Messages can be sent from the published website.');
    $submitted=$input['csrf_token']??null;$token=$input['contact_token']??null;
    if(!is_string($submitted)||!hash_equals($csrf,$submitted)||!is_string($token))throw new InvalidArgumentException('This form expired. Reload the page and try again.');
    $receipts=$session['microsite_contact_receipts'][$studioId]??[];
    foreach($receipts as $receipt)if($now-(int)$receipt['at']<=1800&&hash_equals($receipt['token'],$token))return ['sent'=>true,'message'=>'Your message reached the studio.'];
    $form=$session['microsite_contact_forms'][$studioId]??null;
    if(!is_array($form)||!hash_equals((string)$form['token'],$token)||$now-(int)$form['issued']>1800)throw new InvalidArgumentException('This form expired. Reload the page and try again.');
    $attempts=array_values(array_filter($session['microsite_contact_attempts'][$studioId]??[],static fn($at)=>$at>$now-900));
    if(count($attempts)>=8)throw new RuntimeException('Please wait a few minutes before sending another message.');
    $attempts[]=$now;$session['microsite_contact_attempts'][$studioId]=$attempts;
    if($now-(int)$form['issued']<2||!is_string($input['website']??'')||trim((string)($input['website']??''))!=='')throw new InvalidArgumentException('The message could not be sent. Please try again.');
    foreach(['name','email','message'] as $field)if(!is_string($input[$field]??null))throw new InvalidArgumentException('Add your name, email and message.');
    $name=trim($input['name']);$email=strtolower(trim($input['email']));$message=trim($input['message']);
    $name=microsite_text($name,255);$message=microsite_text($message,5000);
    if($name===''||mb_strlen($name)>255||mb_strlen($email)>254||!filter_var($email,FILTER_VALIDATE_EMAIL)||$message===''||mb_strlen($message)>5000)throw new InvalidArgumentException('Add your name, a valid email and a message of up to 5,000 characters.');
    if($pdo->inTransaction())throw new RuntimeException('The message could not be saved. Please try again.');
    $pdo->beginTransaction();
    try{
        // Serialize submissions per studio, so email caps and People lookup cannot race on MySQL.
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$pdo->prepare("SELECT id FROM studios WHERE id=:id AND status='active' AND account_kind='artist'".$lock);$q->execute(['id'=>$studioId]);if(!$q->fetchColumn())throw new InvalidArgumentException('This artist website is unavailable.');
        $q=$pdo->prepare('SELECT COUNT(*) FROM gallery_inquiries WHERE studio_id=:studio AND email=:email AND created_at>=:since');$q->execute(['studio'=>$studioId,'email'=>$email,'since'=>gmdate('Y-m-d H:i:s',$now-900)]);if((int)$q->fetchColumn()>=3)throw new RuntimeException('Please wait a few minutes before sending another message.');
        $q=$pdo->prepare('SELECT COUNT(*) FROM gallery_inquiries WHERE studio_id=:studio AND created_at>=:since');$q->execute(['studio'=>$studioId,'since'=>gmdate('Y-m-d H:i:s',$now-3600)]);if((int)$q->fetchColumn()>=100)throw new RuntimeException('The studio is receiving many messages. Please try again later.');
        $at=gmdate('Y-m-d H:i:s',$now);$q=$pdo->prepare('SELECT id FROM contacts WHERE studio_id=:studio AND email=:email LIMIT 1');$q->execute(['studio'=>$studioId,'email'=>$email]);$contactId=(int)$q->fetchColumn();
        if(!$contactId){$q=$pdo->prepare('INSERT INTO contacts (studio_id,name,email,country_code,contact_type,source_text,preferred_contact,notes,created_at,updated_at) VALUES (:studio,:name,:email,:country,:type,:source,:preferred,:notes,:created,:updated)');$q->execute(['studio'=>$studioId,'name'=>$name,'email'=>$email,'country'=>'','type'=>'interested','source'=>'Artist website contact','preferred'=>'email','notes'=>'','created'=>$at,'updated'=>$at]);$contactId=(int)$pdo->lastInsertId();}
        $q=$pdo->prepare('INSERT INTO gallery_inquiries (studio_id,artwork_id,contact_id,name,email,message,status,created_at) VALUES (:studio,NULL,:contact,:name,:email,:message,:status,:created)');$q->execute(['studio'=>$studioId,'contact'=>$contactId,'name'=>$name,'email'=>$email,'message'=>$message,'status'=>'new','created'=>$at]);
        $inquiryId=(int)$pdo->lastInsertId();
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    // Start the conversation and send the person a copy. Never loses the message if mail fails.
    if(function_exists('message_on_inquiry_saved')&&$pdo===db())message_on_inquiry_saved($studioId,$inquiryId);
    // The message is already saved. If the email fails, the artist still has it in People.
    try{notify_contact_message($studioId,$name,$email,$message,$pdo===db()?$inquiryId:0);}
    catch(Throwable $mailFault){error_log('Contact notification error: '.$mailFault->getMessage());}
    $session['microsite_contact_forms'][$studioId]['sent']=true;
    $receipts[]= ['token'=>$token,'at'=>$now];$session['microsite_contact_receipts'][$studioId]=array_slice($receipts,-8);
    return ['sent'=>true,'message'=>'Your message reached the studio.'];
}
function microsite_render_contact_form(array $result=[]):void
{
    $c=microsite_public_context();$preview=(bool)$c['preview'];$studioId=(int)$c['studio']['id'];
    $heading=trim((string)($c['snapshot']['settings']['contact_form_heading']??'Send a message'));
    if($heading==='')$heading='Send a message';
    // Owner-approved presentation exception for this one showcase site only.
    $showHeading=!($studioId===19&&($c['site']['slug']??'')==='alexrowantwo');
    $form=microsite_contact_form_state($_SESSION,$studioId,csrf_token(),time());$old=empty($result['sent'])?$_POST:[];
    ?><section class="artist-text artist-contact"><?php if($showHeading):?><h2><?=h($heading)?></h2><?php endif?><?php if(!empty($result['message'])):?><p class="artist-contact-feedback" role="<?=!empty($result['sent'])?'status':'alert'?>"><?=h($result['message'])?></p><?php endif?><?php if($preview):?><p>This is a private preview. Messages can be sent from the published website.</p><?php endif?><form method="post" action="<?=h(microsite_public_link('contact'))?>" class="artist-contact-form"<?= $preview ? " data-contact-preview" : null ?>><?=csrf_field()?><input type="hidden" name="action" value="contact"><input type="hidden" name="contact_token" value="<?=h($form['token'])?>"><div class="artist-contact-trap" aria-hidden="true"><label>Leave this field empty<input name="website" tabindex="-1" autocomplete="off"></label></div><label class="artist-contact-name">Your name<input name="name" maxlength="255" autocomplete="name" required value="<?=h(is_string($old['name']??null)?$old['name']:'')?>"></label><label class="artist-contact-email">Email<input name="email" type="email" maxlength="254" autocomplete="email" required value="<?=h(is_string($old['email']??null)?$old['email']:'')?>"></label><label class="artist-contact-message">Message<textarea name="message" rows="4" maxlength="5000" required><?=h(is_string($old['message']??null)?$old['message']:'')?></textarea></label><p class="artist-contact-note">Your name, email and message are shared with the artist so they can respond.</p><button type="submit"<?=$preview?' disabled':''?>>Send message</button></form></section><?php
}
