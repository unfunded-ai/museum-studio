<?php
declare(strict_types=1);
$source = (string) file_get_contents(dirname(__DIR__) . '/public/app/public_gallery.php');
foreach (['The artist will reply to you directly', 'The artist will agree the details', 'Please wait for the artist to agree', 'will contact you about payment and delivery'] as $promise) {
    if (str_contains($source, $promise)) throw new RuntimeException('Public copy must not promise an artist response: ' . $promise);
}
if (!str_contains($source, 'Sending this request does not confirm a visit.') || !str_contains($source, 'This is not a confirmed appointment.')) {
    throw new RuntimeException('Visit requests must remain distinct from confirmed appointments.');
}
echo "Visit presentation copy contract passed.\n";
