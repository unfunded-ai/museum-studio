<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__ . '/reply_format.php';
require_once __DIR__ . '/reply_photos.php';

/**
 * Every message with a person is kept in Studio (owner decision, 16 October 2026).
 *
 * Same design as the commission conversation (commission_page.php), not a second
 * system:
 * - One thread per inquiry, or per person and work when the first message was
 *   one of our emails (thank you, shipped).
 * - Email goes out from the artist's studio. When a reply address is connected
 *   (config mail.inbound_domain) it carries this thread's own address, and the
 *   answer comes back through the same signed provider webhook and lands in
 *   Messages. Without it, replies go to the artist's own email and Studio says so.
 * - The thread shows on the person's record and on the work's Who wants it tab.
 */

const MESSAGE_THREAD_MAX = 5000;
// A public form can make Studio email whatever address was typed into it. Cap it.
const MESSAGE_COPY_PER_ADDRESS_DAY = 1;
const MESSAGE_COPY_PER_STUDIO_HOUR = 20;
// The artist's own email reply, sent on to the collector (owner decision, 19 October 2026). It counts
// against the studio's hourly ceiling above, and a conversation partner gets at most this many a day.
const MESSAGE_EMAIL_REPLY_PER_ADDRESS_DAY = 10;

/** The receiving domain, or '' when none is connected. */
function message_inbound_domain(): string
{
    $domain = strtolower(trim((string) config('mail.inbound_domain', '')));
    return $domain !== '' && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain) ? $domain : '';
}

/**
 * This thread's own reply address, only when a receiving domain is connected.
 * The token is 48 random hex characters (192 bits), unique per thread and never
 * shown anywhere else, so an address cannot be guessed or derived from another.
 */
function message_thread_reply_address(array $thread): string
{
    $domain = message_inbound_domain();
    if ($domain === '' || !preg_match('/^[a-f0-9]{48}$/', (string) ($thread['public_token'] ?? ''))) return '';
    return 'm-' . (string) $thread['public_token'] . '@' . $domain;
}

function message_replies_connected(): bool
{
    return message_inbound_domain() !== '';
}

/**
 * The thread token from one recipient, only when the whole address is exactly
 * m-<token>@<our receiving domain>. Accepts "Name <address>" as well.
 */
function message_token_from_address(string $address): string
{
    $domain = message_inbound_domain();
    if ($domain === '') return '';
    $address = trim($address);
    if (preg_match('/<([^<>]+)>\s*$/', $address, $angle)) $address = trim($angle[1]);
    if (!preg_match('/^m-([a-f0-9]{48})@([a-z0-9.-]+)$/i', $address, $match)) return '';
    return strtolower($match[2]) === $domain ? strtolower($match[1]) : '';
}

/** A name safe to put in an email header: no line breaks, quotes, brackets or list separators. */
function message_header_name(string $name): string
{
    return mb_substr(trim((string) preg_replace('/[\r\n<>",;]+/u', ' ', $name)), 0, 100);
}

/** The thread for an inquiry, made the first time it is needed. */
function message_thread_for_inquiry(int $studioId, int $inquiryId): ?array
{
    $find = db()->prepare('SELECT * FROM message_threads WHERE studio_id=:studio_id AND inquiry_id=:inquiry_id');
    $find->execute(['studio_id' => $studioId, 'inquiry_id' => $inquiryId]);
    $thread = $find->fetch();
    if (is_array($thread)) return $thread;
    $inquiry = db()->prepare('SELECT id,contact_id,artwork_id FROM gallery_inquiries WHERE id=:id AND studio_id=:studio_id');
    $inquiry->execute(['id' => $inquiryId, 'studio_id' => $studioId]);
    $row = $inquiry->fetch();
    if (!is_array($row)) return null;
    try {
        $thread = message_thread_create($studioId, $row['contact_id'] ? (int) $row['contact_id'] : null, $row['artwork_id'] ? (int) $row['artwork_id'] : null, $inquiryId);
    } catch (PDOException $fault) {
        // Opened at the same moment it was saved: the other request made the thread.
        $find->execute(['studio_id' => $studioId, 'inquiry_id' => $inquiryId]);
        $thread = $find->fetch();
        if (!is_array($thread)) throw $fault;
        return $thread;
    }
    // An older message has no thread yet. Its first line is the inquiry itself.
    $first = db()->prepare('SELECT message,created_at FROM gallery_inquiries WHERE id=:id');
    $first->execute(['id' => $inquiryId]);
    $original = $first->fetch();
    if (is_array($original)) {
        db()->prepare('INSERT IGNORE INTO message_thread_messages (studio_id,thread_id,sender,kind,body,event_key,created_at) VALUES (:studio_id,:thread_id,:sender,:kind,:body,:event_key,:created_at)')
            ->execute(['studio_id' => $studioId, 'thread_id' => (int) $thread['id'], 'sender' => 'collector', 'kind' => 'inquiry', 'body' => (string) $original['message'], 'event_key' => 'inquiry:' . $inquiryId, 'created_at' => (string) $original['created_at']]);
    }
    return $thread;
}

/** The latest thread for a person and work, made when none exists (used before there is an inquiry). */
function message_thread_for_person(int $studioId, int $contactId, ?int $artworkId): array
{
    $find = db()->prepare('SELECT * FROM message_threads WHERE studio_id=:studio_id AND contact_id=:contact_id AND (artwork_id <=> :artwork_id) ORDER BY id DESC LIMIT 1');
    $find->execute(['studio_id' => $studioId, 'contact_id' => $contactId, 'artwork_id' => $artworkId]);
    $thread = $find->fetch();
    return is_array($thread) ? $thread : message_thread_create($studioId, $contactId, $artworkId, null);
}

function message_thread_create(int $studioId, ?int $contactId, ?int $artworkId, ?int $inquiryId): array
{
    $now = gmdate('Y-m-d H:i:s');
    $token = bin2hex(random_bytes(24));
    db()->prepare('INSERT INTO message_threads (studio_id,contact_id,artwork_id,inquiry_id,public_token,created_at,updated_at) VALUES (:studio_id,:contact_id,:artwork_id,:inquiry_id,:token,:created_at,:updated_at)')
        ->execute(['studio_id' => $studioId, 'contact_id' => $contactId, 'artwork_id' => $artworkId, 'inquiry_id' => $inquiryId, 'token' => $token, 'created_at' => $now, 'updated_at' => $now]);
    $find = db()->prepare('SELECT * FROM message_threads WHERE id=:id');
    $find->execute(['id' => (int) db()->lastInsertId()]);
    return (array) $find->fetch();
}

/** Adds a line to a thread. False when the same event was already recorded. */
function message_thread_add(int $studioId, int $threadId, string $sender, string $kind, string $body, string $subject = '', string $emailStatus = '', string $eventKey = '', string $bodyHtml = ''): bool
{
    $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
    if ($body === '') return false;
    // The artist's formatting, cleaned again here so nothing else is ever stored.
    $bodyHtml = $bodyHtml !== '' ? reply_format_clean($bodyHtml) : '';
    if (strlen($bodyHtml) > REPLY_FORMAT_INPUT_MAX) $bodyHtml = '';
    $insert = db()->prepare('INSERT IGNORE INTO message_thread_messages (studio_id,thread_id,sender,kind,subject,body,body_html,email_status,event_key,created_at) VALUES (:studio_id,:thread_id,:sender,:kind,:subject,:body,:body_html,:email_status,:event_key,:created_at)');
    $insert->execute([
        'studio_id' => $studioId, 'thread_id' => $threadId, 'sender' => $sender, 'kind' => $kind,
        'subject' => $subject !== '' ? mb_substr($subject, 0, 255) : null, 'body' => mb_substr($body, 0, MESSAGE_THREAD_MAX), 'body_html' => $bodyHtml !== '' ? $bodyHtml : null,
        'email_status' => $emailStatus !== '' ? $emailStatus : null, 'event_key' => $eventKey !== '' ? mb_substr($eventKey, 0, 120) : null,
        'created_at' => gmdate('Y-m-d H:i:s'),
    ]);
    if ($insert->rowCount() < 1) return false;
    message_thread_last_added_id((int) db()->lastInsertId());
    db()->prepare('UPDATE message_threads SET updated_at=:now WHERE id=:id')->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => $threadId]);
    return true;
}

/** The id of the line message_thread_add() kept last, for the photos that go with it. */
function message_thread_last_added_id(?int $set = null): int
{
    static $id = 0;
    if ($set !== null) $id = $set;
    return $id;
}

function message_thread_messages(int $studioId, int $threadId): array
{
    $query = db()->prepare('SELECT id,sender,kind,subject,body,body_html,email_status,created_at FROM message_thread_messages WHERE studio_id=:studio_id AND thread_id=:thread_id ORDER BY created_at,id');
    $query->execute(['studio_id' => $studioId, 'thread_id' => $threadId]);
    return $query->fetchAll();
}

