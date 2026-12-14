<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__ . '/studio_hosts.php';

/**
 * Mail for Museum.Studio.
 *
 * Two ways out, one code path. With an API key in config.local.php (Resend or
 * Postmark) the message goes through that service. With no key it goes through
 * the web server's own mail (PHP mail()), which needs no setup. Only when the
 * web host has switched mail() off is nothing sent, and every caller is told.
 *
 * The recipient sees the studio's own name. The address underneath is
 * noreply@ the install's own host name.
 */

/** True when an Resend or Postmark key is configured. */
function mail_api_configured(): bool
{
    return trim((string) config('mail.api_key', '')) !== '';
}

/** True when the web server's own mail function exists (hosts can switch it off; mail.builtin=false does too). */
function mail_builtin_available(): bool
{
    return config('mail.builtin', true) !== false && function_exists('mail');
}

/** Mail can be handed over: through the API key, or through the web server's own mail. */
function mail_configured(): bool
{
    return mail_api_configured() || mail_builtin_available();
}

function mail_notification_preferences_summary(): string
{
    if (!mail_configured()) {
        return 'Your choices are saved, but your web host has email sending turned off, so notification emails cannot be sent. Ask your web host to turn on email sending for your site.';
    }
    return 'Sale and inquiry emails are sent when the corresponding option below is on.';
}

function mail_provider(): string
{
    if (!mail_api_configured()) return 'builtin';
    $provider = strtolower(trim((string) config('mail.provider', 'resend')));
    return in_array($provider, ['resend', 'postmark'], true) ? $provider : 'resend';
}

/**
 * The key for reading received email (a reply's text and photos). Studio's sending
 * key may be limited to sending, so the reply setup keeps a separate reading key.
 */
function mail_receiving_api_key(): string
{
    $key = trim((string) config('mail.receiving_api_key', ''));
    return $key !== '' ? $key : trim((string) config('mail.api_key', ''));
}

/**
 * The host name of this install, from the same source the rest of the app uses:
 * app.public_origin, and only for a copy with none recorded, the request's host. "www." is dropped. Returns '' for
 * an IP address, localhost or anything that is not a real domain name.
 */
function mail_install_host(): string
{
    $candidates = [];
    // Once the install's own address is recorded it is the only source: a request's Host header never picks the sender.
    $origin = studio_stored_origin();
    if ($origin !== '') {
        $candidates[] = (string) parse_url($origin, PHP_URL_HOST);
    } else {
        $candidates[] = (string) preg_replace('/:\d{1,5}\z/', '', strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? ''))));
        $candidates[] = (string) preg_replace('/:\d{1,5}\z/', '', strtolower(trim((string) ($_SERVER['SERVER_NAME'] ?? ''))));
    }
    foreach ($candidates as $host) {
        $host = preg_replace('/^www\./', '', strtolower(trim($host, " \t.[]"))) ?? '';
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) continue;
        if (!preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/D', $host)) continue;
        if (in_array($host, ['localhost.localdomain'], true)) continue;
        return $host;
    }
    return '';
}

/** noreply@ the install's own host name. A safe placeholder when there is no usable host. */
function mail_default_from_address(): string
{
    $host = mail_install_host();
    return 'noreply@' . ($host !== '' ? $host : 'localhost.localdomain');
}

function mail_from_address(): string
{
    $address = trim((string) config('mail.from_address', ''));
    // A sender the owner set is kept. The software author's own museum.studio
    // address is never used on an install.
    if ($address === '' || !filter_var($address, FILTER_VALIDATE_EMAIL) || preg_match('/@museum\.studio\z/i', $address) === 1) {
        return mail_default_from_address();
    }
    return $address;
}

/** The name the recipient sees: the studio's own name, else the install's host name. */
function mail_default_from_name(int $studioId): string
{
    $name = '';
    if ($studioId > 0 && function_exists('db')) {
        try {
            $query = db()->prepare('SELECT name FROM studios WHERE id=:id');
            $query->execute(['id' => $studioId]);
            $name = trim((string) $query->fetchColumn());
        } catch (Throwable $exception) {
            $name = '';
        }
    }
    if ($name === '') $name = mail_install_host();
    return $name !== '' ? $name : 'Studio';
}

/**
 * Renders one of the approved designed emails in app/email_templates. Every {{name}} must be supplied;
 * values are HTML-escaped. Returns null when the template is missing, so callers fall back to plain text.
 */
