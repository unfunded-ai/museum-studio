<?php
declare(strict_types=1);
define('STUDIO_OPS', true);
require_once dirname(__DIR__) . '/public/app/ui_text.php';
require_once dirname(__DIR__) . '/public/app/modules.php';
require_once dirname(__DIR__) . '/public/app/studio_rentals.php';
require_once dirname(__DIR__) . '/public/app/payment_checkout.php';

$sale = sale_tone(['status' => 'cancelled']);
if ($sale['key'] !== 'cancelled' || $sale['label'] !== 'Canceled') {
    throw new RuntimeException('Sales must keep the stored state and display US spelling.');
}
[$label, $tone] = studio_rental_state(['status' => 'cancelled'], [], '2026-10-19');
if ($label !== 'Canceled' || $tone !== 'grey') {
    throw new RuntimeException('Rental display spelling must not rename its stored state or styling code.');
}
[$level, $copy] = payment_checkout_public_status_copy('cancelled');
if ($level !== 'notice' || $copy !== 'Checkout was canceled or expired. The artwork has not been recorded as sold.') {
    throw new RuntimeException('Checkout must retain its existing state mapping and display US spelling.');
}
echo "US display spelling and unchanged status identifiers: passed.\n";
