<?php
// auth/forgot_password_process.php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/otp_mailer.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../forgot_password.php');
    exit;
}

// Verify CSRF token
if (empty($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])) {
    $_SESSION['fp_error'] = 'Invalid security token. Please refresh and try again.';
    header('Location: ../forgot_password.php');
    exit;
}

$action = $_POST['action'] ?? '';

/**
 * Helper: Masks email like j**********@gmail.com
 */
function maskEmail(string $email): string {
    [$user, $domain] = explode('@', $email);
    $firstChar = mb_substr($user, 0, 1);
    $stars = str_repeat('*', max(6, mb_strlen($user) - 1));
    return $firstChar . $stars . '@' . $domain;
}

/* =========================================================
   STEP 1: SEND 6-DIGIT OTP TO REGISTERED EMAIL VIA APPS SCRIPT
   ========================================================= */
if ($action === 'send_otp') {
    $email = strtolower(trim($_POST['email'] ?? ''));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $_SESSION['fp_error'] = 'Please enter a valid email address.';
        header('Location: ../forgot_password.php');
        exit;
    }

    try {
        $stmt = $pdo->prepare('SELECT user_id, full_name, email FROM users WHERE email = :email LIMIT 1');
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            $_SESSION['fp_error'] = 'No account found with this registered email address.';
            header('Location: ../forgot_password.php');
            exit;
        }

        // Prevent resending before the active 60-second timer expires
        $existingExpiry = (int)($_SESSION['fp_otp_expires'] ?? 0);
        if (
            ($_SESSION['fp_step'] ?? '') === 'verify_otp'
            && ($_SESSION['fp_email'] ?? '') === $user['email']
            && time() < $existingExpiry
        ) {
            $secondsLeft = $existingExpiry - time();
            $_SESSION['fp_error'] = "Please wait {$secondsLeft}s before requesting a new OTP.";
            header('Location: ../forgot_password.php');
            exit;
        }

        unset($_SESSION['fp_error'], $_SESSION['fp_dev_otp']);

        // Generate fresh 6-digit OTP valid for 1 minute (60 seconds)
        $otp = (string) random_int(100000, 999999);

        $_SESSION['fp_step']         = 'verify_otp';
        $_SESSION['fp_user_id']      = $user['user_id'];
        $_SESSION['fp_email']        = $user['email'];
        $_SESSION['fp_masked_email'] = maskEmail($user['email']);
        $_SESSION['fp_otp_hash']     = password_hash($otp, PASSWORD_DEFAULT);
        $_SESSION['fp_otp_expires']  = time() + 60; // 1 minute
        $_SESSION['fp_verified']     = false;

        $isLocalhost = in_array(
            strtolower($_SERVER['SERVER_NAME'] ?? ''),
            ['localhost', '127.0.0.1'],
            true
        );

        $sendResult = sendOtpViaAppsScript(
            (string)$user['email'],
            (string)($user['full_name'] ?? ''),
            $otp,
            'Password Reset'
        );

        if (!empty($sendResult['ok'])) {
            unset($_SESSION['fp_dev_otp']);
        } else {
            $mailError = (string)($sendResult['error'] ?? 'Unable to send OTP email.');

            if ($isLocalhost) {
                $_SESSION['fp_dev_otp'] = $otp;
                $_SESSION['fp_error'] = $mailError . ' Using the local test OTP below.';
            } else {
                $_SESSION['fp_step'] = 'enter_email';
                unset(
                    $_SESSION['fp_user_id'],
                    $_SESSION['fp_email'],
                    $_SESSION['fp_masked_email'],
                    $_SESSION['fp_otp_hash'],
                    $_SESSION['fp_otp_expires'],
                    $_SESSION['fp_verified'],
                    $_SESSION['fp_dev_otp']
                );
                $_SESSION['fp_error'] = 'Unable to send OTP email right now. Please try again later.';
            }
        }

        header('Location: ../forgot_password.php');
        exit;

    } catch (PDOException $e) {
        error_log("Forgot Password Error: " . $e->getMessage());
        $_SESSION['fp_error'] = 'Server error while processing your request.';
        header('Location: ../forgot_password.php');
        exit;
    }
}

