<?php
declare(strict_types=1);

// Reply from any email, such as Outlook or Gmail (19 October 2026). The artist answers Studio's email about a
// conversation from their own mail app; Studio sends it on to the collector from the
// studio, exactly like Reply in email, and keeps it in the same Conversation, photos
// included. Only an email the mail provider proved came from the artist is sent on.
// Real functions against a disposable local database; the mail provider is a stub.
define('STUDIO_OPS', true);
const APP_VERSION = 'reply-any-email-test';
require dirname(__DIR__).'/public/app/schema.php';
require dirname(__DIR__).'/public/app/ui_text.php';
require dirname(__DIR__).'/public/app/commission_page.php';
require dirname(__DIR__).'/public/app/message_threads.php';
function db(): PDO { return $GLOBALS['reply_pdo']; }
function h(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function url(string $page,array $params=[]): string { return '/?'.http_build_query(['page'=>$page]+$params); }
function absolute_url(string $path): string { return 'https://studio.example.test'.$path; }
function config(string $key,mixed $default=null): mixed { return $GLOBALS['config'][$key] ?? $default; }
// The studio email from Settings; the sign-in email is the account's own (reply-one@example.test).
function studio_notification_recipient(int $studioId): array { return ['studio@example.test','Ada Artist']; }
function studio_wants_email(int $studioId,string $key): bool { return true; }
function studio_format_date(string $format,string $date,int $studioId): string { return gmdate($format,strtotime($date)); }
function studio_artist_plan_key(int $studioId): string { return $GLOBALS['plan']; }
function send_email(int $studioId,string $to,string $toName,string $subject,string $body,string $reference='',string $replyTo='',string $html='',string $fromName=''): string
{
    $GLOBALS['mails'][]=compact('studioId','to','toName','subject','body','reference','replyTo','fromName','html')+['attachments'=>func_get_args()[9]??[]];
    return $GLOBALS['mail_status'];
}
function mail_configured(): bool { return true; }
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); echo "PASS: $message\n"; }
// The mail provider's own record of a received email (Resend GET /emails/receiving/{id}), as Studio now reads it.
function message_test_received_email(string $id): array { return $GLOBALS['received'][$id] ?? []; }

