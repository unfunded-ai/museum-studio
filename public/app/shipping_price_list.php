<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

require_once __DIR__.'/ui_text.php';
require_once __DIR__.'/tax/price_tax_area.php';

/*
 * The shipping price list (product decision, 16 October 2026).
 * Filled in once under Settings, Selling: rows by the work's longest side,
 * columns by where the buyer lives, following the artist's country. Each cell
 * is an amount, Free (it is in my price) or Ask me; an empty cell is Ask me.
 * A work's own shipping amount always wins. Sculptures use Ask me unless the
 * work has its own amount. This module never contacts a carrier.
 *
 * Stored as one studio setting, shipping_price_list: no new table or column.
 * A studio that never saved a list reads it from its older answer, so nothing
 * an artist typed is lost: "Free shipping, it's in my price" is Free in every
 * cell, anything else is Ask me and the per-work amounts keep working.
 */

/** The cell a buyer cannot pay for online: checkout stops and offers the inquiry form. */
final class ShippingAskMeException extends InvalidArgumentException
{
}

/** Small, Medium, Large and Bigger, by the longest side. */
function shipping_list_sizes(): array
{
    return ['small', 'medium', 'large', 'bigger'];
}

/** The longest side each row takes, in inches and centimeters. Bigger has no limit. */
function shipping_list_size_limits(): array
{
    return ['small' => ['in' => 20, 'cm' => 50], 'medium' => ['in' => 40, 'cm' => 100], 'large' => ['in' => 48, 'cm' => 120]];
}

/** The row name in the artist's own unit, for example "Small · up to 20 in". */
function shipping_list_size_label(string $size, string $unit): string
{
    $unit = $unit === 'in' ? 'in' : 'cm';
    $limit = shipping_list_size_limits()[$size][$unit] ?? null;
    return match ($size) {
        'small' => t('shipping.list.size.small', 'Small · up to {size}', ['size' => $limit.' '.$unit]),
        'medium' => t('shipping.list.size.medium', 'Medium · up to {size}', ['size' => $limit.' '.$unit]),
        'large' => t('shipping.list.size.large', 'Large · up to {size}', ['size' => $limit.' '.$unit]),
        default => t('shipping.list.size.bigger', 'Bigger'),
    };
}

/** Europe outside the EU, for an artist in the UK, Norway or Switzerland. */
function shipping_list_europe_countries(): array
{
    return array_merge(studio_eu_countries(), ['GB', 'NO', 'CH', 'IS', 'LI', 'AD', 'MC', 'SM', 'VA', 'AL', 'BA', 'ME', 'MK', 'RS', 'XK', 'MD', 'UA', 'GI', 'FO', 'IM', 'JE', 'GG']);
}

function shipping_list_country_name(string $countryCode): string
{
    $names = function_exists('studio_country_names') ? studio_country_names() : [];
    return (string) ($names[$countryCode] ?? $countryCode);
}

/**
 * The areas, following the artist's country. The one small shared list the
 * Settings card, the public line and checkout all read.
 *
 * @return array<string,array{label:string,countries:list<string>}> home, near (not always) and world
 */
function shipping_list_areas(string $sellerCountry): array
{
    $country = strtoupper(trim($sellerCountry));
    $world = ['label' => t('shipping.area.world', 'Rest of the world'), 'countries' => []];
    $home = ['label' => $country === '' ? t('shipping.area.home', 'Your country') : shipping_list_country_name($country), 'countries' => $country === '' ? [] : [$country]];
    $others = static fn (array $list): array => array_values(array_diff($list, [$country]));
    if ($country === 'US') {
        $near = ['label' => t('shipping.area.us_near', 'Canada and Mexico'), 'countries' => ['CA', 'MX']];
    } elseif (in_array($country, studio_eu_countries(), true)) {
        $near = ['label' => t('shipping.area.eu_rest', 'Rest of the EU'), 'countries' => $others(studio_eu_countries())];
    } elseif (in_array($country, ['GB', 'NO', 'CH'], true)) {
        $near = ['label' => t('shipping.area.europe_rest', 'Rest of Europe'), 'countries' => $others(shipping_list_europe_countries())];
    } elseif ($country === 'CA') {
        $near = ['label' => shipping_list_country_name('US'), 'countries' => ['US']];
    } elseif ($country === 'AU') {
        $near = ['label' => shipping_list_country_name('NZ'), 'countries' => ['NZ']];
    } else {
        return ['home' => $home, 'world' => $world];
    }
    return ['home' => $home, 'near' => $near, 'world' => $world];
}

