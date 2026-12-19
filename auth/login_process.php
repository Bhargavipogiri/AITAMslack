<?php
require_once __DIR__ . '/../includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../login.php');
    exit;
}

$returnTo = ($_POST['return_to'] ?? '') === 'ask-question.php'
    ? 'ask-question.php'
    : 'index.php';
$loginUrl = '../login.php';
if ($returnTo === 'ask-question.php') {
    $loginUrl .= '?return_to=ask-question.php';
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
    header('Location: ' . $loginUrl);
    exit;
}

// Get login details
$emailInput = $_POST['email'] ?? null;
$password = $_POST['password'] ?? null;

if (!is_string($emailInput) || !is_string($password)) {
    $_SESSION['login_error'] = 'Please enter both a valid email address and password.';
    header('Location: ' . $loginUrl);
    exit;
}

$email = strtolower(trim($emailInput));
$_SESSION['login_email'] = $email;

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
    $_SESSION['login_error'] = 'Please enter both a valid email address and password.';
    header('Location: ' . $loginUrl);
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

    // Normal user authentication is intentionally independent of admin_users.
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
        header('Location: ' . $loginUrl);
        exit;
    }

    if (($user['status'] ?? null) !== 'active') {
        $_SESSION['login_error'] = 'Your account has been suspended. Contact the administrator.';
        header('Location: ' . $loginUrl);
        exit;
    }

    session_regenerate_id(true);

    unset(
        $_SESSION['admin_id'],
        $_SESSION['admin_name'],
        $_SESSION['admin_email'],
        $_SESSION['admin_status'],
        $_SESSION['admin_profile_image'],
        $_SESSION['admin_csrf_token'],
        $_SESSION['admin_login_csrf'],
        $_SESSION['login_email']
    );

    $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

    $_SESSION['user_id'] = $userId;
    $_SESSION['full_name'] = (string)($user['full_name'] ?? '');
    $_SESSION['email'] = (string)($user['email'] ?? $email);
    $_SESSION['department'] = (string)($user['department'] ?? '');
    $_SESSION['role'] = (string)($user['role'] ?? 'student');
    $_SESSION['profile_image'] = (string)($user['profile_image'] ?? '');

    header('Location: ../' . $returnTo);
    exit;

} catch (Throwable $e) {
    error_log('Login Error: ' . $e->getMessage());
    $_SESSION['login_error'] = 'Unable to sign in right now. Please try again later.';
    header('Location: ' . $loginUrl);
    exit;
}
