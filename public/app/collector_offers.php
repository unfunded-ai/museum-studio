<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;


/*
 * Make an offer (owner decision, 16 October 2026, issue #657).
 *
 * A collector proposes a price on a public artwork page. It is kept as a
 * private_prices row with status 'offered' and origin 'collector', so the
 * artist answers it from the same Private prices list, the work's Who wants it
 * tab and Messages. There is no second offer system.
 *
 * - offered:  waiting for the artist. The work stays for sale.
 * - accept:   status 'accepted', the work is held, the collector is emailed the
 *             price page, where they can pay when checkout is available.
 * - counter:  the artist's price replaces the amount and the row becomes an
 *             ordinary open private price ('active') the collector can accept.
 * - decline:  status 'declined'.
 */

const COLLECTOR_OFFERS_PER_STUDIO_HOUR = 20;

function collector_offers_enabled(int $studioId): bool
{
    return $studioId > 0;
}

/** Whether a collector may propose a price for this work right now. */
function collector_offer_allowed(array $studio, array $artwork): bool
{
    return collector_offers_enabled((int) $studio['id'])
        && empty($artwork['is_sample']) && !sample_artwork_is_sample($artwork)
        && (string) ($artwork['availability_status'] ?? '') === 'available'
        && (string) ($artwork['record_status'] ?? '') === 'published'
        && (int) ($artwork['public_site_visible'] ?? 0) === 1
        && (string) ($artwork['catalogue_status'] ?? 'active') === 'active'
        && preg_match('/^[A-Z]{3}$/', (string) ($artwork['currency_code'] ?? '')) === 1;
}

function collector_offer_status_label(string $status): string
{
    return match ($status) {
        'offered' => t('offers.status.offered', 'Offer received'),
        'active' => t('offers.status.active', 'Open'),
        'accepted' => t('offers.status.accepted', 'Taken'),
        'declined' => t('offers.status.declined', 'Turned down'),
        'withdrawn' => t('offers.status.withdrawn', 'Withdrawn'),
        default => ucfirst($status),
    };
}

/** The collector's own words for the offer, kept in Messages and copied to them. */
function collector_offer_message_text(string $amount, string $title, string $note): string
{
    $line = t('offers.message', 'I would like to offer {amount} for {title}.', ['amount' => $amount, 'title' => $title]);
    return $note !== '' ? $line . "\n\n" . $note : $line;
}

