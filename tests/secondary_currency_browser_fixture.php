<?php
declare(strict_types=1);
if(!in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'],true)){http_response_code(403);exit;}
define('STUDIO_OPS',true);
function h(mixed $v): string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function config(string $key,mixed $default=null):mixed{return $key==='reference_rates.cache_file'?sys_get_temp_dir().'/secondary-currency-browser-rates.json':$default;}
function studio_setting(int $id,string $key,mixed $default=null):mixed{return ['secondary_currency_enabled'=>($_GET['enabled']??'1')==='1','secondary_currency_code'=>$_GET['secondary']??'USD','number_format'=>'4,500.00','show_page_price'=>!isset($_GET['hidden']),'show_gallery_price'=>!isset($_GET['hidden'])][$key]??$default;}
function render_flashes():void{}
function csrf_field():string{return '<input type="hidden" name="_csrf" value="local-fixture-only">';}
function current_user():?array{return null;}
function active_studio_id():int{return 0;}
function asset_url(string $path):string{return '/public/'.$path;}
function url(string $page,array $args=[]):string{return '?'.http_build_query(['page'=>$page]+$args);}
function decimal_display(mixed $v):string{return $v===null?'':(string)$v;}
function format_money(int $minor,string $currency):string{return $currency.' '.number_format($minor/100,2);}
function microsite_public_context():array{return ['studio'=>['id'=>1,'slug'=>'currency-fixture','name'=>'Fixture Studio','display_name'=>'Fixture Artist'],'site'=>['slug'=>'currency-fixture'],'preview'=>true,'snapshot'=>['settings'=>['show_also_available'=>false]]];}
function microsite_public_artist_name():string{return 'Fixture Artist';}
function microsite_public_link_context():array{return ['site'=>'currency-fixture'];}
function microsite_public_link(string $page,array $args=[]):string{return '?'.http_build_query(['view'=>$page]+$args);}
function microsite_public_head(...$args):void{?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Secondary currency local preview</title><link rel="stylesheet" href="/public/assets/app.css"><link rel="stylesheet" href="/public/assets/microsite-public.css"><?php if(($_GET['design']??'')==='rowan'):?><link rel="stylesheet" href="/public/assets/microsite-fine-type.css"><?php endif?><style>:root{--gallery-text:#171716;--gallery-link:#4d594a;--gallery-background:#fff;--gallery-heading:Inter;--gallery-body:Inter;--artist-muted:#6b665e;--gallery-columns:3;--gallery-row-gap:46px;--gallery-column-gap:24px;--artist-line:#ddd8d1}body{padding:24px}.artist-inner{max-width:1160px;margin:auto}</style></head><body class="artist<?=($_GET['design']??'')==='rowan'?' artist-style-rowan':''?>"><div class="artist-inner"><?php }
function microsite_public_footer():void{echo '</div>';}
function render_payment_checkout_primary_action(...$args):void{echo '<button class="store-acquire" type="button">Inquire about this work</button>';}
class CurrencyStatement{
    public function __construct(private string $sql){}
    public function execute(array $args=[]):bool{return true;}
    public function fetch():array|false{return str_contains($this->sql,'FROM artworks')?$GLOBALS['fixture_work']:false;}
    public function fetchAll():array{return str_contains($this->sql,'artwork_images WHERE')?$GLOBALS['fixture_work']['images']:[$GLOBALS['fixture_work']];}
    public function fetchColumn():mixed{return false;}
}
class CurrencyDatabase{public function prepare(string $sql):CurrencyStatement{return new CurrencyStatement($sql);}}
function db():CurrencyDatabase{return new CurrencyDatabase();}
require dirname(__DIR__).'/public/app/public_gallery.php';
$GLOBALS['fixture_work']=['id'=>1,'studio_id'=>1,'slug'=>'quiet-colour','title'=>'Quiet colour','category'=>'Painting','year_created'=>2026,'height'=>40,'width'=>32,'depth'=>null,'dimension_unit'=>'in','medium_materials'=>'Oil on canvas','support_materials'=>'Canvas','price_minor'=>(int)($_GET['minor']??380000),'currency_code'=>'EUR','record_status'=>'published','availability_status'=>$_GET['status']??'available','catalogue_status'=>'active','public_site_visible'=>1,'is_sample'=>0,'primary_image'=>'/tests/fixtures/secondary-currency.svg','images'=>[['storage_path'=>'/tests/fixtures/secondary-currency.svg','original_name'=>'fixture.svg']],'updated_at'=>'2026-10-13 00:00:00','edition_text'=>'','public_description'=>'','catalog_caption'=>'','shipping_price_mode'=>'included'];
$GLOBALS['public_studio_slug']='currency-fixture';
$_GET['id']=1;
if(($_GET['view']??'artwork')==='gallery'){
    microsite_public_head();render_public_gallery_body(microsite_public_context()['studio']);microsite_public_footer();echo '</body></html>';
}else render_public_artwork();
