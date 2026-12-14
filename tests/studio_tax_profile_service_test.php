<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
$service = dirname(__DIR__) . '/public/app/studio_tax_profile.php';
if (!is_file($service)) {
    fwrite(STDERR, "Studio tax profile service test failed: the private tax-profile service is missing\n");
    exit(1);
}
require $service;

function studio_tax_service_check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "Studio tax profile service test failed: {$message}\n");
    exit(1);
}

$states = studio_tax_us_states();
studio_tax_service_check(count($states) === 51, 'the controlled state list must contain all 50 states plus DC');
foreach (['AL', 'AK', 'CA', 'DC', 'NY', 'TX', 'WA', 'WY'] as $code) {
    studio_tax_service_check(isset($states[$code]) && trim((string) $states[$code]) !== '', "state {$code} is missing");
}

$raw = [
    'legal_name' => "  Private   Studio LLC  ",
    'address_line1' => "  123   Main Street  ",
    'address_line2' => '   ',
    'city' => "  Los   Angeles ",
    'state_code' => ' ca ',
    'postal_code' => ' 90012-1234 ',
    'country_code' => ' us ',
];
$normalized = studio_tax_normalize_address_input($raw);
studio_tax_service_check($normalized === [
    'legal_name' => 'Private Studio LLC',
    'address_line1' => '123 Main Street',
    'address_line2' => null,
    'city' => 'Los Angeles',
    'state_code' => 'CA',
    'postal_code' => '90012-1234',
    'country_code' => 'US',
], 'normalization must trim fields, collapse whitespace, uppercase jurisdiction codes, and preserve an empty second line as null');
studio_tax_validate_address_input($normalized);

$sameAddress = studio_tax_normalize_address_input(array_replace($raw, [
    'legal_name' => 'private studio llc',
    'address_line1' => '123 MAIN STREET',
    'city' => 'LOS ANGELES',
]));
$fingerprint = studio_tax_address_fingerprint($normalized);
studio_tax_service_check(
    preg_match('/^[a-f0-9]{64}$/', $fingerprint) === 1
        && hash_equals($fingerprint, studio_tax_address_fingerprint($sameAddress)),
    'the private address fingerprint must be stable across casing and contain no address text'
);
studio_tax_service_check(
    !str_contains($fingerprint, '123') && !str_contains($fingerprint, '90012'),
    'the fingerprint must not expose address or postal fragments'
);

$invalidCases = [
    ['field' => 'legal_name', 'value' => '', 'label' => 'missing legal name'],
    ['field' => 'address_line1', 'value' => '', 'label' => 'missing street'],
    ['field' => 'city', 'value' => '', 'label' => 'missing city'],
    ['field' => 'state_code', 'value' => 'XX', 'label' => 'unknown state'],
    ['field' => 'postal_code', 'value' => '9001', 'label' => 'short ZIP'],
    ['field' => 'postal_code', 'value' => 'ABCDE', 'label' => 'non-numeric ZIP'],
    ['field' => 'country_code', 'value' => 'CA', 'label' => 'non-US country'],
    ['field' => 'address_line1', 'value' => "123 Main\nInjected", 'label' => 'control character'],
    ['field' => 'legal_name', 'value' => str_repeat('a', 256), 'label' => 'overlong legal name'],
    ['field' => 'city', 'value' => str_repeat('a', 121), 'label' => 'overlong city'],
];
foreach ($invalidCases as $case) {
    $candidate = $normalized;
    $candidate[$case['field']] = $case['value'];
    $blocked = false;
    try {
        studio_tax_validate_address_input($candidate);
    } catch (InvalidArgumentException) {
        $blocked = true;
    }
    studio_tax_service_check($blocked, $case['label'] . ' was accepted');
}

fwrite(STDOUT, "PASS: Studio tax-profile addresses normalize, validate, and fingerprint without exposing private location data.\n");
