<?php

$otpMailerPath = __DIR__ . '/../../includes/otp_mailer.php';
if (file_exists($otpMailerPath)) {
    require_once $otpMailerPath;
}

function update_user_restriction(PDO $pdo, int $userId, bool $restrict): array
{
    $adminId = filter_var(
        $_SESSION['admin_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($adminId === false) {
        return [false, 'Unable to verify the administrator account.'];
    }

    $identityStmt = $pdo->prepare(
        'SELECT u.full_name AS user_name,
                u.email AS user_email,
                u.role AS user_role,
                u.status AS user_status,
                au.email AS admin_email
         FROM users u
         CROSS JOIN admin_users au
         WHERE u.user_id = :user_id
           AND au.id = :admin_id
           AND au.status = \'active\'
         LIMIT 1'
    );
    $identityStmt->execute([
        ':user_id' => $userId,
        ':admin_id' => $adminId
    ]);
    $identity = $identityStmt->fetch(PDO::FETCH_ASSOC);

    if (!$identity) {
        return [false, 'The selected user or administrator account is unavailable.'];
    }

    if (
        !is_string($identity['user_email'] ?? null) ||
        !is_string($identity['admin_email'] ?? null) ||
        trim($identity['user_email']) === '' ||
        trim($identity['admin_email']) === ''
    ) {
        return [false, 'Unable to verify the selected account.'];
    }

    if (
        (string)$identity['user_role'] === 'admin' ||
        strcasecmp(trim($identity['user_email']), trim($identity['admin_email'])) === 0
    ) {
        return [false, 'Administrator accounts cannot be restricted.'];
    }

    if ($restrict && (string)$identity['user_status'] === 'blocked') {
        return [false, 'This user is already restricted.'];
    }

    if (!$restrict && (string)$identity['user_status'] === 'active') {
        return [false, 'This user account is already active.'];
    }

    $status = $restrict ? 'blocked' : 'active';
    $currentStatus = $restrict ? 'active' : 'blocked';

    $pdo->beginTransaction();

    try {
        $stmt = $pdo->prepare(
            'UPDATE users
             SET status = :status
             WHERE user_id = :user_id
               AND status = :current_status
               AND role <> \'admin\'
               AND NOT EXISTS (
                   SELECT 1
                   FROM admin_users
                   WHERE LOWER(admin_users.email) = LOWER(users.email)
               )'
        );
        $stmt->execute([
            ':status' => $status,
            ':user_id' => $userId,
            ':current_status' => $currentStatus
        ]);

        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            return [false, 'The account was not changed. It may already have this status or be unavailable.'];
        }

        $activity = $pdo->prepare(
            'INSERT INTO admin_activity_logs
                (admin_id, module, action_type, target_id, description, old_values, new_values, ip_address)
             VALUES
                (:admin_id, :module, :action_type, :target_id, :description, :old_values, :new_values, :ip_address)'
        );
        $activity->execute([
            ':admin_id' => (int)$adminId,
            ':module' => 'users',
            ':action_type' => $restrict ? 'blocked' : 'activated',
            ':target_id' => $userId,
            ':description' => $restrict
                ? 'Administrator blocked a student'
                : 'Administrator activated a student',
            ':old_values' => json_encode(
                ['status' => $currentStatus],
                JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            ),
            ':new_values' => json_encode(
                ['status' => $status],
                JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            ),
            ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
        ]);

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $exception;
    }

    $baseMessage = $restrict
        ? 'User account restricted successfully.'
        : 'User account unblocked successfully.';

    // Send notification email automatically for every admin page calling this function
    if (function_exists('sendAccountStatusEmail')) {
        try {
            $delivery = sendAccountStatusEmail(
                trim((string)$identity['user_email']),
                trim((string)($identity['user_name'] ?? 'Student')),
                $status
            );

            if (!empty($delivery['ok'])) {
                $baseMessage .= ' Notification email sent to ' . trim((string)$identity['user_email']) . '.';
            } else {
                $errDetail = (string)($delivery['error'] ?? 'Unknown delivery error.');
                $baseMessage .= ' (Notification email failed: ' . $errDetail . ')';
            }
        } catch (Throwable $mailEx) {
            error_log('User status notification email failed: ' . $mailEx->getMessage());
            $baseMessage .= ' (Notification email failed.)';
        }
    }

    return [true, $baseMessage];
}

function update_user_restriction_from_record(
    PDO $pdo,
    string $recordType,
    int $recordId,
    bool $restrict
): array
{
    $ownerQueries = [
        'question' => 'SELECT user_id FROM questions WHERE id = :record_id LIMIT 1',
        'answer' => 'SELECT user_id FROM answers WHERE id = :record_id LIMIT 1',
        'reported_answer' => 'SELECT a.user_id
                              FROM reported_answers ra
                              INNER JOIN answers a ON a.id = ra.answer_id
                              WHERE ra.id = :record_id
                              LIMIT 1'
    ];

    if (!isset($ownerQueries[$recordType])) {
        return [false, 'This record does not identify a user account to restrict.'];
    }

    $ownerStmt = $pdo->prepare($ownerQueries[$recordType]);
    $ownerStmt->execute([':record_id' => $recordId]);
    $userId = filter_var(
        $ownerStmt->fetchColumn(),
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($userId === false) {
        return [false, 'The selected content or its author is unavailable.'];
    }

    return update_user_restriction($pdo, (int)$userId, $restrict);
}