/** Where the delivery address falls. Never the buyer's card or IP address. */
function shipping_list_area_for(string $sellerCountry, string $deliveryCountry): string
{
    $delivery = strtoupper(trim($deliveryCountry));
    foreach (shipping_list_areas($sellerCountry) as $code => $area) {
        if (in_array($delivery, $area['countries'], true)) return $code;
    }
    return 'world';
}

/** One cell as stored: 'free', an amount in minor units, or null for Ask me. */
function shipping_list_cell(mixed $value): string|int|null
{
    if ($value === 'free') return 'free';
    if (is_int($value) && $value > 0) return $value;
    if (is_int($value) && $value === 0) return 'free';
    return null;
}

/** "Free shipping, it's in my price" chosen before the list existed. */
function shipping_list_legacy_free(int $studioId): bool
{
    // The same reading artwork_shipping_pricing() has always used.
    $included = (bool) studio_setting($studioId, 'shipping_included', false);
    return (string) studio_setting($studioId, 'shipping_mode', $included ? 'Included in the price' : 'Ask me for a quote') === 'Included in the price';
}

/** @return array<string,array<string,string|int|null>> size => area => cell */
function shipping_list_load(int $studioId): array
{
    $saved = studio_setting($studioId, 'shipping_price_list', null);
    $free = !is_array($saved) && shipping_list_legacy_free($studioId);
    $list = [];
    foreach (shipping_list_sizes() as $size) {
        foreach (['home', 'near', 'world'] as $area) {
            $list[$size][$area] = is_array($saved) ? shipping_list_cell($saved[$size][$area] ?? null) : ($free ? 'free' : null);
        }
    }
    return $list;
}

/** Read one typed box: empty is Ask me, Free or 0 is Free, anything else an amount. */
function shipping_list_parse_input(mixed $raw): string|int|null
{
    if (!is_string($raw) || trim($raw) === '') return null;
    $typed = mb_strtolower(trim($raw));
    if (in_array($typed, ['free', mb_strtolower(t('shipping.list.free', 'Free'))], true)) return 'free';
    if (mb_strtolower(t('shipping.list.ask', 'Ask me')) === $typed) return null;
    // 250,00 written the Danish way is 250 kroner, never 25,000.
    if (preg_match('/^\s*\d{1,9},\d{1,2}\s*$/D', $raw) === 1) $raw = str_replace(',', '.', $raw);
    try {
        $minor = shipping_pricing_amount($raw);
    } catch (Throwable) {
        throw new InvalidArgumentException(t('shipping.list.invalid', 'In the shipping price list, type an amount or Free, or leave the box empty for Ask me.'));
    }
    return shipping_list_cell($minor);
}

/** @return array<string,array<string,string|int|null>> */
function shipping_list_from_post(mixed $post): array
{
    $post = is_array($post) ? $post : [];
    $list = [];
    foreach (shipping_list_sizes() as $size) {
        foreach (['home', 'near', 'world'] as $area) {
            $list[$size][$area] = shipping_list_parse_input($post[$size][$area] ?? '');
        }
    }
    return $list;
}

