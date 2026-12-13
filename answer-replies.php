<?php
declare(strict_types=1);

define('BOOTSTRAP_API_REQUEST', true);
require_once __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

function replyJsonResponse(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function replyCsrfValid(): bool
{
    $submittedToken = $_POST['csrf_token'] ?? null;
    $sessionToken = $_SESSION['csrf_token'] ?? null;

    return is_string($submittedToken)
        && is_string($sessionToken)
        && $sessionToken !== ''
        && hash_equals($sessionToken, $submittedToken);
}

function replyUserId(): ?int
{
    $userId = filter_var(
        $_SESSION['user_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    return $userId === false ? null : (int)$userId;
}

function replyIsAdmin(): bool
{
    $adminId = filter_var(
        $_SESSION['admin_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    return $adminId !== false
        && ($_SESSION['admin_status'] ?? '') === 'active';
}

function replyLength(string $content): int
{
    return function_exists('mb_strlen')
        ? mb_strlen($content, 'UTF-8')
        : strlen($content);
}

function replyForResponse(PDO $pdo, int $replyId, ?int $currentUserId): ?array
{
    $statement = $pdo->prepare(
        'SELECT
            r.id,
            r.answer_id,
            r.user_id,
            r.parent_id,
            r.content,
            r.publication_status,
            r.deleted_at,
            r.created_at,
            r.updated_at,
            COALESCE(NULLIF(u.full_name, \'\'), CONCAT(\'Student #\', r.user_id))
                AS author_name,
            COALESCE(u.department, \'\') AS author_department,
            COALESCE(u.role, \'\') AS author_role,
            COALESCE(u.profile_image, \'\') AS profile_image
         FROM answer_replies r
         LEFT JOIN users u ON u.user_id = r.user_id
         WHERE r.id = :id
         LIMIT 1'
    );
    $statement->execute([':id' => $replyId]);
    $reply = $statement->fetch(PDO::FETCH_ASSOC);

    if (!$reply) {
        return null;
    }

    $reply['can_manage'] = $currentUserId !== null
        && (int)$reply['user_id'] === $currentUserId;

    return $reply;
}

function replyCount(PDO $pdo, int $answerId): int
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*)
         FROM answer_replies
         WHERE answer_id = :answer_id
           AND publication_status = \'APPROVED\'
           AND deleted_at IS NULL'
    );
    $statement->execute([':answer_id' => $answerId]);

    return (int)$statement->fetchColumn();
}

function replyAnswerExists(PDO $pdo, int $answerId): ?array
{
    $statement = $pdo->prepare(
        'SELECT a.id, a.question_id
         FROM answers a
         INNER JOIN questions q ON q.id = a.question_id
         WHERE a.id = :id
           AND a.publication_status = \'APPROVED\'
           AND q.publication_status = \'APPROVED\'
         LIMIT 1'
    );
    $statement->execute([':id' => $answerId]);
    $answer = $statement->fetch(PDO::FETCH_ASSOC);

    return $answer ?: null;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $method === 'POST'
    ? ($_POST['action'] ?? '')
    : ($_GET['action'] ?? '');

if (!is_string($action)) {
    replyJsonResponse(['ok' => false, 'error' => 'Invalid action.'], 400);
}

if ($method === 'GET' && $action === 'list') {
    $answerId = filter_var(
        $_GET['answer_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    $limit = filter_var(
        $_GET['limit'] ?? 50,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 100]]
    );
    $offset = filter_var(
        $_GET['offset'] ?? 0,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 0]]
    );

    if ($answerId === false || $limit === false || $offset === false) {
        replyJsonResponse(['ok' => false, 'error' => 'Invalid request.'], 400);
    }

    try {
        if (!replyAnswerExists(db(), (int)$answerId)) {
            replyJsonResponse(['ok' => false, 'error' => 'Answer not found.'], 404);
        }

        $statement = db()->prepare(
            'SELECT
                r.id,
                r.answer_id,
                r.user_id,
                r.parent_id,
                r.content,
                r.publication_status,
                r.deleted_at,
                r.created_at,
                r.updated_at,
                COALESCE(NULLIF(u.full_name, \'\'), CONCAT(\'Student #\', r.user_id))
                    AS author_name,
                COALESCE(u.department, \'\') AS author_department,
                COALESCE(u.role, \'\') AS author_role,
                COALESCE(u.profile_image, \'\') AS profile_image
             FROM answer_replies r
             LEFT JOIN users u ON u.user_id = r.user_id
             WHERE r.answer_id = :answer_id
               AND (
                    r.publication_status = \'APPROVED\'
                    OR r.deleted_at IS NOT NULL
               )
             ORDER BY r.created_at ASC, r.id ASC
             LIMIT :limit OFFSET :offset'
        );
        $statement->bindValue(':answer_id', (int)$answerId, PDO::PARAM_INT);
        $statement->bindValue(':limit', (int)$limit, PDO::PARAM_INT);
        $statement->bindValue(':offset', (int)$offset, PDO::PARAM_INT);
        $statement->execute();
        $replies = $statement->fetchAll(PDO::FETCH_ASSOC);

        $currentUserId = replyUserId();
        $isAdmin = replyIsAdmin();

        foreach ($replies as &$reply) {
            $reply['can_manage'] = $isAdmin
                || (
                    $currentUserId !== null
                    && (int)$reply['user_id'] === $currentUserId
                );
        }
        unset($reply);

        $countStatement = db()->prepare(
            'SELECT COUNT(*)
             FROM answer_replies
             WHERE answer_id = :answer_id
               AND (
                    publication_status = \'APPROVED\'
                    OR deleted_at IS NOT NULL
               )'
        );
        $countStatement->execute([':answer_id' => (int)$answerId]);
        $availableCount = (int)$countStatement->fetchColumn();

        replyJsonResponse([
            'ok' => true,
            'replies' => $replies,
            'reply_count' => replyCount(db(), (int)$answerId),
            'has_more' => ((int)$offset + count($replies)) < $availableCount,
            'next_offset' => (int)$offset + count($replies),
        ]);
    } catch (Throwable $ex) {
        error_log('Reply list failed: ' . $ex->getMessage());
        replyJsonResponse([
            'ok' => false,
            'error' => 'Unable to load replies.',
        ], 500);
    }
}

if ($method !== 'POST') {
    replyJsonResponse(['ok' => false, 'error' => 'Method not allowed.'], 405);
}

if (!in_array($action, ['create', 'edit', 'delete'], true)) {
    replyJsonResponse(['ok' => false, 'error' => 'Invalid action.'], 400);
}

if (!replyCsrfValid()) {
    replyJsonResponse([
        'ok' => false,
        'error' => 'Your session expired. Refresh and try again.',
    ], 403);
}

$currentUserId = replyUserId();
$isAdmin = replyIsAdmin();

if ($action === 'create' && $currentUserId === null) {
    replyJsonResponse(['ok' => false, 'error' => 'Sign in to reply.'], 401);
}

if (
    in_array($action, ['edit', 'delete'], true)
    && $currentUserId === null
    && !$isAdmin
) {
    replyJsonResponse(['ok' => false, 'error' => 'Sign in to manage replies.'], 401);
}

$answerId = filter_var(
    $_POST['answer_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
$replyId = filter_var(
    $_POST['reply_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if (
    ($action !== 'delete' && $answerId === false)
    || (in_array($action, ['edit', 'delete'], true) && $replyId === false)
) {
    replyJsonResponse(['ok' => false, 'error' => 'Invalid reply details.'], 400);
}

try {
    if ($action === 'delete') {
        $statement = db()->prepare(
            'SELECT id, answer_id, user_id, deleted_at
             FROM answer_replies
             WHERE id = :id
             FOR UPDATE'
        );
        $statement->execute([':id' => (int)$replyId]);
        $reply = $statement->fetch(PDO::FETCH_ASSOC);

        if (!$reply || $reply['deleted_at'] !== null) {
            replyJsonResponse(['ok' => false, 'error' => 'Reply not found.'], 404);
        }

        $ownsReply = $currentUserId !== null
            && (int)$reply['user_id'] === $currentUserId;

        if (!$ownsReply && !$isAdmin) {
            replyJsonResponse([
                'ok' => false,
                'error' => 'You cannot delete this reply.',
            ], 403);
        }

        db()->beginTransaction();
        $deleteStatement = db()->prepare(
            'UPDATE answer_replies
             SET deleted_at = NOW(),
                 publication_status = \'REJECTED\'
             WHERE id = :id'
        );
        $deleteStatement->execute([':id' => (int)$replyId]);

        db()->commit();

        $updatedReply = replyForResponse(
            db(),
            (int)$replyId,
            $currentUserId
        );

        replyJsonResponse([
            'ok' => true,
            'reply' => $updatedReply,
            'reply_count' => replyCount(db(), (int)$reply['answer_id']),
            'message' => 'Reply deleted.',
        ]);
    }

    $answer = replyAnswerExists(db(), (int)$answerId);
    if (!$answer) {
        replyJsonResponse(['ok' => false, 'error' => 'Answer not found.'], 404);
    }

    $contentInput = $_POST['content'] ?? '';
    $content = is_string($contentInput) ? trim($contentInput) : '';
    $contentLength = replyLength($content);

    if ($content === '' || $contentLength > 2000) {
        replyJsonResponse([
            'ok' => false,
            'error' => 'Reply content must be between 1 and 2,000 characters.',
        ], 422);
    }

    $parentIdInput = $_POST['parent_id'] ?? null;
    $parentId = null;

    if ($parentIdInput !== null && $parentIdInput !== '') {
        $parentId = filter_var(
            $parentIdInput,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($parentId === false) {
            replyJsonResponse(['ok' => false, 'error' => 'Invalid parent reply.'], 400);
        }
    }

    if ($action === 'edit') {
        $statement = db()->prepare(
            'SELECT id, answer_id, user_id, deleted_at
             FROM answer_replies
             WHERE id = :id
             FOR UPDATE'
        );
        $statement->execute([':id' => (int)$replyId]);
        $existingReply = $statement->fetch(PDO::FETCH_ASSOC);

        if (!$existingReply || $existingReply['deleted_at'] !== null) {
            replyJsonResponse(['ok' => false, 'error' => 'Reply not found.'], 404);
        }

        if (
            $currentUserId === null
            || (int)$existingReply['user_id'] !== $currentUserId
        ) {
            replyJsonResponse([
                'ok' => false,
                'error' => 'You cannot edit this reply.',
            ], 403);
        }

        if ((int)$existingReply['answer_id'] !== (int)$answerId) {
            replyJsonResponse(['ok' => false, 'error' => 'Invalid reply details.'], 400);
        }
    } elseif ($parentId !== null) {
        $parentStatement = db()->prepare(
            'SELECT id, answer_id, deleted_at, publication_status
             FROM answer_replies
             WHERE id = :id
             FOR UPDATE'
        );
        $parentStatement->execute([':id' => (int)$parentId]);
        $parent = $parentStatement->fetch(PDO::FETCH_ASSOC);

        if (
            !$parent
            || (int)$parent['answer_id'] !== (int)$answerId
            || $parent['deleted_at'] !== null
            || $parent['publication_status'] !== 'APPROVED'
        ) {
            replyJsonResponse([
                'ok' => false,
                'error' => 'The parent reply is unavailable.',
            ], 422);
        }
    }

    $publicationStatus = 'APPROVED';

    db()->beginTransaction();

    if ($action === 'create') {
        $duplicateStatement = db()->prepare(
            'SELECT id
             FROM answer_replies
             WHERE answer_id = :answer_id
               AND user_id = :user_id
               AND parent_id <=> :parent_id
               AND content = :content
               AND deleted_at IS NULL
               AND created_at >= (NOW() - INTERVAL 10 SECOND)
             LIMIT 1'
        );
        $duplicateStatement->execute([
            ':answer_id' => (int)$answerId,
            ':user_id' => (int)$currentUserId,
            ':parent_id' => $parentId,
            ':content' => $content,
        ]);

        if ($duplicateStatement->fetch()) {
            db()->rollBack();
            replyJsonResponse([
                'ok' => false,
                'error' => 'This reply was already submitted.',
            ], 409);
        }

        $insertStatement = db()->prepare(
            'INSERT INTO answer_replies
                (answer_id, user_id, parent_id, content, publication_status)
             VALUES
                (:answer_id, :user_id, :parent_id, :content, :publication_status)'
        );
        $insertStatement->execute([
            ':answer_id' => (int)$answerId,
            ':user_id' => (int)$currentUserId,
            ':parent_id' => $parentId,
            ':content' => $content,
            ':publication_status' => $publicationStatus,
        ]);
        $savedReplyId = (int)db()->lastInsertId();

    } else {
        $updateStatement = db()->prepare(
            'UPDATE answer_replies
             SET content = :content,
                 publication_status = :publication_status
             WHERE id = :id'
        );
        $updateStatement->execute([
            ':content' => $content,
            ':publication_status' => $publicationStatus,
            ':id' => (int)$replyId,
        ]);
        $savedReplyId = (int)$replyId;

    }

    db()->commit();

    $savedReply = replyForResponse(
        db(),
        $savedReplyId,
        $currentUserId
    );

    replyJsonResponse([
        'ok' => true,
        'reply' => $savedReply,
        'reply_count' => replyCount(db(), (int)$answerId),
        'status' => $publicationStatus,
        'message' => 'Reply published.',
    ]);
} catch (Throwable $ex) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }

    error_log('Reply mutation failed: ' . $ex->getMessage());
    replyJsonResponse([
        'ok' => false,
        'error' => 'Unable to save the reply.',
    ], 500);
}
