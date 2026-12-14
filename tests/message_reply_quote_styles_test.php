<?php
declare(strict_types=1);

// Reply from any email (owner decision, 19 October 2026). When the artist answers
// from their own mail app, only their new words may go on to the collector: never the
// quoted earlier email, the divider or the line the phone adds. One realistic sample
// from each mail app the owner named (Outlook desktop and web, Gmail, Apple Mail,
// iPhone and Android mail), plus the other common ones. No database.
define('STUDIO_OPS', true);
const APP_VERSION = 'reply-quote-styles-test';
require dirname(__DIR__).'/public/app/ui_text.php';
require dirname(__DIR__).'/public/app/commission_page.php';
require dirname(__DIR__).'/public/app/message_threads.php';
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); echo "PASS: $message\n"; }
$strip = static fn (string $text): string => message_strip_quoted_email($text);
$want = "Yes, it is still available. I can ship it next week.";

$samples = [
    'Gmail on the web' => "Yes, it is still available. I can ship it next week.\r\n\r\nOn Mon, Oct 19, 2026 at 9:05 AM Museum.Studio <noreply@example.com> wrote:\r\n\r\n> Morgan Hale wrote:\r\n>\r\n> Is Harbor at Dusk still available?\r\n>\r\n> Reply to this email to answer Morgan Hale.\r\n",
    'Gmail, the "wrote:" line wrapped onto two lines' => "Yes, it is still available. I can ship it next week.\n\nOn Mon, Oct 19, 2026 at 9:05 AM Museum.Studio <\nnoreply@example.com> wrote:\n\n> Morgan Hale wrote:\n> Is Harbor at Dusk still available?\n",
    'Gmail app on Android' => "Yes, it is still available. I can ship it next week.\n\nOn Mon, Oct 19, 2026, 9:05 AM Museum.Studio <noreply@example.com> wrote:\n\n> Morgan Hale wrote:\n> Is Harbor at Dusk still available?\n",
    'Outlook desktop (Windows)' => "Yes, it is still available. I can ship it next week.\r\n\r\n________________________________\r\nFrom: Museum.Studio <noreply@example.com>\r\nSent: Monday, October 19, 2026 9:05 AM\r\nTo: Ada Artist <ada@example.test>\r\nSubject: Morgan Hale wrote back\r\n\r\nMorgan Hale wrote:\r\n\r\nIs Harbor at Dusk still available?\r\n",
    'Outlook desktop, no divider line' => "Yes, it is still available. I can ship it next week.\n\nFrom: Museum.Studio <noreply@example.com>\nSent: Monday, October 19, 2026 9:05 AM\nTo: Ada Artist <ada@example.test>\nSubject: Morgan Hale wrote back\n\nMorgan Hale wrote:\nIs Harbor at Dusk still available?\n",
    'Outlook on the web (Outlook.com)' => "Yes, it is still available. I can ship it next week.\n\n\n________________________________\nFrom: Museum.Studio <noreply@example.com>\nSent: Monday, October 19, 2026 4:05 PM\nTo: ada@example.test <ada@example.test>\nSubject: Morgan Hale wrote back\n\nMorgan Hale wrote:\n\nIs Harbor at Dusk still available?",
    'Outlook for Mac' => "Yes, it is still available. I can ship it next week.\n\nFrom: Museum.Studio <noreply@example.com>\nDate: Monday, October 19, 2026 at 9:05 AM\nTo: Ada Artist <ada@example.test>\nSubject: Morgan Hale wrote back\n\nMorgan Hale wrote:\n",
    'Outlook for iPhone' => "Yes, it is still available. I can ship it next week.\n\nGet Outlook for iOS\n________________________________\nFrom: Museum.Studio <noreply@example.com>\nSent: Monday, October 19, 2026 9:05:12 AM\nTo: Ada Artist <ada@example.test>\nSubject: Morgan Hale wrote back\n",
    'Outlook, "Original Message" divider' => "Yes, it is still available. I can ship it next week.\n\n-----Original Message-----\nFrom: Museum.Studio <noreply@example.com>\nSent: Monday, October 19, 2026 9:05 AM\n",
    'Apple Mail on a Mac' => "Yes, it is still available. I can ship it next week.\n\n> On Oct 19, 2026, at 9:05 AM, Museum.Studio <noreply@example.com> wrote:\n> \n> Morgan Hale wrote:\n> \n> Is Harbor at Dusk still available?\n",
    'Apple Mail, unquoted "wrote:" line' => "Yes, it is still available. I can ship it next week.\n\nOn Oct 19, 2026, at 9:05 AM, Museum.Studio <noreply@example.com> wrote:\n\n> Morgan Hale wrote:\n",
    'iPhone Mail' => "Yes, it is still available. I can ship it next week.\n\nSent from my iPhone\n\n> On Oct 19, 2026, at 9:05 AM, Museum.Studio <noreply@example.com> wrote:\n> \n> Morgan Hale wrote:\n> Is Harbor at Dusk still available?\n",
    'iPad Mail' => "Yes, it is still available. I can ship it next week.\n\nSent from my iPad\n\nOn Oct 19, 2026, at 9:05 AM, Museum.Studio <noreply@example.com> wrote:\n\n",
    'Samsung Email on Android' => "Yes, it is still available. I can ship it next week.\n\n\n\nSent from my Galaxy\n\n\n-------- Original message --------\nFrom: Museum.Studio <noreply@example.com>\nDate: 10/19/26 9:05 AM (GMT-08:00)\nTo: ada@example.test\nSubject: Morgan Hale wrote back\n\nMorgan Hale wrote:",
    'Yahoo Mail on a phone' => "Yes, it is still available. I can ship it next week.\n\nSent from Yahoo Mail for iPhone\n\nOn Monday, October 19, 2026, 9:05 AM, Museum.Studio <noreply@example.com> wrote:\n\nMorgan Hale wrote:",
    'Danish Outlook' => "Yes, it is still available. I can ship it next week.\n\nSendt fra Outlook\n________________________________\nFra: Museum.Studio <noreply@example.com>\nSendt: mandag den 19. oktober 2026 18:05\nTil: Ada Artist <ada@example.test>\nEmne: Morgan Hale wrote back\n",
    'Danish Apple Mail' => "Yes, it is still available. I can ship it next week.\n\nSendt fra min iPhone\n\n> Den 19. okt. 2026 kl. 18.05 skrev Museum.Studio <noreply@example.com>:\n> \n> Morgan Hale wrote:\n",
    'German Gmail' => "Yes, it is still available. I can ship it next week.\n\nAm Mo., 19. Okt. 2026 um 18:05 Uhr schrieb Museum.Studio <noreply@example.com>:\n\n> Morgan Hale wrote:\n",
    'A "-- " signature line' => "Yes, it is still available. I can ship it next week.\n\n-- \nAda Artist\nwww.example.test\n",
];
foreach ($samples as $app => $sample) {
    check($strip($sample) === $want, $app.': only the new words are kept');
}