/** Plain words for how a line travelled. */
function message_kind_label(string $kind): string
{
    return match ($kind) {
        'inquiry' => t('messages.kind.inquiry', 'Inquiry'),
        'copy' => t('messages.kind.copy', 'Copy of their inquiry'),
        'thanks' => t('messages.kind.thanks', 'Thank you email'),
        'shipped' => t('messages.kind.shipped', 'Shipped email'),
        'lookbook' => t('messages.kind.lookbook', 'Lookbook'),
        'reply' => t('messages.kind.reply', 'Reply'),
        default => t('messages.kind.message', 'Message'),
    };
}

function message_status_label(?string $status): string
{
    return match ((string) $status) {
        'sent' => t('messages.email.sent', 'Emailed'),
        'not_configured' => t('messages.email.not_configured', 'Kept here, email is not connected yet'),
        'failed' => t('messages.email.failed', 'Kept here, the email could not be sent'),
        'skipped' => t('messages.email.skipped', 'Kept here, no email address'),
        'not_verified' => t('messages.email.not_verified', 'Not sent, and not shown as yours. Studio could not confirm this email came from you, so it is only kept here.'),
        'automatic' => t('messages.email.automatic', 'Not sent. It was an automatic reply, so it is only kept here.'),
        'capped' => t('messages.email.capped', 'Not sent. Your studio has sent many emails this hour. Send it again with Reply in email.'),
        'capped_day' => t('messages.email.capped_day', 'Not sent. This person has already had {count} emailed answers from you today. Send it again tomorrow, or with Reply in email.', ['count' => MESSAGE_EMAIL_REPLY_PER_ADDRESS_DAY]),
        default => '',
    };
}

/* ---------- Sending from the artist's studio ---------- */

/**
 * Emails the person from the artist's studio and keeps the line on the thread.
 * Never throws: the record is the point, the email is the delivery.
 */
function message_send_to_collector(int $studioId, array $thread, string $toEmail, string $toName, string $subject, string $body, string $kind, string $eventKey = '', string $bodyHtml = ''): string
{
    $toEmail = trim($toEmail);
    $status = 'skipped';
    if ($eventKey !== '') {
        $seen = db()->prepare('SELECT COUNT(*) FROM message_thread_messages WHERE thread_id=:thread_id AND event_key=:event_key');
        $seen->execute(['thread_id' => (int) $thread['id'], 'event_key' => mb_substr($eventKey, 0, 120)]);
        if ((int) $seen->fetchColumn() > 0) return 'duplicate';
    }
    try {
        if ($toEmail !== '' && filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            [$artistEmail] = studio_notification_recipient($studioId);
            $studio = db()->prepare('SELECT name FROM studios WHERE id=:id');
            $studio->execute(['id' => $studioId]);
            $studioName = (string) ($studio->fetchColumn() ?: '');
            $reply = message_thread_reply_address($thread);
            $status = send_email($studioId, $toEmail, message_header_name($toName), $subject, $body, 'message:' . (int) $thread['id'], $reply !== '' ? $reply : (string) $artistEmail, $bodyHtml, $studioName);
        }
    } catch (Throwable $fault) {
        error_log('Message email error: ' . $fault->getMessage());
        $status = 'failed';
    }
    try {
        message_thread_add($studioId, (int) $thread['id'], 'artist', $kind, $body, $subject, $status, $eventKey);
    } catch (Throwable $fault) {
        error_log('Message not kept: ' . $fault->getMessage());
    }
    return $status;
}

/* ---------- The artist writes first ---------- */

/**
 * The person's conversation in Messages, for when the artist writes first: a
 * Lookbook, or Write to them on a sale (issue #710). The thread for that work
 * when there is one, otherwise their newest conversation, otherwise a new one.
 * A thread that began with one of our emails (thank you, shipped) gets its place
 * in Messages now instead of at their first reply. That place has no words of
 * its own: the first line in the conversation is the artist's.
 */
function message_conversation_for_person(int $studioId, int $contactId, ?int $artworkId = null): array
{
    $person = db()->prepare('SELECT id,name,email FROM contacts WHERE id=:id AND studio_id=:studio_id');
    $person->execute(['id' => $contactId, 'studio_id' => $studioId]);
    $contact = $person->fetch();
    if (!is_array($contact)) throw new InvalidArgumentException(t('messages.person.missing', 'That person could not be found.'));
    $thread = null;
    if ($artworkId !== null) {
        $find = db()->prepare('SELECT * FROM message_threads WHERE studio_id=:studio_id AND contact_id=:contact_id AND artwork_id=:artwork_id ORDER BY inquiry_id IS NULL, id DESC LIMIT 1');
        $find->execute(['studio_id' => $studioId, 'contact_id' => $contactId, 'artwork_id' => $artworkId]);
        $thread = $find->fetch() ?: null;
    }
    if ($thread === null) {
        $find = db()->prepare('SELECT * FROM message_threads WHERE studio_id=:studio_id AND contact_id=:contact_id AND inquiry_id IS NOT NULL ORDER BY updated_at DESC, id DESC LIMIT 1');
        $find->execute(['studio_id' => $studioId, 'contact_id' => $contactId]);
        $thread = $find->fetch() ?: null;
    }
    if ($thread === null && $artworkId === null) {
        $find = db()->prepare('SELECT * FROM message_threads WHERE studio_id=:studio_id AND contact_id=:contact_id AND artwork_id IS NULL ORDER BY id DESC LIMIT 1');
        $find->execute(['studio_id' => $studioId, 'contact_id' => $contactId]);
        $thread = $find->fetch() ?: null;
    }
    $thread ??= message_thread_create($studioId, $contactId, $artworkId, null);
    if (!empty($thread['inquiry_id'])) return $thread;
    db()->prepare('INSERT INTO gallery_inquiries (studio_id,artwork_id,contact_id,name,email,message,status,created_at) VALUES (:studio_id,:artwork_id,:contact_id,:name,:email,:message,:status,:created_at)')
        ->execute(['studio_id' => $studioId, 'artwork_id' => $thread['artwork_id'] ?: null, 'contact_id' => $contactId, 'name' => mb_substr((string) $contact['name'], 0, 255),
            'email' => mb_substr((string) ($contact['email'] ?? ''), 0, 254), 'message' => '', 'status' => 'read', 'created_at' => gmdate('Y-m-d H:i:s')]);
    $inquiryId = (int) db()->lastInsertId();
    $attach = db()->prepare('UPDATE message_threads SET inquiry_id=:inquiry_id WHERE id=:id AND inquiry_id IS NULL');
    $attach->execute(['inquiry_id' => $inquiryId, 'id' => (int) $thread['id']]);
    // Opened at the same moment twice: the other request gave it its place already.
    if ($attach->rowCount() < 1) db()->prepare('DELETE FROM gallery_inquiries WHERE id=:id AND studio_id=:studio_id')->execute(['id' => $inquiryId, 'studio_id' => $studioId]);
    $find = db()->prepare('SELECT * FROM message_threads WHERE id=:id');
    $find->execute(['id' => (int) $thread['id']]);
    return (array) $find->fetch();
}

function message_studio_voice(int $studioId): array
{
    [, $artistName] = studio_notification_recipient($studioId);
    $studio = db()->prepare('SELECT name FROM studios WHERE id=:id');
    $studio->execute(['id' => $studioId]);
    $studioName = (string) ($studio->fetchColumn() ?: $artistName);
    return [$studioName, $artistName !== '' ? $artistName : $studioName];
}

function message_first_name(string $name): string
{
    $name = trim($name);
    if ($name === '') return '';
    return trim((string) strtok($name, ' '));
}

function message_greeting(string $name): string
{
    $first = message_first_name($name);
    return $first !== '' ? t('messages.hello_named', 'Hi {name},', ['name' => $first]) : t('messages.hello', 'Hello,');
}

function message_is_sample_artwork(int $studioId, ?int $artworkId): bool
{
    if ($artworkId === null || !function_exists('sample_artwork_is_sample')) return false;
    $row = db()->prepare('SELECT id,studio_id,is_sample FROM artworks WHERE id=:id AND studio_id=:studio_id');
    $row->execute(['id' => $artworkId, 'studio_id' => $studioId]);
    $artwork = $row->fetch();
    return is_array($artwork) && sample_artwork_is_sample($artwork);
}

/* ---------- The three emails to the collector ---------- */

/**
 * Anyone can type any address into a public form, so the copy is capped: one a
 * day per address, and a ceiling per studio each hour. The inquiry itself is
 * always kept; only the copy is skipped.
 */
