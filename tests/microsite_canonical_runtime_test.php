<?php
declare(strict_types=1);
// Reuse the canonical public route fixture, then exercise it with a validated microsite context.
require __DIR__.'/public_gallery_runtime_test.php';require __DIR__.'/../public/app/microsite_public.php';
$nav=[];foreach(['work'=>'Artworks','about'=>'Bio','exhibitions'=>'CV','contact'=>'Say Hello'] as $page=>$label)$nav[]=['page'=>$page,'label'=>$label,'visible'=>true];
$snapshot=['settings'=>[],'navigation'=>$nav,'pages'=>[]];$site=['studio_id'=>1,'slug'=>'fixture-site','revision'=>3,'draft'=>$snapshot,'published'=>$snapshot];$studio=['id'=>1,'slug'=>'fixture-studio','name'=>'Private Studio Label','display_name'=>'Public Artist Name','status'=>'active','account_kind'=>'artist'];
microsite_set_public_context($site,$studio,true,'signed-test-token');$_GET=['studio'=>'fixture-studio','id'=>7];$_SERVER['REQUEST_METHOD']='GET';
ob_start();render_public_artwork();$html=ob_get_clean();
foreach(['artist-header','artist-footer','Public Artist Name','Bio','CV','Say Hello','site_preview=signed-test-token','microsite-public.css','no-referrer'] as $expected)if(!str_contains($html,$expected))throw new RuntimeException('Missing canonical detail integration: '.$expected);
$link=public_artwork_link(['id'=>7,'slug'=>'fixture-work'],['inquire'=>1]);parse_str((string)parse_url($link,PHP_URL_QUERY),$params);if(($params['page']??'')!=='public-artwork'||($params['site']??'')!=='fixture-site'||($params['site_preview']??'')!=='signed-test-token'||($params['inquire']??'')!=='1')throw new RuntimeException('Inquiry loses canonical context.');
echo "PASS: canonical artwork detail keeps full microsite navigation and signed inquiry context.\n";
$handoff=microsite_checkout_handoff_url(['id'=>7,'slug'=>'fixture-work']);if(!str_starts_with($handoff,'https://art.example.org/?page=public-artwork')||!str_contains($handoff,'site=fixture-site'))throw new RuntimeException('Checkout handoff loses main origin or site.');
echo "PASS: hosted artwork checkout hands off to configured main-origin artwork session.\n";
$_SERVER['REQUEST_METHOD']='POST';$_POST=['name'=>'Preview visitor','email'=>'preview@example.test','message'=>'Must never reach the real inquiry handler'];
ob_start();render_public_artwork();$previewPost=ob_get_clean();
if(!str_contains($previewPost,'artist-preview-chip')||!str_contains($previewPost,'Messages and checkout are disabled in preview.')||!preg_match('/data-inquiry-submit\s+disabled/',$previewPost)||str_contains($previewPost,'class="store-checkout-form"'))throw new RuntimeException('Signed preview allows collector side effects.');
echo "PASS: signed artwork preview POST cannot reach inquiry or checkout side effects.\n";

$GLOBALS['fixture_artwork_status'] = 'sold';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];
ob_start();
render_public_gallery_body($studio, microsite_public_link_context());
$soldWork = ob_get_clean();
if (substr_count($soldWork, 'class="artwork-sold-dot" aria-hidden="true"') !== 1 || !str_contains($soldWork, 'Sold<span class="artwork-sold-dot"')) {
    throw new RuntimeException('The canonical microsite Work card does not show the red dot immediately after Sold.');
}
echo "PASS: canonical microsite Work cards show the red dot immediately after Sold.\n";

ob_start();
render_public_artwork();
$soldDetail = ob_get_clean();
if (!(bool) preg_match('/<div class="store-unavailable">Sold<span class="artwork-sold-dot" aria-hidden="true"><\/span><\/div>/', $soldDetail)) {
    throw new RuntimeException('The canonical microsite artwork page does not show the red dot in the sold status box.');
}
echo "PASS: canonical microsite artwork pages show the red dot in the sold status box.\n";
