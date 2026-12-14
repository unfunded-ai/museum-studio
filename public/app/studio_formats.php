<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

/*
 * How a studio writes dates, amounts and measurements, and the time zone it
 * lives in. The country an artist sells from sets all of them at once (owner
 * decision 15, 14 October 2026). Each one stays changeable afterwards.
 *
 * Dates: the United States writes "Oct 14, 2026", everyone else "14 Oct 2026".
 * The month is always spelled out so 10/14 and 14/10 can never be mixed up.
 */

/** The three ways a date can be written, as shown in Settings, Selling. */
function studio_date_styles(): array
{
    return ['12 Sep 2026', 'Sep 12, 2026', '2026-09-12'];
}

/** The three ways an amount can be written. */
function studio_number_styles(): array
{
    return ['4,500.00', '4.500,00', '4 500,00'];
}

/** The United States and its territories. */
function studio_format_us_countries(): array
{
    return ['US', 'PR', 'GU', 'VI', 'AS', 'MP', 'UM'];
}

function studio_country_date_style(string $countryCode): string
{
    return in_array(strtoupper(trim($countryCode)), studio_format_us_countries(), true) ? 'Sep 12, 2026' : '12 Sep 2026';
}

function studio_country_number_style(string $countryCode): string
{
    $country = strtoupper(trim($countryCode));
    $commaDecimal = ['DK','IS','DE','AT','NL','BE','LU','ES','IT','GR','RO','HR','SI','TR','BR','AR','CL','CO','ID','VN','RS','ME','BA','MK','AD','SM','VA','FO','GL','PY','UY','EC','VE'];
    $spaceDecimal = ['SE','NO','FI','FR','PT','PL','CZ','SK','HU','BG','EE','LV','LT','UA','ZA','MC'];
    if (in_array($country, $commaDecimal, true)) {
        return '4.500,00';
    }
    return in_array($country, $spaceDecimal, true) ? '4 500,00' : '4,500.00';
}

/** Inches only where inches are the everyday unit. Everyone else measures in centimeters. */
function studio_country_measurement(string $countryCode): string
{
    return in_array(strtoupper(trim($countryCode)), array_merge(studio_format_us_countries(), ['LR', 'MM']), true) ? 'in' : 'cm';
}

/**
 * A sensible time zone for a country. A zone that already belongs to the
 * country is kept (a Los Angeles artist stays in Los Angeles). Countries with
 * several zones start from the one most people live in.
 */
function studio_country_time_zone(string $countryCode, string $current = ''): string
{
    $country = strtoupper(trim($countryCode));
    $fallback = $current !== '' ? $current : 'UTC';
    if (preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
        return $fallback;
    }
    try {
        $zones = DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $country);
    } catch (Throwable) {
        return $fallback;
    }
    if ($current !== '' && in_array($current, $zones, true)) {
        return $current;
    }
    $main = [
        'US'=>'America/New_York','CA'=>'America/Toronto','MX'=>'America/Mexico_City','BR'=>'America/Sao_Paulo',
        'AR'=>'America/Argentina/Buenos_Aires','CL'=>'America/Santiago','EC'=>'America/Guayaquil','AU'=>'Australia/Sydney',
        'NZ'=>'Pacific/Auckland','RU'=>'Europe/Moscow','UA'=>'Europe/Kyiv','ID'=>'Asia/Jakarta','CN'=>'Asia/Shanghai',
        'MY'=>'Asia/Kuala_Lumpur','KZ'=>'Asia/Almaty','MN'=>'Asia/Ulaanbaatar','ES'=>'Europe/Madrid','PT'=>'Europe/Lisbon',
        'DE'=>'Europe/Berlin','CY'=>'Asia/Nicosia','CD'=>'Africa/Kinshasa','PG'=>'Pacific/Port_Moresby','PF'=>'Pacific/Tahiti',
        'KI'=>'Pacific/Tarawa','FM'=>'Pacific/Pohnpei','GL'=>'America/Nuuk',
    ];
    if (isset($main[$country]) && in_array($main[$country], $zones, true)) {
        return $main[$country];
    }
    if ($country === 'UA' && in_array('Europe/Kiev', $zones, true)) {
        return 'Europe/Kiev';
    }
    return $zones[0] ?? $fallback;
}

/** Everything a country sets, in one place. */
function studio_country_formats(string $countryCode, string $currentTimeZone = ''): array
{
    return [
        'dates' => studio_country_date_style($countryCode),
        'numbers' => studio_country_number_style($countryCode),
        'measurement' => studio_country_measurement($countryCode),
        'time_zone' => studio_country_time_zone($countryCode, $currentTimeZone),
    ];
}

/**
 * Which studio a date or amount belongs to when the caller does not say:
 * the studio whose public page is being shown, otherwise the signed-in artist.
 */
