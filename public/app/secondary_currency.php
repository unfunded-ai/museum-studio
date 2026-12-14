<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/private_data.php';

/** Snapshot of the same Intl currency catalog used by signup; keep saved legacy codes selectable. */
function studio_currency_choices(string $current = ''): array
{
    static $catalog;
    $catalog ??= json_decode((string)file_get_contents(__DIR__.'/currency_catalog.json'), true, 8, JSON_THROW_ON_ERROR);
    $choices = $catalog;
    if (preg_match('/^[A-Z]{3}$/D', $current) && !isset($choices[$current])) $choices[$current] = $current;
    ksort($choices);
    return $choices;
}

function studio_reference_currency_choices(): array
{
    static $choices;
    return $choices ??= array_intersect_key(studio_currency_choices(), array_flip(explode(' ', 'EUR USD JPY CZK DKK GBP HUF PLN RON SEK CHF ISK NOK TRY AUD BRL CAD CNY HKD IDR ILS INR KRW MXN MYR NZD PHP SGD THB ZAR')));
}

function studio_secondary_currency_settings(array $post, string $primary): array
{
    $enabled = isset($post['secondary_currency_enabled']);
    $currency = strtoupper(trim((string)($post['secondary_currency_code'] ?? 'USD')));
    // None: no second currency is chosen, so there is nothing to show.
    if ($currency === '') {
        if ($enabled) throw new InvalidArgumentException('Choose a second currency, or turn off Show the second currency next to my prices.');
        return ['secondary_currency_enabled'=>false, 'secondary_currency_code'=>''];
    }
    if ($enabled && !isset(studio_reference_currency_choices()[$primary])) throw new InvalidArgumentException('ECB does not provide a reference rate for '.$primary.'. Turn off Show the second currency next to my prices to keep pricing in '.$primary.'.');
    if ($enabled && (!isset(studio_reference_currency_choices()[$currency]) || $currency === $primary)) {
        throw new InvalidArgumentException('Choose a different currency for the second amount, or turn it off.');
    }
    return ['secondary_currency_enabled'=>$enabled, 'secondary_currency_code'=>isset(studio_currency_choices()[$currency]) ? $currency : 'USD'];
}

function studio_reference_rates_file(): string
{
    if (function_exists('config')) {
        $configured = (string)config('reference_rates.cache_file', '');
        return $configured !== '' ? $configured : private_data_path('ecb-reference-rates.json');
    }
    // The CLI worker uses the same private configuration without starting the web application.
    $configFile = __DIR__.'/config.local.php';
    $settings = is_file($configFile) ? require $configFile : [];
    $configured = (string)($settings['reference_rates']['cache_file'] ?? '');
    return $configured !== '' ? $configured : private_data_path('ecb-reference-rates.json');
}

/** Last successfully acquired ECB rates remain usable during an outage; reject malformed or future evidence. */
function studio_reference_rates_valid(array $snapshot, int $now): bool
{
    if (($snapshot['source'] ?? '') !== 'ECB' || !is_string($snapshot['date'] ?? null)) return false;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $snapshot['date'], new DateTimeZone('UTC'));
    if (!$date || $date->format('Y-m-d') !== $snapshot['date']) return false;
    $age = $now - $date->getTimestamp();
    if ($age < 0 || !is_array($snapshot['rates'] ?? null) || ($snapshot['rates']['EUR'] ?? null) != 1) return false;
    foreach ($snapshot['rates'] as $code=>$rate) {
        if (!isset(studio_reference_currency_choices()[$code]) || !is_numeric($rate) || !is_finite((float)$rate) || (float)$rate <= 0) return false;
        $rateDate = $snapshot['rate_dates'][$code] ?? $snapshot['date'];
        $parsed = is_string($rateDate) ? DateTimeImmutable::createFromFormat('!Y-m-d', $rateDate, new DateTimeZone('UTC')) : false;
        if (!$parsed || $parsed->format('Y-m-d') !== $rateDate || $parsed->getTimestamp() > $now) return false;
    }
    if (isset($snapshot['pairs'])) {
        if (!is_array($snapshot['pairs']) || count($snapshot['pairs']) > (count(studio_reference_currency_choices()) * (count(studio_reference_currency_choices()) - 1) / 2)) return false;
        foreach ($snapshot['pairs'] as $key=>$pair) {
            $codes = explode('/', (string)$key);
            if (count($codes) !== 2 || $codes[0] >= $codes[1] || !isset(studio_reference_currency_choices()[$codes[0]], studio_reference_currency_choices()[$codes[1]]) || !is_array($pair)) return false;
            $rate = $pair['rate'] ?? null;
            $pairDate = $pair['date'] ?? null;
            $parsed = is_string($pairDate) ? DateTimeImmutable::createFromFormat('!Y-m-d', $pairDate, new DateTimeZone('UTC')) : false;
            if (!is_numeric($rate) || !is_finite((float)$rate) || (float)$rate <= 0 || !$parsed || $parsed->format('Y-m-d') !== $pairDate || $parsed->getTimestamp() > $now) return false;
        }
    }
    return true;
}

