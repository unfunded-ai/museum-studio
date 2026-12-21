<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

function studio_export_tables(PDO $pdo,int $studioId):array
{
    // Only artist-owned record tables; never credentials, sessions or payment secrets.
    $definitions=[
        'Works'=>['artworks','id inventory_id title series_text category subject_text year_created height width depth secondary_size_text dimension_unit medium_materials support_materials style_tags edition_text weight weight_unit price_minor special_price_minor currency_code shipping_cost_minor packed_height packed_width packed_depth packing_type base_diameter panel_count ready_to_hang decorative_frame frame_description location_text provenance_text exhibition_history condition_notes concept_note catalog_caption public_description public_specifications keywords internal_notes record_status availability_status catalogue_status purchase_mode public_site_visible is_sample deleted_at created_at updated_at'],
        'People'=>['contacts','id name email phone address_line1 address_line2 city region postal_code country_code contact_type source_text preferred_contact personal_updates newsletter_consent follow_up_on notes created_at updated_at'],
        'Sales'=>['sales','id artwork_id contact_id private_price_id status payment_provider provider_reference artwork_minor shipping_minor shipping_price_mode shipping_terms_note shipping_cost_minor tax_minor fee_minor refunded_minor currency_code fulfillment_status tracking_number tracking_url carrier sold_on paid_at shipped_at delivered_at private_note archived_at archive_note created_at updated_at'],
        'Offers'=>['private_prices','id artwork_id contact_id pricing_mode price_minor shipping_minor shipping_price_mode shipping_terms_note discount_percent currency_code status expires_on private_note viewed_at accepted_at created_at updated_at'],
    ];$tables=[];
    foreach($definitions as $name=>[$table,$fields]){
        $q=$pdo->prepare('SELECT * FROM '.$table.' WHERE studio_id=? ORDER BY id');$q->execute([$studioId]);
        $keys=explode(' ',$fields);$rows=[];
        foreach($q->fetchAll() as $row){$values=[];foreach($keys as $key){$value=$row[$key]??'';if($value!==''&&$value!==null&&str_ends_with($key,'_at'))$value=studio_format_date('Y-m-d H:i:s',(string)$value,$studioId);$values[$key]=$value??'';}$rows[]=$values;}
        $tables[$name]=['columns'=>$keys,'rows'=>$rows];
    }return $tables;
}

function studio_export_xml(string $value):string
{
    return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u','',$value)??'',ENT_XML1|ENT_QUOTES,'UTF-8');
}

function studio_export_column(int $n):string
{
    $name='';do{$name=chr(65+$n%26).$name;$n=intdiv($n,26)-1;}while($n>=0);return $name;
}

