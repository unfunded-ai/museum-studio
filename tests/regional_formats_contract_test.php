<?php

declare(strict_types=1);

// Owner decision 15, 14 October 2026: the country an artist sells from sets
// the date style, number style, measurement unit and time zone at once. Each
// stays changeable. The United States writes "Oct 14, 2026", everyone else
// "14 Oct 2026", month always a word. Dates, prices and paperwork follow the
// studio's saved styles everywhere.

define('STUDIO_OPS', true);
$root = dirname(__DIR__);
$GLOBALS['regional_settings'] = [];
function studio_setting(int $studioId, string $key, mixed $default = null): mixed
{
    return $GLOBALS['regional_settings'][$studioId][$key] ?? $default;
}
function current_user(): ?array
{
    return ['studio_id' => 7, 'country_code' => 'DK'];
}
require $root.'/public/app/studio_time.php';
require $root.'/public/app/artworks.php';
require $root.'/public/app/invoice_details.php';
require $root.'/public/app/ui_text.php';

function regional_check(bool $ok, string $why): void
{
    if (!$ok) {
        fwrite(STDERR, "Regional formats contract failed: $why\n");
        exit(1);
    }
}

// The country decides everything at once.
regional_check(studio_country_formats('US', 'America/Los_Angeles') === ['dates' => 'Sep 12, 2026', 'numbers' => '4,500.00', 'measurement' => 'in', 'time_zone' => 'America/Los_Angeles'], 'a Los Angeles artist keeps US styles and their own time zone');
regional_check(studio_country_formats('DK', 'America/Los_Angeles') === ['dates' => '12 Sep 2026', 'numbers' => '4.500,00', 'measurement' => 'cm', 'time_zone' => 'Europe/Copenhagen'], 'Denmark sets day-first dates, 4.500,00, centimeters and Copenhagen time');
regional_check(studio_country_formats('FR')['numbers'] === '4 500,00' && studio_country_formats('GB')['numbers'] === '4,500.00' && studio_country_formats('GB')['measurement'] === 'cm', 'France and the UK number styles or units are wrong');
regional_check(studio_country_time_zone('US', '') === 'America/New_York' && studio_country_time_zone('AU', '') === 'Australia/Sydney', 'countries with several zones start from the main one');
regional_check(studio_date_styles() === ['12 Sep 2026', 'Sep 12, 2026', '2026-09-12'] && studio_number_styles() === ['4,500.00', '4.500,00', '4 500,00'], 'the style choices changed');

// Written-out dates follow the studio's style; machine dates never change.
$at = new DateTimeImmutable('2026-10-14 14:30', new DateTimeZone('UTC'));
regional_check($at->format(studio_date_pattern('j M Y', 'Sep 12, 2026')) === 'Oct 14, 2026', 'US short date');
regional_check($at->format(studio_date_pattern('F j, Y', '12 Sep 2026')) === '14 October 2026', 'day-first long date');
regional_check($at->format(studio_date_pattern('j M', '2026-09-12')) === '2026-10-14', 'ISO date');
regional_check($at->format(studio_date_pattern('M j, Y \a\t g:i a', '12 Sep 2026')) === '14 Oct 2026 at 2:30 pm', 'date with time keeps its time');
regional_check(studio_date_pattern('Y-m-d', 'Sep 12, 2026') === 'Y-m-d' && studio_date_pattern('F Y', '2026-09-12') === 'F Y', 'machine dates must not change');

// The signed-in studio's style is used when the caller does not name one.
regional_check(studio_format_date('j M Y', '2026-10-14') === '14 Oct 2026', 'a Danish studio without a saved style writes day first');
$GLOBALS['regional_settings'][7] = ['date_format' => 'Sep 12, 2026', 'number_format' => '4.500,00'];
studio_formats_forget();
regional_check(studio_format_date('j F Y', '2026-10-14') === 'October 14, 2026', 'a saved date style wins');
regional_check(format_money(450000, 'DKK') === 'DKK 4.500,00' && format_money(450000, 'USD', '4,500.00') === '$4,500.00' && format_money(450000, 'SEK', '4 500,00') === 'SEK 4 500,00', 'amounts must follow the number style');

// Public pages write prices the way that studio writes them.
$GLOBALS['regional_settings'][9] = ['number_format' => '4 500,00'];
studio_format_for_public_studio(9);
regional_check(format_money(120050, 'EUR') === 'EUR 1 200,50', 'public pages use the page owner\'s number style');
unset($GLOBALS['studio_format_studio_id']);

