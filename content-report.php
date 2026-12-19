<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

function reportJson(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    reportJson(['ok' => false, 'error' => 'Invalid request method.'], 405);
}

$userId = filter_var(
    $_SESSION['user_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($userId === false) {
    reportJson(['ok' => false, 'error' => 'Please sign in before reporting content.'], 401);
}

$submittedToken = $_POST['csrf_token'] ?? null;
$sessionToken = $_SESSION['csrf_token'] ?? null;
if (
    !is_string($submittedToken)
    || !is_string($sessionToken)
    || $sessionToken === ''
    || !hash_equals($sessionToken, $submittedToken)
) {
    reportJson(['ok' => false, 'error' => 'Invalid security token. Please refresh and try again.'], 403);
}

$contentType = is_string($_POST['content_type'] ?? null)
    ? strtolower(trim($_POST['content_type']))
    : '';
$contentId = filter_var(
    $_POST['content_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
$reason = is_string($_POST['reason'] ?? null) ? trim($_POST['reason']) : '';
$description = is_string($_POST['description'] ?? null) ? trim($_POST['description']) : '';

$allowedReasons = [
    'Spam or misleading content',
    'Harassment or bullying',
    'Inappropriate or vulgar content',
    'Incorrect information',
    'Irrelevant content',
    'Other',
];

if (
    !in_array($contentType, ['question', 'answer', 'reply'], true)
    || $contentId === false
    || !in_array($reason, $allowedReasons, true)
) {
    reportJson(['ok' => false, 'error' => 'Please choose a valid report reason and target.'], 422);
}

if (mb_strlen($description) > 2000) {
    reportJson(['ok' => false, 'error' => 'Description must not exceed 2000 characters.'], 422);
}

try {
    $userStatus = db()->prepare('SELECT status FROM users WHERE user_id = :id LIMIT 1');
    $userStatus->execute([':id' => (int)$userId]);
    if ($userStatus->fetchColumn() !== 'active') {
        reportJson(['ok' => false, 'error' => 'Your account cannot submit reports.'], 403);
    }

    db()->beginTransaction();

    if ($contentType === 'question') {
        $contentStmt = db()->prepare(
            "SELECT id FROM questions
             WHERE id = :id AND publication_status = 'APPROVED'
             LIMIT 1 FOR UPDATE"
        );
    } elseif ($contentType === 'answer') {
        $contentStmt = db()->prepare(
            "SELECT a.id
             FROM answers a
             INNER JOIN questions q ON q.id = a.question_id
             WHERE a.id = :id
               AND a.publication_status = 'APPROVED'
               AND q.publication_status = 'APPROVED'
             LIMIT 1
             FOR UPDATE"
        );
    } else {
        $contentStmt = db()->prepare(
            "SELECT r.id
             FROM answer_replies r
             INNER JOIN answers a ON a.id = r.answer_id
             INNER JOIN questions q ON q.id = a.question_id
             WHERE r.id = :id
               AND r.publication_status = 'APPROVED'
               AND r.deleted_at IS NULL
               AND a.publication_status = 'APPROVED'
               AND q.publication_status = 'APPROVED'
             LIMIT 1
             FOR UPDATE"
        );
    }

    $contentStmt->execute([':id' => (int)$contentId]);
    if (!$contentStmt->fetchColumn()) {
        db()->rollBack();
        reportJson(['ok' => false, 'error' => 'The reported content no longer exists.'], 404);
    }

    $reportTarget = [
        'question' => ['reported_questions', 'question_id'],
        'answer' => ['reported_answers', 'answer_id'],
        'reply' => ['reported_replies', 'reply_id'],
    ][$contentType];
    [$table, $targetColumn] = $reportTarget;
    $duplicateStmt = db()->prepare(
        "SELECT id FROM {$table}
         WHERE {$targetColumn} = :content_id AND reported_by = :user_id
         LIMIT 1"
    );
    $duplicateStmt->execute([
        ':content_id' => (int)$contentId,
        ':user_id' => (int)$userId,
    ]);
    if ($duplicateStmt->fetchColumn()) {
        db()->rollBack();
        reportJson(['ok' => false, 'error' => 'You have already reported this content.'], 409);
    }

    if ($contentType === 'question') {
        $insert = db()->prepare(
            "INSERT INTO reported_questions
             (question_id, reported_by, reason, report_description, report_status, reported_at)
             VALUES (:content_id, :user_id, :reason, :description, 'pending', NOW())"
        );
    } elseif ($contentType === 'answer') {
        $insert = db()->prepare(
            "INSERT INTO reported_answers
             (answer_id, reported_by, reason, report_description, report_status, reported_at)
             VALUES (:content_id, :user_id, :reason, :description, 'pending', NOW())"
        );
    } else {
        $insert = db()->prepare(
            "INSERT INTO reported_replies
             (reply_id, reported_by, reason, report_description, report_status, reported_at)
             VALUES (:content_id, :user_id, :reason, :description, 'pending', NOW())"
        );
    }
    $insert->execute([
        ':content_id' => (int)$contentId,
        ':user_id' => (int)$userId,
        ':reason' => $reason,
        ':description' => $description !== '' ? $description : null,
    ]);

    db()->commit();
    reportJson([
        'ok' => true,
        'message' => 'Report submitted successfully. It is now pending review.',
    ]);
} catch (PDOException $exception) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }
    if (
        (int)($exception->errorInfo[1] ?? 0) === 19
        && str_contains(strtolower($exception->getMessage()), 'reported_replies')
    ) {
        reportJson(['ok' => false, 'error' => 'You have already reported this reply.'], 409);
    }
    error_log('Content report submission error: ' . $exception->getMessage());
    reportJson(['ok' => false, 'error' => 'Unable to submit the report. Please try again.'], 500);
}
