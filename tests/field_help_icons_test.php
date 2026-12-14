<?php
declare(strict_types=1);

/*
 * The gray "?" beside fields on the newer screens (owner decision, 18 October 2026).
 *
 * An audit found nine boxes on finished screens with no "?" while their neighbors had one. This check
 * draws each screen through its own code and fails if one of the nine loses its "?" or its words:
 *
 *   Print labels: Paper                     Counter an offer: Your price
 *   Record a payment: Received on, How it was paid
 *   Prepare invoice: Payment terms, Seller tax registration number, Where you are registered,
 *                    Buyer tax registration number
 *   Settings, Selling: Second currency (the page needs a whole studio, so its markup is read)
 *
 * Each "?" must sit inside the label of its box and carry words (the explanation and the screen-reader name).
 * It needs no database.
 */

define('STUDIO_OPS', true);

$GLOBALS['test_settings'] = ['artist_plan_key' => 'artist'];
$GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function db(): PDO { return $GLOBALS['db']; }
function studio_setting(int $studioId, string $key, mixed $default = null): mixed { return $GLOBALS['test_settings'][$key] ?? $default; }
function h(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
// The same helper the app defines in bootstrap.php.
function field_help(string $text, string $label = 'What this means'): string { return '<span class="help-dot" title="' . h($text) . '" data-help-label="' . h($label) . '">?</span>'; }
function csrf_field(): string { return '<input type="hidden" name="csrf_token" value="test">'; }
function flash(string $type, string $message): void {}
function redirect(string $location): never { throw new RuntimeException('redirect:' . $location); }
function url(string $page = 'dashboard', array $params = []): string { return './?' . http_build_query(['page' => $page] + $params); }
function asset_url(string $path): string { return $path . '?v=test'; }
function current_user(): ?array { return null; }
function config(string $key, mixed $default = null): mixed { return $default; }
function studio_today(int $studioId): string { return '2026-10-18'; }
function render_head(string $title, string $bodyClass = ''): void { echo '<!doctype html><html><head><meta charset="utf-8"><title>' . h($title) . '</title></head><body class="' . h($bodyClass) . '">'; }
function decimal_display(mixed $value): string { return $value === null || $value === '' ? '' : rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.'); }
function public_versioned_image_url(string $path, mixed $version = ''): string { return $path; }
function microsite_get(PDO $pdo, int $studioId): ?array { return null; }
function public_artwork(int $studioId, int $artworkId, bool $allowPrivatePreview = false): ?array { return null; }

$root = dirname(__DIR__);
require $root . '/public/app/ui_text.php';
require $root . '/public/app/artworks.php';
require $root . '/public/app/microsite_domains.php';
require $root . '/public/app/microsite_host.php';
require $root . '/public/app/fair_kit.php';
require $root . '/public/app/collector_offers.php';
require $root . '/public/app/studio_rentals.php';
require $root . '/public/app/invoice_preparation.php';

$fail = static function (string $message): never { throw new RuntimeException($message); };
$passed = 0;

/** The "?" inside the label that holds the control called $control, with its two lines of words. */
$helpOf = static function (string $html, string $control, string $screen) use ($fail): array {
    $page = new DOMDocument();
    @$page->loadHTML('<?xml encoding="utf-8"?><div id="screen">' . $html . '</div>');
    $xpath = new DOMXPath($page);
    $found = $xpath->query('//*[@name=' . "'" . $control . "'" . ']');
    if ($found === false || $found->length === 0) $fail("{$screen}: the box '{$control}' is not on the screen.");
    $labels = $xpath->query('ancestor::label[1]', $found->item(0));
    if ($labels === false || $labels->length === 0) $fail("{$screen}: '{$control}' is not inside a label.");
    $dots = $xpath->query('.//span[contains(concat(" ", normalize-space(@class), " "), " help-dot ")]', $labels->item(0));
    if ($dots === false || $dots->length !== 1) $fail("{$screen}: the label of '{$control}' must hold exactly one gray ? (help-dot), found " . ($dots === false ? 0 : $dots->length) . '.');
    $dot = $dots->item(0);
    if (trim($dot->textContent) !== '?') $fail("{$screen}: the help mark of '{$control}' must show a ?.");
    $text = trim($dot->getAttribute('title'));
    $name = trim($dot->getAttribute('data-help-label'));
    if (mb_strlen($text) < 40) $fail("{$screen}: the explanation of '{$control}' is missing or too short.");
    if (mb_strlen($text) > 260) $fail("{$screen}: the explanation of '{$control}' is too long for one small card.");
    if ($name === '' || !str_ends_with($name, '?')) $fail("{$screen}: the ? of '{$control}' needs its screen-reader question.");
    // One plain voice: no em dash, no old product name, no engineering words.
    foreach (["\u{2014}", "\u{2013}", 'Far' . 'base', 'API', 'JSON'] as $banned) {
        if (str_contains($text . ' ' . $name, $banned)) $fail("{$screen}: the words of '{$control}' must not contain {$banned}.");
    }
    return [$text, $name];
};
$check = static function (bool $ok, string $message) use (&$passed, $fail): void { if (!$ok) $fail($message); $passed++; echo "PASS: {$message}\n"; };
$seen = [];

// 1. Print labels, Paper (US Letter or A4).
$user = ['studio_id' => 1, 'country_code' => 'US'];
$sheet = fair_kit_sheet($user, [['id' => 1, 'title' => 'Field Notes', 'inventory_id' => 'SG-1', 'primary_image' => '', 'updated_at' => '2026-10-17 10:00:00', 'price_minor' => 100000, 'currency_code' => 'USD', 'availability_status' => 'available']], [1]);
$seen['Paper'] = $helpOf($sheet, 'paper', 'Print labels');
$check(str_contains($seen['Paper'][0], 'US Letter or A4') && str_contains($seen['Paper'][0], 'Settings, Selling'), 'Print labels: Paper has its "?" and says what paper it sets and where it starts');

// 2. Counter an offer, Your price.
$offer = ['id' => 7, 'currency_code' => 'USD'];
ob_start();
render_collector_offer_answer_forms($offer);
$counter = (string) ob_get_clean();
$seen['Your price'] = $helpOf($counter, 'counter_amount', 'Counter an offer');
$check(str_contains($seen['Your price'][0], 'replaces their offer'), 'Counter an offer: Your price has its "?" and says it replaces their offer');

// 3. Record a payment, Received on and How it was paid.
$rental = ['id' => 3, 'status' => 'out', 'currency_code' => 'USD', 'rental_number' => 'R-0003', 'end_on' => '2026-12-18', 'deposit_minor' => 0, 'rest_due' => 'return', 'contact_name' => 'Maya', 'upfront_percent' => '50',
    'insurance_by' => 'renter', 'insurance_certificate' => '', 'insurance_coverage_minor' => 0, 'terms_text' => ''];
$line = ['id' => 11, 'kind' => 'upfront', 'status' => 'due', 'amount_minor' => 100000, 'paid_minor' => 0, 'due_on' => '2026-10-19', 'paid_on' => null, 'method' => null];
ob_start();
render_studio_rental_dialogs($user, $rental, [], [$line]);
$dialogs = (string) ob_get_clean();
$seen['Received on'] = $helpOf($dialogs, 'paid_on', 'Record a payment');
$seen['How it was paid'] = $helpOf($dialogs, 'method', 'Record a payment');
$check(str_contains($seen['Received on'][0], 'today is used'), 'Record a payment: Received on has its "?" and says an empty date becomes today');
$check(str_contains($seen['How it was paid'][0], 'kept with the payment'), 'Record a payment: How it was paid has its "?" and says it is kept with the payment');

// 4. Prepare invoice, four boxes.
$snapshot = ['title' => 'Field Notes', 'amounts' => ['tax' => '$0.00', 'total' => '$1,000.00'], 'tax_details' => ['tax_label' => '', 'tax_number' => '', 'tax_jurisdiction' => ''], 'sender_name' => 'Visit Studio', 'sender_country' => 'US'];
$sale = ['id' => 5, 'status' => 'paid', 'artwork_minor' => 100000, 'shipping_minor' => 0, 'tax_minor' => 0, 'currency_code' => 'USD', 'shipping_price_mode' => 'included'];
ob_start();
invoice_preparation_form($user, ['id' => 9], $sale, $snapshot, ['revision' => 0, 'details' => ['tax_rows' => []]], 'invoice');
$prepare = (string) ob_get_clean();
foreach (['payment_terms' => 'Payment terms', 'tax_number' => 'Seller tax registration number', 'tax_jurisdiction' => 'Where you are registered', 'buyer_tax_id' => 'Buyer tax registration number'] as $control => $label) {
    $seen[$label] = $helpOf($prepare, $control, 'Prepare invoice');
    $check(true, "Prepare invoice: {$label} has its \"?\"");
}
$check(str_contains($seen['Payment terms'][0], 'does not schedule or collect a payment'), 'Prepare invoice: Payment terms says it collects nothing');
$check(str_contains($seen['Seller tax registration number'][0], 'does not change the tax or the total'), 'Prepare invoice: the seller number says it never changes the tax');
$check(str_contains($seen['Where you are registered'][0], 'only when a tax number is entered'), 'Prepare invoice: Where you are registered says when it prints');
$check(str_contains($seen['Buyer tax registration number'][0], 'does not change the tax or the total'), 'Prepare invoice: the buyer number says it never changes the tax');
// The page needs the shared help script, or a "?" cannot open its card on a phone and sits on its own line.
$check(str_contains($prepare, 'assets/app-core.js'), 'Prepare invoice loads the shared help script so the "?" opens its card');

// 5. Settings, Selling, Second currency. The screen needs a whole studio, so its source is read the same way.
$selling = (string) file_get_contents($root . '/public/app/selling_settings.php');
$check((bool) preg_match('#<label>Second currency <\?=field_help\(t\(\'settings\.selling\.second_currency_help\',\'[^\']{40,260}\'\),t\(\'settings\.selling\.second_currency_help_label\',\'[^\']+\?\'\)\)\?>[^<]*<span class="optional">Optional</span><select name="secondary_currency_code"#', $selling), 'Settings, Selling: Second currency has its "?" in its label, before Optional');
preg_match('#second_currency_help\',\'([^\']+)\'#', $selling, $second);
$seen['Second currency'] = [$second[1] ?? '', ''];
$check(str_contains($second[1] ?? '', 'checkout still uses your main currency') && !str_contains($second[1] ?? '', "\u{2014}"), 'Settings, Selling: Second currency says checkout stays in the main currency');

// The nine, once each, with words nobody else shares.
$check(count($seen) === 9, 'All nine boxes were drawn');
$texts = array_map(static fn (array $pair): string => $pair[0], $seen);
$check(count(array_unique($texts)) === count($texts), 'Every "?" explains its own box, no two share words');

echo "Field help icons: OK ({$passed} checks)\n";
