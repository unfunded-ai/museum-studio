<?php
declare(strict_types=1);

// All messages inside Studio (owner decision, 16 October 2026): the artist reads
// and answers inquiries in Messages, the collector gets a copy, a thank you and a
// shipped note from the studio, and their email replies land back in Messages.
// Real functions against a disposable local database; the mail provider is a stub.
define('STUDIO_OPS', true);
const APP_VERSION = 'message-threads-test';
require dirname(__DIR__).'/public/app/schema.php';
require dirname(__DIR__).'/public/app/ui_text.php';
require dirname(__DIR__).'/public/app/commission_page.php';
require dirname(__DIR__).'/public/app/message_threads.php';
function db(): PDO { return $GLOBALS['message_pdo']; }
function h(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function url(string $page,array $params=[]): string { return '/?'.http_build_query(['page'=>$page]+$params); }
function absolute_url(string $path): string { return 'https://studio.example.test'.$path; }
function config(string $key,mixed $default=null): mixed { return $GLOBALS['config'][$key] ?? $default; }
function studio_notification_recipient(int $studioId): array { return ['artist@example.test','Ada Artist']; }
function studio_wants_email(int $studioId,string $key): bool { return true; }
function studio_format_date(string $format,string $date,int $studioId): string { return gmdate($format,strtotime($date)); }
function send_email(int $studioId,string $to,string $toName,string $subject,string $body,string $reference='',string $replyTo='',string $html='',string $fromName=''): string
{
    $GLOBALS['mails'][]=compact('studioId','to','toName','subject','body','reference','replyTo','fromName','html')+['attachments'=>func_get_args()[9]??[]];
    return $GLOBALS['mail_status'];
}
function mail_configured(): bool { return ($GLOBALS['mail_status'] ?? 'sent')!=='not_configured'; }
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); echo "PASS: $message\n"; }
function message_artist_reply_refused(int $studioId,int $inquiryId): bool { try { message_artist_reply($studioId,$inquiryId,'Not yours'); } catch (InvalidArgumentException) { return true; } return false; }

