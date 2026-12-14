<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

/** @return array{label:string,tone:string,note:string} */
function studio_tax_settings_status(array $readiness): array
{
    $reason = (string) ($readiness['reason_code'] ?? 'business_address_needed');
    if ($reason === 'ready' && ($readiness['source_version'] ?? null) === 'studio-declared-rate') {
        return ['label' => 'Tax rate set', 'tone' => 'ready', 'note' => 'Checkout adds the tax or VAT rate you entered under Sales tax.'];
    }
    if ($reason === 'declared_tax_rate_needed') {
        return ['label' => 'Tax rate needed', 'tone' => 'waiting', 'note' => 'Enter your tax or VAT rate under Sales tax. Checkout stays off until it is set. Enter 0 if you do not add tax.'];
    }
    return match ($reason) {
        'ready' => [
            'label' => 'Automatic sales tax ready',
            'tone' => 'ready',
            'note' => 'The business location is verified. Checkout will still stay off until current government tax data and the chosen payment provider are also verified.',
        ],
        'government_tax_data_needed', 'address_verification_stale' => [
            'label' => 'Tax connection needed',
            'tone' => 'waiting',
            'note' => 'Connect automatic tax before enabling checkout. You do not need to enter or maintain a tax rate.',
        ],
        'address_verification_needed', 'address_verification_failed' => [
            'label' => 'Address verification needed',
            'tone' => 'waiting',
            'note' => 'Save the complete business address. Checkout stays paused until the location is verified.',
        ],
        default => [
            'label' => 'Business address needed',
            'tone' => 'blocked',
            'note' => 'Add the private business address before automatic sales tax or checkout can be enabled.',
        ],
    };
}

function studio_tax_home_registration_confirmed(PDO $pdo, int $studioId, ?string $stateCode): bool
{
    $stateCode = strtoupper(trim((string) $stateCode));
    if ($studioId < 1 || !isset(studio_tax_us_states()[$stateCode])) {
        return false;
    }
    $statement = $pdo->prepare(
        "SELECT 1 FROM studio_tax_registrations
         WHERE studio_id=:studio_id AND state_code=:state_code AND registration_state='confirmed'"
    );
    $statement->execute(['studio_id' => $studioId, 'state_code' => $stateCode]);
    return (bool) $statement->fetchColumn();
}

/**
 * True when this app already includes official government rate data for this state,
 * in which case the studio is never asked for a rate.
 */
function studio_tax_state_has_official_data(?string $stateCode): bool
{
    $stateCode = strtoupper(trim((string) $stateCode));
    if (!isset(studio_tax_us_states()[$stateCode])) {
        return false;
    }
    if (!function_exists('government_tax_sources')) {
        $sourcesFile = __DIR__ . '/tax/government_tax_sources.php';
        if (!is_file($sourcesFile)) {
            return false;
        }
        require_once $sourcesFile;
    }
    try {
        $source = government_tax_sources()[$stateCode] ?? null;
    } catch (Throwable) {
        return false;
    }
    return is_array($source) && (string) ($source['support_state'] ?? '') === 'supported';
}

/** @return array{owner:string,url:string}|null The state's own published rate page. */
function studio_tax_official_rate_reference(?string $stateCode): ?array
{
    $stateCode = strtoupper(trim((string) $stateCode));
    if (!function_exists('government_tax_sources')) {
        return null;
    }
    try {
        $source = government_tax_sources()[$stateCode] ?? null;
    } catch (Throwable) {
        return null;
    }
    if (!is_array($source)) {
        return null;
    }
    $owner = trim((string) ($source['source_owner'] ?? ''));
    $url = trim((string) ($source['landing_url'] ?? ''));
    return $owner === '' || $url === '' ? null : ['owner' => $owner, 'url' => $url];
}

/**
 * Convert a typed percentage into millionths. Blank clears the rate.
 *
 * @throws InvalidArgumentException when the entry is not a plausible published rate.
 */
function studio_tax_parse_declared_rate(mixed $value): ?int
{
    $raw = trim((string) $value);
    $raw = rtrim($raw, '% ');
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (preg_match('/^\d{1,2}(\.\d{1,4})?$/', $raw) !== 1) {
        throw new InvalidArgumentException('Enter the sales tax rate as a percentage, for example 8.25.');
    }
    $millionths = (int) round(((float) $raw) * 10000);
    if ($millionths < 0 || $millionths > 120000) {
        throw new InvalidArgumentException('Enter a rate between 0% and 12%. No United States jurisdiction publishes a higher combined rate.');
    }
    return $millionths;
}

