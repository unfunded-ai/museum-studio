<?php

declare(strict_types=1);

// Prices abroad include the artist's VAT (owner decision, 16 October
// 2026, issue #676). For an artist outside the US the price typed already
// holds their own tax. Delivered inside the home area (the EU for an EU
// artist, the artist's own country anywhere else) the buyer pays exactly that
// price; delivered outside it the tax comes off. Rate 0 shows no tax line, an
// empty rate keeps Buy locked, and US studios are unchanged.

define('STUDIO_OPS', true);
require dirname(__DIR__) . '/public/app/payment_providers/provider.php';
require dirname(__DIR__) . '/public/app/payment_department.php';
require dirname(__DIR__) . '/public/app/payment_checkout.php';
require_once dirname(__DIR__) . '/public/app/payment_http.php';
require_once dirname(__DIR__) . '/public/app/payment_providers/paypal.php';

function vat_check(bool $condition, string $message): void
{
    if ($condition) return;
    fwrite(STDERR, "VAT-included price check failed: {$message}\n");
    exit(1);
}

function vat_rejects(callable $call): bool
{
    try { $call(); } catch (InvalidArgumentException|GovernmentTaxQuoteException) { return true; }
    return false;
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE studio_tax_profiles (studio_id INTEGER PRIMARY KEY, country_code TEXT NOT NULL, state_code TEXT NOT NULL DEFAULT '', declared_rate_millionths INTEGER NULL)");
$pdo->exec("INSERT INTO studio_tax_profiles (studio_id,country_code,declared_rate_millionths) VALUES (1,'DK',250000),(2,'GB',200000),(3,'NO',250000)");
$pdo->exec("INSERT INTO studio_tax_profiles (studio_id,country_code,state_code,declared_rate_millionths) VALUES (4,'US','CA',95000)");
$address = static fn (string $country, string $state = ''): array => ['address_line1' => 'Street 1', 'city' => 'City', 'state_code' => $state, 'postal_code' => $country === 'US' ? '90012' : '1000', 'country_code' => $country];

// 1. The lists: the EU in one place, the home area, the tax word.
vat_check(count(studio_eu_countries()) === 27 && in_array('DK', studio_eu_countries(), true) && !array_intersect(['GB', 'NO', 'CH', 'IS', 'US'], studio_eu_countries()), 'the EU list is wrong');
vat_check(studio_vat_home_area('DK') === 'EU' && studio_vat_home_area('GB') === 'GB' && studio_vat_home_area('NO') === 'NO', 'the home area is wrong');
vat_check(studio_vat_delivered_in_home_area('DK', 'DE') && !studio_vat_delivered_in_home_area('DK', 'US') && !studio_vat_delivered_in_home_area('DK', 'NO') && !studio_vat_delivered_in_home_area('GB', 'FR') && studio_vat_delivered_in_home_area('GB', 'GB'), 'delivery inside the home area is wrong');
vat_check(studio_price_tax_word('DK') === 'Moms' && studio_price_tax_word('DE') === 'MwSt.' && studio_price_tax_word('FR') === 'TVA' && studio_price_tax_word('KE') === 'VAT', 'the tax word is wrong; VAT where the list has none');
vat_check(studio_selling_tax_word('KE') === 'VAT or sales tax', 'the Settings word list changed');

// 2. Danish studio, DKK, 25%. The artwork costs 10,000.00 kr.
$dk = government_tax_international_declared_quote($pdo, 1, $address('DK'), 1000000, 0, true);
vat_check($dk['amount_minor'] === 1000000 && $dk['tax_minor'] === 200000 && $dk['artwork_minor'] === 800000, 'a buyer in Denmark does not pay 10,000 with 2,000 moms inside');
vat_check($dk['tax_reason_code'] === 'home_area_price_includes_tax' && $dk['tax_rate_millionths'] === 250000, 'the Danish quote did not record the rate');
vat_check(strlen((string) $dk['tax_rule_version']) <= 80 && studio_vat_rule_is_included((string) $dk['tax_rule_version']), 'the new rule label is missing or longer than 80 characters');
vat_check(hash('sha256', (string) $dk['tax_snapshot_json']) === $dk['tax_snapshot_sha256'] && json_decode((string) $dk['tax_snapshot_json'], true)['listed_artwork_minor'] === 1000000, 'the snapshot does not keep the shown price');
$de = government_tax_international_declared_quote($pdo, 1, $address('DE'), 1000000, 0, true);
vat_check($de['amount_minor'] === 1000000 && $de['tax_minor'] === 200000, 'a buyer in Germany does not pay the shown 10,000');
$us = government_tax_international_declared_quote($pdo, 1, $address('US', 'CA'), 1000000, 0, true);
vat_check($us['amount_minor'] === 800000 && $us['tax_minor'] === 0 && $us['tax_removed_minor'] === 200000 && $us['tax_reason_code'] === 'delivery_outside_home_area', 'a buyer in the US does not pay 8,000');
$no = government_tax_international_declared_quote($pdo, 1, $address('NO'), 1000000, 0, true);
vat_check($no['amount_minor'] === 800000, 'Norway is not in the EU: the moms must come off');
// Separately charged shipping: its tax comes off too. 2,380.95 kr holds 476.19 kr.
$ship = government_tax_international_declared_quote($pdo, 1, $address('US', 'CA'), 1000000, 238095, true);
vat_check($ship['amount_minor'] === 800000 + 190476 && $ship['tax_removed_minor'] === 200000 + 47619, 'the moms did not come off the shipping');
$shipDk = government_tax_international_declared_quote($pdo, 1, $address('DK'), 1000000, 238095, true);
vat_check($shipDk['amount_minor'] === 1238095 && $shipDk['shipping_tax_minor'] === 47619, 'a Danish buyer did not pay the shown shipping');
vat_check(!str_contains(strtolower((string) json_encode([$dk, $us])), 'dut'), 'a duties note appeared in the quote');

// Rate 0: nothing is added or removed and no tax is recorded.
$pdo->exec('UPDATE studio_tax_profiles SET declared_rate_millionths=0 WHERE studio_id=1');
$zeroDk = government_tax_international_declared_quote($pdo, 1, $address('DK'), 1000000, 0, true);
$zeroUs = government_tax_international_declared_quote($pdo, 1, $address('US', 'CA'), 1000000, 0, true);
vat_check($zeroDk['amount_minor'] === 1000000 && $zeroDk['tax_minor'] === 0 && $zeroUs['amount_minor'] === 1000000 && $zeroUs['tax_minor'] === 0, 'rate 0 changed the price or recorded tax');
vat_check(studio_vat_price_line('DK', 0) === '' && studio_vat_checkout_line('DK', 0, 'US', '0') === '', 'rate 0 shows a tax line');
// Rate empty: Buy stays locked.
$pdo->exec('UPDATE studio_tax_profiles SET declared_rate_millionths=NULL WHERE studio_id=1');
vat_check(vat_rejects(fn () => government_tax_international_declared_quote($pdo, 1, $address('DK'), 1000000, 0, true)), 'checkout continued without a rate');
$pdo->exec('UPDATE studio_tax_profiles SET declared_rate_millionths=250000 WHERE studio_id=1');

// 3. UK studio, 20%: a buyer in France has the VAT removed; a buyer in the UK pays the shown price.
$fr = government_tax_international_declared_quote($pdo, 2, $address('FR'), 120000, 0, true);
$gb = government_tax_international_declared_quote($pdo, 2, $address('GB'), 120000, 0, true);
vat_check($fr['amount_minor'] === 100000 && $fr['tax_minor'] === 0 && $gb['amount_minor'] === 120000 && $gb['tax_minor'] === 20000, 'the UK studio rule is wrong');

// 4. US studio: unchanged. A US studio is never quoted with the rule abroad.
vat_check(vat_rejects(fn () => government_tax_international_declared_quote($pdo, 4, $address('DK'), 1000000, 0, true)), 'a US studio was quoted with the rule abroad');
$usStudio = government_tax_us_typed_rate_quote($pdo, 4, $address('US', 'CA'), 100000, 0, true);
vat_check($usStudio['tax_minor'] === 9500 && $usStudio['amount_minor'] === 109500 && !studio_vat_rule_is_included((string) $usStudio['tax_rule_version']), 'the US typed rate changed');
vat_check(studio_vat_price_line('US', 95000) === '', 'a US studio shows the line for prices abroad');

// 5. Rounding: no amount is off by a cent, for many prices and rates.
foreach ([1, 3, 99, 100, 101, 12345, 238095, 999999, 1000000, 123456789] as $gross) {
    foreach ([0, 50000, 70000, 100000, 120000, 155000, 200000, 210000, 250000, 255000, 270000] as $rate) {
        $inside = studio_vat_inside_minor($gross, $rate);
        $exact = $gross * $rate / (1000000 + $rate);
        vat_check(abs($inside - $exact) <= 0.5 && $inside >= 0 && $inside <= $gross, "the tax inside {$gross} at {$rate} is off");
        $pdo->prepare('UPDATE studio_tax_profiles SET declared_rate_millionths=? WHERE studio_id=1')->execute([$rate]);
        $in = government_tax_international_declared_quote($pdo, 1, $address('SE'), $gross, $gross, true);
        $out = government_tax_international_declared_quote($pdo, 1, $address('US', 'CA'), $gross, $gross, true);
        vat_check($in['amount_minor'] === 2 * $gross && $in['artwork_minor'] + $in['artwork_tax_minor'] === $gross && $in['amount_minor'] === $in['artwork_minor'] + $in['shipping_minor'] + $in['tax_minor'], "the EU buyer total for {$gross} at {$rate} is off by a cent");
        vat_check($out['amount_minor'] + $out['tax_removed_minor'] === 2 * $gross && $out['amount_minor'] === $out['artwork_minor'] + $out['shipping_minor'], "the buyer abroad total for {$gross} at {$rate} is off by a cent");
    }
}
$pdo->exec('UPDATE studio_tax_profiles SET declared_rate_millionths=250000 WHERE studio_id=1');

// 6. Every checkout path charges the right total. Accepted offers and private
// prices pay through the same quote with their own price.
$now = new DateTimeImmutable('2026-10-16 18:00:00', new DateTimeZone('UTC'));
$artwork = ['id' => 31, 'studio_id' => 1, 'inventory_id' => 'DK-0031', 'title' => 'Blue Robot', 'price_minor' => 1000000, 'currency_code' => 'DKK', 'record_status' => 'published', 'public_site_visible' => 1, 'catalogue_status' => 'active', 'availability_status' => 'available', 'purchase_mode' => 'site', 'shipping_price_mode' => 'included'];
$preference = ['studio_id' => 1, 'selected_provider' => 'paypal', 'environment' => 'live', 'active_connection_id' => 21, 'checkout_enabled' => true, 'currency_code' => 'DKK'];
$connection = ['id' => 21, 'studio_id' => 1, 'provider' => 'paypal', 'environment' => 'live', 'capabilities' => ['production_authorized' => true], 'lifecycle_state' => 'enabled', 'restriction_code' => null, 'evidence_expires_at' => '2026-10-17 18:00:00', 'evidence_hash' => str_repeat('a', 64)];
$ready = ['ready' => true, 'reason_code' => 'ready', 'seller_state' => null, 'verified_at' => '2026-10-16 17:00:00', 'source_version' => 'studio-declared-rate'];
$checkoutDk = payment_checkout_quote($artwork, $preference, $connection, true, $now, $ready, $dk);
$checkoutUs = payment_checkout_quote($artwork, $preference, $connection, true, $now, $ready, $us);
vat_check($checkoutDk['amount_minor'] === 1000000 && $checkoutDk['artwork_minor'] === 800000 && $checkoutDk['tax_minor'] === 200000, 'the Danish checkout record is wrong');
vat_check($checkoutUs['amount_minor'] === 800000 && $checkoutUs['artwork_minor'] === 800000 && $checkoutUs['tax_minor'] === 0, 'the US buyer checkout record is wrong');
$offer = $artwork + ['private_price_id' => 7];
$offer['price_minor'] = 500000;
$offerQuote = government_tax_international_declared_quote($pdo, 1, $address('US', 'CA'), 500000, 0, true);
vat_check(payment_checkout_quote($offer, $preference, $connection, true, $now, $ready, $offerQuote)['amount_minor'] === 400000, 'an accepted offer or private price did not have the moms removed');
vat_check(vat_rejects(fn () => payment_checkout_quote($offer, $preference, $connection, true, $now, $ready, $dk)), 'a quote for another price was accepted');

$noteUs = payment_checkout_tax_price_note($us, 'DKK');

final class VatPayPalTransport implements PaymentHttpTransport
{
    public array $requests = [];
    public array $responses = [];
    public function request(string $method, string $url, array $headers, ?string $body): array
    {
        $this->requests[] = compact('method', 'url', 'headers', 'body');
        return array_shift($this->responses);
    }
}
$paypalOrder = static function (array $checkout): array {
    $transport = new VatPayPalTransport();
    $transport->responses = [
        ['status' => 200, 'headers' => [], 'body' => '{"access_token":"ACCESS_TOKEN_abcdefghijklmnopqrstuvwxyz"}'],
        ['status' => 200, 'headers' => [], 'body' => '{"id":"ORDERVAT1","status":"PAYER_ACTION_REQUIRED","links":[{"rel":"payer-action","href":"https://www.paypal.com/checkoutnow?token=ORDERVAT1"}]}'],
    ];
    (new PayPalPaymentAdapter($transport, 'client_test_abcdefghijklmnopqrstuvwxyz', 'secret_test_abcdefghijklmnopqrstuvwxyz'))
        ->createCheckout(['environment' => 'live'], $checkout + ['checkout_id' => str_repeat('a', 32), 'idempotency_key' => 'vat-paypal', 'success_url' => 'https://studio.example.com/', 'cancel_url' => 'https://studio.example.com/', 'tax_price_note' => 'Delivery in the EU · moms included']);
    return json_decode((string) $transport->requests[1]['body'], true)['purchase_units'][0];
};
$unit = $paypalOrder($checkoutDk);
vat_check($unit['amount']['value'] === '10000.00' && $unit['amount']['breakdown']['item_total']['value'] === '10000.00' && $unit['amount']['breakdown']['tax_total']['value'] === '0.00', 'PayPal added the moms on top or did not charge the shown price');
$unitUs = $paypalOrder($checkoutUs);
vat_check($unitUs['amount']['value'] === '8000.00' && $unitUs['amount']['breakdown']['item_total']['value'] === '8000.00', 'PayPal did not remove the moms for a US delivery');

// 7. Words. All through the text helper; no em dashes; no duties note anywhere.
vat_check(studio_vat_price_line('DK', 250000) === 'Including moms · No moms on delivery outside the EU', 'the Danish price line is wrong');
vat_check(studio_vat_price_line('GB', 200000) === 'Including VAT · No VAT on delivery outside the UK', 'the UK price line is wrong');
vat_check(studio_vat_price_line('DE', 190000) === 'Including MwSt. · No MwSt. on delivery outside the EU', 'the German price line is wrong');
vat_check(studio_vat_checkout_line('DK', 250000, 'US', 'DKK 476,19') === 'Moms removed, delivery outside the EU · −DKK 476,19', 'the checkout removal line is wrong');
vat_check(studio_vat_checkout_line('DK', 250000, 'DE', '') === 'Delivery in the EU · moms included', 'the checkout EU line is wrong');
$root = dirname(__DIR__);
foreach (['public/app/tax/price_tax_area.php', 'public/app/public_gallery.php', 'public/app/invoice_details.php', 'public/app/selling_settings.php', 'public/app/payment_checkout.php'] as $file) {
    $text = (string) file_get_contents($root . '/' . $file);
    // The invoice's older tax breakdown table already marks an empty rate cell with a dash.
    vat_check($file === 'public/app/invoice_details.php' || !str_contains($text, '—'), "{$file} has an em dash");
    vat_check(stripos($text, 'import dut') === false && stripos($text, 'duties') === false, "{$file} mentions import duties");
}
$area = (string) file_get_contents($root . '/public/app/tax/price_tax_area.php');
vat_check(str_contains($area, "t('tax.price.included', 'Including {tax} · No {tax} on delivery outside {area}'") && str_contains($area, "t('tax.checkout.removed', '{Tax} removed, delivery outside {area} · −{amount}'"), 'the buyer words do not go through the text helper');
$gallery = (string) file_get_contents($root . '/public/app/public_gallery.php');
vat_check(substr_count($gallery, 'public_vat_price_line_markup(') >= 3, 'the artwork page, checkout and gallery do not all show the tax line');
vat_check(substr_count($gallery, "<span><?=h(t('checkout.tax.total','Total'))?></span>") === 2 && str_contains($gallery, "<strong><?=h(format_money(\$price+\$shipping,\$currency))?></strong>"), 'the checkout for a delivery in the EU has no Total row');
$selling = (string) file_get_contents($root . '/public/app/selling_settings.php');
vat_check(str_contains($selling, 'The {tax} already in your prices, for example 25 in Denmark. Enter 0 if you are not registered for it. Studio takes it off for buyers outside {area}.') && str_contains($selling, 'Not your income tax.'), 'Settings, Selling does not describe the tax already in the prices');
vat_check(!str_contains($selling, 'The percentage you add to a sale in your own country') && !str_contains($selling, 'Museum.Studio adds it at checkout and does not file or pay tax for you.\',\'What rate do I enter?\')?><span class="set-rate"><input name="declared_tax_rate" value="<?=h(studio_tax_format_declared_rate($rate))?>" inputmode="decimal" maxlength="8"><span>'), 'Settings, Selling still says the tax is added at checkout abroad');
// 8. Invoice and receipt: the tax shown as part of the price.
require_once $root . '/public/app/invoice_details.php';
$pdo->exec("CREATE TABLE payment_checkouts (studio_id INTEGER, sale_id INTEGER, payment_state TEXT, artwork_tax_minor INTEGER, shipping_tax_minor INTEGER, tax_minor INTEGER, tax_rule_version TEXT, tax_snapshot_json TEXT, updated_at TEXT)");
$paid = $pdo->prepare("INSERT INTO payment_checkouts VALUES (1,?,'confirmed',?,?,?,?,?,'2026-10-16 18:00:00')");
foreach ([[41, $dk], [42, $us], [43, $zeroDk]] as [$saleId, $q]) $paid->execute([$saleId, $q['artwork_tax_minor'], $q['shipping_tax_minor'], $q['tax_minor'], $q['tax_rule_version'], $q['tax_snapshot_json']]);
$paid->execute([44, 0, 0, 0, 'government-tax-v1', '{}']);
$money = static fn (int $minor): string => number_format($minor / 100, 2, '.', ',') . ' kr';
$lines = static function (int $saleId, array $q) use ($pdo, $money): array {
    $terms = invoice_vat_included_terms($pdo, 1, $saleId);
    vat_check(is_array($terms), "sale {$saleId} lost its included-tax terms");
    return invoice_vat_included_lines($terms, ['artwork_minor' => $q['artwork_minor'], 'shipping_minor' => $q['shipping_minor']], $money);
};
$invoiceDk = $lines(41, $dk);
vat_check($invoiceDk['artwork'] === '10,000.00 kr' && $invoiceDk['tax_line'] === 'Includes moms 2,000.00 kr', 'the Danish invoice does not show 10,000 including 2,000 moms');
$invoiceUs = $lines(42, $us);
vat_check($invoiceUs['artwork'] === '8,000.00 kr' && $invoiceUs['tax_line'] === 'No moms, delivered outside the EU', 'the invoice for a US delivery does not say no moms');
vat_check($lines(43, $zeroDk)['tax_line'] === '', 'rate 0 put a tax line on the invoice');
vat_check(invoice_vat_included_terms($pdo, 1, 44) === null && invoice_vat_included_terms($pdo, 1, 99) === null, 'a US or older sale changed its invoice');
if (!function_exists('format_money')) { function format_money(int $minor, string $currency): string { return $currency . ' ' . number_format($minor / 100, 2); } }
vat_check(!array_key_exists('vat_included', invoice_document_snapshot([], [], ['artwork_minor' => 1000, 'shipping_minor' => 0, 'tax_minor' => 80, 'currency_code' => 'USD'], [])), 'a US invoice snapshot changed');

$invoice = (string) file_get_contents($root . '/public/app/invoice_details.php');
vat_check(str_contains($invoice, "'Includes {tax} {amount}'") && str_contains($invoice, "'No {tax}, delivered outside {area}'"), 'the invoice does not show the tax inside the price');

// 9. The artist's own screens: the Price tab and the Today keep card say the tax is inside the price abroad; US wording stays.
$record = (string) file_get_contents($root . '/public/app/record.php');
vat_check(str_contains($record, "t('record.price.tax_note_included', '{tax} is already in these prices. It comes off for buyers outside {area}.'") && str_contains($record, "'{tax} is never in these numbers. Checkout adds it on top of the price.'"), 'the Price tab does not say the tax is in the price abroad');
$today = (string) file_get_contents($root . '/public/studio/index.php');
vat_check(str_contains($today, "t('dashboard.keep.tax_note_included','{tax} is already in both numbers. It comes off for buyers outside {area}.'") && str_contains($today, "'{tax} is not in either number. Checkout adds it on top of the price.'"), 'the Today keep card does not say the tax is in the price abroad');

fwrite(STDOUT, "PASS: abroad the price includes the artist's tax, buyers in the home area pay it as shown, buyers outside have it removed, rate 0 shows nothing, an empty rate keeps Buy locked, and US studios are unchanged.\n");