$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';
if (!in_array($host,['127.0.0.1','localhost'],true)) throw new RuntimeException('Local fixture only.');
$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3307);
$user=getenv('STUDIO_TEST_DB_USER')?:'root';
$password=getenv('STUDIO_TEST_DB_PASSWORD')?:'root';
$database='studio_message_test_'.bin2hex(random_bytes(6));
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$password,$options);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $GLOBALS['message_pdo']=new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",$user,$password,$options);
    $pdo=db();
    // --- setup
    migrate($pdo); migrate($pdo);
    create_initial_account($pdo,['email'=>'messages-one@example.test','password'=>'Fixture-only-2026!','display_name'=>'Ada Artist','studio_name'=>'Ada Studio']);
    create_initial_account($pdo,['email'=>'messages-two@example.test','password'=>'Fixture-only-2026!','display_name'=>'Other Artist','studio_name'=>'Other Studio']);
    $studios=$pdo->query('SELECT id,owner_user_id FROM studios ORDER BY id')->fetchAll();
    $studioId=(int)$studios[0]['id']; $otherId=(int)$studios[1]['id'];
    $now='2026-10-16 10:00:00';
    $pdo->prepare("INSERT INTO artworks (studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$studioId,(int)$studios[0]['owner_user_id'],'A-1','Harbor at Dusk','painting',2026,'Oil on linen',250000,'USD',$now,$now]);
    $artworkId=(int)$pdo->lastInsertId();
    // --- end setup
    $GLOBALS['mails']=[]; $GLOBALS['mail_status']='sent'; $GLOBALS['config']=['mail.inbound_domain'=>'reply.example.test'];

    $tables=$pdo->query("SHOW TABLES LIKE 'message_thread%'")->fetchAll(PDO::FETCH_COLUMN);
    check(count($tables)===2, 'The migration adds the two message tables and is safe to run twice');

    // 1. A collector's inquiry: the thread starts, and they get a copy from the studio.
    $pdo->prepare("INSERT INTO contacts (studio_id,name,email,created_at,updated_at) VALUES (?,?,?,?,?)")->execute([$studioId,'Morgan Hale','morgan@example.test',$now,$now]);
    $contactId=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO gallery_inquiries (studio_id,artwork_id,contact_id,name,email,message,status,created_at) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$studioId,$artworkId,$contactId,'Morgan Hale','morgan@example.test','Is Harbor at Dusk still available?','new',$now]);
    $inquiryId=(int)$pdo->lastInsertId();
    message_on_inquiry_saved($studioId,$inquiryId);
    message_on_inquiry_saved($studioId,$inquiryId);
    $thread=message_thread_for_inquiry($studioId,$inquiryId);
    $lines=message_thread_messages($studioId,(int)$thread['id']);
    check(count($lines)===2 && $lines[0]['kind']==='inquiry' && $lines[1]['kind']==='copy', 'The inquiry and the copy sent to the collector are both kept, once');
    check(count($GLOBALS['mails'])===1 && $GLOBALS['mails'][0]['to']==='morgan@example.test' && $GLOBALS['mails'][0]['fromName']==='Ada Studio', 'The copy goes to the collector from the artist\'s studio, once');
    check($GLOBALS['mails'][0]['replyTo']==='m-'.$thread['public_token'].'@reply.example.test' && str_contains($GLOBALS['mails'][0]['body'],'Is Harbor at Dusk still available?'), 'The copy carries this conversation\'s own reply address and what they wrote');
    check(!str_contains($GLOBALS['mails'][0]['body'],'—') && !str_contains($GLOBALS['mails'][0]['subject'],'—'), 'The email has no em dashes');
    check(message_thread_for_inquiry($otherId,$inquiryId)===null, 'Another studio cannot reach this conversation');

    // 2. The artist replies inside Studio.
    $GLOBALS['mails']=[];
    $status=message_artist_reply($studioId,$inquiryId,'Yes, it is. I can send you a photo of it in the room.');
    $lines=message_thread_messages($studioId,(int)$thread['id']);
    check($status==='sent' && end($lines)['sender']==='artist' && end($lines)['kind']==='reply' && end($lines)['email_status']==='sent', 'The reply is emailed and kept in the conversation');
    check($GLOBALS['mails'][0]['to']==='morgan@example.test' && $GLOBALS['mails'][0]['replyTo']==='m-'.$thread['public_token'].'@reply.example.test', 'The reply goes to the collector with the address that brings the answer back');
    check($pdo->query('SELECT status FROM gallery_inquiries WHERE id='.$inquiryId)->fetchColumn()==='read', 'Replying marks a new message read');
    $GLOBALS['mail_status']='not_configured';
    message_artist_reply($studioId,$inquiryId,'Second note');
    $lines=message_thread_messages($studioId,(int)$thread['id']);
    check(end($lines)['email_status']==='not_configured' && str_contains(message_reply_flash('not_configured','Morgan'),'has not received it'), 'When email is not connected the reply is kept and the screen says it was not delivered');
    $GLOBALS['mail_status']='sent';
    $threw=false; try { message_artist_reply($studioId,$inquiryId,'   '); } catch (InvalidArgumentException) { $threw=true; }
    check($threw, 'An empty reply is refused');

    // 3. Their answer comes back by email and lands in Messages.
    $pdo->prepare("UPDATE gallery_inquiries SET status='handled' WHERE id=?")->execute([$inquiryId]);
    $event=['type'=>'email.received','data'=>['email_id'=>'em-1','to'=>['m-'.$thread['public_token'].'@reply.example.test'],'from'=>'Morgan Hale <morgan@example.test>','text'=>"Yes please!\n\nOn Fri, Oct 16, 2026 at 9:00 AM Ada Studio <x@y.z> wrote:\n> old"]];
    check(message_record_inbound_email($event)==='stored', 'A reply to the conversation address is stored');
    check(message_record_inbound_email($event)==='already stored', 'The same email is never stored twice');
    $lines=message_thread_messages($studioId,(int)$thread['id']);
    check(end($lines)['sender']==='collector' && end($lines)['body']==='Yes please!', 'Their answer is kept without the quoted email');
    check($pdo->query('SELECT status FROM gallery_inquiries WHERE id='.$inquiryId)->fetchColumn()==='new', 'Their answer makes the message new again in Messages');
    check(message_record_inbound_email(['type'=>'email.received','data'=>['to'=>['m-'.str_repeat('0',48).'@reply.example.test'],'text'=>'x']])==='unknown message', 'An address that belongs to no conversation is ignored');
    check(message_record_inbound_email(['type'=>'email.received','data'=>['to'=>['c-'.$thread['public_token'].'@reply.example.test'],'text'=>'x']])==='not for a message', 'A commission address is left to the commission handler');

    // 3b. Hardening: only an exact address on our receiving domain is accepted, and it reaches only its own studio.
    $token=(string)$thread['public_token'];
    check(message_record_inbound_email(['type'=>'email.received','data'=>['email_id'=>'em-x1','to'=>['m-'.$token.'@elsewhere.example'],'text'=>'x']])==='not for a message', 'A conversation token on another domain is ignored');
    check(message_record_inbound_email(['type'=>'email.received','data'=>['email_id'=>'em-x2','to'=>['xm-'.$token.'@reply.example.test'],'text'=>'x']])==='not for a message', 'An address that only contains a token is ignored');
    check(message_record_inbound_email(['type'=>'email.received','data'=>['email_id'=>'em-x3','to'=>['Ada Studio <m-'.$token.'@reply.example.test>'],'from'=>'morgan@example.test','text'=>'Named address works']])==='stored', 'A named reply address is accepted');
    $pdo->prepare("INSERT INTO gallery_inquiries (studio_id,artwork_id,contact_id,name,email,message,status,created_at) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$otherId,null,null,'Other Collector','other@example.test','Hello other studio','new',$now]);
    $otherInquiry=(int)$pdo->lastInsertId();
    $otherThread=message_thread_for_inquiry($otherId,$otherInquiry);
    $beforeA=count(message_thread_messages($studioId,(int)$thread['id']));
    $otherStored=message_record_inbound_email(['type'=>'email.received','data'=>['email_id'=>'em-x4','to'=>['m-'.$otherThread['public_token'].'@reply.example.test'],'from'=>'other@example.test','text'=>'For the other studio']]);
    $otherLines=message_thread_messages($otherId,(int)$otherThread['id']);
    check($otherStored==='stored' && str_ends_with((string)end($otherLines)['body'],'For the other studio')
        && count(message_thread_messages($studioId,(int)$thread['id']))===$beforeA
        && message_thread_messages($studioId,(int)$otherThread['id'])===[], 'A reply lands only in its own studio and its own conversation');
    check(message_artist_reply_refused($otherId,$inquiryId), 'Another studio cannot reply in this conversation');
    // A public form can name any address: one copy a day per address, the inquiry is always kept.
    $GLOBALS['mails']=[];
    $pdo->prepare("INSERT INTO gallery_inquiries (studio_id,artwork_id,contact_id,name,email,message,status,created_at) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$studioId,$artworkId,$contactId,'Morgan Hale','MORGAN@example.test','Second question','new',$now]);
    $second=(int)$pdo->lastInsertId();
    message_on_inquiry_saved($studioId,$second);
    check($GLOBALS['mails']===[] && message_thread_for_inquiry($studioId,$second)!==null, 'A second copy to the same address the same day is not sent, and the inquiry is kept');
    $pdo->prepare("INSERT INTO gallery_inquiries (studio_id,artwork_id,contact_id,name,email,message,status,created_at) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$studioId,$artworkId,null,"Eve\r\nBcc: x@y.z, \"Boss\" <boss@example.test>",'eve@example.test','<script>alert(1)</script>','new',$now]);
    $hostile=(int)$pdo->lastInsertId();
    message_on_inquiry_saved($studioId,$hostile);
    check(count($GLOBALS['mails'])===1 && !preg_match('/[\r\n<>",;]/',$GLOBALS['mails'][0]['toName']), 'A name typed into a form cannot add recipients or headers to the email');
    $hostileHtml=message_thread_html(message_thread_messages($studioId,(int)message_thread_for_inquiry($studioId,$hostile)['id']),$studioId);
    check(!str_contains($hostileHtml,'<script>') && str_contains($hostileHtml,'&lt;script&gt;'), 'What a person wrote is shown as text, never as page code');

    // 4. Thank you after a purchase, once; a reply starts a message in Messages.
    $GLOBALS['mails']=[];
    $pdo->prepare("INSERT INTO contacts (studio_id,name,email,created_at,updated_at) VALUES (?,?,?,?,?)")->execute([$studioId,'Sam Rivers','sam@example.test',$now,$now]);
    $buyerId=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO sales (studio_id,artwork_id,contact_id,sale_uuid,status,artwork_minor,currency_code,fulfillment_status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)")
        ->execute([$studioId,$artworkId,$buyerId,'11111111-1111-4111-8111-111111111111','paid',250000,'USD','not_started',$now,$now]);
    $saleId=(int)$pdo->lastInsertId();
    message_on_sale_paid($studioId,$saleId); message_on_sale_paid($studioId,$saleId);
    check(count($GLOBALS['mails'])===1 && $GLOBALS['mails'][0]['to']==='sam@example.test' && str_contains($GLOBALS['mails'][0]['subject'],'Harbor at Dusk') && str_contains($GLOBALS['mails'][0]['body'],'What happens next'), 'The collector gets one thank you that says what happens next');
    $buyerThread=message_thread_for_person($studioId,$buyerId,$artworkId);
    check(count(message_thread_messages($studioId,(int)$buyerThread['id']))===1 && message_person_threads($studioId,$buyerId)[0]['messages'][0]['kind']==='thanks', 'The thank you is kept on the person\'s record');
    check((int)($buyerThread['inquiry_id']??0)===0, 'A purchase alone does not create a message in the inbox');
    $reply=['type'=>'email.received','data'=>['email_id'=>'em-2','to'=>['m-'.$buyerThread['public_token'].'@reply.example.test'],'from'=>'sam@example.test','text'=>'Thank you, can not wait!']];
    check(message_record_inbound_email($reply)==='stored', 'A reply to the thank you is stored');
    $newInquiry=$pdo->query('SELECT * FROM gallery_inquiries WHERE contact_id='.$buyerId)->fetch();
    check($newInquiry && $newInquiry['status']==='new' && (int)$newInquiry['artwork_id']===$artworkId && $newInquiry['message']==='Thank you, can not wait!', 'A reply to the thank you lands in Messages, on the person and the work');
    $buyerThread=message_thread_for_person($studioId,$buyerId,$artworkId);
    check((int)$buyerThread['inquiry_id']===(int)$newInquiry['id'] && count(message_thread_messages($studioId,(int)$buyerThread['id']))===2, 'That message continues the same conversation');

    // 5. Shipped, with the tracking link; once per tracking number.
    $GLOBALS['mails']=[];
    $pdo->prepare("UPDATE sales SET fulfillment_status='shipped',carrier='UPS',tracking_number='1Z999AA10123456784' WHERE id=?")->execute([$saleId]);
    message_on_sale_shipped($studioId,$saleId); message_on_sale_shipped($studioId,$saleId);
    check(count($GLOBALS['mails'])===1 && str_contains($GLOBALS['mails'][0]['body'],'https://www.ups.com/track?tracknum=1Z999AA10123456784') && str_contains($GLOBALS['mails'][0]['body'],'on its way'), 'Shipped goes out once with the tracking link');
    $pdo->prepare("UPDATE sales SET tracking_number='1Z999AA10123456785' WHERE id=?")->execute([$saleId]);
    message_on_sale_shipped($studioId,$saleId);
    check(count($GLOBALS['mails'])===2, 'A corrected tracking number is sent again');
    check(message_tracking_link('Local courier','ABC12345')==='' , 'An unknown carrier gets the number, never a guessed link');

    // 6. Without a receiving address everything works except replies coming back, and the screen says so.
    $GLOBALS['config']=[]; $GLOBALS['mails']=[];
    check(message_thread_reply_address($thread)==='' && !message_replies_connected() && message_replies_note()!=='' && str_contains(message_replies_note(),'receiving address'), 'The screen says honestly that replies cannot come back yet');
    message_artist_reply($studioId,$inquiryId,'Still works without it');
    check($GLOBALS['mails'][0]['replyTo']==='artist@example.test', 'Without the receiving address, replies go to the artist\'s own email');
    $GLOBALS['config']=['mail.inbound_domain'=>'reply.example.test'];
    check(message_replies_note()==='', 'With the receiving address there is no warning');

    // 7. The record pages.
    $counts=message_artwork_counts($studioId,$artworkId);
    check(($counts[$contactId]['inquiry_id']??0)===$inquiryId && ($counts[$contactId]['n']??0)>=4, 'Who wants it knows each person\'s conversation');
    $html=message_thread_html(message_thread_messages($studioId,(int)$thread['id']),$studioId);
    check(str_contains($html,'Yes please!') && str_contains($html,'msg-line--artist') && str_contains($html,'msg-line--collector'), 'The conversation shows both sides');

    // 8. Picture review (16 October 2026): the screen tells the truth and follows the conversation.
    $GLOBALS['mail_status']='not_configured';
    check(str_contains(message_reply_how('morgan@example.test'),'not emailed yet') && !str_contains(message_reply_how('morgan@example.test'),'morgan@example.test') && message_sending_note()!=='', 'Without email sending, the reply box promises no email and Messages says so at the top');
    $GLOBALS['mail_status']='sent';
    check(str_contains(message_reply_how('morgan@example.test'),'emailed to morgan@example.test') && message_sending_note()==='', 'With email sending, the reply box says where it goes and there is no sending notice');
    $latest=message_latest_lines($studioId,[$inquiryId,(int)$newInquiry['id'],$second]);
    check(message_preview_text($latest[$inquiryId],'Morgan Hale')==='You: Still works without it', 'The inbox shows the newest line, and that you wrote it');
    check($latest[$second]['kind']==='inquiry' && message_preview_text(['sender'=>'collector','body'=>"Second\nquestion"],'Morgan Hale')==='Morgan: Second question', 'A line from the person shows their first name');
    check(message_latest_lines($otherId,[$inquiryId])===[], 'Another studio sees no preview of this conversation');
    $buyerInquiry=$pdo->query('SELECT * FROM gallery_inquiries WHERE id='.(int)$newInquiry['id'])->fetch();
    check(message_conversation_stage($studioId,$buyerInquiry,message_thread_messages($studioId,(int)$buyerThread['id']))==='Sold, shipped', 'A conversation that ended in a shipped sale is headed Sold, shipped');
    $morgan=$pdo->query('SELECT * FROM gallery_inquiries WHERE id='.$inquiryId)->fetch();
    check(message_conversation_stage($studioId,$morgan,message_thread_messages($studioId,(int)$thread['id']))==='In conversation', 'An answered message is headed In conversation, not New inquiry');

    // 9. The writing toolbar (issue #668): formatting survives send and display, odd HTML is stripped, the plain text reads well.
    $GLOBALS['mails']=[]; $GLOBALS['mail_status']='sent';
    $formatted='<b>Yes</b>, it is <i>still</i> here.<div><br></div><div>What you get:</div><ul><li>The <strong>painting</strong></li><li>A certificate</li></ul><div>See <a href="https://example.test/harbor" onclick="steal()">the work</a>.</div><script>alert(1)</script><img src="https://tracker.example/pixel.gif"><a href="javascript:alert(2)">bad link</a><span style="color:red" onmouseover="x()">odd</span><iframe src="https://evil.example"></iframe>';
    check(message_artist_reply($studioId,$inquiryId,'ignored when the formatted box was used',$formatted)==='sent', 'A formatted reply is sent');
    $mail=$GLOBALS['mails'][0];
    $lines=message_thread_messages($studioId,(int)$thread['id']); $line=end($lines);
    check(str_contains($mail['html'],'<strong>Yes</strong>') && str_contains($mail['html'],'<em>still</em>') && str_contains($mail['html'],'<ul><li>The <strong>painting</strong></li><li>A certificate</li></ul>') && str_contains($mail['html'],'<a href="https://example.test/harbor">the work</a>'), 'The email carries bold, italic, the bulleted list and the link as simple HTML');
    foreach (['<script','alert(','onclick','onmouseover','javascript:','<img','tracker.example','<iframe','evil.example','<span','color:red'] as $bad) {
        check(!str_contains($mail['html'],$bad) && !str_contains((string)$line['body_html'],$bad), 'Removed before sending and saving: '.$bad);
    }
    check(!str_contains((string)$line['body_html'],'style=') && !str_contains((string)$line['body_html'],'<div'), 'Only the few allowed formats are saved');
    check(str_starts_with($mail['body'],"Yes, it is still here.\n\nWhat you get:\n\n- The painting\n- A certificate\n\nSee the work (https://example.test/harbor).") && !str_contains($mail['body'],'<'), 'The plain-text version is readable, with list lines and the link written out');
    check($line['body']===substr($mail['body'],0,(int)strpos($mail['body'],"\n\nAda Artist")) && !str_contains((string)$line['body_html'],'Ada Studio'), 'The plain words are kept for previews, and the footer is not kept on the record');
    $shown=message_thread_html([$line],$studioId);
    check(str_contains($shown,'<strong>Yes</strong>') && str_contains($shown,'<ul><li>') && str_contains($shown,'rel="noopener noreferrer nofollow" href="https://example.test/harbor"') && !str_contains($shown,'<script'), 'The conversation in Studio shows the same formatting, safely');
    $pdo->prepare('UPDATE message_thread_messages SET body_html=? WHERE id=?')->execute(['<p>Hi</p><script>alert(3)</script><img src="https://tracker.example/x.gif">',(int)$line['id']]);
    $lines=message_thread_messages($studioId,(int)$thread['id']);
    $tampered=message_thread_html([end($lines)],$studioId);
    check(str_contains($tampered,'<p>Hi</p>') && !str_contains($tampered,'<script') && !str_contains($tampered,'<img'), 'Stored formatting is cleaned again before it is shown');
    $collectorHtml=message_thread_html([['sender'=>'collector','kind'=>'reply','body'=>'<b>hi</b> <img src="https://tracker.example/x.gif">','body_html'=>'<b>forged</b>','email_status'=>null,'created_at'=>$now]],$studioId);
    check(!str_contains($collectorHtml,'<img') && !str_contains($collectorHtml,'<b>') && !str_contains($collectorHtml,'forged') && str_contains($collectorHtml,'&lt;img'), 'A collector\'s reply is shown as plain text: no code, no outside images');
    $GLOBALS['mails']=[];
    message_artist_reply($studioId,$inquiryId,"Plain box\n\nstill works <b>as text</b>");
    $lines=message_thread_messages($studioId,(int)$thread['id']); $plainLine=end($lines);
    check($plainLine['body']==="Plain box\n\nstill works <b>as text</b>" && str_contains($GLOBALS['mails'][0]['html'],'<p>Plain box</p><p>still works &lt;b&gt;as text&lt;/b&gt;</p>'), 'Without the toolbar the plain box still works, and typed tags stay words');
    $threw=false; try { message_artist_reply($studioId,$inquiryId,'','<script>alert(1)</script><img src="x">'); } catch (InvalidArgumentException) { $threw=true; }
    check($threw, 'A reply that is only code is refused as empty');
    // The commission conversation uses the same cleaner.
    [$commissionText,$commissionHtml]=reply_format_from_post('', '<b>Sketch</b> attached<ul><li>Size</li><li>Colors</li></ul><script>alert(4)</script>');
    commission_add_message($studioId,$saleId,'artist',$commissionText,$commissionHtml);
    commission_add_message($studioId,$saleId,'collector','<i>Love it</i> <img src="https://tracker.example/y.gif">');
    ob_start(); render_commission_thread(commission_messages($studioId,$saleId),'artist','Sam Rivers',$studioId); $commissionShown=(string)ob_get_clean();
    check(str_contains($commissionShown,'<strong>Sketch</strong> attached') && str_contains($commissionShown,'<ul><li>Size</li><li>Colors</li></ul>') && !str_contains($commissionShown,'<script') && !str_contains($commissionShown,'<img') && str_contains($commissionShown,'&lt;i&gt;Love it'), 'A commission conversation shows the artist\'s formatting and the collector\'s words as plain text');

    // 10. Photos in replies (owner decision, 16 October 2026): resized, WebP kept, JPG emailed, 4 at most, private.
    $mediaRoot=sys_get_temp_dir().'/reply-photos-'.bin2hex(random_bytes(4));
    $GLOBALS['config']['media.storage_path']=$mediaRoot; $GLOBALS['config']['app_key']=str_repeat('reply-photo-key-',3);
    $madeFiles=[];
    $photoFile=static function (int $w,int $h,string $type='jpg') use (&$madeFiles): string {
        $image=imagecreatetruecolor($w,$h); imagefill($image,0,0,imagecolorallocate($image,180,140,90));
        imagefilledrectangle($image,(int)($w/4),(int)($h/4),(int)($w*3/4),(int)($h*3/4),imagecolorallocate($image,40,60,90));
        $file=$madeFiles[]=tempnam(sys_get_temp_dir(),'rp'); $type==='png'?imagepng($image,$file):imagejpeg($image,$file,92); imagedestroy($image); return $file;
    };
    $sizeOf=static fn (string $bytes): array => array_slice((array)getimagesizefromstring($bytes),0,2);
    $mime=static fn (string $bytes): string => (string)(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    $photoRows=static fn (): int => (int)$pdo->query('SELECT COUNT(*) FROM reply_photos')->fetchColumn();
    $replyFiles=static fn (): int => count(glob($mediaRoot.'/'.$studioId.'/replies/*') ?: []);
    check($pdo->query("SHOW TABLES LIKE 'reply_photos'")->fetchColumn()==='reply_photos', 'The photo migration adds one table');

    // A photo from the computer or phone, and one of this work's photos.
    $pdo->prepare("INSERT INTO artwork_images (artwork_id,image_role,sort_order,storage_path,original_name,mime_type,size_bytes,pixel_width,pixel_height,is_public,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$artworkId,'primary',0,'private/'.$studioId.'/artworks/'.$artworkId.'/'.str_repeat('a',40).'.jpg','harbor.jpg','image/jpeg',1,4000,3000,1,$now]);
    $workImageId=(int)$pdo->lastInsertId();
    @mkdir($mediaRoot.'/'.$studioId.'/artworks/'.$artworkId,0700,true);
    $original=$mediaRoot.'/'.$studioId.'/artworks/'.$artworkId.'/'.str_repeat('a',40).'.jpg';
    copy($photoFile(4000,3000),$original); $originalBytes=(string)file_get_contents($original);
    $GLOBALS['mails']=[];
    check(message_artist_reply($studioId,$inquiryId,'Two photos for you.','',['files'=>[['tmp_name'=>$photoFile(3000,2000)]],'work'=>[$workImageId]])==='sent', 'A reply with two photos is sent');
    $mail=$GLOBALS['mails'][0];
    $lines=message_thread_messages($studioId,(int)$thread['id']); $photoLine=end($lines);
    $kept=$pdo->query('SELECT * FROM reply_photos WHERE message_id='.(int)$photoLine['id']." AND area='message' ORDER BY sort_order")->fetchAll();
    check(count($kept)===2 && $kept[0]['source']==='artwork' && $kept[1]['source']==='upload' && $kept[0]['sender']==='artist', 'Both photos are kept with that line of the conversation');
    foreach ($kept as $row) {
        $bytes=(string)file_get_contents(media_absolute_path($row['storage_path']));
        check(str_starts_with($row['storage_path'],'private/'.$studioId.'/replies/') && str_ends_with($row['storage_path'],'.webp') && $mime($bytes)==='image/webp', 'Studio keeps the photo as WebP in the private replies folder');
        check(max($sizeOf($bytes))===1600 && max((int)$row['pixel_width'],(int)$row['pixel_height'])===1600, 'The photo is resized to 1600 px on its long side');
    }
    check(count($mail['attachments'])===2 && $mail['attachments'][0]['content_type']==='image/jpeg' && str_ends_with($mail['attachments'][0]['filename'],'.jpg'), 'The email carries the photos as JPG');
    foreach ($mail['attachments'] as $file) {
        $jpg=(string)base64_decode($file['content'],true);
        check($mime($jpg)==='image/jpeg' && max($sizeOf($jpg))===1600 && $jpg!==$originalBytes && str_contains($mail['html'],'cid:'.$file['content_id']), 'Each JPG is the 1600 px copy, shown inside the email, never the full-size original');
    }
    check(str_contains($mail['body'],'2 photos are attached.') && file_get_contents($original)===$originalBytes, 'The plain-text email says the photos are attached, and the artist\'s original is untouched');
    $shown=message_thread_html([$photoLine],$studioId);
    check(substr_count($shown,'class="reply-photo"')===2 && str_contains($shown,'page=reply-photo') && !str_contains($shown,$mediaRoot) && !str_contains($shown,'.webp'), 'The conversation shows the two photos through private links only');

    // Limits fail calmly, with one plain line, and nothing is kept.
    $before=[$photoRows(),$replyFiles(),count(message_thread_messages($studioId,(int)$thread['id']))];
    $refused=static function (array $photos) use ($studioId,$inquiryId): string { try { message_artist_reply($studioId,$inquiryId,'With photos',' ',$photos); } catch (InvalidArgumentException $e) { return $e->getMessage(); } return ''; };
    $five=array_map(static fn (): array => ['tmp_name'=>$photoFile(400,300)],range(1,5));
    check($refused(['files'=>$five])==='Add up to 4 photos to one reply.', 'A fifth photo is refused with one plain line');
    check($refused(['files'=>array_slice($five,0,4),'work'=>[$workImageId]])==='Add up to 4 photos to one reply.', 'Four of yours and one of this work\'s photos is also too many');
    $text=$madeFiles[]=tempnam(sys_get_temp_dir(),'rp'); file_put_contents($text,'not a photo');
    check(str_contains($refused(['files'=>[['tmp_name'=>$text]]]),'not a photo Studio can use'), 'A file that is not a photo is refused with one plain line');
    $huge=tempnam(sys_get_temp_dir(),'rp'); $h=fopen($huge,'w'); ftruncate($h,26*1024*1024); fclose($h);
    check($refused(['files'=>[['tmp_name'=>$huge]]])==='That photo is larger than 25 MB. Choose a smaller one.', 'A photo that is too large is refused and the limit is named');
    check($refused(['work'=>[$workImageId+999]])==='That photo is not one of this work\'s photos.', 'Only this work\'s own photos can be chosen');
    check([$photoRows(),$replyFiles(),count(message_thread_messages($studioId,(int)$thread['id']))]===$before, 'A refused reply keeps no photo and sends nothing');
    @unlink($huge);

    // Private: only the signed-in owner of this studio, with the photo's own link.
    $photo=$kept[0]; $token=reply_photo_signature($photo);
    check(!reply_photo_viewer_allowed($photo,null,$token), 'A signed-out visitor cannot open a reply photo');
    check(!reply_photo_viewer_allowed($photo,['studio_id'=>$otherId],$token), 'Another studio cannot open a reply photo');
    check(!reply_photo_viewer_allowed($photo,['studio_id'=>$studioId],$token.'x') && reply_photo_viewer_allowed($photo,['studio_id'=>$studioId],$token), 'The owner opens it with its signed link, and only with that');

    // A collector's emailed answer with a photo: kept the same way; other files are left out and that is said.
    $photoB64=base64_encode((string)file_get_contents($photoFile(2400,1800)));
    $iconB64=base64_encode((string)file_get_contents($photoFile(40,40,'png')));
    $event=['type'=>'email.received','data'=>['email_id'=>'em-photo-1','to'=>['m-'.$thread['public_token'].'@reply.example.test'],'from'=>'Morgan Hale <morgan@example.test>','text'=>'Here it is on my wall.',
        'attachments'=>[['filename'=>'wall.jpg','content_type'=>'image/jpeg','content'=>$photoB64],['filename'=>'quote.pdf','content_type'=>'application/pdf','content'=>base64_encode('%PDF-1.4')],['filename'=>'logo.png','content_type'=>'image/png','content_disposition'=>'inline','content'=>$iconB64]]]];
    check(message_record_inbound_email($event)==='stored', 'An answer with a photo is stored');
    $lines=message_thread_messages($studioId,(int)$thread['id']); $theirs=end($lines);
    $theirPhotos=$pdo->query('SELECT * FROM reply_photos WHERE message_id='.(int)$theirs['id']." AND area='message'")->fetchAll();
    check(count($theirPhotos)===1 && $theirPhotos[0]['sender']==='collector' && $theirPhotos[0]['source']==='email' && $mime((string)file_get_contents(media_absolute_path($theirPhotos[0]['storage_path'])))==='image/webp' && max((int)$theirPhotos[0]['pixel_width'],(int)$theirPhotos[0]['pixel_height'])===1600, 'Their photo is kept with the conversation, resized and as WebP');
    check(str_starts_with($theirs['body'],'Here it is on my wall.') && str_contains($theirs['body'],'Their email also had 1 file that was not kept.'), 'The conversation says plainly that something in their email was not kept');
    check(message_record_inbound_email($event)==='already stored' && count($pdo->query('SELECT id FROM reply_photos WHERE message_id='.(int)$theirs['id'])->fetchAll())===1, 'The same email never keeps its photo twice');
    check(str_contains(message_thread_html([$theirs],$studioId),'page=reply-photo'), 'Their photo is shown in the conversation');
    $onlyPhoto=$event; unset($onlyPhoto['data']['email_id']); $onlyPhoto['data']['text']=''; $onlyPhoto['data']['attachments']=[$event['data']['attachments'][0]];
    check(message_record_inbound_email($onlyPhoto)==='stored', 'An answer that is only a photo is stored');
    $lines=message_thread_messages($studioId,(int)$thread['id']);
    check(end($lines)['body']==='Sent 1 photo.', 'An answer that is only a photo says so in words');

    // Commissions: the same photos in the conversation, kept on its timeline; the collector's page shows no photo.
    $pdo->prepare("INSERT INTO sales (studio_id,artwork_id,contact_id,sale_uuid,status,artwork_minor,currency_code,fulfillment_status,is_commission,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$studioId,$artworkId,$buyerId,'22222222-2222-4222-8222-222222222222','unpaid',300000,'USD','not_started',1,$now,$now]);
    $commissionId=(int)$pdo->lastInsertId();
    $commissionThread=commission_thread($studioId,$commissionId);
    $commissionPhotos=reply_photos_prepare($studioId,$artworkId,['files'=>[['tmp_name'=>$photoFile(2000,3000)]],'work'=>[$workImageId]]);
    $lineId=commission_add_message($studioId,$commissionId,'artist','The sketch, and the work so far.');
    reply_photos_attach($studioId,'commission',$lineId,$commissionId,'artist',$commissionPhotos);
    $GLOBALS['mails']=[];
    check(commission_email_collector(commission_find_sale($studioId,$commissionId),$commissionThread,'The sketch, and the work so far.',$studioId,'',$commissionPhotos)==='sent' && count($GLOBALS['mails'][0]['attachments'])===2 && $mime((string)base64_decode($GLOBALS['mails'][0]['attachments'][0]['content']))==='image/jpeg', 'A commission message emails its photos as JPG');
    $commissionEvent=['type'=>'email.received','data'=>['email_id'=>'em-photo-3','to'=>['c-'.$commissionThread['public_token'].'@reply.example.test'],'from'=>'sam@example.test','text'=>'Love the colors.','attachments'=>[$event['data']['attachments'][0]]]];
    check(commission_record_inbound_email($commissionEvent)==='stored', 'A collector\'s emailed commission answer with a photo is stored');
    $timeline=reply_photos_for_commission($studioId,$commissionId);
    check(count($timeline)===3 && $timeline[2]['sender']==='collector' && (int)$timeline[0]['message_id']===$lineId, 'All the commission\'s photos are kept on its timeline, in order');
    ob_start(); render_commission_thread(commission_messages($studioId,$commissionId),'collector','Sam Rivers',$studioId); $collectorView=(string)ob_get_clean();
    ob_start(); render_commission_thread(commission_messages($studioId,$commissionId),'artist','Sam Rivers',$studioId); $artistView=(string)ob_get_clean();
    check(!str_contains($collectorView,'page=reply-photo') && !str_contains($collectorView,'<img') && str_contains($collectorView,'2 photos, sent by email'), 'The collector\'s commission page never serves a photo; it says they were sent by email');
    check(substr_count($artistView,'class="reply-photo"')===3, 'The artist sees every photo in the commission conversation');
    check(count(reply_photos_for($otherId,'commission',[$lineId]))===0 && count(reply_photos_for($otherId,'message',[(int)$photoLine['id']]))===0, 'Another studio finds none of these photos');
    foreach ($madeFiles as $made) @unlink($made);
    exec('rm -rf '.escapeshellarg($mediaRoot));
    echo "All message thread checks passed.\n";
} finally {
    $server->exec("DROP DATABASE IF EXISTS `$database`");
}