/** A posted offer from the public artwork page. Refused on the server when the plan does not include it. */
function handle_public_offer(array $studio, array $artwork): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || ($_POST['offer_form'] ?? '') !== '1') return;
    verify_csrf();
    $studioId = (int) $studio['id'];
    if (!collector_offers_enabled($studioId)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo t('offers.refused', 'This studio is not taking offers right now.');
        exit;
    }
    if (!collector_offer_allowed($studio, $artwork)) {
        flash('error', t('offers.unavailable', 'This work is not taking offers right now.'));
        redirect(public_artwork_link($artwork));
    }
    $name = trim((string) ($_POST['name'] ?? ''));
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $note = trim((string) ($_POST['message'] ?? ''));
    $amountRaw = trim((string) ($_POST['offer_amount'] ?? ''));
    $_SESSION['public_offer_old'] = ['studio_id' => $studioId, 'artwork_id' => (int) $artwork['id'], 'name' => mb_substr($name, 0, 255), 'email' => mb_substr($email, 0, 254), 'message' => mb_substr($note, 0, 2000), 'amount' => mb_substr($amountRaw, 0, 20)];
    $back = public_artwork_link($artwork, ['offer' => 1]) . '#artwork-offer';
    try { $amountMinor = money_to_minor($amountRaw); } catch (Throwable) { $amountMinor = 0; }
    if ($name === '' || mb_strlen($name) > 255 || mb_strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($note) > 2000) {
        flash('error', t('offers.invalid_person', 'Add your name and a valid email. A note can be up to 2,000 characters.'));
        redirect($back);
    }
    if ($amountMinor < 1) {
        flash('error', t('offers.invalid_amount', 'Enter the price you would like to offer, for example 1500.'));
        redirect($back);
    }
    $now = gmdate('Y-m-d H:i:s');
    $recent = db()->prepare("SELECT COUNT(*) FROM private_prices WHERE studio_id=:studio_id AND origin='collector' AND created_at>=:since");
    $recent->execute(['studio_id' => $studioId, 'since' => gmdate('Y-m-d H:i:s', time() - 3600)]);
    if ((int) $recent->fetchColumn() >= COLLECTOR_OFFERS_PER_STUDIO_HOUR) {
        flash('error', t('offers.busy', 'The studio has received many offers in the last hour. Please try again a little later.'));
        redirect($back);
    }
    $lookup = db()->prepare('SELECT id FROM contacts WHERE studio_id=:studio_id AND email=:email ORDER BY id LIMIT 1');
    $lookup->execute(['studio_id' => $studioId, 'email' => $email]);
    $contactId = (int) $lookup->fetchColumn();
    if ($contactId > 0) {
        $waiting = db()->prepare("SELECT COUNT(*) FROM private_prices WHERE studio_id=:studio_id AND artwork_id=:artwork_id AND contact_id=:contact_id AND status='offered'");
        $waiting->execute(['studio_id' => $studioId, 'artwork_id' => (int) $artwork['id'], 'contact_id' => $contactId]);
        if ((int) $waiting->fetchColumn() > 0) {
            unset($_SESSION['public_offer_old']);
            flash('notice', t('offers.already', 'Your offer on this work is already with the artist. You will hear back by email.'));
            redirect(public_artwork_link($artwork));
        }
    }
    $amountText = format_money($amountMinor, (string) $artwork['currency_code']);
    $message = collector_offer_message_text($amountText, (string) $artwork['title'], $note);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($contactId < 1) {
            $pdo->prepare('INSERT INTO contacts (studio_id,name,email,country_code,contact_type,source_text,preferred_contact,notes,created_at,updated_at) VALUES (:studio_id,:name,:email,:country,:type,:source,:preferred,:notes,:created_at,:updated_at)')->execute(['studio_id' => $studioId, 'name' => $name, 'email' => $email, 'country' => 'US', 'type' => 'interested', 'source' => 'Public gallery offer', 'preferred' => 'email', 'notes' => $message, 'created_at' => $now, 'updated_at' => $now]);
            $contactId = (int) $pdo->lastInsertId();
        }
        $pdo->prepare('INSERT INTO gallery_inquiries (studio_id,artwork_id,contact_id,wall_view_id,name,email,message,status,created_at) VALUES (:studio_id,:artwork_id,:contact_id,NULL,:name,:email,:message,:status,:created_at)')->execute(['studio_id' => $studioId, 'artwork_id' => (int) $artwork['id'], 'contact_id' => $contactId, 'name' => $name, 'email' => $email, 'message' => $message, 'status' => 'new', 'created_at' => $now]);
        $inquiryId = (int) $pdo->lastInsertId();
        $shipping = shipping_pricing_agreement($artwork, '');
        $pdo->prepare('INSERT INTO private_prices (studio_id,artwork_id,contact_id,public_token,pricing_mode,price_minor,shipping_minor,shipping_price_mode,shipping_terms_note,discount_percent,currency_code,status,expires_on,private_note,origin,offered_minor,inquiry_id,created_at,updated_at) VALUES (:studio_id,:artwork_id,:contact_id,:token,:mode,:price,:shipping,:shipping_mode,:shipping_note,NULL,:currency,:status,NULL,NULL,:origin,:offered,:inquiry_id,:created_at,:updated_at)')->execute([
            'studio_id' => $studioId, 'artwork_id' => (int) $artwork['id'], 'contact_id' => $contactId, 'token' => studio_token(), 'mode' => 'exact',
            'price' => $amountMinor, 'shipping' => (int) ($shipping['charge_minor'] ?? 0), 'shipping_mode' => (string) $shipping['mode'], 'shipping_note' => $shipping['note'] ?? null,
            'currency' => (string) $artwork['currency_code'], 'status' => 'offered', 'origin' => 'collector', 'offered' => $amountMinor, 'inquiry_id' => $inquiryId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $priceId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO artwork_interests (studio_id,artwork_id,contact_id,interest_level,notes,created_at,updated_at) VALUES (:studio_id,:artwork_id,:contact_id,:level,:notes,:created_at,:updated_at) ON DUPLICATE KEY UPDATE notes=VALUES(notes),updated_at=VALUES(updated_at)')->execute(['studio_id' => $studioId, 'artwork_id' => (int) $artwork['id'], 'contact_id' => $contactId, 'level' => 'interested', 'notes' => $message, 'created_at' => $now, 'updated_at' => $now]);
        $pdo->commit();
    } catch (Throwable $fault) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Collector offer error: ' . $fault->getMessage());
        flash('error', t('offers.failed', 'Your offer could not be sent. Please try again.'));
        redirect($back);
    }
    audit_event('private_price.offered', null, $studioId, ['private_price_id' => $priceId]);
    // The collector's copy of their offer, with the amount, kept in Messages. A mail fault never loses the offer.
    if (function_exists('message_on_inquiry_saved')) message_on_inquiry_saved($studioId, $inquiryId, $amountText);
    try { notify_artwork_inquiry($studioId, $artwork, $name, $email, $message, $inquiryId); }
    catch (Throwable $mailFault) { error_log('Offer notification error: ' . $mailFault->getMessage()); }
    unset($_SESSION['public_offer_old']);
    flash('success', t('offers.sent', 'Your offer was sent. The artist will answer you by email.'));
    redirect(public_artwork_link($artwork));
}

