<?php
// backend/verify_vortex_payment.php
session_start();

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/vortex_helper.php';

$regId = $_GET['reg_id'] ?? '';
$vortexTxnId = $_GET['vortex_transaction_id'] ?? '';
$statusCode = $_GET['status_code'] ?? '';

// Determine Base URL to return to process_payment.php
$protocol = vortexIsHttpsRequest() ? 'https://' : 'http://';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$basePath = dirname(dirname($_SERVER['SCRIPT_NAME']));
$frontendUrl = $protocol . $host . rtrim($basePath, '/\\') . '/process_payment.php?reg_id=' . urlencode($regId);

if (empty($regId) || empty($vortexTxnId)) {
    // Missing required parameters, redirect back to payment page to show failure
    header("Location: " . $frontendUrl);
    exit;
}

try {
    $vortexCfg = vortexRequireConfig($env);
    $vortexApiUrl = vortexBuildEndpointUrl($vortexCfg['api_url'], 'get_payment_status.php');
    $vortexApiKey = $vortexCfg['api_key'];
    $vortexApiSecret = $vortexCfg['api_secret'];

    // Ensure the transaction ID actually belongs to this registration ID
    $stmtCheck = $pdo->prepare("SELECT transaction_id FROM user_registrations WHERE registration_id = :reg_id LIMIT 1");
    $stmtCheck->execute([':reg_id' => $regId]);
    $regRow = $stmtCheck->fetch(PDO::FETCH_ASSOC);
    if (!$regRow || empty($regRow['transaction_id']) || !hash_equals((string)$regRow['transaction_id'], (string)$vortexTxnId)) {
        header("Location: " . $frontendUrl . "&status=error");
        exit;
    }

    // 1. Verify the transaction with Vortex API using HMAC-SHA256 signature (no raw api_secret in body)
    $payload = [
        'api_key' => $vortexApiKey,
        'vortex_transaction_id' => $vortexTxnId
    ];

    $curlRes = vortexSignedPost($vortexApiUrl, $payload, $vortexApiSecret);
    $httpCode = $curlRes['http_code'];
    $result = $curlRes['json'];

    if ($httpCode === 200 && isset($result['status']) && $result['status'] === 'success' && $result['data']['payment_status'] === 'SUCCESS') {
        // Payment is verified as SUCCESS and bound to matching transaction_id
        $stmtUpdate = $pdo->prepare("UPDATE user_registrations SET payment_status = 'Completed' WHERE registration_id = :reg_id AND transaction_id = :txn_id");
        $stmtUpdate->execute([':reg_id' => $regId, ':txn_id' => $vortexTxnId]);
        
        // Redirect back to frontend
        header("Location: " . $frontendUrl . "&status=success");
        exit;
    } else {
        // Payment failed or is pending
        $stmtUpdate = $pdo->prepare("UPDATE user_registrations SET payment_status = 'Failed' WHERE registration_id = :reg_id AND transaction_id = :txn_id");
        $stmtUpdate->execute([':reg_id' => $regId, ':txn_id' => $vortexTxnId]);
        
        header("Location: " . $frontendUrl . "&status=failed");
        exit;
    }

} catch (Exception $e) {
    // In case of DB error or script error, return to frontend
    header("Location: " . $frontendUrl . "&status=error");
    exit;
}
