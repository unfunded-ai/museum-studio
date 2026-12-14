<?php
declare(strict_types=1);
// On a phone, opening the inquiry or studio-visit form brings the whole form into the middle of the screen.
// Computers keep the old behavior: the first field is focused.
$js=(string)file_get_contents(__DIR__.'/../public/assets/app-core.js');
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException('FAIL: '.$label);echo "PASS: $label\n";}
check(str_contains($js,"window.matchMedia('(max-width: 700px)').matches"),'the phone behavior is limited to phone widths');
check(str_contains($js,"form.scrollIntoView({ behavior: still ? 'auto' : 'smooth', block: tall ? 'start' : 'center' });"),'on a phone the opened form is scrolled into the middle of the screen');
check(str_contains($js,"} else if (first) {\n        first.focus();"),'on a computer the first field is still focused');
check(substr_count($js,'first.focus()')===1,'the first field is focused in one place only');