/** The absolute address of a private price page, for an email. */
function collector_offer_page_url(array $offer): string
{
    return absolute_url(url('public-price', ['token' => (string) $offer['public_token']]));
}

/**
 * The artist answers a collector's offer: accept, counter or decline.
 * Returns the flash line. Throws InvalidArgumentException for the artist to read.
 */
function collector_offer_answer(int $studioId, int $userId, int $priceId, string $answer, string $counterAmount = '', string $note = ''): string
{
    if (!in_array($answer, ['accept', 'counter', 'decline'], true)) throw new InvalidArgumentException(t('offers.answer.unknown', 'Choose accept, counter or decline.'));
    $note = trim($note);
    if (mb_strlen($note) > 2000) throw new InvalidArgumentException(t('offers.answer.long', 'Keep the note under 2,000 characters.'));
    $counterMinor = 0;
    if ($answer === 'counter') {
        try { $counterMinor = money_to_minor($counterAmount); } catch (Throwable) { $counterMinor = 0; }
        if ($counterMinor < 1) throw new InvalidArgumentException(t('offers.answer.counter_amount', 'Enter the price you would like to suggest.'));
    }
    $pdo = db();
    $now = gmdate('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        $row = $pdo->prepare("SELECT p.*,a.title,c.name contact_name,c.email contact_email FROM private_prices p JOIN artworks a ON a.id=p.artwork_id AND a.studio_id=p.studio_id AND a.deleted_at IS NULL JOIN contacts c ON c.id=p.contact_id AND c.studio_id=p.studio_id WHERE p.id=:id AND p.studio_id=:studio_id FOR UPDATE");
        $row->execute(['id' => $priceId, 'studio_id' => $studioId]);
        $offer = $row->fetch();
        if (!$offer) throw new InvalidArgumentException(t('offers.answer.missing', 'That offer could not be found.'));
        if ((string) $offer['status'] !== 'offered') throw new InvalidArgumentException(t('offers.answer.done', 'That offer has already been answered.'));
        if ($answer === 'accept') {
            lock_artwork_for_sale($studioId, (int) $offer['artwork_id']);
            $pdo->prepare("UPDATE private_prices SET status='accepted',accepted_at=:now,updated_at=:now2 WHERE id=:id AND studio_id=:studio_id")->execute(['now' => $now, 'now2' => $now, 'id' => $priceId, 'studio_id' => $studioId]);
            $pdo->prepare("UPDATE artworks SET availability_status='reserved',updated_at=:updated_at WHERE id=:id AND studio_id=:studio_id AND availability_status<>'sold'")->execute(['updated_at' => $now, 'id' => (int) $offer['artwork_id'], 'studio_id' => $studioId]);
            $pdo->prepare("UPDATE artwork_interests SET interest_level='reserved',updated_at=:updated_at WHERE studio_id=:studio_id AND artwork_id=:artwork_id AND contact_id=:contact_id")->execute(['updated_at' => $now, 'studio_id' => $studioId, 'artwork_id' => (int) $offer['artwork_id'], 'contact_id' => (int) $offer['contact_id']]);
        } elseif ($answer === 'counter') {
            $pdo->prepare("UPDATE private_prices SET status='active',price_minor=:price,updated_at=:now WHERE id=:id AND studio_id=:studio_id")->execute(['price' => $counterMinor, 'now' => $now, 'id' => $priceId, 'studio_id' => $studioId]);
            $pdo->prepare("UPDATE artwork_interests SET interest_level='quoted',updated_at=:updated_at WHERE studio_id=:studio_id AND artwork_id=:artwork_id AND contact_id=:contact_id")->execute(['updated_at' => $now, 'studio_id' => $studioId, 'artwork_id' => (int) $offer['artwork_id'], 'contact_id' => (int) $offer['contact_id']]);
        } else {
            $pdo->prepare("UPDATE private_prices SET status='declined',updated_at=:now WHERE id=:id AND studio_id=:studio_id")->execute(['now' => $now, 'id' => $priceId, 'studio_id' => $studioId]);
        }
        $pdo->commit();
    } catch (Throwable $fault) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $fault;
    }
    audit_event('private_price.offer_' . $answer, $userId, $studioId, ['private_price_id' => $priceId]);
    $offer['price_minor'] = $answer === 'counter' ? $counterMinor : (int) $offer['price_minor'];
    $status = collector_offer_email_answer($studioId, $offer, $answer, $note);
    $who = (string) $offer['contact_name'];
    $sent = $status === 'sent' ? ' ' . t('offers.answer.emailed', '{name} has been emailed.', ['name' => $who]) : '';
    return match ($answer) {
        'accept' => t('offers.answer.accepted', 'Offer accepted. The work is held for {name}.', ['name' => $who]) . $sent,
        'counter' => t('offers.answer.countered', 'Your price was sent to {name}. They can accept it from their page.', ['name' => $who]) . $sent,
        default => t('offers.answer.declined', 'Offer declined. The work stays for sale.') . $sent,
    };
}

