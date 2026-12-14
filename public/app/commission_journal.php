<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__ . '/reply_photos.php';
require_once __DIR__ . '/mail_card.php';

/**
 * The commission journal (approved 16 October 2026:
 * "make SURE that you build it like Apple would in the backend").
 *
 * - The buyer's private page at their existing link,
 *   ?page=collector-commission&token={48 hex}. Updates newest first, each a
 *   date, up to 1,000 characters of plain words and up to 4 photos. It only
 *   shows: nothing on it can be posted or changed.
 * - The artist adds an update on the commission in Studio: words, photos and
 *   one of two layouts. Publish puts it on the journal and emails the buyer;
 *   that email is kept in the commission's email thread like any other.
 * - Photos are the reply photos: turned upright, resized to 1600 px on the
 *   long side and re-encoded as WebP, which leaves location and camera data
 *   behind. They live in the private media folder and are served only through
 *   the buyer's link with a signature per photo. The artist's originals are
 *   never kept or sent.
 * - Publishing is safe to repeat: each form carries a one-time key and the
 *   database keeps one update per key, so a double click, a retry or the back
 *   button makes one update and one email. Photos are saved all or none.
 */

const COMMISSION_JOURNAL_WORDS_MAX = 1000;
const COMMISSION_JOURNAL_PHOTOS_MAX = 4;
const COMMISSION_JOURNAL_LAYOUTS = ['side_by_side', 'stacked'];
/** How much of the words the email shows before "See the update". */
const COMMISSION_JOURNAL_EMAIL_EXCERPT = 280;

function commission_journal_layout_label(string $layout): string
{
    return $layout === 'stacked'
        ? t('commission_journal.layout.stacked', 'One under another')
        : t('commission_journal.layout.side_by_side', 'Side by side');
}

/** The words as they are kept: plain text, line breaks only, no invisible control characters. */
function commission_journal_clean_words(string $raw): string
{
    $words = str_replace(["\r\n", "\r"], "\n", $raw);
    $words = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $words);
    return trim($words);
}

/** A fresh one-time key for one Add an update form. */
function commission_journal_new_key(): string
{
    return bin2hex(random_bytes(16));
}

/* ---------- Reading ---------- */

/** The published updates of one commission, newest first, each with its photos in order. */
function commission_journal_entries(int $studioId, int $saleId): array
{
    try {
        $query = db()->prepare('SELECT id,sale_id,body,layout,email_status,message_id,created_at FROM commission_journal_entries WHERE studio_id=:studio_id AND sale_id=:sale_id ORDER BY created_at DESC,id DESC');
        $query->execute(['studio_id' => $studioId, 'sale_id' => $saleId]);
        $entries = $query->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return [];
    }
    $photos = commission_journal_photos_for($studioId, array_column($entries, 'id'));
    foreach ($entries as &$entry) $entry['photos'] = $photos[(int) $entry['id']] ?? [];
    unset($entry);
    return $entries;
}

/** Photos by update id. */
function commission_journal_photos_for(int $studioId, array $entryIds): array
{
    $entryIds = array_values(array_filter(array_map('intval', $entryIds), static fn (int $id): bool => $id > 0));
    if (!$entryIds) return [];
    $query = db()->prepare('SELECT id,entry_id,sort_order,storage_path,pixel_width,pixel_height,created_at FROM commission_journal_photos WHERE studio_id=? AND entry_id IN (' . implode(',', array_fill(0, count($entryIds), '?')) . ') ORDER BY entry_id,sort_order,id');
    $query->execute(array_merge([$studioId], $entryIds));
    $byEntry = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $photo) $byEntry[(int) $photo['entry_id']][] = $photo;
    return $byEntry;
}

/** Updates by the conversation line of the email that announced them, for the thread. */
function commission_journal_entries_by_message(int $studioId, int $saleId): array
{
    $byMessage = [];
    foreach (commission_journal_entries($studioId, $saleId) as $entry) {
        if ((int) $entry['message_id'] > 0) $byMessage[(int) $entry['message_id']] = $entry;
    }
    return $byMessage;
}

/* ---------- The photo address: the buyer's link, plus a signature per photo ---------- */

function commission_journal_photo_signature(array $photo): string
{
    reply_photos_media();
    return media_mac('commission-journal-photo-v1', (int) $photo['id'] . '|' . (string) $photo['created_at'] . '|' . (string) $photo['storage_path']);
}

