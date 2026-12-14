<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

require_once dirname(__DIR__).'/ui_text.php';

/*
 * Prices abroad include the artist's own tax (product decision, 16 October
 * 2026, issue #676). Outside the United States the price the artist types
 * already holds their VAT, as galleries in the EU show it. Delivered inside the
 * home area, the buyer pays exactly that price. Delivered outside it, the VAT
 * comes off. The home area is the EU for an artist in an EU country and the
 * artist's own country anywhere else. US studios are unchanged.
 *
 * The country word list and the EU list live here together, so Settings,
 * checkout, the public pages and invoices all read the same two lists.
 */

/**
 * What each country calls the tax added to a sale. Danes read "tax rate" as
 * income tax, so the card speaks their own word. Unknown countries get a
 * neutral name.
 */
function studio_selling_tax_words(): array
{
    return [
        'DK'=>'Moms','SE'=>'Moms','NO'=>'MVA','FI'=>'ALV','DE'=>'MwSt.','AT'=>'USt.','FR'=>'TVA','BE'=>'TVA/BTW',
        'NL'=>'Btw','ES'=>'IVA','IT'=>'IVA','PT'=>'IVA','IE'=>'VAT','GB'=>'VAT','CH'=>'MWST','PL'=>'VAT',
        'CZ'=>'DPH','AU'=>'GST','NZ'=>'GST','CA'=>'GST/HST','SG'=>'GST','IN'=>'GST','ZA'=>'VAT','MX'=>'IVA',
    ];
}

function studio_selling_tax_word(string $countryCode): string
{
    return studio_selling_tax_words()[strtoupper(trim($countryCode))] ?? 'VAT or sales tax';
}

/** The 27 member states of the European Union. Norway, Switzerland and the UK are not among them. */
function studio_eu_countries(): array
{
    return ['AT','BE','BG','HR','CY','CZ','DK','EE','FI','FR','DE','GR','HU','IE','IT','LV','LT','LU','MT','NL','PL','PT','RO','SK','SI','ES','SE'];
}

/** The tax word buyers read next to a price that includes it: the country's own word, VAT where the list has none. */
function studio_price_tax_word(string $countryCode): string
{
    return studio_selling_tax_words()[strtoupper(trim($countryCode))] ?? 'VAT';
}

/** The same word inside a sentence: "Including moms", but "Including MwSt." and "Including VAT". */
function studio_price_tax_word_in_sentence(string $countryCode): string
{
    $word = studio_price_tax_word($countryCode);
    return preg_match('/^[A-Z][a-z]+$/D', $word) === 1 ? strtolower($word) : $word;
}

/** EU for an artist in the EU, otherwise the artist's own two-letter country. */
function studio_vat_home_area(string $sellerCountry): string
{
    $country = strtoupper(trim($sellerCountry));
    return in_array($country, studio_eu_countries(), true) ? 'EU' : $country;
}

/** Where the work is delivered decides it, never the buyer's card or IP address. */
function studio_vat_delivered_in_home_area(string $sellerCountry, string $deliveryCountry): bool
{
    $area = studio_vat_home_area($sellerCountry);
    $delivery = strtoupper(trim($deliveryCountry));
    return $area === 'EU' ? in_array($delivery, studio_eu_countries(), true) : $delivery === $area;
}

/** The home area as buyers read it: "the EU", "the UK", "Norway". */
function studio_vat_home_area_name(string $sellerCountry): string
{
    $area = studio_vat_home_area($sellerCountry);
    if ($area === 'EU') return t('tax.area.eu', 'the EU');
    $named = ['GB'=>t('tax.area.gb', 'the UK'), 'US'=>t('tax.area.us', 'the US'), 'AE'=>t('tax.area.ae', 'the United Arab Emirates'), 'PH'=>t('tax.area.ph', 'the Philippines')];
    if (isset($named[$area])) return $named[$area];
    $names = function_exists('studio_country_names') ? studio_country_names() : [];
    return (string) ($names[$area] ?? $area);
}

/**
 * The tax already inside a price: amount × rate ÷ (1,000,000 + rate), with the
 * rate in millionths as stored, rounded half up to the nearest cent or øre.
 * 10,000.00 at 25% holds 2,000.00.
 */
function studio_vat_inside_minor(int $grossMinor, int $rateMillionths): int
{
    if ($grossMinor < 0 || $rateMillionths < 0 || $rateMillionths > 1000000) {
        throw new InvalidArgumentException('The tax calculation inputs are invalid.');
    }
    $divisor = 1000000 + $rateMillionths;
    return intdiv(($grossMinor * $rateMillionths) + intdiv($divisor, 2), $divisor);
}

/** True for a checkout or sale priced under this rule. */
function studio_vat_rule_is_included(string $ruleVersion): bool
{
    return str_starts_with($ruleVersion, 'studio-declared-vat-v2:');
}

/**
 * The line under a price on the public artwork page and gallery, for example
 * "Including moms · No moms on delivery outside the EU". Empty for US studios
 * and for an artist who is not registered (rate 0) or has not set a rate.
 */
function studio_vat_price_line(string $sellerCountry, ?int $rateMillionths): string
{
    $country = strtoupper(trim($sellerCountry));
    if ($country === '' || $country === 'US' || $rateMillionths === null || $rateMillionths <= 0) return '';
    return t('tax.price.included', 'Including {tax} · No {tax} on delivery outside {area}', ['tax' => studio_price_tax_word_in_sentence($country), 'area' => studio_vat_home_area_name($country)]);
}

/**
 * The checkout totals line once the delivery country is known. Inside the
 * home area: "Delivery in the EU · moms included". Outside: "Moms removed,
 * delivery outside the EU · −476.19". Empty when there is no tax to show.
 */
function studio_vat_checkout_line(string $sellerCountry, ?int $rateMillionths, string $deliveryCountry, string $removedMoney): string
{
    $country = strtoupper(trim($sellerCountry));
    if ($country === '' || $country === 'US' || $rateMillionths === null || $rateMillionths <= 0) return '';
    $values = ['tax' => studio_price_tax_word_in_sentence($country), 'Tax' => studio_price_tax_word($country), 'area' => studio_vat_home_area_name($country), 'amount' => $removedMoney];
    if (studio_vat_delivered_in_home_area($country, $deliveryCountry)) {
        return studio_vat_home_area($country) === 'EU'
            ? t('tax.checkout.inside_eu', 'Delivery in the EU · {tax} included', $values)
            : t('tax.checkout.inside', 'Delivery in {area} · {tax} included', $values);
    }
    return t('tax.checkout.removed', '{Tax} removed, delivery outside {area} · −{amount}', $values);
}
