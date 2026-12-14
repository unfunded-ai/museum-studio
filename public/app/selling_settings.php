<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__.'/secondary_currency.php';
require_once __DIR__.'/studio_tax_profile.php';
require_once __DIR__.'/checkout_pause.php';
require_once __DIR__.'/studio_tax_settings.php';
require_once __DIR__.'/studio_formats.php';
require_once __DIR__.'/ui_text.php';
require_once __DIR__.'/tax/price_tax_area.php';
require_once __DIR__.'/shipping_pricing.php';

/*
 * Settings, Selling. One form for everything checkout needs: where the artist
 * sells from, the business address printed on invoices, the tax the buyer
 * pays and who pays shipping. It replaces the former Regional and Sales tax
 * tabs (owner decision 13 October 2026). Required only once a payment company
 * (PayPal) is chosen under Payments. No Cards forces nothing.
 */

/** The countries offered under Where you sell from: the United States first. */
function studio_selling_countries(string $saved = ''): array
{
    $countries = ['US' => 'United States'] + studio_country_names();
    $saved = strtoupper(trim($saved));
    if (preg_match('/^[A-Z]{2}$/D', $saved) === 1 && !isset($countries[$saved])) {
        $countries[$saved] = $saved;
    }
    return $countries;
}

/** The three ways numbers are written. */
function studio_number_formats(): array
{
    return studio_number_styles();
}

/**
 * Where an artist works decides the starting currency and how numbers are
 * written. Both can be changed afterwards. Dates, measurements and time zone
 * follow the country too (studio_country_formats()).
 *
 * @return array{currency:string,numbers:string}
 */
function studio_selling_country_defaults(string $countryCode): array
{
    $country = strtoupper(trim($countryCode));
    $euro = ['AT','BE','BG','HR','CY','EE','FI','FR','DE','GR','IE','IT','LV','LT','LU','MT','NL','PT','SK','SI','ES','AD','MC','SM','VA','ME','XK'];
    $currencies = [
        'US'=>'USD','CA'=>'CAD','MX'=>'MXN','GB'=>'GBP','DK'=>'DKK','SE'=>'SEK','NO'=>'NOK','IS'=>'ISK','CH'=>'CHF','LI'=>'CHF',
        'PL'=>'PLN','CZ'=>'CZK','HU'=>'HUF','RO'=>'RON','TR'=>'TRY','AU'=>'AUD','NZ'=>'NZD','JP'=>'JPY','CN'=>'CNY','HK'=>'HKD',
        'SG'=>'SGD','KR'=>'KRW','IN'=>'INR','ID'=>'IDR','MY'=>'MYR','PH'=>'PHP','TH'=>'THB','IL'=>'ILS','ZA'=>'ZAR','BR'=>'BRL',
        'AR'=>'ARS','CL'=>'CLP','CO'=>'COP','PE'=>'PEN','AE'=>'AED','SA'=>'SAR','QA'=>'QAR','EG'=>'EGP','NG'=>'NGN','KE'=>'KES',
        'TW'=>'TWD','VN'=>'VND','UA'=>'UAH','RS'=>'RSD','GE'=>'GEL','FO'=>'DKK','GL'=>'DKK','PR'=>'USD','GU'=>'USD','VI'=>'USD',
    ];
    foreach ($euro as $code) {
        $currencies[$code] = 'EUR';
    }
    $currency = $currencies[$country] ?? null;
    if ($currency === null && class_exists('NumberFormatter') && preg_match('/^[A-Z]{2}$/D', $country) === 1) {
        $guess = (new NumberFormatter('en_'.$country, NumberFormatter::CURRENCY))->getTextAttribute(NumberFormatter::CURRENCY_CODE);
        if (is_string($guess) && preg_match('/^[A-Z]{3}$/D', $guess) === 1 && $guess !== 'XXX') {
            $currency = $guess;
        }
    }
    return ['currency' => $currency !== null && isset(studio_currency_choices()[$currency]) ? $currency : 'USD', 'numbers' => studio_country_number_style($country)];
}