function commission_journal_photo_url(string $token, array $photo): string
{
    return url('commission-journal-photo', ['token' => $token, 'id' => (int) $photo['id'], 'key' => commission_journal_photo_signature($photo)]);
}

/**
 * ?page=commission-journal-photo&token=&id=&key=. Only with the buyer's own link
 * and the photo's own signature, only for a studio whose plan has Commissions.
 * Never cached publicly, never indexed, never sends a referrer. Everyone else
 * gets "not found".
 */
function commission_journal_photo_route(): never
{
    reply_photos_media();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Referrer-Policy: no-referrer');
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) media_route_not_found();
    $token = strtolower(trim((string) ($_GET['token'] ?? '')));
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $key = trim((string) ($_GET['key'] ?? ''));
    if (!preg_match('/^[a-f0-9]{48}$/', $token) || !$id || $key === '') media_route_not_found();
    $photo = commission_journal_photo_for_link($token, (int) $id, $key);
    if ($photo === null) media_route_not_found();
    media_send_file((string) $photo['storage_path'], false);
}

/** The photo, only when the link, the photo and its signature all belong together. */
function commission_journal_photo_for_link(string $token, int $photoId, string $key): ?array
{
    $query = db()->prepare('SELECT p.id,p.studio_id,p.storage_path,p.created_at FROM commission_threads t
        JOIN commission_journal_entries e ON e.studio_id=t.studio_id AND e.sale_id=t.sale_id
        JOIN commission_journal_photos p ON p.entry_id=e.id AND p.studio_id=e.studio_id
        WHERE t.public_token=:token AND p.id=:id LIMIT 1');
    $query->execute(['token' => $token, 'id' => $photoId]);
    $photo = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($photo)) return null;
    return hash_equals(commission_journal_photo_signature($photo), $key) ? $photo : null;
}

/* ---------- Publishing ---------- */

/**
 * True when a stored WebP carries no metadata block: no EXIF (location, camera)
 * and no XMP. GD never writes them; this proves it for every photo, every time.
 */
