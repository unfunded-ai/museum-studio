<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;
require_once __DIR__.'/studio_hosts.php';
require_once __DIR__.'/sample_benchmark.php';
require_once __DIR__.'/mail_card.php';

/** The private lookbook link, on the address where this install lives. */
function lookbook_share_url(int $studioId,string $token):string
{
    return microsite_install_origin().studio_base_path().'/?page=public-lookbook&token='.rawurlencode($token);
}

/** The same tenant-owned selection supplies Preview, PDF and the private link. */
function lookbook_selected_works(int $studioId, int $lookbookId): array
{
    $query=db()->prepare('SELECT a.*,li.sort_order lookbook_sort_order,im.storage_path primary_image FROM lookbook_items li JOIN lookbooks l ON l.id=li.lookbook_id JOIN artworks a ON a.id=li.artwork_id AND a.studio_id=l.studio_id AND a.deleted_at IS NULL LEFT JOIN artwork_images im ON im.artwork_id=a.id AND im.sort_order=0 WHERE l.id=:id AND l.studio_id=:studio_id ORDER BY li.sort_order,a.id');
    $query->execute(['id'=>$lookbookId,'studio_id'=>$studioId]);
    return $query->fetchAll();
}

function lookbook_collector_works(array $items): array
{
    return array_values(array_filter($items, static fn(array $art): bool => !lookbook_sample_hidden($art)));
}

/** A sample work is kept from collectors, except in Studios whose public pages already show samples (the demo, benchmark and showcase). */
function lookbook_sample_hidden(array $art): bool
{
    static $allowed = [];
    if (!sample_artwork_is_sample($art)) return false;
    $sid = (int) ($art['studio_id'] ?? 0);
    if (!array_key_exists($sid, $allowed)) $allowed[$sid] = $sid > 0 && showcase_sample_publication_allowed($sid);
    return !$allowed[$sid];
}

function lookbook_require_collector_works(int $studioId, int $lookbookId): void
{
    if (lookbook_collector_works(lookbook_selected_works($studioId,$lookbookId))===[]) {
        throw new InvalidArgumentException('Add your own works before sending this lookbook.');
    }
}

/* ---------- Send it, Send (owner decision, 17 October 2026, issue #710) ---------- */

/**
 * The message the Send it card starts with. The artist can change every word.
 * Without a live link it says where the link will go.
 */
function lookbook_default_message(array $user, array $book, string $link): string
{
    return t('lookbooks.send.default_message', "Hello,\n\nI put a few works together for you here:\n\n{link}\n\n{closing}\n\n{name}", [
        'link' => $link !== '' ? $link : t('lookbooks.send.link_off', '[Turn the link on and save before sharing]'),
        'closing' => (string) ($book['closing_line'] ?: t('lookbooks.send.closing', 'Happy to arrange a studio visit.')),
        'name' => (string) ($book['contact_name'] ?: $user['studio_name']),
    ]);
}

/** The grey line on the card: where the email goes and where their answer comes back. */
function lookbook_send_line(): string
{
    if (!message_sending_connected()) return t('lookbooks.send.line_off', 'Email sending is not connected on this server yet. Send keeps the message in Messages, but the person does not receive it by email.');
    if (!message_replies_connected()) return t('lookbooks.send.line_replies_off', 'Sent from your studio\'s email and kept in Messages. Their answer goes to your own email, because replies are not connected on this server yet.');
    return t('lookbooks.send.line', 'Sent from your studio\'s email. Their answer comes back into Messages.');
}

/**
 * The email in the same light card as the commission journal update (owner decision,
 * 17 October 2026): the studio's name, the artist's words, one button to the private link.
 */
function lookbook_email_html(int $studioId, array $book, string $message, string $link): string
{
    [$studioName, $artistName] = message_studio_voice($studioId);
    // The button carries the link, so the address is not repeated in the words.
    $words = trim((string) preg_replace("/\n{3,}/", "\n\n", str_replace($link, '', $message)));
    return mail_light_card_html((string) $book['name'], $studioName, [['text' => $words, 'gap' => 26]], $link,
        t('lookbooks.email.button', 'View the lookbook'),
        t('lookbooks.email.reply', 'Reply to this email to write to {artist}.', ['artist' => $artistName]));
}