// The country tax-word list (studio_selling_tax_words) and the EU member list
// live together in tax/price_tax_area.php, shared with checkout and invoices.

/** The name of the tax added to a sale, as an artist in this country says it: Sales tax in the United States, Moms in Denmark. */
function studio_sale_tax_name(string $countryCode): string
{
    $country = strtoupper(trim($countryCode));
    return $country === 'US' || $country === '' ? 'Sales tax' : studio_selling_tax_word($country);
}

/** PayPal chosen under Payments makes the Required boxes required. */
function studio_selling_required(int $studioId): bool
{
    if (!function_exists('payment_provider_choice_setting_key') || !function_exists('payment_provider_key_from_label')) {
        return false;
    }
    if (!(bool) studio_setting($studioId, payment_provider_choice_setting_key(), false)) {
        return false;
    }
    $provider = payment_provider_key_from_label((string) studio_setting($studioId, 'payment_provider', ''));
    return in_array($provider, ['paypal'], true);
}

function studio_selling_shipping_choice(int $studioId): string
{
    if (!(bool) studio_setting($studioId, 'shipping_answered', false)) {
        return '';
    }
    return match ((string) studio_setting($studioId, 'shipping_mode', '')) {
        'Included in the price' => 'included',
        'Worked out per order' => 'buyer',
        default => '',
    };
}

/**
 * The Required boxes: business address, tax (outside the United States, and
 * in the United States with PayPal) and who pays shipping.
 *
 * @return array{address:bool,tax:bool,shipping:bool,complete:bool}
 */
function studio_selling_status(PDO $pdo, int $studioId, string $countryCode): array
{
    $country = strtoupper(trim($countryCode));
    $profile = studio_tax_load_profile($pdo, $studioId);
    $address = is_array($profile) && strtoupper((string) ($profile['country_code'] ?? '')) === $country;
    $typedUs = $country === 'US' && in_array(studio_tax_selected_provider($studioId), ['paypal'], true);
    $tax = $country === 'US' && !$typedUs ? true : ($address && studio_tax_international_rate($pdo, $studioId)['rate'] !== null);
    $shipping = studio_selling_shipping_choice($studioId) !== '';
    return ['address' => $address, 'tax' => $tax, 'shipping' => $shipping, 'complete' => $address && $tax && $shipping];
}

/** True when every typed address field is empty: nothing to save yet. */
function studio_selling_address_blank(array $post): bool
{
    foreach (['legal_name', 'address_line1', 'address_line2', 'city', 'state_code', 'postal_code'] as $field) {
        if (trim((string) ($post[$field] ?? '')) !== '') {
            return false;
        }
    }
    return true;
}

