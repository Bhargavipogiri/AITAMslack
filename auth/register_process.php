<?php
// auth/register_process.php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/otp_mailer.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../register.php');
    exit;
}

if (
    empty($_POST['csrf_token'])
    || !is_string($_POST['csrf_token'])
    || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])
) {
    $_SESSION['register_error'] = 'Invalid security token. Please refresh the page and try again.';
    header('Location: ../register.php');
    exit;
}

$action = $_POST['action'] ?? 'send_reg_otp';
$allowed_departments = ['CSE', 'CSM', 'CSD', 'IT', 'ECE', 'EEE', 'MECH', 'CIVIL', 'OTHER'];
$allowed_roles = ['fresher', 'student', 'faculty', 'alumni'];

if ($action === 'send_reg_otp') {
    if (!empty($_SESSION['reg_otp_locked'])) {
        $_SESSION['register_error'] = 'The maximum of 5 OTP attempts was exceeded. Registration cannot proceed.';
        header('Location: ../register.php');
        exit;
    }

    $isResend = ($_POST['resend'] ?? '') === '1';
    $pending = $_SESSION['reg_pending'] ?? [];

    if ($isResend) {
        if (
            !is_array($pending)
            || empty($pending['password_hash'])
            || empty($_SESSION['reg_pending_password_validated'])
        ) {
            $_SESSION['register_error'] = 'Your registration details have expired. Please submit them again.';
            unset($_SESSION['reg_step']);
            header('Location: ../register.php');
            exit;
        }
    }

    $full_name = trim((string)($_POST['full_name'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $department = trim((string)($_POST['department'] ?? ''));
    $role = trim((string)($_POST['role'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $confirm_password = (string)($_POST['confirm_password'] ?? '');

    if (strlen($full_name) < 3 || strlen($full_name) > 100) {
        $_SESSION['register_error'] = 'Full name must be between 3 and 100 characters.';
        header('Location: ../register.php');
        exit;
    }

    if (!preg_match('/^\S+@\S+\.\S+$/', $email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $_SESSION['register_error'] = 'Please enter a valid email address.';
        header('Location: ../register.php');
        exit;
    }

    if (!in_array($department, $allowed_departments, true)) {
        $_SESSION['register_error'] = 'Please select a valid department.';
        header('Location: ../register.php');
        exit;
    }

    if (!in_array($role, $allowed_roles, true)) {
        $_SESSION['register_error'] = 'Please select a valid role.';
        header('Location: ../register.php');
        exit;
    }

    if (
        strlen($password) < 8
        || !preg_match('/[A-Z]/', $password)
        || !preg_match('/[0-9]/', $password)
    ) {
        $_SESSION['register_error'] = 'Password must be at least 8 characters and include an uppercase letter and a number.';
        header('Location: ../register.php');
        exit;
    }

    if ($password !== $confirm_password) {
        $_SESSION['register_error'] = 'Passwords do not match.';
        header('Location: ../register.php');
        exit;
    }

    if ($isResend) {
        if (
            $full_name !== (string)$pending['full_name']
            || $email !== (string)$pending['email']
            || $department !== (string)$pending['department']
            || $role !== (string)$pending['role']
            || !password_verify($password, (string)$pending['password_hash'])
        ) {
            $_SESSION['register_error'] = 'Re-enter the original registration details and password to resend the OTP.';
            header('Location: ../register.php');
            exit;
        }
        $password_hash = (string)$pending['password_hash'];
    } else {
        $password_hash = password_hash($password, PASSWORD_DEFAULT);
    }

    if (
        strlen($full_name) < 3
        || strlen($full_name) > 100
        || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || !in_array($department, $allowed_departments, true)
        || !in_array($role, $allowed_roles, true)
        || $password_hash === ''
    ) {
        $_SESSION['register_error'] = 'Please check your registration details and try again.';
        unset($_SESSION['reg_step']);
        header('Location: ../register.php');
        exit;
    }

    try {
        $checkStmt = $pdo->prepare('SELECT user_id FROM users WHERE email = :email LIMIT 1');
        $checkStmt->execute([':email' => $email]);
        if ($checkStmt->fetch(PDO::FETCH_ASSOC)) {
            $_SESSION['register_error'] = 'An account with this email already exists. Please sign in.';
            unset($_SESSION['reg_step']);
            header('Location: ../register.php');
            exit;
        }

        $emailSendCounts = $_SESSION['reg_email_send_counts'] ?? [];
        if (!is_array($emailSendCounts)) {
            $emailSendCounts = [];
        }
        $emailSendCount = (int)($emailSendCounts[$email] ?? 0);
        $flowSendCount = (int)($_SESSION['reg_send_count'] ?? 0);

        if ($flowSendCount >= 3 || $emailSendCount >= 3) {
            $_SESSION['register_error'] = 'You have reached the maximum of 3 OTP emails for this registration email.';
            header('Location: ../register.php');
            exit;
        }

        if (
            ($_SESSION['reg_step'] ?? '') === 'verify_otp'
            && time() < (int)($_SESSION['reg_otp_expires'] ?? 0)
        ) {
            $secondsLeft = (int)$_SESSION['reg_otp_expires'] - time();
            $_SESSION['register_error'] = "Please wait {$secondsLeft} seconds before requesting another OTP.";
            header('Location: ../register.php');
            exit;
        }

        $_SESSION['reg_pending'] = [
            'full_name' => $full_name,
            'email' => $email,
            'department' => $department,
            'role' => $role,
            'password_hash' => $password_hash,
        ];
        $_SESSION['reg_pending_password_validated'] = true;

        $otp = (string)random_int(100000, 999999);
        $sendResult = sendOtpViaAppsScript($email, $full_name, $otp, 'Account Registration');
        if (empty($sendResult['ok'])) {
            error_log('Registration OTP Delivery Error: ' . (string)($sendResult['error'] ?? 'Unknown mail delivery error.'));
            $_SESSION['register_error'] = 'Unable to send OTP email right now. Please try again.';
            unset($_SESSION['reg_step'], $_SESSION['reg_otp_hash'], $_SESSION['reg_otp_expires']);
            header('Location: ../register.php');
            exit;
        }

        $emailSendCounts[$email] = $emailSendCount + 1;
        $_SESSION['reg_email_send_counts'] = $emailSendCounts;
        $_SESSION['reg_send_count'] = $flowSendCount + 1;
        $_SESSION['reg_step'] = 'verify_otp';
        $_SESSION['reg_otp_hash'] = password_hash($otp, PASSWORD_DEFAULT);
        $_SESSION['reg_otp_expires'] = time() + 60;
        $_SESSION['reg_otp_attempts'] = 0;
        $_SESSION['reg_otp_locked'] = false;
        unset($_SESSION['register_error']);

        header('Location: ../register.php');
        exit;
    } catch (PDOException $e) {
        error_log('Registration OTP Error: ' . $e->getMessage());
        $_SESSION['register_error'] = 'Something went wrong while processing your registration. Please try again.';
        header('Location: ../register.php');
        exit;
    }
}

if ($action === 'verify_reg_otp') {
    if (!empty($_SESSION['reg_otp_locked'])) {
        $_SESSION['register_error'] = 'The maximum of 5 OTP attempts was exceeded. Registration cannot proceed.';
        header('Location: ../register.php');
        exit;
    }

    if (!is_array($_SESSION['reg_pending'] ?? null) || empty($_SESSION['reg_otp_hash'])) {
        $_SESSION['register_error'] = 'Your registration verification session has expired. Please submit your details again.';
        unset($_SESSION['reg_step']);
        header('Location: ../register.php');
        exit;
    }

    $otpDigits = $_POST['otp'] ?? [];
    $enteredOtp = is_array($otpDigits)
        ? implode('', array_map('strval', $otpDigits))
        : trim((string)$otpDigits);
    $otpValid = preg_match('/^\d{6}$/', $enteredOtp) === 1
        && time() < (int)($_SESSION['reg_otp_expires'] ?? 0)
        && password_verify($enteredOtp, (string)$_SESSION['reg_otp_hash']);

    if (!$otpValid) {
        $_SESSION['reg_otp_attempts'] = (int)($_SESSION['reg_otp_attempts'] ?? 0) + 1;
        if ($_SESSION['reg_otp_attempts'] >= 5) {
            $_SESSION['reg_otp_locked'] = true;
            unset($_SESSION['reg_otp_hash']);
            $_SESSION['register_error'] = 'The maximum of 5 OTP attempts was exceeded. Registration cannot proceed.';
        } elseif (time() >= (int)($_SESSION['reg_otp_expires'] ?? 0)) {
            $_SESSION['register_error'] = 'OTP expired. Request a new OTP when the resend timer allows.';
        } else {
            $_SESSION['register_error'] = 'Incorrect OTP. Please check the 6-digit code and try again.';
        }
        header('Location: ../register.php');
        exit;
    }

    $pending = $_SESSION['reg_pending'];
    try {
        $checkStmt = $pdo->prepare('SELECT user_id FROM users WHERE email = :email LIMIT 1');
        $checkStmt->execute([':email' => $pending['email']]);
        if ($checkStmt->fetch(PDO::FETCH_ASSOC)) {
            $_SESSION['register_error'] = 'An account with this email already exists. Please sign in.';
            unset($_SESSION['reg_step']);
            header('Location: ../register.php');
            exit;
        }

        $insertStmt = $pdo->prepare('
            INSERT INTO users (full_name, email, department, role, password_hash, profile_image)
            VALUES (:full_name, :email, :department, :role, :password_hash, NULL)
        ');
        $insertStmt->execute([
            ':full_name' => $pending['full_name'],
            ':email' => $pending['email'],
            ':department' => $pending['department'],
            ':role' => $pending['role'],
            ':password_hash' => $pending['password_hash'],
        ]);

        $_SESSION['profile_image'] = null;
        foreach (array_keys($_SESSION) as $sessionKey) {
            if (strpos($sessionKey, 'reg_') === 0) {
                unset($_SESSION[$sessionKey]);
            }
        }
        $_SESSION['register_success'] = 'Account created successfully! Please sign in.';
        header('Location: ../login.php');
        exit;
    } catch (PDOException $e) {
        error_log('Registration Error: ' . $e->getMessage());
        $_SESSION['register_error'] = 'Something went wrong while creating your account. Please try again.';
        header('Location: ../register.php');
        exit;
    }
}

$_SESSION['register_error'] = 'Invalid registration request. Please try again.';
header('Location: ../register.php');
exit;
