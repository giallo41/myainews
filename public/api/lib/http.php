<?php
declare(strict_types=1);

/**
 * Minimal HTTP client (curl).
 * @return array{0:int,1:string} [status, body]
 */
function http_request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30, bool $follow = true): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP curl extension is not available on this server');
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_USERAGENT => 'myainews/0.1 (personal news reader)',
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $response = curl_exec($ch);
    if ($response === false) {
        $error = curl_error($ch);
        throw new RuntimeException("HTTP request failed: $error");
    }
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    // No curl_close(): handles close when freed (PHP 8+), and the call is deprecated in PHP 8.5.
    return [$status, (string) $response];
}
