<?php

declare(strict_types=1);

/**
 * Delivery reports from the mail provider (Resend).
 *
 * After Studio sends an email, Resend calls ?page=message-webhook to say what
 * happened to it: delivered, bounced, marked as spam, delayed. Studio records
 * the event and reflects the outcome on the matching email_log row, so a
 * bounced address is visible instead of silently looking "sent".
 *
 * Message bodies never arrive here. Events are only accepted with a valid
 * signature; the signing secret lives in the environment
 * (STUDIO_RESEND_WEBHOOK_SECRET) or config.local.php (mail.webhook_secret),
 * never in this repository.
 */

function email_delivery_webhook_secret(): string
{
    $env = getenv('STUDIO_RESEND_WEBHOOK_SECRET');
    if (is_string($env) && trim($env) !== '') {
        return trim($env);
    }
    return trim((string) config('mail.webhook_secret', ''));
}

/**
 * Resend signs with the Svix scheme: HMAC-SHA256 over "id.timestamp.body",
 * keyed with the base64 secret after the "whsec_" prefix, compared against
 * every "v1,<base64>" entry in the signature header. Five-minute replay window.
 */
function email_delivery_webhook_signature_valid(
    string $secret,
    string $svixId,
    string $svixTimestamp,
    string $svixSignature,
    string $body,
    ?int $now = null
): bool {
    if ($secret === '' || $svixId === '' || $svixTimestamp === '' || $svixSignature === '') {
        return false;
    }
    if (!preg_match('/^\d{1,12}$/', $svixTimestamp)) {
        return false;
    }
    $now ??= time();
    if (abs($now - (int) $svixTimestamp) > 300) {
        return false;
    }
    $encoded = str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret;
    $key = base64_decode($encoded, true);
    if ($key === false || $key === '') {
        return false;
    }
    $expected = base64_encode(hash_hmac('sha256', $svixId . '.' . $svixTimestamp . '.' . $body, $key, true));
    foreach (preg_split('/\s+/', trim($svixSignature)) ?: [] as $candidate) {
        $parts = explode(',', $candidate, 2);
        if (count($parts) !== 2 || $parts[0] !== 'v1') {
            continue;
        }
        if (hash_equals($expected, $parts[1])) {
            return true;
        }
    }
    return false;
}

/** Maps a provider event type to the status stored on email_log. Empty means "leave the row alone". */
function email_delivery_status_for_event(string $eventType): string
{
    return match ($eventType) {
        'email.delivered' => 'delivered',
        'email.bounced' => 'bounced',
        'email.complained' => 'complained',
        'email.delivery_delayed' => 'delayed',
        'email.failed' => 'failed',
        default => '',
    };
}

/** Pulls the few facts Studio keeps out of a Resend event payload. */
function email_delivery_event_facts(array $event): array
{
    $data = is_array($event['data'] ?? null) ? $event['data'] : [];
    $to = $data['to'] ?? '';
    if (is_array($to)) {
        $to = (string) ($to[0] ?? '');
    }
    $reason = '';
    if (is_array($data['bounce'] ?? null)) {
        $reason = (string) ($data['bounce']['message'] ?? $data['bounce']['type'] ?? '');
    } elseif (is_array($data['failed'] ?? null)) {
        $reason = (string) ($data['failed']['reason'] ?? '');
    }
    $occurred = (string) ($event['created_at'] ?? $data['created_at'] ?? '');
    $occurredTs = $occurred !== '' ? strtotime($occurred) : false;

    return [
        'event_type' => substr(trim((string) ($event['type'] ?? '')), 0, 60),
        'provider_email_id' => substr(trim((string) ($data['email_id'] ?? '')), 0, 120),
        'to_address' => substr(strtolower(trim((string) $to)), 0, 255),
        'subject' => substr(trim((string) ($data['subject'] ?? '')), 0, 255),
        'reason' => substr(trim($reason), 0, 500),
        'occurred_at' => gmdate('Y-m-d H:i:s', $occurredTs !== false ? $occurredTs : time()),
    ];
}

/**
 * Stores one event exactly once (the provider retries, so the event id is the
 * duplicate guard) and updates the matching send record when the provider id
 * is known. Returns a short plain-text outcome for the response body.
 */
