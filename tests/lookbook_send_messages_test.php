<?php
declare(strict_types=1);

// Issue #710 (owner decision, 17 October 2026): Lookbooks Send it and
// Sales Write to them send from Studio, so answers land in Messages.
// The real app against a disposable local database. Mail stays unconnected,
// so every email attempt is the one row Studio writes to email_log.
ob_start();
$root = dirname(__DIR__);
$configPath = $root.'/public/app/config.local.php';
if (is_file($configPath)) throw new RuntimeException('A clean checkout is required.');
$host = getenv('STUDIO_TEST_DB_HOST') ?: '127.0.0.1';
if (!in_array($host, ['127.0.0.1','localhost'], true)) throw new RuntimeException('Local fixture only.');
$port = (int)(getenv('STUDIO_TEST_DB_PORT') ?: 3307);
$dbUser = getenv('STUDIO_TEST_DB_USER') ?: 'root';
$password = getenv('STUDIO_TEST_DB_PASSWORD') ?: 'root';
$database = 'studio_lookbook_send_'.bin2hex(random_bytes(6));
$server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $dbUser, $password, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$fixture = ['installed'=>true,'mail'=>['builtin'=>false],'app_key'=>bin2hex(random_bytes(32)),'database'=>['host'=>$host,'port'=>$port,'name'=>$database,'user'=>$dbUser,'password'=>$password]];
file_put_contents($configPath, '<?php return '.var_export($fixture, true).';');
register_shutdown_function(static function() use ($configPath,$database,$server): void {
    if (is_file($configPath) && (require $configPath)['database']['name'] === $database) unlink($configPath);
    $server->exec("DROP DATABASE IF EXISTS `$database`");
});
require $root.'/public/app/bootstrap.php';
function render_app_start(mixed ...$args): void {}
function render_app_end(): void {}
function asset_url(string $path): string { return './'.$path; }
function decimal_display(mixed $value): string { return $value === null ? '' : (string)$value; }
function icon(string $name): string { return ''; }
function render_flashes(): void {}
function check(bool $ok, string $label): void { if (!$ok) throw new RuntimeException($label); echo "PASS: $label\n"; }
function count_of(string $sql, array $params = []): int { $q = db()->prepare($sql); $q->execute($params); return (int)$q->fetchColumn(); }
function page(callable $render): string { ob_start(); $render(); return (string) ob_get_clean(); }

create_initial_account(db(), ['email'=>'lookbook-send@example.test','password'=>'Local-fixture-only-2026!','display_name'=>'Ada Artist','studio_name'=>'Ada Studio']);
$studio = db()->query('SELECT id,owner_user_id FROM studios LIMIT 1')->fetch();
$studioId = (int)$studio['id'];
$owner = ['id'=>(int)$studio['owner_user_id'],'studio_id'=>$studioId,'currency_code'=>'USD','studio_name'=>'Ada Studio','display_name'=>'Ada Artist','account_kind'=>'artist','role'=>'owner'];
db()->prepare("INSERT INTO contacts(studio_id,name,email,created_at,updated_at) VALUES(?,'Morgan Hale','morgan@example.test',NOW(),NOW())")->execute([$studioId]);
$morgan = (int)db()->lastInsertId();
db()->prepare("INSERT INTO artworks(studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,currency_code,record_status,created_at,updated_at) VALUES(?,?,'LB-1','Harbor at Dusk','Painting',2026,'Oil',250000,'USD','draft',NOW(),NOW())")->execute([$studioId,$owner['id']]);
$artworkId = (int)db()->lastInsertId();
$token = bin2hex(random_bytes(24));
db()->prepare("INSERT INTO lookbooks(studio_id,name,public_token,status,closing_line,created_at,updated_at) VALUES(?,'Autumn selection',?,'published','Happy to arrange a studio visit.',NOW(),NOW())")->execute([$studioId,$token]);
$bookId = (int)db()->lastInsertId();
db()->prepare('INSERT INTO lookbook_items(lookbook_id,artwork_id,sort_order,created_at) VALUES(?,?,0,NOW())')->execute([$bookId,$artworkId]);
$book = db()->query('SELECT * FROM lookbooks WHERE id='.$bookId)->fetch();
$_SERVER['REQUEST_METHOD']='GET';$_SERVER['HTTP_HOST']='localhost';$_SERVER['SCRIPT_NAME']='/index.php';
$link = lookbook_share_url($studioId,$token);