/**
 * The tax or VAT rate an artist outside the United States types once. A comma
 * works as the decimal mark. Blank clears it, 0 means no tax is added.
 *
 * @throws InvalidArgumentException when the entry is not a percentage from 0 to 30.
 */
function studio_tax_parse_international_rate(mixed $value): ?int
{
    $raw = trim(rtrim(trim((string) $value), '% '));
    if ($raw === '') {
        return null;
    }
    $raw = str_replace(',', '.', $raw);
    if (preg_match('/^\d{1,2}(\.\d{1,4})?$/', $raw) !== 1) {
        throw new InvalidArgumentException('Enter your tax or VAT rate as a percentage, for example 25.');
    }
    $millionths = (int) round(((float) $raw) * 10000);
    if ($millionths < 0 || $millionths > STUDIO_TAX_INTERNATIONAL_RATE_CEILING_MILLIONTHS) {
        throw new InvalidArgumentException('Enter a rate between 0% and 30%.');
    }
    return $millionths;
}

/** Render millionths back into the percentage the studio typed. */
function studio_tax_format_declared_rate(?int $millionths): string
{
    if ($millionths === null) {
        return '';
    }
    return rtrim(rtrim(number_format($millionths / 10000, 4, '.', ''), '0'), '.');
}

/** The state the studio is confirmed to collect in, which need not be where it sits. */
function studio_tax_registered_state(PDO $pdo, int $studioId): ?string
{
    if ($studioId < 1) {
        return null;
    }
    $statement = $pdo->prepare(
        "SELECT state_code FROM studio_tax_registrations
          WHERE studio_id=:studio_id AND registration_state='confirmed' LIMIT 1"
    );
    $statement->execute(['studio_id' => $studioId]);
    $state = $statement->fetchColumn();
    return is_string($state) && $state !== '' ? strtoupper($state) : null;
}

function studio_tax_declared_rate(PDO $pdo, int $studioId, ?string $stateCode): ?int
{
    $stateCode = strtoupper(trim((string) $stateCode));
    if ($studioId < 1 || !isset(studio_tax_us_states()[$stateCode])) {
        return null;
    }
    $statement = $pdo->prepare(
        "SELECT declared_rate_millionths FROM studio_tax_registrations
         WHERE studio_id=:studio_id AND state_code=:state_code AND registration_state='confirmed'"
    );
    $statement->execute(['studio_id' => $studioId, 'state_code' => $stateCode]);
    $value = $statement->fetchColumn();
    return $value === false || $value === null ? null : (int) $value;
}

function studio_tax_save_declared_rate(PDO $pdo, int $studioId, string $stateCode, ?int $millionths, int $userId, DateTimeImmutable $now): void
{
    $statement = $pdo->prepare(
        'UPDATE studio_tax_registrations
         SET declared_rate_millionths=:rate, declared_rate_set_at=:set_at, declared_rate_set_by_user_id=:user_id
         WHERE studio_id=:studio_id AND state_code=:state_code'
    );
    $statement->execute([
        'rate' => $millionths,
        'set_at' => $millionths === null ? null : $now->format('Y-m-d H:i:s'),
        'user_id' => $millionths === null ? null : $userId,
        'studio_id' => $studioId,
        'state_code' => $stateCode,
    ]);
}

