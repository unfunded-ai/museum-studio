<?php

declare(strict_types=1);

defined('STUDIO_OPS')||exit;

/** @return list<list<string>> */
function streamlined_csv_rows(string $csv):array
{
    $stream=fopen('php://temp','w+b');
    if($stream===false)throw new GovernmentTaxImportException('tax_source_parser_invalid');
    fwrite($stream,$csv);rewind($stream);$rows=[];
    while(($row=fgetcsv($stream,null,',','"',''))!==false){
        if($row===[null]||$row===[])continue;
        $rows[]=array_map(static fn($value):string=>trim((string)$value),$row);
    }
    fclose($stream);return$rows;
}

function streamlined_state_fips(string $stateCode):string
{
    $codes=['AL'=>'01','AK'=>'02','AZ'=>'04','AR'=>'05','CA'=>'06','CO'=>'08','CT'=>'09','DE'=>'10','DC'=>'11','FL'=>'12','GA'=>'13','HI'=>'15','ID'=>'16','IL'=>'17','IN'=>'18','IA'=>'19','KS'=>'20','KY'=>'21','LA'=>'22','ME'=>'23','MD'=>'24','MA'=>'25','MI'=>'26','MN'=>'27','MS'=>'28','MO'=>'29','MT'=>'30','NE'=>'31','NV'=>'32','NH'=>'33','NJ'=>'34','NM'=>'35','NY'=>'36','NC'=>'37','ND'=>'38','OH'=>'39','OK'=>'40','OR'=>'41','PA'=>'42','RI'=>'44','SC'=>'45','SD'=>'46','TN'=>'47','TX'=>'48','UT'=>'49','VT'=>'50','VA'=>'51','WA'=>'53','WV'=>'54','WI'=>'55','WY'=>'56'];
    $stateCode=strtoupper($stateCode);
    if(!isset($codes[$stateCode]))throw new GovernmentTaxImportException('tax_source_jurisdiction_invalid');
    return$codes[$stateCode];
}

function streamlined_decimal_rate_to_millionths(string $rate):int
{
    if(preg_match('/^(0|1)(?:\.(\d{1,6}))?$/',trim($rate),$matches)!==1)throw new GovernmentTaxImportException('tax_source_rate_invalid');
    $whole=(int)$matches[1];$fraction=str_pad((string)($matches[2]??''),6,'0');
    $millionths=$whole*1000000+(int)$fraction;
    if($millionths<0||$millionths>1000000)throw new GovernmentTaxImportException('tax_source_rate_invalid');
    return$millionths;
}

function streamlined_rate_level(string $authority):string
{
    if($authority==='45')return'state';
    if($authority==='00')return'county';
    if(in_array($authority,['01','02','03','04','05','06','07','08','09'],true))return'city';
    return'special';
}

/** @return list<array<string,mixed>> */
function streamlined_parse_rate_csv(string $csv,string $stateCode):array
{
    $fips=streamlined_state_fips($stateCode);$parsed=[];$sequence=0;
    foreach(streamlined_csv_rows($csv)as$row){
        $sequence++;
        if(count($row)<9||$row[0]!==$fips||preg_match('/^\d{8}$/',$row[7])!==1||preg_match('/^\d{8}$/',$row[8])!==1||$row[7]>$row[8])throw new GovernmentTaxImportException('tax_source_parser_invalid');
        $parsed[]=[
            'state_code'=>strtoupper($stateCode),'authority'=>$row[1],'source_jurisdiction_id'=>$row[1].':'.$row[2],
            'jurisdiction_code'=>$row[2],'level'=>streamlined_rate_level($row[1]),
            'intrastate_rate_millionths'=>streamlined_decimal_rate_to_millionths($row[3]),
            'interstate_rate_millionths'=>streamlined_decimal_rate_to_millionths($row[4]),
            'rate_millionths'=>streamlined_decimal_rate_to_millionths($row[3]),
            'effective_from'=>$row[7],'effective_to'=>$row[8],'sequence'=>$sequence,
        ];
    }
    if($parsed===[])throw new GovernmentTaxImportException('tax_source_row_count_invalid');
    return$parsed;
}

