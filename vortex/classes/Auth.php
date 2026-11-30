<?php

/**
 * ------------------------------------------------------------
 * Auth.php
 * ------------------------------------------------------------
 * Handles authentication of Vortex API clients.
 * ------------------------------------------------------------
 */

require_once __DIR__ . '/ApiClient.php';
require_once __DIR__ . '/Logger.php';


class Auth
{
    private $apiClient;


    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->apiClient = new ApiClient();
    }


    /**
     * --------------------------------------------------------
     * Authenticate API Client
     * --------------------------------------------------------
     * Checks whether the API key and API secret belong
     * to an active Vortex API client.
     * --------------------------------------------------------
     */
    public function authenticate($apiKey, $apiSecret)
    {
        try {

            // Ask ApiClient to verify the credentials.
            $client = $this->apiClient->verifyClient(
                $apiKey,
                $apiSecret
            );


            // Authentication failed.
            if ($client === false) {

                // ApiClient already logs the failed
                // authentication attempt.
                return false;
            }


            // Authentication successful.
            // ApiClient already logs the successful
            // authentication.
            return $client;


        } catch (\Throwable $e) {

            /**
             * Log unexpected authentication errors.
             *
             * IMPORTANT:
             * Never log the API key or API secret.
             */
            Logger::error(
                'Authentication error: '
                . $e->getMessage()
            );

            return false;
        }
    }

    /**
     * Authenticate API client using HMAC-SHA256 headers when provided,
     * falling back to api_key + api_secret for legacy integrations.
     */
    public function authenticateRequest(string $apiKey, ?string $apiSecret, string $rawBody)
    {
        $signature = $this->getHeader('HTTP_X_VORTEX_SIGNATURE', 'X-Vortex-Signature');
        $timestamp = $this->getHeader('HTTP_X_VORTEX_TIMESTAMP', 'X-Vortex-Timestamp');

        if ($signature !== '' || $timestamp !== '') {
            try {
                return $this->apiClient->verifyClientWithSignature($apiKey, $timestamp, $rawBody, $signature);
            } catch (\Throwable $e) {
                Logger::error('HMAC authentication error: ' . $e->getMessage());
                return false;
            }
        }

        if ($apiSecret === null || $apiSecret === '') {
            return false;
        }

        return $this->authenticate($apiKey, $apiSecret);
    }

    private function getHeader(string $serverKey, string $headerName): string
    {
        $val = trim((string)($_SERVER[$serverKey] ?? ''));
        if ($val === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) {
                if (strcasecmp($k, $headerName) === 0) {
                    return trim((string)$v);
                }
            }
        }
        return $val;
    }
}

?>