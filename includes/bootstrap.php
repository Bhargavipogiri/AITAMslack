<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/ai.php';
function db(): PDO
{
    global $pdo;

    return $pdo;
}

function redirect(string $location): void
{
    $baseUrl = '/AITAMslack/';

    header('Location: ' . $baseUrl . ltrim($location, '/'));
    exit;
}

function require_login(string $returnTo = ''): array
{
    $userId = $GLOBALS['active_user_id'] ?? null;
    if (!is_int($userId) || $userId < 1) {
        $loginUrl = 'login.php';
        if ($returnTo === 'ask-question.php') {
            $loginUrl .= '?return_to=ask-question.php';
        }
        redirect($loginUrl);
    }

    return ['user_id' => $userId];
}

function bootstrap_request_expects_json(): bool
{
    if (defined('BOOTSTRAP_API_REQUEST') && BOOTSTRAP_API_REQUEST === true) {
        return true;
    }

    $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    $requestedWith = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));

    return str_contains($accept, 'application/json')
        || str_contains($contentType, 'application/json')
        || $requestedWith === 'xmlhttprequest';
}

function bootstrap_end_blocked_user_session(): void
{
    $_SESSION = [];
    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Unable to invalidate the blocked user session.');
    }

    $message = 'Your account has been suspended. Contact the administrator.';
    $_SESSION['login_error'] = $message;

    if (bootstrap_request_expects_json()) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(
            ['authenticated' => false, 'blocked' => true, 'message' => $message],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        exit;
    }

    redirect('login.php');
}

function bootstrap_validate_user_session(): void
{
    unset($GLOBALS['active_user_id']);

    $sessionUserId = $_SESSION['user_id'] ?? null;
    if ($sessionUserId === null) {
        return;
    }

    $userId = filter_var(
        $sessionUserId,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    if ($userId === false) {
        unset(
            $_SESSION['user_id'],
            $_SESSION['full_name'],
            $_SESSION['email'],
            $_SESSION['department'],
            $_SESSION['role'],
            $_SESSION['profile_image']
        );
        return;
    }

    global $pdo;
    $statusStmt = $pdo->prepare(
        'SELECT status FROM users WHERE user_id = :user_id LIMIT 1'
    );
    $statusStmt->execute([':user_id' => $userId]);

    if ($statusStmt->fetchColumn() !== 'active') {
        bootstrap_end_blocked_user_session();
    }

    $GLOBALS['active_user_id'] = $userId;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' .
        htmlspecialchars(csrf_token(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') .
        '">';
}

function verify_csrf(): void
{
    $submittedToken = $_POST['csrf_token'] ?? null;
    $sessionToken = $_SESSION['csrf_token'] ?? null;

    if (
        !is_string($submittedToken) ||
        !is_string($sessionToken) ||
        $sessionToken === '' ||
        !hash_equals($sessionToken, $submittedToken)
    ) {
        http_response_code(403);
        exit('Invalid security token. Please refresh the page and try again.');
    }
}

if (!function_exists('user_avatar_url')) {
    function user_avatar_url(?string $profileImage): string
    {
        $defaultAvatar = 'assets/images/default-avatar.svg';
        $clean = trim($profileImage ?? '');
        if ($clean === '') {
            return $defaultAvatar;
        }

        $relativePath = ltrim(str_replace(['\\', '/'], '/', $clean), '/');
        $projectRoot = realpath(__DIR__ . '/..');
        if ($projectRoot === false || $relativePath === '') {
            return $defaultAvatar;
        }

        $imagePath = realpath(
            $projectRoot . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $relativePath)
        );
        $rootPrefix = rtrim($projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (
            $imagePath === false
            || !is_file($imagePath)
            || strncasecmp($imagePath, $rootPrefix, strlen($rootPrefix)) !== 0
        ) {
            return $defaultAvatar;
        }

        return htmlspecialchars(
            $relativePath,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }
}

if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return htmlspecialchars(
            (string)$value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }
}

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'][$type] = $message;
}

bootstrap_validate_user_session();
