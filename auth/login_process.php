<?php
require_once __DIR__ . '/../includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../login.php');
    exit;
}

// CSRF token validation
$submittedToken = $_POST['csrf_token'] ?? null;
$sessionToken = $_SESSION['csrf_token'] ?? null;

if (
    !is_string($submittedToken) ||
    !is_string($sessionToken) ||
    $sessionToken === '' ||
    !hash_equals($sessionToken, $submittedToken)
) {
    $_SESSION['login_error'] = 'Invalid security token. Please refresh and try again.';
    header('Location: ../login.php');
    exit;
}

// Get login details
$emailInput = $_POST['email'] ?? null;
$password = $_POST['password'] ?? null;

if (!is_string($emailInput) || !is_string($password)) {
    $_SESSION['login_error'] = 'Please enter both a valid email address and password.';
    header('Location: ../login.php');
    exit;
}

$email = strtolower(trim($emailInput));
$_SESSION['login_email'] = $email;

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
    $_SESSION['login_error'] = 'Please enter both a valid email address and password.';
    header('Location: ../login.php');
    exit;
}

try {
    $db = function_exists('db') ? db() : null;
    if (!$db instanceof PDO) {
        require_once __DIR__ . '/../config/db.php';
        $db = $pdo ?? null;
    }

    if (!$db instanceof PDO) {
        throw new RuntimeException('Database connection not initialized.');
    }

    // 1. Administrator login (safe if admin_users table doesn't exist)
    $admin = false;
    try {
        $adminStmt = $db->prepare(
            'SELECT *
             FROM admin_users
             WHERE email = :email
             LIMIT 1'
        );
        $adminStmt->execute([':email' => $email]);
        $admin = $adminStmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $adminEx) {
        if ($adminEx->getCode() !== '42S02') {
            throw $adminEx;
        }
    }

    if ($admin) {
        $adminHash = (string)($admin['password'] ?? $admin['password_hash'] ?? '');
        if ($adminHash === '' || !password_verify($password, $adminHash)) {
            $_SESSION['login_error'] = 'Invalid email or password.';
            header('Location: ../login.php');
            exit;
        }

        if (($admin['status'] ?? 'active') !== 'active') {
            $_SESSION['login_error'] = 'Your administrator account is blocked.';
            header('Location: ../login.php');
            exit;
        }

        session_regenerate_id(true);

        unset(
            $_SESSION['user_id'],
            $_SESSION['full_name'],
            $_SESSION['email'],
            $_SESSION['department'],
            $_SESSION['role'],
            $_SESSION['profile_image'],
            $_SESSION['login_email']
        );

        $_SESSION['admin_id'] = (int)($admin['id'] ?? $admin['admin_id'] ?? 0);
        $_SESSION['admin_name'] = (string)($admin['name'] ?? $admin['full_name'] ?? 'Admin');
        $_SESSION['admin_email'] = (string)($admin['email'] ?? $email);
        $_SESSION['admin_status'] = (string)($admin['status'] ?? 'active');
        $_SESSION['admin_profile_image'] = (string)($admin['profile_image'] ?? '');

        header('Location: ../admin/dashboard.php');
        exit;
    }

    // 2. Normal user login (SELECT * avoids missing-column SQL errors)
    $stmt = $db->prepare(
        'SELECT *
         FROM users
         WHERE email = :email
         LIMIT 1'
    );

    $stmt->execute([':email' => $email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    $userHash = is_array($user)
        ? (string)($user['password_hash'] ?? $user['password'] ?? '')
        : '';

    if (!$user || $userHash === '' || !password_verify($password, $userHash)) {
        $_SESSION['login_error'] = 'Invalid email or password.';
        header('Location: ../login.php');
        exit;
    }

    if (($user['status'] ?? 'active') !== 'active') {
        $_SESSION['login_error'] = 'Your account has been suspended. Contact the administrator.';
        header('Location: ../login.php');
        exit;
    }

    session_regenerate_id(true);

    unset(
        $_SESSION['admin_id'],
        $_SESSION['admin_name'],
        $_SESSION['admin_email'],
        $_SESSION['admin_status'],
        $_SESSION['admin_profile_image'],
        $_SESSION['login_email']
    );

    $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

    if (($user['role'] ?? '') === 'admin') {
        $_SESSION['admin_id'] = $userId;
        $_SESSION['admin_name'] = (string)($user['full_name'] ?? 'Admin');
        $_SESSION['admin_email'] = (string)($user['email'] ?? $email);
        $_SESSION['admin_status'] = (string)($user['status'] ?? 'active');
        $_SESSION['admin_profile_image'] = (string)($user['profile_image'] ?? '');

        header('Location: ../admin/dashboard.php');
        exit;
    }

    $_SESSION['user_id'] = $userId;
    $_SESSION['full_name'] = (string)($user['full_name'] ?? '');
    $_SESSION['email'] = (string)($user['email'] ?? $email);
    $_SESSION['department'] = (string)($user['department'] ?? '');
    $_SESSION['role'] = (string)($user['role'] ?? 'student');
    $_SESSION['profile_image'] = (string)($user['profile_image'] ?? '');

    header('Location: ../index.php');
    exit;

} catch (Throwable $e) {
    error_log('Login Error: ' . $e->getMessage());
    $_SESSION['login_error'] = 'Unable to sign in right now. Please try again later.';
    header('Location: ../login.php');
    exit;
}