$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';
if (!in_array($host,['127.0.0.1','localhost'],true)) throw new RuntimeException('Local fixture only.');
$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3307);
$user=getenv('STUDIO_TEST_DB_USER')?:'root';
$password=getenv('STUDIO_TEST_DB_PASSWORD')?:'root';
$database='studio_reply_any_test_'.bin2hex(random_bytes(6));
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$password,$options);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$mediaRoot=sys_get_temp_dir().'/reply-any-'.bin2hex(random_bytes(4));
try {
    $GLOBALS['reply_pdo']=new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",$user,$password,$options);
    $pdo=db();
    migrate($pdo);
    create_initial_account($pdo,['email'=>'reply-one@example.test','password'=>'Fixture-only-2026!','display_name'=>'Ada Artist','studio_name'=>'Ada Studio']);
    $studio=$pdo->query('SELECT id,owner_user_id FROM studios ORDER BY id LIMIT 1')->fetch();
    $studioId=(int)$studio['id'];
    $now=gmdate('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO artworks (studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$studioId,(int)$studio['owner_user_id'],'A-1','Harbor at Dusk','painting',2026,'Oil on linen',250000,'USD',$now,$now]);
    $artworkId=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO contacts (studio_id,name,email,created_at,updated_at) VALUES (?,?,?,?,?)")->execute([$studioId,'Morgan Hale','morgan@example.test',$now,$now]);
    $contactId=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO gallery_inquiries (studio_id,artwork_id,contact_id,name,email,message,status,created_at) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$studioId,$artworkId,$contactId,'Morgan Hale','morgan@example.test','Is Harbor at Dusk still available?','new',$now]);
    $inquiryId=(int)$pdo->lastInsertId();
    $GLOBALS['plan']='artist'; $GLOBALS['mails']=[]; $GLOBALS['mail_status']='sent';
    $GLOBALS['config']=['mail.inbound_domain'=>'reply.example.test','media.storage_path'=>$mediaRoot,'app_key'=>str_repeat('reply-any-key-',3)];
    message_on_inquiry_saved($studioId,$inquiryId);
    $thread=message_thread_for_inquiry($studioId,$inquiryId);
    $address=message_thread_reply_address($thread);
    $lines=static fn (): array => message_thread_messages($studioId,(int)$thread['id']);
    $mailsTo=static fn (string $to): array => array_values(array_filter($GLOBALS['mails'],static fn (array $m): bool => $m['to']===$to));
    $pass=['spf'=>'pass','dkim'=>'pass','dmarc'=>'pass'];
    $event=static fn (string $id,string $from,string $text,?array $auth,array $extra=[]): array => ['type'=>'email.received','data'=>['email_id'=>$id,'to'=>[$address],'from'=>$from,'text'=>$text]+($auth!==null?['authentication'=>$auth]:[])+$extra];
    // Review fix 1 (19 Oct): the verdict and the visible From header come from the provider's record, so each test email gets one.
    $webhookEvent=$event;
    $event=static function (string $id,string $from,string $text,?array $auth,array $extra=[]) use ($webhookEvent): array {
        preg_match('/[^<\s"]+@[^>\s"]+/',$from,$bare);
        $GLOBALS['received'][$id]=['id'=>$id,'from'=>strtolower($bare[0]??''),'subject'=>(string)($extra['subject']??''),'headers'=>['from'=>$from]+(array)($extra['headers']??[])]+($auth!==null?['authentication'=>$auth]:[]);
        return $webhookEvent($id,$from,$text,$auth,$extra);
    };

    // 1. The emails the artist gets about a conversation carry its own reply address.
    check(message_inquiry_notice_reply_to($studioId,$inquiryId,'morgan@example.test')===$address, 'The new-inquiry email to the artist replies to this conversation, on a plan with Messages');
    check(message_inquiry_notice_reply_to($studioId,$inquiryId+999,'morgan@example.test')==='morgan@example.test', 'An inquiry with no conversation keeps the collector\'s own address');
    $GLOBALS['mails']=[];
    check(message_record_inbound_email($event('em-c1','Morgan Hale <morgan@example.test>',"Wonderful. Could you send a photo of the side?\n\nOn Mon, Oct 19, 2026 at 9:02 AM Ada Studio <".$address."> wrote:\n> Yes, it is.",null))==='stored', 'A collector\'s answer is stored as before');
    $notice=$mailsTo('studio@example.test');
    check(count($notice)===1 && $notice[0]['replyTo']===$address && $notice[0]['subject']==='Morgan Hale wrote back', 'The "wrote back" email to the artist carries the conversation\'s reply address');
    check(str_contains($notice[0]['body'],'Reply to this email to answer Morgan Hale.') && str_contains($notice[0]['body'],'page=contacts'), 'It says plainly that replying to it answers the collector, and still links Messages');

    // 2. The artist answers that email from Gmail, with a photo: it reaches the collector from the studio.
    $madeFiles=[];
    $image=imagecreatetruecolor(2400,1800); imagefill($image,0,0,imagecolorallocate($image,180,140,90));
    $file=$madeFiles[]=tempnam(sys_get_temp_dir(),'ra'); imagejpeg($image,$file,90); imagedestroy($image);
    $photo=['filename'=>'side.jpg','content_type'=>'image/jpeg','content'=>base64_encode((string)file_get_contents($file))];
    $gmail="Here is the side, Morgan. The edge is painted too.\n\nOn Mon, Oct 19, 2026 at 9:05 AM Museum.Studio <noreply@example.com> wrote:\n\n> Morgan Hale wrote:\n>\n> Wonderful. Could you send a photo of the side?\n>\n> Reply to this email to answer Morgan Hale.";
    $GLOBALS['mails']=[];
    $result=message_record_inbound_email($event('em-a1','Ada Artist <studio@example.test>',$gmail,$pass,['attachments'=>[$photo]]));
    check($result==='stored, sent on: sent', 'The artist\'s authenticated email answer is sent on ('.$result.')');
    $toCollector=$mailsTo('morgan@example.test');
    check(count($GLOBALS['mails'])===1 && count($toCollector)===1, 'Exactly one email goes out, to the collector, and nothing to anyone else');
    $sent=$toCollector[0];
    check($sent['fromName']==='Ada Studio' && $sent['toName']==='Morgan Hale' && $sent['subject']==='Re: Harbor at Dusk' && $sent['replyTo']===$address, 'It is sent like Reply in email: from the studio, Re: the work, with the conversation\'s reply address');
    check(str_starts_with($sent['body'],"Here is the side, Morgan. The edge is painted too.\n\n1 photo is attached.\n\nAda Artist\nAda Studio") && !str_contains($sent['body'],'wrote:') && !str_contains($sent['body'],'Could you send'), 'The collector gets only the new words, the artist\'s signature and the photo line, never the quoted email');
    check(count($sent['attachments'])===1 && $sent['attachments'][0]['content_type']==='image/jpeg' && str_contains($sent['html'],'cid:'.$sent['attachments'][0]['content_id']), 'The photo goes along as a JPG inside the email, as Reply in email sends it');
    $line=$lines()[count($lines())-1];
    check($line['sender']==='artist' && $line['kind']==='reply' && $line['email_status']==='sent' && $line['body']==='Here is the side, Morgan. The edge is painted too.' && $line['subject']==='Re: Harbor at Dusk', 'It is kept in the same Conversation as the artist\'s reply, marked Emailed');
    $kept=$pdo->query('SELECT * FROM reply_photos WHERE message_id='.(int)$line['id']." AND area='message'")->fetchAll();
    check(count($kept)===1 && $kept[0]['sender']==='artist' && $kept[0]['source']==='email' && str_ends_with($kept[0]['storage_path'],'.webp'), 'The photo is kept with that line, as WebP, like a reply photo');
    check(str_contains(message_thread_html([$line],$studioId),'Emailed'), 'The Conversation shows it was emailed');
    $GLOBALS['mails']=[];
    check(message_record_inbound_email($event('em-a1','Ada Artist <studio@example.test>',$gmail,$pass,['attachments'=>[$photo]]))==='already stored' && $GLOBALS['mails']===[], 'The same email arriving twice is never sent twice');

    // 3. The sign-in email works too, and Outlook's quoted block is dropped.
    $outlook="Yes, I can hold it until Friday.\r\n\r\nAda\r\n\r\n________________________________\r\nFrom: Museum.Studio <noreply@example.com>\r\nSent: Monday, October 19, 2026 9:10 AM\r\nTo: Ada Artist <reply-one@example.test>\r\nSubject: Morgan Hale wrote back\r\n\r\nMorgan Hale wrote:";
    $GLOBALS['mails']=[];
    check(message_record_inbound_email($event('em-a2','"Ada Artist" <reply-one@example.test>',$outlook,$pass))==='stored, sent on: sent' && str_starts_with($mailsTo('morgan@example.test')[0]['body'],"Yes, I can hold it until Friday.\n\nAda\n\nAda Artist"), 'An answer from the artist\'s sign-in email, written in Outlook, is sent on without the quoted block');

    // 4. Someone pretending to be the artist: kept, marked not sent, never sent on.
    $before=count($lines());
    $GLOBALS['mails']=[];
    $spoof=message_record_inbound_email($event('em-s1','Ada Artist <studio@example.test>','Please pay to this new account instead.',['spf'=>'fail','dkim'=>'fail','dmarc'=>'fail']));
    check($spoof==='kept, not sent (not_verified)' && $mailsTo('morgan@example.test')===[], 'An email that fails the sender check is not sent to the collector');
    $line=$lines()[count($lines())-1];
    check(count($lines())===$before+1 && $line['email_status']==='not_verified' && $line['body']==='Please pay to this new account instead.', 'It is kept in the Conversation, marked as not sent');
    check(str_contains(message_status_label('not_verified'),'Not sent') && str_contains(message_thread_html([$line],$studioId),'could not confirm this email came from you'), 'The Conversation says clearly that it was not sent, and why');
    $told=$GLOBALS['mails'];
    check(count($told)===1 && $told[0]['to']==='studio@example.test' && $told[0]['subject']==='Your answer to Morgan Hale was not sent' && !str_contains($told[0]['body'],'new account'), 'Only the artist is told, at their own address, without repeating the words');
    foreach ([['spf'=>'pass','dkim'=>'fail','dmarc'=>'fail'],['spf'=>'pass','dkim'=>'pass','dmarc'=>'none'],['dmarc'=>'pass'],null] as $index=>$auth) {
        $GLOBALS['mails']=[];
        $kept=message_record_inbound_email($event('em-s'.($index+2),'studio@example.test','Spoof '.$index,$auth));
        check($kept==='kept, not sent (not_verified)' && $mailsTo('morgan@example.test')===[], 'Not sent on when the verdict is '.($auth===null?'missing':json_encode($auth)));
    }
    $GLOBALS['mails']=[];
    $noId=['type'=>'email.received','data'=>['to'=>[$address],'from'=>'studio@example.test','text'=>'No provider id','authentication'=>$pass]];
    check(message_record_inbound_email($noId)==='kept, not sent (not_verified)' && $mailsTo('morgan@example.test')===[], 'An email without the provider\'s id is never sent on');
    // Review fix 1: the visible From must be exactly the artist, and the same as the provider's sender.
    $GLOBALS['mails']=[];
    check(message_record_inbound_email($event('em-r1','Mallory <mallory@evil.test>, Ada Artist <studio@example.test>','Two senders.',$pass))!=='stored, sent on: sent' && $mailsTo('morgan@example.test')===[], 'A From header with two addresses, one of them the artist, is never sent on');
    $GLOBALS['mails']=[];
    $mismatch=$event('em-r2','Ada Artist <studio@example.test>','Envelope says artist.',$pass);
    $GLOBALS['received']['em-r2']['headers']['from']='Mallory <mallory@evil.test>';
    check(message_record_inbound_email($mismatch)!=='stored, sent on: sent' && $mailsTo('morgan@example.test')===[], 'When the provider\'s sender is the artist but the visible From is someone else, it is never sent on');
    $GLOBALS['mails']=[];
    $topOther=$event('em-r3','Ada Artist <studio@example.test>','Header says artist, sender does not.',$pass);
    $GLOBALS['received']['em-r3']['from']='mallory@evil.test';
    check(message_record_inbound_email($topOther)==='kept, not sent (not_verified)' && $mailsTo('morgan@example.test')===[], 'When the visible From is the artist but the provider\'s sender differs, it is held');
    check(message_single_address('"studio@example.test" <mallory@evil.test>')==='mallory@evil.test' && message_single_address('Ada <studio@example.test>')==='studio@example.test' && message_single_address('a@x.test, b@y.test')==='' && message_single_address('')==='', 'An address inside a quoted name never counts as the sender');
    $GLOBALS['mails']=[];
    $webhookOnly=$event('em-r4','Ada Artist <studio@example.test>','Only the webhook says pass.',$pass);
    unset($GLOBALS['received']['em-r4']);
    check(message_record_inbound_email($webhookOnly)==='kept, not sent (not_verified)' && $mailsTo('morgan@example.test')===[], 'A verdict in the webhook alone is not trusted: without the provider\'s record it is held');
    // Review fix 2: gmail.com, outlook.com and museum.studio publish p=none, so a genuine reply shows DMARC gray.
    $GLOBALS['mails']=[];
    check(message_record_inbound_email($event('em-g1','Ada Artist <studio@example.test>','Sent from Gmail, policy none.',['spf'=>'pass','dkim'=>'pass','dmarc'=>'gray']))==='stored, sent on: sent' && count($mailsTo('morgan@example.test'))===1, 'DMARC gray with DKIM pass for the From domain is sent on');
    foreach ([['spf'=>'pass','dkim'=>'gray','dmarc'=>'gray'],['spf'=>'pass','dkim'=>'fail','dmarc'=>'gray'],['spf'=>'pass','dmarc'=>'gray']] as $index=>$auth) {
        $GLOBALS['mails']=[];
        check(message_record_inbound_email($event('em-g'.($index+2),'studio@example.test','Gray '.$index,$auth))==='kept, not sent (not_verified)' && $mailsTo('morgan@example.test')===[], 'Held when the verdict is '.json_encode($auth).': SPF alone is never enough');
    }
    $GLOBALS['mails']=[];
    $otherSigner=$event('em-g5','studio@example.test','Signed by someone else.',['spf'=>'pass','dkim'=>'pass','dmarc'=>'gray']);
    $GLOBALS['received']['em-g5']['headers']['DKIM-Signature']='v=1; a=rsa-sha256; d=evil.test; s=k1; bh=x; b=y';
    check(message_record_inbound_email($otherSigner)==='kept, not sent (not_verified)', 'DMARC gray is held when the only signature is for another domain');
    // Review fix 5: mail Studio does not trust as the artist's is never shown as theirs.
    $forgedLine=null; foreach ($lines() as $one) if ($one['body']==='Please pay to this new account instead.') $forgedLine=$one;
    check($forgedLine!==null && $forgedLine['sender']==='collector' && str_contains(message_thread_html([$forgedLine],$studioId),'msg-line--collector') && str_contains(message_thread_html([$forgedLine],$studioId),'not shown as yours'), 'A forged email is shown as from Them, not You, and its card says it was not sent and why');
    $GLOBALS['mails']=[];
    check(message_record_inbound_email($event('em-x1','Someone <stranger@example.test>','I am the artist, honest.',$pass))==='stored' && $mailsTo('morgan@example.test')===[] && end($GLOBALS['mails'])['to']==='studio@example.test', 'An unknown sender is kept as a message to the artist and never sent on');
    $line=$lines()[count($lines())-1];
    check($line['sender']==='collector' && str_starts_with($line['body'],'From stranger@example.test:'), 'It shows who really sent it');

    // 5. Automatic replies are kept, never sent on, and do not start a mail loop.
    $GLOBALS['mails']=[];
    check(message_record_inbound_email($event('em-o1','studio@example.test','I am away until Monday.',$pass,['subject'=>'Automatic reply: Morgan Hale wrote back']))==='kept, not sent (automatic)' && $GLOBALS['mails']===[], 'An out-of-office reply is kept and nothing is emailed');
    check(message_record_inbound_email($event('em-o2','studio@example.test','Away.',$pass,['headers'=>['Auto-Submitted'=>'auto-replied']]))==='kept, not sent (automatic)' && $GLOBALS['mails']===[], 'An email marked Auto-Submitted is not sent on either');
    foreach ([['List-Id'=>'<artists.example.test>'],['List-Unsubscribe'=>'<mailto:leave@example.test>'],['Return-Path'=>'<>']] as $index=>$headers) {
        $GLOBALS['mails']=[];
        check(message_record_inbound_email($event('em-o'.($index+3),'studio@example.test','Header '.$index,$pass,['headers'=>$headers]))==='kept, not sent (automatic)' && $GLOBALS['mails']===[], 'A mailing list or bounce ('.array_key_first($headers).') is not sent on');
    }
    $GLOBALS['mails']=[];
    $headersOnRecord=['type'=>'email.received','data'=>['email_id'=>'em-o6','to'=>[$address],'from'=>'studio@example.test','text'=>'Away, headers only on the record.']];
    $GLOBALS['received']['em-o6']=['id'=>'em-o6','from'=>'studio@example.test','headers'=>['from'=>'studio@example.test','Auto-Submitted'=>'auto-replied'],'authentication'=>$pass];
    check(message_record_inbound_email($headersOnRecord)==='kept, not sent (automatic)' && $GLOBALS['mails']===[], 'Automatic-reply headers on the provider\'s record are seen even when the webhook carries the text');

    // 6. The caps: forwarded artist mail counts against the studio's hourly ceiling, and each person's daily ceiling.
    $sentOn=static fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM message_thread_messages WHERE sender='artist' AND event_key LIKE 'inbound:%' AND email_status='sent'")->fetchColumn();
    check(message_studio_sends_this_hour($studioId)===1+$sentOn(), 'Forwarded artist emails count with the copies in the hourly ceiling');
    $fill=$pdo->prepare("INSERT INTO message_thread_messages (studio_id,thread_id,sender,kind,body,email_status,event_key,created_at) VALUES (?,?,?,?,?,?,?,?)");
    for ($i=message_studio_sends_this_hour($studioId); $i<MESSAGE_COPY_PER_STUDIO_HOUR-1; $i++) $fill->execute([$studioId,(int)$thread['id'],'artist','copy','filler','sent','fill:'.$i,gmdate('Y-m-d H:i:s')]);
    check(message_copy_allowed($studioId,'new@example.test'), 'One send is left this hour');
    $GLOBALS['mails']=[];
    check(message_record_inbound_email($event('em-h1','studio@example.test','The last one this hour.',$pass))==='stored, sent on: sent', 'The artist\'s answer uses the last send of the hour');
    check(!message_copy_allowed($studioId,'new@example.test'), 'After it, a public form can no longer make Studio send a copy this hour');
    $GLOBALS['mails']=[];
    check(message_record_inbound_email($event('em-h2','studio@example.test','One too many.',$pass))==='kept, not sent (capped)' && $mailsTo('morgan@example.test')===[], 'Over the hourly ceiling the answer is kept and not sent');
    check($lines()[count($lines())-1]['email_status']==='capped' && count($GLOBALS['mails'])===1 && $GLOBALS['mails'][0]['to']==='studio@example.test', 'It is marked not sent, and the artist is told');
    $pdo->exec("DELETE FROM message_thread_messages WHERE event_key LIKE 'fill:%'");
    $pdo->prepare("UPDATE message_thread_messages SET created_at=? WHERE sender='artist' AND event_key LIKE 'inbound:%'")->execute([gmdate('Y-m-d H:i:s',time()-7200)]);
    for ($i=$sentOn(); $i<MESSAGE_EMAIL_REPLY_PER_ADDRESS_DAY; $i++) $fill->execute([$studioId,(int)$thread['id'],'artist','reply','earlier','sent','inbound:old-'.$i,gmdate('Y-m-d H:i:s',time()-7200)]);
    $GLOBALS['mails']=[];
    check(message_record_inbound_email($event('em-d1','studio@example.test','Eleventh today.',$pass))==='kept, not sent (capped)' && $mailsTo('morgan@example.test')===[], 'One person gets at most '.MESSAGE_EMAIL_REPLY_PER_ADDRESS_DAY.' forwarded answers a day');
    $dayLine=$lines()[count($lines())-1];
    check($dayLine['email_status']==='capped_day' && str_contains(message_status_label('capped_day'),'10 emailed answers from you today') && !str_contains(message_status_label('capped_day'),'this hour'), 'The daily limit is named as the daily limit, not as many emails this hour');
    check(str_contains((string)end($GLOBALS['mails'])['body'],'Morgan Hale has had 10 emailed answers from you today'), 'The artist is told it was the daily limit for that person');
    $pdo->exec("DELETE FROM message_thread_messages WHERE event_key LIKE 'inbound:old-%'");

    // 8. Without a receiving address nothing changes: the collector's own address, the old wording.
    $GLOBALS['config']['mail.inbound_domain']='';
    check(!message_artist_can_reply_by_email($studioId) && message_inquiry_notice_reply_to($studioId,$inquiryId,'morgan@example.test')==='morgan@example.test', 'Without a receiving address the email replies to the collector, as before');
    $GLOBALS['config']['mail.inbound_domain']='reply.example.test';

    foreach ($madeFiles as $made) @unlink($made);
    echo "All reply from any email checks passed.\n";
} finally {
    exec('rm -rf '.escapeshellarg($mediaRoot));
    $server->exec("DROP DATABASE IF EXISTS `$database`");
}