/* =========================================================
   STEP 2: VERIFY 6-DIGIT OTP
   ========================================================= */
if ($action === 'verify_otp') {
    $otp_digits = $_POST['otp'] ?? [];
    $entered_otp = is_array($otp_digits) ? implode('', array_map('trim', $otp_digits)) : trim((string) $otp_digits);

    if (empty($_SESSION['fp_otp_hash']) || empty($_SESSION['fp_user_id'])) {
        $_SESSION['fp_step']  = 'enter_email';
        $_SESSION['fp_error'] = 'Session expired. Please enter your email again.';
        header('Location: ../forgot_password.php');
        exit;
    }

    if (time() > ($_SESSION['fp_otp_expires'] ?? 0)) {
        $_SESSION['fp_error'] = 'OTP expired after 1 minute. Click "Resend OTP" to receive a new code.';
        header('Location: ../forgot_password.php');
        exit;
    }

    if (!preg_match('/^\d{6}$/', $entered_otp) || !password_verify($entered_otp, $_SESSION['fp_otp_hash'])) {
        $_SESSION['fp_error'] = 'Incorrect OTP. Please check the 6-digit code and try again.';
        header('Location: ../forgot_password.php');
        exit;
    }

    // OTP is valid -> unlock Step 3 (Change Password)
    $_SESSION['fp_verified'] = true;
    $_SESSION['fp_step']     = 'reset_password';
    unset($_SESSION['fp_dev_otp'], $_SESSION['fp_otp_expires']);

    header('Location: ../forgot_password.php');
    exit;
}

/* =========================================================
   STEP 3: CHANGE PASSWORD & CONFIRM NEW PASSWORD
   ========================================================= */
if ($action === 'reset_password') {
    if (empty($_SESSION['fp_verified']) || empty($_SESSION['fp_user_id'])) {
        $_SESSION['fp_step']  = 'enter_email';
        $_SESSION['fp_error'] = 'Unauthorized password reset attempt. Please verify OTP first.';
        header('Location: ../forgot_password.php');
        exit;
    }

    $new_password     = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if (strlen($new_password) < 8) {
        $_SESSION['fp_error'] = 'New password must be at least 8 characters long.';
        header('Location: ../forgot_password.php');
        exit;
    }

    if ($new_password !== $confirm_password) {
        $_SESSION['fp_error'] = 'Passwords do not match.';
        header('Location: ../forgot_password.php');
        exit;
    }

    try {
        $new_hash = password_hash($new_password, PASSWORD_DEFAULT);

        $updateStmt = $pdo->prepare('UPDATE users SET password_hash = :hash WHERE user_id = :id');
        $updateStmt->execute([
            ':hash' => $new_hash,
            ':id'   => $_SESSION['fp_user_id']
        ]);

        // Clear all forgot password session variables
        unset(
            $_SESSION['fp_step'],
            $_SESSION['fp_user_id'],
            $_SESSION['fp_email'],
            $_SESSION['fp_masked_email'],
            $_SESSION['fp_otp_hash'],
            $_SESSION['fp_otp_expires'],
            $_SESSION['fp_verified'],
            $_SESSION['fp_dev_otp']
        );

        $_SESSION['register_success'] = 'Password changed successfully! Please sign in with your new password.';
        header('Location: ../login.php');
        exit;

    } catch (PDOException $e) {
        error_log("Password Reset Update Error: " . $e->getMessage());
        $_SESSION['fp_error'] = 'Unable to update password right now. Please try again.';
        header('Location: ../forgot_password.php');
        exit;
    }
}

header('Location: ../forgot_password.php');
exit;