function studio_format_studio_id(?int $studioId = null): int
{
    if ($studioId !== null && $studioId > 0) {
        return $studioId;
    }
    $context = (int) ($GLOBALS['studio_format_studio_id'] ?? 0);
    if ($context > 0) {
        return $context;
    }
    if (function_exists('current_user')) {
        $user = current_user();
        return is_array($user) ? (int) ($user['studio_id'] ?? 0) : 0;
    }
    return 0;
}

/** Public pages call this once they know whose page it is. */
function studio_format_for_public_studio(int $studioId): void
{
    if ($studioId > 0) {
        $GLOBALS['studio_format_studio_id'] = $studioId;
    }
}

function studio_format_country(int $studioId): string
{
    if ($studioId < 1) {
        return '';
    }
    if (function_exists('current_user')) {
        $user = current_user();
        if (is_array($user) && (int) ($user['studio_id'] ?? 0) === $studioId && isset($user['country_code'])) {
            return strtoupper(trim((string) $user['country_code']));
        }
    }
    if (!function_exists('db')) {
        return '';
    }
    try {
        $query = db()->prepare('SELECT country_code FROM studios WHERE id=:id LIMIT 1');
        $query->execute(['id' => $studioId]);
        return strtoupper(trim((string) ($query->fetchColumn() ?: '')));
    } catch (Throwable) {
        return '';
    }
}

/** Remembered for the rest of the request; a save clears it with studio_formats_forget(). */
function studio_format_style(int $studioId, string $key): string
{
    static $cache = [];
    if ($key === '') {
        $cache = [];
        return '';
    }
    $cacheKey = $studioId.':'.$key;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }
    [$allowed, $settingKey, $byCountry, $neutral] = $key === 'dates'
        ? [studio_date_styles(), 'date_format', 'studio_country_date_style', '12 Sep 2026']
        : [studio_number_styles(), 'number_format', 'studio_country_number_style', '4,500.00'];
    $style = '';
    if ($studioId > 0 && function_exists('studio_setting')) {
        try {
            $saved = studio_setting($studioId, $settingKey, null);
            $style = is_string($saved) && in_array($saved, $allowed, true) ? $saved : '';
        } catch (Throwable) {
            $style = '';
        }
    }
    if ($style === '') {
        $country = studio_format_country($studioId);
        $style = $country !== '' ? $byCountry($country) : $neutral;
    }
    return $cache[$cacheKey] = $style;
}

function studio_formats_forget(): void
{
    studio_format_style(0, '');
}

function studio_date_style(?int $studioId = null): string
{
    return studio_format_style(studio_format_studio_id($studioId), 'dates');
}

function studio_number_style(?int $studioId = null): string
{
    return studio_format_style(studio_format_studio_id($studioId), 'numbers');
}

/**
 * Turns a written-out date pattern into the studio's style. Only patterns that
 * show a day and a month name change ("j M Y", "F j, Y", "j M", "M j, Y \a\t
 * g:i a" and so on). Machine dates such as Y-m-d are left exactly as asked.
 */
function studio_date_pattern(string $format, string $style): string
{
    if (preg_match('/^(?:j ([MF])(?: Y)?|([MF]) j(?:, Y)?)/', $format, $match) !== 1) {
        return $format;
    }
    $head = $match[0];
    $rest = substr($format, strlen($head));
    $month = $match[1] !== '' ? $match[1] : $match[2];
    $year = str_ends_with($head, 'Y');
    $date = match ($style) {
        '2026-09-12' => 'Y-m-d',
        'Sep 12, 2026' => $month.' j'.($year ? ', Y' : ''),
        default => 'j '.$month.($year ? ' Y' : ''),
    };
    return $date.$rest;
}

/** Writes an amount the way the studio writes numbers. The input is always 4,500.00 style. */
function studio_apply_number_style(string $formatted, string $style): string
{
    return match ($style) {
        '4.500,00' => strtr($formatted, [',' => '.', '.' => ',']),
        '4 500,00' => strtr($formatted, [',' => ' ', '.' => ',']),
        default => $formatted,
    };
}

/** An amount for a money box, written the studio's way: 2,670.00, 2.670,00 or 2 670,00. */
function studio_money_input_value(int $minor, ?string $style = null): string
{
    return studio_apply_number_style(number_format($minor / 100, 2), $style ?? studio_number_style());
}

/**
 * Reads a money box typed the studio's way back to 2670.00 for money_to_minor().
 * With a comma style the comma is the decimal mark and dots or spaces group
 * thousands. A lone dot before one or two final digits still counts as a
 * decimal mark (2670.5), so a price typed the US way is never multiplied.
 */
