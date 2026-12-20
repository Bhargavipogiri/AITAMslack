<?php
declare(strict_types=1);

define('BOOTSTRAP_API_REQUEST', true);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/ai_validation.php';
require_once __DIR__ . '/includes/reply_helpers.php';
require_once __DIR__ . '/includes/content_moderation.php';

header('Content-Type: application/json; charset=utf-8');

function replyJsonResponse(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE |
            JSON_UNESCAPED_SLASHES |
            JSON_INVALID_UTF8_SUBSTITUTE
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

function replyIsSubmissionTokenUniqueViolation(PDOException $exception): bool
{
    $driverCode = (int)($exception->errorInfo[1] ?? 0);
    $message = strtolower($exception->getMessage());

    return ($driverCode === 1062)
        || (
            $driverCode === 19
            && str_contains($message, 'answer_replies.submission_token')
        );
}

/*
|--------------------------------------------------------------------------
| Fetch reply details
|--------------------------------------------------------------------------
*/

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
           AND r.publication_status = \'APPROVED\'
           AND r.deleted_at IS NULL
         LIMIT 1'
    );

    $statement->execute([':id' => $replyId]);
    $reply = $statement->fetch(PDO::FETCH_ASSOC);

    if (!$reply) {
        return null;
    }

    $reply['can_manage'] = replyIsAdmin()
        || (
            $currentUserId !== null
            && (int)$reply['user_id'] === $currentUserId
        );

    return $reply;
}

/*
|--------------------------------------------------------------------------
| Count only visible replies
|--------------------------------------------------------------------------
*/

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

/*
|--------------------------------------------------------------------------
| Check answer availability
|--------------------------------------------------------------------------
*/