function commission_journal_photo_is_clean(string $storagePath): bool
{
    reply_photos_media();
    try { $bytes = (string) @file_get_contents(media_absolute_path($storagePath)); } catch (Throwable) { return false; }
    if (strlen($bytes) < 20 || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') return false;
    for ($offset = 12; $offset + 8 <= strlen($bytes);) {
        $type = substr($bytes, $offset, 4);
        $size = (int) unpack('V', substr($bytes, $offset + 4, 4))[1];
        if ($type === 'EXIF' || $type === 'XMP ') return false;
        if ($type === 'VP8X' && $size >= 1 && (ord($bytes[$offset + 8]) & 0x0C) !== 0) return false;
        $offset += 8 + $size + ($size % 2);
    }
    return true;
}

/**
 * Puts one update on the journal and tells the buyer by email.
 * Returns ['entry_id' => int, 'status' => email status, 'duplicate' => bool].
 * Refuses with one plain line (InvalidArgumentException) before anything is kept.
 */
function commission_journal_publish(int $studioId, array $sale, array $thread, string $rawWords, string $layout, string $publishKey, array $chosen): array
{
    $saleId = (int) $sale['id'];
    if (!preg_match('/^[a-f0-9]{32}$/', $publishKey)) throw new InvalidArgumentException(t('commission_journal.expired', 'This form is out of date. Open the commission again and publish from there.'));
    if (!in_array($layout, COMMISSION_JOURNAL_LAYOUTS, true)) throw new InvalidArgumentException(t('commission_journal.layout_unknown', 'Choose Side by side or One under another.'));
    $words = commission_journal_clean_words($rawWords);
    if (mb_strlen($words) > COMMISSION_JOURNAL_WORDS_MAX) throw new InvalidArgumentException(t('commission_journal.too_long', 'Keep an update to {max} characters. This one has {count}.', ['max' => number_format(COMMISSION_JOURNAL_WORDS_MAX), 'count' => number_format(mb_strlen($words))]));
    $files = (array) ($chosen['files'] ?? []);
    $work = array_values(array_unique(array_map('intval', (array) ($chosen['work'] ?? []))));
    if (count($files) + count($work) > COMMISSION_JOURNAL_PHOTOS_MAX) throw new InvalidArgumentException(t('commission_journal.too_many', 'Add up to {max} photos to one update.', ['max' => COMMISSION_JOURNAL_PHOTOS_MAX]));
    if ($words === '' && !$files && !$work) throw new InvalidArgumentException(t('commission_journal.empty', 'Write a few words or add a photo first.'));

    // The same form sent again (a double click, a retry, the back button): one update, one email.
    $existing = commission_journal_entry_by_key($studioId, $saleId, $publishKey);
    if ($existing !== null) return ['entry_id' => (int) $existing['id'], 'status' => (string) ($existing['email_status'] ?? ''), 'duplicate' => true];

    // Every photo is resized and saved before anything is kept; one that fails removes them all.
    $stored = reply_photos_prepare($studioId, (int) $sale['artwork_id'], ['files' => $files, 'work' => $work]);
    foreach ($stored as $photo) {
        if (!commission_journal_photo_is_clean((string) $photo['path'])) {
            reply_photos_discard($stored);
            throw new RuntimeException('A journal photo kept metadata after re-encoding.');
        }
    }
    $pdo = db();
    $now = gmdate('Y-m-d H:i:s');
    try {
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO commission_journal_entries (studio_id,sale_id,body,layout,publish_key,created_at) VALUES (:studio_id,:sale_id,:body,:layout,:publish_key,:created_at)')
            ->execute(['studio_id' => $studioId, 'sale_id' => $saleId, 'body' => $words, 'layout' => $layout, 'publish_key' => $publishKey, 'created_at' => $now]);
        $entryId = (int) $pdo->lastInsertId();
        $insert = $pdo->prepare('INSERT INTO commission_journal_photos (studio_id,entry_id,sort_order,storage_path,pixel_width,pixel_height,size_bytes,created_at) VALUES (:studio_id,:entry_id,:sort_order,:storage_path,:pixel_width,:pixel_height,:size_bytes,:created_at)');
        foreach (array_values($stored) as $order => $photo) {
            $insert->execute(['studio_id' => $studioId, 'entry_id' => $entryId, 'sort_order' => $order, 'storage_path' => (string) $photo['path'],
                'pixel_width' => (int) $photo['width'], 'pixel_height' => (int) $photo['height'], 'size_bytes' => (int) $photo['size'], 'created_at' => $now]);
        }
        $pdo->commit();
    } catch (Throwable $fault) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        reply_photos_discard($stored);
        // Two of the same form at the same moment: the other one published it.
        $existing = $fault instanceof PDOException && (string) $fault->getCode() === '23000' ? commission_journal_entry_by_key($studioId, $saleId, $publishKey) : null;
        if ($existing !== null) return ['entry_id' => (int) $existing['id'], 'status' => (string) ($existing['email_status'] ?? ''), 'duplicate' => true];
        throw $fault;
    }

    // The update is published. The email is the delivery; if it fails, the update stays and the artist is told.
    $status = 'failed';
    $lineId = 0;
    try {
        [$status, $lineId] = commission_journal_email($sale, $thread, $entryId, $words, $stored, $studioId);
    } catch (Throwable $fault) {
        error_log('Commission journal email error: ' . $fault->getMessage());
    }
    $pdo->prepare('UPDATE commission_journal_entries SET email_status=:status,message_id=:message_id WHERE id=:id AND studio_id=:studio_id')
        ->execute(['status' => $status, 'message_id' => $lineId > 0 ? $lineId : null, 'id' => $entryId, 'studio_id' => $studioId]);
    db()->prepare('UPDATE commission_threads SET updated_at=:now WHERE id=:id')->execute(['now' => $now, 'id' => (int) $thread['id']]);
    return ['entry_id' => $entryId, 'status' => $status, 'duplicate' => false];
}

