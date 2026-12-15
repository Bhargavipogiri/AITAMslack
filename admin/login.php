<?php
require_once __DIR__ . '/includes/auth.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if (!empty($_SESSION['admin_id'])) {
    require_admin();
    header('Location: dashboard.php');
    exit;
}

if (empty($_SESSION['admin_login_csrf'])) {
    $_SESSION['admin_login_csrf'] = bin2hex(random_bytes(32));
}

$error = '';
$email = '';
$success = (string)($_SESSION['admin_registration_success'] ?? '');
unset($_SESSION['admin_registration_success']);

if (($_GET['error'] ?? '') === 'blocked') {
    $error = 'This administrator account is blocked or no longer active.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $emailInput = $_POST['email'] ?? null;
    $password = $_POST['password'] ?? null;
    $submittedToken = $_POST['csrf_token'] ?? null;

    if (
        !is_string($submittedToken)
        || !isset($_SESSION['admin_login_csrf'])
        || !hash_equals($_SESSION['admin_login_csrf'], $submittedToken)
    ) {
        http_response_code(403);
        $error = 'Invalid security token. Please refresh the page and try again.';
    } elseif (!is_string($emailInput) || !is_string($password)) {
        $error = 'Enter a valid email address and password.';
    } else {
        $email = strtolower(trim($emailInput));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
            $error = 'Enter a valid email address and password.';
        } else {
            $stmt = $pdo->prepare(
                'SELECT id, name, email, password, status, profile_image
                 FROM admin_users
                 WHERE email = :email COLLATE NOCASE
                 LIMIT 1'
            );
            $stmt->execute([':email' => $email]);
            $admin = $stmt->fetch(PDO::FETCH_ASSOC);

            if (
                !$admin
                || !password_verify($password, (string)$admin['password'])
                || $admin['status'] !== 'active'
            ) {
                $error = 'Invalid email or password, or this account is not active.';
            } elseif (!session_regenerate_id(true)) {
                throw new RuntimeException('Unable to secure the administrator session.');
            } else {
                unset(
                    $_SESSION['user_id'],
                    $_SESSION['full_name'],
                    $_SESSION['email'],
                    $_SESSION['department'],
                    $_SESSION['role'],
                    $_SESSION['profile_image'],
                    $_SESSION['csrf_token'],
                    $_SESSION['login_error'],
                    $_SESSION['login_email'],
                    $_SESSION['admin_id'],
                    $_SESSION['admin_name'],
                    $_SESSION['admin_email'],
                    $_SESSION['admin_status'],
                    $_SESSION['admin_profile_image'],
                    $_SESSION['admin_csrf_token'],
                    $_SESSION['admin_login_csrf']
                );

                $_SESSION['admin_id'] = (int)$admin['id'];
                $_SESSION['admin_name'] = (string)$admin['name'];
                $_SESSION['admin_email'] = (string)$admin['email'];
                $_SESSION['admin_status'] = (string)$admin['status'];
                $_SESSION['admin_profile_image'] = (string)($admin['profile_image'] ?? '');

                header('Location: dashboard.php');
                exit;
            }
        }
    }
}

$csrfToken = htmlspecialchars(
    (string)$_SESSION['admin_login_csrf'],
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Administrator Login — AITAM Slack</title>
    <link rel="stylesheet" href="../assets/css/root.css">
    <link rel="stylesheet" href="../assets/css/admin.css">
    <style>
        body {
            min-height: 100vh;
            height: auto;
            overflow: auto;
            display: grid;
            place-items: center;
            padding: 24px;
            background: var(--bg-app);
        }
        .admin-login-card {
            width: min(100%, 440px);
            padding: 36px;
            background: var(--bg-surface);
            border: 1px solid var(--border-default);
            border-radius: var(--radius-lg, 16px);
            box-shadow: 0 18px 48px rgba(15, 40, 84, .12);
        }
        .admin-login-card h1 {
            margin-bottom: 8px;
            color: var(--color-navy-950);
            font-size: 1.65rem;
        }
        .admin-login-card p {
            margin-bottom: 24px;
            color: var(--text-secondary);
        }
        .admin-login-card label {
            display: block;
            margin: 16px 0 7px;
            font-weight: 600;
        }
        .admin-login-card input {
            width: 100%;
            min-height: 46px;
            padding: 10px 12px;
            border: 1px solid var(--border-strong);
            border-radius: 8px;
            font: inherit;
        }
        .admin-login-card input:focus {
            outline: 3px solid var(--focus-ring);
            border-color: var(--color-blue-500);
        }
        .admin-login-card button {
            width: 100%;
            min-height: 48px;
            margin-top: 24px;
            border: 0;
            border-radius: 8px;
            color: #fff;
            background: var(--color-blue-800);
            font: inherit;
            font-weight: 700;
            cursor: pointer;
        }
        .admin-login-error {
            margin: 0 0 16px !important;
            padding: 12px;
            border-radius: 8px;
            color: #8f202a !important;
            background: #fff0f1;
        }
        @media (max-width: 480px) {
            .admin-login-card { padding: 26px 20px; }
        }
    </style>
</head>
<body>
    <main class="admin-login-card">
        <h1>Administrator Login</h1>
        <p>Sign in with your administrator account.</p>

        <?php if ($error !== ''): ?>
            <p class="admin-login-error" role="alert">
                <?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
            </p>
        <?php endif; ?>

        <?php if ($success !== ''): ?>
            <p role="status">
                <?= htmlspecialchars($success, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
            </p>
        <?php elseif (($_GET['setup'] ?? '') === 'complete'): ?>
            <p role="status">Administrator account created. You may now sign in.</p>
        <?php endif; ?>

        <form method="post" action="login.php" autocomplete="on">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">

            <label for="email">Email</label>
            <input
                type="email"
                id="email"
                name="email"
                value="<?= htmlspecialchars($email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                autocomplete="username"
                maxlength="254"
                required
            >

            <label for="password">Password</label>
            <input
                type="password"
                id="password"
                name="password"
                autocomplete="current-password"
                required
            >

            <button type="submit">Login</button>
        </form>
    </main>
</body>
</html>
