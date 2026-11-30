<?php

header('Content-Type: application/json');

ini_set('display_errors', 0);
error_reporting(E_ALL);

try {
    require_once __DIR__ . '/db.php';

    $email = trim($_GET['email'] ?? '');

    if (empty($email)) {
        echo json_encode(['success' => false, 'error' => 'Email is required.']);
        exit;
    }

    $stmtReg = $pdo->prepare("SELECT payment_status FROM user_registrations WHERE email = :email LIMIT 1");
    $stmtReg->execute([':email' => $email]);
    $regRow = $stmtReg->fetch(PDO::FETCH_ASSOC);
    $isRegistered = $regRow !== false;
    $paymentStatus = $isRegistered ? $regRow['payment_status'] : null;

    $stmtAbs = $pdo->prepare("SELECT COUNT(*) FROM abstract_details WHERE LOWER(TRIM(email)) = LOWER(:email)");
    $stmtAbs->execute([':email' => $email]);
    $hasAbstract = $stmtAbs->fetchColumn() > 0;

    echo json_encode([
        'success'        => true,
        'is_registered'  => $isRegistered,
        'payment_status' => $paymentStatus,
        'has_abstract'   => $hasAbstract
    ]);

} catch (\Throwable $e) {
    error_log("check_email error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'A server error occurred while checking email.'
    ]);
}
?>