/** Free in every box of the artist's areas. */
function shipping_list_all_free(array $list, string $sellerCountry): bool
{
    foreach (shipping_list_sizes() as $size) {
        foreach (array_keys(shipping_list_areas($sellerCountry)) as $area) {
            if (($list[$size][$area] ?? null) !== 'free') return false;
        }
    }
    return true;
}

/** The row for a work: its longest side in its own unit. A work without a size uses Bigger. */
function shipping_list_size_for(array $artwork): string
{
    $longest = max(0.0, (float) ($artwork['height'] ?? 0), (float) ($artwork['width'] ?? 0), (float) ($artwork['depth'] ?? 0));
    if ($longest <= 0) return 'bigger';
    $unit = strtolower(trim((string) ($artwork['dimension_unit'] ?? 'in')));
    $factor = ['mm' => 0.1, 'cm' => 1.0, 'm' => 100.0, 'in' => 2.54, 'ft' => 30.48][$unit] ?? null;
    if ($factor === null) return 'bigger';
    foreach (shipping_list_size_limits() as $size => $limits) {
        $fits = $unit === 'in' ? $longest <= $limits['in'] : $longest * $factor <= $limits['cm'];
        if ($fits) return $size;
    }
    return 'bigger';
}

/** Sculptures and other 3D works ship by arrangement unless the work has its own amount. */
function shipping_list_is_3d(array $artwork): bool
{
    return preg_match('/sculpt|install|ceramic|object|3d/i', (string) ($artwork['category'] ?? '')) === 1;
}

/** The artist's country, which the areas follow. */
function shipping_list_seller_country(array $artwork): string
{
    $saved = strtoupper(trim((string) ($artwork['shipping_seller_country'] ?? '')));
    if ($saved !== '') return $saved;
    static $countries = [];
    $studioId = (int) ($artwork['studio_id'] ?? 0);
    if ($studioId < 1 || !function_exists('db')) return '';
    if (!array_key_exists($studioId, $countries)) {
        try {
            $query = db()->prepare('SELECT country_code FROM studios WHERE id=:id LIMIT 1');
            $query->execute(['id' => $studioId]);
            $countries[$studioId] = strtoupper(trim((string) $query->fetchColumn()));
        } catch (Throwable) {
            $countries[$studioId] = '';
        }
    }
    return $countries[$studioId];
}

/**
 * What one work costs to ship to each of the artist's areas: 'free', an
 * amount, or null for Ask me. A work's own choice is the same everywhere.
 *
 * @return array<string,string|int|null>
 */
function artwork_shipping_by_area(array $artwork, ?array $list = null, ?string $sellerCountry = null): array
{
    $seller = $sellerCountry ?? shipping_list_seller_country($artwork);
    $own = (string) ($artwork['shipping_price_mode'] ?? 'studio');
    $cells = [];
    foreach (array_keys(shipping_list_areas($seller)) as $area) {
        if ($own === 'included') {
            $cells[$area] = 'free';
        } elseif ($own === 'separate') {
            $charge = $artwork['shipping_charge_minor'] ?? null;
            $cells[$area] = $charge !== null && (int) $charge >= 0 ? ((int) $charge === 0 ? 'free' : (int) $charge) : null;
        } elseif ($own !== 'studio' || shipping_list_is_3d($artwork)) {
            $cells[$area] = null;
        } else {
            $list ??= shipping_list_load((int) ($artwork['studio_id'] ?? 0));
            $cells[$area] = $list[shipping_list_size_for($artwork)][$area] ?? null;
        }
    }
    return $cells;
}

/**
 * Checkout terms once the delivery country is known.
 *
 * @return array{mode:string,charge_minor:?int,area:string} mode is included, separate or ask
 */
