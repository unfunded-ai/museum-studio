<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/secondary_currency.php';

/** Update only coherent same-day pairs; retain each previous pair when either currency is omitted. */
function studio_reference_rates_merge(array $previous, array $incoming, int $now): array
{
    if (!studio_reference_rates_valid($incoming, $now)) throw new RuntimeException('Invalid incoming ECB rates.');
    $incoming['pairs'] = studio_reference_snapshot_pairs($incoming);
    if (!studio_reference_rates_valid($previous, $now)) return $incoming;
    $merged = $incoming;
    foreach (studio_reference_snapshot_pairs($previous) as $key=>$pair) {
        if (!isset($merged['pairs'][$key]) || $pair['date'] > $merged['pairs'][$key]['date']) $merged['pairs'][$key] = $pair;
    }
    foreach ($previous['rates'] as $currency=>$rate) {
        $oldDate = $previous['rate_dates'][$currency] ?? $previous['date'];
        $newDate = $incoming['rate_dates'][$currency] ?? $incoming['date'];
        if (!isset($incoming['rates'][$currency]) || $oldDate > $newDate) {
            $merged['rates'][$currency] = $rate;
            $merged['rate_dates'][$currency] = $oldDate;
        }
    }
    $merged['date'] = max($previous['date'], $incoming['date']);
    return $merged;
}

/** Only the scheduler invokes this worker. Failed acquisition or parsing never replaces a usable cache. */
function studio_reference_rates_refresh(string $file, callable $fetch, int $now): array
{
    $directory = dirname($file);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) throw new RuntimeException('Reference cache directory unavailable.');
    if (is_link($directory) || is_link($file)) throw new RuntimeException('Reference cache path is invalid.');
    $lock = fopen($file.'.lock', 'c');
    if (!$lock) throw new RuntimeException('Reference cache lock unavailable.');
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) return ['status'=>'busy'];
        chmod($file.'.lock', 0600);
        $previous = is_file($file) ? json_decode((string)file_get_contents($file), true) : [];
        $incoming = studio_reference_rates_parse($fetch(), $now);
        $snapshot = studio_reference_rates_merge(is_array($previous) ? $previous : [], $incoming, $now);
        if (!studio_reference_rates_valid($snapshot, $now)) throw new RuntimeException('Invalid coherent ECB rate pairs; previous cache retained.');
        $temporary = tempnam($directory, 'ecb-');
        if ($temporary === false) throw new RuntimeException('Reference cache is not writable.');
        try {
            chmod($temporary, 0600);
            if (file_put_contents($temporary, json_encode($snapshot, JSON_THROW_ON_ERROR), LOCK_EX) === false || !rename($temporary, $file)) throw new RuntimeException('Reference cache could not be saved.');
        } finally { if (is_file($temporary)) unlink($temporary); }
        return $snapshot;
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}
