<?php
declare(strict_types=1);

// The commission journal (issue #693). Guards the wiring without a database:
// the private headers, the read-only page, the photo route, the one email
// thread design shared with Messages, translation-ready words.
// The behavior itself is checked in commission_journal_database_test.php.
$root = dirname(__DIR__);
$check = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); echo "PASS: {$message}\n"; };
$read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);
$journal = $read('public/app/commission_journal.php');
$page = $read('public/app/commission_page.php');
$threads = $read('public/app/message_threads.php');
$index = $read('public/studio/index.php');
$schema = $read('public/app/schema.php');
$css = $read('public/assets/commission-journal.css');
$core = $read('public/assets/app-core.js');
$dialog = $read('public/assets/destructive-alert-dialog.js');
$fn = static function (string $source, string $name): string {
    $start = strpos($source, 'function ' . $name . '(');
    if ($start === false) return '';
    $next = strpos($source, "\nfunction ", $start + 10);
    return substr($source, $start, $next === false ? null : $next - $start);
};

// The buyer's page: same link, read-only, private.
$render = $fn($journal, 'commission_journal_render_page');
$check(str_contains($index, "if (\$page === 'collector-commission') {\n    render_collector_commission();") && str_contains($page, "commission_journal_render_page();"), 'The buyer\'s existing link opens the journal, so links already emailed keep working');
$check(str_contains($render, "header('X-Robots-Tag: noindex, nofollow, noarchive');") && str_contains($render, '<meta name="robots" content="noindex,nofollow,noarchive">'), 'The journal is never indexed (header and meta)');
$check(str_contains($render, "header('Referrer-Policy: no-referrer');") && str_contains($render, '<meta name="referrer" content="no-referrer">'), 'The journal never sends a referrer (header and meta)');
$check(str_contains($render, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {") && strpos($render, 'http_response_code(405);') < strpos($render, 'db()'), 'Anything but GET or HEAD is refused before the database is touched');
$check(!str_contains($render, '$_POST') && !str_contains($render, 'verify_csrf') && !str_contains($render, '<form') && !str_contains($render, 'commission_add_message'), 'The journal has no write box and no POST handling');
$check(!str_contains($render, '<nav') && !str_contains($render, 'commission_steps(') && !str_contains($render, 'commission_state(') && !str_contains($render, 'format_money('), 'No navigation, progress line or payment state on the journal');
$check(!str_contains($page, 'Write to <?= h($artistName) ?>') && !str_contains($page, 'name="website"'), 'The old collector write box is gone');

// Photos: only through the buyer's link, never public, never cached publicly.
$route = $fn($journal, 'commission_journal_photo_route');
$check(str_contains($index, "if (\$page === 'commission-journal-photo') commission_journal_photo_route();"), 'Journal photos have their own route');
$check(str_contains($route, "header('X-Robots-Tag: noindex, nofollow, noarchive');") && str_contains($route, "header('Referrer-Policy: no-referrer');") && str_contains($route, "media_send_file((string) \$photo['storage_path'], false);"), 'Photo responses are private (Cache-Control private), noindex and no-referrer');
$check(str_contains($journal, "media_mac('commission-journal-photo-v1'") && str_contains($journal, 'hash_equals(commission_journal_photo_signature($photo), $key)') && str_contains($journal, 'WHERE t.public_token=:token AND p.id=:id'), 'A photo needs the buyer\'s token and its own signature');
$check(!str_contains($journal, 'public_path(') && str_contains($journal, 'reply_photos_prepare(') && !str_contains($journal, 'move_uploaded_file'), 'Photos go through the reply-photo route only: upright, 1600 px, WebP, private folder');
$check(str_contains($journal, "if (\$type === 'EXIF' || \$type === 'XMP ') return false;") && str_contains($journal, 'commission_journal_photo_is_clean((string) $photo[\'path\'])'), 'Every stored photo is proven free of location and camera data before it is kept');
$check(str_contains($journal, 'reply_photos_discard($stored);') && str_contains($journal, '$pdo->beginTransaction();') && str_contains($journal, '$pdo->rollBack();'), 'All photos are saved or none');

// Publishing: once, limits on the server, the email kept in the thread.
$publish = $fn($journal, 'commission_journal_publish');
$check(str_contains($publish, "preg_match('/^[a-f0-9]{32}\$/', \$publishKey)") && str_contains($schema, 'UNIQUE KEY uq_commission_journal_publish (studio_id, sale_id, publish_key)') && str_contains($publish, "(string) \$fault->getCode() === '23000'"), 'One update per one-time key, also when two presses arrive at once');
$check(str_contains($publish, 'mb_strlen($words) > COMMISSION_JOURNAL_WORDS_MAX') && str_contains($journal, 'const COMMISSION_JOURNAL_WORDS_MAX = 1000;') && str_contains($journal, 'const COMMISSION_JOURNAL_PHOTOS_MAX = 4;') && str_contains($publish, '> COMMISSION_JOURNAL_PHOTOS_MAX'), 'The 1,000 characters and 4 photos are enforced on the server');
$check(strpos($publish, '$pdo->commit();') < strpos($publish, 'commission_journal_email('), 'The update is published before the email, so a failed email never removes it');
$check(str_contains($fn($journal, 'commission_journal_email'), "if (commission_is_sample(\$sale)) return ['sample', 0];"), 'A sample commission never emails anyone');
$check(str_contains($fn($journal, 'commission_journal_email'), "'commission:' . (int) \$sale['id'], \$reply !== '' ? \$reply : (string) \$artistEmail, \$html, \$studioName, \$attachments)"), 'The email is from the studio, with the commission thread\'s reply address');
$check(str_contains($page, "} elseif (\$action === 'journal-publish') {") && str_contains($page, "} elseif (\$action === 'journal-delete') {") && str_contains($page, 'verify_csrf();'), 'Publish and Delete go through the commission page\'s protected form handler');

// Delete asks first, with the page's own words.
$check(str_contains($journal, 'data-destructive="delete"') && str_contains($journal, "t('commission_journal.delete.final', 'This cannot be undone.')") && str_contains($dialog, 'if (form?.dataset.alertTitle) return {'), 'Delete update asks first in the Museum confirmation, naming the update');

// One email thread design for Messages and commissions.
$check(str_contains($threads, 'function message_email_cards_html(array $cards, int $studioId): string') && str_contains($threads, 'return message_email_cards_html($cards, $studioId);') && str_contains($page, 'echo message_email_cards_html($cards, $studioId);'), 'Messages and the commission conversation use the same thread code');
$check(str_contains($threads, '<details class="msg-card"\' . ($index === $newest ? \' open\' : \'\') . \'>') && str_contains($threads, '<span class="msg-line-preview">'), 'The newest email is open; older ones fold to who, first words and date');
$check(!str_contains($page, 'cjob-bubble') && !str_contains($page, 'class="cjob-msg'), 'The chat bubbles are gone from the commission conversation');

// Database: additive and safe to run twice.
$start = strpos($schema, 'function apply_commission_journal_migration');
$migration = substr($schema, (int) $start, (int) strpos($schema, "\n}\n", (int) $start) - (int) $start);
$check($start !== false && str_contains($schema, "    apply_commission_journal_migration(\$pdo);\n") && substr_count($migration, 'CREATE TABLE IF NOT EXISTS') === 2 && substr_count($migration, 'ADD COLUMN IF NOT EXISTS') === 3 && !preg_match('/\b(DROP|TRUNCATE|RENAME|MODIFY|CHANGE)\b|DELETE FROM/i', $migration), 'The migration only adds two tables and three optional columns');
$check(str_contains($migration, "CHECK (layout IN ('side_by_side','stacked'))"), 'The layout is stored as a code');

// The look: light only, never cropped, the artist's own fonts.
$check(str_contains($journal, "if (in_array(\$settings['palette'] ?? 'white', ['charcoal', 'black'], true)) \$settings['palette'] = 'white';") && str_contains($journal, 'microsite_design_tokens($settings)'), 'A dark website design gives the journal its light version');
$check(!str_contains($css, 'object-fit') && str_contains($css, 'color-scheme:light') && str_contains($css, '.cj-row{display:flex;gap:16px') && str_contains($css, '.cj-footer{flex-direction:column;gap:6px}'), 'Photos are never cropped, rows stay side by side on phones, the footer stacks');

// Words: translation-ready, US spelling, no em dashes.
$check(substr_count($journal, "t('commission_journal.") >= 45, 'Visible words go through t()');
$check(!preg_match('/[\x{2014}\x{2013}]/u', $journal . $css) && !preg_match('/\b(colour|favourite|organis|cheque)/i', $journal), 'No em dashes, US spelling');
$check(str_contains($core, '[data-journal-form]') && str_contains($core, 'count.dataset.left'), 'The counter near the limit reads its words from the page');

echo "Commission journal contract passed.\n";