/** @param list<string> $row @return array<string,mixed> */
function streamlined_parse_boundary_record(array $row,string $stateCode,int $sequence):array
{
    $fips=streamlined_state_fips($stateCode);
    if(count($row)<29||!in_array($row[0],['A','4','Z'],true)||$row[22]!==$fips||preg_match('/^\d{8}$/',$row[1])!==1||preg_match('/^\d{8}$/',$row[2])!==1||$row[1]>$row[2])throw new GovernmentTaxImportException('tax_source_parser_invalid');
    $references=['45:'.$row[22]];
    if(($row[24]??'')!=='')$references[]='00:'.$row[24];
    if(($row[25]??'')!=='')$references[]='code:'.$row[25];
    for($index=29;$index<count($row);$index+=3){
        $code=(string)($row[$index+1]??'');$authority=(string)($row[$index+2]??'');
        if($code!==''&&$authority!=='')$references[]='code:'.$code;
    }
    $parsed=[
        'record_type'=>$row[0],'effective_from'=>$row[1],'effective_to'=>$row[2],
        'composite_id'=>$row[21],'references'=>array_values(array_unique($references)),'sequence'=>$sequence,
    ];
    if($row[0]==='A'){
        $blankRange=$row[3]===''&&$row[4]==='';$oneBlank=($row[3]==='')!==($row[4]==='');
        if($oneBlank||(!$blankRange&&(!streamlined_address_number_is_valid($row[3])||!streamlined_address_number_is_valid($row[4])||streamlined_address_compare($row[3],$row[4])>0))||!in_array($row[5],['O','E','B'],true)||trim($row[7])===''||preg_match('/^\d{5}$/',$row[15])!==1||($row[16]!==''&&preg_match('/^\d{4}$/',$row[16])!==1))throw new GovernmentTaxImportException('tax_source_parser_invalid');
        return$parsed+[
            'usable'=>!$blankRange,
            'address_low'=>$row[3],'address_high'=>$row[4],'parity'=>$row[5],
            'street_predirectional'=>streamlined_address_token($row[6]),'street_name'=>streamlined_address_token($row[7]),
            'street_suffix'=>streamlined_address_token($row[8]),'street_postdirectional'=>streamlined_address_token($row[9]),
            'secondary_abbreviation'=>streamlined_address_token($row[10]),'secondary_low'=>streamlined_address_token($row[11]),
            'secondary_high'=>streamlined_address_token($row[12]),'secondary_parity'=>streamlined_address_token($row[13]),
            'city_name'=>streamlined_address_token($row[14]),'postal_code'=>$row[15],'plus4'=>$row[16],
        ];
    }
    if(preg_match('/^\d{5}$/',$row[17])!==1||preg_match('/^\d{5}$/',$row[19])!==1||$row[17]>$row[19]||($row[18]!==''&&preg_match('/^\d{4}$/',$row[18])!==1)||($row[20]!==''&&preg_match('/^\d{4}$/',$row[20])!==1))throw new GovernmentTaxImportException('tax_source_parser_invalid');
    return$parsed+[
        'zip_low'=>$row[17],'plus4_low'=>$row[18],
        'zip_high'=>$row[19],'plus4_high'=>$row[20],
    ];
}

require_once __DIR__.'/../government_tax_address.php';

function streamlined_address_token(string $value):string
{
    return government_tax_address_token($value);
}

function streamlined_address_number_is_valid(string $value):bool
{
    return government_tax_address_number_is_valid($value);
}

function streamlined_address_compare(string $left,string $right):int
{
    return government_tax_address_compare($left,$right);
}

/** @return list<array<string,mixed>> */
function streamlined_parse_boundary_csv(string $csv,string $stateCode):array
{
    $parsed=[];$sequence=0;
    foreach(streamlined_csv_rows($csv)as$row)$parsed[]=streamlined_parse_boundary_record($row,$stateCode,++$sequence);
    if($parsed===[])throw new GovernmentTaxImportException('tax_source_row_count_invalid');
    return$parsed;
}

function streamlined_date_key(DateTimeImmutable $at):string{return$at->format('Ymd');}

function streamlined_discover_artifact_url(string $directoryHtml,string $stateCode,string $kind,string $directoryUrl):string
{
    $stateCode=strtoupper($stateCode);$kind=strtoupper($kind);
    if(preg_match('/^[A-Z]{2}$/',$stateCode)!==1||!in_array($kind,['R','B'],true)||!str_ends_with($directoryUrl,'/'))throw new GovernmentTaxImportException('tax_source_parser_invalid');
    preg_match_all('/\b'.preg_quote($stateCode,'/').preg_quote($kind,'/').'(20\d{2})Q([1-4])[A-Z0-9_-]*\.(?:zip|csv)\b/i',$directoryHtml,$matches,PREG_SET_ORDER);
    if($matches===[])throw new GovernmentTaxImportException('tax_source_artifact_missing');
    usort($matches,static fn(array$a,array$b):int=>[(int)$b[1],(int)$b[2],strtoupper($b[0])]<=>[(int)$a[1],(int)$a[2],strtoupper($a[0])]);
    return$directoryUrl.$matches[0][0];
}

function streamlined_discover_zip_url(string $directoryHtml,string $stateCode,string $kind,string $directoryUrl):string
{
    return streamlined_discover_artifact_url($directoryHtml,$stateCode,$kind,$directoryUrl);
}

