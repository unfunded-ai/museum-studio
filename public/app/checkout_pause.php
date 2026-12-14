<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

require_once __DIR__ . '/mail_card.php';

/*
 * Telling the artist when checkout pauses (issue #736).
 *
 * A changed business address switches checkout off. That rule lives in
 * studio_tax_save_profile() and is not changed here. When checkout was on
 * before the change, the reason is kept in studio_checkout_pauses so Settings
 * can say why the works show Inquire and what to do next, and the artist gets
 * one email. Turning checkout back on clears it.
 */

const CHECKOUT_PAUSE_ADDRESS_CHANGED = 'address_changed';

/** Keeps why checkout paused. A new pause replaces the last one and owes one new email. */
function checkout_pause_record(PDO $pdo, int $studioId, string $reasonCode, DateTimeImmutable $now): void
{
    if ($studioId < 1 || $reasonCode !== CHECKOUT_PAUSE_ADDRESS_CHANGED) {
        throw new InvalidArgumentException('A valid checkout pause is required.');
    }
    $stamp = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    // Telling the artist never stops the address being saved: checkout pauses either way.
    try {
        $pdo->prepare('DELETE FROM studio_checkout_pauses WHERE studio_id=:studio_id')->execute(['studio_id' => $studioId]);
        $pdo->prepare(
            "INSERT INTO studio_checkout_pauses (studio_id,reason_code,paused_at,email_state,emailed_at,cleared_at)
             VALUES (:studio_id,:reason_code,:paused_at,'pending',NULL,NULL)"
        )->execute(['studio_id' => $studioId, 'reason_code' => $reasonCode, 'paused_at' => $stamp]);
    } catch (PDOException $exception) {
        error_log('Checkout pause record failed: ' . get_class($exception));
    }
}

/**
 * The pause the artist should be told about: still recorded, and checkout
 * still off. Null once checkout is on again, however it was switched on.
 *
 * @return array{reason_code:string,paused_at:string}|null
 */
