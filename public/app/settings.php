<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

function studio_setting(int $studioId, string $key, mixed $default = null): mixed
{
    $query = db()->prepare('SELECT setting_value FROM studio_settings WHERE studio_id = :studio_id AND setting_key = :setting_key LIMIT 1');
    $query->execute(['studio_id' => $studioId, 'setting_key' => $key]);
    $value = $query->fetchColumn();
    if ($value === false) {
        return $default;
    }
    $decoded = json_decode((string) $value, true);
    return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
}

function save_studio_setting(PDO $pdo, int $studioId, string $key, mixed $value): void
{
    $statement = $pdo->prepare(
        'INSERT INTO studio_settings (studio_id, setting_key, setting_value, updated_at)
         VALUES (:studio_id, :setting_key, :setting_value, :updated_at)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)'
    );
    $statement->execute([
        'studio_id' => $studioId,
        'setting_key' => $key,
        'setting_value' => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'updated_at' => gmdate('Y-m-d H:i:s'),
    ]);
}

function handle_settings(array $user): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    verify_csrf();
    $section = (string) ($_POST['section'] ?? 'studio');
    $allowedSections = ['studio', 'regional', 'appearance', 'shipping', 'payments'];
    if (!in_array($section, $allowedSections, true)) {
        $section = 'studio';
    }

    $studioId = (int) $user['studio_id'];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($section === 'studio') {
            $name = trim((string) ($_POST['studio_name'] ?? ''));
            if ($name === '') {
                throw new InvalidArgumentException('Enter the studio name.');
            }
            $statement = $pdo->prepare('UPDATE studios SET name = :name, updated_at = :updated_at WHERE id = :id');
            $statement->execute(['name' => $name, 'updated_at' => gmdate('Y-m-d H:i:s'), 'id' => $studioId]);
            save_studio_setting($pdo, $studioId, 'public_artist_name', trim((string) ($_POST['public_artist_name'] ?? '')));
            save_studio_setting($pdo, $studioId, 'studio_email', trim((string) ($_POST['studio_email'] ?? '')));
        } elseif ($section === 'regional') {
            $country = strtoupper((string) ($_POST['country_code'] ?? 'US'));
            $currency = strtoupper((string) ($_POST['currency_code'] ?? 'USD'));
            if (!preg_match('/^[A-Z]{2}$/', $country) || !preg_match('/^[A-Z]{3}$/', $currency)) {
                throw new InvalidArgumentException('Country and currency codes are not valid.');
            }
            $statement = $pdo->prepare('UPDATE studios SET country_code = :country, currency_code = :currency, updated_at = :updated_at WHERE id = :id');
            $statement->execute(['country' => $country, 'currency' => $currency, 'updated_at' => gmdate('Y-m-d H:i:s'), 'id' => $studioId]);
            foreach (['measurement_unit', 'date_format', 'number_format', 'tax_label', 'tax_number'] as $key) {
                save_studio_setting($pdo, $studioId, $key, trim((string) ($_POST[$key] ?? '')));
            }
        } elseif ($section === 'appearance') {
            foreach (['heading_font', 'body_font', 'accent_color', 'button_style', 'gallery_columns', 'image_treatment', 'metadata_visibility'] as $key) {
                save_studio_setting($pdo, $studioId, $key, trim((string) ($_POST[$key] ?? '')));
            }
        } elseif ($section === 'shipping') {
            foreach (['shipping_origin', 'shipping_postal_code', 'shipping_destinations', 'default_carrier', 'insurance_rule', 'customs_note'] as $key) {
                save_studio_setting($pdo, $studioId, $key, trim((string) ($_POST[$key] ?? '')));
            }
            save_studio_setting($pdo, $studioId, 'quote_required', isset($_POST['quote_required']));
        } elseif ($section === 'payments') {
            $providers = array_values(array_intersect((array) ($_POST['payment_providers'] ?? []), ['PayPal']));
            save_studio_setting($pdo, $studioId, 'payment_providers', $providers);
            save_studio_setting($pdo, $studioId, 'selling_currency', strtoupper(trim((string) ($_POST['selling_currency'] ?? $user['currency_code']))));
        }
        $pdo->commit();
        audit_event('settings.updated', (int) $user['id'], $studioId, ['section' => $section]);
        flash('success', ucfirst($section) . ' settings saved.');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('error', $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Those settings could not be saved.');
    }
    redirect(url('settings', ['section' => $section]));
}