/** A cross-rate always comes from two observations on one reference day. */
function studio_reference_rate_pair(array $snapshot, string $from, string $to): ?array
{
    if ($from === $to) return null;
    $codes = [$from, $to]; sort($codes, SORT_STRING);
    $key = implode('/', $codes);
    if (isset($snapshot['pairs'])) {
        $pair = $snapshot['pairs'][$key] ?? null;
        if (!is_array($pair)) return null;
        return ['rate'=>$from === $codes[0] ? (float)$pair['rate'] : 1 / (float)$pair['rate'], 'date'=>$pair['date']];
    }
    if (!isset($snapshot['rates'][$from], $snapshot['rates'][$to])) return null;
    $fromDate = $snapshot['rate_dates'][$from] ?? $snapshot['date'];
    $toDate = $snapshot['rate_dates'][$to] ?? $snapshot['date'];
    if ($from !== 'EUR' && $to !== 'EUR' && $fromDate !== $toDate) return null;
    return ['rate'=>(float)$snapshot['rates'][$to] / (float)$snapshot['rates'][$from], 'date'=>$from === 'EUR' ? $toDate : $fromDate];
}

/** Upgrade a legacy single-day cache, or keep its already recorded coherent pairs. */
function studio_reference_snapshot_pairs(array $snapshot): array
{
    if (isset($snapshot['pairs'])) return $snapshot['pairs'];
    $codes = array_keys($snapshot['rates']); sort($codes, SORT_STRING); $pairs = [];
    foreach ($codes as $i=>$from) foreach (array_slice($codes, $i + 1) as $to) {
        $pair = studio_reference_rate_pair($snapshot, $from, $to);
        if ($pair !== null) $pairs[$from.'/'.$to] = $pair;
    }
    return $pairs;
}

/** Public requests only read the shared cache. The CLI worker is the sole network caller. */
function studio_reference_rates(): array
{
    static $snapshot;
    if ($snapshot !== null) return $snapshot;
    $file = studio_reference_rates_file();
    if (!is_file($file) || is_link($file) || filesize($file) > 131072) return $snapshot = [];
    $decoded = json_decode((string)@file_get_contents($file), true);
    return $snapshot = is_array($decoded) ? $decoded : [];
}

