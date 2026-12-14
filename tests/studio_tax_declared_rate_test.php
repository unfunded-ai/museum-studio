<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
require dirname(__DIR__) . '/public/app/tax/government_tax_sources.php';
require dirname(__DIR__) . '/public/app/studio_tax_profile.php';
require dirname(__DIR__) . '/public/app/studio_tax_settings.php';

function declared_rate_check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "Studio declared tax rate failed: {$message}\n");
    exit(1);
}

function declared_rate_rejects(string $entry, string $message): void
{
    try {
        studio_tax_parse_declared_rate($entry);
    } catch (InvalidArgumentException) {
        return;
    }
    declared_rate_check(false, $message);
}

declared_rate_check(studio_tax_parse_declared_rate('8.25') === 82500, 'a plain percentage was not converted to millionths');
declared_rate_check(studio_tax_parse_declared_rate(' 8.25 % ') === 82500, 'a percentage typed with a sign and spaces was not accepted');
declared_rate_check(studio_tax_parse_declared_rate('6') === 60000, 'a whole percentage was not converted');
declared_rate_check(studio_tax_parse_declared_rate('0') === 0, 'a zero rate is a legitimate entry');
declared_rate_check(studio_tax_parse_declared_rate('') === null, 'a blank entry must clear the rate rather than store zero');

declared_rate_rejects('75', 'a fat-fingered 75% was not refused');
declared_rate_rejects('12.5', 'a rate above every published United States rate was not refused');
declared_rate_rejects('-3', 'a negative rate was not refused');
declared_rate_rejects('eight', 'a non-numeric rate was not refused');
declared_rate_rejects('8,25', 'a comma decimal was not refused');

declared_rate_check(studio_tax_format_declared_rate(82500) === '8.25', 'a stored rate did not render back as the studio typed it');
declared_rate_check(studio_tax_format_declared_rate(60000) === '6', 'a whole percentage rendered with pointless decimals');
declared_rate_check(studio_tax_format_declared_rate(null) === '', 'an unset rate must render as an empty field');
declared_rate_check(studio_tax_parse_declared_rate(studio_tax_format_declared_rate(63500)) === 63500, 'a rate did not survive a save and reload');

declared_rate_check(studio_tax_state_has_official_data('OR') === true, 'Oregon is supported, so its studios must never be asked for a rate');
declared_rate_check(studio_tax_state_has_official_data('CT') === true, 'Connecticut is supported, so its studios must never be asked for a rate');
declared_rate_check(studio_tax_state_has_official_data('TX') === false, 'Texas has no official data yet, so its studios must be asked');
declared_rate_check(studio_tax_state_has_official_data('') === false, 'an empty state must not claim official coverage');

$reference = studio_tax_official_rate_reference('TX');
declared_rate_check(is_array($reference) && str_starts_with($reference['url'], 'https://'), 'an unsupported state must still link the studio to its own official rate page');
declared_rate_check(is_array($reference) && $reference['owner'] !== '', 'the official rate reference must name the agency that publishes it');

fwrite(STDOUT, "PASS: studio-declared sales tax rates parse, round-trip, refuse impossible entries, and are only requested where official data is missing.\n");
