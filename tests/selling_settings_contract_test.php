<?php

declare(strict_types=1);

// Settings, Selling and the Payments page (owner decisions, 13 October 2026).
// Protects: one Selling tab instead of Regional and Sales tax, Required only
// once a card company is chosen, no yes or no tax question, the local tax
// word, PayPal and No Cards only, signup Country & currency, the wider
// drawer, level Optional/Required tags and "Sales tax" on empty invoices.

define('STUDIO_OPS', true);
$root = dirname(__DIR__);
$GLOBALS['selling_settings'] = [];
function h(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function field_help(string $text, string $label = ''): string { return '<span class="help-dot">?</span>'; }
function studio_setting(int $studioId, string $key, mixed $default = ''): mixed { return $GLOBALS['selling_settings'][$key] ?? $default; }
function microsite_slug_normalize(string $value): string { return $value; }
function microsite_assert_claimable(string $value): void {}
function selling_check(bool $ok, string $message): void
{
    if ($ok) return;
    fwrite(STDERR, "Selling contract failed: {$message}\n");
    exit(1);
}

require $root . '/public/app/payment_department.php';
require $root . '/public/app/settings_approved.php';
require $root . '/public/app/signup_policy.php';

// One Selling tab replaces Regional and Sales tax; old links land on it.
$sections = approved_setting_sections();
selling_check(array_values($sections) === ['You','Studio','Appearance','Selling','Shipping','Account'], 'Settings tabs are not You, Studio, Appearance, Selling, Shipping, Account');
selling_check(approved_setting_section('regional') === 'selling' && approved_setting_section('tax') === 'selling' && approved_setting_section('studio') === 'studio', 'old Regional and Sales tax links must land on Selling');

// Payments offers PayPal and No Cards only, in every country.
$pref = ['studio_id' => 1, 'selected_provider' => 'paypal'];
selling_check(array_keys(payment_provider_card_models($pref, [], true)) === ['paypal', 'no_checkout'], 'Payments must offer PayPal and No Cards only');

// The local word for the tax, never a list of examples.
selling_check(studio_selling_tax_word('DK') === 'Moms' && studio_selling_tax_word('se') === 'Moms' && studio_selling_tax_word('GB') === 'VAT' && studio_selling_tax_word('AU') === 'GST' && studio_selling_tax_word('BR') === 'VAT or sales tax', 'local tax words are wrong');
selling_check(studio_selling_country_defaults('DK') === ['currency' => 'DKK', 'numbers' => '4.500,00'] && studio_selling_country_defaults('US') === ['currency' => 'USD', 'numbers' => '4,500.00'] && studio_selling_country_defaults('DE')['currency'] === 'EUR', 'country defaults are wrong');

// Required only when a card company is chosen. No Cards forces nothing.
selling_check(studio_selling_required(1) === false, 'Selling must not be required before a company is chosen');
$GLOBALS['selling_settings'] = ['payment_provider_choice_v2_answered' => true, 'payment_provider' => 'No checkout at all'];
selling_check(studio_selling_required(1) === false, 'No Cards must force nothing');
$GLOBALS['selling_settings']['payment_provider'] = 'PayPal';
selling_check(studio_selling_required(1) === true, 'a card company must make Selling required');

// Render the real Selling tab for a Danish and a US artist.
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE studio_tax_profiles (studio_id INTEGER PRIMARY KEY,legal_name TEXT,address_line1 TEXT,address_line2 TEXT,city TEXT,state_code TEXT,postal_code TEXT,country_code TEXT,address_fingerprint TEXT,verification_state TEXT,verified_at TEXT,verified_source TEXT,verified_source_version TEXT,created_at TEXT,updated_at TEXT,declared_rate_millionths INTEGER,declared_rate_set_at TEXT,declared_rate_set_by_user_id INTEGER)');
$_SESSION = [];
$render = static function (string $country, string $currency) use ($pdo): string {
    ob_start();
    render_selling_settings(['studio_id' => 1, 'country_code' => $country, 'currency_code' => $currency], $pdo);
    return (string) ob_get_clean();
};
$dk = $render('DK', 'DKK');
foreach ([
    'Fill in the boxes marked Required', 'Then collectors can pay on your website. It takes about two minutes.',
    'Where you sell from', 'Change it any time.', 'Show the second currency next to my prices', 'A smaller, approximate amount in parentheses.',
    'Business name and address', 'Printed on your invoices. Never shown on your website.', 'placeholder="Your name or your studio name"',
    '<span data-selling-word>Moms</span>', 'The tax already in your prices. Not your income tax.', 'Your prices include it. Buyers outside <span data-selling-area>the EU</span> pay your price without it.',
    'Word on invoices <span class="optional">Optional</span>', 'placeholder="Sales tax"', 'Leave empty to print Sales tax.',
    'What you charge buyers for shipping. Fill it in once; every work uses it.', '<span class="set-ship-head">Denmark</span>', '<span class="set-ship-head">Rest of the EU</span>', '<span class="set-ship-head">Rest of the world</span>', 'Type an amount, or Free if it is in your price. An empty box is Ask me. Sculptures are Ask me. A shipping amount set on a work always wins.',
    'On your invoices <span class="optional">Optional</span>', 'Only if you need them.', 'placeholder="For example, Due within 30 days"', 'placeholder="Only if you have one"', 'placeholder="For example, Denmark"',
    '<option value="" selected>None</option>',
] as $text) selling_check(str_contains($dk, $text) || ($text === '<option value="" selected>None</option>' && str_contains($dk, '<option value="">None</option>')), 'Danish Selling tab is missing: ' . $text);
selling_check(substr_count($dk, 'set-required">Required</span>') === 3, 'a card company must tag address, tax and shipping as Required');
selling_check(!str_contains($dk, '1 of 4') && !str_contains($dk, "don’t add tax") && !str_contains($dk, 'Yes, add tax'), 'no counter and no yes or no tax question');
$GLOBALS['selling_settings']['payment_provider'] = 'PayPal';
$usPaypal = $render('US', 'USD');
selling_check(str_contains($usPaypal, '<span>Sales tax rate</span>') && str_contains($usPaypal, 'Buyers in your state pay it on the artwork. Buyers in other states and countries pay none.') && !str_contains($usPaypal, 'Nothing to fill in.') && substr_count($usPaypal, 'set-required">Required</span>') === 3, 'US with Square must ask for one sales tax rate');
selling_check(studio_selling_parse_us_rate('9.5') === 95000 && studio_selling_parse_us_rate('7,25 %') === 72500 && studio_selling_parse_us_rate('') === null && studio_selling_parse_us_rate('0') === 0, 'US sales tax rate parsing');
try { studio_selling_parse_us_rate('25'); selling_check(false, 'a 25% US sales tax rate was accepted'); } catch (InvalidArgumentException) {}
require_once $root . '/public/app/tax/government_tax_engine.php';
$pdo->exec("INSERT INTO studio_tax_profiles (studio_id,country_code,state_code,declared_rate_millionths) VALUES (7,'US','CA',95000)");
$buyer = static fn (string $state, string $country = 'US', string $zip = '90012'): array => ['address_line1' => '1 Main St', 'city' => 'Town', 'state_code' => $state, 'postal_code' => $zip, 'country_code' => $country];
$inState = government_tax_us_typed_rate_quote($pdo, 7, $buyer('CA'), 100000, 5000, true);
selling_check($inState['artwork_tax_minor'] === 9500 && $inState['shipping_tax_minor'] === 0 && $inState['tax_minor'] === 9500 && $inState['tax_reason_code'] === 'seller_state_declared_rate', 'a California buyer must pay 9.5% on the artwork only');
selling_check(government_tax_us_typed_rate_quote($pdo, 7, $buyer('NY', 'US', '10001'), 100000, 5000, true)['tax_minor'] === 0 && government_tax_us_typed_rate_quote($pdo, 7, $buyer('', 'DK', '9000'), 100000, 5000, true)['tax_minor'] === 0, 'buyers in other states and countries must pay no sales tax');
$GLOBALS['selling_settings']['payment_provider'] = 'PayPal';
$pdo->exec("INSERT INTO studio_tax_profiles (studio_id,country_code,state_code) VALUES (8,'US','NY')");
$readyAt = new DateTimeImmutable('2026-10-14 12:00:00', new DateTimeZone('UTC'));
selling_check(studio_tax_readiness($pdo, 7, $readyAt)['ready'] === true && studio_tax_readiness($pdo, 8, $readyAt)['reason_code'] === 'declared_tax_rate_needed', 'a typed US rate must make a PayPal studio ready, a missing one must ask for it');
selling_check(studio_selling_status($pdo, 7, 'US')['tax'] === true && studio_selling_status($pdo, 8, 'US')['tax'] === false, 'Selling must require the US rate for PayPal');
selling_check(studio_tax_uses_typed_us_rate(['country_code' => 'US'], 'paypal') && !studio_tax_uses_typed_us_rate(['country_code' => 'DK'], 'paypal'), 'only US PayPal studios type a rate');
$GLOBALS['selling_settings']['payment_provider'] = 'PayPal';
$GLOBALS['selling_settings'] = [];
$calm = $render('US', 'USD');
selling_check(str_contains($calm, 'You only need this when collectors pay on your website. Fill it in now or later.') && !str_contains($calm, 'set-required') && !str_contains($calm, 'set-trial'), 'without a card company Selling must be calm and require nothing');

// Signup: Country & currency, two currencies at most.
$options = signup_options(['terms_accepted' => '1', 'display_name' => 'Eli', 'country_code' => 'DK', 'currency' => 'DKK', 'secondary_currency' => 'EUR']);
selling_check($options['country_code'] === 'DK' && $options['currency'] === 'DKK' && $options['secondary_currency'] === 'EUR' && $options['currencies'] === ['DKK', 'EUR'], 'signup must save country, main and second currency');
$plain = signup_options(['terms_accepted' => '1', 'display_name' => 'Eli', 'country_code' => 'US', 'currency' => 'USD']);
selling_check($plain['secondary_currency'] === '' && $plain['currencies'] === ['USD'], 'second currency must default to None');
try { signup_options(['terms_accepted' => '1', 'display_name' => 'Eli', 'country_code' => 'DK', 'currency' => 'DKK', 'secondary_currency' => 'DKK']); selling_check(false, 'a second currency equal to the main one was accepted'); } catch (InvalidArgumentException) {}
$signup = (string) file_get_contents($root . '/public/app/signup.php');
selling_check(str_contains($signup, "UPDATE studios SET country_code=?,currency_code=? WHERE id=?") && str_contains($signup, "save_studio_setting(\$pdo,\$studioId,'secondary_currency_enabled',false);"), 'signup must save the country and keep the second currency off the gallery');

// Payments: payment company, account and the Buy button only.
$modules = (string) file_get_contents($root . '/public/app/modules.php');
$index = (string) file_get_contents($root . '/public/studio/index.php');
selling_check(str_contains($index, "['Payments', 'store', 'getting-paid', url('getting-paid')]"), 'menu must say Payments and keep the getting-paid address');
foreach (["render_app_start(\$user,'Payments','getting-paid'", '<h1>Payments<?=help_mark(', 'Finish Selling in Settings', 'Fill in the boxes marked Required under Settings, Selling. Then you can turn on the Buy button. Collectors can still inquire meanwhile.', '>Open Selling</a>', "'3. Turn on the Buy button'", 'Locked until Selling in Settings is finished.', "redirect(url('getting-paid', ['settings' => 1, 'section' => 'selling']));"] as $text) selling_check(str_contains($modules, $text), 'Payments is missing: ' . $text);
selling_check(!str_contains($modules, "setting_toggle('collect_tax'") && !str_contains($modules, 'name="selling_currency"') && !str_contains($modules, "save_studio_setting(\$pdo, \$studioId, 'collect_tax'"), 'tax switch and selling currency must leave Payments');

// Tax is always added at checkout; empty invoice word prints Sales tax.
selling_check(str_contains((string) file_get_contents($root . '/public/app/payment_checkout.php'), '$collectTax=true;') && str_contains((string) file_get_contents($root . '/public/app/public_gallery.php'), '$id,$art,true,$checkoutNow'), 'tax must always be added at checkout');
selling_check(str_contains((string) file_get_contents($root . '/public/app/invoice_details.php'), "?: 'Sales tax';"), 'an empty invoice word must print Sales tax');

// Wider drawer, a little more air, tags level with their labels.
$css = (string) file_get_contents($root . '/public/assets/app.css');
foreach (['@media(min-width:721px){.drawer-panel[data-drawer="settings"]{width:720px}', '.settings-approved .set-card .set-grid2>label>.optional{align-self:end;margin-left:6px;padding-bottom:1px}', '.set-lead .optional{margin-left:8px;vertical-align:2px}', '.optional.set-required{color:#a1400f}', '.settings-approved .set-grid2{gap:20px 22px}'] as $rule) selling_check(str_contains($css, $rule), 'stylesheet is missing: ' . $rule);
selling_check(str_contains($css, '.drawer-panel{position:fixed;top:0;right:0;bottom:0;width:560px;'), 'other drawers must keep their own width');

fwrite(STDOUT, "PASS: Settings, Selling replaces Regional and Sales tax, Required only after a card company, local tax word, PayPal and No Cards, signup Country & currency, and Payments holds only the company, account and Buy button.\n");
