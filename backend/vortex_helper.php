<?php
// backend/vortex_helper.php

/**
 * Determine if the incoming HTTP request arrived over HTTPS (including reverse proxies).
 */
function vortexIsHttpsRequest(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    if (($_SERVER['SERVER_PORT'] ?? null) == 443) {
        return true;
    }
    $forwardedProto = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    return $forwardedProto === 'https';
}

/**
 * Strict check for loopback hosts to prevent "localhost.evil.com" SSL bypasses.
 */
function vortexIsLocalHost(string $host): bool
{
    return in_array(strtolower(trim($host, '[]')), ['localhost', '127.0.0.1', '::1'], true);
}

/**
 * Load required Vortex API configuration without hardcoded production secrets.
 */
function vortexRequireConfig(array $env): array
{
    $apiUrl    = trim((string)($env['VORTEX_API_URL'] ?? getenv('VORTEX_API_URL') ?: ''));
    $apiKey    = trim((string)($env['VORTEX_API_KEY'] ?? getenv('VORTEX_API_KEY') ?: ''));
    $apiSecret = trim((string)($env['VORTEX_API_SECRET'] ?? getenv('VORTEX_API_SECRET') ?: ''));
    $eventId   = trim((string)($env['VORTEX_EVENT_ID'] ?? getenv('VORTEX_EVENT_ID') ?: ''));

    if ($apiKey === '' || $apiSecret === '') {
        throw new Exception('Payment gateway credentials are not configured on the server.');
    }

    return [
        'api_url'    => $apiUrl,
        'api_key'    => $apiKey,
        'api_secret' => $apiSecret,
        'event_id'   => $eventId,
    ];
}

/**
 * Build a transport-safe Vortex endpoint URL, forcing HTTPS for non-local hosts.
 */
function vortexBuildEndpointUrl(string $rawApiUrl, string $endpointPath): string
{
    if ($rawApiUrl === '') {
        $host = $_SERVER['HTTP_HOST'] ?? 'icswhmh.com';
        $hostOnly = parse_url('http://' . $host, PHP_URL_HOST) ?: $host;
        $protocol = (vortexIsHttpsRequest() || !vortexIsLocalHost($hostOnly)) ? 'https://' : 'http://';
        $rawApiUrl = $protocol . $host . '/vortex/api';
    }

    $url = rtrim($rawApiUrl, '/') . '/' . ltrim($endpointPath, '/');
    if (!preg_match('#^https?://#i', $url)) {
        $host = $_SERVER['HTTP_HOST'] ?? 'rpay.rajagiri.edu';
        $hostOnly = parse_url('http://' . $host, PHP_URL_HOST) ?: $host;
        $protocol = (vortexIsHttpsRequest() || !vortexIsLocalHost($hostOnly)) ? 'https://' : 'http://';
        $url = $protocol . $host . '/' . ltrim($url, '/');
    }

    $parsedHost = (string)(parse_url($url, PHP_URL_HOST) ?? '');
    $parsedScheme = strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?? 'http'));
    if ($parsedHost !== '' && !vortexIsLocalHost($parsedHost) && $parsedScheme !== 'https') {
        $url = preg_replace('#^http://#i', 'https://', $url);
    }

    return $url;
}

/**
 * Execute an HMAC-SHA256 signed POST request to Vortex without transmitting raw api_secret.
 */
function vortexSignedPost(string $url, array $payload, string $apiSecret): array
{
    unset($payload['api_secret']);
    $jsonBody = json_encode($payload);
    if ($jsonBody === false) {
        throw new Exception('Failed to encode request payload.');
    }

    $timestamp = (string)time();
    $signature = hash_hmac('sha256', $timestamp . '.' . $jsonBody, $apiSecret);

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Accept: application/json',
        'X-Vortex-Timestamp: ' . $timestamp,
        'X-Vortex-Signature: ' . $signature,
    ]);

    $host = (string)(parse_url($url, PHP_URL_HOST) ?? '');
    if (vortexIsLocalHost($host)) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    } else {
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    }

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err !== '') {
        throw new Exception('cURL Error: ' . $err);
    }

    return [
        'http_code' => $httpCode,
        'raw'       => (string)$response,
        'json'      => json_decode((string)$response, true),
    ];
}
