<?php

declare(strict_types=1);

define('STUDIO_OPS', true);
function url(string $page,array $params=[]):string{return '/?'.http_build_query(['page'=>$page]+$params);}
function h(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function field_help(string $text, string $label = 'What this means'): string { return '<span data-help-label="' . h($label) . '">?</span>'; }
function setting_toggle(string $name, bool $on, string $label, string $note = '', bool $locked = false, string $help = ''): string
{
    return '<label><input type="checkbox" name="' . h($name) . '" value="1"' . ($on ? ' checked' : '') . '><span>' . h($label) . '</span><small>' . h($note) . '</small></label>';
}

require dirname(__DIR__) . '/public/app/studio_tax_profile.php';
$ui = dirname(__DIR__) . '/public/app/studio_tax_settings.php';
if (!is_file($ui)) {
    fwrite(STDERR, "Studio tax profile UI contract failed: the Sales tax Settings card is missing\n");
    exit(1);
}
require $ui;

function studio_tax_ui_check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "Studio tax profile UI contract failed: {$message}\n");
    exit(1);
}

$profile = [
    'legal_name' => 'Private Studio LLC',
    'address_line1' => '123 Main Street',
    'address_line2' => 'Suite 4',
    'city' => 'Los Angeles',
    'state_code' => 'CA',
    'postal_code' => '90012',
    'country_code' => 'US',
];
$readiness = ['ready'=>false,'reason_code'=>'address_verification_needed','seller_state'=>'CA','verified_at'=>null,'source_version'=>null];
ob_start();
render_studio_tax_settings_card($profile, $readiness, true);
$html = (string) ob_get_clean();
$visibleText = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

foreach (['Business & tax location'] as $visible) {
    studio_tax_ui_check(str_contains($visibleText, $visible), "the card does not render {$visible}");
}
foreach (['Private Studio LLC','123 Main Street','Suite 4','Los Angeles','90012','United States'] as $value) {
    studio_tax_ui_check(str_contains($html, 'value="' . h($value) . '"'), "the card does not retain {$value}");
}
foreach (['legal_name','address_line1','address_line2','city','state_code','postal_code','country_code','home_state_registered'] as $field) {
    studio_tax_ui_check(str_contains($html, 'name="' . $field . '"'), "the card is missing the {$field} field");
}
studio_tax_ui_check(
    str_contains($visibleText, 'This address is not displayed on your public gallery.'),
    'the card does not explain the private use of the address'
);
// Scoped per selector: the address card and the declared-rate card each carry
// their own state list, so a global count would grow every time a card is added.
preg_match('/<select name="state_code".*?<\/select>/s', $html, $addressSelect);
preg_match_all('/<option value="[A-Z]{2}"/', $addressSelect[0] ?? '', $stateOptions);
studio_tax_ui_check(count($stateOptions[0]) === 51, 'the state selector must contain all 50 states plus DC');
studio_tax_ui_check(str_contains($html, 'name="home_state_registered" value="1" checked'), 'the seller-state registration must be on by default');
studio_tax_ui_check(str_contains($html, 'aria-live="polite"') && str_contains($html, 'Address verification needed'), 'the current readiness is not exposed accessibly');
studio_tax_ui_check(!str_contains($html, 'shipping_origin') && !str_contains($html, 'tax_number'), 'the tax card reused a free-text shipping origin or asked for a full registration number');

$statuses = [
    'business_address_needed' => 'Business address needed',
    'address_verification_needed' => 'Address verification needed',
    'government_tax_data_needed' => 'Tax connection needed',
    'address_verification_stale' => 'Tax connection needed',
    'ready' => 'Automatic sales tax ready',
];
foreach ($statuses as $reason => $label) {
    $status = studio_tax_settings_status(['ready'=>$reason==='ready','reason_code'=>$reason]);
    studio_tax_ui_check($status['label'] === $label, "{$reason} does not use the approved plain-language label");
}

fwrite(STDOUT, "PASS: Sales tax Settings renders a private structured address, controlled state, default registration, and honest readiness.\n");
