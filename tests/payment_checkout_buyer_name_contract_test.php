<?php
declare(strict_types=1);

// Owner decision, 14 October 2026: the checkout page asks for the buyer's
// full name above the address, like every shop does, and the name reaches the
// sale. The order summary sits on the left and the form on the right, as on
// the payment page that follows.
$root = dirname(__DIR__);
$gallery = (string) file_get_contents($root.'/public/app/public_gallery.php');
$checkout = (string) file_get_contents($root.'/public/app/payment_checkout.php');
$store = (string) file_get_contents($root.'/public/app/payment_store.php');
$schema = (string) file_get_contents($root.'/public/app/schema.php');
$paypal = (string) file_get_contents($root.'/public/app/payment_providers/paypal.php');
$css = (string) file_get_contents($root.'/public/assets/app.css');
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: $message\n"); exit(1); };

$step = strpos($gallery, 'function render_public_checkout_step(');
if ($step === false) $fail('the checkout page must exist');
$stepPage = substr($gallery, $step, (strpos($gallery, 'function render_public_lookbook', $step) ?: strlen($gallery)) - $step);
$nameAt = strpos($stepPage, 'name="delivery_name"');
$streetAt = strpos($stepPage, 'name="delivery_address_line1"');
if ($nameAt === false || $streetAt === false || $nameAt > $streetAt) $fail('the full name comes first, above the street address');
if (!str_contains($stepPage, 'autocomplete="shipping name" maxlength="255" required')) $fail('the name field must autofill and be required');
if (!str_contains($stepPage, "\$typed['name']")) $fail('the typed name must stay filled in after a problem');

if (!str_contains($checkout, "\$_POST['delivery_name']") || !str_contains($checkout, "throw new InvalidArgumentException('Enter your full name.')")) $fail('checkout must not start without a name');
if (!str_contains($checkout, "'buyer_name'=>\$buyerName,")) $fail('the name must travel with the checkout');
if (!str_contains($schema, "'0062_checkout_buyer_name'") || !str_contains($schema, 'CREATE TABLE IF NOT EXISTS payment_checkout_recipients')) $fail('the name needs its own additive table');
if (str_contains($store, "'buyer_name','buyer_country_code'")) $fail('the payment record never holds buyer contact details');
if (!str_contains($checkout, 'payment_checkout_remember_recipient(db(),(int)$studio[\'id\'],(string)$result[\'checkout_id\'],$buyerName,$now);')) $fail('the typed name must be kept for the sale');
if (!str_contains($store, "\$name=payment_checkout_recipient_name(\$this->pdo,") || !str_contains($store, 'payment_checkout_forget_recipient($this->pdo,')) $fail('the sale must use the typed name, then forget it');
if (!str_contains($paypal, "['name'=>['full_name'=>")) $fail('PayPal must receive the delivery name with the address');

if (!str_contains($css, '.checkout-grid{display:grid;grid-template-columns:minmax(240px,.85fr) minmax(0,1.35fr)') || !preg_match('/^\.checkout-summary\{order:-1\}$/m', $css)) $fail('the order summary sits left and the form right');
echo "Checkout buyer name contract passed.\n";