// The artist's own words stay whole, even when they look a little like a quote.
check($strip("On Friday I will wrap it.\nOn Monday it ships.") === "On Friday I will wrap it.\nOn Monday it ships.", 'A sentence that starts with "On" is kept');
check($strip("Line one\n\nLine two\n\nAda Artist\nAda Studio") === "Line one\n\nLine two\n\nAda Artist\nAda Studio", 'Several paragraphs and the artist\'s own signature are kept');
check($strip("Sent from my iPhone") === '' && $strip("> only quoted\n> text") === '', 'An email that has no new words keeps nothing');
check($strip("Sounds good.\r\nSent from my iPhone\r\n") === 'Sounds good.', 'Windows line endings and the phone line are handled');

// The collector side keeps working as before: the same cleaner reaches the old cases.
check($strip("Thanks, perfect.\n\nOn Thu, Oct 15, 2026 at 6:30 PM Studio <a@b.c> wrote:\n> old") === 'Thanks, perfect.' && $strip("Yes\n-----Original Message-----\nFrom: x") === 'Yes', 'The quote styles the commission cleaner handled still work');
$threads = (string) file_get_contents(dirname(__DIR__).'/public/app/message_threads.php');
// Review fix 3 (19 Oct): an HTML-only email. Its quoted history is cut before any tag is removed.
$html = static fn (string $body): string => message_strip_quoted_email(message_html_reply_text($body));
$outlookHtml = '<html><head><style>p{margin:0}</style></head><body><div dir="ltr"><p>Yes, it is still available.</p><p>I can ship it next week.</p></div>'
    .'<div id="appendonsend"></div><hr style="display:inline-block;width:98%"><div id="divRplyFwdMsg" dir="ltr"><font face="Calibri"><b>From:</b> Museum.Studio &lt;noreply@example.com&gt;<br><b>Sent:</b> Monday, October 19, 2026 9:05 AM<br><b>To:</b> Ada Artist<br><b>Subject:</b> Morgan Hale wrote back</font></div>'
    .'<div>Morgan Hale wrote:<br><br>SECRET-QUOTED Is Harbor at Dusk still available?<br>Reply to this email to answer Morgan Hale.</div></body></html>';
