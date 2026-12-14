<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__.'/private_data.php';

/*
 * Status line for artists (issue #769, self-repair step 4). When automatic
 * repair has not fixed sign-in after 30 minutes, the server runbook writes the
 * word "signin" into a private file outside the web folder, and the sign-in
 * page and every Studio page show one calm line until it is fixed. The file
 * only switches the line on; the words come from here, never from the file.
 * A line left on by mistake turns itself off after a day.
 */
const STUDIO_STATUS_NOTICE_MAX_AGE = 86400;

function studio_status_notice_file(): string
{
    $configured = (string) config('status_notice.file', '');
    return $configured !== '' ? $configured : private_data_path('status-notice.txt');
}

function studio_status_notice_html(?string $file = null, ?int $now = null): string
{
    $file ??= studio_status_notice_file();
    $now ??= time();
    if (!is_file($file) || is_link($file)) return '';
    $changed = @filemtime($file);
    if ($changed === false || $now - $changed > STUDIO_STATUS_NOTICE_MAX_AGE) return '';
    $code = trim((string) @file_get_contents($file, false, null, 0, 64));
    if ($code !== 'signin') return '';
    return '<div class="alert alert--notice studio-status-notice" role="status">'
        . h(t('status.signin_trouble', 'Sign-in is having trouble. We are fixing it.'))
        . '</div>';
}