function artwork_shipping_for_destination(array $artwork, string $deliveryCountry, ?array $list = null, ?string $sellerCountry = null): array
{
    $seller = $sellerCountry ?? shipping_list_seller_country($artwork);
    $area = shipping_list_area_for($seller, $deliveryCountry);
    $cell = artwork_shipping_by_area($artwork, $list, $seller)[$area] ?? null;
    return match (true) {
        $cell === 'free' => ['mode' => 'included', 'charge_minor' => 0, 'area' => $area],
        is_int($cell) => ['mode' => 'separate', 'charge_minor' => $cell, 'area' => $area],
        default => ['mode' => 'ask', 'charge_minor' => null, 'area' => $area],
    };
}

/** "Free shipping in the United States": the home country as a buyer reads it. */
function shipping_list_home_in_sentence(string $sellerCountry): string
{
    $country = strtoupper(trim($sellerCountry));
    $named = ['US' => t('shipping.home.us', 'the United States'), 'GB' => t('shipping.home.gb', 'the United Kingdom'), 'NL' => t('shipping.home.nl', 'the Netherlands'), 'CZ' => t('shipping.home.cz', 'the Czech Republic'), 'AE' => t('shipping.home.ae', 'the United Arab Emirates'), 'PH' => t('shipping.home.ph', 'the Philippines')];
    return $named[$country] ?? shipping_list_country_name($country);
}

/**
 * The one line under a price on the artwork page and gallery. The page cannot
 * know where the visitor is, so it never shows an amount from the list.
 * "At checkout" only when checkout is on for this work (and, for the plain
 * line, a box has an amount); otherwise shipping is quoted separately (#807).
 */
function shipping_public_line(array $artwork, ?array $list = null, ?string $sellerCountry = null, bool $checkout = true): string
{
    $seller = $sellerCountry ?? shipping_list_seller_country($artwork);
    $cells = artwork_shipping_by_area($artwork, $list, $seller);
    if ($cells !== [] && count(array_filter($cells, static fn ($cell): bool => $cell === 'free')) === count($cells)) {
        return t('shipping.public.free', 'Free shipping');
    }
    $priced = $checkout && array_filter($cells, 'is_int') !== [];
    if (($cells['home'] ?? null) === 'free' && $seller !== '') {
        return $checkout
            ? t('shipping.public.free_home', 'Free shipping in {area} · other countries added at checkout', ['area' => shipping_list_home_in_sentence($seller)])
            : t('shipping.public.free_home_quoted', 'Free shipping in {area} · other countries quoted separately', ['area' => shipping_list_home_in_sentence($seller)]);
    }
    return $priced ? t('shipping.public.checkout', 'Shipping added at checkout') : t('shipping.public.quoted', 'Shipping quoted separately');
}

/** The checkout line for one area: "Shipping · Free", "Shipping · $45.00", or empty for Ask me. */
function shipping_checkout_line(string|int|null $cell, string $currency): string
{
    if ($cell === 'free') return t('checkout.shipping.free', 'Shipping · Free');
    if (is_int($cell)) return t('checkout.shipping.amount', 'Shipping · {amount}', ['amount' => function_exists('format_money') ? format_money($cell, $currency) : number_format($cell / 100, 2)]);
    return '';
}

/** The one calm line when the delivery country is an Ask me cell. Shown above the work's inquiry form. */
function shipping_ask_me_line(string $artist, string $deliveryCountry): string
{
    $country = strtoupper(trim($deliveryCountry));
    return t('checkout.shipping.ask', '{artist} ships to {country} on request. Ask about this work below.', ['artist' => shipping_ask_me_artist($artist), 'country' => $country !== '' && $country !== 'ZZ' ? shipping_list_home_in_sentence($country) : t('checkout.shipping.this_country', 'this country')]);
}

/** The same, next to the Country box on the checkout page. */
function shipping_ask_me_here_line(string $artist): string
{
    return t('checkout.shipping.ask_here', '{artist} ships there on request.', ['artist' => shipping_ask_me_artist($artist)]);
}

function shipping_ask_me_artist(string $artist): string
{
    return trim($artist) !== '' ? trim($artist) : t('checkout.shipping.the_artist', 'The artist');
}
