<?php

/**
 * ------------------------------------------------------------
 * razorpay_callback.php
 * ------------------------------------------------------------
 * Project : Vortex Unified Payment Gateway
 *
 * Purpose:
 * Handles Razorpay full-page redirect callbacks (used on Safari / iOS
 * where popups & cross-origin 3DS iframes are blocked).
 * Verifies payment signature (or logs failure), updates transaction state,
 * dispatches client webhooks/notifications, and redirects back to the
 * merchant's redirect_url.
 * ------------------------------------------------------------
 */

require_once __DIR__ . '/../vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/../');
$dotenv->safeLoad();

require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Logger.php';
require_once __DIR__ . '/../classes/CheckoutSession.php';
require_once __DIR__ . '/../classes/PaymentLogger.php';
require_once __DIR__ . '/../classes/TransactionTimeline.php';

/**
 * Append query parameters safely to a URL.
 */
function buildCallbackRedirectUrl(string $baseUrl, array $params): string
{
    $filtered = array_filter($params, static function ($v) {
        return $v !== null && $v !== '';
    });
    $delimiter = (strpos($baseUrl, '?') !== false) ? '&' : '?';
    return $baseUrl . $delimiter . http_build_query($filtered);
}

/**
 * Render a clean fallback HTML error page if redirect_url is unavailable.
 */
function renderCallbackFallbackError(string $title, string $message): void
{
    http_response_code(400);
    header('Content-Type: text/html; charset=UTF-8');
    $t = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $m = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    echo "<!DOCTYPE html><html lang='en'><head><meta charset='UTF-8'><meta name='viewport' content='width=device-width,initial-scale=1.0'><title>{$t}</title><style>body{font-family:system-ui,-apple-system,sans-serif;background:#eef2f9;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:20px}.card{background:#fff;border-radius:16px;padding:32px;max-width:460px;width:100%;text-align:center;box-shadow:0 10px 30px rgba(0,0,0,.08)}h2{color:#0A1938;margin:0 0 12px}p{color:#475569;line-height:1.5;margin:0}</style></head><body><div class='card'><h2>{$t}</h2><p>{$m}</p></div></body></html>";
    exit;
}

$sessionToken = trim((string) ($_GET['session_token'] ?? $_POST['session_token'] ?? ''));

if ($sessionToken === '') {
    Logger::error('Razorpay redirect callback missing session_token.');
    renderCallbackFallbackError('Invalid Payment Session', 'Session token is missing. Please return to the merchant site and check your transaction status.');
}

