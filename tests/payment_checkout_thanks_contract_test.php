<?php
declare(strict_types=1);

// Owner decision, 14 October 2026: after paying, a buyer sees a calm thank-you
// page in plain words, never the artwork page with an Acquire button and the
// studio's bookkeeping ("pending", "recorded as sold", "payment company").
// Square's own confirmations must also pass when it signs them for a different
// host name than the one the install now uses, or the sale is never recorded.
define('STUDIO_OPS', true);
$root = dirname(__DIR__);
$gallery = (string) file_get_contents($root.'/public/app/public_gallery.php');
$checkout = (string) file_get_contents($root.'/public/app/payment_checkout.php');
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: $message\n"); exit(1); };

$returnAt = strpos($checkout, 'function handle_payment_checkout_return():never');
if ($returnAt === false) $fail('the return handler must exist');
$handler = substr($checkout, $returnAt, strpos($checkout, 'function payment_checkout_request_headers', $returnAt) - $returnAt);
if (!str_contains($handler, "['thanks'=>1]") || !str_contains($handler, "\$_SESSION['payment_checkout_thanks']")) $fail('a returning buyer must land on the thank-you page');
foreach (['flash(', 'still pending', 'has not been shown', 'payment_checkout_public_status_copy'] as $needle) {
    if (str_contains($handler, $needle)) $fail("a returning buyer must not see the studio's status message ($needle)");
}

$artAt = strpos($gallery, 'function render_public_artwork(): void');
$thanksBranch = strpos($gallery, "if(isset(\$_GET['thanks']))", (int) $artAt);
$headAt = strpos($gallery, "render_public_head((string)\$art['title']", (int) $artAt);
if ($thanksBranch === false || $headAt === false || $thanksBranch > $headAt) $fail('the thank-you page must open before any site menu or Acquire button');

$pageAt = strpos($gallery, 'function render_public_checkout_thanks(');
if ($pageAt === false) $fail('the thank-you page must exist');
$page = substr($gallery, $pageAt);
foreach (['Thank you.', 'Your payment went through.', 'Your payment is being confirmed.', 'Nothing was charged.', "header('Cache-Control: private, no-store')", 'role="status"', 'checkout-summary'] as $needle) {
    if (!str_contains($page, $needle)) $fail("the thank-you page is missing $needle");
}
foreach (['<a ', 'Acquire', 'acquire', 'store-acquire', 'pending', 'recorded as sold', 'payment company', 'Square', 'Stripe', 'PayPal', 'Museum', 'render_public_head', 'microsite_public_footer'] as $needle) {
    if (str_contains($page, $needle)) $fail("the thank-you page must stay quiet ($needle)");
}

echo "Checkout thank-you contract passed.\n";
