<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__ . '/reply_format.php';
require_once __DIR__ . '/reply_photos.php';
require_once __DIR__ . '/commission_journal.php';

/**
 * One page per commission, with the whole conversation kept in Studio
 * All records are kept inside the studio (15 October 2026).
 *
 * - The artist's page: ?page=commission&id={sale id}. Progress, the
 *   conversation, money and paperwork, with the next step at the top.
 * - The collector's page: ?page=collector-commission&token={48 hex}. Since
 *   issue #693 it is their commission journal (commission_journal.php): the
 *   artist's updates with photos, read-only.
 * - The conversation is a normal email thread for the artist only, in the
 *   same design as Messages. A message the artist writes is emailed to the
 *   collector. When a reply address is connected (config mail.inbound_domain,
 *   a receiving domain at the mail provider), every email carries this
 *   commission's own reply address, and replies, or any email the artist copies
 *   to it, are stored here through the signed provider webhook. Without it,
 *   replies go to the artist's own email.
 */

const COMMISSION_MESSAGE_MAX = 5000;

function commission_find_sale(int $studioId, int $saleId): ?array
{
    $query = db()->prepare('SELECT s.*,a.title,a.inventory_id,a.height,a.width,a.depth,a.dimension_unit,a.medium_materials,a.is_sample,
        (SELECT i.storage_path FROM artwork_images i WHERE i.artwork_id=a.id AND i.sort_order=0 LIMIT 1) primary_image,
        c.name contact_name,c.email contact_email
        FROM sales s JOIN artworks a ON a.id=s.artwork_id AND a.studio_id=s.studio_id
        LEFT JOIN contacts c ON c.id=s.contact_id AND c.studio_id=s.studio_id
        WHERE s.id=:id AND s.studio_id=:studio_id AND s.is_commission=1');
    $query->execute(['id' => $saleId, 'studio_id' => $studioId]);
    $sale = $query->fetch();
    return is_array($sale) ? $sale : null;
}

/** The commission's thread row, made the first time it is needed. */
function commission_thread(int $studioId, int $saleId): array
{
    $find = db()->prepare('SELECT * FROM commission_threads WHERE studio_id=:studio_id AND sale_id=:sale_id');
    $find->execute(['studio_id' => $studioId, 'sale_id' => $saleId]);
    $thread = $find->fetch();
    if (is_array($thread)) return $thread;
    $now = gmdate('Y-m-d H:i:s');
    db()->prepare('INSERT IGNORE INTO commission_threads (studio_id,sale_id,public_token,created_at,updated_at) VALUES (:studio_id,:sale_id,:token,:created_at,:updated_at)')
        ->execute(['studio_id' => $studioId, 'sale_id' => $saleId, 'token' => bin2hex(random_bytes(24)), 'created_at' => $now, 'updated_at' => $now]);
    $find->execute(['studio_id' => $studioId, 'sale_id' => $saleId]);
    return (array) $find->fetch();
}

function commission_messages(int $studioId, int $saleId): array
{
    $query = db()->prepare('SELECT id,sale_id,sender,kind,subject,body,body_html,email_status,created_at FROM commission_messages WHERE studio_id=:studio_id AND sale_id=:sale_id ORDER BY created_at,id');
    $query->execute(['studio_id' => $studioId, 'sale_id' => $saleId]);
    return $query->fetchAll();
}

/**
 * Keeps one line of the conversation. Returns its id, 0 when there were no words.
 * $kind is a code (reply, journal); $subject and $emailStatus describe an email.
 */
function commission_add_message(int $studioId, int $saleId, string $sender, string $body, string $bodyHtml = '', string $kind = '', string $subject = '', string $emailStatus = ''): int
{
    $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
    if ($body === '') return 0;
    // The artist's formatting, cleaned again here so nothing else is ever stored.
    $bodyHtml = $bodyHtml !== '' ? reply_format_clean($bodyHtml) : '';
    if (strlen($bodyHtml) > REPLY_FORMAT_INPUT_MAX) $bodyHtml = '';
    db()->prepare('INSERT INTO commission_messages (studio_id,sale_id,sender,kind,subject,body,body_html,email_status,created_at) VALUES (:studio_id,:sale_id,:sender,:kind,:subject,:body,:body_html,:email_status,:created_at)')
        ->execute(['studio_id' => $studioId, 'sale_id' => $saleId, 'sender' => $sender, 'kind' => $kind !== '' ? $kind : null, 'subject' => $subject !== '' ? mb_substr($subject, 0, 255) : null,
            'body' => mb_substr($body, 0, COMMISSION_MESSAGE_MAX), 'body_html' => $bodyHtml !== '' ? $bodyHtml : null, 'email_status' => $emailStatus !== '' ? $emailStatus : null, 'created_at' => gmdate('Y-m-d H:i:s')]);
    return (int) db()->lastInsertId();
}

/** How the email for a line went, once it was sent. */
function commission_set_email_status(int $studioId, int $lineId, string $status): void
{
    if ($lineId < 1 || $status === '') return;
    db()->prepare('UPDATE commission_messages SET email_status=:status WHERE id=:id AND studio_id=:studio_id')->execute(['status' => $status, 'id' => $lineId, 'studio_id' => $studioId]);
}

/** A line in the conversation for something that happened, such as a payment. Never fails the action it records. */
function commission_log_event(int $studioId, int $saleId, string $text): void
{
    try { commission_add_message($studioId, $saleId, 'system', $text); } catch (Throwable $fault) { error_log('Commission event not logged: ' . $fault->getMessage()); }
}

/** Collector messages the artist has not opened yet, by sale id. */
function commission_unread_counts(int $studioId): array
{
    $query = db()->prepare("SELECT m.sale_id,COUNT(*) n FROM commission_messages m LEFT JOIN commission_threads t ON t.studio_id=m.studio_id AND t.sale_id=m.sale_id
        WHERE m.studio_id=:studio_id AND m.sender='collector' AND (t.artist_seen_at IS NULL OR m.created_at>t.artist_seen_at) GROUP BY m.sale_id");
    try { $query->execute(['studio_id' => $studioId]); } catch (Throwable) { return []; }
    $counts = [];
    foreach ($query->fetchAll() as $row) $counts[(int) $row['sale_id']] = (int) $row['n'];
    return $counts;
}

function commission_collector_url(array $thread): string
{
    return absolute_url(url('collector-commission', ['token' => (string) $thread['public_token']]));
}

/** This commission's own reply address, only when a receiving domain is connected. */
function commission_reply_address(array $thread): string
{
    $domain = strtolower(trim((string) config('mail.inbound_domain', '')));
    if ($domain === '' || !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain)) return '';
    return 'c-' . (string) $thread['public_token'] . '@' . $domain;
}

function commission_is_sample(array $sale): bool
{
    return function_exists('sample_artwork_is_sample') && sample_artwork_is_sample(['id' => $sale['artwork_id'], 'studio_id' => $sale['studio_id'], 'is_sample' => $sale['is_sample'] ?? 0]);
}

function commission_size_text(array $sale): string
{
    $parts = array_filter([(float) ($sale['height'] ?? 0), (float) ($sale['width'] ?? 0), (float) ($sale['depth'] ?? 0)], static fn (float $v): bool => $v > 0);
    if (!$parts) return '';
    return implode(' × ', array_map(static fn (float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.'), $parts)) . ' ' . (string) ($sale['dimension_unit'] ?: 'in');
}

/** The steps a commission goes through, each with its date once reached. */
function commission_steps(array $sale, array $thread, int $studioId): array
{
    $payments = db()->prepare("SELECT amount_minor,paid_on FROM sale_payments WHERE studio_id=:studio_id AND sale_id=:sale_id AND status='received' ORDER BY paid_on,id");
    $payments->execute(['studio_id' => $studioId, 'sale_id' => (int) $sale['id']]);
    $rows = $payments->fetchAll();
    $state = commission_state($sale, array_sum(array_map(static fn (array $r): int => (int) $r['amount_minor'], $rows)));
    $depositOn = null;
    $balanceOn = null;
    $running = 0;
    foreach ($rows as $row) {
        $running += (int) $row['amount_minor'];
        if ($depositOn === null && $running >= $state['deposit']) $depositOn = (string) $row['paid_on'];
        if ($balanceOn === null && $running >= $state['total']) $balanceOn = (string) $row['paid_on'];
    }
    $shipped = in_array((string) $sale['fulfillment_status'], ['shipped', 'delivered'], true);
    $date = static fn (?string $d): string => $d ? studio_format_date('M j, Y', $d, $studioId) : '';
    return [
        ['Agreed', $date((string) ($sale['sold_on'] ?: $sale['created_at'])), true],
        ['Deposit received', $date($depositOn), $depositOn !== null],
        ['In progress', $date($depositOn), $depositOn !== null],
        ['Finished', $date($thread['finished_at'] ?? null), !empty($thread['finished_at'])],
        ['Balance received', $date($balanceOn), $balanceOn !== null],
        ['Shipped', $shipped ? $date((string) $sale['updated_at']) : '', $shipped],
    ];
}

/* ---------- Email ---------- */

function commission_email_collector(array $sale, array $thread, string $message, int $studioId, string $messageHtml = '', array $photos = []): string
{
    $to = trim((string) ($sale['contact_email'] ?? ''));
    if ($to === '' || commission_is_sample($sale)) return 'skipped';
    [$artistEmail, $artistName] = studio_notification_recipient($studioId);
    $studioRow = db()->prepare('SELECT name FROM studios WHERE id=:id');
    $studioRow->execute(['id' => $studioId]);
    $studioName = (string) ($studioRow->fetchColumn() ?: $artistName);
    $reply = commission_reply_address($thread);
    $link = commission_collector_url($thread);
    $footer = t('commission.email.footer', 'Reply to this email to answer. Follow the work on your commission journal:') . "\n" . $link;
    $body = $message . "\n\n"
        . ($photos ? reply_photos_email_text(count($photos)) . "\n\n" : '')
        . '— ' . $artistName . "\n\n"
        . $footer;
    // Photos go to the collector as JPG inside the email; Studio keeps the WebP.
    try {
        $attachments = $photos ? reply_photos_email_attachments($photos) : [];
    } catch (Throwable $fault) {
        error_log('Commission photos not attached: ' . $fault->getMessage());
        return 'failed';
    }
    $bodyHtml = $messageHtml !== '' || $attachments ? reply_format_email_html($messageHtml !== '' ? $messageHtml : reply_format_from_text($message), [$artistName, $footer], reply_photos_email_html($attachments)) : '';
    return send_email($studioId, $to, (string) ($sale['contact_name'] ?? ''), 'About your commission: ' . (string) $sale['title'], $body,
        'commission:' . (int) $sale['id'], $reply !== '' ? $reply : $artistEmail, $bodyHtml, $studioName, $attachments);
}

function commission_email_artist(array $sale, string $message, int $studioId, string $from): string
{
    [$to, $name] = studio_notification_recipient($studioId);
    $body = $from . ' wrote about the commission ' . (string) $sale['title'] . ':' . "\n\n"
        . $message . "\n\n"
        . 'Open the commission to answer. The whole conversation is kept there:' . "\n"
        . absolute_url(url('commission', ['id' => (int) $sale['id']]));
    return send_email($studioId, $to, $name, $from . ' wrote about ' . (string) $sale['title'], $body, 'commission:' . (int) $sale['id']);
}

/**
 * An email that arrived at a commission's reply address (Resend email.received,
 * already signature-checked by the webhook). Stored in the conversation.
 */
function commission_record_inbound_email(array $event): string
{
    $emailId = trim((string) ($event['data']['email_id'] ?? $event['data']['id'] ?? ''));
    $addresses = array_merge((array) ($event['data']['to'] ?? []), (array) ($event['data']['cc'] ?? []), (array) ($event['data']['bcc'] ?? []));
    $token = '';
    foreach ($addresses as $address) {
        if (preg_match('/c-([a-f0-9]{48})@/i', (string) $address, $match)) { $token = strtolower($match[1]); break; }
    }
    if ($token === '') return 'not for a commission';
    $query = db()->prepare('SELECT studio_id,sale_id FROM commission_threads WHERE public_token=:token');
    $query->execute(['token' => $token]);
    $thread = $query->fetch();
    if (!is_array($thread)) return 'unknown commission';
    $studioId = (int) $thread['studio_id'];
    $saleId = (int) $thread['sale_id'];
    $sale = commission_find_sale($studioId, $saleId);
    if ($sale === null) return 'unknown commission';

    $text = trim((string) ($event['data']['text'] ?? ''));
    $fromHeader = (string) ($event['data']['from'] ?? '');
    if ($text === '' && $emailId !== '' && preg_match('/^[A-Za-z0-9\-]{1,80}$/', $emailId)) {
        $full = commission_fetch_received_email($emailId);
        $text = trim((string) ($full['text'] ?? ''));
        if ($text === '' && !empty($full['html']) && !str_starts_with((string) $full['html'], 'data:')) $text = trim(html_entity_decode(strip_tags((string) $full['html']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($fromHeader === '') $fromHeader = (string) ($full['from'] ?? '');
    }
    $text = commission_strip_quoted_reply($text);
    // Photos in their email are kept with the conversation (resized, WebP); nothing else is kept.
    [$photos, $leftOut] = reply_photos_from_email($studioId, $event);
    if ($text === '' && $photos) $text = reply_photos_only_words(count($photos));
    if ($text === '') return 'empty';
    if ($leftOut > 0) $text .= "\n\n" . reply_photos_left_out_line($leftOut);
    preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $fromHeader, $fromMatch);
    $fromAddress = strtolower($fromMatch[0] ?? '');
    [$artistEmail] = studio_notification_recipient($studioId);
    $sender = $fromAddress !== '' && $fromAddress === strtolower(trim((string) $artistEmail)) ? 'artist' : 'collector';
    if ($sender === 'collector' && $fromAddress !== '' && $fromAddress !== strtolower(trim((string) $sale['contact_email']))) {
        $text = 'From ' . $fromAddress . ":\n" . $text;
    }
    try {
        $lineId = commission_add_message($studioId, $saleId, $sender, $text, '', 'reply');
        if ($photos) reply_photos_attach($studioId, 'commission', $lineId, $saleId, $sender, $photos);
    } catch (Throwable $fault) {
        reply_photos_discard($photos);
        throw $fault;
    }
    if ($sender === 'collector') commission_email_artist($sale, $text, $studioId, (string) ($sale['contact_name'] ?: 'Your collector'));
    return 'stored';
}

function commission_fetch_received_email(string $emailId): array
{
    if (mail_provider() !== 'resend' || mail_receiving_api_key() === '') return [];
    $handle = curl_init('https://api.resend.com/emails/receiving/' . rawurlencode($emailId));
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . mail_receiving_api_key(), 'User-Agent: StudioOperations/' . APP_VERSION],
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    $response = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    if (!is_string($response) || $status < 200 || $status >= 300) return [];
    $decoded = json_decode($response, true);
    return is_array($decoded) ? $decoded : [];
}

/** Keeps what the person wrote and drops the quoted earlier email under it. */
function commission_strip_quoted_reply(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $lines = explode("\n", $text);
    $kept = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if (preg_match('/^On .{4,200}wrote:$/', $trimmed) || preg_match('/^-{2,}\s*Original Message\s*-{2,}$/i', $trimmed)
            || preg_match('/^From:\s.+/i', $trimmed) && $kept !== [] || str_starts_with($trimmed, '>')) {
            break;
        }
        $kept[] = $line;
    }
    return trim(implode("\n", $kept));
}

/* ---------- Actions ---------- */

function handle_commission_page(array $user): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') return;
    verify_csrf();
    $studioId = (int) $user['studio_id'];
    $saleId = (int) ($_GET['id'] ?? 0);
    $back = url('commission', ['id' => $saleId]);
    try {
        $sale = commission_find_sale($studioId, $saleId);
        if ($sale === null) throw new InvalidArgumentException('That commission could not be found.');
        $thread = commission_thread($studioId, $saleId);
        $action = (string) ($_POST['commission_action'] ?? '');
        if ($action === 'message') {
            [$message, $messageHtml] = reply_format_from_post((string) ($_POST['message'] ?? ''), (string) ($_POST['message_html'] ?? ''));
            if ($message === '') throw new InvalidArgumentException('Write a message first.');
            if (mb_strlen($message) > COMMISSION_MESSAGE_MAX) throw new InvalidArgumentException('That message is too long. Keep it under 5,000 characters.');
            // Photos first: one that cannot be used stops the message with one plain line, before anything is sent.
            $photos = reply_photos_prepare($studioId, (int) $sale['artwork_id'], reply_photos_from_request());
            try {
                $lineId = commission_add_message($studioId, $saleId, 'artist', $message, $messageHtml, 'reply');
                reply_photos_attach($studioId, 'commission', $lineId, $saleId, 'artist', $photos);
            } catch (Throwable $fault) {
                reply_photos_discard($photos);
                throw $fault;
            }
            $sent = commission_email_collector($sale, $thread, $message, $studioId, $messageHtml, $photos);
            commission_set_email_status($studioId, $lineId, $sent === 'skipped' && commission_is_sample($sale) ? '' : $sent);
            flash('success', match ($sent) {
                'sent' => 'Sent. ' . ($sale['contact_name'] ?: 'Your collector') . ' got it by email, and it is kept here.',
                'skipped' => trim((string) $sale['contact_email']) === '' ? 'Kept here. Add an email for ' . ($sale['contact_name'] ?: 'this collector') . ' under People to send it to them.' : 'Kept here.',
                default => 'Kept here. The email could not be sent just now, so copy the link to their page and send it yourself.',
            });
        } elseif ($action === 'finished' || $action === 'not-finished') {
            $finished = $action === 'finished';
            db()->prepare('UPDATE commission_threads SET finished_at=:finished_at,updated_at=:updated_at WHERE id=:id')
                ->execute(['finished_at' => $finished ? gmdate('Y-m-d H:i:s') : null, 'updated_at' => gmdate('Y-m-d H:i:s'), 'id' => (int) $thread['id']]);
            if ($finished) commission_log_event($studioId, $saleId, 'The work is finished.');
            flash('success', $finished ? 'Marked finished. The balance invoice is ready to send.' : 'Marked not finished yet.');
        } elseif ($action === 'journal-publish') {
            // The commission journal (issue #693). The server enforces every limit; the form only helps.
            $back = url('commission', ['id' => $saleId]) . '#journal';
            $published = commission_journal_publish($studioId, $sale, $thread, (string) ($_POST['journal_words'] ?? ''), (string) ($_POST['journal_layout'] ?? ''), strtolower(trim((string) ($_POST['journal_key'] ?? ''))), reply_photos_from_request());
            [$tone, $line] = commission_journal_flash($published['status'], $published['duplicate'], (string) ($sale['contact_name'] ?? ''));
            flash($tone, $line);
        } elseif ($action === 'journal-delete') {
            $back = url('commission', ['id' => $saleId]) . '#journal';
            flash('success', commission_journal_delete($studioId, $saleId, (int) ($_POST['journal_entry_id'] ?? 0))
                ? t('commission_journal.deleted', 'The update was deleted. It is no longer on the journal.')
                : t('commission_journal.delete_missing', 'That update was already deleted.'));
        }
    } catch (InvalidArgumentException $error) {
        flash('error', $error->getMessage());
    }
    redirect($back);
}

/* ---------- The artist's page ---------- */

function render_commission_page(array $user, int $saleId): void
{
    $studioId = (int) $user['studio_id'];
    $sale = commission_find_sale($studioId, $saleId);
    if ($sale === null) { http_response_code(404); render_not_found($user); return; }
    $currency = (string) ($sale['currency_code'] ?: $user['currency_code']);
    $thread = commission_thread($studioId, $saleId);
    db()->prepare('UPDATE commission_threads SET artist_seen_at=:now WHERE id=:id')->execute(['now' => gmdate('Y-m-d H:i:s'), 'id' => (int) $thread['id']]);
    $paid = commission_paid_minor($studioId, $saleId);
    $state = commission_state($sale, $paid);
    $open = (string) $sale['status'] === 'unpaid';
    $messages = commission_messages($studioId, $saleId);
    $steps = commission_steps($sale, $thread, $studioId);
    $collector = (string) ($sale['contact_name'] ?: 'Your collector');
    $first = $collector;
    $collectorLink = commission_collector_url($thread);
    $replyAddress = commission_reply_address($thread);
    $size = commission_size_text($sale);
    $lead = implode(', ', array_filter([(string) $sale['title'], $size, trim((string) $sale['medium_materials'])])) . '. '
        . 'Agreed ' . studio_format_date('M j, Y', (string) ($sale['sold_on'] ?: $sale['created_at']), $studioId) . ' for ' . format_money($state['total'], $currency) . '.'
        . (!empty($sale['commission_delivery_on']) ? ' Expected delivery ' . studio_format_date('M j, Y', (string) $sale['commission_delivery_on'], $studioId) . '.' : '');

    // The one next step, the rest behind ••• (the calm pattern used on Sales).
    $next = '';
    $after = '';
    $more = [];
    if ($open) {
        $parts = commission_sale_action_parts($sale, $state, $currency);
        $next = $parts['next'];
        $after = str_replace('name="module_action" value="commission-payment">', 'name="module_action" value="commission-payment"><input type="hidden" name="return_commission" value="' . $saleId . '">', $parts['after']);
    } elseif ((string) $sale['status'] === 'paid' && !in_array((string) $sale['fulfillment_status'], ['shipped', 'delivered'], true)) {
        $next = '<button class="sale-action sale-action--next" type="button" data-dialog-open="ship-sale-' . $saleId . '">Mark as shipped</button>';
        $after = str_replace('name="module_action" value="fulfillment">', 'name="module_action" value="fulfillment"><input type="hidden" name="return_commission" value="' . $saleId . '">', sale_ship_dialog($sale));
    }
    $more[] = '<button class="ui-menu-item" type="button" data-copy-text="' . h($collectorLink) . '">Copy ' . h($first) . '’s link<small>their page for this commission</small></button>';
    if ($replyAddress !== '') $more[] = '<button class="ui-menu-item" type="button" data-copy-text="' . h($replyAddress) . '">Copy the reply address<small>copy it on any email to keep it here</small></button>';
    $more[] = '<a class="ui-menu-item" target="_blank" href="' . h(url('collector-commission', ['token' => (string) $thread['public_token']])) . '">' . h(t('commission_journal.see', 'See the journal')) . '<small>' . h(t('commission_journal.see_hint', 'opens {name}\'s private page', ['name' => $first])) . '</small></a>';
    $more[] = '<a class="ui-menu-item" href="' . h(url('artwork', ['id' => (int) $sale['artwork_id']])) . '">Open the artwork<small>facts, images and paperwork</small></a>';

    render_app_start($user, 'Commission · ' . (string) $sale['title'], 'sales', true, 'sales-page');
    ?>
    <div class="rent-detail cjob-detail">
      <a class="back-link" href="<?= h(url('sales', ['view' => 'commissions'])) ?>">← Commissions</a>
      <div class="page-heading module-heading rent-head">
        <div>
          <p class="eyebrow">COMMISSION <?= h((string) $sale['inventory_id']) ?> <span class="sale-pill" style="background:#f2f5f1;border-color:#cbd4c7;color:#4a5a48"><?= h(match (true) { $state['key'] === 'deposit' && $open => 'Deposit due', $open => 'In progress', in_array((string) $sale['fulfillment_status'], ['shipped', 'delivered'], true) => 'Shipped', default => 'Paid in full' }) ?></span></p>
          <h1><?= h($collector) ?></h1>
          <p><?= h($lead) ?></p>
        </div>
        <div class="sales-heading-actions rent-head-actions"><?= $next ?><details class="ui-menu sale-more"><summary class="ui-more-button" aria-label="More for this commission"><span aria-hidden="true">•••</span></summary><div class="ui-menu-panel ui-menu-panel--wide"><?= implode('', $more) ?></div></details></div>
      </div>
      <?= $after ?>

      <section class="module-card cjob-progress">
        <h2>Progress</h2>
        <ol class="cjob-steps">
          <?php foreach ($steps as $i => [$label, $when, $done]): ?>
          <li class="<?= $done ? 'is-done' : '' ?>"><span class="cjob-dot" aria-hidden="true"><?= $done ? '✓' : '' ?></span><strong><?= h($label) ?></strong><small><?= h($when !== '' ? $when : ($label === 'Finished' && !$locked && $state['key'] === 'balance' && $open ? '' : 'Not yet')) ?></small>
            <?php if ($label === 'Finished' && $open && $state['key'] === 'balance'): ?>
            <form method="post" action="<?= h(url('commission', ['id' => $saleId])) ?>"><?= csrf_field() ?><input type="hidden" name="commission_action" value="<?= $done ? 'not-finished' : 'finished' ?>"><button class="cjob-step-button" type="submit"><?= $done ? 'Undo' : 'Mark it finished' ?></button></form>
            <?php endif ?>
          </li>
          <?php endforeach ?>
        </ol>
        <?php $timeline = reply_photos_for_commission($studioId, $saleId); if ($timeline): ?>
        <div class="cjob-photos">
          <h3>Photos</h3>
          <div class="cjob-photos-row">
            <?php foreach ($timeline as $photo): ?>
            <a class="cjob-photo" href="<?= h(reply_photo_url($photo)) ?>" target="_blank" rel="noopener"><img src="<?= h(reply_photo_url($photo)) ?>" alt="" loading="lazy"><small><?= h(studio_format_date('M j', (string) $photo['created_at'], $studioId) . ' · ' . ((string) $photo['sender'] === 'artist' ? 'You' : $first)) ?></small></a>
            <?php endforeach ?>
          </div>
        </div>
        <?php endif ?>
      </section>

      <?= commission_journal_section($studioId, $sale, $thread) ?>

      <section class="module-card cjob-conversation" id="conversation">
        <h2>Conversation with <?= h($first) ?></h2>
        <p class="cjob-note"><?= h(trim((string) $sale['contact_email']) !== ''
            ? t('commission.thread.note', 'Every email between you and {name} about this commission is kept here, with the date. Only you see it.', ['name' => $first]) . ' ' . ($replyAddress !== ''
                ? t('commission.thread.note_replies', '{name} answers by replying to your email, and the answer lands here.', ['name' => $first])
                : t('commission.thread.note_replies_off', 'Their answers go to your own email.'))
            : t('commission.thread.note_no_email', 'Everything you write is kept here, with the date. Add an email for {name} under People so they get each message.', ['name' => $first])) ?></p>
        <?php render_commission_thread($messages, 'artist', $collector, $studioId); ?>
        
        <form class="cjob-reply" method="post" enctype="multipart/form-data" action="<?= h(url('commission', ['id' => $saleId])) ?>#conversation"><?= csrf_field() ?><input type="hidden" name="commission_action" value="message">
          <label class="visually-hidden" for="cjob-message">Message to <?= h($first) ?></label>
          <textarea id="cjob-message" name="message" rows="3" maxlength="<?= COMMISSION_MESSAGE_MAX ?>" placeholder="Write to <?= h($first) ?>…" required></textarea>
          <?= reply_format_toolbar() ?>
          <?= reply_photos_picker($studioId, (int) $sale['artwork_id']) ?>
          <div class="msg-reply-actions"><?= reply_photos_button() ?><div class="msg-reply-send"><?= reply_format_toggle() ?><button class="people-save" type="submit"><?= h(t('messages.reply.send', 'Reply in email')) ?></button></div></div>
          <small class="cjob-reply-sent"><?= h(trim((string) $sale['contact_email']) !== '' ? 'Sent to ' . (string) $sale['contact_email'] . ' and kept here.' : 'Kept here.') ?></small>
        </form>
        
      </section>

      <section class="module-card">
        <h2>Money</h2>
        <div class="rent-rows">
          <div><span>Agreed price<small>for the work</small></span><b><?= h(format_money((int) $sale['artwork_minor'], $currency)) ?></b><span></span></div>
          <div><span>Deposit, <?= h(commission_percent_label($state['percent'])) ?><small>before work starts</small></span><b><?= h(format_money($state['deposit'], $currency)) ?></b><span class="rent-row-act"><?= studio_rental_pill($state['paid'] >= $state['deposit'] ? 'Received' : 'Due', $state['paid'] >= $state['deposit'] ? 'sage' : 'taupe') ?></span></div>
          <div><span>Balance<small>before shipping</small></span><b><?= h(format_money($state['balance'], $currency)) ?></b><span class="rent-row-act"><?= studio_rental_pill(!$open ? 'Received' : ($state['key'] === 'balance' ? 'Due' : 'Later'), !$open ? 'sage' : 'taupe') ?></span></div>
          <div><span>Shipping<small>quoted separately</small></span><b><?= (int) $sale['shipping_minor'] > 0 ? h(format_money((int) $sale['shipping_minor'], $currency)) : '' ?></b><span></span></div>
          <div class="rent-total"><span>Still to come<small><?= h(format_money($state['paid'], $currency)) ?> received so far</small></span><b><?= h(format_money($open ? $state['total'] - $state['paid'] : 0, $currency)) ?></b><span></span></div>
        </div>
      </section>

      <section class="module-card">
        <h2>Paperwork</h2>
        <div class="record-locked-docs cjob-docs">
          <?php foreach (COMMISSION_DOCUMENT_TYPES as $type => $label):
              $ready = match ($type) { 'deposit-invoice' => true, 'deposit-receipt', 'balance-invoice' => $state['paid'] >= $state['deposit'], 'balance-receipt' => !$open, default => false }; ?>
          <?php if ($ready): ?><a target="_blank" href="<?= h(commission_document_url($sale, $type)) ?>"><strong><?= h($label) ?></strong><small>Open and print</small></a><?php else: ?><span><strong><?= h($label) ?></strong><small><?= $type === 'balance-receipt' ? 'After the balance is paid' : 'After the deposit is paid' ?></small></span><?php endif ?>
          <?php endforeach ?>
        </div>
      </section>
    </div>
    <?php
    render_app_end();
}

/**
 * The commission's emails as one email thread, in the same design as Messages
 * (message_email_cards_html). Each email the artist sent, each answer the
 * collector emailed back, each journal update email, and the quiet dated lines
 * for what happened, such as a payment.
 */
function render_commission_thread(array $messages, string $viewer, string $collectorName, int $studioId): void
{
    $photos = reply_photos_for($studioId, 'commission', array_column($messages, 'id'));
    $saleId = (int) ($messages[0]['sale_id'] ?? 0);
    $journal = [];
    $token = '';
    if ($viewer === 'artist' && $saleId > 0) {
        $journal = commission_journal_entries_by_message($studioId, $saleId);
        $token = (string) (commission_thread($studioId, $saleId)['public_token'] ?? '');
    }
    $cards = [];
    foreach ($messages as $message) {
        $sender = (string) $message['sender'];
        $kind = (string) ($message['kind'] ?? '');
        $lineId = (int) $message['id'];
        $extra = $viewer === 'artist' ? reply_photos_html($photos[$lineId] ?? []) : reply_photos_count_line(count($photos[$lineId] ?? []));
        // A journal update email shows the photo the email carried, from the journal while the update is there.
        if ($kind === 'journal' && isset($journal[$lineId]) && $journal[$lineId]['photos'] && $token !== '') {
            $first = $journal[$lineId]['photos'][0];
            $extra .= '<div class="reply-photos reply-photos--1"><a class="reply-photo" href="' . h(url('collector-commission', ['token' => $token]) . '#update-' . (int) $journal[$lineId]['id']) . '" target="_blank" rel="noopener"><img src="' . h(commission_journal_photo_url($token, $first)) . '" width="' . (int) $first['pixel_width'] . '" height="' . (int) $first['pixel_height'] . '" loading="lazy" alt="' . h(t('reply_photos.alt', 'Photo {number}', ['number' => 1])) . '"></a></div>';
        }
        $cards[] = [
            'sender' => $sender,
            'who' => $sender === 'artist' ? ($viewer === 'artist' ? t('messages.you', 'You') : t('commission.thread.artist', 'The artist')) : ($viewer === 'collector' ? t('messages.you', 'You') : $collectorName),
            'kind' => $kind === 'journal' ? t('commission.thread.kind.journal', 'Journal update') : message_kind_label($kind),
            'created_at' => (string) $message['created_at'],
            'preview' => $kind === 'journal' && (string) ($message['subject'] ?? '') !== '' ? (string) $message['subject'] : (string) $message['body'],
            'body_html' => $sender === 'artist' && (string) ($message['body_html'] ?? '') !== '' && ($formatted = reply_format_display((string) $message['body_html'])) !== '' ? $formatted : nl2br(h((string) $message['body'])),
            'extra_html' => $extra,
            'status' => $sender === 'artist' && $viewer === 'artist' ? message_status_label($message['email_status'] ?? null) : '',
        ];
    }
    if (!$cards) { echo '<p class="cjob-empty">' . h(t('commission.thread.empty', 'No emails yet.')) . '</p>'; return; }
    echo message_email_cards_html($cards, $studioId);
}

/* ---------- The collector's page ---------- */

function render_collector_commission(): void
{
    // Since issue #693 the collector's page is their commission journal: read-only, never indexed.
    commission_journal_render_page();
}
