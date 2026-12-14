<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$record = (string) file_get_contents($root . '/public/app/record.php');
$artworks = (string) file_get_contents($root . '/public/app/artworks.php');
$settings = (string) file_get_contents($root . '/public/app/settings_approved.php');
$public = (string) file_get_contents($root . '/public/app/public_gallery.php');
$appearance = (string) file_get_contents($root . '/public/assets/appearance.css');

function contract(bool $condition, string $message): void
{
    if ($condition) return;
    fwrite(STDERR, "Artwork and Settings contract failed: {$message}\n");
    exit(1);
}

// Private drafts stay genuinely incomplete until the artist chooses to publish.
contract(str_contains($record, "\$priceMinor = \$priceRaw === '' ? 0 : money_to_minor(\$priceRaw);"), 'a blank draft price must remain savable');
contract(!str_contains($record, 'name="year_created" type="number" value="<?= h($artwork[\'year_created\']) ?>" required'), 'year must not become a draft save gate');
contract(!str_contains($record, 'name="height" value="<?= h(decimal_display($artwork[\'height\'])) ?>" required'), 'height must not become a draft save gate');
contract(!str_contains($record, 'name="width" value="<?= h(decimal_display($artwork[\'width\'])) ?>" required'), 'width must not become a draft save gate');
contract(str_contains($record, 'function record_publish_missing(array $artwork): array'), 'publishing must keep one authoritative readiness gate');
contract(str_contains($record, 'function record_clean_slug('), 'public artwork slugs must keep their sanitizer and uniqueness helper');

// Image files and database rows must not be allowed to drift apart.
contract(str_contains($record, 'copy($source,$target)'), 'duplicated artworks need independent physical image files');
contract(str_contains($record, '$storedFiles = [];'), 'failed image uploads need physical file cleanup');
contract(str_contains($record, 'Take this work off your site before removing its last image.'), 'a published work cannot lose its last public image');
contract(str_contains($artworks, 'SELECT COUNT(*) FROM artwork_images WHERE storage_path=:path'), 'legacy shared image paths need delete protection');

// Settings must not quietly insert personal data or promise inactive systems.
contract(!str_contains($settings, 'https://example.com'), 'subscriber Website settings must not contain a personal site default');
contract(!str_contains($settings, 'Los Angeles, California, US'), 'subscriber Shipping settings must not contain a personal origin');
contract(!str_contains($settings, "shipping_destinations','My country and abroad'"), 'shipping destinations must not be silently preselected');
contract(!str_contains($settings, "signature_required',true"), 'delivery signature must be opt in');
contract(!str_contains($settings, 'Same as my website'), 'unconnected automatic website matching must not appear as a working font choice');
// Email is live through Resend as of 2026-08-18, so a fixed sentence saying
// nothing is sent would now be the false claim. What must hold is that the
// card branches on whether a provider is actually connected, and still tells
// the truth in the unconnected state.
$mail = file_get_contents($root . '/public/app/mail.php');
contract(str_contains($settings, 'mail_notification_preferences_summary()') && str_contains($mail, 'if (!mail_configured())'), 'email preferences must state delivery honestly based on whether a provider is connected');
contract(str_contains($mail, 'so notification emails cannot be sent. Ask your web host to turn on email sending for your site.'), 'the unconnected state must still say plainly that nothing is sent');

// Every saved Appearance control must reach collector-facing output.
foreach (['gallery-columns','gallery-row-gap','gallery-column-gap','gallery-max-width','gallery-image-ratio','gallery-image-fit','gallery-heading','gallery-body','gallery-text','gallery-link','gallery-background'] as $token) {
    contract(str_contains($public, '--' . $token), 'public output is missing Appearance variable ' . $token);
}
contract(str_contains($appearance, 'repeat(var(--gallery-columns)'), 'gallery column setting must control layout');
contract(str_contains($appearance, 'max-width:var(--gallery-max-width)'), 'maximum width must control public pages');
contract(str_contains($appearance, 'font-family:var(--gallery-heading)'), 'heading font must control public headings');
contract(str_contains($appearance, 'object-fit:var(--gallery-image-fit)'), 'image fit must control public artwork images');
contract(str_contains($appearance, '.gallery-align-centred'), 'alignment setting must have a public style');
contract(str_contains($appearance, '.gallery-button-outlined') && str_contains($appearance, '.gallery-button-text'), 'button style choices must have public styles');

// Shipping language must remain truthful after navigation.
contract(!str_contains($public, "studio_setting(\$id,'website_url','#')"), 'an empty website address must not render a dead link');
contract(str_contains($public, 'render_shipping_pricing_summary($art)'), 'public artwork shipping copy must use the tested subscriber-default and artwork-override renderer');
contract(!str_contains($public, 'Shipping included anywhere in the US'), 'Lookbooks must not invent a US-wide shipping promise');
contract(!str_contains($public, 'Shipping calculated at checkout</p>'), 'Lookbooks must not promise checkout when it may not exist');

contract(str_contains($record,'name="catalog_caption" maxlength="250"'), 'captions must stay within the owner-approved 250 characters');
contract(str_contains($record,'name="public_description" maxlength="1000"'), 'descriptions must stay within the owner-approved 1000 characters');
contract(!str_contains($record,'Keep it under 240 characters'), 'caption guidance must match the supported field capacity');
echo "Artwork record and Settings contract passed.\n";