// 1. The Send it card: Send, the honest grey line, no mail program.
$_GET = ['id'=>$bookId,'tab'=>'share'];
$share = page(fn() => render_lookbooks_page($owner));
check((bool)preg_match('/id="lb-send"[^>]*>Send<\/button>/',$share) && str_contains($share,'name="module_action" value="send"'), 'Send it has a Send button that posts to Studio');
check(!str_contains($share,'mailto:') && !str_contains($share,'mail program') && !str_contains($share,'does not send email itself'), 'Send it has no mailto, no "mail program", no "does not send email itself"');
check(str_contains($share,h(lookbook_send_line())) && str_contains(lookbook_send_line(),'not connected'), 'Without a sending key the grey line says so honestly');
check(str_contains($share,'Copy the message') && str_contains($share,'Export as PDF'), 'Copy the message and the PDF card stay');
check(str_contains($share,h($link)) && str_contains($share,'name="lb_message"'), 'The message is prefilled with the lookbook link');

// 2. Send creates one Messages line and one email; the same form sent twice sends once.
$key = bin2hex(random_bytes(12));
$first = lookbook_send_email($studioId,$book,'Morgan@Example.test','Ada Studio, Autumn selection',"Hello Morgan,\n\nA few works for you:\n\n$link\n\nAda",$key);
$thread = db()->query('SELECT * FROM message_threads WHERE inquiry_id='.(int)$first['inquiry_id'])->fetch();
check($first['status']==='not_configured' && $first['name']==='Morgan Hale' && (int)$thread['contact_id']===$morgan, 'Send goes to the person chosen from People, through the Messages route');
check(count_of("SELECT COUNT(*) FROM message_thread_messages WHERE thread_id=? AND kind='lookbook' AND sender='artist'",[(int)$thread['id']])===1, 'Send keeps one line in their Messages conversation');
check(count_of('SELECT COUNT(*) FROM email_log WHERE reference=?',['message:'.(int)$thread['id']])===1, 'Send makes one email, from the studio');
$again = lookbook_send_email($studioId,$book,'morgan@example.test','Ada Studio, Autumn selection',"Hello Morgan,\n\nA few works for you:\n\n$link\n\nAda",$key);
check($again['status']==='duplicate' && count_of("SELECT COUNT(*) FROM message_thread_messages WHERE kind='lookbook'")===1 && count_of('SELECT COUNT(*) FROM email_log')===1, 'A double click sends nothing twice: still one line and one email');
check(count_of('SELECT COUNT(*) FROM contacts WHERE studio_id=?',[$studioId])===1 && count_of('SELECT COUNT(*) FROM gallery_inquiries WHERE studio_id=?',[$studioId])===1, 'No second person and no second conversation for the same person');

// 3. The thread shows it, with the reply box, in Messages.
$_GET = ['view'=>'messages','message_id'=>$first['inquiry_id']];
$messages = page(fn() => render_contacts_page($owner));
check(str_contains($messages,'A few works for you:') && str_contains($messages,'>Lookbook<'), 'Messages shows the lookbook email in their conversation');
check(str_contains($messages,'name="module_action" value="inquiry-reply"') && str_contains($messages,'name="inquiry_id" value="'.(int)$first['inquiry_id'].'"'), 'The reply box is there, for the same conversation');
check(!str_contains($messages,'<div class="inquiry-message"></div>') && str_contains($messages,'You wrote first'), 'A conversation the artist started has no empty inquiry box');
// Their answer by email lands in the same conversation, as in Messages today.
$GLOBALS['studio_ops_config']['mail']['inbound_domain'] = 'reply.example.test';
$stored = message_record_inbound_email(['type'=>'email.received','data'=>['email_id'=>'lb-answer-1','from'=>'Morgan Hale <morgan@example.test>','to'=>[message_thread_reply_address($thread)],'text'=>'Thank you, I love the harbor one.']]);
check($stored==='stored' && count_of("SELECT COUNT(*) FROM message_thread_messages WHERE thread_id=? AND sender='collector'",[(int)$thread['id']])===1 && count_of("SELECT COUNT(*) FROM gallery_inquiries WHERE id=? AND status='new'",[(int)$first['inquiry_id']])===1, 'Their answer comes back into the same Messages conversation, marked new');
unset($GLOBALS['studio_ops_config']['mail']['inbound_domain']);

// 4. An address not in People: the person is added, as an inquiry would add them.
$new = lookbook_send_email($studioId,$book,'new.collector@example.test','Ada Studio, Autumn selection',"Hello,\n\nFor you.",bin2hex(random_bytes(12)));
$person = db()->query("SELECT * FROM contacts WHERE email='new.collector@example.test'")->fetch();
check(is_array($person) && (string)$person['contact_type']==='interested' && (string)$person['source_text']==='Lookbook' && $new['status']==='not_configured', 'A new address becomes a person in People');
check(count_of('SELECT COUNT(*) FROM message_threads WHERE contact_id=? AND inquiry_id=?',[(int)$person['id'],$new['inquiry_id']])===1, 'The new person has a conversation in Messages');
$newLine = (string)db()->query("SELECT body FROM message_thread_messages m JOIN message_threads t ON t.id=m.thread_id WHERE t.contact_id=".(int)$person['id'])->fetchColumn();
check(str_contains($newLine,$link), 'When the artist took the link out of the words, the email still carries it');