function streamlined_storage_date(string $date):?string
{
    if($date==='99991231')return null;
    if(preg_match('/^(\d{4})(\d{2})(\d{2})$/',$date,$parts)!==1||!checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]))throw new GovernmentTaxImportException('tax_source_dates_invalid');
    return$parts[1].'-'.$parts[2].'-'.$parts[3].' 00:00:00';
}

/** @return array<string,mixed> */
function streamlined_build_artifact(array $source,string $rateCsv,string $boundaryCsv,DateTimeImmutable $now,string $rateUrl,string $boundaryUrl):array
{
    $state=strtoupper((string)($source['jurisdiction_code']??''));
    $rates=streamlined_parse_rate_csv($rateCsv,$state);$boundaries=streamlined_parse_boundary_csv($boundaryCsv,$state);
    $jurisdictions=[];
    foreach($rates as$rate){
        $id=(string)$rate['source_jurisdiction_id'];
        $jurisdictions[$id]=['source_jurisdiction_id'=>$id,'level'=>$rate['level'],'name'=>$id,'parent_source_jurisdiction_id'=>$rate['level']==='state'?null:'45:'.streamlined_state_fips($state)];
    }
    $normalizedBoundaries=[];$normalizedAddressBoundaries=[];
    foreach($boundaries as$boundary){
        if($boundary['record_type']==='A'&&!($boundary['usable']??false)){if((string)$boundary['effective_to']>=$now->format('Ymd'))throw new GovernmentTaxImportException('tax_source_parser_invalid');continue;}
        foreach((array)$boundary['references']as$reference){
            $sourceId=$reference;
            if(str_starts_with($reference,'code:')){
                $code=substr($reference,5);$sourceId='';
                foreach($rates as$rate)if((string)$rate['jurisdiction_code']===$code){$sourceId=(string)$rate['source_jurisdiction_id'];break;}
                if($sourceId==='')throw new GovernmentTaxImportException('tax_rate_unsupported');
            }
            $dates=['effective_from'=>streamlined_storage_date((string)$boundary['effective_from']),'effective_to'=>streamlined_storage_date((string)$boundary['effective_to'])];
            if($boundary['record_type']==='A'){
                $normalizedAddressBoundaries[]=$dates+[
                    'source_jurisdiction_id'=>$sourceId,'address_low'=>$boundary['address_low'],'address_high'=>$boundary['address_high'],'parity'=>$boundary['parity'],
                    'street_predirectional'=>$boundary['street_predirectional']?:null,'street_name'=>$boundary['street_name'],'street_suffix'=>$boundary['street_suffix']?:null,
                    'street_postdirectional'=>$boundary['street_postdirectional']?:null,'secondary_abbreviation'=>$boundary['secondary_abbreviation']?:null,
                    'secondary_low'=>$boundary['secondary_low']?:null,'secondary_high'=>$boundary['secondary_high']?:null,'secondary_parity'=>$boundary['secondary_parity']?:null,
                    'city_name'=>$boundary['city_name'],'postal_code'=>$boundary['postal_code'],'plus4'=>$boundary['plus4']?:null,
                ];
            }else{
                $normalizedBoundaries[]=$dates+[
                    'source_jurisdiction_id'=>$sourceId,'postal_code'=>$boundary['zip_low'],'postal_code_high'=>$boundary['zip_high'],
                    'plus4_low'=>$boundary['plus4_low']===''?null:$boundary['plus4_low'],'plus4_high'=>$boundary['plus4_high']===''?null:$boundary['plus4_high'],
                ];
            }
        }
    }
    $normalizedRates=[];
    foreach($rates as$rate)$normalizedRates[]=[
        'source_jurisdiction_id'=>$rate['source_jurisdiction_id'],'rate_millionths'=>$rate['rate_millionths'],
        'effective_from'=>streamlined_storage_date((string)$rate['effective_from']),'effective_to'=>streamlined_storage_date((string)$rate['effective_to']),
    ];
    $freshness=max(1,(int)($source['freshness_limit_hours']??2304));$expires=$now->modify("+{$freshness} hours");
    return[
        'body'=>$rateCsv."\0".$boundaryCsv,'bytes'=>strlen($rateCsv)+strlen($boundaryCsv),
        'sha256'=>hash('sha256',$rateCsv."\0".$boundaryCsv),'official_url'=>$rateUrl,
        'related_official_urls'=>[$boundaryUrl],'parser_version'=>'streamlined-v1.1.0',
        'row_count'=>count($rates)+count($boundaries),'minimum_row_count'=>2,
        'effective_from'=>$now->format('Y-m-d H:i:s'),'effective_to'=>null,'expires_at'=>$expires->format('Y-m-d H:i:s'),
        'rate_millionths'=>array_map(static fn(array$rate):int=>(int)$rate['rate_millionths'],$rates),
        'jurisdictions'=>array_values($jurisdictions),'rates'=>$normalizedRates,'boundaries'=>$normalizedBoundaries,'address_boundaries'=>$normalizedAddressBoundaries,
    ];
}