function message_copy_allowed(int $studioId, string $email): bool
{
    $email = strtolower(trim($email));
    if ($email === '') return false;
    $perAddress = db()->prepare("SELECT COUNT(*) FROM message_thread_messages m JOIN message_threads t ON t.id=m.thread_id AND t.studio_id=m.studio_id JOIN gallery_inquiries gi ON gi.id=t.inquiry_id AND gi.studio_id=t.studio_id
        WHERE m.studio_id=:studio_id AND m.kind='copy' AND LOWER(gi.email)=:email AND m.created_at>=:since");
    $perAddress->execute(['studio_id' => $studioId, 'email' => $email, 'since' => gmdate('Y-m-d H:i:s', time() - 86400)]);
    if ((int) $perAddress->fetchColumn() >= MESSAGE_COPY_PER_ADDRESS_DAY) return false;
    return message_studio_sends_this_hour($studioId) < MESSAGE_COPY_PER_STUDIO_HOUR;
}

/** Copies, and the artist's email replies sent on to collectors, in the last hour: one ceiling for both. */
function message_studio_sends_this_hour(int $studioId): int
{
    $perStudio = db()->prepare("SELECT COUNT(*) FROM message_thread_messages WHERE studio_id=:studio_id AND created_at>=:since
        AND (kind='copy' OR (sender='artist' AND event_key LIKE 'inbound:%' AND email_status IN ('sent','failed','not_configured')))");
    $perStudio->execute(['studio_id' => $studioId, 'since' => gmdate('Y-m-d H:i:s', time() - 3600)]);
    return (int) $perStudio->fetchColumn();
}

function message_inquiry_row(int $studioId, int $inquiryId): ?array
{
    $row = db()->prepare('SELECT gi.name,gi.email,gi.message,gi.artwork_id,a.title FROM gallery_inquiries gi LEFT JOIN artworks a ON a.id=gi.artwork_id AND a.studio_id=gi.studio_id WHERE gi.id=:id AND gi.studio_id=:studio_id');
    $row->execute(['id' => $inquiryId, 'studio_id' => $studioId]);
    $inquiry = $row->fetch();
    if (!is_array($inquiry) || message_is_sample_artwork($studioId, $inquiry['artwork_id'] ? (int) $inquiry['artwork_id'] : null)) return null;
    return $inquiry;
}

/**
 * The copy's subject and text. Only the line about replying differs between plans.
 * $offerAmount is set for Make an offer (issue #657), so the copy says it is about their offer.
 */
function message_inquiry_copy_text(int $studioId, array $inquiry, string $replyLine, string $offerAmount = ''): array
{
    [$studioName, $artistName] = message_studio_voice($studioId);
    $about = (string) ($inquiry['title'] ?? '');
    $offer = $offerAmount !== '' && $about !== '';
    $body = message_greeting((string) $inquiry['name']) . "\n\n"
        . ($offer
            ? t('messages.copy.intro_offer', 'Thank you for your offer of {amount} for {title}. {artist} has it and will answer you by email soon.', ['amount' => $offerAmount, 'title' => $about, 'artist' => $artistName])
            : ($about !== ''
            ? t('messages.copy.intro_work', 'Thank you for asking about {title}. {artist} has your message and will write back to you soon.', ['title' => $about, 'artist' => $artistName])
            : t('messages.copy.intro', 'Thank you for writing to {studio}. {artist} has your message and will write back to you soon.', ['studio' => $studioName, 'artist' => $artistName]))) . "\n\n"
        . t('messages.copy.yours', 'Here is a copy of what you sent:') . "\n\n"
        . (string) $inquiry['message'] . "\n\n"
        . $replyLine . "\n\n"
        . $studioName;
    $subject = $offer
        ? t('messages.copy.subject_offer', 'Your offer of {amount} for {title}', ['amount' => $offerAmount, 'title' => $about])
        : ($about !== '' ? t('messages.copy.subject_work', 'Your message about {title}', ['title' => $about]) : t('messages.copy.subject', 'Your message to {studio}', ['studio' => $studioName]));
    return [$subject, $body];
}

/** A copy of what they sent, as soon as an inquiry is saved. Also starts the thread. */
function message_on_inquiry_saved(int $studioId, int $inquiryId, string $offerAmount = ''): void
{
    try {
        $thread = message_thread_for_inquiry($studioId, $inquiryId);
        if ($thread === null) return;
        $inquiry = message_inquiry_row($studioId, $inquiryId);
        if ($inquiry === null) return;
        if (!message_copy_allowed($studioId, (string) $inquiry['email'])) return;
        $replyLine = message_replies_connected()
            ? t('messages.copy.reply_line', 'Just reply to this email to write back.')
            : t('messages.copy.reply_line_off', 'You can reply to this email to write back.');
        [$subject, $body] = message_inquiry_copy_text($studioId, $inquiry, $replyLine, $offerAmount);
        message_send_to_collector($studioId, $thread, (string) $inquiry['email'], (string) $inquiry['name'], $subject, $body, 'copy', 'copy:' . $inquiryId);
    } catch (Throwable $fault) {
        error_log('Inquiry copy error: ' . $fault->getMessage());
    }
}

function message_sale_context(int $studioId, int $saleId): ?array
{
    $query = db()->prepare('SELECT s.id,s.status,s.is_commission,s.artwork_id,s.contact_id,s.fulfillment_status,s.carrier,s.tracking_number,a.title,c.name contact_name,c.email contact_email
        FROM sales s JOIN artworks a ON a.id=s.artwork_id AND a.studio_id=s.studio_id LEFT JOIN contacts c ON c.id=s.contact_id AND c.studio_id=s.studio_id
        WHERE s.id=:id AND s.studio_id=:studio_id');
    $query->execute(['id' => $saleId, 'studio_id' => $studioId]);
    $sale = $query->fetch();
    if (!is_array($sale) || (int) $sale['is_commission'] === 1 || empty($sale['contact_id'])) return null;
    return message_is_sample_artwork($studioId, (int) $sale['artwork_id']) ? null : $sale;
}

/** "Thank you, here's what happens next", once, after a paid sale. */
function message_on_sale_paid(int $studioId, int $saleId): void
{
    try {
        $sale = message_sale_context($studioId, $saleId);
        if ($sale === null || (string) $sale['status'] !== 'paid') return;
        $thread = message_thread_for_person($studioId, (int) $sale['contact_id'], (int) $sale['artwork_id']);
        [$studioName, $artistName] = message_studio_voice($studioId);
        $body = message_greeting((string) $sale['contact_name']) . "\n\n"
            . t('messages.thanks.intro', 'Thank you so much! {title} is yours, and {artist} is delighted it is going to you.', ['title' => (string) $sale['title'], 'artist' => $artistName]) . "\n\n"
            . t('messages.thanks.next', 'What happens next: {artist} will pack it with care and send you a note with tracking as soon as it ships.', ['artist' => $artistName]) . "\n\n"
            . t('messages.thanks.questions', 'Any questions in the meantime? Just reply to this email.') . "\n\n"
            . $studioName;
        message_send_to_collector($studioId, $thread, (string) $sale['contact_email'], (string) $sale['contact_name'],
            t('messages.thanks.subject', 'Thank you for {title}', ['title' => (string) $sale['title']]), $body, 'thanks', 'thanks:sale:' . $saleId);
    } catch (Throwable $fault) {
        error_log('Thank you email error: ' . $fault->getMessage());
    }
}

/** A link to follow the parcel, for the carriers people use most. Empty when we cannot be sure. */
function message_tracking_link(string $carrier, string $number): string
{
    $number = trim($number);
    if ($number === '' || !preg_match('/^[A-Za-z0-9\- ]{4,60}$/', $number)) return '';
    $key = strtolower($carrier);
    $code = rawurlencode(str_replace(' ', '', $number));
    return match (true) {
        str_contains($key, 'ups') => 'https://www.ups.com/track?tracknum=' . $code,
        str_contains($key, 'usps') || str_contains($key, 'postal') => 'https://tools.usps.com/go/TrackConfirmAction?tLabels=' . $code,
        str_contains($key, 'fedex') => 'https://www.fedex.com/fedextrack/?trknbr=' . $code,
        str_contains($key, 'dhl') => 'https://www.dhl.com/global-en/home/tracking.html?tracking-id=' . $code,
        default => '',
    };
}

/** "Shipped", with the tracking when the artist has added it. One email per tracking number. */
function message_on_sale_shipped(int $studioId, int $saleId): void
{
    try {
        $sale = message_sale_context($studioId, $saleId);
        if ($sale === null || !in_array((string) $sale['fulfillment_status'], ['shipped', 'delivered'], true)) return;
        $thread = message_thread_for_person($studioId, (int) $sale['contact_id'], (int) $sale['artwork_id']);
        [$studioName, $artistName] = message_studio_voice($studioId);
        $number = trim((string) ($sale['tracking_number'] ?? ''));
        $carrier = trim((string) ($sale['carrier'] ?? ''));
        $link = message_tracking_link($carrier, $number);
        $trackingLines = '';
        if ($number !== '') {
            $trackingLines = ($carrier !== ''
                ? t('messages.shipped.tracking_carrier', 'Tracking with {carrier}: {number}', ['carrier' => $carrier, 'number' => $number])
                : t('messages.shipped.tracking', 'Tracking number: {number}', ['number' => $number])) . "\n"
                . ($link !== '' ? $link . "\n" : '') . "\n";
        }
        $body = message_greeting((string) $sale['contact_name']) . "\n\n"
            . t('messages.shipped.intro', 'Good news! {title} is on its way to you.', ['title' => (string) $sale['title']]) . "\n\n"
            . $trackingLines
            . t('messages.shipped.close', 'When it arrives, {artist} would love to hear what you think. Just reply to this email.', ['artist' => $artistName]) . "\n\n"
            . $studioName;
        message_send_to_collector($studioId, $thread, (string) $sale['contact_email'], (string) $sale['contact_name'],
            t('messages.shipped.subject', '{title} is on its way', ['title' => (string) $sale['title']]), $body, 'shipped',
            'shipped:sale:' . $saleId . ':' . substr(sha1(strtolower($number)), 0, 12));
    } catch (Throwable $fault) {
        error_log('Shipped email error: ' . $fault->getMessage());
    }
}

/* ---------- The artist writes back inside Studio ---------- */

/**
 * Saves the reply on the person's and the work's record and emails it. Returns the email status.
 * $formatted is the writing box's simple HTML; the plain box is used when it is empty.
 * $photos is what reply_photos_from_request() found: up to 4, resized and kept privately.
 */
function message_artist_reply(int $studioId, int $inquiryId, string $message, string $formatted = '', array $photos = []): string
{
    [$message, $messageHtml] = reply_format_from_post($message, $formatted);
    if ($message === '') throw new InvalidArgumentException(t('messages.reply.empty', 'Write a reply first.'));
    if (mb_strlen($message) > MESSAGE_THREAD_MAX) throw new InvalidArgumentException(t('messages.reply.long', 'That reply is too long. Keep it under 5,000 characters.'));
    $thread = message_thread_for_inquiry($studioId, $inquiryId);
    if ($thread === null) throw new InvalidArgumentException(t('messages.reply.missing', 'That message could not be found.'));
    $row = db()->prepare('SELECT gi.name,gi.email,gi.artwork_id,a.title FROM gallery_inquiries gi LEFT JOIN artworks a ON a.id=gi.artwork_id AND a.studio_id=gi.studio_id WHERE gi.id=:id AND gi.studio_id=:studio_id');
    $row->execute(['id' => $inquiryId, 'studio_id' => $studioId]);
    $inquiry = (array) $row->fetch();
    // Photos first: one that cannot be used stops the reply with one plain line, before anything is sent.
    $artworkId = (int) ($thread['artwork_id'] ?: ($inquiry['artwork_id'] ?? 0));
    $stored = reply_photos_prepare($studioId, $artworkId > 0 ? $artworkId : null, $photos);
    $subject = message_reply_subject($studioId, (string) ($inquiry['title'] ?? ''));
    $status = message_email_artist_reply($studioId, $thread, (string) ($inquiry['email'] ?? ''), (string) ($inquiry['name'] ?? ''), $subject, $message, $messageHtml, $stored);
    try {
        message_thread_add($studioId, (int) $thread['id'], 'artist', 'reply', $message, $subject, $status, '', $messageHtml);
        if ($stored) reply_photos_attach($studioId, 'message', message_thread_last_added_id(), null, 'artist', $stored);
    } catch (Throwable $fault) {
        reply_photos_discard($stored);
        throw $fault;
    }
    db()->prepare("UPDATE gallery_inquiries SET status=CASE WHEN status='new' THEN 'read' ELSE status END WHERE id=:id AND studio_id=:studio_id")->execute(['id' => $inquiryId, 'studio_id' => $studioId]);
    return $status;
}

/** The subject of the artist's reply to a collector: "Re: <the work>", or "A note from <studio>". */
function message_reply_subject(int $studioId, string $about): string
{
    [$studioName] = message_studio_voice($studioId);
    return $about !== '' ? t('messages.reply.subject_work', 'Re: {title}', ['title' => $about]) : t('messages.reply.subject', 'A note from {studio}', ['studio' => $studioName]);
}

/**
 * Emails the artist's reply to the collector from the studio: the same email
 * whether it was written in Messages (Reply in email) or answered from the
 * artist's own mail app. The artist's words, the photos as JPG inside the
 * email, the artist's and the studio's name, and the line about replying.
 * Returns the email status. Never throws.
 */
function message_email_artist_reply(int $studioId, array $thread, string $email, string $name, string $subject, string $message, string $messageHtml, array $stored): string
{
    [$studioName, $artistName] = message_studio_voice($studioId);
    $footer = message_replies_connected()
        ? t('messages.reply.footer', 'Just reply to this email and your answer comes straight back to me.')
        : t('messages.reply.footer_off', 'You can reply to this email to write back.');
    $body = ltrim($message . ($stored ? "\n\n" . reply_photos_email_text(count($stored)) : '') . "\n\n" . $artistName . "\n" . $studioName . "\n\n" . $footer);
    // The words kept on the record are the artist's own, without our footer.
    $status = 'skipped';
    $email = trim($email);
    try {
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            [$artistEmail] = studio_notification_recipient($studioId);
            $reply = message_thread_reply_address($thread);
            // The collector gets the photos as JPG inside the email; Studio keeps the WebP.
            $attachments = $stored ? reply_photos_email_attachments($stored) : [];
            $bodyHtml = reply_format_email_html($messageHtml, [$artistName . "\n" . $studioName, $footer], reply_photos_email_html($attachments));
            $status = send_email($studioId, $email, message_header_name($name), $subject, $body, 'message:' . (int) $thread['id'], $reply !== '' ? $reply : (string) $artistEmail, $bodyHtml, $studioName, $attachments);
        }
    } catch (Throwable $fault) {
        error_log('Reply email error: ' . $fault->getMessage());
        $status = 'failed';
    }
    return $status;
}

function message_reply_flash(string $status, string $name): string
{
    $who = $name !== '' ? $name : t('messages.reply.them', 'them');
    return match ($status) {
        'sent' => t('messages.reply.sent', 'Sent. {name} got it by email, and it is kept here.', ['name' => $who]),
        'skipped' => t('messages.reply.skipped', 'Kept here. There is no email address for {name} to send it to.', ['name' => $who]),
        'not_configured' => t('messages.reply.not_configured', 'Kept here. Email sending is not connected on this server yet, so {name} has not received it.', ['name' => $who]),
        default => t('messages.reply.failed', 'Kept here. The email could not be sent just now, so {name} has not received it.', ['name' => $who]),
    };
}

/* ---------- Answers coming back by email ---------- */

/**
 * An email that arrived at a thread's reply address (Resend email.received,
 * already signature-checked by the webhook). Lands in Messages.
 */
function message_record_inbound_email(array $event): string
{
    $emailId = trim((string) ($event['data']['email_id'] ?? $event['data']['id'] ?? ''));
    $addresses = array_merge((array) ($event['data']['to'] ?? []), (array) ($event['data']['cc'] ?? []), (array) ($event['data']['bcc'] ?? []));
    $token = '';
    foreach ($addresses as $address) {
        if (!is_string($address)) continue;
        $token = message_token_from_address($address);
        if ($token !== '') break;
    }
    if ($token === '') return 'not for a message';
    $find = db()->prepare('SELECT * FROM message_threads WHERE public_token=:token');
    $find->execute(['token' => $token]);
    $thread = $find->fetch();
    if (!is_array($thread)) return 'unknown message';
    $studioId = (int) $thread['studio_id'];

    $text = trim((string) ($event['data']['text'] ?? ''));
    $fromHeader = (string) ($event['data']['from'] ?? '');
    $full = null;
    if ($text === '' && $emailId !== '') {
        $full = message_fetch_received_email($emailId);
        $text = trim((string) ($full['text'] ?? ''));
        if ($text === '' && !empty($full['html']) && !str_starts_with((string) $full['html'], 'data:')) $text = message_html_reply_text((string) $full['html']);
        if ($fromHeader === '') $fromHeader = (string) ($full['from'] ?? '');
    }
    $text = message_strip_quoted_email($text);
    // Photos in their email are kept with the conversation (resized, WebP); nothing else is kept.
    [$photos, $leftOut] = reply_photos_from_email($studioId, $event);
    // The artist's own words, as they go on to the collector: never our note about files left out.
    $ownWords = $text;
    if ($text === '' && $photos) $text = reply_photos_only_words(count($photos));
    if ($text === '') return 'empty';
    if ($leftOut > 0) $text .= "\n\n" . reply_photos_left_out_line($leftOut);
    $fromAddress = message_from_address($fromHeader);
    $sender = $fromAddress !== '' && in_array($fromAddress, message_artist_addresses($studioId), true) ? 'artist' : 'collector';

    $contact = ['name' => '', 'email' => ''];
    if (!empty($thread['contact_id'])) {
        $person = db()->prepare('SELECT name,email FROM contacts WHERE id=:id AND studio_id=:studio_id');
        $person->execute(['id' => (int) $thread['contact_id'], 'studio_id' => $studioId]);
        $contact = $person->fetch() ?: $contact;
    }
    if ($sender === 'collector' && $fromAddress !== '' && $fromAddress !== strtolower(trim((string) $contact['email']))) {
        $text = t('messages.inbound.from', 'From {address}:', ['address' => $fromAddress]) . "\n" . $text;
    }
    // The artist answered from their own mail app (owner decision, 19 October 2026).
    // It goes on to the collector, but only when it provably came from the artist.
    if ($sender === 'artist') {
        return message_record_artist_email($studioId, $thread, $contact, $event, $full, $emailId, $text, $ownWords, $photos);
    }
    try {
        $stored = message_thread_add($studioId, (int) $thread['id'], $sender, 'reply', $text, '', '', $emailId !== '' ? 'inbound:' . $emailId : '');
        if ($stored && $photos) reply_photos_attach($studioId, 'message', message_thread_last_added_id(), null, $sender, $photos);
    } catch (Throwable $fault) {
        reply_photos_discard($photos);
        throw $fault;
    }
    if (!$stored) { reply_photos_discard($photos); return 'already stored'; }
    if ($sender !== 'collector') return 'stored';

    // Their answer is a message in Messages: reopen the inquiry, or start one when the thread began with our email.
    $now = gmdate('Y-m-d H:i:s');
    if (!empty($thread['inquiry_id'])) {
        db()->prepare("UPDATE gallery_inquiries SET status='new' WHERE id=:id AND studio_id=:studio_id")->execute(['id' => (int) $thread['inquiry_id'], 'studio_id' => $studioId]);
    } else {
        $name = (string) ($contact['name'] !== '' ? $contact['name'] : ($fromAddress ?: 'Collector'));
        $email = (string) ($contact['email'] !== '' ? $contact['email'] : $fromAddress);
        db()->prepare('INSERT INTO gallery_inquiries (studio_id,artwork_id,contact_id,name,email,message,status,created_at) VALUES (:studio_id,:artwork_id,:contact_id,:name,:email,:message,:status,:created_at)')
            ->execute(['studio_id' => $studioId, 'artwork_id' => $thread['artwork_id'] ?: null, 'contact_id' => $thread['contact_id'] ?: null, 'name' => mb_substr($name, 0, 255), 'email' => mb_substr($email, 0, 254), 'message' => mb_substr($text, 0, MESSAGE_THREAD_MAX), 'status' => 'new', 'created_at' => $now]);
        db()->prepare('UPDATE message_threads SET inquiry_id=:inquiry_id WHERE id=:id AND inquiry_id IS NULL')->execute(['inquiry_id' => (int) db()->lastInsertId(), 'id' => (int) $thread['id']]);
    }
    try {
        if (studio_wants_email($studioId, 'email_inquiry')) {
            [$to, $artistName] = studio_notification_recipient($studioId);
            $who = (string) ($contact['name'] ?: 'Your collector');
            // Reply works from any mail app: the answer goes to this conversation's own address.
            // Free keeps this email as it was (owner decision, 16 October 2026): no Studio reply address.
            $reply = message_artist_can_reply_by_email($studioId) ? message_thread_reply_address($thread) : '';
            send_email($studioId, $to, $artistName, t('messages.inbound.subject', '{name} wrote back', ['name' => $who]),
                t('messages.inbound.body', '{name} wrote:', ['name' => $who]) . "\n\n" . $text . "\n\n"
                . ($reply !== ''
                    ? t('messages.inbound.reply', 'Reply to this email to answer {name}. Your answer is emailed from your studio and kept in Messages. You can also answer in Messages:', ['name' => $who])
                    : t('messages.inbound.open', 'Open Messages to answer. The whole conversation is kept there:')) . "\n"
                . absolute_url(url('contacts', ['view' => 'messages'])), 'message:' . (int) $thread['id'], $reply);
        }
    } catch (Throwable $fault) {
        error_log('Inbound message notice error: ' . $fault->getMessage());
    }
    return 'stored';
}

/** Can the artist answer a conversation by replying to Studio's email about it? When replies come back. */
function message_artist_can_reply_by_email(int $studioId): bool
{
    return message_replies_connected();
}

/**
 * Reply-To for the email that tells the artist about a new inquiry. On a plan with
 * Messages it is the conversation's own address, so the artist's answer from any
 * mail app reaches the collector from the studio and is kept in Messages. Otherwise
 * (Free, or replies not connected) it stays the collector's own address.
 */
function message_inquiry_notice_reply_to(int $studioId, int $inquiryId, string $collectorEmail): string
{
    if ($inquiryId < 1 || !message_artist_can_reply_by_email($studioId)) return $collectorEmail;
    try {
        $find = db()->prepare('SELECT * FROM message_threads WHERE studio_id=:studio_id AND inquiry_id=:inquiry_id');
        $find->execute(['studio_id' => $studioId, 'inquiry_id' => $inquiryId]);
        $thread = $find->fetch();
        $reply = is_array($thread) ? message_thread_reply_address($thread) : '';
    } catch (Throwable $fault) {
        error_log('Inquiry notice reply address error: ' . get_class($fault));
        $reply = '';
    }
    return $reply !== '' ? $reply : $collectorEmail;
}

/** The received email from the mail provider (text, headers, authentication), or [] when it cannot be read. */
function message_fetch_received_email(string $emailId): array
{
    if ($emailId === '' || !preg_match('/^[A-Za-z0-9\-]{1,80}$/', $emailId)) return [];
    // Tests stand in for the mail provider here; the app never defines this.
    if (function_exists('message_test_received_email')) return message_test_received_email($emailId);
    if (!function_exists('commission_fetch_received_email')) return [];
    try {
        return commission_fetch_received_email($emailId);
    } catch (Throwable $fault) {
        error_log('Received email could not be read: ' . get_class($fault));
        return [];
    }
}

/**
 * The new words of an HTML-only email, as plain text. The quoted history goes first,
 * before any tag is removed: Gmail's gmail_quote, Outlook's divRplyFwdMsg and
 * appendonsend blocks, any blockquote, and everything after them. Then line breaks,
 * paragraphs, blocks and table rows become new lines, so the text cleaner still sees
 * Outlook's From and Sent lines one per line.
 */
function message_html_reply_text(string $html): string
{
    $html = (string) preg_replace('#<(head|style|script|title)\b[^>]*>.*?</\1\s*>#is', '', $html);
    $cut = null;
    foreach (['#<blockquote\b#i', '#<div\b[^>]*\bclass\s*=\s*["\'][^"\']*\bgmail_quote\b#i', '#<[a-z]+\b[^>]*\bid\s*=\s*["\']?(divRplyFwdMsg|appendonsend)\b#i', '#<hr\b[^>]*>\s*<div\b[^>]*\bid\s*=\s*["\']?divRplyFwdMsg#i'] as $marker) {
        if (preg_match($marker, $html, $found, PREG_OFFSET_CAPTURE) && ($cut === null || $found[0][1] < $cut)) $cut = $found[0][1];
    }
    if ($cut !== null) $html = substr($html, 0, $cut);
    $html = (string) preg_replace('#<br\s*/?>|</(p|div|tr|li|h[1-6])\s*>#i', "\n", $html);
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = (string) preg_replace("/[ \t\x{00A0}]+/u", ' ', $text);
    return trim((string) preg_replace("/ *\n */", "\n", $text));
}

/** The bare address in a From header, lower case, or ''. */
function message_from_address(string $fromHeader): string
{
    if (preg_match('/<([^<>@\s]+@[^<>\s]+)>\s*$/', trim($fromHeader), $angle)) $fromHeader = $angle[1];
    preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $fromHeader, $fromMatch);
    return strtolower($fromMatch[0] ?? '');
}

/** The artist's own addresses: the studio email from Settings and the sign-in email. */
function message_artist_addresses(int $studioId): array
{
    [$artistEmail] = studio_notification_recipient($studioId);
    $addresses = [strtolower(trim((string) $artistEmail))];
    try {
        $owner = db()->prepare('SELECT u.email FROM studios s JOIN users u ON u.id=s.owner_user_id WHERE s.id=:id');
        $owner->execute(['id' => $studioId]);
        $addresses[] = strtolower(trim((string) ($owner->fetchColumn() ?: '')));
    } catch (Throwable) {
        // A database without the users table (a narrow test) has only the studio email.
    }
    return array_values(array_unique(array_filter($addresses, static fn (string $address): bool => $address !== '')));
}

/**
 * Did this email really come from the artist? Judged only from the mail provider's
 * own record of the received email ($full), never from the webhook alone:
 * - the visible From header holds exactly one address, it is one of the artist's,
 *   and it is the same address as the record's top-level sender;
 * - DMARC pass with SPF or DKIM pass, or (when the From domain publishes no DMARC
 *   policy, or p=none, as gmail.com and outlook.com do) DMARC "gray" with DKIM pass,
 *   which Resend gives only when the signing domain matches the From domain. SPF
 *   alone is never enough: it is not tied to the From address.
 * No record, no verdict, or anything else is a no: the email is kept and never sent on.
 */
function message_inbound_authenticated(?array $full, array $artistAddresses): bool
{
    if (!is_array($full) || $full === []) return false;
    $headerFrom = message_single_address(message_header_value($full, 'from'));
    $topFrom = message_single_address((string) ($full['from'] ?? ''));
    if ($headerFrom === '' || $headerFrom !== $topFrom || !in_array($headerFrom, $artistAddresses, true)) return false;
    $auth = $full['authentication'] ?? null;
    if (!is_array($auth)) return false;
    $verdict = static fn (string $key): string => strtolower(trim((string) ($auth[$key] ?? '')));
    if ($verdict('dmarc') === 'pass') return $verdict('spf') === 'pass' || $verdict('dkim') === 'pass';
    return $verdict('dmarc') === 'gray' && $verdict('dkim') === 'pass' && message_dkim_aligned($full, $headerFrom);
}

/** One header of the provider's record, as text ('' when absent; several copies are joined so they fail the one-address test). */
function message_header_value(?array $full, string $name): string
{
    foreach ((array) ($full['headers'] ?? []) as $key => $value) {
        if (!is_string($key) || strtolower($key) !== $name) continue;
        return is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value;
    }
    return '';
}

/**
 * The one address in a From header, lower case, or '' when there is none or more
 * than one. "@" inside quoted display names and comments does not count, so
 * `"artist@gmail.com" <x@evil.com>` is x@evil.com and `x@evil.com, Artist <artist@gmail.com>` is ''.
 */
function message_single_address(string $header): string
{
    $header = trim(str_replace(["\r", "\n"], ' ', $header));
    if ($header === '') return '';
    $bare = (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '""', $header);
    $bare = (string) preg_replace('/\((?:[^()\\\\]|\\\\.)*\)/', '', $bare);
    if (substr_count($bare, '@') !== 1 || str_contains($bare, ',') || str_contains($bare, ';')) return '';
    $address = preg_match('/<([^<>\s]+)>/', $bare, $angle) ? $angle[1] : trim($bare);
    if (preg_match_all('/</', $bare) > 1) return '';
    $address = strtolower(trim($address));
    return filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : '';
}

/**
 * When the record shows the DKIM signatures, one must be signed for the From domain
 * (or a parent of it, as DMARC allows). Resend's "dkim: pass" already means this; this
 * only refuses a record whose visible signatures say otherwise.
 */
function message_dkim_aligned(array $full, string $fromAddress): bool
{
    $signatures = [];
    foreach ((array) ($full['headers'] ?? []) as $key => $value) {
        if (is_string($key) && strtolower($key) === 'dkim-signature') $signatures = array_merge($signatures, array_map('strval', (array) $value));
    }
    if ($signatures === []) return true;
    $domain = strtolower((string) substr($fromAddress, (int) strrpos($fromAddress, '@') + 1));
    foreach ($signatures as $signature) {
        if (!preg_match('/(?:^|;)\s*d\s*=\s*([a-z0-9.-]+)/i', $signature, $match)) continue;
        $signed = strtolower(rtrim($match[1], '.'));
        if ($signed === $domain || str_ends_with($domain, '.' . $signed)) return true;
    }
    return false;
}

/** An out-of-office or other automatic reply. Never sent on, so two automatic replies cannot loop. */
function message_inbound_is_automatic(array $event, ?array $full): bool
{
    $headers = [];
    foreach ([(array) ($event['data']['headers'] ?? []), (array) ($full['headers'] ?? [])] as $list) {
        foreach ($list as $name => $value) if (is_string($name)) $headers[strtolower($name)] = strtolower(trim(is_array($value) ? implode(' ', $value) : (string) $value));
    }
    if (($headers['auto-submitted'] ?? 'no') !== 'no') return true;
    if (in_array($headers['precedence'] ?? '', ['bulk', 'junk', 'list', 'auto_reply'], true)) return true;
    if (isset($headers['x-autoreply']) || isset($headers['x-autorespond']) || ($headers['x-auto-response-suppress'] ?? '') === 'all') return true;
    // Mailing lists and bounces (an empty Return-Path) never speak for the artist.
    if (isset($headers['list-id']) || isset($headers['list-unsubscribe']) || (isset($headers['return-path']) && in_array(trim($headers['return-path']), ['<>', ''], true))) return true;
    $subject = trim((string) ($event['data']['subject'] ?? $full['subject'] ?? ''));
    return (bool) preg_match('/^(automatic reply|auto(matic)?[- ]?reply|out of (the )?office|autosvar|abwesenheitsnotiz|r[ée]ponse automatique|respuesta autom[áa]tica|auto:)/iu', $subject);
}

/**
 * The artist answered by email. Kept in the conversation either way; sent on to
 * the collector from the studio, exactly as Reply in email sends it, only when
 * the email provably came from the artist, is not an automatic reply, and the
 * studio is within its sending limits. Anything else is marked not sent.
 */
function message_record_artist_email(int $studioId, array $thread, array $contact, array $event, ?array $full, string $emailId, string $text, string $ownWords, array $photos): string
{
    $threadId = (int) $thread['id'];
    $eventKey = $emailId !== '' ? 'inbound:' . $emailId : '';
    if ($eventKey !== '') {
        $seen = db()->prepare('SELECT COUNT(*) FROM message_thread_messages WHERE thread_id=:thread_id AND event_key=:event_key');
        $seen->execute(['thread_id' => $threadId, 'event_key' => mb_substr($eventKey, 0, 120)]);
        if ((int) $seen->fetchColumn() > 0) { reply_photos_discard($photos); return 'already stored'; }
    }
    $inquiry = ['name' => (string) ($contact['name'] ?? ''), 'email' => (string) ($contact['email'] ?? ''), 'title' => ''];
    if (!empty($thread['inquiry_id'])) {
        $row = db()->prepare('SELECT gi.name,gi.email,a.title FROM gallery_inquiries gi LEFT JOIN artworks a ON a.id=gi.artwork_id AND a.studio_id=gi.studio_id WHERE gi.id=:id AND gi.studio_id=:studio_id');
        $row->execute(['id' => (int) $thread['inquiry_id'], 'studio_id' => $studioId]);
        $found = $row->fetch();
        if (is_array($found)) $inquiry = ['name' => (string) ($found['name'] ?: $inquiry['name']), 'email' => (string) ($found['email'] ?: $inquiry['email']), 'title' => (string) ($found['title'] ?? '')];
    }
    if ($inquiry['title'] === '' && !empty($thread['artwork_id'])) {
        $work = db()->prepare('SELECT title FROM artworks WHERE id=:id AND studio_id=:studio_id');
        $work->execute(['id' => (int) $thread['artwork_id'], 'studio_id' => $studioId]);
        $inquiry['title'] = (string) ($work->fetchColumn() ?: '');
    }
    $to = strtolower(trim($inquiry['email']));
    // One read of the provider's own record: sender, verdict and headers all come from it.
    $full = $full ?: ($emailId !== '' ? message_fetch_received_email($emailId) : []);
    $hold = match (true) {
        // Without the provider's id there is no record to check the sender against, and no guard against sending twice.
        $emailId === '' || !message_inbound_authenticated($full, message_artist_addresses($studioId)) => 'not_verified',
        message_inbound_is_automatic($event, $full) => 'automatic',
        default => $to !== '' ? message_artist_email_hold($studioId, $to) : '',
    };
    $subject = message_reply_subject($studioId, $inquiry['title']);
    // An email Studio cannot trust as the artist's is kept as theirs ("Them"), never as yours, and its card says why.
    $sender = $hold === 'not_verified' ? 'collector' : 'artist';
    // Kept first, so a provider that sends the same email twice can never send it on twice.
    try {
        $stored = message_thread_add($studioId, $threadId, $sender, 'reply', $text, $subject, $hold !== '' ? $hold : 'failed', $eventKey);
        $lineId = message_thread_last_added_id();
        if ($stored && $photos) reply_photos_attach($studioId, 'message', $lineId, null, $sender, $photos);
    } catch (Throwable $fault) {
        reply_photos_discard($photos);
        throw $fault;
    }
    if (!$stored) { reply_photos_discard($photos); return 'already stored'; }
    if ($hold !== '') {
        if ($hold !== 'automatic') message_tell_artist_not_sent($studioId, $thread, $inquiry['name'], $hold);
        // The provider's log reads one word for both sending limits; the Conversation names which one.
        return 'kept, not sent (' . ($hold === 'capped_day' ? 'capped' : $hold) . ')';
    }
    $status = message_email_artist_reply($studioId, $thread, $inquiry['email'], $inquiry['name'], $subject, $ownWords, $ownWords !== '' ? reply_format_from_text($ownWords) : '', $photos);
    db()->prepare('UPDATE message_thread_messages SET email_status=:status WHERE id=:id AND studio_id=:studio_id')->execute(['status' => $status, 'id' => $lineId, 'studio_id' => $studioId]);
    if (!empty($thread['inquiry_id'])) {
        db()->prepare("UPDATE gallery_inquiries SET status=CASE WHEN status='new' THEN 'read' ELSE status END WHERE id=:id AND studio_id=:studio_id")->execute(['id' => (int) $thread['inquiry_id'], 'studio_id' => $studioId]);
    }
    return 'stored, sent on: ' . $status;
}

/**
 * The same limits as the copy of an inquiry: the studio's hourly ceiling, shared
 * with copies, and a daily ceiling per person, so a mail loop or a stolen mailbox
 * cannot make Studio email someone without end.
 */
function message_artist_email_hold(int $studioId, string $email): string
{
    if (message_studio_sends_this_hour($studioId) >= MESSAGE_COPY_PER_STUDIO_HOUR) return 'capped';
    $perAddress = db()->prepare("SELECT COUNT(*) FROM message_thread_messages m JOIN message_threads t ON t.id=m.thread_id AND t.studio_id=m.studio_id
        LEFT JOIN gallery_inquiries gi ON gi.id=t.inquiry_id AND gi.studio_id=t.studio_id LEFT JOIN contacts c ON c.id=t.contact_id AND c.studio_id=t.studio_id
        WHERE m.studio_id=:studio_id AND m.sender='artist' AND m.event_key LIKE 'inbound:%' AND m.email_status IN ('sent','failed','not_configured')
        AND LOWER(COALESCE(NULLIF(gi.email,''),c.email))=:email AND m.created_at>=:since");
    $perAddress->execute(['studio_id' => $studioId, 'email' => strtolower(trim($email)), 'since' => gmdate('Y-m-d H:i:s', time() - 86400)]);
    return (int) $perAddress->fetchColumn() < MESSAGE_EMAIL_REPLY_PER_ADDRESS_DAY ? '' : 'capped_day';
}

/**
 * Tells the artist, at their own address, that an email answer was kept but not
 * sent. Never to the address the email came from. At most 5 such notes an hour.
 */
function message_tell_artist_not_sent(int $studioId, array $thread, string $name, string $why): void
{
    try {
        $recent = db()->prepare("SELECT COUNT(*) FROM email_log WHERE studio_id=:studio_id AND reference LIKE 'message-not-sent:%' AND created_at>=:since");
        $recent->execute(['studio_id' => $studioId, 'since' => gmdate('Y-m-d H:i:s', time() - 3600)]);
        if ((int) $recent->fetchColumn() >= 5) return;
        [$to, $artistName] = studio_notification_recipient($studioId);
        $who = $name !== '' ? $name : t('messages.reply.them', 'them');
        $reason = $why === 'capped'
            ? t('messages.not_sent.capped', 'Your studio has sent many emails in the last hour, so Studio held it back.')
            : ($why === 'capped_day'
            ? t('messages.not_sent.capped_day', '{name} has had {count} emailed answers from you today, so Studio held this one back. Send it again tomorrow, or with Reply in email.', ['name' => $who, 'count' => MESSAGE_EMAIL_REPLY_PER_ADDRESS_DAY])
            : t('messages.not_sent.not_verified', 'Studio could not confirm that the email came from you, so it was not sent on. This protects your collectors from anyone pretending to be you.'));
        send_email($studioId, (string) $to, (string) $artistName, t('messages.not_sent.subject', 'Your answer to {name} was not sent', ['name' => $who]),
            t('messages.not_sent.body', 'Your email answer to {name} is kept in Messages, but {name} has not received it.', ['name' => $who]) . "\n\n" . $reason . "\n\n"
            . t('messages.not_sent.open', 'Open Messages and send it with Reply in email:') . "\n"
            . absolute_url(url('contacts', ['view' => 'messages'])), 'message-not-sent:' . (int) $thread['id']);
    } catch (Throwable $fault) {
        error_log('Not-sent notice error: ' . get_class($fault));
    }
}

/**
 * Keeps only the new words of an emailed answer. Drops the earlier email that mail
 * apps quote under it and the lines they add: Gmail's "On ... wrote:" (also when it
 * wraps onto two lines), Outlook's underscore line and From/Sent block, "Original
 * message" dividers, Apple Mail and phone apps' "Sent from my iPhone", "Get Outlook
 * for iOS" and the like, a "-- " signature, and lines quoted with ">".
 */
function message_strip_quoted_email(string $text): string
{
    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
    $kept = [];
    $count = count($lines);
    for ($i = 0; $i < $count; $i++) {
        $trimmed = trim($lines[$i]);
        $next = trim($lines[$i + 1] ?? '');
        // "On <date> <name> wrote:", and the same line in Danish, German, French, Spanish, Dutch and Italian mail apps.
        $onWrote = '/^(On|Den|Am|Le|El|Op|Il)\s.{4,240}\b(wrote|skrev|schrieb|a écrit|escribió|schreef|ha scritto)\b.{0,200}:$/iu';
        $header = '/^(From|Fra|Von|De|Van|Da)\s?:\s.+/iu';
        // A real "On ... wrote:" line always carries a date or time, so a sentence that starts with "On" is kept.
        if ((preg_match($onWrote, $trimmed) && preg_match('/\d/', $trimmed))
            || (preg_match('/^(On|Den|Am|Le|El|Op|Il)\s.{4,240}$/u', $trimmed) && preg_match('/\d/', $trimmed) && preg_match('/\b(wrote|skrev|schrieb|a écrit|escribió|schreef|ha scritto)\b.{0,200}:$/iu', $next))
            || preg_match('/^_{8,}$/', $trimmed) || preg_match('/^-{2,}\s*(Original Message|Forwarded message|Oprindelig meddelelse)\s*-{2,}$/iu', $trimmed)
            || (preg_match($header, $trimmed) && $kept !== [] && preg_match('/^(Sent|Date|Sendt|Gesendet|Envoyé|Enviado|To|Til|An)\s?:/iu', $next))
            || $trimmed === '--' || $lines[$i] === '-- ' || str_starts_with($trimmed, '>')) {
            break;
        }
        $kept[] = $lines[$i];
    }
    // The line a phone or mail app adds under the words: "Sent from my iPhone", "Get Outlook for Android".
    while ($kept !== [] && (trim((string) end($kept)) === '' || preg_match('/^(Sent from (my |Mail |Outlook|Yahoo |Samsung )|Sent via |Get Outlook for |Sendt fra (min |Outlook)|Von meinem .+ gesendet|Envoyé de mon |Enviado desde mi )/iu', trim((string) end($kept))))) {
        array_pop($kept);
    }
    return commission_strip_quoted_reply(trim(implode("\n", $kept)));
}

/* ---------- Showing it ---------- */

/** One thread's lines as a conversation of email cards, oldest first, the newest open. */
function message_thread_html(array $messages, int $studioId): string
{
    if (!$messages) return '';
    // Photos sent or received with a line, shown only here, to the signed-in owner.
    $photos = reply_photos_for($studioId, 'message', array_column($messages, 'id'));
    $cards = [];
    foreach ($messages as $line) {
        $mine = (string) $line['sender'] === 'artist';
        $cards[] = [
            'sender' => (string) $line['sender'],
            'who' => $mine ? t('messages.you', 'You') : t('messages.them', 'Them'),
            'kind' => message_kind_label((string) $line['kind']),
            'created_at' => (string) $line['created_at'],
            'preview' => (string) $line['body'],
            'body_html' => message_line_body_html($line),
            'extra_html' => reply_photos_html($photos[(int) ($line['id'] ?? 0)] ?? []),
            // An email kept but not trusted as the artist's is shown as theirs, never as yours, with why it was not sent.
            'status' => $mine || (string) ($line['email_status'] ?? '') === 'not_verified' ? message_status_label($line['email_status'] ?? null) : '',
        ];
    }
    return message_email_cards_html($cards, $studioId);
}

/**
 * The one email thread design, shared by Messages and commissions (issue #693:
 * "OF COURSE IT HAS TO BE LIKE A NORMAL EMAIL THING"). Full-width cards, oldest
 * first. The newest is open; older ones fold to one line (who, first words,
 * date) and open with a click. Native <details>, so it works without scripts.
 *
 * Each card: sender (artist, collector or system), who, kind, created_at,
 * preview (plain words), body_html (already safe), extra_html (already safe)
 * and status. A system card is a quiet dated line, not an email.
 */
function message_email_cards_html(array $cards, int $studioId): string
{
    if (!$cards) return '';
    // The newest email is open; a dated event line after it does not count.
    $newest = null;
    foreach ($cards as $index => $card) if ((string) ($card['sender'] ?? '') !== 'system') $newest = $index;
    $html = '<ol class="msg-thread">';
    foreach ($cards as $index => $card) {
        $sender = (string) ($card['sender'] ?? 'artist');
        $when = studio_format_date('M j, Y \a\t g:i a', (string) ($card['created_at'] ?? ''), $studioId);
        if ($sender === 'system') {
            $html .= '<li class="msg-line msg-line--system"><span>' . h((string) ($card['preview'] ?? '')) . '</span><time>' . h($when) . '</time></li>';
            continue;
        }
        $preview = trim((string) preg_replace('/\s+/u', ' ', (string) ($card['preview'] ?? '')));
        if (mb_strlen($preview) > 140) $preview = rtrim(mb_substr($preview, 0, 139)) . '…';
        $status = (string) ($card['status'] ?? '');
        $html .= '<li class="msg-line msg-line--' . h($sender) . '"><details class="msg-card"' . ($index === $newest ? ' open' : '') . '>'
            . '<summary class="msg-line-top"><strong>' . h((string) ($card['who'] ?? '')) . '</strong><span class="msg-line-kind">' . h((string) ($card['kind'] ?? '')) . '</span>'
            . '<span class="msg-line-preview">' . h($preview) . '</span><time>' . h($when) . '</time></summary>'
            . '<div class="msg-line-body">' . (string) ($card['body_html'] ?? '') . '</div>' . (string) ($card['extra_html'] ?? '')
            . ($status !== '' ? '<small>' . h($status) . '</small>' : '') . '</details></li>';
    }
    return $html . '</ol>';
}

/**
 * A line's words for the page. The artist's formatting is cleaned again before it
 * is shown; everything else, including every email a person sent, is plain text.
 */
function message_line_body_html(array $line): string
{
    $formatted = (string) ($line['body_html'] ?? '');
    if ($formatted !== '' && (string) $line['sender'] === 'artist') {
        $clean = reply_format_display($formatted);
        if ($clean !== '') return $clean;
    }
    return nl2br(h((string) $line['body']));
}

/** The honest line about replies coming back. Empty when they do. */
function message_replies_note(): string
{
    if (message_replies_connected()) return '';
    return t('messages.replies_off', 'Replies from people do not come back into Studio yet, because this server has no receiving address connected. Their answers go to your own email.');
}

function message_sending_connected(): bool
{
    return function_exists('mail_configured') && mail_configured();
}

/** The honest line about sending. Empty when email goes out. */
function message_sending_note(): string
{
    if (message_sending_connected()) return '';
    return t('messages.sending_off', 'Email sending is not connected on this server yet. What you write is kept here, but people do not receive it by email.');
}

/** The line under the reply box. Only promises an email when sending works. */
function message_reply_how(string $email): string
{
    if (!message_sending_connected()) return t('messages.reply.how_off', 'It is kept here and on their record. It is not emailed yet, because email sending is not connected.');
    if (trim($email) === '' || !filter_var(trim($email), FILTER_VALIDATE_EMAIL)) return t('messages.reply.how_no_email', 'It is kept here and on their record. There is no email address to send it to.');
    return t('messages.reply.how', 'It is emailed to {email} from your studio, and kept here and on their record.', ['email' => $email]);
}

/** The newest line of each inquiry's thread, for the inbox preview. Keyed by inquiry id. */
function message_latest_lines(int $studioId, array $inquiryIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $inquiryIds), static fn (int $id): bool => $id > 0)));
    if (!$ids) return [];
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $query = db()->prepare("SELECT t.inquiry_id,m.sender,m.kind,m.body,m.created_at FROM message_threads t JOIN message_thread_messages m ON m.thread_id=t.id AND m.studio_id=t.studio_id
        WHERE t.studio_id=? AND t.inquiry_id IN ($marks) ORDER BY m.created_at,m.id");
    $query->execute(array_merge([$studioId], $ids));
    $latest = [];
    foreach ($query->fetchAll() as $row) $latest[(int) $row['inquiry_id']] = $row;
    return $latest;
}