function studio_money_input_plain(string $raw, ?string $style = null): string
{
    $raw = trim(str_replace(["\u{00A0}", "\u{202F}"], ' ', $raw));
    $style ??= studio_number_style();
    if ($raw === '' || !in_array($style, ['4.500,00', '4 500,00'], true)) {
        return $raw;
    }
    if (str_contains($raw, ',')) {
        return str_replace(',', '.', str_replace(['.', ' '], '', $raw));
    }
    $joined = str_replace(' ', '', $raw);
    return preg_match('/^[^.]*\.\d{1,2}$/D', $joined) === 1 ? $joined : str_replace('.', '', $joined);
}

/** The currency's own short symbol, for chart labels only. A currency without one keeps its code. */
function studio_currency_short_symbol(string $currency): string
{
    $currency = strtoupper($currency);
    $symbols = [
        'USD' => '$', 'AUD' => '$', 'CAD' => '$', 'NZD' => '$', 'HKD' => '$', 'SGD' => '$', 'MXN' => '$',
        'EUR' => '€', 'GBP' => '£', 'JPY' => '¥', 'CNY' => '¥', 'INR' => '₹', 'KRW' => '₩', 'ILS' => '₪',
        'TRY' => '₺', 'PHP' => '₱', 'THB' => '฿', 'VND' => '₫', 'UAH' => '₴', 'NGN' => '₦', 'RUB' => '₽',
        'DKK' => 'kr', 'SEK' => 'kr', 'NOK' => 'kr', 'ISK' => 'kr', 'PLN' => 'zł', 'CZK' => 'Kč', 'HUF' => 'Ft',
        'RON' => 'lei', 'BRL' => 'R$', 'ZAR' => 'R', 'IDR' => 'Rp', 'MYR' => 'RM',
    ];
    return $symbols[$currency] ?? ($currency !== '' ? $currency : '$');
}

/**
 * One short amount for chart labels, the same on Today and Statistics: $7.7k,
 * kr 7,7k, € 950. Short enough to stay on one line above a bar on a phone.
 * public/assets/studio-dashboard.js writes the same thing for the Today chart.
 */
function studio_chart_money(int $minor, string $currency, ?string $style = null): string
{
    $major = $minor / 100;
    $symbol = studio_currency_short_symbol($currency);
    $prefix = preg_match('/\p{L}$/u', $symbol) === 1 ? $symbol . ' ' : $symbol;
    $abs = abs($major);
    $number = match (true) {
        $abs >= 1000000 => number_format($major / 1000000, $abs >= 10000000 ? 0 : 1) . 'm',
        $abs >= 1000 => number_format($major / 1000, $abs >= 10000 ? 0 : 1) . 'k',
        default => number_format($major, 0),
    };
    // A round thousand reads 1k, not 1.0k.
    $number = preg_replace('/\.0(?=[km]$)/', '', $number);
    return $prefix . studio_apply_number_style($number, $style ?? studio_number_style());
}

/** The unit a new work starts in: the saved Measurements choice, otherwise the country's. A studio saved as "both" before that choice was removed keeps inches. */
function studio_measurement_unit(int $studioId, string $countryCode = ''): string
{
    $saved = function_exists('studio_setting') && $studioId > 0 ? (string) studio_setting($studioId, 'measurement_unit', '') : '';
    if ($saved === 'both') {
        return 'in';
    }
    if (in_array($saved, ['in', 'cm'], true)) {
        return $saved;
    }
    return studio_country_measurement($countryCode !== '' ? $countryCode : studio_format_country($studioId));
}

/**
 * The paper a studio prints on. The United States, Canada, Mexico and a few
 * American countries use US Letter; everyone else uses A4. The country picks it
 * (owner decision, 14 October 2026) and Settings, Selling shows it as Paper so
 * the artist can change it (owner request, 14 October 2026, 13:13 PT).
 */
function studio_paper_sizes(): array
{
    return ['letter', 'A4'];
}

function studio_country_paper(string $countryCode): string
{
    $letter = array_merge(studio_format_us_countries(), ['CA', 'MX', 'PH', 'CL', 'CO', 'VE', 'CR', 'GT', 'SV', 'NI', 'PA', 'DO', 'BZ']);
    return in_array(strtoupper(trim($countryCode)), $letter, true) ? 'letter' : 'A4';
}

/** A saved Paper choice wins; otherwise the country's paper. */
function studio_paper(int $studioId, string $countryCode = ''): string
{
    $saved = function_exists('studio_setting') && $studioId > 0 ? (string) studio_setting($studioId, 'paper_size', '') : '';
    if (in_array($saved, studio_paper_sizes(), true)) {
        return $saved;
    }
    $country = $countryCode !== '' ? $countryCode : studio_format_country($studioId);
    return $country === '' ? 'letter' : studio_country_paper($country);
}
