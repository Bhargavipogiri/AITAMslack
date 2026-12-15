
<?php

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/db.php';

function admin_csrf_token(): string
{
    if (empty($_SESSION['admin_csrf_token'])) {
        $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['admin_csrf_token'];
}

function admin_csrf_verify(?string $token): bool
{
    return $token !== null
        && isset($_SESSION['admin_csrf_token'])
        && hash_equals($_SESSION['admin_csrf_token'], $token);
}

function require_admin(): void
{
    $adminId = filter_var(
        $_SESSION['admin_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($adminId === false) {
        unset(
            $_SESSION['admin_id'],
            $_SESSION['admin_name'],
            $_SESSION['admin_email'],
            $_SESSION['admin_status'],
            $_SESSION['admin_profile_image'],
            $_SESSION['admin_csrf_token']
        );
        header('Location: /AITAMslack/admin/login.php');
        exit;
    }

    global $pdo;
    $stmt = $pdo->prepare(
        'SELECT name, email, status, profile_image
         FROM admin_users
         WHERE id = :admin_id
         LIMIT 1'
    );
    $stmt->execute([':admin_id' => $adminId]);
    $admin = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$admin || $admin['status'] !== 'active') {
        unset(
            $_SESSION['admin_id'],
            $_SESSION['admin_name'],
            $_SESSION['admin_email'],
            $_SESSION['admin_status'],
            $_SESSION['admin_profile_image'],
            $_SESSION['admin_csrf_token']
        );

        header('Location: /AITAMslack/admin/login.php?error=blocked');
        exit;
    }

    $_SESSION['admin_name'] = (string)$admin['name'];
    $_SESSION['admin_email'] = (string)$admin['email'];
    $_SESSION['admin_status'] = (string)$admin['status'];
    $_SESSION['admin_profile_image'] = (string)($admin['profile_image'] ?? '');
}