function streamlined_extract_single_csv_to_path(string $zipBody):string
{
    if(!class_exists('ZipArchive'))throw new GovernmentTaxImportException('tax_source_zip_unavailable');
    $path=tempnam(sys_get_temp_dir(),'museum-tax-zip-');
    if($path===false)throw new GovernmentTaxImportException('tax_source_zip_unavailable');
    try{
        if(file_put_contents($path,$zipBody)!==strlen($zipBody))throw new GovernmentTaxImportException('tax_source_zip_invalid');
        return streamlined_extract_single_csv_file_to_path($path);
    }
    finally{if(is_file($path))unlink($path);}
}

function streamlined_extract_single_csv_file_to_path(string $zipPath):string
{
    if(!class_exists('ZipArchive')||!is_file($zipPath))throw new GovernmentTaxImportException('tax_source_zip_unavailable');
    $zip=new ZipArchive();if($zip->open($zipPath)!==true)throw new GovernmentTaxImportException('tax_source_zip_invalid');$csvPath=null;
    try{
        $names=[];$csvIndexes=[];
        for($index=0;$index<$zip->numFiles;$index++){$name=(string)$zip->getNameIndex($index);$names[]=$name;if(str_ends_with(strtolower($name),'.csv'))$csvIndexes[]=$index;}
        if(!government_tax_zip_entry_names_are_safe($names)||count($csvIndexes)!==1)throw new GovernmentTaxImportException('tax_source_zip_invalid');
        $input=$zip->getStream($names[$csvIndexes[0]]);if(!is_resource($input))throw new GovernmentTaxImportException('tax_source_zip_invalid');
        $csvPath=tempnam(sys_get_temp_dir(),'fbc');if($csvPath===false)throw new GovernmentTaxImportException('tax_source_zip_unavailable');
        $output=fopen($csvPath,'wb');if($output===false)throw new GovernmentTaxImportException('tax_source_zip_unavailable');$bytes=0;
        try{
            while(!feof($input)){$chunk=fread($input,1048576);if($chunk===false)throw new GovernmentTaxImportException('tax_source_zip_invalid');$bytes+=strlen($chunk);if($bytes>536870912)throw new GovernmentTaxImportException('tax_source_zip_too_large');if($chunk!==''&&fwrite($output,$chunk)!==strlen($chunk))throw new GovernmentTaxImportException('tax_source_zip_invalid');}
        }finally{fclose($input);fclose($output);}
        if($bytes===0)throw new GovernmentTaxImportException('tax_source_zip_invalid');return$csvPath;
    }catch(Throwable$exception){if(is_string($csvPath)&&is_file($csvPath))unlink($csvPath);throw$exception;}
    finally{$zip->close();}
}

function streamlined_extract_single_csv(string $zipBody):string
{
    $path=streamlined_extract_single_csv_to_path($zipBody);
    try{$csv=file_get_contents($path);if(!is_string($csv)||$csv==='')throw new GovernmentTaxImportException('tax_source_zip_invalid');return$csv;}
    finally{if(is_file($path))unlink($path);}
}

function streamlined_materialize_csv_path(array $download):string
{
    $url=strtolower((string)($download['official_url']??''));$body=$download['body']??null;
    if(!is_string($body)||$body==='')throw new GovernmentTaxImportException('tax_source_empty');
    if(str_ends_with($url,'.zip'))return streamlined_extract_single_csv_to_path($body);
    if(!str_ends_with($url,'.csv'))throw new GovernmentTaxImportException('tax_source_format_invalid');
    $path=tempnam(sys_get_temp_dir(),'fbc');if($path===false)throw new GovernmentTaxImportException('tax_source_parser_invalid');
    if(file_put_contents($path,$body)!==strlen($body)){unlink($path);throw new GovernmentTaxImportException('tax_source_parser_invalid');}
    return$path;
}

function streamlined_materialize_download_path(array $download):string
{
    $path=(string)($download['path']??'');$url=strtolower((string)($download['official_url']??''));
    if(!is_file($path))throw new GovernmentTaxImportException('tax_source_empty');
    if(str_ends_with($url,'.csv'))return$path;
    if(str_ends_with($url,'.zip'))return streamlined_extract_single_csv_file_to_path($path);
    throw new GovernmentTaxImportException('tax_source_format_invalid');
}

