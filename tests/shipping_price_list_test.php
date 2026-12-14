<?php

declare(strict_types=1);

// The shipping price list (owner decision, 16 October 2026, issue #686).
// Rows by the work's longest side, columns by where the buyer lives, following
// the artist's country. Each box is an amount, Free or Ask me. A work's own
// amount wins, sculptures are Ask me, an Ask me area stops checkout, and the
// moms rule from issue #676 treats shipping like the artwork. Older studios
// keep what they chose. Synthetic settings only: no database or provider calls.

define('STUDIO_OPS', true);
$GLOBALS['ship_settings'] = [];
function studio_setting(int $studioId, string $key, mixed $default = null): mixed
{
    return $GLOBALS['ship_settings'][$studioId][$key] ?? $default;
}
require dirname(__DIR__) . '/public/app/payment_checkout.php';
require_once dirname(__DIR__) . '/public/app/studio_formats.php';
require_once dirname(__DIR__) . '/public/app/studio_tax_profile.php';
require_once dirname(__DIR__) . '/public/app/artworks.php';
require_once dirname(__DIR__) . '/public/app/selling_settings.php';
if (!function_exists('h')) {
    function h(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}

function ship_check(bool $condition, string $message): void
{
    if ($condition) return;
    fwrite(STDERR, "Shipping price list check failed: {$message}\n");
    exit(1);
}

function ship_asks(array $artwork): bool
{
    try { payment_checkout_shipping_terms($artwork); } catch (ShippingAskMeException) { return true; }
    return false;
}

// 1. The areas follow the artist's country. One small shared list.
$labels = static fn (string $country): array => array_column(shipping_list_areas($country), 'label');
ship_check($labels('US') === ['United States', 'Canada and Mexico', 'Rest of the world'], 'US areas are wrong');
ship_check($labels('DK') === ['Denmark', 'Rest of the EU', 'Rest of the world'], 'EU country areas are wrong');
ship_check($labels('GB') === ['United Kingdom', 'Rest of Europe', 'Rest of the world'] && $labels('NO')[1] === 'Rest of Europe' && $labels('CH')[1] === 'Rest of Europe', 'UK, Norway and Switzerland areas are wrong');
ship_check($labels('CA') === ['Canada', 'United States', 'Rest of the world'], 'Canada areas are wrong');
ship_check($labels('AU') === ['Australia', 'New Zealand', 'Rest of the world'], 'Australia areas are wrong');
ship_check($labels('JP') === ['Japan', 'Rest of the world'], 'any other country must have two columns');
ship_check(shipping_list_area_for('US', 'US') === 'home' && shipping_list_area_for('US', 'MX') === 'near' && shipping_list_area_for('US', 'DE') === 'world', 'US delivery areas are wrong');
ship_check(shipping_list_area_for('DK', 'DK') === 'home' && shipping_list_area_for('DK', 'DE') === 'near' && shipping_list_area_for('DK', 'NO') === 'world' && shipping_list_area_for('DK', 'US') === 'world', 'Danish delivery areas are wrong');
ship_check(shipping_list_area_for('GB', 'NO') === 'near' && shipping_list_area_for('GB', 'FR') === 'near' && shipping_list_area_for('JP', 'KR') === 'world', 'Europe and two-column delivery areas are wrong');

// 2. Rows by the longest side, in the work's own unit.
$size = static fn (float $h, float $w, string $unit, float $d = 0): string => shipping_list_size_for(['height' => $h, 'width' => $w, 'depth' => $d, 'dimension_unit' => $unit]);
ship_check($size(16, 20, 'in') === 'small' && $size(24, 36, 'in') === 'medium' && $size(30, 48, 'in') === 'large' && $size(50, 60, 'in') === 'bigger', 'inch rows are wrong');
ship_check($size(40, 50, 'cm') === 'small' && $size(60, 80, 'cm') === 'medium' && $size(100, 120, 'cm') === 'large' && $size(90, 121, 'cm') === 'bigger', 'centimeter rows are wrong');
ship_check(shipping_list_size_for([]) === 'bigger', 'a work without a size must use the Bigger row');
ship_check(shipping_list_size_label('small', 'in') === 'Small · up to 20 in' && shipping_list_size_label('medium', 'cm') === 'Medium · up to 100 cm' && shipping_list_size_label('large', 'in') === 'Large · up to 48 in' && shipping_list_size_label('bigger', 'cm') === 'Bigger', 'row names are wrong');

// 3. Each box: an amount, Free, or empty for Ask me.
ship_check(shipping_list_parse_input('') === null && shipping_list_parse_input('Ask me') === null && shipping_list_parse_input('Free') === 'free' && shipping_list_parse_input('free') === 'free' && shipping_list_parse_input('0') === 'free' && shipping_list_parse_input('45') === 4500 && shipping_list_parse_input('45.50') === 4550 && shipping_list_parse_input('250,00') === 25000 && shipping_list_parse_input('1,250') === 125000, 'box reading is wrong');
$refused = false;
try { shipping_list_parse_input('lots'); } catch (InvalidArgumentException) { $refused = true; }
ship_check($refused, 'a word that is not an amount or Free was accepted');

// The lists used below: a US artist and a Danish artist.
$usList = ['small' => ['home' => 2500, 'near' => 6000, 'world' => 9000], 'medium' => ['home' => 4500, 'near' => 9000, 'world' => 14000], 'large' => ['home' => 'free', 'near' => null, 'world' => null], 'bigger' => ['home' => null, 'near' => null, 'world' => null]];
$dkList = ['small' => ['home' => 'free', 'near' => 15000, 'world' => 30000], 'medium' => ['home' => 'free', 'near' => 25000, 'world' => 50000], 'large' => ['home' => null, 'near' => null, 'world' => null], 'bigger' => ['home' => null, 'near' => null, 'world' => null]];
$GLOBALS['ship_settings'][1] = ['shipping_price_list' => $usList];
$GLOBALS['ship_settings'][2] = ['shipping_price_list' => $dkList];
ship_check(shipping_list_load(1) === $usList, 'a saved list did not read back');

// 4. A 24×36 in work for a US artist: Texas is the Medium home price, Germany the Medium rest-of-world price.
$usWork = ['id' => 41, 'studio_id' => 1, 'title' => 'Field', 'height' => 24, 'width' => 36, 'dimension_unit' => 'in', 'category' => 'Painting', 'price_minor' => 300000, 'currency_code' => 'USD', 'shipping_price_mode' => 'studio', 'shipping_seller_country' => 'US'];
$texas = payment_checkout_shipping_terms($usWork + ['shipping_destination_country' => 'US']);
$germany = payment_checkout_shipping_terms($usWork + ['shipping_destination_country' => 'DE']);
ship_check($texas === ['mode' => 'separate', 'charge_minor' => 4500], 'Texas did not get the Medium home price');
ship_check($germany === ['mode' => 'separate', 'charge_minor' => 14000], 'Germany did not get the Medium rest-of-world price');
ship_check(payment_checkout_shipping_terms($usWork + ['shipping_destination_country' => 'CA'])['charge_minor'] === 9000, 'Canada did not get the Medium Canada and Mexico price');

// 5. A Danish artist's 60×80 cm work: Germany pays the Rest of the EU price with moms
// inside; the US pays the rest-of-world price with moms removed.
$dkWork = ['id' => 42, 'studio_id' => 2, 'title' => 'Hav', 'height' => 60, 'width' => 80, 'dimension_unit' => 'cm', 'category' => 'Painting', 'price_minor' => 1000000, 'currency_code' => 'DKK', 'shipping_price_mode' => 'studio', 'shipping_seller_country' => 'DK'];
$toGermany = payment_checkout_shipping_minor($dkWork + ['shipping_destination_country' => 'DE']);
$toUs = payment_checkout_shipping_minor($dkWork + ['shipping_destination_country' => 'US']);
ship_check($toGermany === 25000 && $toUs === 50000, 'the Danish work did not get the Rest of the EU and rest-of-world prices');
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE studio_tax_profiles (studio_id INTEGER PRIMARY KEY, country_code TEXT NOT NULL, state_code TEXT NOT NULL DEFAULT '', declared_rate_millionths INTEGER NULL)");
$pdo->exec("INSERT INTO studio_tax_profiles (studio_id,country_code,declared_rate_millionths) VALUES (2,'DK',250000)");
$address = static fn (string $country, string $state = ''): array => ['address_line1' => 'Street 1', 'city' => 'City', 'state_code' => $state, 'postal_code' => $country === 'US' ? '90012' : '1000', 'country_code' => $country];
$de = government_tax_international_declared_quote($pdo, 2, $address('DE'), 1000000, $toGermany, true);
ship_check($de['amount_minor'] === 1025000 && $de['shipping_tax_minor'] === 5000 && $de['shipping_minor'] === 20000, 'Germany did not pay the shown shipping with the moms inside');
$us = government_tax_international_declared_quote($pdo, 2, $address('US', 'CA'), 1000000, $toUs, true);
ship_check($us['amount_minor'] === 800000 + 40000 && $us['shipping_minor'] === 40000 && $us['tax_removed_minor'] === 200000 + 10000, 'the moms did not come off the shipping for a US delivery');
ship_check(payment_checkout_shipping_minor($dkWork + ['shipping_destination_country' => 'DK']) === 0, 'Free in Denmark did not charge nothing');

// 6. An Ask me box stops checkout with one calm line, before tax or payment.
ship_check(ship_asks(array_replace($usWork, ['height' => 60, 'width' => 70, 'shipping_destination_country' => 'US'])), 'a Bigger work in an empty box did not stop checkout');
ship_check(ship_asks(array_replace($dkWork, ['height' => 100, 'width' => 110, 'shipping_destination_country' => 'SE'])), 'an empty Rest of the EU box did not stop checkout');
try {
    payment_checkout_shipping_terms(array_replace($usWork, ['width' => 46, 'shipping_destination_country' => 'MX', 'shipping_artist_name' => 'Ada Moss']));
    ship_check(false, 'Ask me did not stop checkout');
} catch (ShippingAskMeException $askMe) {
    ship_check($askMe->getMessage() === 'Ada Moss ships to Mexico on request. Ask about this work below.', 'the Ask me line is wrong: ' . $askMe->getMessage());
}
ship_check(shipping_ask_me_here_line('Ada Moss') === 'Ada Moss ships there on request.', 'the checkout page Ask me line is wrong');
$gallery = (string) file_get_contents(dirname(__DIR__) . '/public/app/public_gallery.php');
$checkoutCode = (string) file_get_contents(dirname(__DIR__) . '/public/app/payment_checkout.php');
ship_check(str_contains($checkoutCode, "catch(ShippingAskMeException\$askMe)") && str_contains($checkoutCode, "['inquire'=>1]).'#artwork-inquiry'"), 'an Ask me address does not lead to the inquiry form');
// Supervisor review, 17 October 2026: the line sits on its own line under the price, like the tax line,
// the price stays on one line, and every checkout shows the same Total row.
$css = (string) file_get_contents(dirname(__DIR__) . '/public/assets/app.css');
ship_check(str_contains($gallery, "          </div>\n          <?php // The price list line sits on its own line under the price, styled like the tax line. ?>\n          <?=public_shipping_uses_list(\$studio,\$art)?public_shipping_line_markup(\$studio,\$art):''?>\n          <?=public_vat_price_line_markup((int)\$studio['id'])?>") && !str_contains($gallery, '<div class="store-priceline"><?=public_shipping_line_markup'), 'the artwork page shipping line is not under the price');
ship_check(str_contains($css, '.store-shipping-line{margin:-12px 0 20px;font-size:12.5px;line-height:1.45;color:#8b857c}') && str_contains($css, '.store-amount{white-space:nowrap}'), 'the shipping line is not styled like the tax line, or the price can wrap');
ship_check(!str_contains($gallery, 'Artwork + shipping: {amount}') && str_contains($gallery, "\$totalWord=t('checkout.tax.total','Total'); ?><div class=\"checkout-summary-tax-total\"><span><?=h(\$totalWord)?></span><strong><?=h(format_money((int)\$art['price_minor']+(is_int(\$cell)?\$cell:0),\$currency))?></strong></div>"), 'a checkout without moms does not show the Total row');
ship_check(str_contains($gallery, 'data-checkout-ship-ask') &&str_contains($gallery, "data-checkout-ask-label=\"<?=h(t('checkout.shipping.ask_button','Ask about this work'))?>\""), 'the checkout page does not offer the inquiry for an Ask me area');
// Before an address, checkout is open when one area has a price.
ship_check(payment_checkout_shipping_terms($usWork) === ['mode' => 'separate', 'charge_minor' => 4500], 'checkout did not open for a work with a home price');
$refused = false;
try { payment_checkout_shipping_terms(array_replace($usWork, ['height' => 60, 'width' => 70])); } catch (InvalidArgumentException) { $refused = true; }
ship_check($refused, 'a work with Ask me everywhere offered checkout');

// 7. A sculpture is Ask me unless the work has its own amount.
$sculpture = array_replace($usWork, ['category' => 'Sculpture']);
$sculpture['category'] = 'Sculpture';
ship_check(ship_asks($sculpture + ['shipping_destination_country' => 'US']), 'a sculpture used the price list');
ship_check(payment_checkout_shipping_minor(array_replace($sculpture, ['shipping_price_mode' => 'separate', 'shipping_charge_minor' => 32000, 'shipping_destination_country' => 'US'])) === 32000, 'a sculpture with its own amount did not use it');

// 8. A work's own amount always wins over the list, everywhere.
$own = array_replace($usWork, ['shipping_price_mode' => 'separate', 'shipping_charge_minor' => 7700]);
ship_check(payment_checkout_shipping_minor($own + ['shipping_destination_country' => 'US']) === 7700 && payment_checkout_shipping_minor($own + ['shipping_destination_country' => 'JP']) === 7700, 'the work\'s own amount did not win');
ship_check(payment_checkout_shipping_terms(array_replace($usWork, ['shipping_price_mode' => 'included']) + ['shipping_destination_country' => 'JP']) === ['mode' => 'included', 'charge_minor' => 0], 'the work\'s own included shipping did not win');

// 9. Free shows Free.
ship_check(shipping_checkout_line('free', 'USD') === 'Shipping · Free', 'Free does not show Shipping · Free');
ship_check(payment_checkout_shipping_terms(array_replace($usWork, ['height' => 30, 'width' => 45, 'shipping_destination_country' => 'US'])) === ['mode' => 'included', 'charge_minor' => 0], 'a Free box charged shipping');
ship_check(str_starts_with(shipping_checkout_line(4500, 'USD'), 'Shipping · ') && shipping_checkout_line(null, 'USD') === '', 'the checkout shipping line is wrong');

// 10. The artwork page and gallery line. The page cannot know where the visitor is.
ship_check(shipping_public_line($usWork, $usList, 'US') === 'Shipping added at checkout', 'a priced work must say Shipping added at checkout');
ship_check(shipping_public_line(array_replace($usWork, ['height' => 30, 'width' => 45]), ['large' => ['home' => 'free', 'near' => 'free', 'world' => 'free']] + $usList, 'US') === 'Free shipping', 'Free everywhere must say Free shipping');
$homeFree = shipping_public_line(array_replace($usWork, ['height' => 30, 'width' => 45]), $usList, 'US');
ship_check($homeFree === 'Free shipping in the United States · other countries added at checkout', 'Free at home must name the home country: ' . $homeFree);
ship_check(shipping_public_line($dkWork, $dkList, 'DK') === 'Free shipping in Denmark · other countries added at checkout', 'the Danish home line is wrong');
// Owner decision, 23 Oct 2026: the shipping line is on the artwork's own page only, never on gallery cards.
ship_check(substr_count($gallery, 'public_shipping_line_markup(') === 2 && !str_contains($gallery, 'gallery-shipping-line'), 'the shipping line must be on the artwork page only, not on gallery cards');
// Issue #807: "at checkout" only where checkout is on for the work. Otherwise shipping is quoted.
$askAll = ['small' => ['home' => null, 'near' => null, 'world' => null], 'medium' => ['home' => null, 'near' => null, 'world' => null], 'large' => ['home' => null, 'near' => null, 'world' => null], 'bigger' => ['home' => null, 'near' => null, 'world' => null]];
foreach ([false, true] as $checkoutOn) ship_check(shipping_public_line($usWork, $askAll, 'US', $checkoutOn) === 'Shipping quoted separately', 'a work with every box on Ask me must say Shipping quoted separately');
ship_check(shipping_public_line($usWork, $usList, 'US', false) === 'Shipping quoted separately' && !str_contains(shipping_public_line($dkWork, $dkList, 'DK', false), 'at checkout'), 'a Showcase work said at checkout');
ship_check(shipping_public_line($dkWork, $dkList, 'DK', false) === 'Free shipping in Denmark · other countries quoted separately', 'the Danish home line without checkout is wrong');
ship_check(shipping_public_line($usWork, $usList, 'US', true) === 'Shipping added at checkout', 'a Studio work with checkout on and a price must still say Shipping added at checkout');
ship_check(str_contains($gallery, 'public_shipping_checkout_on((int)$studio[\'id\'],$art)') && str_contains($gallery, 'payment_checkout_public_is_enabled(new PdoPaymentDepartmentStore(db()),$studioId,$art,true'), 'the public shipping line does not ask the work\'s checkout');

// 11. Existing studios keep what they chose. Nothing is written to read it.
$GLOBALS['ship_settings'][5] = ['shipping_mode' => 'Included in the price', 'shipping_included' => true, 'shipping_answered' => true];
$GLOBALS['ship_settings'][6] = ['shipping_mode' => 'Worked out per order', 'shipping_included' => false, 'shipping_answered' => true];
$GLOBALS['ship_settings'][7] = ['shipping_included' => true];
foreach (shipping_list_sizes() as $row) {
    foreach (['home', 'near', 'world'] as $area) {
        ship_check(shipping_list_load(5)[$row][$area] === 'free' && shipping_list_load(7)[$row][$area] === 'free', 'free shipping in the price did not become Free in every box');
        ship_check(shipping_list_load(6)[$row][$area] === null, 'buyer pays did not leave the boxes empty');
    }
}
$buyerPays = array_replace($usWork, ['studio_id' => 6, 'shipping_price_mode' => 'separate', 'shipping_charge_minor' => 5200]);
ship_check(payment_checkout_shipping_minor($buyerPays + ['shipping_destination_country' => 'FR']) === 5200, 'a buyer-pays studio lost its per-work amount');
ship_check(payment_checkout_shipping_minor(array_replace($usWork, ['studio_id' => 5]) + ['shipping_destination_country' => 'FR']) === 0, 'a free-shipping studio charged shipping');
ship_check(!isset($GLOBALS['ship_settings'][5]['shipping_price_list']), 'reading the list wrote to the studio');

// 12. Saving: Free everywhere keeps the older "included" answer the rest of Studio reads.
$posted = shipping_list_from_post(['small' => ['home' => 'Free', 'near' => 'free', 'world' => '0'], 'medium' => ['home' => 'Free', 'near' => 'Free', 'world' => 'Free'], 'large' => ['home' => 'Free', 'near' => 'Free', 'world' => 'Free'], 'bigger' => ['home' => 'Free', 'near' => 'Free', 'world' => 'Free']]);
ship_check(shipping_list_all_free($posted, 'US') && !shipping_list_all_free($usList, 'US'), 'Free everywhere is not recognised');
ship_check(shipping_list_all_free(shipping_list_from_post(['small' => ['home' => 'Free', 'world' => 'Free'], 'medium' => ['home' => 'Free', 'world' => 'Free'], 'large' => ['home' => 'Free', 'world' => 'Free'], 'bigger' => ['home' => 'Free', 'world' => 'Free']]), 'JP'), 'a two-column list is not Free everywhere');
$selling = (string) file_get_contents(dirname(__DIR__) . '/public/app/selling_settings.php');
ship_check(str_contains($selling, "save_studio_setting(\$pdo, \$studioId, 'shipping_price_list', \$list);"), 'Settings, Selling does not save the list');

// 13. Settings, Selling: the list for a US studio and a Danish studio.
$render = static function (int $studioId, string $country): string {
    ob_start();
    render_selling_shipping_list($studioId, $country);
    return (string) ob_get_clean();
};
$GLOBALS['ship_settings'][1]['measurement_unit'] = 'in';
$usCard = $render(1, 'US');
foreach (['United States', 'Canada and Mexico', 'Rest of the world', 'Small · up to 20 in', 'Medium · up to 40 in', 'Large · up to 48 in', 'Bigger', 'placeholder="Ask me"', 'name="shipping_list[medium][home]" value="45.00"', 'name="shipping_list[large][home]" value="Free"', 'name="shipping_list[bigger][world]" value=""', 'Type an amount, or Free if it is in your price. An empty box is Ask me.'] as $text) ship_check(str_contains($usCard, $text), 'the US list is missing: ' . $text);
$dkCard = $render(2, 'DK');
foreach (['Denmark', 'Rest of the EU', 'Small · up to 50 cm', 'Large · up to 120 cm', 'name="shipping_list[medium][near]" value="250.00"'] as $text) ship_check(str_contains($dkCard, $text), 'the Danish list is missing: ' . $text);
ship_check(str_contains($render(3, 'JP'), '--ship-cols:2') && !str_contains($render(3, 'JP'), '[near]'), 'any other country must show two columns');
ship_check(str_contains($selling, "'What you charge buyers for shipping. Fill it in once; every work uses it.'"), 'the line above the list is missing');

// 14. Words: through the text helper, no em dashes, no duties wording.
foreach (['public/app/shipping_price_list.php', 'public/app/selling_settings.php', 'public/app/payment_checkout.php', 'public/app/public_gallery.php'] as $file) {
    $text = (string) file_get_contents(dirname(__DIR__) . '/' . $file);
    ship_check(!str_contains($text, '—'), "{$file} has an em dash");
    ship_check(stripos($text, 'duties') === false && stripos($text, 'import dut') === false, "{$file} mentions duties");
}

fwrite(STDOUT, "PASS: shipping price list by size and area, US and Danish checks, moms on shipping, Ask me stops checkout, sculptures ask, a work's own amount wins, Free shows Free, older studios keep their choice.\n");