/** The artist's answer by email, kept in Messages on the same thread as the offer. */
function collector_offer_email_answer(int $studioId, array $offer, string $answer, string $note): string
{
    try {
        $inquiryId = (int) ($offer['inquiry_id'] ?? 0);
        $thread = $inquiryId > 0 ? message_thread_for_inquiry($studioId, $inquiryId) : null;
        if ($thread === null) $thread = message_thread_for_person($studioId, (int) $offer['contact_id'], (int) $offer['artwork_id']);
        [$studioName, $artistName] = message_studio_voice($studioId);
        $title = (string) $offer['title'];
        $amount = format_money((int) $offer['price_minor'], (string) $offer['currency_code']);
        $link = collector_offer_page_url($offer);
        $lines = [message_greeting((string) $offer['contact_name'])];
        if ($answer === 'accept') {
            $lines[] = t('offers.email.accepted', 'Good news. {artist} has accepted your offer of {amount} for {title}.', ['artist' => $artistName, 'amount' => $amount, 'title' => $title]);
            $lines[] = collector_offer_payable($studioId, $offer)
                ? t('offers.email.accepted_pay', 'You can pay for it at that price here:') . "\n" . $link
                : t('offers.email.accepted_contact', '{artist} will be in touch to arrange payment and delivery. Your agreed price is kept here:', ['artist' => $artistName]) . "\n" . $link;
        } elseif ($answer === 'counter') {
            $lines[] = t('offers.email.countered', 'Thank you for your offer for {title}. {artist} would like to suggest {amount}.', ['title' => $title, 'artist' => $artistName, 'amount' => $amount]);
            if ($note !== '') $lines[] = $note;
            $lines[] = t('offers.email.countered_accept', 'If that works for you, you can accept it here:') . "\n" . $link;
        } else {
            $lines[] = t('offers.email.declined', 'Thank you for your offer for {title}. {artist} is not able to accept it this time.', ['title' => $title, 'artist' => $artistName]);
            if ($note !== '') $lines[] = $note;
            $lines[] = t('offers.email.declined_close', 'You are always welcome to write back.');
        }
        if ($answer === 'accept' && $note !== '') array_splice($lines, 2, 0, [$note]);
        $lines[] = $studioName;
        $subject = $answer === 'accept'
            ? t('offers.email.subject_accepted', 'Your offer for {title} was accepted', ['title' => $title])
            : t('offers.email.subject_answer', 'An answer to your offer for {title}', ['title' => $title]);
        return message_send_to_collector($studioId, $thread, (string) ($offer['contact_email'] ?? ''), (string) $offer['contact_name'], $subject, implode("\n\n", $lines), 'reply', 'offer:' . (int) $offer['id'] . ':' . $answer . ':' . (int) $offer['price_minor']);
    } catch (Throwable $fault) {
        error_log('Offer answer email error: ' . $fault->getMessage());
        return 'failed';
    }
}