function render_settings(array $user, string $section): void
{
    $sections = [
        'studio' => 'Studio', 'regional' => 'Regional',
        'appearance' => 'Appearance', 'shipping' => 'Shipping', 'payments' => 'Getting paid',
    ];
    if (!isset($sections[$section])) {
        $section = 'studio';
    }
    $studioId = (int) $user['studio_id'];
    $value = static fn (string $key, mixed $default = ''): mixed => studio_setting($studioId, $key, $default);
    render_app_start($user, $sections[$section] . ' settings', 'settings');
    ?>
    <div class="page-heading settings-heading"><div><p class="eyebrow">SETTINGS</p><h1>Set up the studio.</h1><p>These choices control the working record and the public gallery.</p></div></div>
    <div class="settings-layout">
        <nav class="settings-nav" aria-label="Settings sections">
            <?php foreach ($sections as $key => $label): ?><a class="<?= $key === $section ? 'is-active' : '' ?>" href="<?= h(url('settings', ['section' => $key])) ?>"><?= h($label) ?></a><?php endforeach; ?>
        </nav>
        <form class="settings-card" method="post" action="<?= h(url('settings', ['section' => $section])) ?>">
            <?= csrf_field() ?><input type="hidden" name="section" value="<?= h($section) ?>">
            <?php if ($section === 'studio'): ?>
                <p class="eyebrow">STUDIO IDENTITY</p><h2>Studio details</h2><p class="settings-intro">The private account name and the artist name shown publicly can be different.</p>
                <label>Studio name<input name="studio_name" value="<?= h($user['studio_name']) ?>" required></label>
                <label>Public artist name<input name="public_artist_name" value="<?= h($value('public_artist_name', $user['display_name'])) ?>"></label>
                <label>Studio contact email<input type="email" name="studio_email" value="<?= h($value('studio_email', $user['email'])) ?>"></label>
            <?php elseif ($section === 'regional'): ?>
                <p class="eyebrow">REGIONAL SETTINGS</p><h2>Formats and selling currency</h2><p class="settings-intro">One selling currency per artist is supported at launch.</p>
                <div class="form-grid"><label>Country code<input name="country_code" maxlength="2" value="<?= h($user['country_code']) ?>"></label><label>Currency code<input name="currency_code" maxlength="3" value="<?= h($user['currency_code']) ?>"></label></div>
                <div class="form-grid"><label>Measurement unit<select name="measurement_unit"><option value="in"<?= $value('measurement_unit', 'in') === 'in' ? ' selected' : '' ?>>Inches</option><option value="cm"<?= $value('measurement_unit') === 'cm' ? ' selected' : '' ?>>Centimeters</option></select></label><label>Date format<select name="date_format"><option value="MM/DD/YYYY"<?= $value('date_format', 'MM/DD/YYYY') === 'MM/DD/YYYY' ? ' selected' : '' ?>>MM/DD/YYYY</option><option value="DD/MM/YYYY"<?= $value('date_format') === 'DD/MM/YYYY' ? ' selected' : '' ?>>DD/MM/YYYY</option></select></label></div>
                <label>Number format<select name="number_format"><option value="1,234.56"<?= $value('number_format', '1,234.56') === '1,234.56' ? ' selected' : '' ?>>1,234.56</option><option value="1.234,56"<?= $value('number_format') === '1.234,56' ? ' selected' : '' ?>>1.234,56</option></select></label>
                <div class="form-grid"><label>Tax label <span class="optional">Optional</span><input name="tax_label" value="<?= h($value('tax_label')) ?>" placeholder="VAT, GST, sales tax"></label><label>Tax/VAT number <span class="optional">Optional</span><input name="tax_number" value="<?= h($value('tax_number')) ?>"></label></div>
            <?php elseif ($section === 'appearance'): ?>
                <p class="eyebrow">APPEARANCE</p><h2>Public gallery style</h2><p class="settings-intro">These choices will be used by the gallery and artwork pages.</p>
                <div class="form-grid"><label>Heading font<select name="heading_font"><?php foreach (['Satoshi', 'Inter', 'Gambetta', 'System Sans'] as $option): ?><option<?= $value('heading_font', 'Satoshi') === $option ? ' selected' : '' ?>><?= h($option) ?></option><?php endforeach; ?></select></label><label>Body font<select name="body_font"><?php foreach (['Inter', 'Satoshi', 'Gambetta', 'System Sans'] as $option): ?><option<?= $value('body_font', 'Inter') === $option ? ' selected' : '' ?>><?= h($option) ?></option><?php endforeach; ?></select></label></div>
                <div class="form-grid"><label>Accent color<input name="accent_color" value="<?= h($value('accent_color', '#1a1a19')) ?>"></label><label>Button style<select name="button_style"><option<?= $value('button_style', 'Square') === 'Square' ? ' selected' : '' ?>>Square</option><option<?= $value('button_style') === 'Rounded' ? ' selected' : '' ?>>Rounded</option></select></label></div>
                <div class="form-grid"><label>Gallery columns<select name="gallery_columns"><?php foreach (['2', '3', '4'] as $option): ?><option<?= (string) $value('gallery_columns', '3') === $option ? ' selected' : '' ?>><?= h($option) ?></option><?php endforeach; ?></select></label><label>Image treatment<select name="image_treatment"><option<?= $value('image_treatment', 'Natural') === 'Natural' ? ' selected' : '' ?>>Natural</option><option<?= $value('image_treatment') === 'Uniform crop' ? ' selected' : '' ?>>Uniform crop</option></select></label></div>
                <label>Metadata visibility<select name="metadata_visibility"><option<?= $value('metadata_visibility', 'Title, year, dimensions, price') === 'Title, year, dimensions, price' ? ' selected' : '' ?>>Title, year, dimensions, price</option><option<?= $value('metadata_visibility') === 'Title and year only' ? ' selected' : '' ?>>Title and year only</option></select></label>
            <?php elseif ($section === 'shipping'): ?>
                <p class="eyebrow">SHIPPING</p><h2>Shipping rules</h2><p class="settings-intro">Set defaults. Packed measurements and weights remain attached to each artwork.</p>
                <div class="form-grid"><label>Ship-from city/country<input name="shipping_origin" value="<?= h($value('shipping_origin', '')) ?>"></label><label>Postal code<input name="shipping_postal_code" value="<?= h($value('shipping_postal_code')) ?>"></label></div>
                <label>Destinations<input name="shipping_destinations" value="<?= h($value('shipping_destinations', 'United States')) ?>" placeholder="United States, Canada, European Union"></label>
                <div class="form-grid"><label>Default carrier<input name="default_carrier" value="<?= h($value('default_carrier')) ?>" placeholder="UPS, FedEx, DHL"></label><label>Insurance rule<input name="insurance_rule" value="<?= h($value('insurance_rule', 'Fully insured')) ?>"></label></div>
                <label>Customs note <span class="optional">Optional</span><textarea name="customs_note" rows="3"><?= h($value('customs_note')) ?></textarea></label>
                <label class="check-row"><input type="checkbox" name="quote_required" value="1"<?= $value('quote_required', true) ? ' checked' : '' ?>><span>Require a manual quote when no safe automatic rate is available</span></label>
            <?php else: ?>
                <?php $providers = (array) $value('payment_providers', []); ?>
                <p class="eyebrow">GETTING PAID</p><h2>Payment providers</h2><p class="settings-intro">Launch support is planned for the major providers. Saving a provider here does not connect or charge an account.</p>
                <div class="provider-grid"><?php foreach (['PayPal'] as $provider): ?><label class="provider-card"><input type="checkbox" name="payment_providers[]" value="<?= h($provider) ?>"<?= in_array($provider, $providers, true) ? ' checked' : '' ?>><strong><?= h($provider) ?></strong><small>Not connected</small></label><?php endforeach; ?></div>
                <label>Selling currency<input name="selling_currency" maxlength="3" value="<?= h($value('selling_currency', $user['currency_code'])) ?>"></label>
            <?php endif; ?>
            <footer class="settings-actions"><button class="button button--primary" type="submit">Save settings</button></footer>
        </form>
    </div>
    <?php
    render_app_end();
}

