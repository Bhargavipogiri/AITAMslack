<?php
require_once __DIR__ . '/includes/auth.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$error = '';
$name = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nameInput = $_POST['name'] ?? null;
    $emailInput = $_POST['email'] ?? null;
    $password = $_POST['password'] ?? null;
    $confirmPassword = $_POST['confirm_password'] ?? null;
    $submittedToken = $_POST['csrf_token'] ?? null;

    if (!admin_csrf_verify(is_string($submittedToken) ? $submittedToken : null)) {
        http_response_code(403);
        $error = 'Invalid security token. Please refresh the page and try again.';
    } elseif (
        !is_string($nameInput)
        || !is_string($emailInput)
        || !is_string($password)
        || !is_string($confirmPassword)
    ) {
        $error = 'Complete every field with valid values.';
    } else {
        $name = trim($nameInput);
        $email = strtolower(trim($emailInput));
        $nameLength = function_exists('mb_strlen')
            ? mb_strlen($name, 'UTF-8')
            : strlen($name);

        if ($name === '' || $nameLength > 100) {
            $error = 'Enter a name between 1 and 100 characters.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            $error = 'Enter a valid email address.';
        } elseif (strlen($password) < 12 || strlen($password) > 72) {
            $error = 'Use a password between 12 and 72 characters.';
        } elseif (!hash_equals($password, $confirmPassword)) {
            $error = 'The passwords do not match.';
        } else {
            $duplicateStatement = $pdo->prepare(
                'SELECT 1
                 FROM admin_users
                 WHERE email = :email COLLATE NOCASE
                 LIMIT 1'
            );
            $duplicateStatement->execute([':email' => $email]);

            if ($duplicateStatement->fetchColumn()) {
                $error = 'An administrator already exists with that email address.';
            } else {
                try {
                    $insertStatement = $pdo->prepare(
                        'INSERT INTO admin_users (name, email, password, status)
                         VALUES (:name, :email, :password, \'active\')'
                    );
                    $insertStatement->execute([
                        ':name' => $name,
                        ':email' => $email,
                        ':password' => password_hash($password, PASSWORD_DEFAULT),
                    ]);

                    if (!session_regenerate_id(true)) {
                        throw new RuntimeException('Unable to secure the administrator session.');
                    }

                    unset(
                        $_SESSION['admin_id'],
                        $_SESSION['admin_name'],
                        $_SESSION['admin_email'],
                        $_SESSION['admin_status'],
                        $_SESSION['admin_profile_image'],
                        $_SESSION['admin_csrf_token'],
                        $_SESSION['admin_login_csrf']
                    );
                    $_SESSION['admin_registration_success'] =
                        'Administrator account created. You may now sign in.';

                    header('Location: login.php');
                    exit;
                } catch (PDOException $exception) {
                    if (
                        $exception->getCode() === '23000'
                        || (int)($exception->errorInfo[1] ?? 0) === 19
                    ) {
                        $error = 'An administrator already exists with that email address.';
                    } else {
                        error_log('Administrator registration failed: ' . $exception->getMessage());
                        $error = 'Unable to create the administrator account right now.';
                    }
                }
            }
        }
    }
}

$csrfToken = htmlspecialchars(
    admin_csrf_token(),
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register Administrator — AITAM Slack</title>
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
        .admin-register-card {
            width: min(100%, 440px);
            padding: 36px;
            background: var(--bg-surface);
            border: 1px solid var(--border-default);
            border-radius: var(--radius-lg, 16px);
            box-shadow: 0 18px 48px rgba(15, 40, 84, .12);
        }
        .admin-register-card h1 {
            margin-bottom: 8px;
            color: var(--color-navy-950);
            font-size: 1.65rem;
        }
        .admin-register-card > p {
            margin-bottom: 24px;
            color: var(--text-secondary);
        }
        .admin-register-card label {
            display: block;
            margin: 16px 0 7px;
            font-weight: 600;
        }
        .admin-register-card input {
            width: 100%;
            min-height: 46px;
            padding: 10px 12px;
            border: 1px solid var(--border-strong);
            border-radius: 8px;
            font: inherit;
        }
        .admin-register-card input:focus {
            outline: 3px solid var(--focus-ring);
            border-color: var(--color-blue-500);
        }
        .admin-register-card button {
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
        .admin-register-error {
            margin: 0 0 16px !important;
            padding: 12px;
            border-radius: 8px;
            color: #8f202a !important;
            background: #fff0f1;
        }
        @media (max-width: 480px) {
            .admin-register-card { padding: 26px 20px; }
        }
    </style>
</head>
<body>
    <main class="admin-register-card">
        <h1>Register Administrator</h1>
        <p>Create an administrator account, then sign in with your new credentials.</p>

        <?php if ($error !== ''): ?>
            <p class="admin-register-error" role="alert">
                <?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
            </p>
        <?php endif; ?>

        <form method="post" action="register.php" autocomplete="on">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">

            <label for="name">Admin Name</label>
            <input
                type="text"
                id="name"
                name="name"
                value="<?= htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                maxlength="100"
                autocomplete="name"
                required
            >

            <label for="email">Email Address</label>
            <input
                type="email"
                id="email"
                name="email"
                value="<?= htmlspecialchars($email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                maxlength="254"
                autocomplete="email"
                required
            >

            <label for="password">Password</label>
            <input
                type="password"
                id="password"
                name="password"
                minlength="12"
                maxlength="72"
                autocomplete="new-password"
                required
            >

            <label for="confirm_password">Confirm Password</label>
            <input
                type="password"
                id="confirm_password"
                name="confirm_password"
                minlength="12"
                maxlength="72"
                autocomplete="new-password"
                required
            >

            <button type="submit">Register</button>
        </form>
    </main>
</body>
</html>
