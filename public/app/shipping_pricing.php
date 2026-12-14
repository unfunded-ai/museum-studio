<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__.'/shipping_price_list.php';

/**
 * "If this sells, you keep": asking price plus any shipping charged to the buyer,
 * less what shipping costs the artist. One calculation for the Your works list
 * and the artwork page, so the two can never disagree.
 */
function artwork_keep_minor(array $artwork): int
{
    $charged = max(0, (int) (artwork_shipping_pricing($artwork)['charge_minor'] ?? 0));
    return max(0, max(0, (int) ($artwork['price_minor'] ?? 0)) + $charged - max(0, (int) ($artwork['shipping_cost_minor'] ?? 0)));
}

/** Subscriber-authored prices only. This module never contacts a carrier. */
function artwork_shipping_pricing(array $artwork, ?array $defaults = null): array
{
    $studioId = (int) ($artwork['studio_id'] ?? 0);
    if ($defaults === null) {
        $included = (bool) studio_setting($studioId, 'shipping_included', false);
        $defaults = ['mode' => (string) studio_setting($studioId, 'shipping_mode', $included ? 'Included in the price' : 'Ask me for a quote')];
    }
    $mode = (string) ($artwork['shipping_price_mode'] ?? 'studio');
    if ($mode === 'studio') {
        $mode = ($defaults['mode'] ?? '') === 'Included in the price' ? 'included' : 'not_set';
    }
    if (!in_array($mode, ['included', 'separate'], true)) $mode = 'not_set';
    $charge = $mode === 'included' ? 0 : ($mode === 'separate' && isset($artwork['shipping_charge_minor']) ? max(0, (int) $artwork['shipping_charge_minor']) : null);
    if ($charge === null) $mode = 'not_set';
    return ['mode' => $mode, 'charge_minor' => $charge, 'note' => (string) ($artwork['shipping_terms_note'] ?? '')];
}

function shipping_pricing_input(array $input, array $current): array
{
    // Older forms/clients must not erase a newer shipping choice.
    if (!array_key_exists('shipping_price_mode', $input)) {
        return ['mode' => $current['shipping_price_mode'] ?? 'studio', 'charge_minor' => $current['shipping_charge_minor'] ?? null, 'note' => $current['shipping_terms_note'] ?? null];
    }
    if (!is_string($input['shipping_price_mode']) || !in_array($input['shipping_price_mode'], ['studio', 'included', 'separate', 'not_set'], true)) {
        throw new InvalidArgumentException('Choose how shipping is priced for this work.');
    }
    $mode = $input['shipping_price_mode'];
    $charge = null;
    if ($mode === 'separate') {
        $charge = shipping_pricing_amount($input['shipping_charge'] ?? '');
    }
    $note = $input['shipping_terms_note'] ?? '';
    if (!is_string($note) || !preg_match('//u', $note) || preg_match_all('/./us', $note) > 1000) {
        throw new InvalidArgumentException('Keep your shipping note within 1,000 characters.');
    }
    return ['mode' => $mode, 'charge_minor' => $charge, 'note' => trim($note) === '' ? null : trim($note)];
}

function shipping_pricing_amount(mixed $raw): int
{
    if (!is_string($raw) || trim($raw) === '') throw new InvalidArgumentException('Enter the shipping amount you want to charge, including 0 if applicable.');
    // Bound before integer conversion, rather than allowing float overflow.
    $digits = preg_replace('/[^0-9]/', '', $raw) ?? '';
    if (strlen($digits) > 12) throw new InvalidArgumentException('The shipping amount is too large.');
    return money_to_minor($raw);
}

/** Freeze terms for a new offer/sale; never look up current artwork terms later. */
function shipping_pricing_agreement(array $artwork, mixed $override, ?array $defaults = null): array
{
    $terms = artwork_shipping_pricing($artwork, $defaults);
    if (!is_string($override)) throw new InvalidArgumentException('Enter a valid shipping amount.');
    if (trim($override) !== '') {
        $terms['charge_minor'] = shipping_pricing_amount($override);
        $terms['mode'] = 'separate';
    }
    return $terms;
}

function shipping_pricing_line(array $terms, string $currency): string
{
    return match ($terms['mode']) {
        'included' => 'Shipping included',
        'separate' => 'Shipping ' . format_money((int) $terms['charge_minor'], $currency),
        default => 'Shipping not included',
    };
}

function render_shipping_pricing_summary(array $artwork, bool $compact = false): void
{
    $terms = artwork_shipping_pricing($artwork);
    $currency = (string) $artwork['currency_code'];
    ?><div class="shipping-pricing-summary">
      <div><?= h(shipping_pricing_line($terms, $currency)) ?></div>
      <?php if ($terms['mode'] === 'separate'): ?><div><strong>Artwork + shipping: <?= h(format_money((int) $artwork['price_minor'] + (int) $terms['charge_minor'], $currency)) ?></strong></div><?php endif ?>
      <?php if (!$compact && trim($terms['note']) !== ''): ?><p><?= nl2br(h($terms['note'])) ?></p><?php endif ?>
    </div><?php
}

function render_shipping_pricing_fields(array $artwork): void
{
    $mode = (string) ($artwork['shipping_price_mode'] ?? 'studio');
    $charge = isset($artwork['shipping_charge_minor']) ? number_format((int) $artwork['shipping_charge_minor'] / 100, 2, '.', '') : '';
    ?><section class="record-panel" data-shipping-pricing>
      <h2>Shipping price for the buyer</h2>
      <p>You decide what is included, what to charge and where your terms apply. This does not change your asking price or arrange delivery.</p>
      <div class="record-fields record-fields--two">
        <label>How shipping is priced <?= field_help('Use your studio setting, include shipping in this work’s asking price, or add the amount you choose. Museum.Studio does not calculate delivery costs or choose destinations.', 'Who decides the shipping price?') ?>
          <select name="shipping_price_mode">
            <?php foreach (['studio' => 'Use my studio setting', 'included' => 'Included in the asking price', 'separate' => 'Charged separately', 'not_set' => 'Not included, quote separately'] as $value => $label): ?><option value="<?= h($value) ?>"<?= $mode === $value ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach ?>
          </select>
        </label>
        <label data-shipping-charge>Shipping charged to the buyer <?= field_help('Only used when shipping is charged separately. This is added to the asking price, not taken from your private cost estimate.', 'When is this amount added?') ?>
          <input name="shipping_charge" value="<?= h($charge) ?>" inputmode="decimal" placeholder="Only when charged separately">
        </label>
      </div>
      <label>Shipping note for the buyer · optional <?= field_help('Examples you can adapt: “Shipping included within the US; contact me for other destinations.” “Shipping charged separately.” “Free studio collection by arrangement.” Buyers see your saved note beside shipping on the full artwork page and in lookbook details, not on compact gallery cards. New private offers and sale documents also keep a copy. Match your note to the price above; it does not change charges or limit destinations.', 'What can I write here?') ?>
        <textarea name="shipping_terms_note" rows="3" maxlength="1000" placeholder="Your shipping terms, in your own words"><?= h((string) ($artwork['shipping_terms_note'] ?? '')) ?></textarea>
      </label>
      <div class="record-keep-detail"><h3>Current saved buyer price</h3><p><?= h(format_money((int) $artwork['price_minor'], (string) $artwork['currency_code'])) ?> artwork price</p><?php render_shipping_pricing_summary($artwork); ?></div>
    </section><?php
}
