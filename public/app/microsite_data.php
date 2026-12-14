<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__ . '/microsite_domains.php';
require_once __DIR__ . '/microsite_logo.php';
require_once __DIR__ . '/microsite_social.php';
require_once __DIR__ . '/microsite_images.php';

/** Internal data API: HTTP callers must obtain studio/actor IDs from the authenticated session. */
function microsite_ensure_schema(PDO $pdo): void
{
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $id=$mysql?'BIGINT UNSIGNED':'INTEGER';
    $auto=$mysql?'BIGINT UNSIGNED AUTO_INCREMENT':'INTEGER';
    $tail=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $json=$mysql?'MEDIUMTEXT':'TEXT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS microsite_sites (studio_id $id PRIMARY KEY, slug VARCHAR(63) NOT NULL UNIQUE, revision INTEGER NOT NULL, draft_json $json NOT NULL, published_json $json NULL, published_at VARCHAR(30) NULL, is_online INTEGER NOT NULL DEFAULT 0, created_at VARCHAR(30) NOT NULL, updated_at VARCHAR(30) NOT NULL)$tail");
    if($mysql&&function_exists('apply_versioned_migration')){
        // MySQL commits DDL independently. The ledger keeps this two-step change
        // rerunnable so an interrupted first request cannot strand legacy public
        // websites offline after the column has already been added.
        ensure_migration_ledger($pdo);
        apply_versioned_migration($pdo,'0023_microsite_site_status',[
            'ALTER TABLE microsite_sites ADD COLUMN IF NOT EXISTS is_online INTEGER NOT NULL DEFAULT 0 AFTER published_at',
            'UPDATE microsite_sites SET is_online=1 WHERE published_json IS NOT NULL AND is_online=0',
        ]);
    }elseif(!$mysql){
        $hasOnline=false;
        foreach($pdo->query('PRAGMA table_info(microsite_sites)')->fetchAll(PDO::FETCH_ASSOC) as $column)if(($column['name']??'')==='is_online'){$hasOnline=true;break;}
        if(!$hasOnline){
            $pdo->exec('ALTER TABLE microsite_sites ADD COLUMN is_online INTEGER NOT NULL DEFAULT 0');
            $pdo->exec('UPDATE microsite_sites SET is_online=1 WHERE published_json IS NOT NULL');
        }
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS microsite_versions (id $auto PRIMARY KEY, studio_id $id NOT NULL, revision INTEGER NOT NULL, snapshot_json $json NOT NULL, published_by $id NOT NULL, created_at VARCHAR(30) NOT NULL, UNIQUE(studio_id,revision))$tail");
}

function microsite_active_studio(PDO $pdo,int $studioId): array
{
    $q=$pdo->prepare("SELECT * FROM studios WHERE id=? AND status='active' AND account_kind='artist'");$q->execute([$studioId]);
    $studio=$q->fetch(PDO::FETCH_ASSOC);
    if(!$studio)throw new RuntimeException('This artist website is not available.');
    return $studio;
}

function microsite_assert_actor(PDO $pdo,int $studioId,int $actorId): void
{
    microsite_active_studio($pdo,$studioId);
    $q=$pdo->prepare("SELECT m.role FROM studio_memberships m JOIN users u ON u.id=m.user_id WHERE m.studio_id=? AND m.user_id=? AND m.status='active' AND u.status='active'");$q->execute([$studioId,$actorId]);
    if(!in_array($q->fetchColumn(),['owner','admin'],true))throw new RuntimeException('You do not have permission to edit this website.');
}

/** One canonical key order makes legacy/default snapshots compare equally after a save. */
function microsite_font_choices():array
{
    return ['Inter'=>'Inter · Sans serif','Helvetica'=>'Helvetica · Sans serif','DM Sans'=>'DM Sans · Sans serif','Manrope'=>'Manrope · Sans serif','Outfit'=>'Outfit · Sans serif','Source Sans 3'=>'Source Sans 3 · Sans serif','Jost'=>'Jost · Sans serif, Futura style','Georgia'=>'Georgia · Serif','Newsreader'=>'Newsreader · Serif','Libre Baskerville'=>'Libre Baskerville · Serif','Cormorant Garamond'=>'Cormorant Garamond · Serif','Lora'=>'Lora · Serif','Playfair Display'=>'Playfair Display · Serif'];
}

function microsite_button_choices():array
{
    return ['solid'=>'Classic','soft'=>'Soft corners','pill'=>'Pill','outlined'=>'Outline','outlined-pill'=>'Open pill','raised'=>'Raised','text'=>'Underlined','double'=>'Double outline'];
}

function microsite_palette_choices():array
{
    return ['white'=>['label'=>'White','background'=>'#ffffff'],'paper'=>['label'=>'Warm paper','background'=>'#f3ebde'],'mist'=>['label'=>'Light gray','background'=>'#f0f1f2'],'charcoal'=>['label'=>'Charcoal','background'=>'#242421'],'black'=>['label'=>'Black','background'=>'#111111']];
}

/** Whole-site starting designs. Later page-layout edits never change their style. */
function microsite_design_presets():array
{
    $shared=['template'=>'gallery','heading_size'=>'large','body_size'=>'large','header_size'=>'large','name_size'=>'large','menu_size'=>'default','menu_font'=>'body','spacing'=>'roomy','content_width'=>'wide','columns'=>'3','navigation_alignment'=>'right','body_font'=>'Inter','heading_font'=>'Newsreader','palette'=>'white','accent'=>'#34423a','link_tone'=>'#34423a','button_style'=>'solid','show_page_headings'=>true,'show_footer'=>true,'sticky_header'=>false,'contact_socials'=>false,'back_to_top'=>true,'show_work_filters'=>true,'show_also_available'=>true,'desktop_hamburger'=>false];
    return [
        'classic'=>['name'=>'Original gallery','description'=>'White, serif headings and a quiet gallery feel.','settings'=>$shared+['design_style'=>'classic']],
        'rowan'=>['name'=>'Spatial Restraint','description'=>'White, fine serif titles, a Futura style name, one column of work, wide spacing and no footer.','settings'=>array_replace($shared,['design_style'=>'rowan','heading_size'=>'medium','body_size'=>'medium','header_size'=>'medium','name_size'=>'medium','show_page_headings'=>false,'palette'=>'white','heading_font'=>'Newsreader','body_font'=>'DM Sans','name_font'=>'Jost','columns'=>'1','spacing'=>'roomy','content_width'=>'extra','navigation_alignment'=>'right','accent'=>'#171716','link_tone'=>'#171716','button_style'=>'text','show_footer'=>false,'sticky_header'=>true,'contact_socials'=>true,'show_work_filters'=>false,'show_also_available'=>false,'desktop_hamburger'=>true])],
        'editorial'=>['name'=>'Light editorial','description'=>'Refined serif type, generous space and soft buttons.','settings'=>array_replace($shared,['design_style'=>'editorial','button_style'=>'pill'])],
        'nocturne'=>['name'=>'Black gallery','description'=>'Black, elegant serif headings and centered navigation.','settings'=>array_replace($shared,['design_style'=>'nocturne','palette'=>'black','navigation_alignment'=>'center','menu_font'=>'heading','menu_size'=>'larger','accent'=>'#d9cbb7','link_tone'=>'#e4d8c6','button_style'=>'outlined'])],
        'panorama'=>['name'=>'Warm paper','description'=>'Warm paper, sans serif type and a wide opening image on Home.','settings'=>array_replace($shared,['design_style'=>'panorama','palette'=>'paper','heading_font'=>'DM Sans','accent'=>'#74382c','link_tone'=>'#74382c'])],
    ];
}

/** The page layout each pre-made design starts every page with. This is the design's own page,
 * the one the Templates list offers as "Reset" on every page. One table for the editor and the save. */
function microsite_design_layouts(string $design=''):array
{
    $all=[
        'classic'=>array_fill_keys(['home','about','exhibitions','press','contact'],'classic'),
        'editorial'=>['home'=>'home-editorial','about'=>'about-portrait','exhibitions'=>'exhibitions-ledger','press'=>'folio','contact'=>'contact-letterbox'],
        'nocturne'=>array_fill_keys(['home','about','exhibitions','press','contact'],'black'),
        'rowan'=>['home'=>'rowan-home','about'=>'rowan-about','exhibitions'=>'rowan-exhibitions','press'=>'rowan-press','contact'=>'rowan-contact'],
        'panorama'=>['home'=>'panorama-home','about'=>'about-staggered','exhibitions'=>'panorama-exhibitions','press'=>'panorama','contact'=>'contact-letterbox'],
    ];
    return $design===''?$all:($all[$design]??[]);
}

/** A design's own stylesheet, if it has one: the file the website loads, then the copy the editor loads (made from it at build time, see frontend/microsite/design-css.mjs). */
function microsite_design_stylesheets(string $design):array
{
    $all=['rowan'=>['assets/microsite-fine-type.css','assets/microsite-fine-type-editor.css']];
    return $all[$design]??[];
}

/** Every page layout a saved page may name. A design's own pages are layouts too, so that no rule of a design has to hide or rewrite what an artist wrote. */
function microsite_layout_ids():array
{
    return ['classic','editorial','showcase','folio','journal','panorama','home-letterbox','home-story','home-editorial','black','about-portrait','about-staggered','about-diptych','about-notes','exhibitions-journal','exhibitions-opening','exhibitions-ledger','contact-letterbox','rowan-home','rowan-about','rowan-exhibitions','rowan-press','rowan-contact','panorama-home','panorama-exhibitions'];
}
/** The layouts that place each section in a box of its own. The original layout, Editorial and Showcase keep their sections in one flow. */
function microsite_composed_layout_ids():array
{
    return array_values(array_diff(microsite_layout_ids(),['classic','editorial','showcase']));
}

/** Shared arrangement rules for whole designs and individual page templates. */
function microsite_page_layout_rules():array
{
    static $rules=null;
    return $rules??=json_decode(file_get_contents(dirname(__DIR__).'/assets/microsite-layout-rules.json'),true,32,JSON_THROW_ON_ERROR);
}

function microsite_settings_defaults(array $settings=[]): array
{
    // Existing global choices identify legacy styles; page layout must never select appearance.
    $centeredDark=in_array($settings['palette']??'',['black','charcoal'],true)&&($settings['navigation_alignment']??'')==='center';
    $legacyStyle=$centeredDark?'nocturne':((($settings['palette']??'')==='paper'&&($settings['heading_font']??'')==='DM Sans')?'panorama':'classic');
    $defaults=['design_style'=>$legacyStyle,'menu_font'=>$centeredDark?'heading':'body','template'=>'gallery','palette'=>'white','typography'=>'sans','header'=>'name','logo'=>null,'navigation_alignment'=>'right','search_title'=>'','search_description'=>'','social_image'=>null,'favicon'=>null,'public_email'=>'','public_email_visible'=>false,'contact_form_enabled'=>true,'contact_form_heading'=>'Send a message','show_page_headings'=>true,
        'heading_font'=>($settings['typography']??'sans')==='serif'?'Georgia':'Inter','body_font'=>'Inter','accent'=>'sage','spacing'=>'roomy','content_width'=>'standard','columns'=>'3','button_style'=>'solid','link_tone'=>'accent','heading_size'=>'medium','body_size'=>'medium','header_size'=>'medium','name_size'=>in_array($settings['header_size']??'',['small','medium','large'],true)?$settings['header_size']:'medium','menu_size'=>'default','social_links'=>array_fill_keys(array_keys(microsite_social_choices()),''),'name_font'=>'heading','show_footer'=>true,'sticky_header'=>false,'contact_socials'=>false,'back_to_top'=>true,'show_work_filters'=>true,'show_also_available'=>true,'desktop_hamburger'=>false];
    // A design only decides where a newer switch STARTS. A website saved before the switch existed reads its design's starting value.
    // Once the artist has saved the switch, their own choice is always what counts.
    $style=$settings['design_style']??$legacyStyle;$starting=microsite_design_presets()[is_string($style)?$style:$legacyStyle]['settings']??[];
    foreach(['sticky_header','contact_socials','back_to_top','show_work_filters','show_also_available','desktop_hamburger'] as $key)if(array_key_exists($key,$starting))$defaults[$key]=$starting[$key];
    return $defaults;
}

/** Read-time compatibility only: do not rewrite published or immutable historical JSON. */
function microsite_section_presentation_defaults(string $type):array
{
    $defaults=[];
    if($type==='FeaturedWorks')$defaults['link_to']='artwork';
    if(in_array($type,['Image','ImageWithText'],true))$defaults['image_link']='none';
    if(in_array($type,['Heading','Text','ImageWithText','ExhibitionHighlight','ContactInvitation'],true))$defaults['text_align']='left';
    if($type==='Text')$defaults+=['text_layout'=>'reading','text_style'=>'standard'];
    if($type==='Heading')$defaults['body']='';
    if(in_array($type,['Heading','Text','ImageWithText','ExhibitionHighlight','ContactInvitation'],true))$defaults['body_links']=[];
    if($type==='ImageWithText')$defaults['secondary_body_links']=[];
    if(in_array($type,['Image','ImageWithText'],true))$defaults+=['image_width'=>100,'image_align'=>'center','image_fit'=>'natural','image_rotation'=>0];
    if($type==='ImageWithText')$defaults+=['secondary_heading'=>'','secondary_body'=>'','secondary_style'=>'standard','secondary_align'=>'inherit','secondary_position'=>'after'];
    return $defaults;
}
function microsite_press_page(string $artistName=''):array
{
    $name=trim($artistName)!==''?trim($artistName):'The artist';
    return ['root'=>['props'=>[]],'content'=>[
        ['type'=>'PressQuote','props'=>['id'=>'press-featured-quote','hidden'=>false,'quote'=>$name.' makes work that rewards a second look.','publication'=>'Example Arts Review','author'=>'Sample Writer','date'=>'March 2026','url'=>'']],
        ['type'=>'PressCoverage','props'=>['id'=>'press-coverage','hidden'=>false,'publication'=>'Example Arts Review','date'=>'March 2026','format'=>'Review','title'=>'Inside '.$name."'s studio",'summary'=>'A fictional sample entry. Replace it with your own coverage.','link_label'=>'Read the piece','url'=>'']],
        ['type'=>'PressMentions','props'=>['id'=>'press-mentions','hidden'=>false,'heading'=>'Also written about in','mentions'=>['Example Journal','Sample Quarterly']]],
        ['type'=>'PressKit','props'=>['id'=>'press-kit','hidden'=>false,'heading'=>'Press kit','description'=>'Add a public link to your current images, biography and artist statement.','updated'=>'','link_label'=>'Download press kit','url'=>'','file_detail'=>'']],
    ]];
}
function microsite_normalize_snapshot(array $snapshot): array
{
    if(($snapshot['schema_version']??null)===1 && is_array($snapshot['settings']??null)){
        $snapshot['settings']=array_replace(microsite_settings_defaults($snapshot['settings']),$snapshot['settings']);
        // Keep obsolete narrow snapshots readable; the owner now permits standard and wide.
        if($snapshot['settings']['content_width']==='narrow')$snapshot['settings']['content_width']='standard';
        if($snapshot['settings']['button_style']==='arrow')$snapshot['settings']['button_style']='pill';
        if(!isset($snapshot['pages']['press']))$snapshot['pages']['press']=microsite_press_page();
        if(!in_array('press',array_column($snapshot['navigation']??[],'page'),true)){
            $usedLabels=array_map(static fn($item)=>mb_strtolower(trim((string)($item['label']??'')),'UTF-8'),$snapshot['navigation']??[]);
            $pressLabel='Press';$suffix=2;while(in_array(mb_strtolower($pressLabel,'UTF-8'),$usedLabels,true))$pressLabel='Press '.$suffix++;
            $press=['page'=>'press','label'=>$pressLabel,'visible'=>false];$at=array_search('contact',array_column($snapshot['navigation']??[],'page'),true);
            if($at===false)$snapshot['navigation'][]=$press;else array_splice($snapshot['navigation'],$at,0,[$press]);
        }
        foreach($snapshot['pages']??[] as $key=>$page)foreach($page['content']??[] as $index=>$node)if(is_array($node['props']??null))$snapshot['pages'][$key]['content'][$index]['props']=array_replace(microsite_section_presentation_defaults((string)($node['type']??'')),$node['props']);
    }
    return $snapshot;
}
function microsite_get(PDO $pdo,int $studioId): ?array
{
    $q=$pdo->prepare('SELECT * FROM microsite_sites WHERE studio_id=?');$q->execute([$studioId]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)return null;
    $row['studio_id']=(int)$row['studio_id'];$row['revision']=(int)$row['revision'];$row['is_online']=(bool)$row['is_online'];
    $row['draft']=microsite_normalize_snapshot(json_decode($row['draft_json'],true,64,JSON_THROW_ON_ERROR));
    $row['published']=$row['published_json']===null?null:microsite_normalize_snapshot(json_decode($row['published_json'],true,64,JSON_THROW_ON_ERROR));
    unset($row['draft_json'],$row['published_json']);return $row;
}

/** Presentation only: never keep an old copy of an artist's text or media. */
function microsite_capture_page_layout(array $page):array
{
    $fields=array_flip(['position','text_align','text_layout','image_width','image_align']);$sections=[];
    foreach($page['content']??[] as $node)$sections[]=['id'=>$node['props']['id'],'type'=>$node['type'],'props'=>array_intersect_key($node['props'],$fields)];
    return ['source'=>'original','sections'=>$sections];
}
function microsite_original_page_layout(PDO $pdo,int $studioId,array $site,string $page):?array
{
    $current=$site['draft']['pages'][$page]??null;if(!$current)return null;
    if(isset($current['root']['props']['template_original']))return $current['root']['props']['template_original'];
    if(empty($current['root']['props']['layout']))return microsite_capture_page_layout($current);
    // Recover already-saved first-release templates without rewriting any snapshot.
    $original=static function(?array $snapshot)use($page):?array{
        if(!$snapshot)return null;$candidate=microsite_normalize_snapshot($snapshot)['pages'][$page]??null;
        if(!$candidate)return null;
        if(isset($candidate['root']['props']['template_original']))return $candidate['root']['props']['template_original'];
        return empty($candidate['root']['props']['layout'])?microsite_capture_page_layout($candidate):null;
    };
    if($found=$original($site['published']??null))return $found;
    $q=$pdo->prepare('SELECT snapshot_json FROM microsite_versions WHERE studio_id=? ORDER BY revision DESC');$q->execute([$studioId]);
    while($json=$q->fetchColumn())if($found=$original(json_decode($json,true,64,JSON_THROW_ON_ERROR)))return $found;
    return null;
}
function microsite_validate_original_layout(mixed $value):array
{
    if(!is_array($value))throw new InvalidArgumentException('Invalid original layout.');microsite_keys($value,['source','sections']);
    $value['source']=microsite_enum($value['source']??null,['original','default']);
    if(!is_array($value['sections']??null)||!array_is_list($value['sections'])||count($value['sections'])>30)throw new InvalidArgumentException('Invalid original layout sections.');
    $types=['Heading','Text','Image','ImageWithText','FeaturedWorks','ExhibitionHighlight','ContactInvitation','Divider','PressQuote','PressCoverage','PressMentions','PressKit'];$ids=[];
    foreach($value['sections'] as &$section){
        if(!is_array($section))throw new InvalidArgumentException('Invalid original section.');microsite_keys($section,['id','type','props']);
        if(!is_string($section['id']??null)||!preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',$section['id'])||isset($ids[$section['id']]))throw new InvalidArgumentException('Invalid original section identifier.');$ids[$section['id']]=true;
        $type=microsite_enum($section['type']??null,$types);$fields=array_intersect(array_keys(microsite_section_presentation_defaults($type)),['text_align','text_layout','image_width','image_align']);if($type==='ImageWithText')$fields[]='position';
        if(!is_array($section['props']??null))throw new InvalidArgumentException('Invalid original presentation.');microsite_keys($section['props'],$fields);
        foreach($section['props'] as $key=>$item){
            if($key==='image_width'){if(!is_int($item)||$item<20||$item>100)throw new InvalidArgumentException('Invalid original image width.');}
            else microsite_enum($item,$key==='position'?['left','right','above']:($key==='text_layout'?['reading','wide','columns']:['left','center','right']));
        }
    }unset($section);return $value;
}

function microsite_default_draft(array $seed=[]): array
{
    $pages=[];foreach(['home','about','exhibitions','press','contact'] as $page)$pages[$page]=['root'=>['props'=>[]],'content'=>[]];
    $name=trim((string)($seed['artist_name']??''));$ids=array_slice(array_values($seed['artwork_ids']??[]),0,10);
    if($ids){$pages['home']['content'][]=['type'=>'ImageWithText','props'=>['id'=>'home-hero','hidden'=>false,'heading'=>$name,'body'=>'','media'=>['kind'=>'artwork','id'=>$ids[0]],'alt'=>'','position'=>'left']];}
    elseif($name!==''){$pages['home']['content'][]=['type'=>'Text','props'=>['id'=>'home-name','hidden'=>false,'heading'=>$name,'body'=>'']];}
    $pages['home']['content'][]=['type'=>'FeaturedWorks','props'=>['id'=>'home-works','hidden'=>false,'heading'=>'Selected works','artwork_ids'=>$ids,'selection'=>$ids?'selected':'latest','limit'=>10]];
    if(trim((string)($seed['biography']??''))!=='')$pages['about']['content'][]=['type'=>'Text','props'=>['id'=>'about-biography','hidden'=>false,'heading'=>'About','body'=>$seed['biography']]];
    $pages['contact']['content'][]=['type'=>'ContactInvitation','props'=>['id'=>'contact-introduction','hidden'=>false,'heading'=>'Get in touch','body'=>'Inquiries about the work are welcome.']];
    $pages['press']=microsite_press_page($name);
    return ['schema_version'=>1,'settings'=>array_replace(microsite_settings_defaults(),microsite_design_presets()['classic']['settings']), 'navigation'=>[['page'=>'work','label'=>'Work','visible'=>true],['page'=>'about','label'=>'About','visible'=>true],['page'=>'exhibitions','label'=>'Exhibitions','visible'=>true],['page'=>'press','label'=>'Press','visible'=>true],['page'=>'contact','label'=>'Contact','visible'=>true]],'pages'=>$pages];
}

function microsite_ensure(PDO $pdo,int $studioId,array $seed=[]): array
{
    $studio=microsite_active_studio($pdo,$studioId);
    $existing=microsite_get($pdo,$studioId);if($existing)return $existing;
    $name=trim((string)($seed['artist_name']??''));
    if($name!==''&&function_exists('iconv'))$name=iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$name)?:$name;
    $name=substr(preg_replace('/[^a-z0-9]+/','',strtolower($name))??'',0,63);
    $slug=$name!==''?$name:substr(preg_replace('/[^a-z0-9]+/','',strtolower((string)$studio['slug']))??'',0,63);
    try{$slug=microsite_slug_normalize($slug);}catch(InvalidArgumentException){$slug='artist'.$studioId;}
    $base=$slug;$attempt=0;
    while(!microsite_slug_available($pdo,$slug,$studioId)){
        $attempt++;if($attempt>100)throw new RuntimeException('The website could not be set up. Please try again.');
        $suffix=(string)$studioId.($attempt>1?(string)$attempt:'');$slug=substr($base,0,63-strlen($suffix)).$suffix;
    }
    $draft=microsite_validate_draft($pdo,$studioId,microsite_default_draft($seed));$now=gmdate('Y-m-d H:i:s');
    $ownTransaction=!$pdo->inTransaction();
    if($ownTransaction)$pdo->beginTransaction();else $pdo->exec('SAVEPOINT microsite_provision');
    try{
        microsite_reserve_slug($pdo,$slug,$studioId);
        $q=$pdo->prepare('INSERT INTO microsite_sites(studio_id,slug,revision,draft_json,is_online,created_at,updated_at) VALUES(?,?,1,?,0,?,?)');$q->execute([$studioId,$slug,microsite_json($draft),$now,$now]);
        if($ownTransaction)$pdo->commit();else $pdo->exec('RELEASE SAVEPOINT microsite_provision');
    }catch(Throwable $e){
        if($ownTransaction){if($pdo->inTransaction())$pdo->rollBack();}
        else{$pdo->exec('ROLLBACK TO SAVEPOINT microsite_provision');$pdo->exec('RELEASE SAVEPOINT microsite_provision');}
        $existing=microsite_get($pdo,$studioId);if($existing)return $existing;throw $e;
    }
    return microsite_get($pdo,$studioId);
}

function microsite_json(array $value): string
{
    if(isset($value['pages']) && is_array($value['pages'])) foreach($value['pages'] as &$page) { if(is_array($page) && ($page['root']['props']??null)===[]) $page['root']['props']=(object)[]; } unset($page);
    return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}

function microsite_keys(array $value,array $allowed): void
{
    if(array_diff(array_keys($value),$allowed))throw new InvalidArgumentException('Unsupported website setting or section field.');
}

function microsite_text(mixed $value,int $limit,bool $preserveSpacing=false): string
{
    if(!is_string($value)||!preg_match('//u',$value)||mb_strlen($value)>$limit||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$value)||strip_tags($value)!==$value)throw new InvalidArgumentException('Use plain text within the field limit.');
    return $preserveSpacing?$value:trim($value);
}

