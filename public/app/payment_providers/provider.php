<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

/** What the app asks of a payment company. Today that is PayPal, with the artist's own Client ID and Secret. */
interface PaymentProviderAdapter
{
    /** @return array<string,mixed> */
    public function configurationStatus(string $environment): array;

    /** Asks the provider whether the stored codes still work. @return array<string,mixed> */
    public function refreshReadiness(array $connection): array;

    /** @return array<string,mixed> */
    public function createCheckout(array $connection, array $checkout): array;

    /** @return array<string,mixed> */
    public function revoke(array $connection): array;
}

interface PaymentCheckoutTruthAdapter
{
    /** @return array<string,mixed> */
    public function refreshCheckout(array $connection, array $checkout): array;
}

function payment_provider_decimal_to_minor(string $value): int
{
    $value=trim($value);
    if(preg_match('/^(0|[1-9][0-9]{0,11})(?:\.([0-9]{1,2}))?$/',$value,$match)!==1)throw new RuntimeException('The provider returned an invalid monetary amount.');
    return ((int)$match[1]*100)+(int)str_pad((string)($match[2]??''),2,'0');
}
