<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

/**
 * Bold, italic, lists and links in the replies an artist writes (owner decision,
 * 16 October 2026: "just the few necessary thing one needs to make a nice email").
 *
 * The writing box sends simple HTML. Only strong, em, ul, ol, li, p, br and a
 * with an https or mailto link are kept. Everything else is removed: script and
 * style with their content, every other tag with only its words kept. The
 * result is built from the allowed pieces, so nothing typed or pasted can reach
 * a page or an email as code. One line break is a new line, a blank line is a
 * new paragraph. Each reply also gets a plain-text version for the email and
 * for the inbox preview.
 */

const REPLY_FORMAT_INPUT_MAX = 60000;

/** The cleaned HTML, '' when nothing is left. */
function reply_format_clean(string $html): string
{
    return reply_format_parse($html)[0];
}

/** The plain-text version of a reply: paragraphs, "- " and "1. " list lines, links written out. */
function reply_format_text(string $html): string
{
    return reply_format_parse($html)[1];
}

/** A plain reply (the box without JavaScript, or an older line) in the same simple HTML. */
function reply_format_from_text(string $text): string
{
    return reply_format_clean(str_replace(["\r\n", "\r"], "\n", htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')));
}

/** A cleaned reply for a Studio page: cleaned again, and links open in a new tab. */
function reply_format_display(string $html): string
{
    return str_replace('<a href=', '<a target="_blank" rel="noopener noreferrer nofollow" href=', reply_format_clean($html));
}

/** A link the reply may keep, or '' when it is not https or mailto. */
function reply_format_href(string $href): string
{
    $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if (preg_match('/[\x00-\x20"<>\\\\]/', $href)) return '';
    if (preg_match('/^mailto:([^?]+)$/i', $href, $mail)) {
        $address = rawurldecode($mail[1]);
        return filter_var($address, FILTER_VALIDATE_EMAIL) ? 'mailto:' . $address : '';
    }
    if (!preg_match('#^https://#i', $href) || !filter_var($href, FILTER_VALIDATE_URL)) return '';
    return (string) parse_url($href, PHP_URL_HOST) !== '' ? $href : '';
}

/** [cleaned html, plain text] */
function reply_format_parse(string $html): array
{
    $html = mb_substr(str_replace(["\r\n", "\r"], "\n", $html), 0, REPLY_FORMAT_INPUT_MAX);
    $html = (string) preg_replace(['/<!--.*?(-->|$)/s', '/<\?.*?(\?>|$)/s', '/<![^>]*>/'], '', $html);
    $parts = preg_split('/(<\/?[a-zA-Z][^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];

    $drop = ['script', 'style', 'head', 'title', 'iframe', 'object', 'embed', 'noscript', 'template', 'svg', 'math', 'textarea', 'select', 'xml', 'frameset', 'frame', 'applet'];
    $blocks = ['div', 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'section', 'article', 'header', 'footer', 'tr', 'table', 'dl', 'dt', 'dd', 'address', 'figure', 'hr'];
    $items = [];      // ['line', html] | ['break'] | ['list', 'ul'|'ol', [html, ...]]
    $line = '';
    $inline = [];     // open strong, em and a, each [name, opening tag]
    $list = null;     // ['ul'|'ol', items, current item html]
    $listDepth = 0;
    $skip = '';
    $skipDepth = 0;

    $opens = static fn (array $stack): string => implode('', array_map(static fn (array $tag): string => $tag[1], $stack));
    $closes = static fn (array $stack): string => implode('', array_map(static fn (array $tag): string => '</' . $tag[0] . '>', array_reverse($stack)));
    $endLine = static function () use (&$items, &$line, &$inline, &$list, $closes): void {
        if ($list !== null) {
            $list[2] .= ($list[2] !== '' ? '<br>' : '');
            return;
        }
        $items[] = ['line', $line !== '' ? $line . $closes($inline) : ''];
        $line = '';
    };
    $endItem = static function () use (&$list, &$inline, $closes): void {
        if ($list === null) return;
        if (reply_format_has_words($list[2])) $list[1][] = $list[2] . $closes($inline);
        $list[2] = '';
    };
    $write = static function (string $words) use (&$line, &$list, &$inline, $opens): void {
        if ($list !== null) {
            if ($list[2] === '' || str_ends_with($list[2], '<br>')) $words = ltrim($words);
            if ($words !== '') $list[2] .= ($list[2] === '' ? $opens($inline) : '') . $words;
            return;
        }
        if ($line === '') $words = ltrim($words);
        if ($words !== '') $line .= ($line === '' ? $opens($inline) : '') . $words;
    };
    $markup = static function (string $tag) use (&$line, &$list): void {
        if ($list !== null) { if ($list[2] !== '') $list[2] .= $tag; }
        elseif ($line !== '') $line .= $tag;
    };

    foreach ($parts as $part) {
        if ($part[0] === '<' && preg_match('/^<(\/?)([a-zA-Z][a-zA-Z0-9]*)\b(.*)>$/s', $part, $tag)) {
            [, $closing, $name, $attributes] = $tag;
            $name = strtolower($name);
            if ($skip !== '') {
                if ($name === $skip) $skipDepth += $closing === '' ? 1 : -1;
                if ($skipDepth <= 0) $skip = '';
                continue;
            }
            if ($closing === '' && in_array($name, $drop, true)) {
                if (!str_ends_with(rtrim($attributes), '/')) { $skip = $name; $skipDepth = 1; }
                continue;
            }
            $kind = match ($name) { 'b', 'strong' => 'strong', 'i', 'em' => 'em', default => $name };
            if ($kind === 'strong' || $kind === 'em' || $kind === 'a') {
                if ($closing === '') {
                    if ($kind === 'a') {
                        if (in_array('a', array_column($inline, 0), true)) continue;
                        preg_match('/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $attributes, $found);
                        $href = reply_format_href((string) ($found[1] ?? '') . (string) ($found[2] ?? '') . (string) ($found[3] ?? ''));
                        if ($href === '') continue;
                        $open = '<a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
                    } else {
                        $open = '<' . $kind . '>';
                    }
                    $inline[] = [$kind, $open];
                    $markup($open);
                } else {
                    for ($i = count($inline) - 1; $i >= 0; $i--) {
                        if ($inline[$i][0] !== $kind) continue;
                        $after = array_slice($inline, $i + 1);
                        $markup($closes($after) . '</' . $kind . '>' . $opens($after));
                        array_splice($inline, $i, 1);
                        break;
                    }
                }
            } elseif ($kind === 'ul' || $kind === 'ol') {
                if ($closing === '') {
                    if ($listDepth++ === 0) {
                        if ($line !== '') $endLine();
                        $list = [$kind, [], ''];
                    } else {
                        $endItem();
                    }
                } elseif ($listDepth > 0 && --$listDepth === 0 && $list !== null) {
                    $endItem();
                    if ($list[1]) $items[] = ['list', $list[0], $list[1]];
                    $list = null;
                }
            } elseif ($kind === 'li') {
                if ($list !== null) $endItem();
                elseif ($line !== '') $endLine();
            } elseif ($kind === 'br') {
                $endLine();
            } elseif (in_array($kind, $blocks, true)) {
                if ($list !== null) {
                    if ($list[2] !== '' && !str_ends_with($list[2], '<br>')) $endLine();
                } else {
                    if ($line !== '') $endLine();
                    if ($closing !== '' && $kind === 'p' || $kind === 'hr') $items[] = ['break'];
                }
            }
            continue;
        }
        if ($skip !== '') continue;
        $text = html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[^\S\n\x{00A0}]+/u', ' ', $text);
        foreach (explode("\n", $text) as $i => $piece) {
            if ($i > 0) $endLine();
            $write(htmlspecialchars($piece, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        }
    }
    if ($list !== null) {
        $endItem();
        if ($list[1]) $items[] = ['list', $list[0], $list[1]];
    }
    if ($line !== '') $endLine();

    // Lines next to each other make a paragraph; a blank line or a list ends it.
    $html = '';
    $text = [];
    $paragraph = [];
    $flush = static function () use (&$paragraph, &$html, &$text): void {
        if (!$paragraph) return;
        $html .= '<p>' . implode('<br>', $paragraph) . '</p>';
        $text[] = implode("\n", array_map('reply_format_line_text', $paragraph));
        $paragraph = [];
    };
    foreach ($items as $item) {
        if ($item[0] === 'line') {
            $clean = reply_format_tidy($item[1]);
            if (reply_format_has_words($clean)) $paragraph[] = $clean;
            else $flush();
        } elseif ($item[0] === 'break') {
            $flush();
        } else {
            $flush();
            $kept = array_values(array_filter(array_map('reply_format_tidy', $item[2]), 'reply_format_has_words'));
            if (!$kept) continue;
            $html .= '<' . $item[1] . '>' . implode('', array_map(static fn (string $li): string => '<li>' . $li . '</li>', $kept)) . '</' . $item[1] . '>';
            $text[] = implode("\n", array_map(static fn (int $n, string $li): string => ($item[1] === 'ol' ? ($n + 1) . '. ' : '- ') . str_replace("\n", "\n   ", reply_format_line_text($li)), array_keys($kept), $kept));
        }
    }
    $flush();
    return [$html, implode("\n\n", $text)];
}

/** Removes empty bold, italic and links, and spaces around line breaks. */
function reply_format_tidy(string $html): string
{
    do {
        $before = $html;
        $html = (string) preg_replace(['#<(strong|em)>(\s*)</\1>#u', '#<a href="[^"]*">(\s*)</a>#u', '#(<br>)+$#', '#^(<br>)+#'], ['$2', '$1', '', ''], $html);
    } while ($html !== $before);
    return trim($html);
}

function reply_format_has_words(string $html): bool
{
    return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\u{00A0}") !== '';
}

/** One cleaned line as plain text, a link written as "words (address)". */
function reply_format_line_text(string $html): string
{
    $html = (string) preg_replace_callback('#<a href="([^"]*)">(.*?)</a>#s', static function (array $m): string {
        $href = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $words = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $shown = str_starts_with(strtolower($href), 'mailto:') ? substr($href, 7) : $href;
        return htmlspecialchars($words === $shown || $words === $href ? $shown : $words . ' (' . $shown . ')', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }, $html);
    return trim(html_entity_decode(strip_tags(str_replace('<br>', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/** The reply, its photos (already HTML) and the studio's closing lines (plain text, https addresses become links) as a simple HTML email. */
function reply_format_email_html(string $replyHtml, array $closingLines, string $photosHtml = ''): string
{
    $closing = '';
    foreach ($closingLines as $text) {
        if (trim($text) === '') continue;
        $safe = nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
        $closing .= '<p>' . (string) preg_replace('#https://[^\s<]+#', '<a href="$0">$0</a>', $safe) . '</p>';
    }
    return '<!doctype html><html><head><meta charset="utf-8"></head><body style="margin:0;padding:24px;background:#ffffff">'
        . '<div style="max-width:640px;font-family:Helvetica,Arial,sans-serif;font-size:15px;line-height:1.55;color:#1a1a19">'
        . reply_format_clean($replyHtml) . $photosHtml . $closing . '</div></body></html>';
}

/** The words and the HTML from a reply form: the formatted box when it was used, the plain box otherwise. */
function reply_format_from_post(string $plain, string $formatted): array
{
    if (mb_strlen($formatted) > REPLY_FORMAT_INPUT_MAX) throw new InvalidArgumentException(t('reply_format.long', 'That reply is too long. Keep it under 5,000 characters.'));
    $html = trim($formatted) !== '' ? reply_format_clean($formatted) : reply_format_from_text(trim($plain));
    if (strlen($html) > REPLY_FORMAT_INPUT_MAX) throw new InvalidArgumentException(t('reply_format.long', 'That reply is too long. Keep it under 5,000 characters.'));
    return [$html !== '' ? reply_format_text($html) : '', $html];
}

/**
 * The small writing toolbar for a reply form. It stays hidden until the page
 * script takes over the form's message box; without JavaScript the plain box works.
 * The row of buttons is closed until the "Aa" button beside Send opens it
 * (owner instruction, 16 October 2026: like Apple Mail). The shortcuts work either way.
 */
function reply_format_toolbar(): string
{
    $id = reply_format_bar_id(true);
    $button = static fn (string $format, string $label, string $keys, string $face): string => '<button class="reply-format-btn" type="button" data-format="' . h($format) . '" aria-pressed="false" aria-label="' . h($label) . '" title="' . h($keys !== '' ? t('reply_format.with_keys', '{label} ({keys})', ['label' => $label, 'keys' => $keys]) : $label) . '">' . $face . '</button>';
    return '<div class="reply-format" data-reply-format hidden'
        . ' data-link-title="' . h(t('reply_format.link_title', 'Add a link')) . '"'
        . ' data-link-label="' . h(t('reply_format.link_label', 'Link address')) . '"'
        . ' data-link-action="' . h(t('reply_format.link_action', 'Add link')) . '"'
        . ' data-link-unavailable="' . h(t('reply_format.link_unavailable', 'Links cannot be added on this page. Paste the address into your reply instead.')) . '"'
        . ' data-link-prompt="' . h(t('reply_format.link_prompt', 'Paste or type the link address. An email address works too.')) . '"'
        . ' data-link-invalid="' . h(t('reply_format.link_invalid', 'Use a link that starts with https:// or an email address.')) . '"'
        . ' data-empty="' . h(t('reply_format.empty', 'Write a reply first.')) . '">'
        . '<div class="reply-format-box" contenteditable="true" role="textbox" aria-multiline="true" spellcheck="true"></div>'
        . '<div class="reply-format-bar" id="' . h($id) . '" role="toolbar" aria-label="' . h(t('reply_format.toolbar', 'Formatting')) . '" hidden>'
        . $button('bold', t('reply_format.bold', 'Bold'), 'Ctrl+B', '<b aria-hidden="true">B</b>')
        . $button('italic', t('reply_format.italic', 'Italic'), 'Ctrl+I', '<i aria-hidden="true">I</i>')
        . '<span class="reply-format-sep" aria-hidden="true"></span>'
        . $button('bullets', t('reply_format.bullets', 'Bulleted list'), '', icon('list'))
        . $button('numbers', t('reply_format.numbers', 'Numbered list'), '', icon('list-numbered'))
        . $button('link', t('reply_format.link', 'Link'), 'Ctrl+K', icon('link'))
        . '</div>'
        . '<input type="hidden" name="message_html" value="">'
        . '</div>';
}

/** The id of the newest toolbar row on the page, so its "Aa" button can name it. */
function reply_format_bar_id(bool $next = false): string
{
    static $count = 0;
    if ($next) $count++;
    return 'reply-format-bar-' . max(1, $count);
}

/**
 * The small "Aa" button that sits beside Send and opens or closes the formatting
 * row. Place it after reply_format_toolbar() in the same form. Hidden without JavaScript.
 */
function reply_format_toggle(): string
{
    $label = t('reply_format.toggle', 'Formatting');
    return '<button class="reply-format-toggle" type="button" data-reply-format-toggle aria-expanded="false" aria-controls="' . h(reply_format_bar_id()) . '"'
        . ' aria-label="' . h($label) . '" title="' . h($label) . '" hidden><span aria-hidden="true">Aa</span></button>';
}
