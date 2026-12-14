<?php
declare(strict_types=1);

// The commission journal (issue #693): the buyer's private page of updates, the
// artist's Add an update box, and the commission conversation as a normal email
// thread. Real functions against a disposable local database; mail is a stub.
// Every backend rule in the issue has a check here.
ob_start(); // Headers are checked in commission_journal_contract_test.php; here they must not warn.
define('STUDIO_OPS', true);
const APP_VERSION = 'commission-journal-test';
require dirname(__DIR__).'/public/app/schema.php';
require dirname(__DIR__).'/public/app/ui_text.php';
require dirname(__DIR__).'/public/app/commission_page.php';
require dirname(__DIR__).'/public/app/message_threads.php';
require dirname(__DIR__).'/public/app/microsite_data.php';
require dirname(__DIR__).'/public/app/microsite_design.php';
function db(): PDO { return $GLOBALS['journal_pdo']; }
function h(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function url(string $page,array $params=[]): string { return '/?'.http_build_query(['page'=>$page]+$params); }
function absolute_url(string $path): string { return 'https://studio.example.test'.$path; }
function asset_url(string $path): string { return '/'.$path; }
function config(string $key,mixed $default=null): mixed { return $GLOBALS['config'][$key] ?? $default; }
function csrf_field(): string { return '<input type="hidden" name="csrf_token" value="fixture">'; }
function icon(string $name): string { return '<svg class="icon"></svg>'; }
function current_user(): ?array { return $GLOBALS['viewer'] ?? null; }
function studio_setting(int $studioId,string $key,mixed $default=null): mixed { return $GLOBALS['settings'][$studioId][$key] ?? $default; }
function studio_artist_plan_key(int $studioId): string { return $GLOBALS['plans'][$studioId] ?? 'artist'; }
function studio_notification_recipient(int $studioId): array { return ['artist@example.test','Alex Rowan']; }
function studio_wants_email(int $studioId,string $key): bool { return true; }
function microsite_install_host(): string { return 'alexrowan.example.test'; }
function send_email(int $studioId,string $to,string $toName,string $subject,string $body,string $reference='',string $replyTo='',string $html='',string $fromName='',array $attachments=[]): string
{
    $GLOBALS['mails'][]=compact('studioId','to','toName','subject','body','reference','replyTo','html','fromName','attachments');
    return $GLOBALS['mail_status'];
}
function mail_configured(): bool { return true; }
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); echo "PASS: $message\n"; }
function refused(callable $action): string { try { $action(); } catch (InvalidArgumentException $error) { return $error->getMessage(); } return ''; }
/** The page as a visitor gets it: [status, html]. */
function journal_page(string $token,string $method='GET',array $post=[]): array
{
    $_SERVER['REQUEST_METHOD']=$method; $_GET=['page'=>'collector-commission','token'=>$token]; $_POST=$post;
    http_response_code(200);
    ob_start(); render_collector_commission(); $html=(string)ob_get_clean();
    $_SERVER['REQUEST_METHOD']='GET'; $_POST=[];
    return [(int)http_response_code(),$html];
}
/** A phone photo: a JPEG carrying a camera name and a GPS position in its EXIF block, as phones write it. */
function phone_photo(int $w,int $h,string &$made=null): string
{
    $image=imagecreatetruecolor($w,$h); imagefill($image,0,0,imagecolorallocate($image,120,150,110));
    imagefilledellipse($image,(int)($w/2),(int)($h/2),(int)($w/2),(int)($h/3),imagecolorallocate($image,190,70,60));
    ob_start(); imagejpeg($image,null,90); $jpeg=(string)ob_get_clean(); imagedestroy($image);
    $le16=static fn(int $v): string => pack('v',$v); $le32=static fn(int $v): string => pack('V',$v);
    $entry=static fn(int $tag,int $type,int $count,string $value) => $le16($tag).$le16($type).$le32($count).str_pad($value,4,"\0");
    $make="FixtureCam Pro\0";
    $tiff='II'.$le16(42).$le32(8);
    $gpsAt=8+2+2*12+4+strlen($make); $gpsAt+=$gpsAt%2;
    $tiff.=$le16(2).$entry(0x010F,2,strlen($make),$le32(38)).$entry(0x8825,4,1,$le32($gpsAt)).$le32(0).$make;
    $tiff=str_pad($tiff,$gpsAt,"\0");
    $latAt=$gpsAt+2+4*12+4; $lonAt=$latAt+24;
    $rational=static fn(array $parts): string => implode('',array_map(static fn(array $p): string => pack('VV',$p[0],$p[1]),$parts));
    $tiff.=$le16(4).$entry(0x0001,2,2,"N\0").$entry(0x0002,5,3,$le32($latAt)).$entry(0x0003,2,2,"W\0").$entry(0x0004,5,3,$le32($lonAt)).$le32(0)
        .$rational([[40,1],[42,1],[4632,100]]).$rational([[73,1],[56,1],[2108,100]]);
    $app1="Exif\0\0".$tiff;
    $bytes=substr($jpeg,0,2)."\xFF\xE1".pack('n',strlen($app1)+2).$app1.substr($jpeg,2);
    $made=tempnam(sys_get_temp_dir(),'cjp'); file_put_contents($made,$bytes);
    $GLOBALS['made_files'][]=$made;
    return $made;
}