function commission_journal_entry_by_key(int $studioId, int $saleId, string $publishKey): ?array
{
    $query = db()->prepare('SELECT id,email_status FROM commission_journal_entries WHERE studio_id=:studio_id AND sale_id=:sale_id AND publish_key=:publish_key');
    $query->execute(['studio_id' => $studioId, 'sale_id' => $saleId, 'publish_key' => $publishKey]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/** Deletes one update and its photo files. True when there was one to delete. */
function commission_journal_delete(int $studioId, int $saleId, int $entryId): bool
{
    $photos = commission_journal_photos_for($studioId, [$entryId]);
    $delete = db()->prepare('DELETE FROM commission_journal_entries WHERE id=:id AND studio_id=:studio_id AND sale_id=:sale_id');
    $delete->execute(['id' => $entryId, 'studio_id' => $studioId, 'sale_id' => $saleId]);
    if ($delete->rowCount() < 1) return false;
    reply_photos_discard(array_map(static fn (array $photo): array => ['path' => (string) $photo['storage_path']], $photos[$entryId] ?? []));
    return true;
}

/* ---------- The email to the buyer ---------- */

/** The start of the words, cut between words. */
function commission_journal_excerpt(string $words, int $max = COMMISSION_JOURNAL_EMAIL_EXCERPT): string
{
    $words = trim($words);
    if (mb_strlen($words) <= $max) return $words;
    $cut = mb_substr($words, 0, $max);
    $space = mb_strrpos($cut, ' ');
    return rtrim($space !== false && $space > $max * 0.6 ? mb_substr($cut, 0, $space) : $cut, " \n,.;:") . '…';
}

/**
 * The email's subject, plain text and HTML. Values: artist, studio, title,
 * buyer, words, link, and photo_src (a cid: address, or '' without a photo)
 * with photo_width and photo_height. Words are escaped; nothing else is added.
 */
function commission_journal_email_content(array $v): array
{
    $esc = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $first = trim((string) strtok(trim((string) ($v['buyer'] ?? '')), ' '));
    $hello = $first !== '' ? t('commission_journal.email.hello', 'Hi {name},', ['name' => $first]) : t('commission_journal.email.hello_plain', 'Hello,');
    $title = (string) ($v['title'] ?? '');
    $artist = (string) ($v['artist'] ?? '');
    $studio = (string) ($v['studio'] ?? $artist);
    $link = (string) ($v['link'] ?? '');
    $excerpt = commission_journal_excerpt((string) ($v['words'] ?? ''));
    $subject = t('commission_journal.email.subject', 'New update on your commission · {title}', ['title' => $title]);
    $intro = t('commission_journal.email.intro', '{artist} added a new update on {title}.', ['artist' => $artist, 'title' => $title]);
    $button = t('commission_journal.email.button', 'See the update');
    $reply = t('commission_journal.email.reply', 'Reply to this email to write to {artist}.', ['artist' => $artist]);
    $text = $hello . "\n\n" . $intro . "\n\n" . ($excerpt !== '' ? $excerpt . "\n\n" : '') . $button . ': ' . $link . "\n\n" . $reply . "\n\n" . $studio;

    $photo = '';
    if ((string) ($v['photo_src'] ?? '') !== '') {
        $width = min(520, max(1, (int) ($v['photo_width'] ?? 520)));
        $height = (int) round($width * max(1, (int) ($v['photo_height'] ?? 1)) / max(1, (int) ($v['photo_width'] ?? 1)));
        $photo = '<tr><td style="padding:0 0 24px"><img src="' . $esc((string) $v['photo_src']) . '" width="' . $width . '" height="' . $height . '" alt="" style="display:block;width:100%;max-width:520px;height:auto;border:0"></td></tr>';
    }
    $html = mail_light_card_html($subject, $studio, [
        ['text' => $hello, 'gap' => 6],
        ['text' => $intro, 'gap' => 22],
        ['html' => $photo],
        ['text' => $excerpt, 'gap' => 26, 'serif' => true],
    ], $link, $button, $reply);
    return [$subject, $text, $html];
}

/**
 * Emails the buyer about one update from the studio, with the commission
 * thread's own reply address, and keeps that email in the thread.
 * Returns [status, thread line id]. A sample commission never emails anyone.
 */
function commission_journal_email(array $sale, array $thread, int $entryId, string $words, array $stored, int $studioId): array
{
    $to = trim((string) ($sale['contact_email'] ?? ''));
    if (commission_is_sample($sale)) return ['sample', 0];
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return ['skipped', 0];
    [$artistEmail, $artistName] = studio_notification_recipient($studioId);
    $studioRow = db()->prepare('SELECT name FROM studios WHERE id=:id');
    $studioRow->execute(['id' => $studioId]);
    $studioName = (string) ($studioRow->fetchColumn() ?: $artistName);
    $link = commission_collector_url($thread) . '#update-' . $entryId;
    // The first photo goes inside the email as a JPG (Outlook on Windows cannot show WebP).
    $attachments = $stored ? reply_photos_email_attachments([array_values($stored)[0]]) : [];
    [$subject, $text, $html] = commission_journal_email_content([
        'artist' => $artistName, 'studio' => $studioName, 'title' => (string) $sale['title'], 'buyer' => (string) ($sale['contact_name'] ?? ''),
        'words' => $words, 'link' => $link,
        'photo_src' => $attachments ? 'cid:' . (string) $attachments[0]['content_id'] : '', 'photo_width' => $attachments[0]['width'] ?? 0, 'photo_height' => $attachments[0]['height'] ?? 0,
    ]);
    $reply = commission_reply_address($thread);
    $status = send_email($studioId, $to, (string) ($sale['contact_name'] ?? ''), $subject, $text, 'commission:' . (int) $sale['id'], $reply !== '' ? $reply : (string) $artistEmail, $html, $studioName, $attachments);
    $lineId = commission_add_message($studioId, (int) $sale['id'], 'artist', $text, '', 'journal', $subject, $status);
    return [$status, $lineId];
}

/** The one plain line after Publish. */
function commission_journal_flash(string $status, bool $duplicate, string $name): array
{
    $who = $name !== '' ? $name : t('commission_journal.your_collector', 'your collector');
    if ($duplicate) return ['success', t('commission_journal.flash.duplicate', 'This update was already published. It was not published or emailed twice.')];
    return match ($status) {
        'sent' => ['success', t('commission_journal.flash.sent', 'Published. {name} got an email with a link to it.', ['name' => $who])],
        'sample' => ['success', t('commission_journal.flash.sample', 'Published. This is a sample commission, so no email was sent.')],
        'skipped' => ['error', t('commission_journal.flash.skipped', 'Published, but {name} was not told: there is no email address for them. Add one under People, or copy their link and send it yourself.', ['name' => $who])],
        'not_configured' => ['error', t('commission_journal.flash.not_configured', 'Published, but {name} was not told: email sending is not connected yet. Copy their link and send it yourself.', ['name' => $who])],
        default => ['error', t('commission_journal.flash.failed', 'Published, but {name} was not told: the email could not be sent. Copy their link and send it yourself.', ['name' => $who])],
    };
}

/** The quiet line under a published update in Studio. */
function commission_journal_status_line(string $status, string $name): string
{
    return match ($status) {
        'sent' => t('commission_journal.status.sent', 'Emailed to {name}', ['name' => $name]),
        'sample' => t('commission_journal.status.sample', 'Sample, not emailed'),
        '' => '',
        default => t('commission_journal.status.not_told', '{name} was not told by email', ['name' => $name]),
    };
}

/* ---------- The photos, as the journal lays them out ---------- */

/**
 * Side by side: rows of two, equal height, each photo its own shape (each
 * figure grows by its width over its height). A third photo alone is full width.
 * One under another: each photo full width. Never cropped.
 */
function commission_journal_photos_html(array $photos, string $layout, callable $src, string $alt): string
{
    if (!$photos) return '';
    $img = static function (array $photo, int $number) use ($src, $alt): string {
        return '<img src="' . h($src($photo)) . '" width="' . (int) $photo['pixel_width'] . '" height="' . (int) $photo['pixel_height'] . '" loading="lazy" decoding="async" alt="' . h(t('commission_journal.photo_alt', '{title}, photo {number}', ['title' => $alt, 'number' => $number])) . '">';
    };
    if ($layout === 'stacked') {
        $html = '<div class="cj-stack">';
        foreach (array_values($photos) as $index => $photo) $html .= $img($photo, $index + 1);
        return $html . '</div>';
    }
    $html = '<div class="cj-gallery">';
    foreach (array_chunk(array_values($photos), 2) as $rowIndex => $row) {
        $html .= '<div class="cj-row">';
        foreach ($row as $index => $photo) {
            $ratio = max(1, (int) $photo['pixel_width']) / max(1, (int) $photo['pixel_height']);
            $html .= '<figure style="flex:' . number_format($ratio, 4, '.', '') . '">' . $img($photo, $rowIndex * 2 + $index + 1) . '</figure>';
        }
        $html .= '</div>';
    }
    return $html . '</div>';
}

/** The words: paragraphs at blank lines, line breaks kept. Plain text only. */
function commission_journal_words_html(string $words): string
{
    $html = '';
    foreach (preg_split('/\n{2,}/', trim($words)) ?: [] as $paragraph) {
        if (trim($paragraph) !== '') $html .= '<p>' . nl2br(h(trim($paragraph)), false) . '</p>';
    }
    return $html;
}

/* ---------- In Studio: Add an update, and what is published ---------- */

/** The Add an update box and the published updates under it, on the artist's commission page. */
function commission_journal_section(int $studioId, array $sale, array $thread): string
{
    $saleId = (int) $sale['id'];
    $name = (string) ($sale['contact_name'] ?: t('commission_journal.your_collector', 'your collector'));
    $journalUrl = url('collector-commission', ['token' => (string) $thread['public_token']]);
    $entries = commission_journal_entries($studioId, $saleId);
    $action = h(url('commission', ['id' => $saleId]) . '#journal');
    $html = '<section class="module-card cjob-journal" id="journal"><h2>' . h(t('commission_journal.add', 'Add an update')) . '</h2>'
        . '<p class="cjob-note">' . h(t('commission_journal.note', '{name} sees it on their private journal page and gets an email with a link to it.', ['name' => $name])) . '</p>';
    $html .= '<form class="cjob-journal-form" method="post" enctype="multipart/form-data" action="' . $action . '" data-journal-form>' . csrf_field()
        . '<input type="hidden" name="commission_action" value="journal-publish"><input type="hidden" name="journal_key" value="' . h(commission_journal_new_key()) . '">'
        . '<label class="visually-hidden" for="cjob-journal-words">' . h(t('commission_journal.words', 'Words')) . '</label>'
        . '<textarea id="cjob-journal-words" name="journal_words" rows="5" maxlength="' . COMMISSION_JOURNAL_WORDS_MAX . '" placeholder="' . h(t('commission_journal.placeholder', 'What happened in the studio')) . '" data-journal-words></textarea>'
        . '<p class="cjob-journal-count" data-journal-count data-max="' . COMMISSION_JOURNAL_WORDS_MAX . '" data-near="' . (COMMISSION_JOURNAL_WORDS_MAX - 200) . '" data-left="' . h(t('commission_journal.left', '{count} characters left')) . '" data-left-one="' . h(t('commission_journal.left_one', '1 character left')) . '" aria-live="polite" hidden></p>'
        . reply_photos_picker($studioId, (int) $sale['artwork_id'])
        . '<div class="cjob-journal-row">'
        . '<fieldset class="cjob-segmented"><legend class="visually-hidden">' . h(t('commission_journal.layout', 'How the photos are laid out')) . '</legend>';
    foreach (COMMISSION_JOURNAL_LAYOUTS as $code) {
        $html .= '<label><input type="radio" name="journal_layout" value="' . h($code) . '"' . ($code === 'side_by_side' ? ' checked' : '') . '><span>' . h(commission_journal_layout_label($code)) . '</span></label>';
    }
    $html .= '</fieldset>'
        . '<span class="cjob-journal-send">' . reply_photos_button() . '<button class="button button--primary" type="submit" data-journal-publish>' . h(t('commission_journal.publish', 'Publish')) . '</button></span>'
        . '</div></form>';
    if (!$entries) {
        $html .= '<p class="cjob-journal-none">' . h(t('commission_journal.none', 'Nothing is published yet. {name}\'s journal shows a quiet line until the first update.', ['name' => $name])) . '</p>';
        return $html . '</section>';
    }
    $html .= '<h3 class="cjob-journal-title">' . h(t('commission_journal.published', 'Published')) . '</h3><ol class="cjob-journal-list">';
    foreach ($entries as $entry) {
        $id = (int) $entry['id'];
        $date = studio_format_date('F j, Y', (string) $entry['created_at'], $studioId);
        $count = count($entry['photos']);
        $words = (string) $entry['body'];
        $preview = $words !== '' ? commission_journal_excerpt($words, 140) : t('commission_journal.photos_only', 'Photos only');
        $facts = array_filter([
            $count === 1 ? t('commission_journal.one_photo', '1 photo') : ($count > 1 ? t('commission_journal.photos', '{count} photos', ['count' => $count]) : ''),
            $count > 1 ? commission_journal_layout_label((string) $entry['layout']) : '',
            commission_journal_status_line((string) ($entry['email_status'] ?? ''), $name),
        ]);
        $thumbs = '';
        foreach (array_slice($entry['photos'], 0, 4) as $photo) $thumbs .= '<img src="' . h(commission_journal_photo_url((string) $thread['public_token'], $photo)) . '" alt="" loading="lazy">';
        $named = t('commission_journal.delete.named', 'the update from {date}', ['date' => $date]);
        $html .= '<li class="cjob-journal-item">'
            . ($thumbs !== '' ? '<span class="cjob-journal-thumbs">' . $thumbs . '</span>' : '')
            . '<div class="cjob-journal-text"><time>' . h($date) . '</time><p>' . h($preview) . '</p>' . ($facts ? '<small>' . h(implode(' · ', $facts)) . '</small>' : '') . '</div>'
            . '<details class="ui-menu sale-more"><summary class="ui-more-button" aria-label="' . h(t('commission_journal.more', 'More for this update')) . '"><span aria-hidden="true">•••</span></summary><div class="ui-menu-panel">'
            . '<a class="ui-menu-item" target="_blank" rel="noopener" href="' . h($journalUrl . '#update-' . $id) . '">' . h(t('commission_journal.see', 'See the journal')) . '</a>'
            . '<button class="ui-menu-item ui-menu-item--danger" type="submit" form="journal-delete-' . $id . '">' . h(t('commission_journal.delete', 'Delete update')) . '</button>'
            . '</div></details>'
            . ('<form id="journal-delete-' . $id . '" method="post" action="' . $action . '" data-destructive="delete"'
                . ' data-alert-title="' . h(t('commission_journal.delete.title', 'Delete the update from {date}?', ['date' => $date])) . '"'
                . ' data-alert-description="' . h(t('commission_journal.delete.body', 'You are about to delete {item}. It disappears from {name}\'s journal page, with its photos. The email {name} already got is not taken back.', ['item' => $named, 'name' => $name]) . "\n" . t('commission_journal.delete.final', 'This cannot be undone.')) . '"'
                . ' data-alert-action="' . h(t('commission_journal.delete', 'Delete update')) . '" hidden>' . csrf_field()
                . '<input type="hidden" name="commission_action" value="journal-delete"><input type="hidden" name="journal_entry_id" value="' . $id . '"></form>')
            . '</li>';
    }
    return $html . '</ol></section>';
}

/* ---------- The buyer's journal page ---------- */

/** The artist's own website look, in its light version, plus the names and address for the header and footer. */
function commission_journal_design(int $studioId): array
{
    $settings = [];
    $address = '';
    try {
        if (function_exists('microsite_get')) {
            $site = microsite_get(db(), $studioId);
            if (is_array($site)) {
                $settings = (array) (($site['published'] ?? null)['settings'] ?? ($site['draft']['settings'] ?? []));
                if (!empty($site['is_online']) && $site['published'] !== null && function_exists('microsite_install_host')) $address = microsite_install_host();
            }
        }
    } catch (Throwable $fault) {
        error_log('Commission journal design: ' . $fault->getMessage());
    }
    // Light or white only: a dark website design gives its light version here.
    if (in_array($settings['palette'] ?? 'white', ['charcoal', 'black'], true)) $settings['palette'] = 'white';
    $style = '';
    $fonts = '';
    if (function_exists('microsite_design_tokens')) {
        $tokens = microsite_design_tokens($settings);
        $keep = ['--gallery-heading', '--gallery-body', '--artist-name-font', '--gallery-text', '--gallery-background', '--gallery-link', '--artist-muted', '--artist-line', '--artist-brand-size', '--artist-body-size', '--artist-heading-size'];
        $style = implode(';', array_map(static fn (string $key): string => $key . ':' . $tokens[$key], array_values(array_filter($keep, static fn (string $key): bool => isset($tokens[$key])))));
        $s = array_replace(microsite_settings_defaults($settings), $settings);
        $fonts = microsite_font_stylesheet([(string) $s['heading_font'], (string) $s['body_font'], ($s['name_font'] ?? 'heading') === 'heading' ? (string) $s['heading_font'] : (string) $s['name_font']]);
    }
    $artist = trim((string) (function_exists('studio_setting') ? studio_setting($studioId, 'public_artist_name', '') : ''));
    [, $recipientName] = studio_notification_recipient($studioId);
    $studioRow = db()->prepare('SELECT name FROM studios WHERE id=:id');
    $studioRow->execute(['id' => $studioId]);
    $studioName = (string) ($studioRow->fetchColumn() ?: $recipientName);
    $place = function_exists('studio_setting') ? implode(', ', array_filter([trim((string) studio_setting($studioId, 'studio_city', '')), trim((string) studio_setting($studioId, 'studio_region', ''))])) : '';
    return ['style' => $style, 'fonts' => $fonts, 'artist' => $artist !== '' ? $artist : ($recipientName !== '' ? $recipientName : $studioName), 'studio' => $studioName, 'place' => $place, 'address' => $address];
}

/** "36 × 48 in · Oil on canvas", with the studio's way of writing numbers. */
function commission_journal_meta(array $sale, int $studioId): string
{
    $parts = array_filter([(float) ($sale['height'] ?? 0), (float) ($sale['width'] ?? 0), (float) ($sale['depth'] ?? 0)], static fn (float $v): bool => $v > 0);
    $style = function_exists('studio_number_style') ? studio_number_style($studioId) : '';
    $size = $parts ? implode(' × ', array_map(static function (float $v) use ($style): string {
        $text = rtrim(rtrim(number_format($v, 2, '.', ','), '0'), '.');
        return $style !== '' && function_exists('studio_apply_number_style') ? studio_apply_number_style($text, $style) : $text;
    }, $parts)) . ' ' . (string) ($sale['dimension_unit'] ?: 'in') : '';
    return implode(' · ', array_filter([$size, trim((string) ($sale['medium_materials'] ?? ''))]));
}

/**
 * ?page=collector-commission&token=. Read-only. A wrong token, a missing sale or
 * a studio without Commissions is "not found". Anything but GET or HEAD is
 * refused before the database is touched.
 */
function commission_journal_render_page(): void
{
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: private, no-store');
    $notFound = static function (): void { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo t('commission_journal.not_found', 'This commission page could not be found.'); };
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        http_response_code(405);
        header('Allow: GET, HEAD');
        header('Content-Type: text/plain; charset=utf-8');
        echo t('commission_journal.read_only', 'This page can only be read.');
        return;
    }
    $token = strtolower(trim((string) ($_GET['token'] ?? '')));
    if (!preg_match('/^[a-f0-9]{48}$/', $token)) { $notFound(); return; }
    $query = db()->prepare('SELECT * FROM commission_threads WHERE public_token=:token');
    $query->execute(['token' => $token]);
    $thread = $query->fetch();
    if (!is_array($thread)) { $notFound(); return; }
    $studioId = (int) $thread['studio_id'];
    $sale = commission_find_sale($studioId, (int) $thread['sale_id']);
    if ($sale === null) { $notFound(); return; }
    if (function_exists('studio_format_for_public_studio')) studio_format_for_public_studio($studioId);
    $viewer = function_exists('current_user') ? current_user() : null;
    if (!(is_array($viewer) && (int) $viewer['studio_id'] === $studioId)) db()->prepare('UPDATE commission_threads SET collector_seen_at=:now WHERE id=:id')->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => (int) $thread['id']]);
    $design = commission_journal_design($studioId);
    $entries = commission_journal_entries($studioId, (int) $sale['id']);
    $title = (string) $sale['title'];
    $buyer = trim((string) ($sale['contact_name'] ?? ''));
    $meta = commission_journal_meta($sale, $studioId);
    $src = static fn (array $photo): string => commission_journal_photo_url($token, $photo);
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><meta name="referrer" content="no-referrer"><title><?= h(t('commission_journal.page_title', '{title} · {artist}', ['title' => $title, 'artist' => $design['artist']])) ?></title><?php if ($design['fonts'] !== ''): ?><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link rel="stylesheet" href="<?= h($design['fonts']) ?>"><?php endif ?><link rel="stylesheet" href="<?= h(asset_url('assets/commission-journal.css')) ?>"></head>
    <body class="cj-body" style="<?= h($design['style']) ?>"><div class="cj-wrap">
      <header class="cj-header"><p class="cj-name"><?= h($design['artist']) ?></p><span class="cj-label"><?= h(t('commission_journal.label', 'Commission journal')) ?></span></header>
      <main>
        <section class="cj-intro"><?php if ($buyer !== ''): ?><span class="cj-label"><?= h(t('commission_journal.for', 'A commission for {name}', ['name' => $buyer])) ?></span><?php endif ?><h1><?= h($title) ?></h1><?php if ($meta !== ''): ?><p class="cj-meta"><?= h($meta) ?></p><?php endif ?></section>
        <?php if (!$entries): ?>
        <p class="cj-waiting"><?= h(t('commission_journal.waiting', 'Updates from {artist} will appear here.', ['artist' => $design['artist']])) ?></p>
        <?php endif ?>
        <?php foreach ($entries as $entry): ?>
        <article class="cj-entry" id="update-<?= (int) $entry['id'] ?>"><span class="cj-label"><?= h(studio_format_date('F j, Y', (string) $entry['created_at'], $studioId)) ?></span><?= commission_journal_words_html((string) $entry['body']) ?><?= commission_journal_photos_html($entry['photos'], (string) $entry['layout'], $src, $title) ?></article>
        <?php endforeach ?>
      </main>
      <p class="cj-private"><?= h(t('commission_journal.private', 'This page is private. Only people with this link can see it.')) ?></p>
      <footer class="cj-footer"><span><?= h(implode(' · ', array_filter([$design['studio'], $design['place']]))) ?></span><?php if ($design['address'] !== ''): ?><span><?= h($design['address']) ?></span><?php endif ?></footer>
    </div></body></html><?php
}