function mail_render_template(string $name, array $variables): ?string
{
    if (!preg_match('/^[a-z0-9_]+$/D', $name)) return null;
    $path = __DIR__ . '/email_templates/' . $name . '.html';
    if (!is_file($path)) return null;
    $html = (string) file_get_contents($path);
    foreach ($variables as $key => $value) {
        $html = str_replace('{{' . $key . '}}', htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $html);
    }
    return str_contains($html, '{{') ? null : $html;
}

/**
 * Sends one message and records the attempt either way.
 *
 * Returns 'sent', 'not_configured' or 'failed'. Callers must never let a mail
 * result change what the artist's action did. A sale is recorded whether or
 * not the notification about it went out.
 */
function send_email(int $studioId, string $toAddress, string $toName, string $subject, string $bodyText, string $reference = '', string $replyTo = '', string $bodyHtml = '', string $fromName = '', array $attachments = [], string $idempotencyKey = ''): string
{
    $toAddress = trim($toAddress);
    if ($toAddress === '' || !filter_var($toAddress, FILTER_VALIDATE_EMAIL)) {
        mail_log($studioId, $toAddress, $subject, 'failed', 'No valid address to send to.', $reference);
        return 'failed';
    }

    if (!mail_configured()) {
        mail_log($studioId, $toAddress, $subject, 'not_configured', 'The web host has email sending turned off.', $reference);
        return 'not_configured';
    }

    // Emails carry the studio's own name, never the software author's.
    if (trim($fromName) === '') $fromName = mail_default_from_name($studioId);

    try {
        $detail = mail_deliver($toAddress, $toName, $subject, $bodyText, $replyTo, $bodyHtml, $fromName, $attachments, $idempotencyKey);
        mail_log($studioId, $toAddress, $subject, 'sent', $detail, $reference);
        return 'sent';
    } catch (Throwable $exception) {
        $message = $exception->getMessage();
        error_log('Mail send error: ' . $message);
        mail_log($studioId, $toAddress, $subject, 'failed', $message, $reference);
        return 'failed';
    }
}

/**
 * The only provider specific code in the product. Swapping providers is this
 * function and three config values, nothing else.
 */
function mail_deliver(string $toAddress, string $toName, string $subject, string $bodyText, string $replyTo = '', string $bodyHtml = '', string $fromName = '', array $attachments = [], string $idempotencyKey = ''): string
{
    $from = mail_from_address();
    // Emails a studio sends its own collectors carry the studio's name, never ours (owner decision, 15 October 2026).
    $fromName = trim(preg_replace('/[\r\n<>"]+/', ' ', $fromName) ?? '');
    $fromName = $fromName !== '' ? mb_substr($fromName, 0, 70) : (mail_install_host() !== '' ? mail_install_host() : 'Studio');

    if (mail_provider() === 'builtin') {
        $replyTo = trim($replyTo);
        if ($replyTo === '' || !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $replyTo = trim((string) config('mail.reply_to', ''));
        return mail_builtin_deliver($toAddress, $toName, $subject, $bodyText, $replyTo, $bodyHtml, $fromName, $from, $attachments);
    }

    $recipient = $toName !== '' ? sprintf('%s <%s>', $toName, $toAddress) : $toAddress;

    if (mail_provider() === 'postmark') {
        $endpoint = 'https://api.postmarkapp.com/email';
        $headers = ['Accept: application/json', 'Content-Type: application/json', 'X-Postmark-Server-Token: ' . (string) config('mail.api_key'), 'User-Agent: StudioOperations/' . APP_VERSION];
        $payload = ['From' => $fromName . ' <' . $from . '>', 'To' => $recipient, 'Subject' => $subject, 'TextBody' => $bodyText, 'MessageStream' => 'outbound'];
    } else {
        $endpoint = 'https://api.resend.com/emails';
        $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . (string) config('mail.api_key'), 'User-Agent: StudioOperations/' . APP_VERSION];
        $payload = ['from' => $fromName . ' <' . $from . '>', 'to' => [$recipient], 'subject' => $subject, 'text' => $bodyText];
    }

    if ($bodyHtml !== '') {
        if (mail_provider() === 'postmark') $payload['HtmlBody'] = $bodyHtml;
        else $payload['html'] = $bodyHtml;
    }

    // Photos in a reply: JPG files shown inside the email by their content id (cid:).
    foreach ($attachments as $file) {
        if (!is_array($file) || (string) ($file['content'] ?? '') === '') continue;
        if (mail_provider() === 'postmark') {
            $payload['Attachments'][] = ['Name' => (string) $file['filename'], 'Content' => (string) $file['content'], 'ContentType' => (string) ($file['content_type'] ?? 'image/jpeg')]
                + ((string) ($file['content_id'] ?? '') !== '' ? ['ContentID' => 'cid:' . (string) $file['content_id']] : []);
        } else {
            $payload['attachments'][] = ['filename' => (string) $file['filename'], 'content' => (string) $file['content'], 'content_type' => (string) ($file['content_type'] ?? 'image/jpeg')]
                + ((string) ($file['content_id'] ?? '') !== '' ? ['content_id' => (string) $file['content_id']] : []);
        }
    }

    $replyTo = trim($replyTo);
    if ($replyTo === '' || !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
        $replyTo = trim((string) config('mail.reply_to', ''));
    }
    if ($replyTo !== '') {
        if (mail_provider() === 'postmark') $payload['ReplyTo'] = $replyTo;
        else $payload['reply_to'] = $replyTo;
    }

    if ($idempotencyKey !== '') {
        if (mail_provider() !== 'resend' || !preg_match('/^[A-Za-z0-9_\/-]{1,256}$/D', $idempotencyKey)) throw new RuntimeException('Mail duplicate protection unavailable.');
        $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
    }

    $handle = curl_init($endpoint);
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT => $attachments ? 40 : 15,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    $response = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $error = curl_error($handle);
    curl_close($handle);

    if ($response === false) throw new RuntimeException('The mail provider could not be reached. ' . $error);
    if ($status < 200 || $status >= 300) throw new RuntimeException('The mail provider refused the message, status ' . $status . '.');

    // Keep the provider's message id so later delivery reports (bounced, delivered) can find this send.
    $decoded = is_string($response) ? json_decode($response, true) : null;
    $providerId = is_array($decoded) ? trim((string) ($decoded['id'] ?? $decoded['MessageID'] ?? '')) : '';
    $idNote = $providerId !== '' && preg_match('/^[A-Za-z0-9\-]{1,120}$/', $providerId) ? ', id ' . $providerId : '';

    return 'Accepted by ' . mail_provider() . ', status ' . $status . $idNote . '.';
}

