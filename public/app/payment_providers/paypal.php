<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;
require_once __DIR__.'/../tax/government_tax_engine.php';

/**
 * PayPal with the artist's own Client ID and Secret. The money goes to the PayPal
 * account that owns those codes. There is no partner, no other seller and no
 * attribution code anywhere in a request.
 */
final class PayPalPaymentAdapter implements PaymentProviderAdapter, PaymentCheckoutTruthAdapter
{
    private function apiHost(): string { return $this->environment === 'sandbox' ? 'api-m.sandbox.paypal.com' : 'api-m.paypal.com'; }

    public function __construct(
        private readonly PaymentHttpTransport $transport,
        private readonly string $clientId,
        private readonly string $secret,
        private readonly string $environment = 'live'
    ) {
    }

    public function configurationStatus(string $environment): array
    {
        return ['provider'=>'paypal','environment'=>$environment,'configured'=>$this->clientId!==''&&$this->secret!==''&&in_array($this->environment,['live','sandbox'],true)];
    }

    /** True when PayPal gives out an access token for these codes. Throws PaymentProviderRequestException when it does not. */
    public function checkCodes(): bool
    {
        $this->token();
        return true;
    }

    public function refreshReadiness(array $connection): array
    {
        $this->token();
        return ['lifecycle_state'=>'ready'];
    }

    public function createCheckout(array $connection, array $checkout): array
    {
        $money = static fn(int $amount): array => ['currency_code'=>$checkout['currency_code'],'value'=>number_format($amount/100, 2, '.', '')];
        $address = ['address_line_1'=>$checkout['buyer_address_line1'],'admin_area_2'=>$checkout['buyer_city'],'postal_code'=>$checkout['buyer_postal_code'],'country_code'=>$checkout['buyer_country_code']];
        if (!empty($checkout['buyer_state_code'])) $address['admin_area_1'] = $checkout['buyer_state_code'];
        // A studio abroad whose price includes its tax: PayPal shows the price the buyer pays and adds no tax on top.
        $included = function_exists('studio_vat_rule_is_included') && studio_vat_rule_is_included((string)($checkout['tax_rule_version'] ?? ''));
        $itemMinor = (int)$checkout['artwork_minor'] + ($included ? (int)$checkout['artwork_tax_minor'] : 0);
        $shippingMinor = (int)$checkout['shipping_minor'] + ($included ? (int)$checkout['shipping_tax_minor'] : 0);
        $taxMinor = $included ? 0 : (int)$checkout['tax_minor'];
        $item = ['name'=>$checkout['item_title'],'quantity'=>'1','unit_amount'=>$money($itemMinor),'category'=>'PHYSICAL_GOODS'];
        if ($included && trim((string)($checkout['tax_price_note'] ?? '')) !== '') $item['description'] = mb_substr(trim((string)$checkout['tax_price_note']), 0, 127);
        $order = $this->json('POST', '/v2/checkout/orders', [
            'intent'=>'CAPTURE',
            'purchase_units'=>[[
                'custom_id'=>$checkout['checkout_id'],'invoice_id'=>$checkout['tax_snapshot_sha256'],
                'amount'=>$money((int)$checkout['amount_minor']) + ['breakdown'=>['item_total'=>$money($itemMinor),'shipping'=>$money($shippingMinor),'tax_total'=>$money($taxMinor)]],
                'items'=>[$item],
                'shipping'=>['address'=>$address] + (trim((string)($checkout['buyer_name'] ?? '')) !== '' ? ['name'=>['full_name'=>mb_substr(trim((string)$checkout['buyer_name']), 0, 300)]] : []),
            ]],
            'payment_source'=>['paypal'=>['experience_context'=>['return_url'=>$checkout['success_url'],'cancel_url'=>$checkout['cancel_url'],'user_action'=>'PAY_NOW','shipping_preference'=>'SET_PROVIDED_ADDRESS']]],
        ], (string)$checkout['idempotency_key']);
        return ['provider_checkout_reference'=>$this->id($order, 'ORDER'),'redirect_url'=>$this->linkAny($order, ['payer-action','approve'], 'www.paypal.com'),'checkout_state'=>'pending'];
    }