// Issued paperwork keeps the styles it was issued with; older documents print as stored.
regional_check(invoice_format_money(450000, 'DKK', '4.500,00') === 'DKK 4.500,00' && invoice_format_money(450000, 'USD', '') === '$4,500.00', 'invoice amounts must not be styled twice');
regional_check(invoice_display_date('2026-10-14', ['date_format' => 'Sep 12, 2026']) === 'Oct 14, 2026' && invoice_display_date('2026-10-14', []) === '2026-10-14', 'invoice dates follow the document style');

// Measurements: a saved choice wins, otherwise the country.
regional_check(studio_measurement_unit(7) === 'cm' && studio_measurement_unit(8, 'US') === 'in', 'new works start in the country\'s unit');

// The text helper fills placeholders and nothing else.
regional_check(t('x.y', '{count} works sold in {country}', ['count' => 3, 'country' => 'Denmark']) === '3 works sold in Denmark' && t('x.z', 'Dates') === 'Dates', 'the text helper changed');

// Wiring: Selling saves dates and moves measurements and time zone with a new
// country; Studio points to Selling for dates; signup saves all four.
$selling = (string) file_get_contents($root.'/public/app/selling_settings.php');
$approved = (string) file_get_contents($root.'/public/app/settings_approved.php');
$signup = (string) file_get_contents($root.'/public/app/signup.php');
$script = (string) file_get_contents($root.'/public/assets/selling-settings.js');
regional_check(str_contains($selling, "name=\"date_format\" data-selling-dates") && str_contains($selling, "save_studio_setting(\$pdo, \$studioId, 'date_format', \$dates)"), 'Selling must offer and save Dates');
regional_check(str_contains($selling, "studio_country_measurement(\$country)") && str_contains($selling, 'studio_country_time_zone($country, $zone)'), 'a new country must bring its measurements and time zone');
regional_check(str_contains($script, 'dates.value = pick.dates'), 'the Dates choice must follow the country on screen');
regional_check(str_contains($approved, "t('settings.studio.set_under_selling','Set under Selling')") && !str_contains($approved, "'Centimetres'"), 'Studio must point Dates to Selling and spell Centimeters the American way');
regional_check(str_contains($signup, "'date_format',\$formats['dates']") && str_contains($signup, "'measurement_unit',\$formats['measurement']"), 'signup must save the country\'s date style and unit');

// Paper: US Letter in the United States, Canada, Mexico and a few American
// countries; A4 everywhere else. Shipping labels and certificates follow it.
regional_check(studio_country_paper('US') === 'letter' && studio_country_paper('CA') === 'letter' && studio_country_paper('MX') === 'letter' && studio_country_paper('DK') === 'A4' && studio_country_paper('GB') === 'A4' && studio_country_paper('AU') === 'A4', 'paper size by country is wrong');
regional_check(studio_paper(7) === 'A4' && studio_paper(8, 'US') === 'letter', 'a studio prints on its country\'s paper');
$label = (string) file_get_contents($root.'/public/app/shipping_label.php');
$coa = (string) file_get_contents($root.'/public/app/certificate.php');
$coaCss = (string) file_get_contents($root.'/public/assets/certificate.css');
regional_check(str_contains($label, '@page{size:A4;margin:12mm}') && str_contains($coa, '@page{size:A4;margin:0}') && str_contains($coa, "coa-a4") && str_contains($coaCss, '.coa-a4 .coa-page{width:595pt}'), 'labels and certificates must print on A4 outside Letter countries');

// Lists: a long amount such as DKK 125.000,00 must not run into the date,
// and the form sits above the list when there is no room beside it.
$css = (string) file_get_contents($root.'/public/assets/app.css');
regional_check(str_contains($css, '.quotes-row{grid-template-columns:minmax(118px,1.2fr) minmax(92px,.9fr) minmax(82px,124px) 92px 62px}') && str_contains($css, '@media(max-width:1439px){.people-layout,.quotes-layout{grid-template-columns:1fr}}') && str_contains($css, '.quotes-list-head+.list-finder{margin:0;padding:12px 20px 0}'), 'Private prices and People must not overlap at laptop widths');