/** A header value on one line: CR, LF and NUL are removed, so nothing can start a new header. */
function mail_header_value(string $value): string
{
    return trim(preg_replace('/[\r\n\0]+/', ' ', $value) ?? '');
}

/** A subject or display name safe for a header: one line, UTF-8 encoded when it is not plain ASCII. */
function mail_header_text(string $value): string
{
    $value = mail_header_value($value);
    if ($value === '' || !preg_match('/[^\x20-\x7e]/', $value)) return $value;
    $words = [];
    foreach (mb_str_split($value, 18, 'UTF-8') as $chunk) $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
    return implode("\r\n ", $words);
}

/** "Name <address>" with the name quoted or encoded; the address must be a plain valid address. */
function mail_header_address(string $name, string $address): string
{
    $address = mail_header_value($address);
    if (!filter_var($address, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('That is not a valid email address.');
    $name = trim(str_replace(['<', '>', '"'], ' ', mail_header_value($name)));
    if ($name === '') return $address;
    if (preg_match('/[^\x20-\x7e]/', $name)) return mail_header_text($name) . ' <' . $address . '>';
    return '"' . addcslashes($name, '\\"') . '" <' . $address . '>';
}

/** Lines end in CRLF, as the mail standard requires. */
function mail_crlf(string $text): string
{
    return str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $text));
}

function mail_mime_part(string $type, string $body): string
{
    return "Content-Type: " . $type . "; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . quoted_printable_encode(mail_crlf($body)) . "\r\n";
}

/**
 * Builds the whole message for the web server's own mail. Returns the pieces
 * mail() takes: to, encoded subject, body and header block.
 */