    public function refreshCheckout(array $connection, array $checkout): array
    {
        $orderId = (string)($checkout['provider_checkout_reference'] ?? '');
        if ($orderId === '') throw new InvalidArgumentException('Invalid PayPal checkout order.');
        $row = $this->json('GET', '/v2/checkout/orders/'.rawurlencode($orderId), null);
        $unit = (array)($row['purchase_units'][0] ?? []);
        if (($row['id'] ?? '') !== $orderId || count($row['purchase_units'] ?? []) !== 1 || ($unit['custom_id'] ?? '') !== $checkout['checkout_id']
            || ($unit['invoice_id'] ?? '') !== $checkout['tax_snapshot_sha256']
            || payment_provider_decimal_to_minor((string)($unit['amount']['value'] ?? '')) !== (int)$checkout['amount_minor']
            || ($unit['amount']['currency_code'] ?? '') !== $checkout['currency_code']) throw new RuntimeException('PayPal order does not match the checkout.');
        $a = (array)($unit['shipping']['address'] ?? []);
        $delivery = government_tax_normalize_delivery_address(['address_line1'=>$a['address_line_1'] ?? '','city'=>$a['admin_area_2'] ?? '','state_code'=>$a['admin_area_1'] ?? '','postal_code'=>$a['postal_code'] ?? '','country_code'=>$a['country_code'] ?? '']);
        if (!hash_equals($checkout['buyer_postal_fingerprint'], government_tax_delivery_fingerprint($delivery))) throw new RuntimeException('PayPal delivery address differs from the tax calculation.');
        if ((string)($row['status'] ?? '') === 'APPROVED') $row = $this->json('POST', '/v2/checkout/orders/'.rawurlencode($orderId).'/capture', (object)[], (string)($checkout['idempotency_key'] ?? '').'-capture');
        $capture = (array)($row['purchase_units'][0]['payments']['captures'][0] ?? []);
        $amount = (array)($capture['amount'] ?? $row['purchase_units'][0]['amount'] ?? []);
        $name = trim((string)($row['payer']['name']['given_name'] ?? '').' '.(string)($row['payer']['name']['surname'] ?? ''));
        $captureStatus = (string)($capture['status'] ?? '');
        $paid = in_array($captureStatus, ['COMPLETED','PARTIALLY_REFUNDED','REFUNDED'], true);
        $total = payment_provider_decimal_to_minor((string)($amount['value'] ?? ''));
        return [
            'provider_payment_reference'=>($capture['id'] ?? '') !== '' ? (string)$capture['id'] : null,
            'payment_state'=>$paid ? 'confirmed' : ((string)($row['status'] ?? '') === 'VOIDED' ? 'cancelled' : 'pending'),
            'amount_minor'=>$total,'currency_code'=>(string)($amount['currency_code'] ?? ''),
            'buyer_name'=>$name,'buyer_email'=>(string)($row['payer']['email_address'] ?? ''),
            'refund_state'=>$captureStatus === 'REFUNDED' ? 'confirmed' : ($captureStatus === 'PARTIALLY_REFUNDED' ? 'partial' : 'not_started'),
            'refunded_minor'=>$captureStatus === 'REFUNDED' ? $total : 0,'dispute_state'=>'none',
        ];
    }

    /** The codes live only in this app. There is nothing at PayPal to switch off; the artist can delete the app in PayPal if they want to. */
    public function revoke(array $connection): array
    {
        return ['lifecycle_state'=>'disconnected','remote_revoked'=>true,'reason_code'=>'local_disconnect'];
    }

    private function id(array $row, string $label): string
    {
        $id = (string)($row['id'] ?? '');
        if ($id === '') throw new RuntimeException("PayPal returned an invalid {$label} identity.");
        return $id;
    }

    private function link(array $row, string $rel, string $host): string
    {
        foreach ((array)($row['links'] ?? []) as $l) {
            $url = (string)($l['href'] ?? '');
            if (($l['rel'] ?? '') === $rel && strtolower((string)(parse_url($url)['host'] ?? '')) === $host && str_starts_with($url, 'https://')) return $url;
        }
        throw new RuntimeException('PayPal did not return a safe hosted address.');
    }

    private function linkAny(array $row, array $relations, string $host): string
    {
        foreach ($relations as $rel) {
            try { return $this->link($row, (string)$rel, $host); } catch (RuntimeException) {}
        }
        throw new RuntimeException('PayPal did not return a safe hosted address.');
    }

    private function token(): string
    {
        $policy = ['hosts'=>[$this->apiHost()],'methods'=>['POST'],'path_patterns'=>['#^/v1/oauth2/token$#']];
        $row = payment_http_form_request($this->transport, $policy, 'POST', 'https://'.$this->apiHost().'/v1/oauth2/token', ['Authorization'=>'Basic '.base64_encode($this->clientId.':'.$this->secret)], ['grant_type'=>'client_credentials']);
        $token = (string)($row['access_token'] ?? '');
        if (strlen($token) < 20) throw new PaymentProviderRequestException('provider_no_access_token');
        return $token;
    }

    private function json(string $method, string $path, array|object|null $body, string $requestId = ''): array
    {
        $headers = ['Authorization'=>'Bearer '.$this->token(),'Accept'=>'application/json'];
        if ($requestId !== '') $headers['PayPal-Request-Id'] = $requestId;
        $policy = ['hosts'=>[$this->apiHost()],'methods'=>['GET','POST'],'path_patterns'=>['#^/v2/checkout/orders(?:/[A-Za-z0-9_-]+(?:/capture)?)?$#']];
        return payment_http_json_request($this->transport, $policy, $method, 'https://'.$this->apiHost().$path, $headers, $body);
    }
}