/** @return array{profile:array<string,mixed>,readiness:array<string,mixed>,home_registered:bool} */
function studio_tax_save_settings(PDO $pdo, array $user, array $input, DateTimeImmutable $now): array
{
    $studioId = (int) ($user['studio_id'] ?? 0);
    $userId = (int) ($user['id'] ?? 0);
    if ($studioId < 1 || $userId < 1 || strtolower(trim((string) ($user['studio_role'] ?? ''))) !== 'owner') {
        throw new InvalidArgumentException('Only the Studio owner can change the business tax location.');
    }
    $ownsTransaction = !$pdo->inTransaction();
    $address = studio_tax_normalize_address_input($input);
    studio_tax_validate_address_input($address);
    // Outside the United States there is no state registration and no tax
    // connection to refresh: only the address and the artist's own rate.
    if ($address['country_code'] !== 'US') {
        $rateSubmitted = array_key_exists('declared_tax_rate', $input);
        $rate = $rateSubmitted ? studio_tax_parse_international_rate($input['declared_tax_rate']) : null;
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            // A new country: the rate box still shows the old country's rate,
            // so that number is not saved back (issue #742). A new number
            // typed in the same click is kept.
            $carriedOver = $rateSubmitted && studio_tax_rate_carried_over($pdo, $studioId, $address['country_code'], $input['declared_tax_rate']);
            $profile = studio_tax_save_profile($pdo, $studioId, $address, $userId, $now);
            if ($rateSubmitted && !$carriedOver) {
                studio_tax_save_international_rate($pdo, $studioId, $rate, $userId, $now);
            }
            // A US state reminder means nothing abroad.
            studio_tax_rate_moved_remember($pdo, $studioId, null);
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $exception) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        return [
            'profile' => $profile,
            'readiness' => studio_tax_readiness($pdo, $studioId, $now),
            'home_registered' => false,
        ];
    }
    $registered = array_key_exists('home_state_registered', $input)
        && in_array((string) $input['home_state_registered'], ['1','on','true'], true);
    $declaredRateSubmitted = array_key_exists('declared_tax_rate', $input);
    $declaredRate = $declaredRateSubmitted ? studio_tax_parse_declared_rate($input['declared_tax_rate']) : null;
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $before = studio_tax_load_profile($pdo, $studioId);
        $profile = studio_tax_save_profile($pdo, $studioId, $address, $userId, $now);
        // US with PayPal, moved to another state: the typed rate is
        // kept and Selling asks the artist to check it (issue #742). Moving in
        // from abroad clears the rate instead, so there is nothing to check.
        if (is_array($before) && strtoupper((string) $before['country_code']) !== 'US') {
            studio_tax_rate_moved_remember($pdo, $studioId, null);
        } elseif (is_array($before) && (string) $before['state_code'] !== (string) $profile['state_code']
            && studio_tax_uses_typed_us_rate($profile, studio_tax_selected_provider($studioId))
            && studio_tax_international_rate($pdo, $studioId)['rate'] !== null) {
            studio_tax_rate_moved_remember($pdo, $studioId, (string) $profile['state_code']);
        }
        $stateCode = (string) $profile['state_code'];
        // The studio can be registered to collect somewhere other than the state
        // it is physically in. The address stays whatever was typed; only the
        // collecting state moves.
        if (array_key_exists('declared_tax_state', $input)) {
            $chosen = strtoupper(trim((string) $input['declared_tax_state']));
            if (!isset(studio_tax_us_states()[$chosen])) {
                throw new InvalidArgumentException('Choose the state you are registered to collect sales tax in.');
            }
            $stateCode = $chosen;
        }
        studio_tax_set_registration($pdo, $studioId, $stateCode, $registered, $userId, $now);
        if ($declaredRateSubmitted) {
            $keepRate = $registered && !studio_tax_state_has_official_data($stateCode);
            studio_tax_save_declared_rate($pdo, $studioId, $stateCode, $keepRate ? $declaredRate : null, $userId, $now);
        }
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
    return [
        'profile' => $profile,
        'readiness' => studio_tax_readiness($pdo, $studioId, $now),
        'home_registered' => studio_tax_home_registration_confirmed($pdo, $studioId, (string) $profile['state_code']),
    ];
}

/**
 * @param string $show 'all', 'address' for the business location only, or
 *                     'rate' for the collecting state and rate only. The
 *                     address lives under You, the rate under Sales tax.
 */