/** URLs are navigation only: never fetch them or interpret user HTML. */
function microsite_text_link_url(mixed $url):bool
{
    if(!is_string($url)||strlen($url)>2048||preg_match('/[\s\\\\\x00-\x1f\x7f]/u',$url)||!filter_var($url,FILTER_VALIDATE_URL))return false;
    $parts=parse_url($url);
    return is_array($parts)&&in_array(strtolower($parts['scheme']??''),['http','https'],true)&&!empty($parts['host'])&&!isset($parts['user'])&&!isset($parts['pass']);
}
/** An email link inside the artist's own words: mailto: and one plain address, nothing else (the editor applies the same rule). */
function microsite_email_link_url(mixed $url):bool
{
    return is_string($url)&&strlen($url)<=320&&preg_match('/^mailto:[A-Za-z0-9._%+\'-]{1,64}@(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/Di',$url)===1;
}
/** What a link in the artist's own words may open: a web address, or an email link. Press and kit links stay https only. */
function microsite_text_link_target(mixed $url):bool
{
    return microsite_text_link_url($url)||microsite_email_link_url($url);
}
function microsite_public_https_url(mixed $url):?string
{
    if(!is_string($url))return null;$url=trim($url);
    if($url===''||!microsite_text_link_url($url))return null;
    $parts=parse_url($url);return strtolower((string)($parts['scheme']??''))==='https'?$url:null;
}
function microsite_text_links(mixed $links,string $body):array
{
    if(!is_array($links)||!array_is_list($links)||count($links)>50)throw new InvalidArgumentException('Use up to 50 links in each text box.');
    $end=0;$length=mb_strlen($body);
    foreach($links as $link){
        if(!is_array($link)||array_diff(array_keys($link),['start','end','url'])||!is_int($link['start']??null)||!is_int($link['end']??null)||$link['start']<$end||$link['end']<=$link['start']||$link['end']>$length||!microsite_text_link_target($link['url']??null))throw new InvalidArgumentException('Choose valid link text and a full https:// or http:// web address, or an email link such as mailto:you@example.com.');
        $label=mb_substr($body,$link['start'],$link['end']-$link['start']);
        if(trim($label)===''||preg_match('/[\r\n]/',$label))throw new InvalidArgumentException('Choose link words on one line.');
        $end=$link['end'];
    }
    return $links;
}