function studio_export_workbook(array $tables,string $path):void
{
    $zip=new ZipArchive();if($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new RuntimeException('Could not prepare your spreadsheet.');
    $sheets='';$rels='';$types='';$n=0;
    try{foreach($tables as $name=>$table){$n++;$columns=[];
        foreach($table['columns'] as $key){$parts=1;foreach($table['rows'] as $row)$parts=max($parts,(int)ceil(mb_strlen((string)($row[$key]??''))/30000));for($i=0;$i<$parts;$i++)$columns[]=[$key,$i];}
        $xml='<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" state="frozen"/></sheetView></sheetViews><sheetData>';
        $rows=array_merge([null],$table['rows']);
        foreach($rows as $r=>$row){$xml.='<row r="'.($r+1).'">';foreach($columns as $c=>[$key,$part]){
            $value=$row===null?ucwords(str_replace('_',' ',preg_replace('/_minor$/',' amount',$key))).($part?' (continued '.($part+1).')':''):mb_substr((string)($row[$key]??''),$part*30000,30000);
            if($row!==null && $part===0 && str_ends_with($key,'_minor') && $value!==''){
                $xml.='<c r="'.studio_export_column($c).($r+1).'"><v>'.intdiv((int)$value,100).'.'.str_pad((string)((int)$value%100),2,'0',STR_PAD_LEFT).'</v></c>';continue;
            }
            // Inline strings keep =,+,-,@ and leading zeroes as literal data.
            $xml.='<c r="'.studio_export_column($c).($r+1).'" t="inlineStr"><is><t xml:space="preserve">'.studio_export_xml($value).'</t></is></c>';
        }$xml.='</row>';}$xml.='</sheetData></worksheet>';
        $zip->addFromString('xl/worksheets/sheet'.$n.'.xml',$xml);
        $sheets.='<sheet name="'.studio_export_xml($name).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
        $rels.='<Relationship Id="rId'.$n.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
        $types.='<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
    }
    $zip->addFromString('[Content_Types].xml','<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'.$types.'</Types>');
    $zip->addFromString('_rels/.rels','<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml','<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$sheets.'</sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels','<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels.'</Relationships>');
    }finally{if(!$zip->close())throw new RuntimeException('The spreadsheet could not be finished.');}
}

function studio_export_images(PDO $pdo,int $studioId,string $path):void
{
    $q=$pdo->prepare('SELECT i.id,i.storage_path,i.original_name,a.id artwork_id,a.inventory_id,a.title FROM artwork_images i JOIN artworks a ON a.id=i.artwork_id WHERE a.studio_id=? ORDER BY a.id,i.sort_order,i.id');$q->execute([$studioId]);
    $zip=new ZipArchive();if($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new RuntimeException('Could not prepare your images.');
    $missing=[];$count=0;
    try{foreach($q->fetchAll() as $row){
        $relative=str_replace('\\','/',(string)$row['storage_path']);
        if(!str_starts_with($relative,'assets/signup-samples/')&&!preg_match('~^(?:private|uploads)/'.preg_quote((string)$studioId,'~').'/~',$relative))throw new RuntimeException('An image is outside this studio.');
        $absolute=media_absolute_path($relative);$real=realpath($absolute);
        $root=realpath(str_starts_with($relative,'private/')?media_storage_root().DIRECTORY_SEPARATOR.$studioId:(str_starts_with($relative,'uploads/')?public_path('uploads/'.$studioId):public_path('assets/signup-samples')));
        if($real===false||$root===false||!str_starts_with(str_replace('\\','/',$real),rtrim(str_replace('\\','/',$root),'/').'/')||!is_file($real)){$missing[]='Work '.$row['artwork_id'].' — '.$row['title'].': '.$row['original_name'];continue;}
        $folder=$row['artwork_id'].'-'.preg_replace('/[^\pL\pN._-]+/u','-',mb_substr((string)$row['title'],0,70));
        $file=$row['id'].'-'.preg_replace('/[^\pL\pN._-]+/u','-',basename((string)$row['original_name']));
        // (20 Dec) A name without an ending (some sample images) gets the stored file's ending, so the computer can open it.
        if(pathinfo($file,PATHINFO_EXTENSION)===''&&($ext=strtolower(pathinfo($real,PATHINFO_EXTENSION)))!=='')$file.='.'.$ext;
        if(!$zip->addFile($real,$folder.'/'.$file))throw new RuntimeException('An image could not be added.');$count++;
    }
    $zip->addFromString('Read me.txt',"Museum.Studio artwork images\r\nImages included: $count\r\n".($missing?"Unavailable source images (not included):\r\n".implode("\r\n",$missing):'All recorded artwork images were included.'));
    }finally{if(!$zip->close())throw new RuntimeException('The image download could not be finished.');}
}

function studio_export_download(array $user):never
{
    require_capability($user,'studio.export');
    $kind=(string)($_GET['kind']??'records');if(!in_array($kind,['records','images'],true)){http_response_code(400);exit('Choose records or images.');}
    $path=tempnam(sys_get_temp_dir(),'museum-export-');
    if($path===false)throw new RuntimeException('Could not prepare your download.');
    try{
        $sid=(int)$user['studio_id'];
        if($kind==='images')studio_export_images(db(),$sid,$path);else studio_export_workbook(studio_export_tables(db(),$sid),$path);
        header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
        header('Content-Type: '.($kind==='images'?'application/zip':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
        header('Content-Disposition: attachment; filename="Museum.Studio-'.$kind.'-'.studio_today($sid).($kind==='images'?'.zip':'.xlsx').'"');
        // (20 Dec) A whole-page output buffer would hold the entire download in memory (a 40 MB images zip broke the
        // 128 MB limit and sent an empty 500). Drop the unlimited buffers on top; the crash guard below them stays.
        while(ob_get_level()>0){$st=ob_get_status();if((int)($st['chunk_size']??0)>0||!@ob_end_clean())break;}
        clearstatcache(true,$path);header('Content-Length: '.filesize($path));readfile($path);
    }finally{unlink($path);}exit;
}
