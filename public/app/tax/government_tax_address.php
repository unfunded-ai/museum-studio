<?php

declare(strict_types=1);

defined('STUDIO_OPS')||exit;

/**
 * Shared official-address primitives.
 *
 * These are the single implementation used by both the Streamlined importer and the
 * checkout engine. Behaviour is deliberately identical to the Streamlined matcher that
 * was validated against the full official Washington boundary files.
 */

function government_tax_address_token(string $value):string
{
    return strtoupper(trim((string)preg_replace('/\s+/',' ',$value)));
}

function government_tax_address_number_is_valid(string $value):bool
{
    return strlen($value)>=1&&strlen($value)<=10&&preg_match('/^[0-9A-Z# \/-]+$/i',$value)===1&&preg_match('/\d/',$value)===1;
}

function government_tax_address_compare(string $left,string $right):int
{
    return strnatcasecmp(government_tax_address_token($left),government_tax_address_token($right));
}

/** Primary house-number parity uses the LEADING numeric run, so 121 1/2 and 123-45 stay odd. */
function government_tax_address_primary_parity_matches(string $value,string $parity):bool
{
    if($parity==='B')return true;
    if(!in_array($parity,['O','E'],true)||preg_match('/^\D*(\d+)/',$value,$match)!==1)return false;
    return$parity==='E'?((int)$match[1])%2===0:((int)$match[1])%2===1;
}

/** Secondary (unit) parity uses the LAST digit, matching the official Streamlined convention. */
function government_tax_address_secondary_parity_matches(string $value,string $parity):bool
{
    if($parity===''||$parity==='B')return true;
    if(!in_array($parity,['O','E'],true)||preg_match('/(\d)(?!.*\d)/',$value,$match)!==1)return false;
    return$parity==='E'?((int)$match[1])%2===0:((int)$match[1])%2===1;
}

/**
 * Split one typed delivery line into official address components.
 *
 * @return array<string,?string>|null null when the line cannot be resolved, which makes
 *                                    exact-address checkout fail closed rather than guess.
 */
function government_tax_parse_street_address(string $line):?array
{
    $normalized=government_tax_address_token((string)preg_replace('/[.,]/',' ',$line));
    $normalized=government_tax_address_token((string)str_replace('#',' # ',$normalized));
    if($normalized==='')return null;
    if(preg_match('/^([0-9]+(?:-[0-9A-Z]+)?(?: [0-9]+\/[0-9]+)?)\s+(.+)$/',$normalized,$match)!==1)return null;
    $number=$match[1];
    if(!government_tax_address_number_is_valid($number))return null;
    $tokens=preg_split('/\s+/',trim($match[2]))?:[];
    $secondaryMap=['APT'=>'APT','APARTMENT'=>'APT','UNIT'=>'UNIT','STE'=>'STE','SUITE'=>'STE','#'=>'#','RM'=>'RM','ROOM'=>'RM','BLDG'=>'BLDG','BUILDING'=>'BLDG','FL'=>'FL','FLOOR'=>'FL','LOT'=>'LOT','SPC'=>'SPC','TRLR'=>'TRLR'];
    $secondaryAbbreviation=null;$secondaryNumber=null;
    foreach($tokens as$index=>$token){
        if(!isset($secondaryMap[$token]))continue;
        $rest=array_slice($tokens,$index+1);
        if($rest===[]||$index===0)break;
        $secondaryAbbreviation=$secondaryMap[$token];$secondaryNumber=implode(' ',$rest);$tokens=array_slice($tokens,0,$index);break;
    }
    $directions=['N','S','E','W','NE','NW','SE','SW'];
    $predirectional=null;
    if(count($tokens)>1&&in_array((string)$tokens[0],$directions,true))$predirectional=(string)array_shift($tokens);
    $postdirectional=null;
    if(count($tokens)>1&&in_array((string)end($tokens),$directions,true))$postdirectional=(string)array_pop($tokens);
    $suffixes=['STREET'=>'ST','ST'=>'ST','AVENUE'=>'AVE','AVE'=>'AVE','ROAD'=>'RD','RD'=>'RD','BOULEVARD'=>'BLVD','BLVD'=>'BLVD','DRIVE'=>'DR','DR'=>'DR','LANE'=>'LN','LN'=>'LN','COURT'=>'CT','CT'=>'CT','HIGHWAY'=>'HWY','HWY'=>'HWY','WAY'=>'WAY','PLACE'=>'PL','PL'=>'PL','TRAIL'=>'TRL','TRL'=>'TRL','PARKWAY'=>'PKWY','PKWY'=>'PKWY','CIRCLE'=>'CIR','CIR'=>'CIR','TERRACE'=>'TER','TER'=>'TER'];
    $suffix=null;$last=(string)(end($tokens)?:'');
    if(count($tokens)>1&&isset($suffixes[$last])){$suffix=$suffixes[$last];array_pop($tokens);}
    $streetName=implode(' ',$tokens);
    if($streetName==='')return null;
    return['number'=>$number,'predirectional'=>$predirectional,'street_name'=>$streetName,'suffix'=>$suffix,'postdirectional'=>$postdirectional,'secondary_abbreviation'=>$secondaryAbbreviation,'secondary_number'=>$secondaryNumber];
}

/** True when a stored official boundary row constrains a unit as well as a street range. */
function government_tax_address_boundary_is_secondary(array $row):bool
{
    return government_tax_address_token((string)($row['secondary_abbreviation']??''))!=='';
}

function government_tax_address_boundary_matches(array $row,array $street,?string $plus4):bool
{
    foreach(['street_predirectional'=>'predirectional','street_name'=>'street_name','street_suffix'=>'suffix','street_postdirectional'=>'postdirectional']as$column=>$field)
        if(government_tax_address_token((string)($row[$column]??''))!==government_tax_address_token((string)($street[$field]??'')))return false;
    $number=(string)($street['number']??'');
    if(!government_tax_address_number_is_valid($number))return false;
    if(government_tax_address_compare($number,(string)($row['address_low']??''))<0||government_tax_address_compare($number,(string)($row['address_high']??''))>0)return false;
    if(!government_tax_address_primary_parity_matches($number,(string)($row['parity']??'')))return false;
    if(($row['plus4']??null)!==null&&government_tax_address_token((string)$row['plus4'])!==government_tax_address_token((string)$plus4))return false;
    if(!government_tax_address_boundary_is_secondary($row))return true;
    $queryAbbreviation=government_tax_address_token((string)($street['secondary_abbreviation']??''));
    $queryNumber=government_tax_address_token((string)($street['secondary_number']??''));
    if($queryAbbreviation!==government_tax_address_token((string)$row['secondary_abbreviation'])||$queryNumber==='')return false;
    $low=government_tax_address_token((string)($row['secondary_low']??''));
    $high=government_tax_address_token((string)($row['secondary_high']??''));
    if($high==='')$high=$low;
    if($low!==''&&(strnatcasecmp($queryNumber,$low)<0||strnatcasecmp($queryNumber,$high)>0))return false;
    return government_tax_address_secondary_parity_matches($queryNumber,(string)($row['secondary_parity']??''));
}
