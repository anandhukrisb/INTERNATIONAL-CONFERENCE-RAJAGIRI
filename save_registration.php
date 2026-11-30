<?php
// save_registration.php
header('Content-Type: application/json');

// Disable display_errors so HTML warnings don't break the JSON response
ini_set('display_errors', 0);
error_reporting(E_ALL);

session_start();

try {
    error_log("save_registration.php: Script started.");
    // 1. Get database connection using PDO
    require_once __DIR__ . '/backend/db.php';
    error_log("save_registration.php: Database connection loaded.");

    // 2. Read the JSON payload from the request body
    $json = file_get_contents('php://input');
    error_log("save_registration.php: Payload received: " . $json);
    $data = json_decode($json, true);

    if (!$data) {
        throw new Exception("Invalid JSON payload received.");
    }

    // 3. Extract variables from payload
    $designation = !empty($data['designation']) ? trim($data['designation']) : null;
    $firstName = trim($data['firstName'] ?? '');
    $middleName = $data['middleName'] ?? null;
    $lastName = trim($data['lastName'] ?? '');
    $email = trim($data['email'] ?? '');
    $organization = trim($data['organization'] ?? '');
    $phone = trim($data['phone'] ?? '');
    $communicationAddress = !empty($data['communicationAddress']) ? trim($data['communicationAddress']) : null;
    $dob = $data['dob'] ?? null;
    $participantType = trim($data['participantType'] ?? '');
    $countryCategory = trim($data['countryCategory'] ?? '');
    $country = trim($data['country'] ?? 'Unknown');
    $passportNumber = !empty($data['passportNumber']) ? trim($data['passportNumber']) : null;
    $package = trim($data['requiredPackage'] ?? '');
    $modeOfPresentation = !empty($data['modeOfPresentation']) ? trim($data['modeOfPresentation']) : null;
    $typeOfPresentation = !empty($data['typeOfPresentation']) ? trim($data['typeOfPresentation']) : null;
    $foodPreference = !empty($data['foodPreference']) ? trim($data['foodPreference']) : null;
    $abstractSubmitted = $data['abstractSubmitted'] ?? 'no';
    $abstractEmail = $data['abstractEmail'] ?? null;
    $emailConsent = (!empty($data['emailConsent']) && strtolower(trim((string)$data['emailConsent'])) === 'yes') ? 'yes' : 'no';
    $baseAmount = $data['baseAmount'] ?? 0;
    $paymentStatus = $data['paymentStatus'] ?? 'Not Completed';

    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'A valid email address is required.']);
        exit;
    }

    if (empty($_SESSION['verified_email']) || strcasecmp(trim($_SESSION['verified_email']), $email) !== 0) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Email verification required. Please verify your email via OTP first.']);
        exit;
    }

    if (empty($firstName) || empty($lastName) || empty($organization) || empty($phone) || empty($participantType) || empty($package)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Please complete all required registration fields.']);
        exit;
    }

    // 4. Check if the email already exists to prevent duplicate registrations and data overwriting
    $stmtCheck = $pdo->prepare("SELECT registration_id, id FROM user_registrations WHERE email = :email LIMIT 1");
    $stmtCheck->execute([':email' => $email]);
    $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        throw new Exception("This email is already registered.");
    }

    // 5. Generate a unique registration ID and INSERT
        do {
            $midnight = strtotime('today');
            $now = microtime(true);
            $millisecondsSinceMidnight = (int)(($now - $midnight) * 1000);
            $base36_ms = strtoupper(base_convert($millisecondsSinceMidnight, 10, 36));
            
            $registrationId = 'ICSW' . date('ymd') . '-' . $base36_ms;

            // Check if it exists
            $stmtCheckId = $pdo->prepare("SELECT id FROM user_registrations WHERE registration_id = :reg_id");
            $stmtCheckId->execute([':reg_id' => $registrationId]);
            
            if ($stmtCheckId->fetch()) {
                // If it exists (extremely rare collision), wait 1 millisecond and retry
                usleep(1000);
            } else {
                break;
            }
        } while (true);

        error_log("save_registration.php: Generated secure unique registration_id = $registrationId");

        // Ensure email_consent column exists safely (never fail registration if ALTER is unavailable)
        $hasEmailConsentCol = false;
        try {
            $colStmt = $pdo->query("SHOW COLUMNS FROM user_registrations LIKE 'email_consent'");
            if ($colStmt && $colStmt->fetch()) {
                $hasEmailConsentCol = true;
            } else {
                $pdo->exec("ALTER TABLE user_registrations ADD COLUMN email_consent ENUM('yes', 'no') DEFAULT 'no' AFTER abstract_email");
                $hasEmailConsentCol = true;
            }
        } catch (\Throwable $colErr) {
            error_log("save_registration.php: Optional email_consent column check/add skipped - " . $colErr->getMessage());
        }

        if ($hasEmailConsentCol) {
            $sql = "INSERT INTO user_registrations (
                registration_id, designation, first_name, middle_name, last_name, email,
                organization, phone, communication_address, date_of_birth, participant_category, country, passport_number, country_category,
                package, mode_of_presentation, type_of_presentation, food_preference, abstract_submitted, abstract_email, email_consent, base_amount, payment_status
            ) VALUES (
                :reg_id, :desig, :fname, :mname, :lname, :email,
                :org, :phone, :comm_addr, :dob, :ptype, :country, :passport, :ccat,
                :pkg, :mode_pres, :type_pres, :food_pref, :absub, :abemail, :email_consent, :baseamt, :paystat
            )";
        } else {
            $sql = "INSERT INTO user_registrations (
                registration_id, designation, first_name, middle_name, last_name, email,
                organization, phone, communication_address, date_of_birth, participant_category, country, passport_number, country_category,
                package, mode_of_presentation, type_of_presentation, food_preference, abstract_submitted, abstract_email, base_amount, payment_status
            ) VALUES (
                :reg_id, :desig, :fname, :mname, :lname, :email,
                :org, :phone, :comm_addr, :dob, :ptype, :country, :passport, :ccat,
                :pkg, :mode_pres, :type_pres, :food_pref, :absub, :abemail, :baseamt, :paystat
            )";
        }

        $params = [
            ':reg_id'    => $registrationId,
            ':desig'     => $designation,
            ':fname'     => $firstName,
            ':mname'     => $middleName,
            ':lname'     => $lastName,
            ':email'     => $email,
            ':org'       => $organization,
            ':phone'     => $phone,
            ':comm_addr' => $communicationAddress,
            ':dob'       => $dob,
            ':ptype'     => $participantType,
            ':country'   => $country,
            ':passport'  => $passportNumber,
            ':ccat'      => $countryCategory,
            ':pkg'       => $package,
            ':mode_pres' => $modeOfPresentation,
            ':type_pres' => $typeOfPresentation,
            ':food_pref' => $foodPreference,
            ':absub'     => $abstractSubmitted,
            ':abemail'   => $abstractEmail,
            ':baseamt'   => $baseAmount,
            ':paystat'   => $paymentStatus
        ];
        if ($hasEmailConsentCol) {
            $params[':email_consent'] = $emailConsent;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $dbId = $pdo->lastInsertId();
        unset($_SESSION['verified_email'], $_SESSION['verified_email_time']);
        error_log("save_registration.php: Registration inserted successfully. ID: " . $dbId);
    // Send confirmation email with Registration ID using PHPMailer
    require_once __DIR__ . '/backend/PHPMailer/src/Exception.php';
    require_once __DIR__ . '/backend/PHPMailer/src/PHPMailer.php';
    require_once __DIR__ . '/backend/PHPMailer/src/SMTP.php';

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);

    try {
        // Server settings
        $mail->isSMTP();
        $mail->Host       = 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = $env['SMTP_USER'] ?? '';
        $mail->Password   = $env['SMTP_PASS'] ?? '';
        $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587;

        // Recipients
        $mail->setFrom($env['SMTP_USER'] ?? 'icswhmh2027@rajagiri.edu', 'ICSWHMH Organizing Team');
        $displayName = (!empty($designation) ? "$designation " : "") . "$firstName $lastName";
        $mail->addAddress($email, $displayName);
        $mail->addReplyTo($env['SMTP_USER'] ?? 'icswhmh2027@rajagiri.edu', 'ICSWHMH Support');

        // Content
        $mail->isHTML(false);
        $mail->Subject = 'Your Registration ID for ICSWHMH';
        
        $message = "Dear $displayName,\n\n";
        $message .= "Thank you for starting your registration for ICSWHMH.\n\n";
        $message .= "Here are your registration details:\n";
        $message .= "- Registration ID: $registrationId\n";
        if (!empty($designation)) {
            $message .= "- Designation: $designation\n";
        }
        $message .= "- Participant Type: $participantType\n";
        $message .= "- Registration Type: $package\n";
        if (!empty($modeOfPresentation)) {
            $message .= "- Mode of Presentation: $modeOfPresentation\n";
        }
        if (!empty($typeOfPresentation)) {
            $message .= "- Type of Presentation: $typeOfPresentation\n";
        }
        if (!empty($foodPreference)) {
            $message .= "- Food Preference: $foodPreference\n";
        }
        $message .= "- Base Amount: $baseAmount\n\n";
        $message .= "Please keep this Registration ID safe. You can use it to track your registration or complete your payment if it was interrupted.\n\n";
        $message .= "Best Regards,\nICSWHMH Organizing Team";

        $mail->Body = $message;

        $mail->send();
        error_log("save_registration.php: Registration email sent via PHPMailer to " . $email);
    } catch (Exception $e) {
        error_log("save_registration.php: Failed to send registration email to $email. Mailer Error: {$mail->ErrorInfo}");
    }

    // 6. Return success response
    echo json_encode([
        'success' => true,
        'registration_id' => $registrationId,
        'db_id' => $dbId
    ]);

} catch (Exception $e) {
    error_log("save_registration.php: Error occurred - " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'An unexpected error occurred while saving your registration. Please try again.'
    ]);
}
