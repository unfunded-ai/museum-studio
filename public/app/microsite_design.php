<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/microsite_data.php';

function microsite_font_stylesheet(array $fonts):string
{
    $families=[];
    foreach(array_unique($fonts) as $font){
        if(!isset(microsite_font_choices()[$font])||in_array($font,['Georgia','Helvetica'],true))continue;
        $weights=$font==='Libre Baskerville'?'400;700':($font==='Jost'?'300;400;500':'400;500;600;700');
        $families[]='family='.urlencode($font).':wght@'.$weights;
    }
    return $families?'https://fonts.googleapis.com/css2?'.implode('&',$families).'&display=swap':'';
}

function microsite_button_ink(string $hex):string
{
    $rgb=array_map(static function($v){$c=hexdec($v)/255;return $c<=0.04045?$c/12.92:(($c+0.055)/1.055)**2.4;},str_split(ltrim($hex,'#'),2));
    $luminance=0.2126*$rgb[0]+0.7152*$rgb[1]+0.0722*$rgb[2];
    return $luminance>0.179?'#000000':'#ffffff';
}

function microsite_font_css(string $font):string
{
    if(!isset(microsite_font_choices()[$font]))return 'Inter';
    if($font==='Helvetica')return 'Helvetica, Arial';
    return preg_match('/[0-9]/',$font)?'"'.$font.'"':$font;
}

/** One approved token map for every public page and the editor's exact page frame. */
function microsite_design_tokens(array $settings): array
{
    $s=array_replace(microsite_settings_defaults($settings),$settings);
    $dark=in_array($s['palette']??'white',['charcoal','black'],true);
    $background=microsite_palette_choices()[$s['palette']]['background']??'#ffffff';
    $accents=['black'=>'#1a1a19','sage'=>'#7a8a76','slate'=>'#6c808c','brown'=>'#8a7966','zinc'=>'#71717a'];
    $links=['black'=>'#1a1a19','sage'=>'#52654d','slate'=>'#485e6a','brown'=>'#655542','zinc'=>'#55555e'];
    $darkLinks=['black'=>'#f4f2ef','sage'=>'#c6d2be','slate'=>'#c2d3de','brown'=>'#dbcbb7','zinc'=>'#d2d2dd'];
    $linkTone=$s['link_tone']??'accent';$linkKey=$linkTone==='accent'?$s['accent']:$linkTone;
    $link=$linkTone==='text'?($dark?'#f4f2ef':'#171716'):($dark?($darkLinks[$linkKey]??'#f4f2ef'):($links[$linkKey]??$links['sage']));
    $accent=$accents[$s['accent']]??$accents['sage'];
    $customAccent=preg_match('/^#[a-f0-9]{6}$/iD',(string)$s['accent'])===1;
    if($customAccent)$accent=strtolower($s['accent']);
    if(preg_match('/^#[a-f0-9]{6}$/iD',(string)$linkTone))$link=strtolower($linkTone);
    elseif($linkTone==='accent'&&$customAccent)$link=$accent;
    $fill=$customAccent?$accent:($dark?'#d4dacd':$accent);
    [$rowGap,$columnGap,$sectionGap]=['roomy'=>['46px','24px','56px'],'normal'=>['32px','18px','40px'],'tight'=>['20px','12px','28px']][$s['spacing']]??['46px','24px','56px'];
    $headingSize=['small'=>'clamp(26px, 3vw, 32px)','medium'=>'clamp(30px, 3.5vw, 38px)','large'=>'clamp(34px, 4vw, 48px)'][$s['heading_size']]??'38px';
    $bodySize=['small'=>'14px','medium'=>'15px','large'=>'18px'][$s['body_size']]??'15px';
    [,$headerHeight,$headerPadding]=['small'=>['22px','60px','18px'],'medium'=>['26px','69px','24px'],'large'=>['clamp(28px, 3vw, 34px)','88px','30px']][$s['header_size']]??['26px','69px','24px'];
    // The artist name has its own size. Sites saved before that choice existed keep the name size their Header size gave them.
    [$brandSize,$brandPhoneMax]=['small'=>['22px','26px'],'medium'=>['26px','26px'],'large'=>['clamp(28px, 3vw, 34px)','26px'],'xlarge'=>['clamp(32px, 4vw, 44px)','32px'],'xxlarge'=>['clamp(38px, 5vw, 56px)','38px']][$s['name_size']??$s['header_size']]??['26px','26px'];
    return [
        '--artist-body-scale'=>['small'=>'0.777778','medium'=>'0.833333','large'=>'1'][$s['body_size']]??'1',
        '--artist-type-scale'=>['small'=>'.72','medium'=>'.86','large'=>'1'][$s['heading_size']]??'1',
        '--artist-menu-font'=>microsite_font_css($s[($s['menu_font']??'body')==='heading'?'heading_font':'body_font']),
        '--gallery-heading'=>microsite_font_css($s['heading_font']),
        '--gallery-body'=>microsite_font_css($s['body_font']),
        '--gallery-accent'=>$fill,
        '--gallery-text'=>$dark?'#f4f2ef':'#171716',
        '--gallery-link'=>$link,
        '--gallery-background'=>$background,
        '--gallery-columns'=>in_array((string)$s['columns'],['1','2','3','4'],true)?(string)$s['columns']:'3',
        '--artist-name-font'=>($s['name_font']??'heading')==='heading'||!isset(microsite_font_choices()[$s['name_font']])?microsite_font_css($s['heading_font']):microsite_font_css($s['name_font']),
        '--gallery-row-gap'=>$rowGap,'--gallery-column-gap'=>$columnGap,
        '--gallery-max-width'=>['wide'=>'1440px','extra'=>'1760px'][$s['content_width']??'standard']??'1200px',
        '--artist-menu-size'=>'calc('.(($s['palette']==='charcoal'&&$s['navigation_alignment']==='center'&&$s['menu_font']==='heading')?'20px':'var(--artist-body-size, 15px) * .867').' + '.(['default'=>'0px','larger'=>'3px','largest'=>'6px'][$s['menu_size']]??'0px').')',
        '--artist-logo-height'=>(['small'=>'32px','medium'=>'40px','large'=>'52px'][$s['header_size']]??'40px'),
        '--artist-heading-size'=>$headingSize,'--artist-body-size'=>$bodySize,'--artist-brand-size'=>$brandSize,'--artist-brand-phone-max'=>$brandPhoneMax,'--artist-header-height'=>$headerHeight,'--artist-header-padding'=>$headerPadding,
        '--artist-muted'=>$dark?'#c1bdb6':'#6b665e','--artist-line'=>$dark?'#55534f':'#ddd8d1',
        '--artist-section-gap'=>$sectionGap,'--artist-button-text'=>microsite_button_ink($fill),
        '--artist-action-ink'=>$customAccent?$accent:($dark?($darkLinks[$s['accent']]??'#f4f2ef'):($links[$s['accent']]??$links['sage'])),
    ];
}

function microsite_design_style(array $settings): string
{
    $parts=[];foreach(microsite_design_tokens($settings) as $key=>$value)$parts[]=$key.':'.$value;
    return implode(';',$parts);
}