/** The person in People with this address, added the way an inquiry adds them when there is none. */
function lookbook_recipient_contact(int $studioId, string $email): int
{
    $find = db()->prepare('SELECT id FROM contacts WHERE studio_id=:studio_id AND LOWER(email)=:email ORDER BY id LIMIT 1');
    $find->execute(['studio_id' => $studioId, 'email' => $email]);
    $contactId = (int) $find->fetchColumn();
    if ($contactId > 0) return $contactId;
    $now = gmdate('Y-m-d H:i:s');
    db()->prepare('INSERT INTO contacts (studio_id,name,email,country_code,contact_type,source_text,preferred_contact,notes,created_at,updated_at) VALUES (:studio_id,:name,:email,:country,:type,:source,:preferred,:notes,:created_at,:updated_at)')
        ->execute(['studio_id' => $studioId, 'name' => $email, 'email' => $email, 'country' => '', 'type' => 'interested', 'source' => 'Lookbook', 'preferred' => 'email', 'notes' => '', 'created_at' => $now, 'updated_at' => $now]);
    return (int) db()->lastInsertId();
}

/**
 * Sends the lookbook from the studio, the same way Messages does, and keeps it in
 * the person's conversation, so their answer comes back into Messages.
 * $sendKey comes with the form, once: pressing Send twice sends one email.
 * Returns the email status ('duplicate' for the second press), the person's name
 * and the conversation's place in Messages.
 */
function lookbook_send_email(int $studioId, array $book, string $to, string $subject, string $message, string $sendKey): array
{
    $to = strtolower(trim($to));
    $subject = trim((string) preg_replace('/[\r\n]+/', ' ', $subject));
    $message = trim(str_replace(["\r\n", "\r"], "\n", $message));
    if ($to === '' || mb_strlen($to) > 254 || !filter_var($to, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException(t('lookbooks.send.no_address', 'Choose a person or enter their email address.'));
    if ($subject === '') throw new InvalidArgumentException(t('lookbooks.send.no_subject', 'Add a subject.'));
    if ($message === '') throw new InvalidArgumentException(t('lookbooks.send.no_message', 'Write a message first.'));
    if (mb_strlen($message) > MESSAGE_THREAD_MAX) throw new InvalidArgumentException(t('lookbooks.send.long', 'That message is too long. Keep it under 5,000 characters.'));
    if (!preg_match('/^[a-f0-9]{24}$/', $sendKey)) throw new InvalidArgumentException(t('lookbooks.send.expired', 'This form expired. Open Send it again and press Send once more.'));
    $contactId = lookbook_recipient_contact($studioId, $to);
    $thread = message_conversation_for_person($studioId, $contactId);
    $person = db()->prepare('SELECT name FROM contacts WHERE id=:id AND studio_id=:studio_id');
    $person->execute(['id' => $contactId, 'studio_id' => $studioId]);
    $name = (string) $person->fetchColumn();
    $link = lookbook_share_url($studioId, (string) $book['public_token']);
    // The plain text always carries the link, even when the artist took it out of the words.
    $text = str_contains($message, $link) ? $message : $message . "\n\n" . t('lookbooks.email.view_line', 'View the lookbook: {link}', ['link' => $link]);
    $status = message_send_to_collector($studioId, $thread, $to, $name, mb_substr($subject, 0, 255), $text, 'lookbook',
        'lookbook:' . (int) $book['id'] . ':' . $sendKey, lookbook_email_html($studioId, $book, $message, $link));
    return ['status' => $status, 'name' => $name, 'inquiry_id' => (int) $thread['inquiry_id']];
}

function lookbook_send_flash(string $status, string $name): string
{
    return match ($status) {
        'sent' => t('lookbooks.send.sent', 'Sent to {name}. It is kept in Messages.', ['name' => $name]),
        'duplicate' => t('lookbooks.send.duplicate', 'This email was already sent to {name}. It is in Messages.', ['name' => $name]),
        'not_configured' => t('lookbooks.send.not_configured', 'Kept in Messages. Email sending is not connected on this server yet, so {name} has not received it.', ['name' => $name]),
        'skipped' => t('lookbooks.send.skipped', 'Kept in Messages. There is no email address for {name} to send it to.', ['name' => $name]),
        default => t('lookbooks.send.failed', 'Kept in Messages. The email could not be sent just now, so {name} has not received it.', ['name' => $name]),
    };
}