// Lookbooks follow the same paper: A4 pages and A4 PDFs outside the Letter
// countries (owner decision, 14 October 2026).
$gallery = (string) file_get_contents($root.'/public/app/public_gallery.php');
$lookbookCss = (string) file_get_contents($root.'/public/assets/lookbook-pages.css');
$purpose = (string) file_get_contents($root.'/public/assets/studio-page-purpose.js');
regional_check(str_contains($gallery, "studio_paper((int)\$book['studio_id'])==='A4'?' is-a4':''"), 'an A4 studio\'s lookbook must be marked A4');
regional_check(str_contains($lookbookCss, '.lookbook-shell.is-a4.is-landscape{--lb-w:1123px;--lb-h:794px}') && str_contains($lookbookCss, '.lookbook-shell.is-a4.is-portrait{--lb-w:794px;--lb-h:1123px}') && str_contains($lookbookCss, '@page lookbook-landscape-a4{size:A4 landscape;margin:0}') && str_contains($lookbookCss, '@page lookbook-portrait-a4{size:A4 portrait;margin:0}'), 'A4 lookbooks must show and print on A4');
regional_check(str_contains($lookbookCss, '@page lookbook-landscape{size:11in 8.5in;margin:0}') && str_contains($lookbookCss, '.lookbook-shell.is-landscape{--lb-w:1056px;--lb-h:816px}'), 'Letter lookbooks must stay on US Letter');
regional_check(str_contains($purpose, 'US Letter in the United States, Canada and Mexico, A4 everywhere else'), 'the lookbook help must say which paper the PDF uses');

// Paper is a choice under Settings, Selling (owner request, 14 October 2026,
// 13:13 PT): the country picks it, a saved choice wins, and Numbers, Dates and
// Paper sit together in one row of three under Where you sell from.
regional_check(studio_paper_sizes() === ['letter', 'A4'], 'the paper choices changed');
$GLOBALS['regional_settings'][8]['paper_size'] = 'A4';
$GLOBALS['regional_settings'][7]['paper_size'] = 'letter';
$GLOBALS['regional_settings'][9]['paper_size'] = 'B5';
regional_check(studio_paper(8, 'US') === 'A4' && studio_paper(7) === 'letter' && studio_paper(9, 'DK') === 'A4', 'a saved Paper choice must win and an unknown one must fall back to the country');
unset($GLOBALS['regional_settings'][8]['paper_size'], $GLOBALS['regional_settings'][7]['paper_size'], $GLOBALS['regional_settings'][9]['paper_size']);
$selling = (string) file_get_contents($root.'/public/app/selling_settings.php');
$script = (string) file_get_contents($root.'/public/assets/selling-settings.js');
$css = (string) file_get_contents($root.'/public/assets/app.css');
$index = (string) file_get_contents($root.'/public/studio/index.php');
$purpose = (string) file_get_contents($root.'/public/assets/studio-page-purpose.js');
regional_check(str_contains($selling, 'name="paper_size" data-selling-paper') && str_contains($selling, "save_studio_setting(\$pdo, \$studioId, 'paper_size', \$paper)") && str_contains($selling, "'paper' => studio_country_paper((string) \$code)"), 'Selling must offer, follow and save Paper');
regional_check(str_contains($script, 'paper.value = pick.paper'), 'the Paper choice must follow the country on screen');
$firstBox = substr($selling, (int) strpos($selling, '<div class="set-lead">Where you sell from</div>'), 6000);
$rowOne = (int) strpos($firstBox, '<div class="set-grid3">');
$rowTwo = (int) strpos($firstBox, '<div class="set-grid3">', $rowOne + 1);
regional_check($rowOne > 0 && $rowTwo > $rowOne && strpos($firstBox, 'name="secondary_currency_code"') < $rowTwo && strpos($firstBox, 'name="number_format"') > $rowTwo && strpos($firstBox, 'name="date_format"') > $rowTwo && strpos($firstBox, 'name="paper_size"') > $rowTwo, 'Where you sell from must show two rows of three: Country, Main currency, Second currency, then Numbers, Dates, Paper');
regional_check(str_contains($selling, "Your country sets these. Paper is for invoices, certificates, lookbooks and shipping labels."), 'the line under Numbers, Dates and Paper is missing');
regional_check(str_contains($css, '.settings-approved [data-selling-settings] .set-card .set-grid3>label{grid-template-columns:auto minmax(0,1fr)}') && str_contains($css, '.settings-approved [data-selling-settings] .set-card .set-grid3>label>.optional{align-self:end;margin-left:6px;padding-bottom:1px}'), 'Optional and the help dots must sit level with their labels in the rows of three');
regional_check(str_contains($index, "studio_paper((int) \$paperUser['studio_id']") && str_contains($index, "@page{size:"), 'invoices, receipts and other paperwork must print on the studio\'s Paper');
regional_check(str_contains($purpose, 'Change it under Settings, Selling.') && str_contains($purpose, 'your paper and your measurements'), 'the yellow help must say where Paper is chosen');

echo "Regional formats contract passed.\n";