/** Save Settings, Selling. Runs inside the settings transaction. */
function handle_selling_settings(PDO $pdo, array $user, array $post, string $now): void
{
    $studioId = (int) $user['studio_id'];
    $country = strtoupper(trim((string) ($post['country_code'] ?? ($user['country_code'] ?? 'US'))));
    $currency = strtoupper(trim((string) ($post['currency_code'] ?? ($user['currency_code'] ?? 'USD'))));
    if (!isset(studio_selling_countries((string) ($user['country_code'] ?? ''))[$country])) {
        throw new InvalidArgumentException('Choose the country you sell from.');
    }
    if (!isset(studio_currency_choices((string) ($user['currency_code'] ?? ''))[$currency])) {
        throw new InvalidArgumentException('Choose your main currency.');
    }
    // In the United States only PayPal studios type a rate.
    $typedUs = $country === 'US' && in_array(studio_tax_selected_provider($studioId), ['paypal'], true);
    $pdo->prepare('UPDATE studios SET country_code=:country,currency_code=:currency,updated_at=:updated_at WHERE id=:id')
        ->execute(['country' => $country, 'currency' => $currency, 'updated_at' => $now, 'id' => $studioId]);
    // One selling currency per artist: checkout follows the main currency.
    save_studio_setting($pdo, $studioId, 'selling_currency', $currency);
    $pdo->prepare('UPDATE studio_payment_preferences SET currency_code=:currency,row_version=row_version+1,updated_at=:updated_at WHERE studio_id=:studio_id AND currency_code<>:currency_now')
        ->execute(['currency' => $currency, 'updated_at' => $now, 'studio_id' => $studioId, 'currency_now' => $currency]);
    foreach (studio_secondary_currency_settings($post, $currency) as $key => $value) {
        save_studio_setting($pdo, $studioId, $key, $value);
    }
    $numbers = (string) ($post['number_format'] ?? '4,500.00');
    save_studio_setting($pdo, $studioId, 'number_format', in_array($numbers, studio_number_formats(), true) ? $numbers : '4,500.00');
    $dates = (string) ($post['date_format'] ?? '');
    if (in_array($dates, studio_date_styles(), true)) {
        save_studio_setting($pdo, $studioId, 'date_format', $dates);
    }
    // Paper for invoices, certificates, lookbooks and shipping labels. The
    // country picks it on screen; the artist can choose the other size.
    $paper = (string) ($post['paper_size'] ?? '');
    if (in_array($paper, studio_paper_sizes(), true)) {
        save_studio_setting($pdo, $studioId, 'paper_size', $paper);
    }
    // A new country also brings its measurements and time zone (owner decision
    // 15). Both stay changeable under Settings, Studio.
    $previousCountry = strtoupper(trim((string) ($user['country_code'] ?? '')));
    if ($previousCountry !== '' && $previousCountry !== $country) {
        $zone = (string) studio_setting($studioId, 'time_zone', 'UTC');
        save_studio_setting($pdo, $studioId, 'measurement_unit', studio_country_measurement($country));
        save_studio_setting($pdo, $studioId, 'time_zone', studio_country_time_zone($country, $zone));
        $GLOBALS['settings_saved_message'] = t(
            'settings.selling.saved_new_country',
            'Selling settings saved. Measurements and time zone now follow {country}. Change them under Studio any time.',
            ['country' => studio_selling_countries($country)[$country] ?? $country]
        );
    }
    studio_formats_forget();

    // Who pays shipping. The same two keys the Shipping and Studio tabs use.
    $shipping = (string) ($post['selling_shipping'] ?? '');
    if (in_array($shipping, ['included', 'buyer'], true)) {
        save_studio_setting($pdo, $studioId, 'shipping_mode', $shipping === 'included' ? 'Included in the price' : 'Worked out per order');
        save_studio_setting($pdo, $studioId, 'shipping_included', $shipping === 'included');
        save_studio_setting($pdo, $studioId, 'shipping_answered', true);
    }
    // The shipping price list (issue #686). Saving it answers who pays shipping;
    // Free everywhere keeps the older "included" answer the rest of Studio reads.
    if (array_key_exists('shipping_list', $post)) {
        $list = shipping_list_from_post($post['shipping_list']);
        $allFree = shipping_list_all_free($list, $country);
        save_studio_setting($pdo, $studioId, 'shipping_price_list', $list);
        save_studio_setting($pdo, $studioId, 'shipping_mode', $allFree ? 'Included in the price' : 'Worked out per order');
        save_studio_setting($pdo, $studioId, 'shipping_included', $allFree);
        save_studio_setting($pdo, $studioId, 'shipping_answered', true);
    }

    // Optional invoice extras. The word on invoices sits on the tax card.
    require_once __DIR__.'/invoice_details.php';
    $invoiceTax = [];
    foreach (['tax_label', 'tax_number', 'tax_jurisdiction'] as $key) {
        $invoiceTax[$key] = array_key_exists($key, $post) ? (string) $post[$key] : (string) studio_setting($studioId, $key, '');
    }
    foreach (invoice_tax_details($invoiceTax) as $key => $value) {
        save_studio_setting($pdo, $studioId, $key, $value);
    }
    $invoiceIdentity = [
        // The business name on the address card is the name printed on invoices.
        'invoice_seller_name' => array_key_exists('invoice_seller_name', $post) ? (string) $post['invoice_seller_name'] : (array_key_exists('legal_name', $post) ? (string) $post['legal_name'] : (string) studio_setting($studioId, 'invoice_seller_name', '')),
        'invoice_payment_terms' => array_key_exists('invoice_payment_terms', $post) ? (string) $post['invoice_payment_terms'] : (string) studio_setting($studioId, 'invoice_payment_terms', ''),
    ];
    foreach (invoice_identity_details($invoiceIdentity) as $key => $value) {
        save_studio_setting($pdo, $studioId, $key, $value);
    }

    // Business name and address, and outside the United States the tax rate.
    if (studio_selling_address_blank($post)) {
        return;
    }
    $taxPost = $post;
    $taxPost['country_code'] = $country;
    if ($country !== 'US') {
        $taxPost['state_code'] = '';
    } else {
        // The home state comes from the address. A state the artist already
        // confirmed elsewhere is kept. A typed US rate is saved below.
        unset($taxPost['declared_tax_rate']);
        $registered = studio_tax_registered_state($pdo, $studioId);
        $taxPost['declared_tax_state'] = $registered ?? strtoupper(trim((string) ($post['state_code'] ?? '')));
        $taxPost['home_state_registered'] = '1';
    }
    // Keep what was typed on screen if the address is refused.
    $_SESSION['studio_tax_form_draft'] = studio_tax_normalize_address_input($taxPost);
    // Read before the save: a rate box still showing another country's rate
    // is not saved back, and a moved state asks for the rate to be checked (issue #742).
    $usRateSent = $typedUs && array_key_exists('declared_tax_rate', $post);
    $before = $usRateSent ? studio_tax_load_profile($pdo, $studioId) : null;
    $rateBefore = $usRateSent ? studio_tax_international_rate($pdo, $studioId)['rate'] : null;
    $usRateCarriedOver = $usRateSent && studio_tax_rate_carried_over($pdo, $studioId, 'US', $post['declared_tax_rate']);
    studio_tax_save_settings($pdo, $user, $taxPost, new DateTimeImmutable($now, new DateTimeZone('UTC')));
    unset($_SESSION['studio_tax_form_draft']);
    // US with PayPal: the sales tax rate for buyers in the artist's state.
    if ($usRateSent && !$usRateCarriedOver) {
        $usRate = studio_selling_parse_us_rate($post['declared_tax_rate']);
        studio_tax_save_international_rate($pdo, $studioId, $usRate, (int) $user['id'], new DateTimeImmutable($now, new DateTimeZone('UTC')));
        // Saving the rate again answers "check this rate". In the click that
        // moved the state, only a changed rate does.
        $movedNow = is_array($before) && (string) $before['state_code'] !== studio_tax_normalize_address_input($taxPost)['state_code'];
        if (!$movedNow || $usRate !== $rateBefore) {
            studio_tax_rate_moved_remember($pdo, $studioId, null);
        }
    }
}