// 5. The email the person gets: the Museum.Studio design, one button to the private link.
$html = lookbook_email_html($studioId,$book,"Hello Morgan,\n\nA few works for you:\n\n$link\n\nAda",$link);
check(str_contains($html,'>View the lookbook</a>') && substr_count($html,'href="'.htmlspecialchars($link,ENT_QUOTES|ENT_HTML5).'"')===1 && !str_contains($html,'{{'), 'The email has one button, View the lookbook, to the private link');
check(str_contains($html,'Ada Studio') && str_contains($html,'Autumn selection') && str_contains($html,'A few works for you:') && !str_contains($html,'mailto:'), 'The email carries the studio, the lookbook and the artist\'s words');
check(str_contains($html,'background:#f4f2ef') && str_contains($html,'Reply to this email to write to') && !str_contains($html,'#26231f') && !str_contains($html,'Museum.Studio') && stripos($html,'>Lookbook<')===false, 'The email is the light card, like the commission journal update: no dark bands, no Lookbook band');
[, , $journalHtml] = commission_journal_email_content(['artist'=>'Ada','studio'=>'Ada Studio','title'=>'T','buyer'=>'','words'=>'','link'=>'https://x.test/']);
$card = static fn(string $h): string => substr($h, (int)strpos($h,'</title>'), (int)strpos($h,'color:#6b665e">') - (int)strpos($h,'</title>'));
$button = 'style="display:inline-block;padding:13px 22px;border-radius:8px;background:#171716;color:#ffffff;font-size:15px;font-weight:600;text-decoration:none">';
check($card($html)!=='' && $card($html)===$card($journalHtml) && substr_count($html,$button)===1 && substr_count($journalHtml,$button)===1, 'The Lookbook email and the journal email come from the same card');
$_GET = ['id'=>$bookId,'tab'=>'share','email_preview'=>1];
check(page(fn() => render_lookbooks_page($owner))===lookbook_email_html($studioId,$book,lookbook_default_message($owner,$book,$link),$link), 'The email can be shown as a page to the signed-in artist');

// 6. Only a live link can be sent.
db()->prepare("UPDATE lookbooks SET status='draft' WHERE id=?")->execute([$bookId]);
$_GET = ['id'=>$bookId,'tab'=>'share'];
$off = page(fn() => render_lookbooks_page($owner));
check((bool)preg_match('/id="lb-send"[^>]* disabled>/',$off) && str_contains($off,'data-lb-send data-live="0"'), 'A lookbook whose link is off cannot be sent');
db()->prepare("UPDATE lookbooks SET status='published' WHERE id=?")->execute([$bookId]);

// 8. Sales, Write to them: the buyer's conversation in Messages, never mailto.
$modules = (string)file_get_contents($root.'/public/app/modules.php');
check(!str_contains($modules,"'mailto:'.\$sale['contact_email']") && !str_contains($modules,'lb-mailto'), 'No mailto is left in Sales Write to them or Lookbook Send it');
$button = sale_write_to_them(['contact_id'=>$morgan,'artwork_id'=>$artworkId]);
check(str_contains($button,'action="'.h(url('contacts',['view'=>'messages'])).'"') && str_contains($button,'value="conversation-open"') && str_contains($button,'Write to them') && !str_contains($button,'mailto:'), 'Write to them links to Messages');
// The thank you email started a thread for the sold work: Write to them gives it its place in Messages.
$thanks = message_thread_for_person($studioId,$morgan,$artworkId);
message_thread_add($studioId,(int)$thanks['id'],'artist','thanks','Thank you so much!','Thank you for Harbor at Dusk','not_configured','thanks:sale:1');
$sale = message_conversation_for_person($studioId,$morgan,$artworkId);
check((int)$sale['id']===(int)$thanks['id'] && (int)$sale['inquiry_id']>0, 'Write to them opens the thread for that sale');
check((int)message_conversation_for_person($studioId,$morgan,$artworkId)['inquiry_id']===(int)$sale['inquiry_id'], 'Opening it again opens the same conversation');
$_GET = ['view'=>'messages','message_id'=>$sale['inquiry_id']];
$saleView = page(fn() => render_contacts_page($owner));
check(str_contains($saleView,'Thank you so much!') && str_contains($saleView,'name="inquiry_id" value="'.(int)$sale['inquiry_id'].'"') && str_contains($saleView,'Harbor at Dusk'), 'The sale\'s conversation opens in Messages with the reply box');
try { message_conversation_for_person($studioId+999,$morgan); check(false,'Another studio opened this person'); } catch (InvalidArgumentException) { check(true,'Another studio cannot open this person\'s conversation'); }

echo "Lookbook Send and Write to them checks passed.\n";
ob_end_flush();
