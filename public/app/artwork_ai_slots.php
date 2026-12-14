<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

require_once __DIR__ . '/ui_text.php';

/*
 * AI writing capacity guard (owner goal: 100 artists working at once).
 *
 * A draft waits on the writing service for up to a minute. Left alone, a dozen
 * artists pressing "write" together would use up every server worker and freeze
 * the app for everyone. So at most ARTWORK_AI_MAX_RUNNING drafts run at one time
 * across the whole app. Everyone else gets a calm "try again in a moment" and
 * nothing is used from their allowance.
 *
 * Crash safe: a running draft holds a slot row that expires by itself. If a
 * request dies, its slot frees itself after ARTWORK_AI_SLOT_SECONDS.
 */
const ARTWORK_AI_MAX_RUNNING = 4;
/** Longest wait on the writing service, in seconds. A draft normally takes well under half of this. */
const ARTWORK_AI_TIMEOUT_SECONDS = 45;
const ARTWORK_AI_CONNECT_SECONDS = 8;
/** A slot frees itself this long after it was taken (the timeout plus margin for saving the result). */
const ARTWORK_AI_SLOT_SECONDS = 75;
/** A draft stuck "running" this long (the request died) stops counting toward the artist's allowance. */
const ARTWORK_AI_STALE_RUNNING_MINUTES = 10;
/** Recorded in the activity log each time a draft is turned away because the app is busy. */
const ARTWORK_AI_BUSY_EVENT = 'ai.writing_busy';
/** The only failure code that still counts toward the allowance: an unknown failure, not a known service problem. */
const ARTWORK_AI_UNKNOWN_FAILURE = 'provider_or_receipt_failure';

/** Too many drafts are running right now. Safe to show to the artist as is. */
final class ArtworkAiBusyException extends InvalidArgumentException
{
}

/** The writing service did not give a usable draft. The code says why; the artist's allowance is not used. */
final class ArtworkAiProviderFailure extends RuntimeException
{
    public function __construct(public readonly string $failureCode, string $message)
    {
        parent::__construct($message);
    }
}

function artwork_ai_busy_message(): string
{
    return t('ai.busy', 'Lots of artists are writing right now. Try again in a moment. This did not use one of your drafts.');
}

/**
 * Take one of the running slots. Call inside the budget lock and inside the
 * transaction that records the draft, so a refusal or a failure rolls the slot back too.
 * Returns the slot token to release when the draft ends.
 */
function artwork_ai_slot_acquire(PDO $pdo): string
{
    $pdo->exec('DELETE FROM artwork_ai_slots WHERE expires_at<=UTC_TIMESTAMP()');
    if ((int) $pdo->query('SELECT COUNT(*) FROM artwork_ai_slots')->fetchColumn() >= ARTWORK_AI_MAX_RUNNING) {
        throw new ArtworkAiBusyException(artwork_ai_busy_message());
    }
    $token = bin2hex(random_bytes(16));
    $pdo->prepare('INSERT INTO artwork_ai_slots (slot_token,started_at,expires_at) VALUES (?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL ' . ARTWORK_AI_SLOT_SECONDS . ' SECOND))')
        ->execute([$token]);
    return $token;
}

/** Give the slot back. Never throws: a slot that cannot be released frees itself when it expires. */
function artwork_ai_slot_release(PDO $pdo, ?string $token): void
{
    if ($token === null || $token === '') {
        return;
    }
    try {
        $pdo->prepare('DELETE FROM artwork_ai_slots WHERE slot_token=?')->execute([$token]);
    } catch (Throwable) {
    }
}

/** Note a busy refusal so the owner can be told when it keeps happening. Never throws. */
function artwork_ai_note_busy(PDO $pdo, int $studioId): void
{
    try {
        insert_activity_event($pdo, ARTWORK_AI_BUSY_EVENT, null, $studioId);
    } catch (Throwable) {
    }
}

/**
 * Let the artist's other pages load while the writing service works. PHP keeps a
 * signed-in session locked for the whole request, so without this the artist's own
 * second tab (and any save) would wait behind the draft. Returns the session id to reopen later.
 */
function artwork_ai_session_release(): ?string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return null;
    }
    $id = session_id();
    session_write_close();
    return $id === '' ? null : $id;
}

/** Reopen the session after the draft, so the result message can still be shown. */
function artwork_ai_session_reopen(?string $id): void
{
    if ($id === null || session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    try {
        session_id($id);
        // The browser already holds the cookie: send no second one and change no headers.
        @session_start(['use_cookies' => false, 'cache_limiter' => '']);
    } catch (Throwable) {
    }
}