function email_delivery_record_event(PDO $pdo, string $providerEventId, array $event): string
{
    $facts = email_delivery_event_facts($event);
    if ($facts['event_type'] === '') {
        return 'Ignored: no event type.';
    }
    $insert = $pdo->prepare(
        'INSERT IGNORE INTO email_delivery_events
            (provider, provider_event_id, event_type, provider_email_id, to_address, subject, reason, occurred_at, received_at)
         VALUES
            (:provider, :provider_event_id, :event_type, :provider_email_id, :to_address, :subject, :reason, :occurred_at, :received_at)'
    );
    $insert->execute([
        'provider' => 'resend',
        'provider_event_id' => substr($providerEventId, 0, 120),
        'event_type' => $facts['event_type'],
        'provider_email_id' => $facts['provider_email_id'],
        'to_address' => $facts['to_address'],
        'subject' => $facts['subject'],
        'reason' => $facts['reason'],
        'occurred_at' => $facts['occurred_at'],
        'received_at' => gmdate('Y-m-d H:i:s'),
    ]);
    if ($insert->rowCount() === 0) {
        return 'Already recorded.';
    }

    $status = email_delivery_status_for_event($facts['event_type']);
    if ($status !== '' && $facts['provider_email_id'] !== '' && preg_match('/^[A-Za-z0-9\-]+$/', $facts['provider_email_id'])) {
        // mail.php writes "..., id <provider id>." into detail on every accepted send.
        $note = ucfirst($status) . ($facts['reason'] !== '' ? ': ' . $facts['reason'] : '') . ' (' . $facts['occurred_at'] . ' UTC)';
        $update = $pdo->prepare(
            "UPDATE email_log
                SET status = :status,
                    detail = LEFT(CONCAT(COALESCE(detail, ''), ' ', :note), 500)
              WHERE detail LIKE :needle
                AND status IN ('sent', 'delivered', 'delayed')"
        );
        $update->execute([
            'status' => $status,
            'note' => $note,
            'needle' => '%id ' . $facts['provider_email_id'] . '.%',
        ]);
    }
    return 'Recorded.';
}

function handle_email_delivery_webhook(): never
{
    header('Content-Type: text/plain; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo 'This address only accepts delivery reports from the mail provider.';
        exit;
    }

    $secret = email_delivery_webhook_secret();
    if ($secret === '') {
        // Not configured yet. Acknowledge so the provider keeps the endpoint
        // enabled, but record nothing that could not be verified.
        error_log('Email delivery webhook: no signing secret configured, event ignored.');
        http_response_code(200);
        echo 'Ignored: delivery reports are not configured on this server yet.';
        exit;
    }

    $body = (string) file_get_contents('php://input');
    $svixId = trim((string) ($_SERVER['HTTP_SVIX_ID'] ?? ''));
    $svixTimestamp = trim((string) ($_SERVER['HTTP_SVIX_TIMESTAMP'] ?? ''));
    $svixSignature = trim((string) ($_SERVER['HTTP_SVIX_SIGNATURE'] ?? ''));
    if (!email_delivery_webhook_signature_valid($secret, $svixId, $svixTimestamp, $svixSignature, $body)) {
        error_log('Email delivery webhook: signature rejected.');
        http_response_code(400);
        echo 'Signature rejected.';
        exit;
    }

    $event = json_decode($body, true);
    if (!is_array($event)) {
        http_response_code(400);
        echo 'Unreadable event.';
        exit;
    }

    // An email that arrived at a commission's reply address is kept in that commission's conversation.
    if ((string) ($event['type'] ?? '') === 'email.received') {
        try {
            $stored = function_exists('commission_record_inbound_email') ? commission_record_inbound_email($event) : 'not handled';
            // Not a commission's address: it may be a conversation in Messages.
            if ($stored === 'not for a commission' && function_exists('message_record_inbound_email')) $stored = message_record_inbound_email($event);
            http_response_code(200);
            echo 'Received: ' . $stored;
        } catch (Throwable $fault) {
            error_log('Inbound commission email error: ' . $fault->getMessage());
            http_response_code(500);
            echo 'Could not store it.';
        }
        exit;
    }

    try {
        $outcome = email_delivery_record_event(db(), $svixId, $event);
    } catch (Throwable $fault) {
        error_log('Email delivery webhook failed: ' . get_class($fault) . ' ' . $fault->getMessage());
        http_response_code(503);
        echo 'Could not record the event, please retry.';
        exit;
    }
    http_response_code(200);
    echo $outcome;
    exit;
}