function render_module_placeholder(array $user, string $module): void
{
    $details = [
        'contacts' => ['Contacts', 'Collector, gallery, press, and professional relationships will live here.', ['Contact records', 'Notes and follow-ups', 'Artwork interests']],
        'private-prices' => ['Private prices', 'Offer one collector a private price without changing the public artwork price.', ['Private offers', 'Expiry and status', 'Linked collector and artwork']],
        'sales' => ['Sales', 'Private prices, sales, payments, and balances will be managed here.', ['Sale records', 'Payment status', 'Receipts and balances']],
        'getting-paid' => ['Getting paid', 'Connect and monitor the payment providers you choose to offer.', ['Provider connections', 'Payment links', 'Payout status']],
        'lookbooks' => ['Lookbooks', 'Build selected artwork presentations as PDFs or private links.', ['Artwork selection and order', 'Password and expiry', 'PDF and private link']],
        'storefront' => ['Storefront', 'Control which reviewed artworks appear publicly and how collectors inquire or buy.', ['Availability', 'Public prices', 'Inquiry and checkout']],
        'support' => ['Support', 'Plain-language guidance for using Museum.Studio.', ['Getting started', 'Artwork and gallery help', 'Account and payment help']],
    ];
    [$title, $intro, $items] = $details[$module];
    render_app_start($user, $title, $module);
    ?><div class="page-heading"><div><p class="eyebrow"><?= h(strtoupper($title)) ?></p><h1><?= h($title) ?></h1><p><?= h($intro) ?></p></div></div>
    <section class="module-panel"><div><p class="eyebrow">DEVELOPMENT STATUS</p><h2>This section is connected and next in the build.</h2><p>It is intentionally not pretending to save data yet.</p></div><ul><?php foreach ($items as $item): ?><li><?= h($item) ?></li><?php endforeach; ?></ul></section><?php
    render_app_end();
}