$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';
if (!in_array($host,['127.0.0.1','localhost'],true)) throw new RuntimeException('Local fixture only.');
$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3307);
$user=getenv('STUDIO_TEST_DB_USER')?:'root';
$password=getenv('STUDIO_TEST_DB_PASSWORD')?:'root';
$database='studio_journal_test_'.bin2hex(random_bytes(6));
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$password,$options);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$mediaRoot=sys_get_temp_dir().'/commission-journal-'.bin2hex(random_bytes(4));
try {
    $GLOBALS['journal_pdo']=new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",$user,$password,$options);
    $pdo=db();
    $GLOBALS['config']=['mail.inbound_domain'=>'reply.example.test','media.storage_path'=>$mediaRoot,'app_key'=>str_repeat('journal-photo-key-',3)];
    $GLOBALS['mails']=[]; $GLOBALS['mail_status']='sent'; $GLOBALS['made_files']=[];

    // --- Database: additive and safe to run twice.
    migrate($pdo); migrate($pdo); apply_commission_journal_migration($pdo);
    check(count($pdo->query("SHOW TABLES LIKE 'commission_journal_%'")->fetchAll())===2, 'The migration adds the two journal tables and is safe to run twice');
    foreach (['kind','subject','email_status'] as $column) check(schema_column_exists($pdo,'commission_messages',$column), "The conversation gains the optional column {$column}");
    create_initial_account($pdo,['email'=>'journal-one@example.test','password'=>'Fixture-only-2026!','display_name'=>'Alex Rowan','studio_name'=>'Alex Rowan Studio']);
    create_initial_account($pdo,['email'=>'journal-two@example.test','password'=>'Fixture-only-2026!','display_name'=>'Other Artist','studio_name'=>'Other Studio']);
    $studios=$pdo->query('SELECT id,owner_user_id FROM studios ORDER BY id')->fetchAll();
    $studioId=(int)$studios[0]['id']; $otherId=(int)$studios[1]['id'];
    $GLOBALS['settings'][$studioId]=['studio_city'=>'Brooklyn','studio_region'=>'New York'];
    $now='2026-10-03 15:00:00';
    $commission=static function (int $studio,string $title,string $name,string $email,int $isSample=0) use ($pdo,$studios,$now): int {
        $owner=(int)$studios[$studio===(int)$studios[0]['id']?0:1]['owner_user_id'];
        $pdo->prepare("INSERT INTO artworks (studio_id,created_by_user_id,inventory_id,title,category,year_created,height,width,dimension_unit,medium_materials,price_minor,currency_code,is_sample,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$studio,$owner,'C-'.bin2hex(random_bytes(3)),$title,'Painting',2026,36,48,'in','Oil on canvas',900000,'USD',$isSample,$now,$now]);
        $artworkId=(int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO contacts (studio_id,name,email,created_at,updated_at) VALUES (?,?,?,?,?)')->execute([$studio,$name,$email,$now,$now]);
        $contactId=(int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO sales (studio_id,artwork_id,contact_id,sale_uuid,status,artwork_minor,currency_code,fulfillment_status,is_commission,private_note,created_at,updated_at) VALUES (?,?,?,UUID(),'unpaid',900000,'USD','not_started',1,'PRIVATE-NOTE-NEVER-SHOWN',?,?)")
            ->execute([$studio,$artworkId,$contactId,$now,$now]);
        return (int)$pdo->lastInsertId();
    };
    $saleId=$commission($studioId,'Morning Field','Clara Ellis','clara@example.test');
    $sale=commission_find_sale($studioId,$saleId);
    $thread=commission_thread($studioId,$saleId);
    $token=(string)$thread['public_token'];
    $layoutRefused=false; try { $pdo->prepare("INSERT INTO commission_journal_entries (studio_id,sale_id,body,layout,publish_key,created_at) VALUES (?,?,?,?,?,?)")->execute([$studioId,$saleId,'x','Side by side',str_repeat('0',32),$now]); } catch (PDOException) { $layoutRefused=true; }
    check($layoutRefused, 'The layout is stored as a code: English words are refused by the database');

    $replyFiles=static fn (): int => count(glob($mediaRoot.'/'.$studioId.'/replies/*') ?: []);
    $entryRows=static fn (): int => (int)$pdo->query('SELECT COUNT(*) FROM commission_journal_entries')->fetchColumn();
    $photoRows=static fn (): int => (int)$pdo->query('SELECT COUNT(*) FROM commission_journal_photos')->fetchColumn();
    $publish=static fn (string $words,string $layout='side_by_side',array $files=[],?string $key=null,?array $forSale=null) => commission_journal_publish($studioId,$forSale ?? $sale,$thread,$words,$layout,$key ?? commission_journal_new_key(),['files'=>array_map(static fn (string $f): array => ['tmp_name'=>$f],$files),'work'=>[]]);

    // --- Before the first update: the intro and one quiet line.
    [$status,$html]=journal_page($token);
    check($status===200 && str_contains($html,'A commission for Clara Ellis') && str_contains($html,'<h1>Morning Field</h1>') && str_contains($html,'36 × 48 in · Oil on canvas'), 'The journal opens with the buyer, the title, then size and medium');
    check(str_contains($html,'Updates from Alex Rowan will appear here.') && !str_contains($html,'cj-entry'), 'Before the first update the journal says, quietly, that updates will appear');

    // --- Words only.
    $GLOBALS['mails']=[];
    $first=$publish("We agreed on Morning Field today.\nThe canvas is stretched and primed.");
    $mail=$GLOBALS['mails'][0] ?? [];
    check($first['status']==='sent' && !$first['duplicate'] && count($GLOBALS['mails'])===1, 'Publishing puts the update on the journal and sends one email');
    check($mail['subject']==='New update on your commission · Morning Field' && $mail['to']==='clara@example.test' && $mail['fromName']==='Alex Rowan Studio', 'The email is from the studio, titled with the work');
    check($mail['replyTo']==='c-'.$token.'@reply.example.test' && $mail['reference']==='commission:'.$saleId, 'Its reply address is the commission thread\'s own, so a reply lands in the artist\'s thread');
    check(str_contains($mail['html'],'https://studio.example.test/?page=collector-commission&amp;token='.$token.'#update-'.$first['entry_id']) && substr_count($mail['html'],'<a href=')===1 && str_contains($mail['body'],'See the update: https://'), 'The email has one button, to the journal');
    $line=$pdo->query('SELECT * FROM commission_messages WHERE id=(SELECT message_id FROM commission_journal_entries WHERE id='.$first['entry_id'].')')->fetch();
    check(is_array($line) && $line['kind']==='journal' && $line['sender']==='artist' && $line['email_status']==='sent' && $line['subject']===$mail['subject'], 'The email is kept in the artist\'s thread like any other sent email');

    // --- Limits, on the server.
    $before=[$entryRows(),count($GLOBALS['mails'])];
    check($publish(str_repeat('é',1000))['status']==='sent', 'An update of exactly 1,000 characters is published (accents count as one)');
    check(refused(static fn () => $publish(str_repeat('a',1001)))==='Keep an update to 1,000 characters. This one has 1,001.', 'The 1,001st character is refused with one plain line');
    check(refused(static fn () => $publish(str_repeat("a\r\n",333).'ab'))==='', 'A line break counts as one character, as the box shows it');
    check($entryRows()===$before[0]+2 && count($GLOBALS['mails'])===$before[1]+2, 'The refused update kept nothing and emailed no one');
    $five=array_map(static fn (): string => phone_photo(400,300),range(1,5));
    $filesBefore=$replyFiles();
    check(refused(static fn () => $publish('Five',  'side_by_side',$five))==='Add up to 4 photos to one update.', 'The 5th photo is refused');
    check(refused(static fn () => commission_journal_publish($studioId,$sale,$thread,'Four and one','side_by_side',commission_journal_new_key(),['files'=>array_map(static fn (string $f): array => ['tmp_name'=>$f],array_slice($five,0,4)),'work'=>[99]]))==='Add up to 4 photos to one update.', 'Four photos and one of the work\'s photos is also too many');
    check($replyFiles()===$filesBefore && $photoRows()===0, 'Refused photos are never stored');
    check(refused(static fn () => $publish('   '))==='Write a few words or add a photo first.', 'An empty update is refused');
    check(refused(static fn () => $publish('x','grid'))==='Choose Side by side or One under another.', 'Only the two layouts exist');
    check(refused(static fn () => $publish('x','side_by_side',[],'not-a-key'))!=='', 'A form without its one-time key is refused');
    $text=tempnam(sys_get_temp_dir(),'cjt'); file_put_contents($text,'not a photo'); $GLOBALS['made_files'][]=$text;
    check(refused(static fn () => $publish('Half','side_by_side',[phone_photo(800,600),$text]))==='That file is not a photo Studio can use. Choose a JPG, PNG or WebP photo.', 'A file that is not a photo is refused');
    check($replyFiles()===$filesBefore && $photoRows()===0 && !$pdo->query("SELECT COUNT(*) FROM commission_journal_entries WHERE body='Half'")->fetchColumn(), 'A failed photo never leaves half an update: all photos are saved or none');

    // --- Four photos side by side, portrait and landscape, as phones take them. Location and camera data are stripped.
    $portrait=phone_photo(1500,2000); $landscape=phone_photo(2400,1800);
    $source=@exif_read_data($portrait);
    check(isset($source['GPSLatitude']) && ($source['Make'] ?? '')==='FixtureCam Pro', 'The test photo carries a GPS position and a camera name, like a phone photo');
    $GLOBALS['mails']=[];
    $four=$publish("The darker reds went in this week.\n\nI stopped them before the bottom edge.",'side_by_side',[$landscape,$portrait,$landscape,$portrait]);
    $kept=$pdo->query('SELECT * FROM commission_journal_photos WHERE entry_id='.$four['entry_id'].' ORDER BY sort_order')->fetchAll();
    check(count($kept)===4 && (int)$kept[0]['pixel_width']===1600 && (int)$kept[0]['pixel_height']===1200 && (int)$kept[1]['pixel_width']===1200 && (int)$kept[1]['pixel_height']===1600, 'Each photo keeps its own shape, resized to 1600 px on the long side');
    foreach ($kept as $photo) {
        $file=media_absolute_path((string)$photo['storage_path']);
        $bytes=(string)file_get_contents($file);
        check(str_starts_with((string)$photo['storage_path'],'private/'.$studioId.'/replies/') && (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes)==='image/webp' && !str_contains($file,'/public/'), 'Studio keeps only a WebP, in the private folder, never the public one');
        check(!str_contains($bytes,'FixtureCam') && !str_contains($bytes,'Exif') && !str_contains($bytes,'GPS') && commission_journal_photo_is_clean((string)$photo['storage_path']), 'GPS position and camera name are stripped from the stored photo');
        if (class_exists('Imagick')) check(((new Imagick($file))->getImageProperties('exif:*'))===[], 'Imagick finds no EXIF in the stored photo');
    }
    $sent=$GLOBALS['mails'][0];
    $jpg=(string)base64_decode($sent['attachments'][0]['content'],true);
    $emailed=@exif_read_data('data://image/jpeg;base64,'.base64_encode($jpg));
    check(count($sent['attachments'])===1 && !isset($emailed['GPSLatitude']) && !isset($emailed['Make']) && !str_contains($jpg,'FixtureCam') && str_contains($sent['html'],'cid:'.$sent['attachments'][0]['content_id']), 'The email carries the first photo only, as a JPG with no location or camera data');
    check(!in_array((string)file_get_contents($portrait),array_map(static fn (array $a): string => (string)base64_decode($a['content']),$sent['attachments']),true), 'The artist\'s full-size original is never sent');

    // --- Two portrait photos side by side; one under another; words only.
    $two=$publish('Two portrait photos.','side_by_side',[$portrait,$portrait]);
    $stacked=$publish('It is finished.','stacked',[$portrait,$landscape]);
    check((string)$pdo->query('SELECT layout FROM commission_journal_entries WHERE id='.$stacked['entry_id'])->fetchColumn()==='stacked', 'The layout is kept as a code');

    // --- Publishing twice makes one update and one email.
    $key=commission_journal_new_key(); $GLOBALS['mails']=[]; $before=$entryRows();
    $once=$publish('Signed and varnished.','side_by_side',[$landscape],$key);
    $twice=$publish('Signed and varnished.','side_by_side',[$landscape],$key);
    check($entryRows()===$before+1 && count($GLOBALS['mails'])===1 && $twice['duplicate'] && $twice['entry_id']===$once['entry_id'], 'Double publish (double click, retry, back button) makes one update and one email');
    check(commission_journal_flash($twice['status'],true,'Clara Ellis')[1]==='This update was already published. It was not published or emailed twice.', 'The second press says so plainly');
    check($photoRows()===4+2+2+1, 'The second press stored no extra photos');

    // --- If the email fails, the update stays and the artist sees plainly that the buyer was not told.
    $GLOBALS['mail_status']='failed'; $GLOBALS['mails']=[];
    $failed=$publish('The email will fail for this one.');
    $GLOBALS['mail_status']='sent';
    $flash=commission_journal_flash($failed['status'],false,'Clara Ellis');
    check($failed['status']==='failed' && $entryRows()===$before+2 && $flash[0]==='error' && str_contains($flash[1],'Published, but Clara Ellis was not told'), 'A failed email leaves the update published and says plainly the buyer was not told');
    $sectionHtml=commission_journal_section($studioId,$sale,$thread,false);
    check(str_contains($sectionHtml,'Clara Ellis was not told by email'), 'The published list also says that buyer was not told');

    // --- A sample commission never emails anyone.
    $sampleId=$commission($studioId,'Sample Field','Sam Sample','sample@example.test',1);
    $sampleSale=commission_find_sale($studioId,$sampleId);
    $GLOBALS['mails']=[];
    $sampleResult=commission_journal_publish($studioId,$sampleSale,commission_thread($studioId,$sampleId),'Sample words','side_by_side',commission_journal_new_key(),['files'=>[],'work'=>[]]);
    check($GLOBALS['mails']===[] && $sampleResult['status']==='sample', 'A sample commission never emails anyone');

    // --- The journal: newest on top, never cropped, no extras.
    [$status,$html]=journal_page($token);
    preg_match_all('/id="update-(\d+)"/',$html,$order);
    $ids=array_map('intval',$order[1]);
    $sorted=$ids; rsort($sorted);
    check($status===200 && count($ids)===8 && $ids===$sorted, 'Updates are shown newest on top');
    check(str_contains($html,'<p>The darker reds went in this week.</p><p>I stopped them before the bottom edge.</p>') && str_contains($html,'We agreed on Morning Field today.<br>'), 'Words keep their paragraphs and line breaks, as plain text');
    $entry=static function (int $id) use ($html): string { preg_match('/<article class="cj-entry" id="update-'.$id.'">.*?<\/article>/s',$html,$m); return $m[0] ?? ''; };
    $fourHtml=$entry($four['entry_id']);
    check(substr_count($fourHtml,'<div class="cj-row">')===2 && substr_count($fourHtml,'style="flex:1.3333"')===2 && substr_count($fourHtml,'style="flex:0.7500"')===2, '4 photos make 2 rows of 2, each photo sized by its own shape so a row has one height');
    check(substr_count($entry($two['entry_id']),'style="flex:0.7500"')===2 && substr_count($entry($two['entry_id']),'<div class="cj-row">')===1, '2 portrait photos sit side by side in one row');
    check(str_contains($entry($stacked['entry_id']),'<div class="cj-stack">') && !str_contains($entry($stacked['entry_id']),'cj-row'), 'One under another puts each photo full width');
    check(!str_contains($entry($first['entry_id']),'<img'), 'A words-only update has no photos');
    $three=commission_journal_photos_html([['id'=>1,'pixel_width'=>1600,'pixel_height'=>1200,'created_at'=>$now,'storage_path'=>'x'],['id'=>2,'pixel_width'=>1200,'pixel_height'=>1600,'created_at'=>$now,'storage_path'=>'x'],['id'=>3,'pixel_width'=>1200,'pixel_height'=>1600,'created_at'=>$now,'storage_path'=>'x']],'side_by_side',static fn (array $p): string => '/p'.$p['id'],'T');
    check(substr_count($three,'<div class="cj-row">')===2 && preg_match('/<div class="cj-row"><figure style="flex:0\.7500"><img src="\/p3"/',$three)===1, '3 photos make a row of 2, then the third alone at full width');
    $css=(string)file_get_contents(dirname(__DIR__).'/public/assets/commission-journal.css');
    check(!str_contains($css,'object-fit') && !str_contains($css,'aspect-ratio') && str_contains($css,'.cj-row img,.cj-stack img{display:block;width:100%;height:auto'), 'Journal photos are never cropped');
    foreach (['PRIVATE-NOTE-NEVER-SHOWN','<form','<nav','Deposit','Balance','Progress','Paid','$','caption'] as $absent) check(!str_contains($html,$absent), 'The journal shows no '.$absent);
    check(str_contains($html,'This page is private. Only people with this link can see it.') && str_contains($html,'Alex Rowan Studio · Brooklyn, New York'), 'The private line and the studio\'s name and place close the page');
    check(!str_contains($html,'.webp') && !str_contains($html,$mediaRoot) && str_contains($html,'page=commission-journal-photo&amp;token='.$token), 'Photos are addressed only through the buyer\'s link, never by file');

    // --- The artist's own website look, light version only.
    microsite_ensure_schema($pdo);
    $draft=microsite_default_draft(['artist_name'=>'Alex Rowan']);
    $draft['settings']['palette']='black'; $draft['settings']['heading_font']='Newsreader'; $draft['settings']['body_font']='DM Sans'; $draft['settings']['name_font']='Jost';
    $pdo->prepare('INSERT INTO microsite_sites (studio_id,slug,revision,draft_json,published_json,published_at,is_online,created_at,updated_at) VALUES (?,?,?,?,?,?,1,?,?)')->execute([$studioId,'alexrowan',1,json_encode($draft),json_encode($draft),$now,$now,$now]);
    [, $html]=journal_page($token);
    check(str_contains($html,'--gallery-background:#ffffff') && str_contains($html,'--gallery-text:#171716') && !str_contains($html,'#111111'), 'A dark website design gives the journal its light version, never black');
    check(str_contains($html,'--gallery-heading:Newsreader') && str_contains($html,'--gallery-body:DM Sans') && str_contains($html,'--artist-name-font:Jost') && str_contains($html,'family=Newsreader'), 'The journal uses the fonts of the artist\'s own website design');
    check(str_contains($html,'<span>alexrowan.example.test</span>') && str_contains($html,'<p class="cj-name">Alex Rowan</p>'), 'Header and footer show the artist\'s name and web address');

    // --- Wrong token 404, missing sale 404, Free 404.
    check(journal_page('nothex')[0]===404 && journal_page(str_repeat('a',48))[0]===404, 'A wrong token is not found');
    $gone=$commission($studioId,'Gone','Gina Gone','gina@example.test');
    $goneToken=(string)commission_thread($studioId,$gone)['public_token'];
    $pdo->exec('UPDATE sales SET is_commission=0 WHERE id='.$gone);
    check(journal_page($goneToken)[0]===404, 'A sale that is no longer a commission is not found');

    // --- A POST to the journal changes nothing.
    $snapshot=static fn (): string => md5(json_encode([
        $pdo->query('SELECT * FROM commission_messages ORDER BY id')->fetchAll(), $pdo->query('SELECT * FROM commission_journal_entries ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM commission_journal_photos ORDER BY id')->fetchAll(), $pdo->query('SELECT * FROM commission_threads ORDER BY id')->fetchAll(), count($GLOBALS['mails']),
    ]));
    $GLOBALS['mails']=[]; $before=$snapshot();
    [$status,$html]=journal_page($token,'POST',['message'=>'Hello from the old page','website'=>'','csrf_token'=>'fixture']);
    check($status===405 && $snapshot()===$before && !str_contains($html,'Morning Field'), 'A POST to the journal is refused and changes nothing, not even when it was seen');

    // --- Photos: only through the buyer's link with the photo's own signature.
    $photo=$kept[0];
    $key=commission_journal_photo_signature($photo);
    check(commission_journal_photo_for_link($token,(int)$photo['id'],$key)!==null, 'The buyer\'s link opens its photo');
    check(commission_journal_photo_for_link($token,(int)$photo['id'],'forged')===null && commission_journal_photo_for_link(str_repeat('b',48),(int)$photo['id'],$key)===null, 'A wrong signature or a wrong link opens nothing');
    $otherSale=$commission($otherId,'Elsewhere','Ola Other','ola@example.test');
    $otherToken=(string)commission_thread($otherId,$otherSale)['public_token'];
    check(commission_journal_photo_for_link($otherToken,(int)$photo['id'],$key)===null && commission_journal_photo_for_link($goneToken,(int)$photo['id'],$key)===null, 'Another commission\'s link never opens this photo');

    // --- Delete asks first, then the update is gone from the journal with its photo files.
    $section=commission_journal_section($studioId,$sale,$thread,false);
    $date=gmdate('F j, Y');
    preg_match('/<form id="journal-delete-'.$stacked['entry_id'].'"[^>]*>/',$section,$form);
    check(isset($form[0]) && str_contains($form[0],'data-destructive="delete"') && str_contains($form[0],'data-alert-title="Delete the update from '.$date.'?"'), 'Delete asks first, naming the update by its date');
    check(str_contains($form[0],'disappears from Clara Ellis&#039;s journal page') && str_contains($form[0],'This cannot be undone.') && str_contains($form[0],'data-alert-action="Delete update"'), 'The question says it disappears from the buyer\'s page and that this cannot be undone');
    check(str_contains($section,'>See the journal</a>') && str_contains($section,'>Delete update</button>') && !str_contains($section,'Edit'), 'Each update has ••• with See the journal and Delete update, and no editing');
    $stackedFiles=array_map(static fn (array $p): string => media_absolute_path((string)$p['storage_path']),$pdo->query('SELECT storage_path FROM commission_journal_photos WHERE entry_id='.$stacked['entry_id'])->fetchAll());
    check(commission_journal_delete($otherId,$saleId,$stacked['entry_id'])===false, 'Another studio cannot delete it');
    check(commission_journal_delete($studioId,$saleId,$stacked['entry_id']) && !array_filter($stackedFiles,'is_file') && commission_journal_delete($studioId,$saleId,$stacked['entry_id'])===false, 'Deleting removes the update and its photo files, once');
    check(!str_contains(journal_page($token)[1],'id="update-'.$stacked['entry_id'].'"'), 'The deleted update is gone from the buyer\'s page');

    // --- The buyer's email reply lands in the thread.
    $GLOBALS['mails']=[];
    $stored=commission_record_inbound_email(['type'=>'email.received','data'=>['email_id'=>'em-journal-1','to'=>['c-'.$token.'@reply.example.test'],'from'=>'Clara Ellis <clara@example.test>','text'=>"It looks wonderful. Thank you!\n\nOn Fri, Oct 16, 2026 at 9:00 AM Alex Rowan Studio wrote:\n> New update"]]);
    $reply=$pdo->query("SELECT * FROM commission_messages WHERE sale_id=$saleId ORDER BY id DESC LIMIT 1")->fetch();
    check($stored==='stored' && $reply['sender']==='collector' && $reply['kind']==='reply' && $reply['body']==='It looks wonderful. Thank you!', 'The buyer\'s email reply lands in the thread, without the quoted email');
    check(count($GLOBALS['mails'])===1 && $GLOBALS['mails'][0]['to']==='artist@example.test', 'The artist is told about the reply');

    // --- The thread: a normal email thread in the Messages design, newest open, older folded.
    commission_add_message($studioId,$saleId,'collector','Written on the old page before the journal.');
    $pdo->exec("UPDATE commission_messages SET created_at='2026-10-01 09:00:00' WHERE body='Written on the old page before the journal.'");
    commission_log_event($studioId,$saleId,'Deposit received: $4,500.00, by Zelle.');
    ob_start(); render_commission_thread(commission_messages($studioId,$saleId),'artist','Clara Ellis',$studioId); $threadHtml=(string)ob_get_clean();
    check(str_starts_with($threadHtml,'<ol class="msg-thread">') && substr_count($threadHtml,'<details class="msg-card" open>')===1 && substr_count($threadHtml,'<details class="msg-card">')>=8, 'The commission conversation uses the Messages email cards, the newest email open even when an event came after it');
    ob_start(); render_commission_thread(array_values(array_filter(commission_messages($studioId,$saleId),static fn (array $l): bool => $l['sender']!=='system')),'artist','Clara Ellis',$studioId); $emailsOnly=(string)ob_get_clean();
    check(substr_count($emailsOnly,'<details class="msg-card" open>')===1 && strrpos($emailsOnly,' open>')>strrpos($emailsOnly,'<details class="msg-card">'), 'Only the newest email is open; older ones are folded to one line');
    check(str_contains($threadHtml,'Journal update') && str_contains($threadHtml,'<span class="msg-line-preview">New update on your commission · Morning Field</span>') && str_contains($threadHtml,'page=commission-journal-photo'), 'Each journal update email is in the thread, with the photo it carried');
    check(str_contains($threadHtml,'Written on the old page before the journal.') && str_contains($threadHtml,'It looks wonderful. Thank you!') && str_contains($threadHtml,'msg-line--system'), 'Messages that already existed, the buyer\'s emailed replies and the dated events all still show');
    check(str_contains($threadHtml,'Kept here, the email could not be sent'), 'An email that failed says so in the thread');
    $messagesHtml=message_thread_html([['id'=>0,'sender'=>'artist','kind'=>'reply','body'=>'One','body_html'=>'','email_status'=>'sent','created_at'=>$now],['id'=>0,'sender'=>'collector','kind'=>'reply','body'=>'Two','body_html'=>'','email_status'=>null,'created_at'=>$now]],$studioId);
    check(str_starts_with($messagesHtml,'<ol class="msg-thread">') && substr_count($messagesHtml,'<details class="msg-card" open>')===1 && substr_count($messagesHtml,'<details class="msg-card">')===1, 'Messages uses the same cards: the newest open, the older folded');

    // --- The Add an update box.
    check(str_contains($section,'maxlength="1000"') && str_contains($section,'data-journal-count') && substr_count($section,'name="journal_layout"')===2 && str_contains($section,'value="side_by_side" checked') && str_contains($section,'>Side by side</span>') && str_contains($section,'>One under another</span>'), 'Add an update has words up to 1,000, a counter and the two-layout control, Side by side first');
    check(str_contains($section,'data-reply-photos-toggle') && str_contains($section,'data-reply-photos ') && str_contains($section,'>Publish</button>') && preg_match('/name="journal_key" value="[a-f0-9]{32}"/',$section)===1, 'It uses the reply photo button, one Publish button and a one-time key');

    foreach ($GLOBALS['made_files'] as $made) @unlink($made);
    exec('rm -rf '.escapeshellarg($mediaRoot));
    echo "All commission journal checks passed.\n";
} finally {
    $server->exec("DROP DATABASE IF EXISTS `$database`");
    if (is_dir($mediaRoot)) exec('rm -rf '.escapeshellarg($mediaRoot));
    ob_end_flush();
}