function mail_builtin_build(string $toAddress, string $toName, string $subject, string $bodyText, string $replyTo, string $bodyHtml, string $fromName, string $from, array $attachments = []): array
{
    $to = mail_header_address('', $toAddress);
    $headers = [
        'Date: ' . date('r'),
        'From: ' . mail_header_address($fromName, $from),
    ];
    // No To line here: PHP's mail() writes it from its first argument, and a second
    // To line makes Gmail and others refuse the message.
    $replyTo = mail_header_value($replyTo);
    if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $headers[] = 'Reply-To: ' . $replyTo;
    $host = mail_install_host();
    $headers[] = 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . ($host !== '' ? $host : 'localhost.localdomain') . '>';
    $headers[] = 'MIME-Version: 1.0';

    $inline = array_values(array_filter($attachments, static fn($f) => is_array($f) && (string) ($f['content'] ?? '') !== ''));
    $boundary = static fn(string $kind): string => '=_' . $kind . '_' . bin2hex(random_bytes(12));

    if ($bodyHtml !== '') {
        $alt = $boundary('alt');
        $coreType = 'Content-Type: multipart/alternative; boundary="' . $alt . '"';
        $coreBody = '--' . $alt . "\r\n" . mail_mime_part('text/plain', $bodyText) . '--' . $alt . "\r\n" . mail_mime_part('text/html', $bodyHtml) . '--' . $alt . "--\r\n";
    } else {
        $coreType = "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable";
        $coreBody = quoted_printable_encode(mail_crlf($bodyText)) . "\r\n";
    }
    if ($inline === []) {
        $headers[] = $coreType;
        $body = $coreBody;
    } else {
        $rel = $boundary('rel');
        $headers[] = 'Content-Type: multipart/related; boundary="' . $rel . '"';
        $body = '--' . $rel . "\r\n" . $coreType . "\r\n\r\n" . $coreBody;
        foreach ($inline as $file) {
            $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', mail_header_value((string) ($file['filename'] ?? 'file'))) ?? 'file';
            $cid = preg_replace('/[^A-Za-z0-9._@-]+/', '', (string) ($file['content_id'] ?? '')) ?? '';
            $type = preg_match('#\A[a-z]+/[a-z0-9.+-]+\z#i', (string) ($file['content_type'] ?? '')) ? (string) $file['content_type'] : 'image/jpeg';
            $body .= '--' . $rel . "\r\nContent-Type: " . $type . '; name="' . $name . "\"\r\nContent-Transfer-Encoding: base64\r\n"
                . ($cid !== '' ? 'Content-ID: <' . $cid . ">\r\n" : '')
                . 'Content-Disposition: ' . ($cid !== '' ? 'inline' : 'attachment') . '; filename="' . $name . "\"\r\n\r\n"
                . chunk_split((string) $file['content'], 76, "\r\n");
        }
        $body .= '--' . $rel . "--\r\n";
    }
    return ['to' => $to, 'subject' => mail_header_text($subject), 'body' => $body, 'headers' => implode("\r\n", $headers)];
}

/**
 * The one place PHP's mail() is called. Tests replace it with their own function
 * through mail_builtin_transport(); production never does.
 */
function mail_builtin_transport(?callable $replacement = null, bool $reset = false)
{
    static $transport = null;
    if ($reset) $transport = null;
    if ($replacement !== null) $transport = $replacement;
    return $transport;
}

function mail_builtin_send(string $to, string $subject, string $body, string $headers, string $parameters): bool
{
    $custom = mail_builtin_transport();
    if ($custom !== null) return (bool) $custom($to, $subject, $body, $headers, $parameters);
    if (!function_exists('mail')) return false;
    return @mail($to, $subject, $body, $headers, $parameters);
}

function mail_builtin_deliver(string $toAddress, string $toName, string $subject, string $bodyText, string $replyTo, string $bodyHtml, string $fromName, string $from, array $attachments): string
{
    $message = mail_builtin_build($toAddress, $toName, $subject, $bodyText, $replyTo, $bodyHtml, $fromName, $from, $attachments);
    // The envelope sender, so replies to bounces go to the install's own address.
    $parameters = preg_match('/\A[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\z/D', $from) === 1 ? '-f' . $from : '';
    if (!mail_builtin_send($message['to'], $message['subject'], $message['body'], $message['headers'], $parameters)) {
        throw new RuntimeException('Your web host did not send the email.');
    }
    return 'Handed to the web server\'s own mail.';
}

/**
 * Every attempt is recorded, including the ones that were never sent because
 * no provider is connected. Message bodies are not stored.
 */
