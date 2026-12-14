<?php

declare(strict_types=1);

define('STUDIO_OPS', true);

function security_check(bool $condition, string $message): void
{
    if ($condition) {
        return;
    }
    fwrite(STDERR, "Payment security test failed: {$message}\n");
    exit(1);
}

$source = dirname(__DIR__) . '/public/app/payment_security.php';
security_check(is_file($source), 'the payment security boundary is missing');
require $source;

security_check(payment_security_runtime_is_usable(['curl' => true, 'openssl_aead' => true, 'sodium_aead' => false]), 'cURL plus authenticated OpenSSL must be accepted');
security_check(payment_security_runtime_is_usable(['curl' => true, 'openssl_aead' => false, 'sodium_aead' => true]), 'cURL plus authenticated Sodium must be accepted');
security_check(!payment_security_runtime_is_usable(['curl' => false, 'openssl_aead' => true, 'sodium_aead' => true]), 'missing cURL must fail closed');
security_check(!payment_security_runtime_is_usable(['curl' => true, 'openssl_aead' => false, 'sodium_aead' => false]), 'missing authenticated encryption must fail closed');

$derivedMaterial = payment_credential_key_material(str_repeat('a', 64));
$derivedAgain = payment_credential_key_material(str_repeat('a', 64));
$derivedBytes = base64_decode($derivedMaterial['encoded_key'], true);
security_check(is_string($derivedBytes) && strlen($derivedBytes) === 32, 'the application key must derive exactly 256 payment-only bits');
security_check($derivedMaterial === $derivedAgain, 'the derived key must remain stable across requests');
security_check($derivedMaterial['key_version'] === 'app-v1', 'derived credentials must record a stable key version');
security_check($derivedMaterial['encoded_key'] !== base64_encode(str_repeat('a', 32)), 'the payment key must be domain-separated from the application key');
security_check(payment_credential_key_material('short')['encoded_key'] === '', 'an unsafe application key must not enable credential storage');

$redacted = payment_redact_sensitive([
    'access_token' => 'merchant-access-token',
    'nested' => ['refreshToken' => 'merchant-refresh-token', 'merchant_id' => 'SAFE-MERCHANT-ID'],
    'Authorization' => 'Bearer top-secret',
    'ordinary' => 'safe text',
]);
security_check($redacted['access_token'] === '[REDACTED]', 'access tokens must be redacted');
security_check($redacted['nested']['refreshToken'] === '[REDACTED]', 'nested refresh tokens must be redacted');
security_check($redacted['Authorization'] === '[REDACTED]', 'authorization headers must be redacted');
security_check($redacted['nested']['merchant_id'] === 'SAFE-MERCHANT-ID' && $redacted['ordinary'] === 'safe text', 'copy-safe identifiers and ordinary text must survive redaction');

security_check(interface_exists('PaymentCredentialCipher'), 'the injectable credential cipher boundary is missing');
security_check(class_exists('RuntimePaymentCredentialCipher'), 'the production authenticated-encryption cipher is missing');
final class ContractCredentialCipher implements PaymentCredentialCipher
{
    public function encrypt(string $plaintext, string $associatedData): array
    {
        return ['ciphertext' => base64_encode($associatedData . "\0" . $plaintext), 'nonce' => base64_encode('contract-nonce'), 'key_version' => 'test-v1'];
    }

    public function decrypt(string $ciphertext, string $nonce, string $keyVersion, string $associatedData): string
    {
        $decoded = base64_decode($ciphertext, true);
        $prefix = $associatedData . "\0";
        if (!is_string($decoded) || !str_starts_with($decoded, $prefix) || $nonce !== base64_encode('contract-nonce') || $keyVersion !== 'test-v1') {
            throw new RuntimeException('Credential authentication failed.');
        }
        return substr($decoded, strlen($prefix));
    }
}

$cipher = new ContractCredentialCipher();
$bundle = payment_encrypt_credential_bundle($cipher, ['access_token' => 'access-secret', 'refresh_token' => 'refresh-secret'], 'studio:8:paypal:live');
security_check(!str_contains(json_encode($bundle, JSON_THROW_ON_ERROR), 'access-secret'), 'encrypted credential rows must not contain the access-token plaintext');
security_check(!str_contains(json_encode($bundle, JSON_THROW_ON_ERROR), 'refresh-secret'), 'encrypted credential rows must not contain the refresh-token plaintext');
$plain = payment_decrypt_credential_bundle($cipher, $bundle, 'studio:8:paypal:live');
security_check($plain === ['access_token' => 'access-secret', 'refresh_token' => 'refresh-secret'], 'the authenticated studio/provider/environment context must recover both tokens');
$wrongContextRejected = false;
try {
    payment_decrypt_credential_bundle($cipher, $bundle, 'studio:9:paypal:live');
} catch (RuntimeException) {
    $wrongContextRejected = true;
}
security_check($wrongContextRejected, 'credentials must not decrypt for another studio context');

fwrite(STDOUT, "PASS: payment runtime gates, key derivation, encryption and secret redaction fail closed.\n");