function microsite_artwork_ref(PDO $pdo,int $studioId,mixed $id): int
{
    if(!is_int($id)||$id<1)throw new InvalidArgumentException('Choose a published artwork.');
    $q=$pdo->prepare("SELECT id FROM artworks WHERE id=? AND studio_id=? AND deleted_at IS NULL AND ((record_status='published' AND public_site_visible=1 AND catalogue_status='active') OR is_sample=1)");$q->execute([$id,$studioId]);
    if(!$q->fetchColumn())throw new InvalidArgumentException('This artwork is no longer published on your website.');
    return $id;
}

function microsite_media_ref(PDO $pdo,int $studioId,mixed $media): ?array
{
    if($media===null)return null;
    if(!is_array($media))throw new InvalidArgumentException('Choose an approved image.');
    if(($media['kind']??'')==='artwork'){microsite_keys($media,['kind','id']);return ['kind'=>'artwork','id'=>microsite_artwork_ref($pdo,$studioId,$media['id']??null)];}
    if(($media['kind']??'')==='upload'){microsite_keys($media,['kind','id']);return ['kind'=>'upload','id'=>microsite_image_reference($studioId,$media['id']??null)];}
    if(($media['kind']??'')==='portrait'){
        microsite_keys($media,['kind']);$q=$pdo->prepare("SELECT setting_value FROM studio_settings WHERE studio_id=? AND setting_key='profile_photo_path'");$q->execute([$studioId]);$path=(string)$q->fetchColumn();
        $private=preg_match('~^private/'. $studioId .'/profile/[a-f0-9]{40}\.(?:jpg|png|webp)$~D',$path)===1;
        $legacy=preg_match('~^uploads/'. $studioId .'/profile/[a-zA-Z0-9._-]+\.(?:jpg|jpeg|png|webp)$~D',$path)===1;
        if(!$private&&!$legacy)throw new InvalidArgumentException('Add a portrait in Settings before choosing it here.');
        return ['kind'=>'portrait'];
    }
    throw new InvalidArgumentException('Choose an approved image.');
}