function render_studio_tax_settings_card(?array $profile, array $readiness, bool $homeRegistered, ?int $declaredRate = null, string $show = 'all', string $countryCode = ''): void
{
    $profile = is_array($profile) ? $profile : [];
    $value = static fn (string $key, string $default = ''): string => (string) ($profile[$key] ?? $default);
    $status = studio_tax_settings_status($readiness);
    // The address form follows the country chosen under Regional; the rate
    // follows the saved address, or Regional while no address is saved yet.
    $regional = strtoupper(trim($countryCode));
    $addressInternational = $regional !== 'US' && preg_match('/^[A-Z]{2}$/', $regional) === 1;
    $savedCountry = strtoupper(trim($value('country_code')));
    $rateInternational = $savedCountry !== '' ? $savedCountry !== 'US' : $addressInternational;
    ?>
    <div class="set-stack" data-studio-tax-settings>
      <?php if ($show === 'rate') { render_studio_tax_location_summary_card($profile, $status, $rateInternational); } ?>
      <?php if (($show === 'all' || $show === 'address') && $addressInternational) { render_studio_tax_international_address_card($profile, $status, $regional); } ?>
      <?php if (($show === 'all' || $show === 'address') && !$addressInternational): ?>
      <div class="set-card">
        <div class="set-card-head">
          <div>
            <div class="set-h16">Business &amp; tax location</div>
            <div class="set-sub">Keep your business location accurate for payment and tax setup. This address is not displayed on your public gallery.</div>
          </div>
          <span class="set-pill set-pill--<?=h($status['tone'])?>" aria-live="polite"><?=h($status['label'])?></span>
        </div>
        <div class="set-note set-gap"><?=h($status['note'])?></div>
        <div class="set-grid2">
          <label class="set-span2">Legal business or studio name<input name="legal_name" value="<?=h($value('legal_name'))?>" autocomplete="organization" required></label>
          <label class="set-span2">Street address<input name="address_line1" value="<?=h($value('address_line1'))?>" autocomplete="address-line1" required></label>
          <label class="set-span2">Address line 2 <span class="optional">Optional</span><input name="address_line2" value="<?=h($value('address_line2'))?>" autocomplete="address-line2"></label>
          <label>City<input name="city" value="<?=h($value('city'))?>" autocomplete="address-level2" required></label>
          <label>State<select name="state_code" autocomplete="address-level1" required><option value="">Choose state</option><?php foreach(studio_tax_us_states() as $code=>$name):?><option value="<?=h($code)?>"<?=$value('state_code')===$code?' selected':''?>><?=h($name)?></option><?php endforeach?></select></label>
          <label>ZIP code<input name="postal_code" value="<?=h($value('postal_code'))?>" autocomplete="postal-code" inputmode="numeric" maxlength="10" required></label>
          <label>Country<input value="United States" readonly aria-readonly="true"><input type="hidden" name="country_code" value="US"></label>
        </div>
        <label class="set-toggle set-gap">
          <input type="checkbox" name="home_state_registered" value="1"<?=$homeRegistered?' checked':''?>>
          <span class="set-toggle-track"><span></span></span>
          <span class="set-toggle-text"><span>I am registered to collect in my studio state</span><small>Confirm your existing registration. This does not register your business with a tax authority.</small></span>
        </label>
      </div>
      <?php endif ?>
      <?php if (($show === 'all' || $show === 'rate') && $rateInternational) { render_studio_tax_international_rate_card($declaredRate, $savedCountry !== '' ? $savedCountry : $regional); } ?>
      <?php if (($show === 'all' || $show === 'rate') && !$rateInternational) { render_studio_tax_declared_rate_card($profile, $homeRegistered, $declaredRate); } ?>
    </div>
    <?php
}

/**
 * Sales tax is calculated from the business address, which the artist edits
 * under You. This names the address in use so the Sales tax screen is never a
 * field with no visible reason.
 */
function render_studio_tax_location_summary_card(array $profile, array $status, bool $international = false): void
{
    $city = trim((string) ($profile['city'] ?? ''));
    $stateCode = strtoupper(trim((string) ($profile['state_code'] ?? '')));
    $stateName = studio_tax_us_states()[$stateCode] ?? '';
    if ($international) {
        $stateName = studio_country_names()[strtoupper(trim((string) ($profile['country_code'] ?? '')))] ?? '';
    }
    $known = $city !== '' && $stateName !== '';
    ?>
      <div class="set-card">
        <div class="set-card-head">
          <div>
            <div class="set-h16">Your business location</div>
            <div class="set-sub"><?=$international?'Outside the United States, checkout adds the tax or VAT rate you type below.':'Tax calculation uses your business information, registrations and the buyer’s delivery address.'?></div>
          </div>
          <span class="set-pill set-pill--<?=h($status['tone'])?>" aria-live="polite"><?=h($status['label'])?></span>
        </div>
        <div class="set-note set-gap"><?php if ($known): ?>Your business address is in <?=h($city)?>, <?=h($stateName)?>. <a class="text-link" href="<?=h(url('settings', ['section' => 'profile']))?>">Change it under You</a>.<?php else: ?>No business address yet. <a class="text-link" href="<?=h(url('settings', ['section' => 'profile']))?>">Add it under You</a> before <?=$international?'tax':'sales tax'?> or checkout can be switched on.<?php endif ?></div>
      </div>
    <?php
}

