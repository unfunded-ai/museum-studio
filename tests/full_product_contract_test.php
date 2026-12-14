<?php

declare(strict_types=1);

$root=dirname(__DIR__);
$schema=file_get_contents($root.'/public/app/schema.php');
$index=file_get_contents($root.'/public/studio/index.php');
$modules=file_get_contents($root.'/public/app/modules.php');
$record=file_get_contents($root.'/public/app/record.php');
$settings=file_get_contents($root.'/public/app/settings_approved.php');
$gallery=file_get_contents($root.'/public/app/public_gallery.php');
$documents=file_get_contents($root.'/public/app/documents.php');
foreach(compact('schema','index','modules','record','settings','gallery','documents') as $name=>$source)if($source===false)throw new RuntimeException("Could not read $name contract source.");

foreach(['contacts','artwork_interests','private_prices','sales','sale_documents','artwork_history','artwork_revisions','lookbooks','lookbook_items','gallery_inquiries'] as $table){
    if(!str_contains($schema,"CREATE TABLE IF NOT EXISTS $table"))throw new RuntimeException("Missing persistent table: $table");
}

foreach(['public-gallery','public-artwork','public-lookbook','document','contacts','private-prices','sales','statistics','getting-paid','lookbooks','storefront'] as $route){
    if(!str_contains($index,"'$route'"))throw new RuntimeException("Missing application route: $route");
}

foreach(['People','Private prices','Sales','Payments','Lookbooks','Your gallery'] as $page){
    if(!str_contains($modules,$page))throw new RuntimeException("Missing approved module page: $page");
}

foreach(['You','Studio','Website','Appearance','Selling','Shipping','Account'] as $tab){
    if(!str_contains($settings,"'$tab'"))throw new RuntimeException("Missing approved settings tab: $tab");
}

foreach(['duplicate_artwork_record','record_save_revision','record_restore_revision','remove_images','image_order','latest_artwork_sale'] as $feature){
    if(!str_contains($record,$feature))throw new RuntimeException("Missing connected artwork-record feature: $feature");
}

foreach(['render_public_gallery','render_public_artwork','handle_public_inquiry','render_public_lookbook'] as $feature){
    if(!str_contains($gallery,$feature))throw new RuntimeException("Missing public gallery feature: $feature");
}

foreach(['Certificate of Authenticity','Invoice','Receipt','Packing Slip','Shipping Summary'] as $document){
    if(!str_contains($documents,$document))throw new RuntimeException("Missing generated document: $document");
}

if(str_contains($modules,'This section is connected and next in the build'))throw new RuntimeException('A routed module still uses the old placeholder interface.');
if(!str_contains($record,'artwork_ai_request(')||!str_contains($record,'artwork_ai_apply('))throw new RuntimeException('The separate artwork AI draft and artist review flow is missing.');

echo "Full Museum.Studio persistence and route contract tests passed.\n";