/** Accept, Counter and Decline for one collector offer. Used on Private prices and on Who wants it. */
function render_collector_offer_answer_forms(array $offer, int $returnArtwork = 0): void
{
    $id = (int) $offer['id'];
    $return = $returnArtwork > 0 ? '<input type="hidden" name="return_artwork" value="' . $returnArtwork . '">' : '';
    $action = h(url('private-prices'));
    ?>
    <form method="post" action="<?=$action?>"><?=csrf_field()?><?=$return?><input type="hidden" name="module_action" value="offer-answer"><input type="hidden" name="offer_answer" value="accept"><input type="hidden" name="private_price_id" value="<?=$id?>"><button class="quotes-act" type="submit"><?=h(t('offers.do.accept', 'Accept'))?></button></form>
    <form method="post" action="<?=$action?>"><?=csrf_field()?><?=$return?><input type="hidden" name="module_action" value="offer-answer"><input type="hidden" name="offer_answer" value="decline"><input type="hidden" name="private_price_id" value="<?=$id?>"><button class="quotes-act quotes-act--quiet" type="submit"><?=h(t('offers.do.decline', 'Decline'))?></button></form>
    <details class="offer-counter"><summary class="quotes-act quotes-act--quiet"><?=h(t('offers.do.counter', 'Counter'))?></summary>
      <form method="post" action="<?=$action?>"><?=csrf_field()?><?=$return?><input type="hidden" name="module_action" value="offer-answer"><input type="hidden" name="offer_answer" value="counter"><input type="hidden" name="private_price_id" value="<?=$id?>">
        <label><?=h(t('offers.do.counter_price', 'Your price ({currency})', ['currency' => (string) $offer['currency_code']]))?> <?=field_help(t('offers.help.counter_price', 'The price you suggest instead of their offer. It replaces their offer and is sent to them. They can accept it from their page.'),t('offers.help.counter_price_label', 'What happens to my price?'))?><input name="counter_amount" inputmode="decimal" required></label>
        <label><?=h(t('offers.do.counter_note', 'A note to them (optional)'))?><textarea name="offer_note" rows="2" maxlength="2000"></textarea></label>
        <button class="quotes-act" type="submit"><?=h(t('offers.do.counter_send', 'Send my price'))?></button>
      </form>
    </details>
    <?php
}

/* ---------- An agreed price goes straight to payment ---------- */

/**
 * The artwork as checkout should see it for one agreed private price: the
 * agreed amount and shipping, and available to this collector even though the
 * work is held for them. Null when this price cannot be paid online.
 */
function collector_offer_checkout_artwork(int $studioId, array $offer): ?array
{
    if ((string) ($offer['status'] ?? '') !== 'accepted' || (int) ($offer['price_minor'] ?? 0) < 1) return null;
    $artwork = public_artwork($studioId, (int) $offer['artwork_id'], false);
    if (!is_array($artwork) || !in_array((string) ($artwork['availability_status'] ?? ''), ['available', 'reserved'], true)) return null;
    if (artwork_open_sale($studioId, (int) $artwork['id'])) return null;
    if (strtoupper((string) $artwork['currency_code']) !== strtoupper((string) $offer['currency_code'])) return null;
    $mode = (string) ($offer['shipping_price_mode'] ?? '');
    if (!in_array($mode, ['included', 'separate'], true)) return null;
    return array_replace($artwork, [
        'price_minor' => (int) $offer['price_minor'],
        'availability_status' => 'available',
        'shipping_price_mode' => $mode,
        'shipping_charge_minor' => $mode === 'included' ? 0 : (int) $offer['shipping_minor'],
        'shipping_terms_note' => (string) ($offer['shipping_terms_note'] ?? ''),
    ]);
}

/** True when this studio can take payment online for this agreed price right now. */
function collector_offer_payable(int $studioId, array $offer): bool
{
    if (!function_exists('payment_checkout_public_is_enabled') || !function_exists('studio_tax_readiness') || !class_exists('PdoPaymentDepartmentStore') || !(db() instanceof PDO)) return false;
    try {
        $artwork = collector_offer_checkout_artwork($studioId, $offer);
        if ($artwork === null) return false;
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        return payment_checkout_public_is_enabled(new PdoPaymentDepartmentStore(db()), $studioId, $artwork, true, $now, studio_tax_readiness(db(), $studioId, $now));
    } catch (Throwable) {
        return false;
    }
}

/** The private price behind a checkout request, by its page token. */
function collector_offer_by_token(int $studioId, string $token): ?array
{
    if (preg_match('/^[a-f0-9]{48}$/', $token) !== 1) return null;
    $q = db()->prepare('SELECT * FROM private_prices WHERE studio_id=:studio_id AND public_token=:token LIMIT 1');
    $q->execute(['studio_id' => $studioId, 'token' => $token]);
    $offer = $q->fetch();
    return is_array($offer) ? $offer : null;
}