function replyAnswerExists(PDO $pdo, int $answerId): ?array
{
    $statement = $pdo->prepare(
        'SELECT
            a.id,
            a.question_id,
            a.answer_text,
            q.question_title,
            q.question_description,
            q.category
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

/*
|--------------------------------------------------------------------------
| Submission token functions
|--------------------------------------------------------------------------
*/

function replySubmissionByToken(PDO $pdo, string $submissionToken): ?array
{
    $statement = $pdo->prepare(
        'SELECT
            id,
            answer_id,
            user_id,
            parent_id,
            content,
            publication_status,
            deleted_at
         FROM answer_replies
         WHERE submission_token = :submission_token
         LIMIT 1'
    );

    $statement->execute([':submission_token' => $submissionToken]);
    $reply = $statement->fetch(PDO::FETCH_ASSOC);

    return $reply ?: null;
}

function replySubmissionMatches(
    array $reply,
    int $answerId,
    int $userId,
    ?int $parentId,
    string $content
): bool {
    $storedParentId = $reply['parent_id'] === null
        ? null
        : (int)$reply['parent_id'];

    return (int)$reply['answer_id'] === $answerId
        && (int)$reply['user_id'] === $userId
        && $storedParentId === $parentId
        && (string)$reply['content'] === $content
        && $reply['publication_status'] === 'APPROVED'
        && $reply['deleted_at'] === null;
}

function replySubmittedPayload(
    PDO $pdo,
    int $replyId,
    int $answerId,
    int $currentUserId,
    ?string $nextSubmissionToken = null
): array {
    $savedReply = replyForResponse($pdo, $replyId, $currentUserId);

    if ($savedReply === null) {
        throw new RuntimeException('Saved reply could not be loaded.');
    }

    $payload = [
        'ok' => true,
        'reply' => $savedReply,
        'reply_count' => replyCount($pdo, $answerId),
        'status' => $savedReply['publication_status'],
        'message' => 'Your reply was submitted successfully.',
    ];

    if ($nextSubmissionToken !== null) {
        $payload['next_submission_token'] = $nextSubmissionToken;
    }

    return $payload;
}

/*
|--------------------------------------------------------------------------
| Request handling
|--------------------------------------------------------------------------
*/

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

$action = $method === 'POST'
    ? ($_POST['action'] ?? '')
    : ($_GET['action'] ?? '');

if (!is_string($action)) {
    replyJsonResponse(['ok' => false, 'error' => 'Invalid action.'], 400);
}

/*
|--------------------------------------------------------------------------
| GET: Load replies
|--------------------------------------------------------------------------
*/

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

        /*
         * Only approved and non-deleted replies are returned.
         * Root deletion also marks every descendant as deleted.
         */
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
               AND r.publication_status = \'APPROVED\'
               AND r.deleted_at IS NULL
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
               AND publication_status = \'APPROVED\'
               AND deleted_at IS NULL'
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

/*
|--------------------------------------------------------------------------
| Only POST is allowed for create, edit and delete
|--------------------------------------------------------------------------
*/

if ($method !== 'POST') {
    replyJsonResponse(['ok' => false, 'error' => 'Method not allowed.'], 405);
}

if (!in_array($action, ['create', 'edit', 'delete'], true)) {
    replyJsonResponse(['ok' => false, 'error' => 'Invalid action.'], 400);
}

/*
|--------------------------------------------------------------------------
| CSRF validation
|--------------------------------------------------------------------------
*/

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

/*
|--------------------------------------------------------------------------
| Validate request IDs
|--------------------------------------------------------------------------
*/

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

/*
|--------------------------------------------------------------------------
| Main operations
|--------------------------------------------------------------------------
*/

try {

    /*
    |--------------------------------------------------------------------------
    | DELETE: Soft delete root reply or sub-reply
    |--------------------------------------------------------------------------
    */

    if ($action === 'delete') {

        db()->beginTransaction();

        $statement = db()->prepare(
            'SELECT id, answer_id, user_id, parent_id, deleted_at
             FROM answer_replies
             WHERE id = :id
             FOR UPDATE'
        );

        $statement->execute([':id' => (int)$replyId]);

        $reply = $statement->fetch(PDO::FETCH_ASSOC);

        if (!$reply || $reply['deleted_at'] !== null) {

            db()->rollBack();

            replyJsonResponse([
                'ok' => false,
                'error' => 'Reply not found.',
            ], 404);
        }

        $ownsReply = $currentUserId !== null
            && (int)$reply['user_id'] === $currentUserId;

        if (!$ownsReply && !$isAdmin) {

            db()->rollBack();

            replyJsonResponse([
                'ok' => false,
                'error' => 'You cannot delete this reply.',
            ], 403);
        }

        $deleted = softDeleteReply(
            db(),
            (int)$replyId,
        );

        if (!$deleted) {
            db()->rollBack();

            replyJsonResponse([
                'ok' => false,
                'error' => 'Unable to delete this reply.',
            ], 500);
        }

        db()->commit();

        replyJsonResponse([
            'ok' => true,
            'reply_id' => (int)$replyId,
            'answer_id' => (int)$reply['answer_id'],
            'parent_id' => $reply['parent_id'] === null
                ? null
                : (int)$reply['parent_id'],
            'reply_count' => replyCount(db(), (int)$reply['answer_id']),
            'message' => 'Reply deleted successfully.',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Check answer before create/edit
    |--------------------------------------------------------------------------
    */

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

    $basicQuality = moderationBasicQualityCheck('reply', $content);
    if (!$basicQuality['ok']) {
        replyJsonResponse([
            'ok' => false,
            'error' => (string)$basicQuality['reason'],
        ], 422);
    }

    /*
    |--------------------------------------------------------------------------
    | Validate parent reply
    |--------------------------------------------------------------------------
    */

    $parentIdInput = $_POST['parent_id'] ?? null;
    $parentId = null;
    $parentReplyText = '';

    if ($parentIdInput !== null && $parentIdInput !== '') {

        $parentId = filter_var(
            $parentIdInput,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($parentId === false) {
            replyJsonResponse(['ok' => false, 'error' => 'Invalid parent reply.'], 400);
        }

        $parentId = (int)$parentId;
    }

    /*
    |--------------------------------------------------------------------------
    | Validate submission token
    |--------------------------------------------------------------------------
    */

    $submissionToken = null;

    if ($action === 'create') {

        $submissionTokenInput = $_POST['submission_token'] ?? null;

        if (
            !is_string($submissionTokenInput)
            || preg_match('/^[a-f0-9]{64}$/i', $submissionTokenInput) !== 1
        ) {
            error_log(
                'Reply submission rejected: invalid submission token; form=' .
                ($parentId === null ? 'top_level' : 'nested')
            );

            replyJsonResponse([
                'ok' => false,
                'error' => 'This reply form has expired. Refresh and try again.',
            ], 400);
        }

        $submissionToken = strtolower($submissionTokenInput);

        $existingSubmission = replySubmissionByToken(db(), $submissionToken);

        if ($existingSubmission !== null) {

            if (
                replySubmissionMatches(
                    $existingSubmission,
                    (int)$answerId,
                    (int)$currentUserId,
                    $parentId,
                    $content
                )
            ) {
                replyJsonResponse(replySubmittedPayload(
                    db(),
                    (int)$existingSubmission['id'],
                    (int)$answerId,
                    (int)$currentUserId,
                    bin2hex(random_bytes(32))
                ));
            }

            replyJsonResponse([
                'ok' => false,
                'error' => 'This submission has already been used. Please try again.',
            ], 409);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Edit existing reply
    |--------------------------------------------------------------------------
    */

    if ($action === 'edit') {

        $statement = db()->prepare(
            'SELECT id, answer_id, user_id, parent_id, deleted_at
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
            !$isAdmin
            && (
                $currentUserId === null
                || (int)$existingReply['user_id'] !== $currentUserId
            )
        ) {
            replyJsonResponse([
                'ok' => false,
                'error' => 'You cannot edit this reply.',
            ], 403);
        }

        if ((int)$existingReply['answer_id'] !== (int)$answerId) {
            replyJsonResponse(['ok' => false, 'error' => 'Invalid reply details.'], 400);
        }

        if ($existingReply['parent_id'] !== null) {

            $parentContentStatement = db()->prepare(
                'SELECT content
                 FROM answer_replies
                 WHERE id = :id AND answer_id = :answer_id
                 LIMIT 1'
            );

            $parentContentStatement->execute([
                ':id' => (int)$existingReply['parent_id'],
                ':answer_id' => (int)$answerId,
            ]);

            $parentReplyText = (string)$parentContentStatement->fetchColumn();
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

        $parentContentStatement = db()->prepare(
            'SELECT content
             FROM answer_replies
             WHERE id = :id AND answer_id = :answer_id
             LIMIT 1'
        );

        $parentContentStatement->execute([
            ':id' => (int)$parentId,
            ':answer_id' => (int)$answerId,
        ]);

        $parentReplyText = (string)$parentContentStatement->fetchColumn();
    }

    /*
    |--------------------------------------------------------------------------
    | Prepare conversation context for AI validation
    |--------------------------------------------------------------------------
    */

    $contextQuery = 'SELECT LEFT(content, 2000)
                     FROM answer_replies
                     WHERE answer_id = :answer_id
                       AND publication_status = \'APPROVED\'
                       AND deleted_at IS NULL';

    $contextParameters = [':answer_id' => (int)$answerId];

    if ($action === 'edit') {
        $contextQuery .= ' AND id <> :reply_id';
        $contextParameters[':reply_id'] = (int)$replyId;
    }

    $contextQuery .= ' ORDER BY created_at DESC, id DESC LIMIT 8';

    $contextStatement = db()->prepare($contextQuery);
    $contextStatement->execute($contextParameters);

    $conversationContext = array_reverse(
        $contextStatement->fetchAll(PDO::FETCH_COLUMN)
    );

    /*
    |--------------------------------------------------------------------------
    | AI reply validation
    |--------------------------------------------------------------------------
    */

    try {
        $replyValidation = validateCollegeReply(
            (int)$currentUserId,
            (string)$answer['category'],
            (string)$answer['question_title'],
            (string)$answer['question_description'],
            (string)$answer['answer_text'],
            $content,
            $parentReplyText,
            $conversationContext
        );
    } catch (Throwable $validationError) {
        error_log(
            'Reply AI validation exception: ' .
            get_class($validationError) . ' (' .
            $validationError->getCode() . ')'
        );
        replyJsonResponse([
            'ok' => false,
            'error' => 'AI reply validation is temporarily unavailable. Your reply was not saved; please try again.',
        ], 503);
    }

    if (($replyValidation['result'] ?? '') === 'API_ERROR') {
        try {
            db()->beginTransaction();
            $insert = db()->prepare(
                "INSERT INTO answer_replies
                 (answer_id, user_id, parent_id, content, publication_status, submission_token)
                 VALUES (:answer_id, :user_id, :parent_id, :content, 'PENDING', :submission_token)"
            );
            $insert->execute([
                ':answer_id' => (int)$answerId,
                ':user_id' => (int)$currentUserId,
                ':parent_id' => $parentId,
                ':content' => $content,
                ':submission_token' => $submissionToken,
            ]);
            $replyId = (int)db()->lastInsertId();
            db()->prepare(
                "INSERT OR IGNORE INTO reported_replies
                 (reply_id, reported_by, reason, report_description, report_status)
                 VALUES (:reply_id, :reported_by, 'AI moderation', 'AI moderation was unavailable and administrator verification is required.', 'under_review')"
            )->execute([
                ':reply_id' => $replyId,
                ':reported_by' => (int)$currentUserId,
            ]);
            recordModerationEvent(
                db(),
                'reply',
                $replyId,
                'AI',
                'PENDING',
                [
                    'model' => $replyValidation['model'] ?? null,
                    'api_status' => $replyValidation['api_status'] ?? 'request_failed',
                    'moderation' => [
                        'decision' => 'FAILED',
                        'reason' => 'AI moderation was unavailable; administrator verification is required.',
                        'confidence' => null,
                        'violations' => ['moderation_unavailable'],
                        'category' => 'Discussion',
                        'detected_language' => moderationDetectedLanguage($content),
                    ],
                ],
                null,
                null,
                ['detected_language' => moderationDetectedLanguage($content)]
            );
            db()->commit();
        } catch (Throwable $storageError) {
            if (db()->inTransaction()) db()->rollBack();
            error_log('Reply manual-review storage failed: ' . get_class($storageError));
        }
        replyJsonResponse([
            'ok' => false,
            'error' => 'Your reply has been withheld while moderation is temporarily unavailable. It will be reviewed by an administrator.',
        ], 503);
    }

    if (($replyValidation['result'] ?? '') === 'REVIEW_REQUIRED') {
        try {
            db()->beginTransaction();
            $insert = db()->prepare(
                "INSERT INTO answer_replies
                 (answer_id, user_id, parent_id, content, publication_status, submission_token)
                 VALUES (:answer_id, :user_id, :parent_id, :content, 'PENDING', :submission_token)"
            );
            $insert->execute([
                ':answer_id' => (int)$answerId,
                ':user_id' => (int)$currentUserId,
                ':parent_id' => $parentId,
                ':content' => $content,
                ':submission_token' => $submissionToken,
            ]);
            $replyId = (int)db()->lastInsertId();
            db()->prepare(
                "INSERT OR IGNORE INTO reported_replies
                 (reply_id, reported_by, reason, report_description, report_status)
                 VALUES (:reply_id, :reported_by, 'AI moderation', :description, 'under_review')"
            )->execute([
                ':reply_id' => $replyId,
                ':reported_by' => (int)$currentUserId,
                ':description' => substr((string)($replyValidation['reason'] ?? 'The reply requires administrator verification.'), 0, 2000),
            ]);
            recordModerationEvent(
                db(),
                'reply',
                $replyId,
                'AI',
                'PENDING',
                [
                    'model' => $replyValidation['model'] ?? null,
                    'api_status' => $replyValidation['api_status'] ?? 'ok',
                    'moderation' => [
                        'decision' => 'REVIEW',
                        'reason' => (string)($replyValidation['reason'] ?? 'Administrator verification is required.'),
                        'confidence' => null,
                        'violations' => [$replyValidation['violation'] ?? 'review_required'],
                        'category' => 'Discussion',
                        'detected_language' => moderationDetectedLanguage($content),
                    ],
                ],
                null,
                null,
                ['detected_language' => moderationDetectedLanguage($content)]
            );
            db()->commit();
        } catch (Throwable $storageError) {
            if (db()->inTransaction()) db()->rollBack();
            error_log('Reply manual-review storage failed: ' . get_class($storageError));
        }
        replyJsonResponse([
            'ok' => true,
            'result' => 'review',
            'error' => 'Your submission has been withheld because its meaning requires further review by the administrator. It has not been published.',
        ], 202);
    }

    if (($replyValidation['result'] ?? '') === 'REJECT') {
        $replyType = (string)($replyValidation['reply_type'] ?? '');
        try {
            db()->beginTransaction();
            $insert = db()->prepare(
                "INSERT INTO answer_replies
                 (answer_id, user_id, parent_id, content, publication_status, submission_token)
                 VALUES (:answer_id, :user_id, :parent_id, :content, 'REJECTED', :submission_token)"
            );
            $insert->execute([
                ':answer_id' => (int)$answerId,
                ':user_id' => (int)$currentUserId,
                ':parent_id' => $parentId,
                ':content' => $content,
                ':submission_token' => $submissionToken,
            ]);
            $replyId = (int)db()->lastInsertId();
            db()->prepare(
                "INSERT OR IGNORE INTO reported_replies
                 (reply_id, reported_by, reason, report_description, report_status)
                 VALUES (:reply_id, :reported_by, 'AI moderation', :description, 'rejected')"
            )->execute([
                ':reply_id' => $replyId,
                ':reported_by' => (int)$currentUserId,
                ':description' => substr((string)($replyValidation['reason'] ?? 'The reply was rejected by AI moderation.'), 0, 2000),
            ]);
            recordModerationEvent(
                db(),
                'reply',
                $replyId,
                'AI',
                'REJECTED',
                [
                    'model' => $replyValidation['model'] ?? null,
                    'api_status' => $replyValidation['api_status'] ?? 'ok',
                    'moderation' => [
                        'decision' => 'REJECTED',
                        'reason' => (string)($replyValidation['reason'] ?? 'The reply was rejected by AI moderation.'),
                        'confidence' => null,
                        'violations' => [$replyValidation['violation'] ?? strtolower($replyType)],
                        'category' => $replyType,
                        'detected_language' => moderationDetectedLanguage($content),
                    ],
                ],
                null,
                null,
                ['detected_language' => moderationDetectedLanguage($content)]
            );
            db()->commit();
        } catch (Throwable $storageError) {
            if (db()->inTransaction()) db()->rollBack();
            error_log('AI-rejected reply storage failed: ' . get_class($storageError));
        }
        $rejectionMessage = match ($replyType) {
            'SPAM' => 'Your reply was not published because it contains spam or promotional content.',
            'MALICIOUS' => 'Your reply contains threatening or malicious language and cannot be published.',
            'ABUSIVE' => 'Your reply contains abusive or offensive language. Please rewrite it respectfully.',
            default => 'Your reply does not belong in this discussion. Please provide a relevant and respectful response.',
        };

        replyJsonResponse([
            'ok' => false,
            'error' => $rejectionMessage,
        ], 422);
    }

    $publicationStatus = 'APPROVED';

    /*
    |--------------------------------------------------------------------------
    | Save reply
    |--------------------------------------------------------------------------
    */

    db()->beginTransaction();

    if ($action === 'create') {

        $duplicateStatement = db()->prepare(
            'SELECT id
             FROM answer_replies
             WHERE answer_id = :answer_id
               AND user_id = :user_id
               AND COALESCE(parent_id, 0) = COALESCE(:parent_id, 0)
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
                (
                    answer_id,
                    user_id,
                    parent_id,
                    content,
                    publication_status,
                    submission_token
                )
             VALUES
                (
                    :answer_id,
                    :user_id,
                    :parent_id,
                    :content,
                    :publication_status,
                    :submission_token
                )'
        );

        try {

            $insertStatement->execute([
                ':answer_id' => (int)$answerId,
                ':user_id' => (int)$currentUserId,
                ':parent_id' => $parentId,
                ':content' => $content,
                ':publication_status' => $publicationStatus,
                ':submission_token' => $submissionToken,
            ]);

        } catch (PDOException $ex) {

            if (!replyIsSubmissionTokenUniqueViolation($ex)) {
                throw $ex;
            }

            if (db()->inTransaction()) {
                db()->rollBack();
            }

            $existingSubmission = replySubmissionByToken(
                db(),
                (string)$submissionToken
            );

            if (
                $existingSubmission !== null
                && replySubmissionMatches(
                    $existingSubmission,
                    (int)$answerId,
                    (int)$currentUserId,
                    $parentId,
                    $content
                )
            ) {
                replyJsonResponse(replySubmittedPayload(
                    db(),
                    (int)$existingSubmission['id'],
                    (int)$answerId,
                    (int)$currentUserId,
                    bin2hex(random_bytes(32))
                ));
            }

            replyJsonResponse([
                'ok' => false,
                'error' => 'This reply was already submitted.',
            ], 409);
        }

        $savedReplyId = (int)db()->lastInsertId();

        if ($savedReplyId < 1) {
            throw new RuntimeException('Reply insert did not return an ID.');
        }

    } else {

        $updateStatement = db()->prepare(
            'UPDATE answer_replies
             SET content = :content,
                 publication_status = :publication_status,
                 updated_at = NOW()
             WHERE id = :id'
        );

        $updateStatement->execute([
            ':content' => $content,
            ':publication_status' => $publicationStatus,
            ':id' => (int)$replyId,
        ]);

        $savedReplyId = (int)$replyId;
    }

    /*
    |--------------------------------------------------------------------------
    | Return successful response
    |--------------------------------------------------------------------------
    */

    $nextSubmissionToken = $action === 'create'
        ? bin2hex(random_bytes(32))
        : null;

    recordModerationEvent(
        db(),
        'reply',
        $savedReplyId,
        'AI',
        $publicationStatus,
        [
            'ok' => true,
            'api_status' => (string)($replyValidation['api_status'] ?? 'ok'),
            'model' => $replyValidation['model'] ?? null,
            'moderation' => [
                'decision' => 'APPROVED',
                'reason' => (string)($replyValidation['reason'] ?? ''),
                'category' => (string)$answer['category'],
                'violations' => [],
            ],
        ]
    );

    $savedPayload = replySubmittedPayload(
        db(),
        $savedReplyId,
        (int)$answerId,
        (int)$currentUserId,
        $nextSubmissionToken
    );

    db()->commit();

    replyJsonResponse($savedPayload);

} catch (Throwable $ex) {

    try {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
    } catch (Throwable $rollbackException) {
        error_log(
            'Reply transaction rollback failed: ' .
            $rollbackException->getMessage()
        );
    }

    error_log('Reply mutation failed: ' . $ex->getMessage());

    replyJsonResponse([
        'ok' => false,
        'error' => 'Your reply could not be saved. Please try again.',
    ], 500);
}