/** A US sales tax rate: empty, or 0% to 12% (the highest combined US rate is below 12%). */
function studio_selling_parse_us_rate(mixed $value): ?int
{
    $raw = str_replace(',', '.', trim(rtrim(trim((string) $value), '% ')));
    if ($raw === '') {
        return null;
    }
    if (preg_match('/^\d{1,2}(\.\d{1,4})?$/', $raw) !== 1) {
        throw new InvalidArgumentException('Enter your sales tax rate as a percentage, for example 9.5.');
    }
    $millionths = (int) round(((float) $raw) * 10000);
    if ($millionths > 120000) {
        throw new InvalidArgumentException('Enter a sales tax rate between 0% and 12%.');
    }
    return $millionths;
}

/**
 * The shipping price list in the Shipping card: rows by the work's longest
 * side in the artist's own unit, columns by the artist's areas. Each box takes
 * an amount or Free; an empty box is Ask me.
 */
function render_selling_shipping_list(int $studioId, string $country): void
{
    $list = shipping_list_load($studioId);
    $areas = shipping_list_areas($country);
    $unit = (string) studio_setting($studioId, 'measurement_unit', studio_country_measurement($country));
    $free = t('shipping.list.free', 'Free');
    $ask = t('shipping.list.ask', 'Ask me');
    $shown = static fn (string|int|null $cell): string => $cell === 'free' ? $free : (is_int($cell) ? number_format($cell / 100, 2, '.', '') : '');
    ?><div class="set-ship-list" data-shipping-list style="--ship-cols:<?=count($areas)?>">
            <div class="set-ship-row set-ship-head-row" aria-hidden="true"><span></span><?php foreach ($areas as $area): ?><span class="set-ship-head"><?=h($area['label'])?></span><?php endforeach ?></div>
            <?php foreach (shipping_list_sizes() as $size): $sizeLabel = shipping_list_size_label($size, $unit); ?>
            <div class="set-ship-row">
              <span class="set-ship-size"><?=h($sizeLabel)?></span>
              <?php foreach ($areas as $code => $area): ?><label><span class="set-ship-cell-name"><?=h($area['label'])?></span><input name="shipping_list[<?=h($size)?>][<?=h($code)?>]" value="<?=h($shown($list[$size][$code] ?? null))?>" placeholder="<?=h($ask)?>" maxlength="20" autocomplete="off" aria-label="<?=h($sizeLabel.', '.$area['label'])?>"></label><?php endforeach ?>
            </div>
            <?php endforeach ?>
          </div>
          <div class="set-sub set-gap-sm"><?=h(t('settings.selling.shipping_list_how','Type an amount, or Free if it is in your price. An empty box is Ask me. Sculptures are Ask me. A shipping amount set on a work always wins.'))?></div><?php
}

