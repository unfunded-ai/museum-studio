<?php

declare(strict_types=1);

// 14 October 2026: the phone shows prices too.
// The phone Your works row shows title, then size and price, then the
// status pill, as in the approved 390 x 844 design. Desktop columns are unchanged.

$root = dirname(__DIR__);
$index = (string) file_get_contents($root . '/public/studio/index.php');
$mobile = (string) file_get_contents($root . '/public/assets/mobile.css');
$app = (string) file_get_contents($root . '/public/assets/app.css');

function phone_price_check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

phone_price_check(str_contains($index, '<span class="artwork-phone-line"><?=$phoneLine?></span>'), 'The phone work row has no size and price line.');
phone_price_check(str_contains($index, "format_money((int)\$artwork['price_minor'],(string)\$artwork['currency_code'])"), 'The phone line does not use the saved price and currency.');
phone_price_check(str_contains($index, "'<span>'.h(\$part).'</span>'"), 'Each part of the phone line must be escaped.');
phone_price_check(str_contains($mobile, '.artwork-phone-line>span{white-space:nowrap}'), 'A price must never split across two lines.');
phone_price_check(str_contains($index, "(int)\$artwork['price_minor']>0?"), 'A work without a price would show a zero price on the phone.');
phone_price_check(str_contains($index, "\$dims?trim(\$size):''"), 'A work without measurements would show a bare unit on the phone.');
phone_price_check(str_contains($index, "'Sample artwork'"), 'Sample works must stay marked on the phone.');
phone_price_check(str_contains($app, '.artwork-table--approved .artwork-phone-line{display:none}'), 'The phone line must stay hidden on desktop, where Size and Price have their own columns.');
phone_price_check(str_contains($mobile, '.app-page .artwork-table--approved .artwork-phone-line{display:block;margin-top:2px;font-size:13px;color:#8b857c;'), 'The phone line does not match the approved 13px muted second line.');
phone_price_check(str_contains($mobile, '.artwork-name:has(.artwork-phone-line) small{display:none}'), 'The reference line should give way to size and price on the phone.');
phone_price_check(str_contains($mobile, '.artwork-table--approved .artwork-row>*:nth-child(8){display:grid!important}'), 'The phone status pill must stay visible.');

echo "Phone Your works price contract passed.\n";