function microsite_enum(mixed $value,array $allowed): string
{
    if(!is_string($value)||!in_array($value,$allowed,true))throw new InvalidArgumentException('Choose one of the available website options.');return $value;
}

function microsite_color(mixed $value,array $legacy):string
{
    if(is_string($value)&&in_array($value,$legacy,true))return $value;
    if(!is_string($value)||!preg_match('/^#?([a-fA-F0-9]{3}|[a-fA-F0-9]{6})$/D',trim($value),$match))throw new InvalidArgumentException('Enter a hex color such as #7A8A76.');
    $hex=strtolower($match[1]);if(strlen($hex)===3)$hex=$hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];return '#'.$hex;
}

function microsite_validate_draft(PDO $pdo,int $studioId,array $draft): array
{
    if(strlen(microsite_json($draft))>262144)throw new InvalidArgumentException('Website content is too large.');
    microsite_keys($draft,['schema_version','settings','navigation','pages']);
    if(($draft['schema_version']??null)!==1||!is_array($draft['settings']??null)||!is_array($draft['pages']??null)||!is_array($draft['navigation']??null))throw new InvalidArgumentException('Invalid website document.');
    $settings=$draft['settings'];$defaults=microsite_settings_defaults($settings);microsite_keys($settings,array_keys($defaults));$settings=array_replace($defaults,$settings);
    if($settings['button_style']==='arrow')$settings['button_style']='pill';
    foreach(['design_style'=>['classic','editorial','nocturne','panorama','rowan'],'name_font'=>array_merge(['heading'],array_keys(microsite_font_choices())),'menu_font'=>['body','heading'],'template'=>['gallery','journal'],'palette'=>array_keys(microsite_palette_choices()),'typography'=>['sans','serif'],'header'=>['name','logo'],'navigation_alignment'=>['left','right','center'],'heading_font'=>array_keys(microsite_font_choices()),'body_font'=>array_keys(microsite_font_choices()),'spacing'=>['roomy','normal','tight'],'content_width'=>['standard','wide','extra'],'columns'=>['1','2','3','4'],'button_style'=>array_keys(microsite_button_choices()),'heading_size'=>['small','medium','large'],'body_size'=>['small','medium','large'],'header_size'=>['small','medium','large'],'name_size'=>['small','medium','large','xlarge','xxlarge'],'menu_size'=>['default','larger','largest']] as $key=>$allowed)$settings[$key]=microsite_enum($settings[$key],$allowed);
    $settings['logo']=microsite_logo_reference($studioId,$settings['logo']);
    $settings['social_links']=microsite_social_links($settings['social_links']);
    if($settings['header']==='logo'&&$settings['logo']===null)throw new InvalidArgumentException('Upload a logo before choosing it for your header.');
    $settings['accent']=microsite_color($settings['accent'],['black','sage','slate','brown','zinc']);
    $settings['link_tone']=microsite_color($settings['link_tone'],['text','accent','sage','slate','brown','zinc']);
    foreach(['search_title'=>80,'search_description'=>200,'public_email'=>254,'contact_form_heading'=>80] as $key=>$limit)$settings[$key]=microsite_text($settings[$key],$limit);
    if($settings['contact_form_heading']==='')throw new InvalidArgumentException('Enter a heading for the contact form.');
    // The two email settings are no longer shown or used on any page. They stay valid so websites saved earlier still save and publish; an email on a page is now the artist's own words with a mailto: link.
    if(!is_bool($settings['public_email_visible'])||($settings['public_email']!==''&&!filter_var($settings['public_email'],FILTER_VALIDATE_EMAIL))||($settings['public_email_visible']&&$settings['public_email']===''))throw new InvalidArgumentException('Enter a valid email and explicitly choose its visibility.');
    if(!is_bool($settings['contact_form_enabled']))throw new InvalidArgumentException('Choose whether to show the contact form.');
    if(!is_bool($settings['show_page_headings']))throw new InvalidArgumentException('Choose whether to show page headlines.');
    if(!is_bool($settings['show_footer']))throw new InvalidArgumentException('Choose whether to show the footer.');
    if(!is_bool($settings['sticky_header']))throw new InvalidArgumentException('Choose whether to keep the header at the top.');
    if(!is_bool($settings['back_to_top']))throw new InvalidArgumentException('Choose whether to show the Back to top link.');
    if(!is_bool($settings['contact_socials']))throw new InvalidArgumentException('Choose whether to show your social links on the Contact page.');
    if(!is_bool($settings['show_work_filters']))throw new InvalidArgumentException('Choose whether to show the type filters on the Work page.');
    if(!is_bool($settings['show_also_available']))throw new InvalidArgumentException('Choose whether to show Also available under each artwork.');
    if(!is_bool($settings['desktop_hamburger']))throw new InvalidArgumentException('Choose whether to use the menu button on computers.');
    foreach(['social_image','favicon'] as $key)$settings[$key]=microsite_media_ref($pdo,$studioId,$settings[$key]);
    $nav=$draft['navigation'];$seen=[];$labels=[];
    if(!array_is_list($nav)||count($nav)!==5)throw new InvalidArgumentException('Keep the five website navigation destinations.');
    foreach($nav as &$item){
        if(!is_array($item))throw new InvalidArgumentException('Invalid menu item.');microsite_keys($item,['page','label','visible']);
        $page=microsite_enum($item['page']??null,['work','about','exhibitions','press','contact']);
        if(isset($seen[$page])||!is_bool($item['visible']??null)||($page==='work'&&!$item['visible']))throw new InvalidArgumentException('Keep Work visible and each destination unique.');$seen[$page]=true;
        $item['label']=microsite_text($item['label']??null,24);$key=mb_strtolower($item['label']);
        if($key===''||isset($labels[$key]))throw new InvalidArgumentException('Give each menu item a short, unique name.');$labels[$key]=true;
    }unset($item);
    $pages=$draft['pages'];$pageKeys=['home','about','exhibitions','press','contact'];
    if(count($pages)!==5||array_diff($pageKeys,array_keys($pages)))throw new InvalidArgumentException('The website has five editable pages.');
    $allowedProps=['Heading'=>['heading'],'Text'=>['heading','body'],'Image'=>['media','alt','caption'],'ImageWithText'=>['heading','body','media','alt','position'],'FeaturedWorks'=>['heading','artwork_ids','selection','limit'],'ExhibitionHighlight'=>['heading','title','venue','dates','body'],'ContactInvitation'=>['heading','body'],'Divider'=>[],
        'PressQuote'=>['quote','publication','author','date','url'],'PressCoverage'=>['publication','date','format','title','summary','link_label','url'],'PressMentions'=>['heading','mentions'],'PressKit'=>['heading','description','updated','link_label','url','file_detail']];
    foreach($allowedProps as $type=>&$fields)$fields=array_values(array_unique(array_merge($fields,array_keys(microsite_section_presentation_defaults($type)))));unset($fields);
    foreach($pages as &$page){
        if(!is_array($page))throw new InvalidArgumentException('Invalid page.');microsite_keys($page,['root','content']);
        if(!is_array($page['root']??null)||!is_array($page['root']['props']??null)||array_keys($page['root'])!==['props']||!is_array($page['content']??null)||!array_is_list($page['content'])||count($page['content'])>30)throw new InvalidArgumentException('Invalid page structure.');
        microsite_keys($page['root']['props'],['layout','template_original']);
        if(array_key_exists('layout',$page['root']['props']))$page['root']['props']['layout']=microsite_enum($page['root']['props']['layout'],microsite_layout_ids());
        if(array_key_exists('template_original',$page['root']['props']))$page['root']['props']['template_original']=microsite_validate_original_layout($page['root']['props']['template_original']);
        $ids=[];
        foreach($page['content'] as &$node){
            if(!is_array($node))throw new InvalidArgumentException('Invalid section.');microsite_keys($node,['type','props']);$type=$node['type']??'';
            if(!is_string($type)||!isset($allowedProps[$type])||!is_array($node['props']??null))throw new InvalidArgumentException('Choose an approved section.');
            $p=array_replace(microsite_section_presentation_defaults($type),$node['props']);microsite_keys($p,array_merge(['id','hidden'],$allowedProps[$type]));
            if(!is_string($p['id']??null)||!preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',$p['id'])||isset($ids[$p['id']]))throw new InvalidArgumentException('Section identifiers must be unique.');$ids[$p['id']]=true;
            $p['hidden']=$p['hidden']??false;if(!is_bool($p['hidden']))throw new InvalidArgumentException('Invalid visibility choice.');
            foreach($allowedProps[$type] as $field){
                if(str_ends_with($field,'_links'))continue;
                if($field==='mentions'){
                    if(!is_array($p[$field]??null)||!array_is_list($p[$field])||count($p[$field])>40)throw new InvalidArgumentException('Use up to forty publication names.');
                    $p[$field]=array_values(array_filter(array_map(static fn($item)=>microsite_text($item,120),$p[$field]),static fn($item)=>$item!==''));continue;
                }
                if($field==='url'){
                    $raw=microsite_text($p[$field]??'',2048);if($raw!==''&&microsite_public_https_url($raw)===null)throw new InvalidArgumentException('Use a public https:// web address.');$p[$field]=$raw;continue;
                }
                if(in_array($field,['text_align','image_align'],true)){$p[$field]=microsite_enum($p[$field],['left','center','right']);continue;}
                if($field==='text_layout'){$p[$field]=microsite_enum($p[$field],['reading','wide','columns']);continue;}
                if(in_array($field,['text_style','secondary_style'],true)){$p[$field]=microsite_enum($p[$field],['standard','quote']);continue;}
                if($field==='secondary_align'){$p[$field]=microsite_enum($p[$field],['inherit','left','center','right']);continue;}
                if($field==='secondary_position'){$p[$field]=microsite_enum($p[$field],['before','after','lower','bottom']);continue;}
                if($field==='image_fit'){$p[$field]=microsite_enum($p[$field],['natural','square','portrait','landscape']);continue;}
                if($field==='image_width'){if(!is_int($p[$field])||$p[$field]<20||$p[$field]>100)throw new InvalidArgumentException('Choose an image size from 20% to 100%.');continue;}
                if($field==='image_rotation'){if(!in_array($p[$field],[0,90,180,270],true))throw new InvalidArgumentException('Choose a quarter-turn rotation.');continue;}
                if($field==='media'){$p[$field]=microsite_media_ref($pdo,$studioId,$p[$field]??null);continue;}
                if($field==='artwork_ids'){$items=$p[$field]??[];if(!is_array($items)||!array_is_list($items)||count($items)>12)throw new InvalidArgumentException('Choose up to twelve works.');$p[$field]=array_values(array_unique(array_map(fn($id)=>microsite_artwork_ref($pdo,$studioId,$id),$items)));continue;}
                if($field==='selection'){$p[$field]=microsite_enum($p[$field]??'latest',['latest','selected']);continue;}
                if($field==='link_to'){$p[$field]=microsite_enum($p[$field],['artwork','work']);continue;}
                if($field==='image_link'){$p[$field]=microsite_enum($p[$field],['none','artwork']);continue;}
                if($field==='position'){$p[$field]=microsite_enum($p[$field]??'right',['left','right','above']);continue;}
                if($field==='limit'){if(!is_int($p[$field]??null)||$p[$field]<1||$p[$field]>12)throw new InvalidArgumentException('Choose one to twelve works.');continue;}
                $isBody=str_ends_with($field,'body');
                $p[$field]=microsite_text($p[$field]??'',$isBody?10000:500,$isBody);
            }
            foreach(['body','secondary_body'] as $field)if(in_array($field.'_links',$allowedProps[$type],true))$p[$field.'_links']=microsite_text_links($p[$field.'_links']??[],$p[$field]);
            $node['props']=$p;
        }unset($node);
    }unset($page);
    return ['schema_version'=>1,'settings'=>$settings,'navigation'=>$nav,'pages'=>$pages];
}

function microsite_assert_mobile(array $old,array $new): void
{
    // Contact details are content choices, also available while editing on a phone.
    $contactKeys=array_flip(['contact_form_enabled','contact_form_heading','public_email','public_email_visible']);
    if(array_diff_key($old['settings'],$contactKeys)!==array_diff_key($new['settings'],$contactKeys)||array_column($old['navigation'],'page')!==array_column($new['navigation'],'page'))throw new InvalidArgumentException('Use a computer to change website design or navigation order.');
    foreach($old['pages'] as $key=>$page){
        $structure=fn($nodes)=>array_map(fn($node)=>[$node['type'],$node['props']['id'],$node['props']['position']??null],$nodes);
        if($structure($page['content'])!==$structure($new['pages'][$key]['content'])||($page['root']['props']??[])!==($new['pages'][$key]['root']['props']??[]))throw new InvalidArgumentException('Use a computer to add, remove or reorder sections.');
    }
}

function microsite_save_draft(PDO $pdo,int $studioId,int $expectedRevision,array $draft,int $actorId,string $mode='desktop'): array
{
    microsite_assert_actor($pdo,$studioId,$actorId);$site=microsite_get($pdo,$studioId);
    if(!$site||$site['revision']!==$expectedRevision)throw new RuntimeException('Your website changed in another window. Reload before saving.');
    $draft=microsite_validate_draft($pdo,$studioId,$draft);
    if($mode==='mobile')microsite_assert_mobile($site['draft'],$draft);elseif($mode!=='desktop')throw new InvalidArgumentException('Invalid editing mode.');
    $now=gmdate('Y-m-d H:i:s');
    $q=$pdo->prepare('UPDATE microsite_sites SET draft_json=?,revision=revision+1,updated_at=? WHERE studio_id=? AND revision=?');$q->execute([microsite_json($draft),$now,$studioId,$expectedRevision]);
    if($q->rowCount()!==1)throw new RuntimeException('Your website changed in another window. Reload before saving.');
    // Return the state written by this compare-and-swap. A later reader could pick up
    // another window's save and accidentally authorize publishing that newer draft.
    return array_replace($site,['draft'=>$draft,'revision'=>$expectedRevision+1,'updated_at'=>$now]);
}

function microsite_publish(PDO $pdo,int $studioId,int $expectedRevision,int $actorId,?array $currentDraft=null): array
{
    microsite_assert_actor($pdo,$studioId,$actorId);
    if($pdo->inTransaction())throw new RuntimeException('Publish requires its own transaction.');$pdo->beginTransaction();
    try{
        $site=microsite_get($pdo,$studioId);if(!$site||$site['revision']!==$expectedRevision)throw new RuntimeException('Your website changed. Save and try publishing again.');
        // Publish the submitted design and its saved draft together. A failed publish
        // must not leave a partly saved design or authorize a newer window's draft.
        $draft=microsite_validate_draft($pdo,$studioId,$currentDraft??$site['draft']);$json=microsite_json($draft);$now=gmdate('Y-m-d H:i:s');
        $q=$pdo->prepare('UPDATE microsite_sites SET draft_json=?,published_json=?,published_at=?,revision=revision+1,updated_at=? WHERE studio_id=? AND revision=?');$q->execute([$json,$json,$now,$now,$studioId,$expectedRevision]);
        if($q->rowCount()!==1)throw new RuntimeException('Your website changed. Save and try publishing again.');
        $pdo->prepare('INSERT INTO microsite_versions(studio_id,revision,snapshot_json,published_by,created_at) VALUES(?,?,?,?,?)')->execute([$studioId,$expectedRevision+1,$json,$actorId,$now]);
        $result=array_replace($site,['draft'=>$draft,'published'=>$draft,'published_at'=>$now,'revision'=>$expectedRevision+1,'updated_at'=>$now]);
        $pdo->commit();
        return $result;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function microsite_restore(PDO $pdo,int $studioId,int $versionId,int $expectedRevision,int $actorId): array
{
    microsite_assert_actor($pdo,$studioId,$actorId);$q=$pdo->prepare('SELECT snapshot_json FROM microsite_versions WHERE id=? AND studio_id=?');$q->execute([$versionId,$studioId]);$json=$q->fetchColumn();
    if(!is_string($json))throw new RuntimeException('That website version is not available.');
    return microsite_save_draft($pdo,$studioId,$expectedRevision,json_decode($json,true,64,JSON_THROW_ON_ERROR),$actorId);
}

function microsite_preview_token(array $site,string $secret,int $now): string
{
    if(strlen($secret)<32)throw new InvalidArgumentException('A secure preview signing key is required.');
    $payload=$site['studio_id'].'.'.$site['revision'].'.'.$now.'.'.($now+604800).'.microsite-preview';
    return $payload.'.'.hash_hmac('sha256',$payload,$secret);
}

function microsite_verify_preview(array $site,string $token,string $secret,int $now): bool
{
    if(strlen($secret)<32||strlen($token)>220)return false;$parts=explode('.',$token);
    if(count($parts)!==6)return false;[$studio,$revision,$issued,$expires,$scope,$signature]=$parts;
    if(!ctype_digit($studio)||!ctype_digit($revision)||!ctype_digit($issued)||!ctype_digit($expires)||$scope!=='microsite-preview'||(int)$studio!==(int)$site['studio_id']||(int)$revision!==(int)$site['revision']||(int)$issued>$now||(int)$expires<=$now||!in_array((int)$expires-(int)$issued,[900,604800],true))return false;
    return hash_equals(hash_hmac('sha256',implode('.',array_slice($parts,0,5)),$secret),$signature);
}

/** Change whole-site visibility without conflating it with saved draft changes. */
function microsite_set_online(PDO $pdo,int $studioId,int $expectedRevision,int $actorId,bool $online):array
{
    microsite_assert_actor($pdo,$studioId,$actorId);
    if($online&&function_exists('account_emergency_state_for_studio')&&account_emergency_state_for_studio($pdo,$studioId)['website_forced_offline'])throw new RuntimeException('Museum.Studio has taken this website offline. Contact Support before trying to put it online.');
    if($pdo->inTransaction())throw new RuntimeException('Website status requires its own transaction.');
    $pdo->beginTransaction();
    try{
        $site=microsite_get($pdo,$studioId);
        if(!$site||$site['revision']!==$expectedRevision)throw new RuntimeException('Your website changed in another window. Reload before changing its status.');
        if($site['is_online']===$online){$pdo->commit();return $site;}
        $now=gmdate('Y-m-d H:i:s');$nextRevision=$expectedRevision+1;
        if($online&&$site['published']===null){
            // A first launch publishes the saved draft as one atomic operation. Later
            // re-openings always use the last deliberate publication instead.
            $draft=microsite_validate_draft($pdo,$studioId,$site['draft']);$json=microsite_json($draft);
            $q=$pdo->prepare('UPDATE microsite_sites SET published_json=?,published_at=?,is_online=1,revision=revision+1,updated_at=? WHERE studio_id=? AND revision=?');
            $q->execute([$json,$now,$now,$studioId,$expectedRevision]);
            if($q->rowCount()!==1)throw new RuntimeException('Your website changed in another window. Reload before changing its status.');
            $pdo->prepare('INSERT INTO microsite_versions(studio_id,revision,snapshot_json,published_by,created_at) VALUES(?,?,?,?,?)')->execute([$studioId,$nextRevision,$json,$actorId,$now]);
            $result=array_replace($site,['published'=>$draft,'published_at'=>$now,'is_online'=>true,'revision'=>$nextRevision,'updated_at'=>$now]);
        }else{
            $q=$pdo->prepare('UPDATE microsite_sites SET is_online=?,revision=revision+1,updated_at=? WHERE studio_id=? AND revision=?');
            $q->execute([$online?1:0,$now,$studioId,$expectedRevision]);
            if($q->rowCount()!==1)throw new RuntimeException('Your website changed in another window. Reload before changing its status.');
            $result=array_replace($site,['is_online'=>$online,'revision'=>$nextRevision,'updated_at'=>$now]);
        }
        $pdo->commit();
        return $result;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