/** Settings, Selling. */
function render_selling_settings(array $user, PDO $pdo): void
{
    $id = (int) $user['studio_id'];
    $v = static fn (string $key, mixed $default = ''): mixed => studio_setting($id, $key, $default);
    $country = strtoupper(trim((string) ($user['country_code'] ?? 'US')));
    if (preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
        $country = 'US';
    }
    $currency = strtoupper(trim((string) ($user['currency_code'] ?? 'USD')));
    $countries = studio_selling_countries($country);
    $countryName = $countries[$country] ?? $country;
    $required = studio_selling_required($id);
    $status = studio_selling_status($pdo, $id, $country);
    $profile = studio_tax_load_profile($pdo, $id);
    if (is_array($_SESSION['studio_tax_form_draft'] ?? null)) {
        $profile = $_SESSION['studio_tax_form_draft'];
        unset($_SESSION['studio_tax_form_draft']);
    }
    $profileValue = static fn (string $key): string => is_array($profile) ? (string) ($profile[$key] ?? '') : '';
    $provider = function_exists('payment_provider_key_from_label') ? payment_provider_key_from_label((string) $v('payment_provider', '')) : '';
    // The tax rate follows Tax on invoices in the plan list (issue #796).
    $typedUs = in_array($provider, ['paypal'], true);
    $rate = $country !== 'US' || $typedUs ? studio_tax_international_rate($pdo, $id)['rate'] : null;
    // Moved to another US state with a typed rate: ask once to check it (issue #742).
    $movedState = $country === 'US' && $typedUs ? studio_tax_rate_moved_state($id, studio_tax_load_profile($pdo, $id)) : null;
    $word = studio_selling_tax_word($country);
    $areaName = studio_vat_home_area_name($country);
    $secondary = (string) $v('secondary_currency_code', '');
    $secondaryOn = (bool) $v('secondary_currency_enabled', false);
    if (!$secondaryOn && !isset(studio_reference_currency_choices()[$secondary])) {
        $secondary = '';
    }
    $paper = studio_paper($id, $country);
    $tag =static fn (bool $show): string => $show ? ' <span class="optional set-required">Required</span>' : '';
    $defaults = [];
    foreach ($countries as $code => $_name) {
        $defaults[$code] = studio_selling_country_defaults((string) $code) + ['dates' => studio_country_date_style((string) $code), 'paper' => studio_country_paper((string) $code), 'word' => studio_selling_tax_word((string) $code), 'area' => studio_vat_home_area_name((string) $code)];
    }
    ?>
      <div class="set-stack set-selling" data-selling-settings>
        <?=checkout_pause_selling_notice($pdo, $id)?>
        <?php if ($required && !$status['complete']): ?>
        <div class="set-trial" role="status">
          <div class="set-lead">Fill in the boxes marked Required</div>
          <div class="set-sub">Then collectors can pay on your website. It takes about two minutes.</div>
        </div>
        <?php elseif (!$required): ?>
        <p class="set-note">You only need this when collectors pay on your website. Fill it in now or later.</p>
        <?php endif ?>

        <div class="set-card">
          <div class="set-lead">Where you sell from</div>
          <div class="set-sub set-gap">Change it any time.</div>
          <div class="set-grid3">
            <label>Country <?=field_help(t('settings.selling.country_help','Your studio\'s home country. It sets your main currency, how numbers and dates are written, your measurements and time zone, and which buyers pay your tax. It is not the list of countries you sell to.'),t('settings.selling.country_help_label','Which country should I choose?'))?><select name="country_code" data-selling-country><?php foreach ($countries as $code => $name): ?><option value="<?=h($code)?>"<?=$code === $country ? ' selected' : ''?>><?=h($name)?></option><?php endforeach ?></select></label>
            <label>Main currency <?=field_help('The currency your prices, checkout and invoices use. Changing it does not convert prices you already saved, so check them after a change.','Does this convert my prices?')?><select name="currency_code" data-selling-currency><?php foreach (studio_currency_choices($currency) as $code => $name): ?><option value="<?=h($code)?>"<?=$code === $currency ? ' selected' : ''?>><?=h($name)?></option><?php endforeach ?></select></label>
            <label>Second currency <?=field_help(t('settings.selling.second_currency_help','The currency for a smaller, approximate amount shown beside your asking prices on your public pages. It uses European Central Bank rates, and checkout still uses your main currency. Turn it on with the switch below.'),t('settings.selling.second_currency_help_label','What does the second currency do?'))?> <span class="optional">Optional</span><select name="secondary_currency_code"><option value="">None</option><?php foreach (studio_reference_currency_choices() as $code => $name): ?><option value="<?=h($code)?>"<?=$code === $secondary ? ' selected' : ''?>><?=h($name)?></option><?php endforeach ?></select></label>
          </div>
          <div class="set-divider">
            <?=setting_toggle('secondary_currency_enabled', $secondaryOn, 'Show the second currency next to my prices', 'A smaller, approximate amount in parentheses.')?>
            <?php if ($secondaryOn && studio_secondary_currency_estimate(100, $currency, $secondary, studio_reference_rates(), time()) === null): ?><div class="set-note set-gap-sm" role="status">Your second-currency choice is saved. A reference amount can appear once an ECB rate is available for both currencies. Your main prices remain visible.</div><?php endif ?>
          </div>
          <div class="set-divider">
            <div class="set-grid3">
              <label>Numbers <?=field_help('How amounts are written on your website and invoices, for example 4,500.00 in the United States or 4.500,00 in Denmark.','What does this change?')?><select name="number_format" data-selling-numbers><?php foreach (studio_number_formats() as $format): ?><option<?=(string) $v('number_format', studio_selling_country_defaults($country)['numbers']) === $format ? ' selected' : ''?>><?=h($format)?></option><?php endforeach ?></select></label>
              <label><?=h(t('settings.selling.dates','Dates'))?> <?=field_help(t('settings.selling.dates_help','How dates are written on your website, your invoices and in your Studio. The month is always a word, so 10/14 and 14/10 can never be mixed up.'),t('settings.selling.dates_help_label','What does this change?'))?><select name="date_format" data-selling-dates><?php foreach (studio_date_styles() as $style): ?><option<?=studio_date_style($id) === $style ? ' selected' : ''?>><?=h($style)?></option><?php endforeach ?></select></label>
              <label><?=h(t('settings.selling.paper','Paper'))?> <?=field_help(t('settings.selling.paper_help','The paper size for your invoices, certificates, lookbooks and shipping labels. US Letter in the United States, Canada and Mexico, A4 almost everywhere else.'),t('settings.selling.paper_help_label','Which paper should I choose?'))?><select name="paper_size" data-selling-paper><?php foreach (studio_paper_sizes() as $size): ?><option value="<?=h($size)?>"<?=$paper === $size ? ' selected' : ''?>><?=h($size === 'A4' ? 'A4' : t('settings.selling.paper_letter','US Letter'))?></option><?php endforeach ?></select></label>
            </div>
            <div class="set-sub set-gap-sm"><?=h(t('settings.selling.formats_note','Your country sets these. Paper is for invoices, certificates, lookbooks and shipping labels.'))?></div>
          </div>
        </div>

        <div class="set-card">
          <div class="set-lead">Business name and address<?=$tag($required)?></div>
          <div class="set-sub set-gap">Printed on your invoices. Never shown on your website.</div>
          <div class="set-grid2">
            <label class="set-span2">Business or studio name<input name="legal_name" value="<?=h($profileValue('legal_name'))?>" autocomplete="organization" maxlength="120" placeholder="Your name or your studio name"></label>
            <label class="set-span2">Street address<input name="address_line1" value="<?=h($profileValue('address_line1'))?>" autocomplete="address-line1" maxlength="255"></label>
            <label class="set-span2">Address line 2 <span class="optional">Optional</span><input name="address_line2" value="<?=h($profileValue('address_line2'))?>" autocomplete="address-line2" maxlength="255"></label>
            <label>City<input name="city" value="<?=h($profileValue('city'))?>" autocomplete="address-level2" maxlength="120"></label>
            <label data-selling-us<?=$country === 'US' ? '' : ' hidden'?>>State<select name="state_code" autocomplete="address-level1"<?=$country === 'US' ? '' : ' disabled'?>><option value="">Choose state</option><?php foreach (studio_tax_us_states() as $code => $name): ?><option value="<?=h($code)?>"<?=$profileValue('state_code') === $code ? ' selected' : ''?>><?=h($name)?></option><?php endforeach ?></select></label>
            <label data-selling-intl<?=$country === 'US' ? ' hidden' : ''?>>Postcode<input name="postal_code" value="<?=$country === 'US' ? '' : h($profileValue('postal_code'))?>" autocomplete="postal-code" maxlength="10"<?=$country === 'US' ? ' disabled' : ''?>></label>
            <label data-selling-us<?=$country === 'US' ? '' : ' hidden'?>>ZIP code<input name="postal_code" value="<?=$country === 'US' ? h($profileValue('postal_code')) : ''?>" autocomplete="postal-code" inputmode="numeric" maxlength="10"<?=$country === 'US' ? '' : ' disabled'?>></label>
            <label class="<?=$country === 'US' ? '' : 'set-span2'?>" data-selling-country-cell>Country<input value="<?=h($countryName)?>" readonly aria-readonly="true" data-selling-country-name></label>
          </div>
        </div>

        <div class="set-card" data-selling-tax>
          <?php if ($typedUs): ?>
          <div data-selling-us<?=$country === 'US' ? '' : ' hidden'?>>
            <div class="set-lead">Sales tax<?=$tag($required && $country === 'US')?></div>
            <div class="set-sub set-gap">The tax added to a sale. Not your income tax.</div>
            <div class="set-grid2">
              <label><span>Sales tax rate</span> <?=field_help('Your state and local sales tax rate for your business address, for example 9.5. Enter 0 if you do not charge it. Leave it empty and the Buy button stays locked. Museum.Studio adds it at checkout and does not file or pay tax for you.','What rate do I enter?')?><span class="set-rate"><input name="declared_tax_rate" value="<?=h(studio_tax_format_declared_rate($rate))?>" inputmode="decimal" maxlength="8"<?=$country === 'US' ? '' : ' disabled'?>><span>%</span></span><small><?='Buyers in your state pay it on the artwork. Buyers in other states and countries pay none.'?></small></label>
            </div>
            <?php if ($movedState !== null): ?><div class="set-note set-gap-sm" role="status" data-tax-rate-moved><?=h(t('settings.selling.rate_moved', 'You moved to {state}. Check that this rate is right for it.', ['state' => studio_tax_us_states()[$movedState] ?? $movedState]))?></div><?php endif ?>
          </div>
          <?php else: ?>
          <div data-selling-us<?=$country === 'US' ? '' : ' hidden'?>>
            <div class="set-lead">Sales tax</div>
            <div class="set-sub">Nothing to fill in. Checkout adds the right sales tax from your business address.</div>
          </div>
          <?php endif ?>
          <fieldset class="set-fieldset" data-selling-intl<?=$country === 'US' ? ' hidden' : ''?><?=$country === 'US' ? ' disabled' : ''?>>
            <div class="set-lead"><span data-selling-word><?=h($word)?></span><?=$tag($required && $country !== 'US')?></div>
            <?php // Prices abroad include the artist's tax (owner decision, 16 October 2026, issue #676). ?>
            <div class="set-sub set-gap"><?=h(t('settings.selling.tax_in_prices_sub','The tax already in your prices. Not your income tax.'))?></div>
            <div class="set-grid2">
              <label><span><span data-selling-word><?=h($word)?></span> rate</span> <?=field_help(t('settings.selling.tax_in_prices_help','The {tax} already in your prices, for example 25 in Denmark. Enter 0 if you are not registered for it. Studio takes it off for buyers outside {area}. Leave it empty and the Buy button stays locked. Studio does not file or pay tax for you.',['tax'=>studio_price_tax_word_in_sentence($country),'area'=>$areaName]),t('settings.selling.tax_in_prices_help_label','What rate do I enter?'))?><span class="set-rate"><input name="declared_tax_rate" value="<?=h(studio_tax_format_declared_rate($rate))?>" inputmode="decimal" maxlength="8"><span>%</span></span><small><?=str_replace(h('{area}'),'<span data-selling-area>'.h($areaName).'</span>',h(t('settings.selling.tax_in_prices_small','Your prices include it. Buyers outside {area} pay your price without it.')))?></small></label>
              <label>Word on invoices <span class="optional">Optional</span><input name="tax_label" value="<?=h($v('tax_label'))?>" maxlength="40" placeholder="Sales tax"><small>Leave empty to print Sales tax.</small></label>
            </div>
          </fieldset>
        </div>

        <div class="set-card">
          <div class="set-lead">Shipping<?=$tag($required)?></div>
          <?php // The shipping price list replaces the two buttons (owner decision, 16 October 2026, issue #686). ?>
          <div class="set-sub set-gap"><?=h(t('settings.selling.shipping_list_sub','What you charge buyers for shipping. Fill it in once; every work uses it.'))?></div>
          <?php render_selling_shipping_list($id, $country); ?>
        </div>

        <div class="set-card">
          <div class="set-lead">On your invoices <span class="optional">Optional</span></div>
          <div class="set-sub set-gap">Only if you need them.</div>
          <div class="set-grid2">
            <label class="set-span2">Payment terms <?=field_help('Terms agreed with your buyers, printed on new invoices. This does not schedule or collect a payment.','Do these terms charge the buyer?')?><input name="invoice_payment_terms" value="<?=h($v('invoice_payment_terms'))?>" maxlength="240" placeholder="For example, Due within 30 days"></label>
            <label>Tax number <?=field_help('Your official sales tax, VAT or GST registration number, only if a tax office gave you one. Never a Social Security number.','What number belongs here?')?><input name="tax_number" value="<?=h($v('tax_number'))?>" maxlength="120" placeholder="Only if you have one"></label>
            <label>Where you are registered <?=field_help('The state or country that gave you the tax number. Printed next to it.','What belongs here?')?><input name="tax_jurisdiction" value="<?=h($v('tax_jurisdiction'))?>" maxlength="120" placeholder="For example, <?=h($country === 'US' ? 'California' : $countryName)?>" data-selling-registered></label>
          </div>
        </div>
      </div>
      <script type="application/json" data-selling-defaults<?=function_exists('csp_nonce_attr') ? csp_nonce_attr() : ''?>><?=json_encode($defaults, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)?></script>
      <script src="<?=h(function_exists('asset_url') ? asset_url('assets/selling-settings.js') : 'assets/selling-settings.js')?>" defer></script>
    <?php
}