function studio_reference_rates_parse(string $xml, int $now): array
{
    if (strlen($xml) > 32768 || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) throw new RuntimeException('Invalid ECB reference response.');
    $previous = libxml_use_internal_errors(true);
    try {
        $document = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET);
        if (!$document) throw new RuntimeException('Invalid ECB reference response.');
        $root = dom_import_simplexml($document);
        $cubeNamespace = 'http://www.ecb.int/vocabulary/2002-08-01/eurofxref';
        if (!$root || $root->localName !== 'Envelope' || $root->namespaceURI !== 'http://www.gesmes.org/xml/2002-08-01') throw new RuntimeException('Unexpected ECB document envelope.');
        $xpath = new DOMXPath($root->ownerDocument);
        $xpath->registerNamespace('gesmes', 'http://www.gesmes.org/xml/2002-08-01');
        $xpath->registerNamespace('ecb', $cubeNamespace);
        foreach ($xpath->query('*', $root) as $child) {
            $allowed = ($child->namespaceURI === $cubeNamespace && $child->localName === 'Cube')
                || ($child->namespaceURI === 'http://www.gesmes.org/xml/2002-08-01' && in_array($child->localName, ['subject','Sender'], true));
            if (!$allowed) throw new RuntimeException('Unexpected ECB envelope child.');
        }
        $containers = $xpath->query('/gesmes:Envelope/ecb:Cube');
        $days = $xpath->query('/gesmes:Envelope/ecb:Cube/ecb:Cube[@time]');
        if ($containers->length !== 1 || $days->length !== 1 || $xpath->query('*', $containers->item(0))->length !== 1 || $containers->item(0)->attributes->length !== 0) throw new RuntimeException('Unexpected ECB reference date structure.');
        $day = $days->item(0); $date = $day->getAttribute('time');
        if ($day->attributes->length !== 1 || trim($day->textContent) !== '') throw new RuntimeException('Unexpected ECB reference date attributes.');
        $snapshot = ['source'=>'ECB', 'date'=>$date, 'fetched_at'=>gmdate('c', $now), 'rates'=>['EUR'=>1.0], 'rate_dates'=>['EUR'=>$date]];
        foreach ($xpath->query('*', $day) as $cube) {
            if ($cube->localName !== 'Cube' || $cube->namespaceURI !== $cubeNamespace || $cube->attributes->length !== 2 || !$cube->hasAttribute('currency') || !$cube->hasAttribute('rate') || $xpath->query('*', $cube)->length !== 0 || trim($cube->textContent) !== '') throw new RuntimeException('Unexpected ECB currency row.');
            $code = $cube->getAttribute('currency');
            if (!isset(studio_reference_currency_choices()[$code]) || isset($snapshot['rates'][$code])) throw new RuntimeException('Unknown or duplicate ECB currency.');
            $snapshot['rates'][$code] = $cube->getAttribute('rate');
            $snapshot['rate_dates'][$code] = $date;
        }
        if (count($snapshot['rates']) < 2 || !studio_reference_rates_valid($snapshot, $now)) throw new RuntimeException('ECB rates are invalid.');
        return $snapshot;
    } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
}

/** Storage uses hundredths for all artwork currencies; round the reference to the target's actual minor unit. */
function studio_secondary_currency_estimate(int $storedMinor, string $from, string $to, array $snapshot, int $now, string $numberFormat = '4,500.00', bool $wholeUnits = false): ?string
{
    if ($storedMinor <= 0 || $from === $to || !studio_reference_rates_valid($snapshot, $now)) return null;
    $pair = studio_reference_rate_pair($snapshot, $from, $to);
    if ($pair === null) return null;
    $amount = ($storedMinor / 100) * $pair['rate'];
    if (!is_finite($amount)) return null;
    $digits = in_array($to, ['JPY','KRW','ISK'], true) ? 0 : 2; // ECB-covered zero-decimal currencies.
    // Public pages round to whole units (owner decision 13 Oct 2026): it reads as an estimate without a sign.
    if ($wholeUnits && $amount >= 1) $digits = 0;
    [$decimal, $group] = match ($numberFormat) {'4.500,00','1.234,56'=>[',','.'], '4 500,00'=>[',',' '], default=>['.',',']};
    return $to.' '.number_format($amount, $digits, $decimal, $group);
}

/** Call only alongside a visible public asking price. Hidden/nonpublic/sold values never reach the estimate. */
function public_secondary_currency_markup(array $artwork, int $studioId, bool $mainVisible = true): string
{
    if (!$mainVisible || ($artwork['record_status'] ?? '') !== 'published' || empty($artwork['public_site_visible']) || ($artwork['catalogue_status'] ?? '') !== 'active'
        || in_array($artwork['availability_status'] ?? '', ['sold','returned'], true) || !empty($artwork['price_on_request'])) return '';
    if (!(bool)studio_setting($studioId, 'secondary_currency_enabled', false)) return '';
    $target = (string)studio_setting($studioId, 'secondary_currency_code', '');
    $from = (string)($artwork['currency_code'] ?? '');
    $rates = studio_reference_rates();
    $amount = studio_secondary_currency_estimate((int)($artwork['price_minor'] ?? 0), $from, $target, $rates, time(), (string)studio_setting($studioId, 'number_format', '4,500.00'), true);
    if ($amount === null) return '';
    $dateLabel = studio_reference_rate_pair($rates, $from, $target)['date'];
    $explanation = 'Approximate reference, last received ECB rates: '.$dateLabel.'. Selling price is in '.$from.'. Your bank’s rate may differ.';
    return '<small class="public-secondary-currency" title="'.h($explanation).'" aria-label="'.h('Approximately '.$amount.'. '.$explanation).'">('.h($amount).')</small>';
}