/** "You: ..." or "Maya: ..." for the inbox row. */
function message_preview_text(array $line, string $personName): string
{
    $text = trim((string) preg_replace('/\s+/u', ' ', (string) $line['body']));
    if ((string) $line['sender'] === 'artist') return t('messages.preview.you', 'You: {text}', ['text' => $text]);
    $first = message_first_name($personName);
    return $first !== '' ? t('messages.preview.them', '{name}: {text}', ['name' => $first, 'text' => $text]) : $text;
}

/** Where the conversation is now, for the heading: sold and shipped, sold, or the message state. */
function message_conversation_stage(int $studioId, array $inquiry, array $lines): string
{
    if (!empty($inquiry['contact_id']) && !empty($inquiry['artwork_id'])) {
        $sale = db()->prepare("SELECT status,fulfillment_status FROM sales WHERE studio_id=:studio_id AND contact_id=:contact_id AND artwork_id=:artwork_id AND status NOT IN ('cancelled','refunded') ORDER BY id DESC LIMIT 1");
        $sale->execute(['studio_id' => $studioId, 'contact_id' => (int) $inquiry['contact_id'], 'artwork_id' => (int) $inquiry['artwork_id']]);
        $row = $sale->fetch();
        if (is_array($row)) {
            return match (true) {
                (string) $row['fulfillment_status'] === 'delivered' => t('messages.stage.delivered', 'Sold, delivered'),
                (string) $row['fulfillment_status'] === 'shipped' => t('messages.stage.shipped', 'Sold, shipped'),
                (string) $row['status'] === 'paid' => t('messages.stage.sold', 'Sold, not shipped yet'),
                default => t('messages.stage.sale', 'Sale recorded, not paid yet'),
            };
        }
    }
    $answered = false;
    foreach ($lines as $line) if ((string) $line['sender'] === 'artist' && (string) $line['kind'] === 'reply') $answered = true;
    $last = $lines ? end($lines) : null;
    return match (true) {
        (string) $inquiry['status'] === 'handled' => t('messages.stage.handled', 'Handled'),
        (string) $inquiry['status'] === 'new' && $answered && is_array($last) && (string) $last['sender'] === 'collector' => t('messages.stage.new_reply', 'New reply'),
        (string) $inquiry['status'] === 'new' => t('messages.stage.new', 'New inquiry'),
        $answered => t('messages.stage.talking', 'In conversation'),
        default => t('messages.stage.inquiry', 'Inquiry'),
    };
}