function mail_log(int $studioId, string $toAddress, string $subject, string $status, string $detail, string $reference): void
{
    try {
        db()->prepare('INSERT INTO email_log (studio_id,to_address,subject,status,detail,reference,created_at) VALUES (:studio_id,:to_address,:subject,:status,:detail,:reference,:created_at)')
            ->execute([
                'studio_id' => $studioId,
                'to_address' => mb_substr($toAddress, 0, 255),
                'subject' => mb_substr($subject, 0, 255),
                'status' => $status,
                'detail' => mb_substr($detail, 0, 500),
                'reference' => mb_substr($reference, 0, 100),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
    } catch (Throwable $exception) {
        error_log('Mail log error: ' . $exception->getMessage());
    }
}

function studio_wants_email(int $studioId, string $key): bool
{
    return (bool) studio_setting($studioId, $key, false);
}

/**
 * Where the artist's notifications go. Their account email, unless they have
 * given a studio email on the Studio settings screen.
 */
function studio_notification_recipient(int $studioId): array
{
    $row = db()->prepare('SELECT u.email, u.display_name, s.name studio_name FROM studios s JOIN users u ON u.id=s.owner_user_id WHERE s.id=:id');
    $row->execute(['id' => $studioId]);
    $found = $row->fetch();
    if (!is_array($found)) return ['', ''];
    $found['display_name'] = studio_scoped_display_name($studioId, (string) $found['display_name']);
    $preferred = trim((string) studio_setting($studioId, 'studio_email', ''));
    return [$preferred !== '' ? $preferred : (string) $found['email'], (string) ($found['display_name'] ?: $found['studio_name'])];
}

function notify_artwork_inquiry(int $studioId, array $artwork, string $fromName, string $fromEmail, string $message, int $inquiryId = 0): string
{
    if (!studio_wants_email($studioId, 'email_inquiry')) return 'off';
    [$to, $name] = studio_notification_recipient($studioId);
    // With Messages, replying to this email answers the collector from the studio (owner decision, 19 October 2026).
    $replyTo = function_exists('message_inquiry_notice_reply_to') ? message_inquiry_notice_reply_to($studioId, $inquiryId, $fromEmail) : $fromEmail;
    $body = $fromName . ' asked about ' . (string) $artwork['title'] . '.' . "\n\n"
        . $message . "\n\n"
        . notify_inquiry_reply_line($replyTo, $fromName, $fromEmail) . "\n\n"
        . 'They are already on your People list, and the work now shows them under Who wants it.' . "\n\n"
        . 'Museum.Studio';
    return send_email($studioId, $to, $name, $fromName . ' asked about ' . (string) $artwork['title'], $body, 'inquiry:' . (int) $artwork['id'], $replyTo);
}

/** How to answer, in the email about a new inquiry: through the studio, or straight to the person. */
function notify_inquiry_reply_line(string $replyTo, string $fromName, string $fromEmail): string
{
    if (strcasecmp(trim($replyTo), trim($fromEmail)) === 0) return 'Reply to them at ' . $fromEmail . '.';
    return t('mail.inquiry_notice.reply', 'Reply to this email to answer {name}. Your answer is emailed from your studio and kept in Messages.', ['name' => $fromName]);
}

/** A message from the Contact page of the artist's website. Same switch and same rule as an artwork inquiry. */
function notify_contact_message(int $studioId, string $fromName, string $fromEmail, string $message, int $inquiryId = 0): string
{
    if (!studio_wants_email($studioId, 'email_inquiry')) return 'off';
    [$to, $name] = studio_notification_recipient($studioId);
    $replyTo = function_exists('message_inquiry_notice_reply_to') ? message_inquiry_notice_reply_to($studioId, $inquiryId, $fromEmail) : $fromEmail;
    $body = $fromName . ' sent you a message from the Contact page of your website.' . "\n\n"
        . $message . "\n\n"
        . notify_inquiry_reply_line($replyTo, $fromName, $fromEmail) . "\n\n"
        . 'They are already on your People list.' . "\n\n"
        . 'Museum.Studio';
    return send_email($studioId, $to, $name, 'Message from ' . $fromName . ' on your website', $body, 'contact:' . $studioId, $replyTo);
}

function notify_sale_recorded(int $studioId, array $artwork, string $buyerName, int $totalMinor, string $currency, string $paymentStatus = 'paid'): string
{
    if (!studio_wants_email($studioId, 'email_new_sale')) return 'off';
    [$to, $name] = studio_notification_recipient($studioId);
    $body = (string) $artwork['title'] . ' sold for ' . format_money($totalMinor, $currency, studio_number_style($studioId)) . '.' . "\n\n"
        . ($buyerName !== '' ? 'Collector, ' . $buyerName . '.' . "\n\n" : '')
        . ($paymentStatus === 'paid'
            ? 'The sale is on your Sales screen, and its invoice, receipt, packing slip and shipping summary are ready under Paperwork.'
            : 'The sale is waiting for payment. Its invoice, packing slip and shipping summary are ready under Paperwork; the receipt appears only after payment is recorded.') . "\n\n"
        . 'Museum.Studio';
    return send_email($studioId, $to, $name, (string) $artwork['title'] . ' sold', $body, 'sale:' . (int) $artwork['id']);
}
