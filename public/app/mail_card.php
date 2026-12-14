<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

/**
 * The light card every email to a collector uses (product decision,
 * 17 October 2026): the studio's name, the words, one button and the small
 * "Reply to this email…" line. No dark bands. The commission journal update
 * and the Lookbook email both come from here, so they cannot drift apart.
 *
 * $rows, in order: ['text' => words, 'gap' => space below in px, 'serif' => true
 * for quoted words] or ['html' => one finished table row, such as a photo].
 * Every text value is escaped here; 'html' rows are added as they are.
 */
function mail_light_card_html(string $title, string $studio, array $rows, string $link, string $button, string $reply): string
{
    $esc = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $body = '';
    foreach ($rows as $row) {
        if (isset($row['html'])) {
            $body .= (string) $row['html'];
            continue;
        }
        $text = (string) ($row['text'] ?? '');
        if ($text === '') continue;
        $font = !empty($row['serif']) ? 'font-family:Georgia,serif;font-size:18px;' : 'font-size:15px;';
        $body .= '<tr><td style="padding:0 0 ' . (int) ($row['gap'] ?? 22) . 'px;' . $font . 'line-height:1.6;color:#171716">' . nl2br($esc($text), false) . '</td></tr>';
    }
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $esc($title) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f4f2ef">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f2ef"><tr><td align="center" style="padding:32px 16px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:584px;background:#ffffff;border:1px solid #e2ded8;border-radius:12px">'
        . '<tr><td style="padding:32px 32px 8px;font-family:Helvetica,Arial,sans-serif">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
        . '<tr><td style="padding:0 0 18px;font-size:11px;letter-spacing:.16em;text-transform:uppercase;color:#6b665e">' . $esc($studio) . '</td></tr>'
        . $body
        . '<tr><td style="padding:0 0 28px"><a href="' . $esc($link) . '" style="display:inline-block;padding:13px 22px;border-radius:8px;background:#171716;color:#ffffff;font-size:15px;font-weight:600;text-decoration:none">' . $esc($button) . '</a></td></tr>'
        . '<tr><td style="padding:0 0 26px;border-top:1px solid #ece8e2;padding-top:18px;font-size:13px;line-height:1.55;color:#6b665e">' . $esc($reply) . '<br>' . $esc($studio) . '</td></tr>'
        . '</table></td></tr></table></td></tr></table></body></html>';
}
