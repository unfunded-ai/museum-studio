<?php
declare(strict_types=1);

// Owner decision, 14 October 2026: an artwork page never greets a collector
// with a form. Acquire opens its own checkout page: where to send the work and
// a small order summary, then the payment company. One click from anywhere,
// and nothing on the checkout page leads away while the buyer fills it in.
$root = dirname(__DIR__);
$gallery = (string) file_get_contents($root.'/public/app/public_gallery.php');
$checkout = (string) file_get_contents($root.'/public/app/payment_checkout.php');
$microsite = (string) file_get_contents($root.'/public/app/microsite_public.php');
$js = (string) file_get_contents($root.'/public/assets/app.js');
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: $message\n"); exit(1); };

$start = strpos($gallery, 'function render_public_artwork(): void');
$step = strpos($gallery, 'function render_public_checkout_step(');
if ($start === false || $step === false || $step < $start) $fail('the artwork page and the checkout step must both exist');
$artworkPage = substr($gallery, $start, $step - $start);
$stepPage = substr($gallery, $step, (strpos($gallery, 'function render_public_lookbook', $step) ?: strlen($gallery)) - $step);

foreach (['delivery_address_line1', 'delivery_city', 'delivery_postal_code', 'store-delivery', 'render_payment_checkout_primary_action($studio,$art,true,false'] as $needle) {
    if (str_contains($artworkPage, $needle)) $fail("the artwork page must not show the address form ($needle)");
}
if (!str_contains($artworkPage, "public_artwork_link(\$art,['buy'=>1])")) $fail('Acquire on the artwork page must open the checkout step');
// Preview shows the artist what a collector will see: the buy button in its place, disabled, never "Inquire" in its stead.
if (str_contains($artworkPage, '(!$micrositePreview||$privatePreview)') || !str_contains($artworkPage, '<?php if($micrositePreview):?><button class="store-acquire" type="button" disabled>')) $fail('preview must show the buy button, disabled, when checkout is on');
if (str_contains($artworkPage, 'Continue on Museum.Studio to start secure checkout.')) $fail('artist websites must not show the platform hand-over line');
$buyAt = strpos($artworkPage, "if(isset(\$_GET['buy'])&&!\$micrositePreview");
$headAt = strpos($artworkPage, "render_public_head((string)\$art['title']");
if ($buyAt === false || $headAt === false || $buyAt > $headAt) $fail('the checkout page must open before any site menu or page chrome is printed');
if (!str_contains($artworkPage, "(string)(\$art['availability_status']??'')==='available'") || !str_contains($artworkPage, 'payment_checkout_public_is_enabled(new PdoPaymentDepartmentStore(db()),(int)$studio[\'id\'],$art,true,$buyNow')) $fail('the checkout page must only open for a work that can be bought');

foreach (['Where should we send it?', 'name="delivery_address_line1"', '<select name="delivery_state_code"', '<select name="delivery_country_code"', 'data-checkout-country', 'Continue to payment', "url('payment-checkout-start')", 'name="checkout_request_token"', 'checkout-summary', "header('Cache-Control: private, no-store')"] as $needle) {
    if (!str_contains($stepPage, $needle)) $fail("the checkout step is missing $needle");
}
if (str_contains($stepPage, '2 letters')) $fail('the checkout step must use plain country and state lists');
foreach (['Next you pay', 'payment company', 'Square', 'PayPal', 'Stripe'] as $needle) {
    if (str_contains($stepPage, $needle)) $fail("the checkout page carries no payment-company sentence ($needle)");
}
if (str_contains($artworkPage, 'Secure checkout hosted by the connected payment company')) $fail('the artwork page carries no payment-company line');
foreach (['<a ', 'microsite_public_footer', 'microsite_public_head', 'render_public_head', 'store-main-image', 'public_studio_link', 'public_artwork_link'] as $needle) {
    if (str_contains($stepPage, $needle)) $fail("nothing on the checkout page may lead away from it ($needle)");
}
if (!str_contains($microsite, "'buy=1'")) $fail('Acquire on an artist website must land straight on the checkout step');
if (!str_contains($checkout, "\$checkoutLive?['buy'=>1]:['inquire'=>1]")) $fail('Acquire on an embedded gallery must land straight on the checkout step');
if (!str_contains($checkout, "payment_checkout_public_artwork_url(\$studioSlug,\$artworkId,['buy'=>1])")) $fail('a checkout problem must return the buyer to the checkout step');
if (!str_contains($js, '[data-checkout-step]')) $fail('the State list must follow the country');
echo "Checkout step contract passed.\n";