function checkout_pause_active(object $pdo, int $studioId): ?array
{
    if ($studioId < 1) {
        return null;
    }
    try {
        $statement = $pdo->prepare(
            'SELECT p.reason_code,p.paused_at FROM studio_checkout_pauses p
             LEFT JOIN studio_payment_preferences pp ON pp.studio_id=p.studio_id
             WHERE p.studio_id=:studio_id AND p.cleared_at IS NULL AND COALESCE(pp.checkout_enabled,0)=0'
        );
        $statement->execute(['studio_id' => $studioId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $exception) {
        error_log('Checkout pause read failed: ' . get_class($exception));
        return null;
    }
    return is_array($row) ? ['reason_code' => (string) $row['reason_code'], 'paused_at' => (string) $row['paused_at']] : null;
}

/** Checkout is on again: the notice goes away. */
function checkout_pause_clear(PDO $pdo, int $studioId, DateTimeImmutable $now): void
{
    try {
        $pdo->prepare('UPDATE studio_checkout_pauses SET cleared_at=:cleared_at WHERE studio_id=:studio_id AND cleared_at IS NULL')
            ->execute(['cleared_at' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'studio_id' => $studioId]);
    } catch (PDOException $exception) {
        error_log('Checkout pause clear failed: ' . get_class($exception));
    }
}

/**
 * What the artist must do now, read from the tax state at this moment:
 * - turn_on: nothing is missing, turn the Buy button back on under Payments
 *   (US with PayPal, and
 *   abroad: the typed rate is kept);
 * - rate: no tax rate is saved for the new address (it was emptied, or the
 *   country changed and no rate was saved with it);
 * - check: the automatic sales tax check did not finish;
 * - rate_moved: US with PayPal moved to another state. The typed
 *   rate is kept, but the artist checks it under Selling first (issue #742).
 */
function checkout_pause_next_step(object $pdo, int $studioId): string
{
    if (!$pdo instanceof PDO || !function_exists('studio_tax_readiness')) {
        return 'turn_on';
    }
    try {
        $readiness = studio_tax_readiness($pdo, $studioId, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    } catch (Throwable $exception) {
        error_log('Checkout pause next step failed: ' . get_class($exception));
        return 'turn_on';
    }
    if ($readiness['ready']) {
        return checkout_pause_moved_state($pdo, $studioId) !== '' ? 'rate_moved' : 'turn_on';
    }
    return $readiness['reason_code'] === 'declared_tax_rate_needed' ? 'rate' : 'check';
}

/** The name of the US state a studio with a typed rate moved to, or '' when there is none. */
function checkout_pause_moved_state(object $pdo, int $studioId): string
{
    if (!$pdo instanceof PDO || !function_exists('studio_tax_rate_moved_state')) {
        return '';
    }
    try {
        $state = studio_tax_rate_moved_state($studioId, studio_tax_load_profile($pdo, $studioId));
    } catch (Throwable $exception) {
        error_log('Checkout pause moved state failed: ' . get_class($exception));
        return '';
    }
    return $state === null ? '' : (studio_tax_us_states()[$state] ?? $state);
}

/** What happened and the one next step. $onSelling: the words for the Selling page itself. $state: where a rate_moved studio moved to. */
function checkout_pause_words(string $step, bool $onSelling = false, string $state = ''): string
{
    return match ($step) {
        'rate_moved' => $onSelling
            ? t('checkout_pause.rate_moved_here', 'Your new address switched checkout off. You moved to {state}, so check that your sales tax rate below is right for it and save, then turn the Buy button back on under Payments. Until then your works show Inquire.', ['state' => $state])
            : t('checkout_pause.rate_moved', 'Your new address switched checkout off. You moved to {state}, so check that your sales tax rate under Selling is right for it, then turn the Buy button back on under Payments. Until then your works show Inquire.', ['state' => $state]),
        'rate' => $onSelling
            ? t('checkout_pause.rate_here', 'Your new address switched checkout off, and it has no tax rate yet. Enter your rate below and save, then turn the Buy button back on under Payments. Until then your works show Inquire.')
            : t('checkout_pause.rate', 'Your new address switched checkout off, and it has no tax rate yet. Enter your rate under Selling, then turn the Buy button back on under Payments. Until then your works show Inquire.'),
        'check' => $onSelling
            ? t('checkout_pause.check_here', 'Your new address switched checkout off, and the automatic sales tax check for it did not finish. Save this page again to retry, then turn the Buy button back on under Payments. Until then your works show Inquire.')
            : t('checkout_pause.check', 'Your new address switched checkout off, and the automatic sales tax check for it did not finish. Save Selling again to retry, then turn the Buy button back on under Payments. Until then your works show Inquire.'),
        default => t('checkout_pause.turn_on', 'Your new address switched checkout off. Your works show Inquire until you turn the Buy button back on under Payments.'),
    };
}

/** The notice markup: the words and, when given, one button. */
function checkout_pause_notice_html(string $reasonCode, string $step, string $words, string $href, string $label): string
{
    return '<div class="set-trial" role="status" data-checkout-pause="' . h($reasonCode) . '" data-checkout-pause-step="' . h($step) . '">'
        . '<div class="set-sub">' . h($words) . '</div>'
        . ($href !== '' ? '<div class="set-gap-sm"><a class="set-btn set-btn--small" href="' . h($href) . '">' . h($label) . '</a></div>' : '')
        . '</div>';
}

/** The calm notice on You, with the one next step: Payments, or Selling when the rate or the check is still missing or the rate needs checking. Empty when nothing is paused. */
function checkout_pause_profile_notice(object $pdo, int $studioId, string $sellingHref): string
{
    $pause = checkout_pause_active($pdo, $studioId);
    if ($pause === null) {
        return '';
    }
    $step = checkout_pause_next_step($pdo, $studioId);
    return $step === 'turn_on'
        ? checkout_pause_notice_html($pause['reason_code'], $step, checkout_pause_words($step), url('getting-paid'), t('checkout_pause.open_payments', 'Open Payments'))
        : checkout_pause_notice_html($pause['reason_code'], $step, checkout_pause_words($step, false, checkout_pause_moved_state($pdo, $studioId)), $sellingHref, t('checkout_pause.go_selling', 'Go to Selling'));
}

/** The same on Selling. When the fix is on this page (the rate, saving again), no button. Empty when nothing is paused. */
function checkout_pause_selling_notice(object $pdo, int $studioId): string
{
    $pause = checkout_pause_active($pdo, $studioId);
    if ($pause === null) {
        return '';
    }
    $step = checkout_pause_next_step($pdo, $studioId);
    return $step === 'turn_on'
        ? checkout_pause_notice_html($pause['reason_code'], $step, checkout_pause_words($step, true), url('getting-paid'), t('checkout_pause.open_payments', 'Open Payments'))
        : checkout_pause_notice_html($pause['reason_code'], $step, checkout_pause_words($step, true, checkout_pause_moved_state($pdo, $studioId)), '', '');
}

/** The email's subject, plain text and HTML. Values: name, studio, step, link, and state for rate_moved. */
function checkout_pause_email_content(array $v): array
{
    $first = trim((string) strtok(trim((string) ($v['name'] ?? '')), ' '));
    $hello = $first !== '' ? t('checkout_pause.email.hello', 'Hi {name},', ['name' => $first]) : t('checkout_pause.email.hello_plain', 'Hello,');
    $studio = (string) ($v['studio'] ?? '');
    $link = (string) ($v['link'] ?? '');
    $step = (string) ($v['step'] ?? 'turn_on');
    $subject = t('checkout_pause.email.subject', 'Your new address switched checkout off');
    $body = checkout_pause_words($step, false, (string) ($v['state'] ?? ''));
    $next = t('checkout_pause.email.inquire', 'Collectors can still write to you about your works.');
    $button = $step === 'turn_on' ? t('checkout_pause.open_payments', 'Open Payments') : t('checkout_pause.go_selling', 'Go to Selling');
    $footer = t('checkout_pause.email.footer', 'You get this email because your business address changed in Studio.');
    $text = $hello . "\n\n" . $body . "\n\n" . $next . "\n\n" . $button . ': ' . $link . "\n\n" . $footer;
    $html = mail_light_card_html($subject, $studio, [
        ['text' => $hello, 'gap' => 6],
        ['text' => $body, 'gap' => 16],
        ['text' => $next, 'gap' => 26],
    ], $link, $button, $footer);
    return [$subject, $text, $html];
}

/** Where the email's button goes: Payments, or Selling when the rate or the check is still missing or the rate needs checking. */
function checkout_pause_email_link(string $step): string
{
    return absolute_url($step === 'turn_on' ? url('getting-paid') : url('getting-paid', ['settings' => 1, 'section' => 'selling']));
}

/**
 * Sends the one email a new pause owes, after the save has committed. The row
 * is claimed first, so a second call, a reload or a second save never sends it
 * again. A mail result never changes what the save did.
 */
function checkout_pause_send_email(PDO $pdo, int $studioId): string
{
    try {
        $claim = $pdo->prepare("UPDATE studio_checkout_pauses SET email_state='sending' WHERE studio_id=:studio_id AND email_state='pending' AND cleared_at IS NULL");
        $claim->execute(['studio_id' => $studioId]);
        if ($claim->rowCount() !== 1) {
            return 'none';
        }
        [$to, $name] = studio_notification_recipient($studioId);
        $studioRow = $pdo->prepare('SELECT name FROM studios WHERE id=:id');
        $studioRow->execute(['id' => $studioId]);
        $studioName = (string) ($studioRow->fetchColumn() ?: $name);
        $step = checkout_pause_next_step($pdo, $studioId);
        [$subject, $text, $html] = checkout_pause_email_content([
            'name' => $name, 'studio' => $studioName, 'step' => $step, 'link' => checkout_pause_email_link($step),
            'state' => checkout_pause_moved_state($pdo, $studioId),
        ]);
        $status = $to === '' ? 'skipped' : send_email($studioId, $to, $name, $subject, $text, 'checkout-pause:' . $studioId, '', $html);
        $state = in_array($status, ['sent', 'not_configured', 'failed', 'skipped'], true) ? $status : 'failed';
        $pdo->prepare('UPDATE studio_checkout_pauses SET email_state=:state,emailed_at=:emailed_at WHERE studio_id=:studio_id')
            ->execute(['state' => $state, 'emailed_at' => gmdate('Y-m-d H:i:s'), 'studio_id' => $studioId]);
        return $state;
    } catch (Throwable $exception) {
        error_log('Checkout pause email failed: ' . get_class($exception));
        return 'failed';
    }
}
