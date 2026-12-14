<?php

declare(strict_types=1);

defined('STUDIO_OPS') || exit;

interface PaymentHttpTransport
{
    /** @return array{status:int,headers:array<string,string>,body:string} */
    public function request(string $method, string $url, array $headers, ?string $body): array;
}

final class CurlPaymentHttpTransport implements PaymentHttpTransport
{
    public function request(string $method, string $url, array $headers, ?string $body): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Secure payment transport is unavailable on this server.');
        }
        $headerLines = [];
        foreach ($headers as $key => $value) {
            $headerLines[] = is_int($key) ? (string) $value : (string) $key . ': ' . (string) $value;
        }
        $responseHeaders = [];
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                return strlen($line);
            },
        ]);
        // PHP on Windows ships without a certificate list. Use the computer's own trusted list there,
        // so PayPal's certificate is still checked. Web hosts (Linux) already have one.
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLOPT_SSL_OPTIONS') && defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt($handle, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
        if ($body !== null) curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if (!is_string($response)) throw new PaymentProviderRequestException('provider_transport_failure');
        return ['status'=>$status,'headers'=>$responseHeaders,'body'=>$response];
    }
}

final class PaymentProviderRequestException extends RuntimeException
{
    public function __construct(private readonly string $safeCode)
    {
        parent::__construct('The payment provider could not complete the request. Nothing was enabled or charged.');
    }

    public function providerCode(): string
    {
        return $this->safeCode;
    }
}

function payment_http_safe_provider_code(int$status,mixed$rawBody):string
{
    $parts=['provider','http',(string)max(0,$status)];$decoded=is_string($rawBody)?json_decode($rawBody,true):null;$candidates=[];if(is_array($decoded)){$candidates[]=$decoded['name']??null;$error=is_array($decoded['error']??null)?$decoded['error']:[];$candidates[]=$error['code']??null;$candidates[]=$error['type']??null;$candidates[]=$error['param']??null;foreach((array)($decoded['details']??[])as$detail)if(is_array($detail))$candidates[]=$detail['issue']??null;foreach((array)($decoded['errors']??[])as$providerError)if(is_array($providerError)){$candidates[]=$providerError['category']??null;$candidates[]=$providerError['code']??null;$candidates[]=$providerError['field']??null;$extensions=is_array($providerError['extensions']??null)?$providerError['extensions']:[];$candidates[]=$extensions['code']??null;$path=(array)($providerError['path']??[]);$candidates[]=$path!==[]?end($path):null;}}
    foreach($candidates as$candidate){$candidate=strtoupper(trim((string)$candidate));if(preg_match('/^[A-Z][A-Z0-9_]{2,40}$/',$candidate)!==1)continue;$parts[]=strtolower($candidate);if(count($parts)>=5)break;}
    return substr(implode('_',$parts),0,58);
}

/**
 * @param array{hosts:list<string>,methods:list<string>,path_patterns:list<string>} $policy
 * @return array<string,mixed>
 */
function payment_http_json_request(
    PaymentHttpTransport $transport,
    array $policy,
    string $method,
    string $url,
    array $headers,
    array|object|null $body
): array {
    $method = strtoupper($method);
    $parts = parse_url($url);
    $host = strtolower((string) ($parts['host'] ?? ''));
    $path = (string) ($parts['path'] ?? '');
    $allowedHosts = array_map('strtolower', $policy['hosts'] ?? []);
    $allowedMethods = array_map('strtoupper', $policy['methods'] ?? []);
    $pathAllowed = false;
    foreach ($policy['path_patterns'] ?? [] as $pattern) {
        if (@preg_match((string) $pattern, $path) === 1) {
            $pathAllowed = true;
            break;
        }
    }
    if (($parts['scheme'] ?? '') !== 'https' || $host === '' || isset($parts['user'], $parts['pass'], $parts['fragment'])
        || !in_array($host, $allowedHosts, true)
        || !in_array($method, $allowedMethods, true)
        || !$pathAllowed) {
        throw new InvalidArgumentException('Unsupported payment provider request.');
    }

    $encodedBody = $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if ($encodedBody !== null) $headers['Content-Type'] = 'application/json';
    $response = $transport->request($method, $url, $headers, $encodedBody);
    $status = (int) ($response['status'] ?? 0);
    $rawBody = $response['body'] ?? null;
    if ($status < 200 || $status >= 300) {
        throw new PaymentProviderRequestException(payment_http_safe_provider_code($status,$rawBody));
    }
    if (!is_string($rawBody)) {
        throw new PaymentProviderRequestException('provider_unreadable_response');
    }
    $decoded = json_decode($rawBody, true);
    if (!is_array($decoded)) {
        throw new PaymentProviderRequestException('provider_unreadable_response');
    }
    return $decoded;
}

/**
 * OAuth token endpoints that require application/x-www-form-urlencoded
 * use the same host/method/path and copy-safe response boundary as JSON calls.
 *
 * @param array{hosts:list<string>,methods:list<string>,path_patterns:list<string>} $policy
 * @return array<string,mixed>
 */
function payment_http_form_request(
    PaymentHttpTransport $transport,
    array $policy,
    string $method,
    string $url,
    array $headers,
    array $body
): array {
    $method = strtoupper($method);
    $parts = parse_url($url);
    $host = strtolower((string) ($parts['host'] ?? ''));
    $path = (string) ($parts['path'] ?? '');
    $pathAllowed = false;
    foreach ($policy['path_patterns'] ?? [] as $pattern) {
        if (@preg_match((string) $pattern, $path) === 1) {
            $pathAllowed = true;
            break;
        }
    }
    if (($parts['scheme'] ?? '') !== 'https'
        || $host === ''
        || isset($parts['user'], $parts['pass'], $parts['fragment'])
        || !in_array($host, array_map('strtolower', $policy['hosts'] ?? []), true)
        || !in_array($method, array_map('strtoupper', $policy['methods'] ?? []), true)
        || !$pathAllowed) {
        throw new InvalidArgumentException('Unsupported payment provider request.');
    }
    $headers['Content-Type'] = 'application/x-www-form-urlencoded';
    $response = $transport->request($method, $url, $headers, http_build_query($body, '', '&', PHP_QUERY_RFC3986));
    $status = (int) ($response['status'] ?? 0);
    $rawBody = $response['body'] ?? null;
    if ($status < 200 || $status >= 300) {
        throw new PaymentProviderRequestException(payment_http_safe_provider_code($status,$rawBody));
    }
    if (!is_string($rawBody)) {
        throw new PaymentProviderRequestException('provider_unreadable_response');
    }
    $decoded = json_decode($rawBody, true);
    if (!is_array($decoded)) {
        throw new PaymentProviderRequestException('provider_unreadable_response');
    }
    return $decoded;
}
