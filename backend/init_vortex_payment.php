<?php
// backend/init_vortex_payment.php
header('Content-Type: application/json');

// 1. Load database & environment configuration
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/vortex_helper.php';

try {
    // Vortex Gateway Configuration (loaded strictly from environment, no hardcoded secrets)
    $vortexCfg = vortexRequireConfig($env);
    $vortexApiUrl    = vortexBuildEndpointUrl($vortexCfg['api_url'], 'create_payment_order.php');
    $vortexApiKey    = $vortexCfg['api_key'];
    $vortexApiSecret = $vortexCfg['api_secret'];
    $vortexEventId   = $vortexCfg['event_id'];
    if ($vortexEventId === '') {
        throw new Exception("Payment gateway Event ID is not configured.");
    }

    // 2. Get raw input data
    $json = file_get_contents('php://input');
    if (($json === '' || $json === false) && php_sapi_name() === 'cli') {
        $json = @file_get_contents('php://stdin');
    }
    $data = json_decode($json, true);
    
    $regId = $data['registration_id'] ?? '';
    if (empty($regId)) {
        throw new Exception("Registration ID is missing.");
    }
    
    // 3. Fetch user data from database
    $stmt = $pdo->prepare("SELECT * FROM user_registrations WHERE registration_id = :reg_id LIMIT 1");
    $stmt->execute([':reg_id' => $regId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$user) {
        throw new Exception("Invalid Registration ID.");
    }
    
    $currency = (strpos(strtolower($user['country_category']), 'india') !== false || strtolower($user['country_category']) === 'national') ? 'INR' : 'USD';
    
    // Determine the return URL for the user after checkout finishes
    $protocol = vortexIsHttpsRequest() ? 'https://' : 'http://';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $basePath = dirname(dirname($_SERVER['SCRIPT_NAME'])); // Back out of backend/
    
    $returnUrl = $protocol . $host . rtrim($basePath, '/\\') . '/backend/verify_vortex_payment.php?reg_id=' . urlencode($regId);
    
    // Normalize mobile number for Vortex/Razorpay:
    // - Indian 10-digit numbers (starting with 6-9): pass as-is
    // - International numbers (with + prefix): pass as-is (E.164)
    // - Anything else: use a safe placeholder so payment is not blocked
    $rawPhone = trim($user['phone'] ?? '');
    if (preg_match('/^[6-9][0-9]{9}$/', $rawPhone)) {
        $mobile = $rawPhone; // Valid Indian number
    } elseif (preg_match('/^\+[1-9][0-9]{6,14}$/', $rawPhone)) {
        $mobile = $rawPhone; // Valid international E.164 number
    } else {
        // Strip non-digits and check if it looks like an international number
        $digitsOnly = preg_replace('/\D/', '', $rawPhone);
        if (strlen($digitsOnly) >= 7 && strlen($digitsOnly) <= 15) {
            $mobile = $digitsOnly;
        } else {
            $mobile = '9999999999'; // Safe fallback placeholder
        }
    }

    // 3. Prepare Vortex API Request (api_secret omitted from JSON; sent as HMAC signature header)
    $payload = [
        'api_key' => $vortexApiKey,
        'event_id' => $vortexEventId,
        'email' => $user['email'],
        'mobile' => $mobile,
        'amount' => $user['base_amount'],
        'currency' => $currency,
        'redirect_url' => $returnUrl
    ];
    
    // 4. Send Signed Request via cURL over HTTPS
    $curlRes = vortexSignedPost($vortexApiUrl, $payload, $vortexApiSecret);
    $response = $curlRes['raw'];
    $httpCode = $curlRes['http_code'];
    $result = $curlRes['json'];
    
    if ($httpCode !== 200 || !isset($result['status']) || $result['status'] !== 'success') {
        $apiError = $result['message'] ?? "Failed to create Vortex payment order. HTTP: {$httpCode}. Response: " . strip_tags($response);
        throw new Exception($apiError);
    }
    
    // 5. Update user_registrations with transaction ID (optional but good practice)
    $vortexTxnId = $result['data']['vortex_transaction_id'];
    $stmtUpdate = $pdo->prepare("UPDATE user_registrations SET transaction_id = :txn_id WHERE registration_id = :reg_id");
    $stmtUpdate->execute([':txn_id' => $vortexTxnId, ':reg_id' => $regId]);
    
    // 6. Return Success Response
    $paymentUrl = $result['data']['payment_url'] ?? '';

    // Align checkout URL host with VORTEX_API_URL only if the gateway returned a mismatched host
    $gatewayHost = parse_url($vortexApiUrl, PHP_URL_HOST);
    $gatewayPath = parse_url($vortexApiUrl, PHP_URL_PATH) ?: '';
    $gatewayBasePath = preg_replace('#/api/?.*$#i', '', $gatewayPath); // e.g. "/vortex" or ""
    $gatewayScheme = parse_url($vortexApiUrl, PHP_URL_SCHEME) ?: 'https';

    $paymentUrlHost = parse_url($paymentUrl, PHP_URL_HOST);
    if ($gatewayHost && $paymentUrlHost && strcasecmp($gatewayHost, $paymentUrlHost) !== 0) {
        $token = '';
        if (preg_match('/[?&]token=([^&]+)/', $paymentUrl, $m)) {
            $token = $m[1];
        }
        $paymentUrl = $gatewayScheme . '://' . $gatewayHost . rtrim($gatewayBasePath, '/') . '/checkout.php?token=' . $token;
    }

    echo json_encode([
        'success' => true,
        'payment_url' => $paymentUrl,
        'vortex_transaction_id' => $vortexTxnId
    ]);

} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
