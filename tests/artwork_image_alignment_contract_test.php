<?php
declare(strict_types=1);
$css=(string)file_get_contents(__DIR__.'/../public/assets/app.css');
$start=strpos($css,'/* Shared artwork standard:');
if($start===false)throw new RuntimeException('Missing shared artwork alignment standard');
$rule=substr($css,$start);
foreach(['.sale-thumb','.record-hero','.record-main-image','.artwork-thumb','.record-image-manager','.dash-recent-image','.quotes-thumb','.lb-card-image','.lb-work-image','.lb-preview-image','.lb-pick-image','.gal-work-image','.gallery-work','.store-main-image','.store-thumb','.store-also-image','.lookbook-work-image','.offer-image','img.global-search-thumb','object-position: center top;','align-items: start;'] as $selector){
    if(!str_contains($rule,$selector))throw new RuntimeException('Missing image alignment coverage: '.$selector);
}
if(str_contains($rule,'object-fit:')||str_contains($rule,'.wall-view-room')||str_contains($rule,'.sidebar-brand'))throw new RuntimeException('Alignment must preserve image fitting and exclude non-artwork imagery');
echo "Shared artwork top-alignment contract passed.\n";