function streamlined_write_spool_row($handle,array $row):void
{
    $line=json_encode($row,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
    if(fwrite($handle,$line)!==strlen($line))throw new GovernmentTaxImportException('tax_source_normalized_invalid');
}

function streamlined_state_api_id(string $state):int
{
    $states=['AL','AK','AZ','AR','CA','CO','CT','DE','FL','GA','HI','ID','IL','IN','IA','KS','KY','LA','ME','MD','MA','MI','MN','MS','MO','MT','NE','NV','NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC','SD','TN','TX','UT','VT','VA','WA','WV','WI','WY'];
    $index=array_search(strtoupper($state),$states,true);
    if($index===false)throw new GovernmentTaxImportException('tax_source_jurisdiction_invalid');
    return$index+1;
}

function streamlined_select_taxability_matrix_version(string $json,string $state):array
{
    try{$rows=json_decode($json,true,64,JSON_THROW_ON_ERROR);}catch(Throwable){throw new GovernmentTaxImportException('tax_source_parser_invalid');}
    if(!is_array($rows))throw new GovernmentTaxImportException('tax_source_parser_invalid');
    $stateId=streamlined_state_api_id($state);$published=[];
    foreach($rows as$row)if(is_array($row)&&(int)($row['stateId']??0)===$stateId&&!empty($row['published'])&&(int)($row['formId']??0)>0&&is_numeric($row['version']??null))$published[]=$row;
    if($published===[])throw new GovernmentTaxImportException('tax_source_normalized_missing');
    usort($published,static fn(array$a,array$b):int=>(float)$b['version']<=>(float)$a['version']);$selected=$published[0];
    $version=rtrim(rtrim(number_format((float)$selected['version'],4,'.',''),'0'),'.');
    return['form_id'=>(int)$selected['formId'],'state_id'=>$stateId,'version'=>$version];
}

function streamlined_parse_taxability_matrix_rows(string $json,string $state,array $matrixVersion,DateTimeImmutable $now):array
{
    try{$rows=json_decode($json,true,128,JSON_THROW_ON_ERROR);}catch(Throwable){throw new GovernmentTaxImportException('tax_source_parser_invalid');}
    if(!is_array($rows))throw new GovernmentTaxImportException('tax_source_parser_invalid');
    $shippingRow=null;
    foreach($rows as$row)if(is_array($row)&&(int)($row['tOriginId']??0)===6){$shippingRow=$row;break;}
    if(!is_array($shippingRow))throw new GovernmentTaxImportException('tax_source_normalized_missing');
    $treatment=null;$citation='';
    foreach((array)($shippingRow['displayColumns']??[])as$column){if(!is_array($column))continue;$order=(int)($column['orderId']??0);if($order===3)$treatment=trim((string)($column['value']??''));if($order===4)$citation=trim(strip_tags((string)($column['value']??'')));}
    if(!in_array($treatment,['0','1'],true)||$citation==='')throw new GovernmentTaxImportException('tax_source_normalized_missing');
    $effective=$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');$version=preg_replace('/[^0-9_]+/','_',str_replace('.','_',(string)$matrixVersion['version']));
    return[
        'product_rule'=>['kind'=>'product_rule','product_category'=>'fine_art','taxability_state'=>'taxable','reason_code'=>'sst_matrix_'.$version.'_tangible_personal_property','effective_from'=>$effective,'effective_to'=>null],
        'shipping_rule'=>['kind'=>'shipping_rule','shipping_taxability'=>$treatment==='1'?'taxable':'exempt','reason_code'=>'sst_matrix_'.$version.'_shipping_'.($treatment==='1'?'included':'excluded'),'effective_from'=>$effective,'effective_to'=>null],
        'citation'=>$citation,
    ];
}

function streamlined_fetch_taxability_matrix(array $source,string $state,DateTimeImmutable $now,PaymentHttpTransport $http):array
{
    $base=rtrim((string)($source['taxability_api_url']??''),'/').'/';$stateId=streamlined_state_api_id($state);
    $versionsUrl=$base.'forms/State/'.$stateId.'/FormType/1/Versions';$versions=government_tax_fetch_registered_url($source,$http,$versionsUrl);$selected=streamlined_select_taxability_matrix_version((string)$versions['body'],$state);
    $rowsUrl=$base.'forms/'.$selected['form_id'].'/rows';$rows=government_tax_fetch_registered_url($source,$http,$rowsUrl);$rules=streamlined_parse_taxability_matrix_rows((string)$rows['body'],$state,$selected,$now);
    return$rules+['version'=>$selected['version'],'sha256'=>hash('sha256',(string)$versions['sha256']."\0".(string)$rows['sha256']),'bytes'=>(int)$versions['bytes']+(int)$rows['bytes'],'official_urls'=>[$versionsUrl,$rowsUrl]];
}

function streamlined_append_taxability_rules(array $artifact,array $rules):array
{
    $path=(string)($artifact['normalized_spool_path']??'');$output=fopen($path,'ab');if($output===false)throw new GovernmentTaxImportException('tax_source_normalized_invalid');
    try{streamlined_write_spool_row($output,(array)$rules['product_rule']);streamlined_write_spool_row($output,(array)$rules['shipping_rule']);}finally{fclose($output);}
    $artifact['row_count']=(int)$artifact['row_count']+2;$artifact['parser_version']='streamlined-v1.2.0';
    return$artifact;
}

/** @return array<string,mixed> */
function streamlined_build_spooled_artifact_from_paths(array $source,string $ratePath,string $boundaryPath,DateTimeImmutable $now,string $rateUrl,string $boundaryUrl):array
{
    $rateBytes=filesize($ratePath);
    if(!is_int($rateBytes)||$rateBytes<1||$rateBytes>20971520)throw new GovernmentTaxImportException('tax_source_too_large');
    $rateCsv=file_get_contents($ratePath);if(!is_string($rateCsv))throw new GovernmentTaxImportException('tax_source_parser_invalid');
    $state=strtoupper((string)($source['jurisdiction_code']??''));$rates=streamlined_parse_rate_csv($rateCsv,$state);unset($rateCsv);
    $jurisdictions=[];$codeToSourceId=[];
    foreach($rates as$rate){
        $id=(string)$rate['source_jurisdiction_id'];$codeToSourceId[(string)$rate['jurisdiction_code']]=$id;
        $jurisdictions[$id]=['kind'=>'jurisdiction','source_jurisdiction_id'=>$id,'level'=>$rate['level'],'name'=>$id,'parent_source_jurisdiction_id'=>$rate['level']==='state'?null:'45:'.streamlined_state_fips($state)];
    }
    $created=government_tax_create_normalized_spool();$spool=$created['path'];$output=$created['handle'];
    $boundaryRows=0;
    try{
        foreach($jurisdictions as$row)streamlined_write_spool_row($output,$row);
        foreach($rates as$rate)streamlined_write_spool_row($output,[
            'kind'=>'rate','source_jurisdiction_id'=>$rate['source_jurisdiction_id'],'rate_millionths'=>$rate['rate_millionths'],
            'effective_from'=>streamlined_storage_date((string)$rate['effective_from']),'effective_to'=>streamlined_storage_date((string)$rate['effective_to']),
        ]);
        $input=fopen($boundaryPath,'rb');if($input===false)throw new GovernmentTaxImportException('tax_source_parser_invalid');
        try{
            while(($fields=fgetcsv($input,null,',','"',''))!==false){
                if($fields===[null]||$fields===[])continue;
                $row=streamlined_parse_boundary_record(array_map(static fn($value):string=>trim((string)$value),$fields),$state,++$boundaryRows);
                if($row['record_type']==='A'&&!($row['usable']??false)){if((string)$row['effective_to']>=$now->format('Ymd'))throw new GovernmentTaxImportException('tax_source_parser_invalid');continue;}
                foreach($row['references']as$reference){
                    $sourceId=str_starts_with($reference,'code:')?($codeToSourceId[substr($reference,5)]??''):$reference;
                    if($sourceId===''||!isset($jurisdictions[$sourceId]))throw new GovernmentTaxImportException('tax_rate_unsupported');
                    $dates=['effective_from'=>streamlined_storage_date((string)$row['effective_from']),'effective_to'=>streamlined_storage_date((string)$row['effective_to'])];
                    if($row['record_type']==='A'){
                        streamlined_write_spool_row($output,$dates+[
                            'kind'=>'address_boundary','source_jurisdiction_id'=>$sourceId,'address_low'=>$row['address_low'],'address_high'=>$row['address_high'],'parity'=>$row['parity'],
                            'street_predirectional'=>$row['street_predirectional']?:null,'street_name'=>$row['street_name'],'street_suffix'=>$row['street_suffix']?:null,
                            'street_postdirectional'=>$row['street_postdirectional']?:null,'secondary_abbreviation'=>$row['secondary_abbreviation']?:null,
                            'secondary_low'=>$row['secondary_low']?:null,'secondary_high'=>$row['secondary_high']?:null,'secondary_parity'=>$row['secondary_parity']?:null,
                            'city_name'=>$row['city_name'],'postal_code'=>$row['postal_code'],'plus4'=>$row['plus4']?:null,
                        ]);
                    }else{
                        streamlined_write_spool_row($output,$dates+[
                            'kind'=>'boundary','source_jurisdiction_id'=>$sourceId,'postal_code'=>$row['zip_low'],'postal_code_high'=>$row['zip_high'],
                            'plus4_low'=>$row['plus4_low']===''?null:$row['plus4_low'],'plus4_high'=>$row['plus4_high']===''?null:$row['plus4_high'],
                        ]);
                    }
                }
            }
            if(!feof($input))throw new GovernmentTaxImportException('tax_source_parser_invalid');
        }finally{fclose($input);}
        if($boundaryRows===0)throw new GovernmentTaxImportException('tax_source_row_count_invalid');
    }catch(Throwable$exception){fclose($output);unlink($spool);throw$exception;}
    fclose($output);
    $freshness=max(1,(int)($source['freshness_limit_hours']??2304));$expires=$now->modify("+{$freshness} hours");
    return[
        'body'=>'','bytes'=>(int)$rateBytes+(int)filesize($boundaryPath),
        'sha256'=>hash('sha256',(string)hash_file('sha256',$ratePath)."\0".(string)hash_file('sha256',$boundaryPath)),'official_url'=>$rateUrl,
        'related_official_urls'=>[$boundaryUrl],'parser_version'=>'streamlined-v1.1.0','row_count'=>count($rates)+$boundaryRows,'minimum_row_count'=>2,
        'effective_from'=>$now->format('Y-m-d H:i:s'),'effective_to'=>null,'expires_at'=>$expires->format('Y-m-d H:i:s'),
        'rate_millionths'=>array_map(static fn(array$rate):int=>(int)$rate['rate_millionths'],$rates),'normalized_spool_path'=>$spool,
    ];
}

/** @return array<string,mixed> */
function government_tax_adapter_streamlined_v1(array $source,array $rateDirectory,DateTimeImmutable $now,PaymentHttpTransport $http):array
{
    $state=strtoupper((string)($source['jurisdiction_code']??''));
    $rateDirectoryUrl=(string)($source['rate_directory_url']??'');$boundaryDirectoryUrl=(string)($source['boundary_directory_url']??'');
    if((string)($rateDirectory['official_url']??'')!==$rateDirectoryUrl)throw new GovernmentTaxImportException('tax_source_url_rejected');
    $boundaryDirectory=government_tax_fetch_registered_url($source,$http,$boundaryDirectoryUrl);
    $rateUrl=streamlined_discover_artifact_url((string)$rateDirectory['body'],$state,'R',$rateDirectoryUrl);
    $boundaryUrl=streamlined_discover_artifact_url((string)$boundaryDirectory['body'],$state,'B',$boundaryDirectoryUrl);
    $rateDownload=null;$boundaryDownload=null;$ratePath=null;$boundaryPath=null;$matrix=streamlined_fetch_taxability_matrix($source,$state,$now,$http);
    try{
        $rateDownload=government_tax_fetch_registered_url_to_path($source,$http,$rateUrl);$boundaryDownload=government_tax_fetch_registered_url_to_path($source,$http,$boundaryUrl);
        $ratePath=streamlined_materialize_download_path($rateDownload);$boundaryPath=streamlined_materialize_download_path($boundaryDownload);
        $artifact=streamlined_append_taxability_rules(streamlined_build_spooled_artifact_from_paths($source,$ratePath,$boundaryPath,$now,$rateUrl,$boundaryUrl),$matrix);
    }finally{
        $paths=[$ratePath,$boundaryPath,is_array($rateDownload)?($rateDownload['path']??null):null,is_array($boundaryDownload)?($boundaryDownload['path']??null):null];
        foreach(array_unique(array_filter($paths,is_string(...)))as$path)if(is_file($path))unlink($path);
    }
    $artifact['bytes']=(int)$rateDownload['bytes']+(int)$boundaryDownload['bytes']+(int)$matrix['bytes'];
    $artifact['sha256']=hash('sha256',(string)$rateDownload['sha256']."\0".(string)$boundaryDownload['sha256']."\0".(string)$matrix['sha256']);
    $artifact['related_official_urls']=array_values(array_unique(array_merge((array)($artifact['related_official_urls']??[]),(array)$matrix['official_urls'])));
    return$artifact;
}

/** @return array{total_rate_millionths:int,components:array<string,int>,boundary:array<string,mixed>} */
function streamlined_lookup(array $rates,array $boundaries,string $zip,?string $plus4,DateTimeImmutable $at,bool $interstate=false):array
{
    if(preg_match('/^\d{5}$/',$zip)!==1||($plus4!==null&&preg_match('/^\d{4}$/',$plus4)!==1))throw new GovernmentTaxImportException('tax_boundary_invalid');
    $date=streamlined_date_key($at);$matches=[];
    foreach($boundaries as$boundary){
        if($date<(string)$boundary['effective_from']||$date>(string)$boundary['effective_to'])continue;
        $type=(string)$boundary['record_type'];if($type==='A')continue;
        if($zip<(string)$boundary['zip_low']||$zip>(string)$boundary['zip_high'])continue;
        if($type==='4'){
            if($plus4===null)continue;
            $low=(string)$boundary['plus4_low'];$high=(string)$boundary['plus4_high'];
            if($plus4<$low||$plus4>$high)continue;
        }
        $boundary['specificity']=$type==='4'?2:1;$matches[]=$boundary;
    }
    if($matches===[])throw new GovernmentTaxImportException('tax_boundary_unsupported');
    usort($matches,static fn(array$a,array$b):int=>[$b['specificity'],$b['effective_from'],$b['sequence']]<=>[$a['specificity'],$a['effective_from'],$a['sequence']]);
    return streamlined_resolve_rates_for_boundary($rates,$matches[0],$date,$interstate);
}

/** @return array{total_rate_millionths:int,components:array<string,int>,boundary:array<string,mixed>} */
function streamlined_resolve_rates_for_boundary(array $rates,array $boundary,string $date,bool $interstate):array
{
    $components=[];
    foreach((array)$boundary['references']as$reference){
        $candidates=[];
        foreach($rates as$rate){
            $matchesReference=(string)$rate['source_jurisdiction_id']===$reference||str_starts_with($reference,'code:')&&(string)$rate['jurisdiction_code']===substr($reference,5);
            if(!$matchesReference||$date<(string)$rate['effective_from']||$date>(string)$rate['effective_to'])continue;
            $candidates[]=$rate;
        }
        if($candidates===[])throw new GovernmentTaxImportException('tax_rate_unsupported');
        usort($candidates,static fn(array$a,array$b):int=>[$b['effective_from'],$b['sequence']]<=>[$a['effective_from'],$a['sequence']]);
        $selected=$candidates[0];$key=(string)$selected['source_jurisdiction_id'];
        $components[$key]=(int)$selected[$interstate?'interstate_rate_millionths':'intrastate_rate_millionths'];
    }
    $total=array_sum($components);
    if($total<0||$total>1000000)throw new GovernmentTaxImportException('tax_source_rate_invalid');
    return['total_rate_millionths'=>$total,'components'=>$components,'boundary'=>$boundary];
}

/** @return array{total_rate_millionths:int,components:array<string,int>,boundary:array<string,mixed>} */
function streamlined_lookup_address(array $rates,array $boundaries,array $address,DateTimeImmutable $at,bool $interstate=false):array
{
    $number=trim((string)($address['number']??''));$zip=trim((string)($address['zip']??''));$plus4=$address['plus4']??null;
    if(!streamlined_address_number_is_valid($number)||preg_match('/^\d{5}$/',$zip)!==1||($plus4!==null&&preg_match('/^\d{4}$/',(string)$plus4)!==1))throw new GovernmentTaxImportException('tax_boundary_invalid');
    $fields=['predirectional'=>'street_predirectional','street_name'=>'street_name','suffix'=>'street_suffix','postdirectional'=>'street_postdirectional','city'=>'city_name'];
    $date=streamlined_date_key($at);$matches=[];
    foreach($boundaries as$boundary){
        if(($boundary['record_type']??'')!=='A'||!($boundary['usable']??false)||$date<(string)$boundary['effective_from']||$date>(string)$boundary['effective_to'])continue;
        if($zip!==(string)$boundary['postal_code']||streamlined_address_compare($number,(string)$boundary['address_low'])<0||streamlined_address_compare($number,(string)$boundary['address_high'])>0)continue;
        $parity=(string)$boundary['parity'];if(!streamlined_primary_address_parity_matches($number,$parity))continue;
        $exact=true;foreach($fields as$input=>$stored)if(streamlined_address_token((string)($address[$input]??''))!==(string)$boundary[$stored]){$exact=false;break;}
        if(!$exact)continue;
        $secondaryAbbreviation=(string)$boundary['secondary_abbreviation'];$querySecondaryAbbreviation=streamlined_address_token((string)($address['secondary_abbreviation']??''));$querySecondaryNumber=streamlined_address_token((string)($address['secondary_number']??''));
        if($secondaryAbbreviation===''){
            if($querySecondaryAbbreviation!==''||$querySecondaryNumber!=='')continue;
        }elseif($querySecondaryAbbreviation!==$secondaryAbbreviation||$querySecondaryNumber===''||strnatcasecmp($querySecondaryNumber,(string)$boundary['secondary_low'])<0||strnatcasecmp($querySecondaryNumber,(string)$boundary['secondary_high'])>0||!streamlined_address_parity_matches($querySecondaryNumber,(string)$boundary['secondary_parity']))continue;
        $boundary['specificity']=3;$matches[]=$boundary;
    }
    if($matches!==[]){
        usort($matches,static fn(array$a,array$b):int=>[$b['effective_from'],$b['sequence']]<=>[$a['effective_from'],$a['sequence']]);
        return streamlined_resolve_rates_for_boundary($rates,$matches[0],$date,$interstate);
    }
    return streamlined_lookup($rates,$boundaries,$zip,$plus4===null?null:(string)$plus4,$at,$interstate);
}

function streamlined_address_parity_matches(string $value,string $parity):bool
{
    return government_tax_address_secondary_parity_matches($value,$parity);
}

function streamlined_primary_address_parity_matches(string $value,string $parity):bool
{
    return government_tax_address_primary_parity_matches($value,$parity);
}
