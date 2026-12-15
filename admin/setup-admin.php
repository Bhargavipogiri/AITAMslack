<?php
$remoteAddress = (string)($_SERVER['REMOTE_ADDR'] ?? '');
if (!in_array($remoteAddress, ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/includes/auth.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$adminCount = (int)$pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn();
if ($adminCount > 0) {
    http_response_code(404);
    exit;
}

if (empty($_SESSION['admin_setup_csrf'])) {
    $_SESSION['admin_setup_csrf'] = bin2hex(random_bytes(32));
}

$error = '';
$name = '';
$email = '';
$setupCompleted = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? null;
    $nameInput = $_POST['name'] ?? null;
    $emailInput = $_POST['email'] ?? null;
    $password = $_POST['password'] ?? null;
    $confirmPassword = $_POST['confirm_password'] ?? null;

    if (
        !is_string($submittedToken)
        || !isset($_SESSION['admin_setup_csrf'])
        || !hash_equals($_SESSION['admin_setup_csrf'], $submittedToken)
    ) {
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

        if ($name === '' || strlen($name) > 100) {
            $error = 'Enter a name between 1 and 100 characters.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            $error = 'Enter a valid email address.';
        } elseif (strlen($password) < 12 || strlen($password) > 72) {
            $error = 'Use a password between 12 and 72 characters.';
        } elseif (!hash_equals($password, $confirmPassword)) {
            $error = 'The passwords do not match.';
        } else {
            $duplicateStmt = $pdo->prepare(
                'SELECT 1
                 FROM admin_users
                 WHERE email = :email COLLATE NOCASE
                 LIMIT 1'
            );
            $duplicateStmt->execute([':email' => $email]);

            if ($duplicateStmt->fetchColumn()) {
                $error = 'An administrator already exists with that email address.';
            } else {
                $insertStmt = $pdo->prepare(
                    'INSERT INTO admin_users (name, email, password, status, created_at)
                     SELECT :name, :email, :password, \'active\', CURRENT_TIMESTAMP
                     WHERE NOT EXISTS (SELECT 1 FROM admin_users)
                       AND NOT EXISTS (
                           SELECT 1 FROM admin_users
                           WHERE email = :duplicate_email COLLATE NOCASE
                       )'
                );
                $insertStmt->execute([
                    ':name' => $name,
                    ':email' => $email,
                    ':password' => password_hash($password, PASSWORD_DEFAULT),
                    ':duplicate_email' => $email,
                ]);

                if ($insertStmt->rowCount() !== 1) {
                    $error = 'Initial administrator setup has already been completed.';
                } elseif (!unlink(__FILE__)) {
                    error_log('Unable to remove temporary admin setup page: ' . __FILE__);
                    http_response_code(500);
                    $setupCompleted = true;
                    $error = 'The account was created, but the temporary setup file could not be deleted. Remove admin/setup-admin.php from the server now.';
                } else {
                    header('Location: login.php?setup=complete');
                    exit;
                }
            }
        }
    }
}

$csrfToken = htmlspecialchars(
    (string)$_SESSION['admin_setup_csrf'],
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Initial Administrator Setup — AITAM Slack</title>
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
        .admin-setup-card {
            width: min(100%, 480px);
            padding: 36px;
            background: var(--bg-surface);
            border: 1px solid var(--border-default);
            border-radius: var(--radius-lg, 16px);
            box-shadow: 0 18px 48px rgba(15, 40, 84, .12);
        }
        .admin-setup-card h1 {
            margin-bottom: 8px;
            color: var(--color-navy-950);
            font-size: 1.65rem;
        }
        .admin-setup-card > p {
            margin-bottom: 20px;
            color: var(--text-secondary);
        }
        .admin-setup-card label {
            display: block;
            margin: 16px 0 7px;
            font-weight: 600;
        }
        .admin-setup-card input {
            width: 100%;
            min-height: 46px;
            padding: 10px 12px;
            border: 1px solid var(--border-strong);
            border-radius: 8px;
            font: inherit;
        }
        .admin-setup-card button {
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
        .admin-setup-error {
            margin: 0 0 16px !important;
            padding: 12px;
            border-radius: 8px;
            color: #8f202a !important;
            background: #fff0f1;
        }
        @media (max-width: 480px) {
            .admin-setup-card { padding: 26px 20px; }
        }
    </style>
</head>
<body>
    <main class="admin-setup-card">
        <h1>Initial Administrator Setup</h1>
        <p>This local-only page is available only before the first administrator is created.</p>

        <?php if ($error !== ''): ?>
            <p class="admin-setup-error" role="alert">
                <?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
            </p>
        <?php endif; ?>

        <?php if (!$setupCompleted): ?>
            <form method="post" action="setup-admin.php" autocomplete="on">
                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">

                <label for="name">Name</label>
                <input
                    type="text"
                    id="name"
                    name="name"
                    value="<?= htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                    maxlength="100"
                    autocomplete="name"
                    required
                >

                <label for="email">Email</label>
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

                <button type="submit">Create Administrator</button>
            </form>
        <?php endif; ?>
    </main>
</body>
</html>