try {
    $checkoutSession = new CheckoutSession();
    $sessionResult = $checkoutSession->getValidSession($sessionToken);

    if (!($sessionResult['valid'] ?? false) || empty($sessionResult['data'])) {
        Logger::error('Razorpay redirect callback invalid/expired session: ' . substr($sessionToken, 0, 10));
        renderCallbackFallbackError('Session Expired', $sessionResult['message'] ?? 'Your checkout session has expired. Please check your transaction status on the merchant site.');
    }

    $sessionData         = $sessionResult['data'];
    $vortexTransactionId = $sessionData['vortex_transaction_id'];
    $redirectUrl         = $sessionData['redirect_url'];
    $nowIso              = gmdate('Y-m-d H:i:s');
    $amountFormatted     = number_format((float) ($sessionData['amount'] ?? 0), 2, '.', '');
    $currency            = $sessionData['currency'] ?? 'INR';

    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("
        SELECT id, vortex_transaction_id, razorpay_order_id, razorpay_payment_id, amount, currency, status, api_client_id, is_test_mode, customer_email, customer_mobile
        FROM transactions
        WHERE vortex_transaction_id = ?
        LIMIT 1
    ");
    $stmt->execute([$vortexTransactionId]);
    $transaction = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$transaction) {
        Logger::error('Razorpay redirect callback transaction not found: ' . $vortexTransactionId);
        renderCallbackFallbackError('Transaction Not Found', 'Unable to locate this transaction.');
    }

    $razorpayPaymentId = trim((string) ($_POST['razorpay_payment_id'] ?? $_GET['razorpay_payment_id'] ?? ''));
    $razorpayOrderId   = trim((string) ($_POST['razorpay_order_id'] ?? $_GET['razorpay_order_id'] ?? ''));
    $razorpaySignature = trim((string) ($_POST['razorpay_signature'] ?? $_GET['razorpay_signature'] ?? ''));
    $errorData         = $_POST['error'] ?? $_GET['error'] ?? null;

    // --------------------------------------------------------
    // Case A: Razorpay returned an error payload (or no signature)
    // --------------------------------------------------------
    if (!empty($errorData) || $razorpayPaymentId === '' || $razorpaySignature === '') {
        $errArr = is_array($errorData) ? $errorData : [];
        $meta   = [];
        if (!empty($errArr['metadata'])) {
            $meta = is_array($errArr['metadata']) ? $errArr['metadata'] : (json_decode((string) $errArr['metadata'], true) ?: []);
        }

        $failedPaymentId = trim((string) ($meta['payment_id'] ?? $razorpayPaymentId)) ?: null;
        $failedOrderId   = trim((string) ($meta['order_id'] ?? $razorpayOrderId ?: $transaction['razorpay_order_id'])) ?: null;
        $errDesc         = trim((string) ($errArr['description'] ?? 'Payment was not completed or cancelled.'));

        if ($transaction['status'] === 'PENDING') {
            $updFail = $db->prepare("UPDATE transactions SET status = 'FAILED', razorpay_payment_id = COALESCE(razorpay_payment_id, ?) WHERE id = ? AND status = 'PENDING'");
            $updFail->execute([$failedPaymentId, $transaction['id']]);
        }

        PaymentLogger::log([
            'event_type'            => 'payment.failed.callback',
            'transaction_id'        => (int) $transaction['id'],
            'vortex_transaction_id' => $vortexTransactionId,
            'api_client_id'         => $transaction['api_client_id'] ?? null,
            'razorpay_order_id'     => $failedOrderId,
            'razorpay_payment_id'   => $failedPaymentId,
            'currency'              => $currency,
            'amount'                => (float) $transaction['amount'],
            'payment_status'        => 'failed',
            'error_code'            => $errArr['code'] ?? 'CALLBACK_FAILED',
            'error_description'     => $errDesc,
            'error_reason'          => $errArr['reason'] ?? 'payment_failed_or_cancelled',
            'error_step'            => $errArr['step'] ?? 'payment_authentication',
            'error_source'          => $errArr['source'] ?? 'gateway',
            'customer_email'        => $transaction['customer_email'] ?? null,
            'customer_mobile'       => $transaction['customer_mobile'] ?? null,
            'response_payload'      => $_POST ?: $_GET,
        ]);

        TransactionTimeline::record(
            $vortexTransactionId,
            'PAYMENT_FAILED',
            'FAILED',
            [
                'transaction_id' => $transaction['id'],
                'order_id'       => $failedOrderId,
                'payment_id'     => $failedPaymentId,
                'amount'         => $transaction['amount'],
                'currency'       => $currency,
                'reason'         => $errDesc,
                'source'         => 'RAZORPAY_CALLBACK',
                'metadata'       => $errArr,
            ]
        );

        $failRedirect = buildCallbackRedirectUrl($redirectUrl, [
            'vortex_transaction_id' => $vortexTransactionId,
            'status_code'           => 400,
            'date_time'             => $nowIso,
            'amount'                => $amountFormatted,
            'currency'              => $currency,
        ]);
        header('Location: ' . $failRedirect);
        exit;
    }

    // --------------------------------------------------------
    // Case B: Idempotency check if already SUCCESS
    // --------------------------------------------------------
    if ($transaction['status'] === 'SUCCESS') {
        if ($transaction['razorpay_payment_id'] === $razorpayPaymentId) {
            $okRedirect = buildCallbackRedirectUrl($redirectUrl, [
                'vortex_transaction_id' => $vortexTransactionId,
                'status_code'           => 200,
                'date_time'             => $nowIso,
                'amount'                => $amountFormatted,
                'currency'              => $currency,
            ]);
            header('Location: ' . $okRedirect);
            exit;
        }
        renderCallbackFallbackError('Verification Error', 'Mismatched payment ID for already completed transaction.');
    }

    if ($razorpayOrderId === '' || $transaction['razorpay_order_id'] !== $razorpayOrderId) {
        Logger::error('Razorpay redirect callback order ID mismatch for ' . $vortexTransactionId);
        $failRedirect = buildCallbackRedirectUrl($redirectUrl, [
            'vortex_transaction_id' => $vortexTransactionId,
            'status_code'           => 400,
            'date_time'             => $nowIso,
            'amount'                => $amountFormatted,
            'currency'              => $currency,
        ]);
        header('Location: ' . $failRedirect);
        exit;
    }

    // --------------------------------------------------------
    // Case C: Verify Razorpay Signature
    // --------------------------------------------------------
    if (!empty($transaction['is_test_mode']) && (int) $transaction['is_test_mode'] === 1) {
        $keyId     = trim($_ENV['RAZORPAY_TEST_KEY_ID'] ?? $_ENV['RAZORPAY_KEY_ID'] ?? '');
        $keySecret = trim($_ENV['RAZORPAY_TEST_KEY_SECRET'] ?? $_ENV['RAZORPAY_KEY_SECRET'] ?? '');
    } else {
        $keyId     = trim($_ENV['RAZORPAY_LIVE_KEY_ID'] ?? $_ENV['RAZORPAY_KEY_ID'] ?? '');
        $keySecret = trim($_ENV['RAZORPAY_LIVE_KEY_SECRET'] ?? $_ENV['RAZORPAY_KEY_SECRET'] ?? '');
    }

    if ($keyId === '' || $keySecret === '') {
        Logger::error('Razorpay redirect callback missing API credentials.');
        renderCallbackFallbackError('Configuration Error', 'Payment verification credentials are missing.');
    }

    $razorpay = new \Razorpay\Api\Api($keyId, $keySecret);
    $attributes = [
        'razorpay_order_id'   => $razorpayOrderId,
        'razorpay_payment_id' => $razorpayPaymentId,
        'razorpay_signature'  => $razorpaySignature,
    ];

    try {
        $razorpay->utility->verifyPaymentSignature($attributes);
    } catch (\Throwable $e) {
        Logger::error('Razorpay redirect callback invalid signature for ' . $razorpayOrderId . ': ' . $e->getMessage());

        PaymentLogger::logVerification(
            false,
            array_merge($attributes, ['vortex_transaction_id' => $vortexTransactionId, 'session_token' => '[REDACTED]']),
            [
                'transaction_id'        => (int) $transaction['id'],
                'vortex_transaction_id' => $vortexTransactionId,
                'api_client_id'         => $transaction['api_client_id'] ?? null,
                'currency'              => $currency,
                'amount'                => (float) $transaction['amount'],
            ],
            'Invalid Razorpay signature (callback): ' . $e->getMessage()
        );

        $failRedirect = buildCallbackRedirectUrl($redirectUrl, [
            'vortex_transaction_id' => $vortexTransactionId,
            'status_code'           => 400,
            'date_time'             => $nowIso,
            'amount'                => $amountFormatted,
            'currency'              => $currency,
        ]);
        header('Location: ' . $failRedirect);
        exit;
    }

    // --------------------------------------------------------
    // Case D: Mark SUCCESS, dispatch webhooks & notifications, redirect
    // --------------------------------------------------------
    $upd = $db->prepare("
        UPDATE transactions
        SET razorpay_payment_id = ?,
            razorpay_signature = ?,
            status = 'SUCCESS'
        WHERE id = ?
    ");
    $upd->execute([$razorpayPaymentId, $razorpaySignature, $transaction['id']]);

    require_once __DIR__ . '/../classes/Webhook.php';
    $webhook = new Webhook();
    $webhook->dispatchClientWebhook($vortexTransactionId, 'SUCCESS', $transaction['api_client_id']);

    try {
        require_once __DIR__ . '/../classes/NotificationService.php';
        require_once __DIR__ . '/../classes/NotificationCenter.php';

        $fullTxStmt = $db->prepare("
            SELECT t.*, e.event_name, c.client_name
            FROM transactions t
            LEFT JOIN events e ON t.event_id = e.event_id
            LEFT JOIN api_clients c ON t.api_client_id = c.id
            WHERE t.id = ?
        ");
        $fullTxStmt->execute([$transaction['id']]);
        $fullTx = $fullTxStmt->fetch(PDO::FETCH_ASSOC) ?: $transaction;
        NotificationService::notifyPaymentSuccess($fullTx);

        if ((float) $transaction['amount'] >= 10000) {
            NotificationCenter::triggerHighValueTxnAlert(
                $vortexTransactionId,
                (float) $transaction['amount'],
                $transaction['customer_email'],
                $fullTx['client_name'] ?? '',
                (int) $transaction['api_client_id']
            );
        }
    } catch (\Throwable $ne) {
        Logger::error('Notification dispatch error on callback success: ' . $ne->getMessage());
    }

    PaymentLogger::logVerification(
        true,
        array_merge($attributes, ['vortex_transaction_id' => $vortexTransactionId, 'session_token' => '[REDACTED]', 'mode' => 'redirect_callback']),
        [
            'transaction_id'        => (int) $transaction['id'],
            'vortex_transaction_id' => $vortexTransactionId,
            'api_client_id'         => $transaction['api_client_id'] ?? null,
            'currency'              => $currency,
            'amount'                => (float) $transaction['amount'],
            'razorpay_payment_id'   => $razorpayPaymentId,
            'razorpay_order_id'     => $razorpayOrderId,
        ]
    );

    Logger::info("Razorpay redirect callback verified successfully for {$vortexTransactionId} ({$razorpayPaymentId}).");

    $okRedirect = buildCallbackRedirectUrl($redirectUrl, [
        'vortex_transaction_id' => $vortexTransactionId,
        'status_code'           => 200,
        'date_time'             => $nowIso,
        'amount'                => $amountFormatted,
        'currency'              => $currency,
    ]);
    header('Location: ' . $okRedirect);
    exit;

} catch (\Throwable $e) {
    Logger::error('Razorpay redirect callback unexpected error: ' . $e->getMessage());
    renderCallbackFallbackError('Verification Error', 'An unexpected error occurred while verifying your payment. Please check your transaction status on the merchant site.');
}