check($html($outlookHtml) === "Yes, it is still available.\nI can ship it next week.", 'Outlook HTML-only email: only the new words are kept, never the quoted notice');
$outlookNoIds = '<div>Yes, it is still available.</div><div><br></div><div><b>From:</b> Museum.Studio &lt;noreply@example.com&gt;<br><b>Sent:</b> Monday, October 19, 2026 9:05 AM<br><b>Subject:</b> Morgan Hale wrote back</div><div>SECRET-QUOTED</div>';
check(!str_contains($html($outlookNoIds), 'SECRET-QUOTED') && str_starts_with($html($outlookNoIds), 'Yes, it is still available.'), 'Outlook HTML without its block ids: line breaks are kept, so its From and Sent lines are still found');
$gmailHtml = '<div dir="ltr">Yes, it is still available.<br>I can ship it next week.</div><br><div class="gmail_quote"><div dir="ltr" class="gmail_attr">On Mon, Oct 19, 2026 at 9:05 AM Museum.Studio &lt;noreply@example.com&gt; wrote:<br></div><blockquote class="gmail_quote">SECRET-QUOTED</blockquote></div>';
check($html($gmailHtml) === "Yes, it is still available.\nI can ship it next week.", 'Gmail HTML-only email: the gmail_quote block is cut');
$appleHtml = '<html><body>Yes, it is still available.<br><br><div>Sent from my iPhone</div><div><br><blockquote type="cite">On Oct 19, 2026, at 9:05 AM, Museum.Studio wrote:<br>SECRET-QUOTED</blockquote></div></body></html>';
check($html($appleHtml) === 'Yes, it is still available.', 'Apple Mail HTML-only email: the blockquote and "Sent from my iPhone" are cut');
check(str_contains($threads, '$text = message_html_reply_text((string) $full[\'html\']);') && !str_contains($threads, 'strip_tags((string) $full[\'html\'])'), 'Every HTML-only email in Messages goes through the HTML cleaner');

check(str_contains($threads, '$text = message_strip_quoted_email($text);') && str_contains($threads, 'return commission_strip_quoted_reply(trim(implode("\n", $kept)));'), 'Every emailed answer in Messages goes through the one cleaner, built on the commission one');
check(!preg_match('/[\x{2014}\x{2013}]/u', $threads) && !preg_match('/\b(colour|favourite|organis|cheque)/i', $threads), 'No em dashes, US spelling');
echo "All reply quote style checks passed.\n";