/** Everything said with one person, newest thread first, for their page. */
function message_person_threads(int $studioId, int $contactId): array
{
    $threads = db()->prepare('SELECT t.id,t.inquiry_id,t.artwork_id,a.title artwork_title FROM message_threads t LEFT JOIN artworks a ON a.id=t.artwork_id AND a.studio_id=t.studio_id WHERE t.studio_id=:studio_id AND t.contact_id=:contact_id ORDER BY t.updated_at DESC,t.id DESC');
    $threads->execute(['studio_id' => $studioId, 'contact_id' => $contactId]);
    $found = [];
    foreach ($threads->fetchAll() as $thread) {
        $thread['messages'] = message_thread_messages($studioId, (int) $thread['id']);
        if ($thread['messages']) $found[] = $thread;
    }
    return $found;
}

/** Message counts per person for one work, for Who wants it. */
function message_artwork_counts(int $studioId, int $artworkId): array
{
    $query = db()->prepare('SELECT t.contact_id,t.inquiry_id,COUNT(m.id) n FROM message_threads t JOIN message_thread_messages m ON m.thread_id=t.id WHERE t.studio_id=:studio_id AND t.artwork_id=:artwork_id AND t.contact_id IS NOT NULL GROUP BY t.id');
    $query->execute(['studio_id' => $studioId, 'artwork_id' => $artworkId]);
    $counts = [];
    foreach ($query->fetchAll() as $row) {
        $key = (int) $row['contact_id'];
        $counts[$key] = ['n' => ($counts[$key]['n'] ?? 0) + (int) $row['n'], 'inquiry_id' => $counts[$key]['inquiry_id'] ?? ($row['inquiry_id'] ? (int) $row['inquiry_id'] : null)];
    }
    return $counts;
}