/**
 * Shown only where this app has no official data for the studio's own registered state.
 * Every other case, another state, another country, or a state this app already covers,
 * is decided without asking the artist anything.
 */
function render_studio_tax_declared_rate_card(array $profile, bool $homeRegistered, ?int $declaredRate): void
{
    ?>
      <div class="set-card">
        <div class="set-h16">Automatic sales tax</div>
        <div class="set-note set-gap">Once connected, tax is calculated for each checkout. You do not need to enter or update a percentage.</div>
        <div class="set-note set-gap">PayPal displays the tax supplied by the connected calculation service.</div>
        <div class="set-note set-gap">Review your payment connection under <a class="text-link" href="<?=h(url('getting-paid'))?>">Payments</a>.</div>
      </div>
    <?php
}

/** The business address for an artist whose Regional country is not the United States. */
function render_studio_tax_international_address_card(array $profile, array $status, string $countryCode): void
{
    $value = static fn (string $key): string => (string) ($profile[$key] ?? '');
    $countryName = studio_country_names()[$countryCode] ?? $countryCode;
    ?>
      <div class="set-card" data-tax-country="<?=h($countryCode)?>">
        <div class="set-card-head">
          <div>
            <div class="set-h16">Business &amp; tax location</div>
            <div class="set-sub">Keep your business location accurate for payment and tax setup. This address is not displayed on your public gallery.</div>
          </div>
          <span class="set-pill set-pill--<?=h($status['tone'])?>" aria-live="polite"><?=h($status['label'])?></span>
        </div>
        <div class="set-note set-gap"><?=h($status['note'])?></div>
        <div class="set-grid2">
          <label class="set-span2">Legal business or studio name<input name="legal_name" value="<?=h($value('legal_name'))?>" autocomplete="organization" required></label>
          <label class="set-span2">Street address<input name="address_line1" value="<?=h($value('address_line1'))?>" autocomplete="address-line1" required></label>
          <label class="set-span2">Address line 2 <span class="optional">Optional</span><input name="address_line2" value="<?=h($value('address_line2'))?>" autocomplete="address-line2"></label>
          <label>City<input name="city" value="<?=h($value('city'))?>" autocomplete="address-level2" required></label>
          <label>Postal code <span class="optional">Optional</span><input name="postal_code" value="<?=h($value('postal_code'))?>" autocomplete="postal-code" maxlength="10"></label>
          <label class="set-span2">Country <?=field_help('Your studio\'s country comes from Settings, Regional. Change it there and this address follows.','Where does the country come from?')?><input value="<?=h($countryName)?>" readonly aria-readonly="true"><input type="hidden" name="country_code" value="<?=h($countryCode)?>"><small>Change this under Regional.</small></label>
        </div>
        <div class="set-note set-gap">Set the tax or VAT rate that checkout adds under <a class="text-link" href="<?=h(url('settings', ['section' => 'tax']))?>">Sales tax</a>.</div>
      </div>
    <?php
}

/**
 * Outside the United States the artist types their own tax or VAT rate once.
 * Buyers in the studio's own country pay it, shipping included, added on top
 * of the price. Buyers in other countries pay no tax.
 */
function render_studio_tax_international_rate_card(?int $rate, string $countryCode = ''): void
{
    $countryName = studio_country_names()[strtoupper($countryCode)] ?? 'your country';
    ?>
      <div class="set-card" data-tax-rate-international>
        <div class="set-h16">Tax or VAT at checkout</div>
        <div class="set-sub set-gap">Type the rate you charge. Checkout adds it on top of the artwork price and the shipping.</div>
        <div class="set-grid2">
          <label>Tax or VAT rate (%) <?=field_help('The percentage your tax office tells you to charge, for example 25 in Denmark. Enter 0 if you do not charge tax or your prices already include it. Leave it empty and checkout stays off.','What rate do I enter?')?><input name="declared_tax_rate" value="<?=h(studio_tax_format_declared_rate($rate))?>" inputmode="decimal" maxlength="8" placeholder="For example 25"></label>
        </div>
        <div class="set-note set-gap">Buyers in <?=h($countryName)?> pay this rate. Buyers in other countries pay no tax. You are responsible for the rate. Museum.Studio adds it at checkout and does not file or pay tax for you.</div>
        <div class="set-note set-gap">Review your payment connection under <a class="text-link" href="<?=h(url('getting-paid'))?>">Payments</a>.</div>
      </div>
    <?php
}
