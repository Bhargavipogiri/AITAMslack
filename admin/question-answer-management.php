
<?php
require_once __DIR__ . '/includes/auth.php';
require_admin();
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/user-restrictions.php';
require_once dirname(__DIR__) . '/includes/ai_helpers.php';
require_once dirname(__DIR__) . '/includes/user-points.php';

error_reporting(E_ALL);
ini_set('log_errors', '1');

$isDetailsPage = defined('QAM_DETAILS_PAGE') && QAM_DETAILS_PAGE === true;

function e(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function validPage(mixed $value): int
{
    $value = filter_var($value, FILTER_VALIDATE_INT);
    return $value && $value > 0 ? (int)$value : 1;
}

function avatarUrl(mixed $value): string
{
    $path = trim((string)($value ?? ''));

    if ($path === '') {
        return '/AITAMslack/assets/images/default-avatar.svg';
    }

    if (preg_match('~^https?://~i', $path)) {
        return $path;
    }

    if (str_starts_with($path, '/')) {
        return $path;
    }

    return '/AITAMslack/' . ltrim($path, '/');
}

function aiReviewStatus(array $record): string
{
    $decision = strtoupper((string)($record['ai_decision'] ?? ''));

    if (in_array($decision, ['APPROVED', 'REJECTED', 'REVIEW', 'FAILED'], true)) {
        return $decision;
    }

    return ($record['ai_decision'] ?? null) === null
        ? 'NOT_REVIEWED'
        : 'FAILED';
}

function publicationStatusLabel(mixed $status): string
{
    return [
        'PENDING' => 'Pending',
        'APPROVED' => 'Published',
        'REJECTED' => 'Hidden',
    ][strtoupper((string)$status)] ?? (string)$status;
}

function questionParams(array $extra = []): string
{
    $params = [
        'search' => $_GET['search'] ?? '',
        'category' => $_GET['category'] ?? '',
        'qstatus' => $_GET['qstatus'] ?? 'All',
        'publication' => $_GET['publication'] ?? 'All',
        'ai_review' => $_GET['ai_review'] ?? 'All',
        'reports' => $_GET['reports'] ?? 'All',
    ];

    $params = array_merge($params, $extra);
    $params = array_filter(
        $params,
        static fn($value) => $value !== '' && $value !== 'All'
    );

    return $params ? '?' . http_build_query($params) : '';
}

$csrfToken = admin_csrf_token();

$questionModerationActions = [
    'approve_question' => [
        'current' => ['PENDING'],
        'next' => 'APPROVED',
        'label' => 'Approve',
    ],
    'reject_question' => [
        'current' => ['APPROVED'],
        'next' => 'REJECTED',
        'label' => 'Reject',
    ],
    'restore_question' => [
        'current' => ['REJECTED'],
        'next' => 'APPROVED',
        'label' => 'Restore',
    ],
];

$answerModerationActions = [
    'publish_answer' => [
        'current' => ['PENDING'],
        'next' => 'APPROVED',
        'label' => 'Publish',
    ],
    'hide_answer' => [
        'current' => ['PENDING', 'APPROVED'],
        'next' => 'REJECTED',
        'label' => 'Hide',
    ],
    'unhide_answer' => [
        'current' => ['REJECTED'],
        'next' => 'APPROVED',
        'label' => 'Unhide',
    ],
];

/* =====================================================
   AJAX: LOAD QUESTION / ANSWER REPORTS
===================================================== */

if (isset($_GET['ajax_reports'])) {
    $type = (string)$_GET['ajax_reports'];

    $id = filter_var(
        $_GET['id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    header('Content-Type: application/json; charset=utf-8');

    try {
        if (!$id) {
            throw new InvalidArgumentException('Invalid report target.');
        }

        if ($type === 'question') {
            $contextStmt = $pdo->prepare(
                'SELECT id, question_title, question_description
                 FROM questions
                 WHERE id = :id'
            );
            $contextStmt->execute([':id' => $id]);
            $context = $contextStmt->fetch(PDO::FETCH_ASSOC);

            $reportStmt = $pdo->prepare(
                'SELECT rq.reported_at, u.user_id, u.full_name, u.profile_image
                 FROM reported_questions rq
                 LEFT JOIN users u ON u.user_id = rq.reported_by
                 WHERE rq.question_id = :id
                 ORDER BY rq.reported_at DESC, rq.id DESC'
            );

            $contextType = 'Question';

        } elseif ($type === 'answer') {
            $contextStmt = $pdo->prepare(
                'SELECT a.id, a.answer_text, q.question_title
                 FROM answers a
                 LEFT JOIN questions q ON q.id = a.question_id
                 WHERE a.id = :id'
            );
            $contextStmt->execute([':id' => $id]);
            $context = $contextStmt->fetch(PDO::FETCH_ASSOC);

            $reportStmt = $pdo->prepare(
                'SELECT ra.reported_at, u.user_id, u.full_name, u.profile_image
                 FROM reported_answers ra
                 LEFT JOIN users u ON u.user_id = ra.reported_by
                 WHERE ra.answer_id = :id
                 ORDER BY ra.reported_at DESC, ra.id DESC'
            );

            $contextType = 'Answer';

        } else {
            throw new InvalidArgumentException('Invalid report type.');
        }

        if (!$context) {
            throw new RuntimeException('Report target not found.');
        }

        $reportStmt->execute([':id' => $id]);
        $reports = $reportStmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'success' => true,
            'type' => $contextType,
            'context' => $context,
            'reports' => $reports,
            'total' => count($reports),
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

    } catch (Throwable $exception) {
        error_log('Question-answer report AJAX error: ' . $exception->getMessage());

        http_response_code(
            $exception instanceof InvalidArgumentException ? 400 : 404
        );

        echo json_encode([
            'success' => false,
            'message' => 'Unable to load reports.'
        ]);
    }

    exit;
}

/* =====================================================
   FLASH MESSAGE
===================================================== */

$notice = $_SESSION['flash_message'] ?? '';
$noticeType = $_SESSION['flash_message_type'] ?? 'danger';
unset($_SESSION['flash_message'], $_SESSION['flash_message_type']);

/* =====================================================
   POST: QUESTION AND ANSWER MODERATION
===================================================== */

$answerModerationSucceeded = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfValid = admin_csrf_verify(
        is_string($_POST['csrf_token'] ?? null)
            ? $_POST['csrf_token']
            : null
    );
    $action = is_string($_POST['action'] ?? null)
        ? $_POST['action']
        : '';

    $_SESSION['flash_message_type'] = 'danger';

    if (!$csrfValid) {
        $_SESSION['flash_message'] = 'Your session expired. Refresh and try again.';
    } elseif (!$isDetailsPage) {
        $_SESSION['flash_message'] = 'Moderation actions are only available from question details.';
    } elseif (isset($questionModerationActions[$action])) {
        $questionId = filter_var(
            $_POST['question_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($questionId === false) {
            $_SESSION['flash_message'] = 'Invalid question ID.';
        } else {
            $transition = $questionModerationActions[$action];

            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare(
                    'SELECT id, publication_status
                     FROM questions
                     WHERE id = :id
                     FOR UPDATE'
                );
                $stmt->execute([':id' => $questionId]);
                $question = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$question) {
                    throw new RuntimeException('Question not found.');
                }

                $currentStatus = (string)$question['publication_status'];
                if (!in_array($currentStatus, $transition['current'], true)) {
                    $pdo->rollBack();
                    $_SESSION['flash_message'] = 'The question status changed. Refresh and try again.';
                } else {
                    $update = $pdo->prepare(
                        'UPDATE questions
                         SET publication_status = :next_status
                         WHERE id = :id
                           AND publication_status = :current_status'
                    );
                    $update->execute([
                        ':next_status' => $transition['next'],
                        ':id' => $questionId,
                        ':current_status' => $currentStatus,
                    ]);

                    if ($update->rowCount() !== 1) {
                        throw new RuntimeException('Question status was not updated.');
                    }

                    $adminId = filter_var(
                        $_SESSION['admin_id'] ?? null,
                        FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 1]]
                    );
                    recordModerationEvent(
                        $pdo,
                        'question',
                        (int)$questionId,
                        'ADMIN',
                        $transition['next'],
                        [],
                        $adminId !== false ? (int)$adminId : null,
                        $transition['next']
                    );
                    $pdo->commit();

                    $answerModerationSucceeded = true;
                    $_SESSION['flash_message_type'] = 'success';
                    $_SESSION['flash_message'] = match ($action) {
                        'approve_question' => 'Question approved successfully.',
                        'reject_question' => 'Question rejected successfully.',
                        default => 'Question restored successfully.',
                    };
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Question moderation failed: ' . $exception->getMessage());
                $_SESSION['flash_message'] = 'Unable to save the question decision.';
            }
        }
    } elseif (isset($answerModerationActions[$action])) {
        $answerId = filter_var(
            $_POST['answer_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        $questionId = filter_var(
            $_POST['question_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($answerId === false || $questionId === false) {
            $_SESSION['flash_message'] = 'Invalid answer details.';
        } else {
            $transition = $answerModerationActions[$action];

            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare(
                    'SELECT id, question_id, user_id, publication_status
                     FROM answers
                     WHERE id = :id
                     FOR UPDATE'
                );
                $stmt->execute([':id' => $answerId]);
                $answer = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$answer || (int)$answer['question_id'] !== (int)$questionId) {
                    throw new RuntimeException(
                        'Answer does not belong to the selected question.'
                    );
                }

                $currentStatus = (string)$answer['publication_status'];
                if (!in_array($currentStatus, $transition['current'], true)) {
                    $pdo->rollBack();
                    $_SESSION['flash_message'] = 'The answer status changed. Refresh and try again.';
                } else {
                    $update = $pdo->prepare(
                        'UPDATE answers
                         SET publication_status = :next_status
                         WHERE id = :id
                           AND question_id = :question_id
                           AND publication_status = :current_status'
                    );
                    $update->execute([
                        ':next_status' => $transition['next'],
                        ':id' => $answerId,
                        ':question_id' => $questionId,
                        ':current_status' => $currentStatus,
                    ]);

                    if ($update->rowCount() !== 1) {
                        throw new RuntimeException('Answer status was not updated.');
                    }

                    if ($transition['next'] === 'APPROVED') {
                        $updateQuestion = $pdo->prepare(
                            "UPDATE questions
                             SET status = 'Answered'
                             WHERE id = :question_id
                               AND status = 'Pending'"
                        );
                        $updateQuestion->execute([':question_id' => $questionId]);
                    } else {
                        $updateQuestion = $pdo->prepare(
                            "UPDATE questions
                             SET status = 'Pending'
                             WHERE id = :question_id
                               AND status = 'Answered'
                               AND NOT EXISTS (
                                   SELECT 1
                                   FROM answers
                                   WHERE question_id = :answer_question_id
                                     AND publication_status = 'APPROVED'
                               )"
                        );
                        $updateQuestion->execute([
                            ':question_id' => $questionId,
                            ':answer_question_id' => $questionId,
                        ]);
                    }

                    $adminId = filter_var(
                        $_SESSION['admin_id'] ?? null,
                        FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 1]]
                    );
                    recordModerationEvent(
                        $pdo,
                        'answer',
                        (int)$answerId,
                        'ADMIN',
                        $transition['next'],
                        [],
                        $adminId !== false ? (int)$adminId : null,
                        $transition['next']
                    );
                    synchronizeUserPoints($pdo, (int)$answer['user_id']);
                    $pdo->commit();

                    $_SESSION['flash_message_type'] = 'success';
                    $_SESSION['flash_message'] = match ($action) {
                        'publish_answer' => 'Answer published successfully.',
                        'hide_answer' => 'Answer hidden successfully.',
                        default => 'Answer unhidden successfully.',
                    };
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Answer moderation failed: ' . $exception->getMessage());
                $_SESSION['flash_message'] = 'Unable to save the answer decision.';
            }
        }
    } elseif (in_array($action, ['block_user', 'unblock_user'], true)) {
        $userId = filter_var(
            $_POST['user_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        $recordId = filter_var(
            $_POST['record_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        $questionId = filter_var(
            $_POST['question_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        $recordType = is_string($_POST['record_type'] ?? null)
            ? $_POST['record_type']
            : '';

        if (
            $userId === false ||
            $recordId === false ||
            $questionId === false ||
            !in_array($recordType, ['question', 'answer'], true)
        ) {
            $_SESSION['flash_message'] = 'Invalid user or content details.';
        } else {
            try {
                if ($recordType === 'question') {
                    $ownerStmt = $pdo->prepare(
                        'SELECT user_id
                         FROM questions
                         WHERE id = :record_id'
                    );
                    $ownerStmt->execute([':record_id' => $recordId]);
                    $ownerId = filter_var(
                        $ownerStmt->fetchColumn(),
                        FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 1]]
                    );
                    if ((int)$recordId !== (int)$questionId) {
                        throw new RuntimeException('Question target does not match.');
                    }
                } else {
                    $ownerStmt = $pdo->prepare(
                        'SELECT user_id
                         FROM answers
                         WHERE id = :record_id
                           AND question_id = :question_id'
                    );
                    $ownerStmt->execute([
                        ':record_id' => $recordId,
                        ':question_id' => $questionId,
                    ]);
                    $ownerId = filter_var(
                        $ownerStmt->fetchColumn(),
                        FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 1]]
                    );
                }

                if ($ownerId === false || (int)$ownerId !== (int)$userId) {
                    throw new RuntimeException('The selected user is not the content author.');
                }

                [$updated, $statusMessage] = update_user_restriction(
                    $pdo,
                    (int)$userId,
                    $action === 'block_user'
                );
                $_SESSION['flash_message_type'] = $updated ? 'success' : 'danger';
                $_SESSION['flash_message'] = $updated
                    ? ($action === 'block_user'
                        ? 'User blocked successfully.'
                        : 'User unblocked successfully.')
                    : $statusMessage;
            } catch (Throwable $exception) {
                error_log('Question-answer user status update failed: ' . $exception->getMessage());
                $_SESSION['flash_message'] = 'Unable to update the user account. Please try again.';
            }
        }
    } else {
        $_SESSION['flash_message'] = 'Invalid moderation action.';
    }

    $redirectParams = [];
    $allowedReturnKeys = [
        'search',
        'category',
        'qstatus',
        'publication',
        'ai_review',
        'reports',
        'qpage',
        'per_page',
        'question_id',
        'answer_search',
        'answer_status',
        'answer_report',
        'answer_page',
    ];

    foreach ($allowedReturnKeys as $key) {
        $returnValue = $_POST['return_' . $key] ?? '';
        if (is_scalar($returnValue) && trim((string)$returnValue) !== '') {
            $redirectParams[$key] = (string)$returnValue;
        }
    }

    if ($answerModerationSucceeded) {
        unset($redirectParams['answer_status'], $redirectParams['answer_report']);
        $redirectParams['answer_page'] = '1';
    }

    $redirectUrl = $isDetailsPage
        ? 'question-answer-details.php'
        : 'question-answer-management.php';
    if ($redirectParams) {
        $redirectUrl .= '?' . http_build_query($redirectParams);
    }

    header('Location: ' . $redirectUrl);
    exit;
}

/* =====================================================
   QUESTION FILTERS
===================================================== */

$search = is_string($_GET['search'] ?? null)
    ? trim($_GET['search'])
    : '';

$category = is_string($_GET['category'] ?? null)
    ? trim($_GET['category'])
    : '';

$qstatus = is_string($_GET['qstatus'] ?? null)
    ? trim($_GET['qstatus'])
    : 'All';

$publication = is_string($_GET['publication'] ?? null)
    ? trim($_GET['publication'])
    : 'All';

$aiReview = is_string($_GET['ai_review'] ?? null)
    ? trim($_GET['ai_review'])
    : 'All';

$reportsFilter = is_string($_GET['reports'] ?? null)
    ? trim($_GET['reports'])
    : 'All';

$qpage = validPage($_GET['qpage'] ?? null);
$perPage = 10;

$selectedQuestionId = $isDetailsPage
    ? filter_var(
        $_GET['question_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    )
    : false;

$selectedQuestion = null;

if (!in_array($qstatus, ['All', 'Pending', 'Answered', 'Closed'], true)) {
    $qstatus = 'All';
}

if (!in_array($publication, ['All', 'PENDING', 'APPROVED', 'REJECTED'], true)) {
    $publication = 'All';
}

if (!in_array($aiReview, ['All', 'APPROVED', 'REJECTED', 'REVIEW', 'FAILED', 'NOT_REVIEWED'], true)) {
    $aiReview = 'All';
}

if (!in_array($reportsFilter, ['All', 'Reported', 'Not Reported'], true)) {
    $reportsFilter = 'All';
}

$categoryRows = $pdo->query(
    "SELECT DISTINCT category
     FROM questions
     WHERE category IS NOT NULL AND category <> ''
     ORDER BY category ASC"
)->fetchAll(PDO::FETCH_COLUMN);

$managementCounts = $pdo->query(
    "SELECT
        (SELECT COUNT(*) FROM questions) AS questions_total,
        (SELECT COUNT(*) FROM questions WHERE publication_status = 'PENDING') AS questions_pending,
        (SELECT COUNT(*) FROM answers) AS answers_total,
        (SELECT COUNT(*) FROM answers WHERE publication_status = 'PENDING') AS answers_pending"
)->fetch(PDO::FETCH_ASSOC);

/* =====================================================
   SELECTED QUESTION DETAILS
===================================================== */

if ($isDetailsPage && $selectedQuestionId) {

    $stmt = $pdo->prepare(
        "SELECT
            q.*,
            u.full_name AS author_name,
            u.profile_image AS author_profile_image,
            u.email AS author_email,
            u.status AS author_status,
            u.role AS author_role,
            ai.ai_decision,
            ai.ai_reason,
            ai.ai_confidence,
            ai.relevance_score AS ai_relevance_score,
            ai.category AS ai_category,
            ai.detected_violations,
            ai.model AS ai_model,
            ai.api_status,
            (
                SELECT COUNT(*)
                FROM reported_questions rq
                WHERE rq.question_id = q.id
            ) AS report_count
         FROM questions q
         LEFT JOIN users u ON u.user_id = q.user_id
         LEFT JOIN moderation_events ai ON ai.id = (
             SELECT MAX(me.id)
             FROM moderation_events me
             WHERE me.content_type = 'question'
               AND me.content_id = q.id
               AND me.event_type = 'AI'
         )
         WHERE q.id = :id"
    );

    $stmt->execute([':id' => $selectedQuestionId]);
    $selectedQuestion = $stmt->fetch(PDO::FETCH_ASSOC);
}

if ($isDetailsPage && !$selectedQuestion) {
    $_SESSION['flash_message'] = 'The selected question could not be found.';
    header('Location: question-answer-management.php');
    exit;
}

/* =====================================================
   QUESTION LIST AND PAGINATION
===================================================== */

$questions = [];
$totalQuestions = 0;
$totalQuestionPages = 1;

if (!$isDetailsPage) {
    $where = [];
    $params = [];

    if ($search !== '') {

        $where[] = "(
            q.question_title LIKE :search_title
            OR q.question_description LIKE :search_description
            OR CAST(q.id AS CHAR) LIKE :search_id
            OR u.full_name LIKE :search_author
            OR EXISTS (
                SELECT 1
                FROM answers qa
                WHERE qa.question_id = q.id
                  AND qa.answer_text LIKE :search_answer
            )
        )";

        $keyword = '%' . $search . '%';

        $params[':search_title'] = $keyword;
        $params[':search_description'] = $keyword;
        $params[':search_id'] = $keyword;
        $params[':search_author'] = $keyword;
        $params[':search_answer'] = $keyword;
    }

    if ($category !== '' && in_array($category, $categoryRows, true)) {
        $where[] = 'q.category = :category';
        $params[':category'] = $category;
    }

    if ($qstatus !== 'All') {
        $where[] = 'q.status = :qstatus';
        $params[':qstatus'] = $qstatus;
    }

    if ($publication !== 'All') {
        $where[] = 'q.publication_status = :publication';
        $params[':publication'] = $publication;
    }

    if ($aiReview === 'NOT_REVIEWED') {
        $where[] = 'ai.id IS NULL';
    } elseif ($aiReview !== 'All') {
        $where[] = 'ai.ai_decision = :ai_review';
        $params[':ai_review'] = $aiReview;
    }

    if ($reportsFilter === 'Reported') {

        $where[] = "(
            SELECT COUNT(*)
            FROM reported_questions rq_filter
            WHERE rq_filter.question_id = q.id
        ) > 0";

    } elseif ($reportsFilter === 'Not Reported') {

        $where[] = "(
            SELECT COUNT(*)
            FROM reported_questions rq_filter
            WHERE rq_filter.question_id = q.id
        ) = 0";
    }

    $whereSql = $where
        ? ' WHERE ' . implode(' AND ', $where)
        : '';

    $baseSql = "
        FROM questions q
        LEFT JOIN users u ON u.user_id = q.user_id
        LEFT JOIN moderation_events ai ON ai.id = (
            SELECT MAX(me.id)
            FROM moderation_events me
            WHERE me.content_type = 'question'
              AND me.content_id = q.id
              AND me.event_type = 'AI'
        )
        {$whereSql}
    ";

    $countStmt = $pdo->prepare('SELECT COUNT(*) ' . $baseSql);
    $countStmt->execute($params);

    $totalQuestions = (int)$countStmt->fetchColumn();

    $totalQuestionPages = max(
        1,
        (int)ceil($totalQuestions / $perPage)
    );

    $qpage = min($qpage, $totalQuestionPages);
    $offset = ($qpage - 1) * $perPage;

    $listSql = "
        SELECT
            q.id,
            q.question_title,
            q.question_description,
            q.category,
            q.status,
            q.publication_status,
            q.created_at,
            u.full_name AS author_name,
            ai.ai_decision,
            ai.ai_reason,
            ai.ai_confidence,
            ai.relevance_score AS ai_relevance_score,
            ai.category AS ai_category,
            ai.model AS ai_model,
            ai.api_status,
            (
                SELECT COUNT(*)
                FROM reported_questions rq_list
                WHERE rq_list.question_id = q.id
            ) AS report_count
        {$baseSql}
        ORDER BY q.created_at DESC, q.id DESC
        LIMIT {$perPage} OFFSET {$offset}
    ";

    $listStmt = $pdo->prepare($listSql);
    $listStmt->execute($params);

    $questions = $listStmt->fetchAll(PDO::FETCH_ASSOC);
}

/* =====================================================
   ANSWER FILTERS AND ANSWER LIST
===================================================== */

$answerSearch = is_string($_GET['answer_search'] ?? null)
    ? trim($_GET['answer_search'])
    : '';

$answerStatus = is_string($_GET['answer_status'] ?? null)
    ? trim($_GET['answer_status'])
    : 'All';

$answerReports = is_string($_GET['answer_report'] ?? null)
    ? trim($_GET['answer_report'])
    : 'All';

$answerPage = validPage($_GET['answer_page'] ?? null);

if (!in_array($answerStatus, ['All', 'PENDING', 'APPROVED', 'REJECTED'], true)) {
    $answerStatus = 'All';
}

if (!in_array($answerReports, ['All', 'Reported', 'Not Reported'], true)) {
    $answerReports = 'All';
}

$answers = [];
$totalAnswers = 0;
$totalAnswerPages = 1;

if ($isDetailsPage && $selectedQuestion) {

    $answerWhere = ['a.question_id = :question_id'];

    $answerParams = [
        ':question_id' => (int)$selectedQuestionId
    ];

    if ($answerSearch !== '') {

        $answerWhere[] = "(
            a.answer_text LIKE :answer_search_text
            OR CAST(a.id AS CHAR) LIKE :answer_search_id
            OR u.full_name LIKE :answer_search_author
        )";

        $answerKeyword = '%' . $answerSearch . '%';

        $answerParams[':answer_search_text'] = $answerKeyword;
        $answerParams[':answer_search_id'] = $answerKeyword;
        $answerParams[':answer_search_author'] = $answerKeyword;
    }

    if ($answerStatus !== 'All') {
        $answerWhere[] = 'a.publication_status = :answer_status';
        $answerParams[':answer_status'] = $answerStatus;
    }

    if ($answerReports === 'Reported') {

        $answerWhere[] = "(
            SELECT COUNT(*)
            FROM reported_answers ra_filter
            WHERE ra_filter.answer_id = a.id
        ) > 0";

    } elseif ($answerReports === 'Not Reported') {

        $answerWhere[] = "(
            SELECT COUNT(*)
            FROM reported_answers ra_filter
            WHERE ra_filter.answer_id = a.id
        ) = 0";
    }

    $answerWhereSql = ' WHERE ' . implode(' AND ', $answerWhere);

    $answerCountStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM answers a
         LEFT JOIN users u ON u.user_id = a.user_id
         {$answerWhereSql}"
    );

    $answerCountStmt->execute($answerParams);

    $totalAnswers = (int)$answerCountStmt->fetchColumn();

    $totalAnswerPages = max(
        1,
        (int)ceil($totalAnswers / 10)
    );

    $answerPage = min($answerPage, $totalAnswerPages);
    $answerOffset = ($answerPage - 1) * 10;

    $answerListStmt = $pdo->prepare(
        "SELECT
            a.id,
            a.answer_text,
            a.publication_status,
            a.created_at,
            u.user_id AS author_id,
            u.full_name AS author_name,
            u.profile_image AS author_profile_image,
            u.email AS author_email,
            u.status AS author_status,
            u.role AS author_role,
            ai.ai_decision,
            ai.ai_reason,
            ai.ai_confidence,
            ai.relevance_score AS ai_relevance_score,
            ai.category AS ai_category,
            ai.model AS ai_model,
            ai.api_status,
            (
                SELECT COUNT(*)
                FROM reported_answers ra_list
                WHERE ra_list.answer_id = a.id
            ) AS report_count
         FROM answers a
         LEFT JOIN users u ON u.user_id = a.user_id
         LEFT JOIN moderation_events ai ON ai.id = (
             SELECT MAX(me.id)
             FROM moderation_events me
             WHERE me.content_type = 'answer'
               AND me.content_id = a.id
               AND me.event_type = 'AI'
         )
         {$answerWhereSql}
         ORDER BY a.created_at DESC, a.id DESC
         LIMIT 10 OFFSET {$answerOffset}"
    );

    $answerListStmt->execute($answerParams);

    $answers = $answerListStmt->fetchAll(PDO::FETCH_ASSOC);
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Question &amp; Answer Management | AITAM Slack</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../assets/css/root.css">
    <link rel="stylesheet" href="../assets/css/admin.css">

    <style>
        .qam-page {
            padding: 25px;
            min-height: 100vh;
            background: var(--bg-app);
        }

        .qam-heading {
            display: flex;
            align-items: flex-start;
            gap: 14px;
            margin-bottom: 20px;
        }

        .qam-heading-icon {
            display: grid;
            place-items: center;
            width: 48px;
            height: 48px;
            flex: 0 0 48px;
            border-radius: var(--radius-md);
            background: var(--bg-surface-muted);
            color: var(--color-primary);
            font-size: 1.35rem;
        }

        .qam-heading h2 {
            margin: 0 0 5px;
            color: var(--text-primary);
            font-weight: 700;
        }

        .qam-heading p {
            margin: 0;
            color: var(--text-muted);
        }

        .qam-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 20px;
        }

        .qam-stat-card {
            display: flex;
            align-items: center;
            gap: 14px;
            min-width: 0;
            padding: 18px;
            background: var(--bg-surface);
            border: 1px solid var(--border-default);
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow-sm);
        }

        .qam-stat-icon {
            display: grid;
            place-items: center;
            width: 46px;
            height: 46px;
            flex: 0 0 46px;
            border-radius: var(--radius-md);
            background: var(--bg-surface-muted);
            color: var(--color-primary);
            font-size: 21px;
        }

        .qam-stat-card small {
            display: block;
            color: var(--text-muted);
            font-size: .82rem;
        }

        .qam-stat-card strong {
            display: block;
            color: var(--text-primary);
            font-size: 1.45rem;
            line-height: 1.25;
        }

        .qam-panel {
            background: var(--bg-surface);
            border: 1px solid var(--border-default);
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow-sm);
        }

        .qam-question-panel {
            margin-bottom: 20px;
            overflow: hidden;
        }

        .qam-section-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 18px 20px 0;
        }

        .qam-section-heading h3 {
            margin: 0;
            color: var(--text-primary);
            font-size: 1.05rem;
            font-weight: 700;
        }

        .qam-section-heading p {
            margin: 4px 0 0;
            color: var(--text-muted);
            font-size: .86rem;
        }

        .qam-filter-header {
            padding: 18px 18px 0;
        }

        .qam-filter-header h3 {
            margin: 0 0 4px;
            color: var(--text-primary);
            font-size: 1rem;
            font-weight: 700;
        }

        .qam-filter-header p {
            margin: 0;
            color: var(--text-muted);
            font-size: .86rem;
        }

        .qam-filters {
            display: grid;
            grid-template-columns: repeat(5, minmax(140px, 1fr));
            gap: 14px;
            padding: 18px;
            border-bottom: 1px solid var(--border-default);
        }

        .qam-filter-search {
            grid-column: 1 / -1;
        }

        .qam-filter-field {
            min-width: 0;
        }

        .qam-filter-field label {
            display: block;
            margin: 0 0 6px;
            color: var(--text-secondary);
            font-size: .8rem;
            font-weight: 700;
        }

        .qam-filters input,
        .qam-filters select,
        .answer-filters input,
        .answer-filters select {
            width: 100%;
            height: 42px;
            border: 1px solid var(--border-default);
            border-radius: var(--radius-sm);
            background: var(--bg-surface);
            color: var(--text-primary);
            padding: 8px 10px;
        }

        .qam-filters input:focus,
        .qam-filters select:focus,
        .answer-filters input:focus,
        .answer-filters select:focus {
            border-color: var(--color-primary);
            outline: 3px solid var(--focus-ring);
        }

        .qam-search-wrap {
            display: flex;
            align-items: center;
            gap: 9px;
        }

        .qam-search-wrap input {
            flex: 1;
            min-width: 0;
        }

        .qam-filter-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: end;
            gap: 8px;
        }

        .qam-filter-actions .btn {
            min-height: 42px;
        }

        .qam-table-wrap {
            overflow-x: auto;
        }

        .qam-table {
            width: 100%;
            margin: 0;
        }

        .qam-table th {
            background: var(--bg-surface-muted);
            color: var(--text-primary);
            padding: 13px;
            white-space: nowrap;
            border-bottom: 1px solid var(--border-default);
        }

        .qam-table td {
            padding: 14px 13px;
            vertical-align: middle;
            border-bottom: 1px solid var(--border-default);
            color: var(--text-secondary);
        }

        .qam-table tbody tr.is-selected {
            background: var(--bg-surface-muted);
        }

        .qam-table tbody tr:hover {
            background: var(--bg-surface-muted);
        }

        .qam-title {
            color: var(--text-primary);
            font-weight: 650;
            min-width: 220px;
        }

        .badge-status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: var(--radius-xl);
            font-size: .78rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .badge-status.approved {
            background: var(--bg-surface-muted);
            color: var(--color-success);
        }

        .badge-status.published {
            background: var(--bg-surface-muted);
            color: var(--color-success);
        }

        .badge-status.rejected {
            background: var(--bg-surface-muted);
            color: var(--color-danger);
        }

        .badge-status.hidden {
            background: var(--bg-surface-muted);
            color: var(--color-danger);
        }

        .badge-status.pending {
            background: var(--bg-surface-muted);
            color: var(--color-warning);
        }

        .badge-status.review {
            background: var(--bg-surface-muted);
            color: var(--color-info);
        }

        .badge-status.failed {
            background: var(--bg-surface-muted);
            color: var(--text-secondary);
        }

        .badge-status.not-reviewed {
            background: var(--bg-surface-muted);
            color: var(--text-muted);
        }

        .qam-detail {
            margin-bottom: 20px;
            padding: 22px;
        }

        .qam-detail-head {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 16px;
        }

        .qam-detail h3 {
            margin: 0 0 12px;
            color: var(--text-primary);
        }

        .qam-description {
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            color: var(--text-primary);
        }

        .qam-meta {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 10px;
            margin: 16px 0;
        }

        .qam-meta-item {
            padding: 12px;
            border: 1px solid var(--border-default);
            border-radius: var(--radius-sm);
            background: var(--bg-surface-muted);
            overflow-wrap: anywhere;
        }

        .qam-meta-item small {
            display: block;
            color: var(--text-muted);
            margin-bottom: 3px;
        }

        .qam-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }

        .qam-answer-section {
            padding: 18px;
            margin-bottom: 20px;
        }

        .answer-filters {
            display: grid;
            grid-template-columns: minmax(220px, 1fr) auto;
            gap: 10px;
            margin-bottom: 15px;
        }

        .qam-action-content {
            max-height: 10rem;
            overflow-y: auto;
            padding: 10px;
            border: 1px solid var(--border-default);
            border-radius: var(--radius-sm);
            background: var(--bg-surface-muted);
            color: var(--text-primary);
            white-space: pre-wrap;
            overflow-wrap: anywhere;
        }

        .answer-status-tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin: 14px 0;
        }

        .answer-status-tab {
            display: inline-flex;
            align-items: center;
            min-height: 36px;
            padding: 7px 12px;
            border: 1px solid var(--border-default);
            border-radius: var(--radius-xl);
            background: var(--bg-surface);
            color: var(--text-secondary);
            font-size: .86rem;
            font-weight: 600;
            text-decoration: none;
        }

        .answer-status-tab:hover,
        .answer-status-tab.is-active {
            border-color: var(--color-primary);
            background: var(--bg-surface-muted);
            color: var(--color-primary);
        }

        .qam-answer-filter-header {
            margin: 18px 0 10px;
        }

        .qam-answer-filter-header strong {
            color: var(--text-primary);
        }

        .qam-answer-filter-header span {
            display: block;
            color: var(--text-muted);
            font-size: .84rem;
        }

        .answer-filters .qam-filter-field label {
            display: block;
            margin: 0 0 6px;
            color: var(--text-secondary);
            font-size: .8rem;
            font-weight: 700;
        }

        .qam-page .modal-content {
            overflow: hidden;
            border: 1px solid var(--border-default);
            border-radius: var(--radius-lg);
            background: var(--bg-surface);
            color: var(--text-primary);
        }

        .qam-page .modal-header {
            border-bottom-color: var(--border-default);
        }

        .qam-page .modal-body .text-muted {
            color: var(--text-muted) !important;
        }

        .qam-page .btn-close {
            opacity: .75;
        }

        [data-theme="dark"] .qam-page .btn-close {
            filter: invert(1) grayscale(100%) brightness(200%);
        }

        .answer-card {
            border: 1px solid var(--border-default);
            border-radius: var(--radius-md);
            padding: 16px;
            margin-bottom: 12px;
            background: var(--bg-surface);
        }

        .answer-card-head {
            display: flex;
            justify-content: space-between;
            gap: 12px;
        }

        .answer-author {
            display: flex;
            align-items: center;
            gap: 9px;
        }

        .answer-author img {
            width: 38px;
            height: 38px;
            object-fit: cover;
            border-radius: 50%;
        }

        .answer-text {
            margin: 12px 0;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            color: var(--text-primary);
        }

        .answer-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 8px 16px;
            color: var(--text-muted);
            font-size: .86rem;
        }

        .qam-pagination {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 14px 18px;
        }

        .qam-page-controls {
            display: flex;
            gap: 6px;
            flex-wrap: wrap;
        }

        .qam-empty {
            padding: 38px 20px;
            text-align: center;
            color: var(--text-muted);
        }

        .qam-page .text-muted {
            color: var(--text-muted) !important;
        }

        .report-list {
            max-height: 420px;
            overflow-y: auto;
        }

        .report-person {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 10px 0;
            border-bottom: 1px solid var(--border-default);
        }

        .report-person img {
            width: 46px;
            height: 46px;
            border-radius: 50%;
            object-fit: cover;
        }

        @media (max-width: 1100px) {
            .qam-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .qam-filters {
                grid-template-columns: repeat(3, minmax(140px, 1fr));
            }

            .qam-meta {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 700px) {
            .qam-page {
                padding: 15px;
            }

            .qam-filters,
            .answer-filters {
                grid-template-columns: 1fr;
            }

            .qam-search-wrap {
                align-items: stretch;
                flex-direction: column;
            }

            .qam-stats {
                grid-template-columns: 1fr;
            }

            .qam-filter-search {
                grid-column: auto;
            }

            .qam-detail-head,
            .answer-card-head {
                flex-direction: column;
            }

            .qam-meta {
                grid-template-columns: 1fr;
            }

            .qam-pagination {
                flex-direction: column;
                align-items: flex-start;
            }
        }
    </style>
</head>

<body>

<?php include __DIR__ . '/includes/sidebar.php'; ?>

<div class="main-content">

    <?php include __DIR__ . '/includes/topbar.php'; ?>

    <main class="qam-page">

        <div class="qam-heading">
            <span class="qam-heading-icon" aria-hidden="true">
                <i class="bi bi-chat-square-text"></i>
            </span>
            <div>
                <h2><?= $isDetailsPage ? 'Question Details' : 'Question &amp; Answer Management' ?></h2>
                <p><?= $isDetailsPage ? 'Review this question and its related answers.' : 'Review and manage questions and answers from the community.' ?></p>
            </div>
        </div>

        <section class="qam-stats" aria-label="Question and answer totals">
            <div class="qam-stat-card">
                <span class="qam-stat-icon"><i class="bi bi-chat-square-text"></i></span>
                <div><small>Total Questions</small><strong><?= e(number_format((int)$managementCounts['questions_total'])) ?></strong></div>
            </div>
            <div class="qam-stat-card">
                <span class="qam-stat-icon"><i class="bi bi-hourglass-split"></i></span>
                <div><small>Questions Pending</small><strong><?= e(number_format((int)$managementCounts['questions_pending'])) ?></strong></div>
            </div>
            <div class="qam-stat-card">
                <span class="qam-stat-icon"><i class="bi bi-chat-left-text"></i></span>
                <div><small>Total Answers</small><strong><?= e(number_format((int)$managementCounts['answers_total'])) ?></strong></div>
            </div>
            <div class="qam-stat-card">
                <span class="qam-stat-icon"><i class="bi bi-hourglass-split"></i></span>
                <div><small>Answers Pending</small><strong><?= e(number_format((int)$managementCounts['answers_pending'])) ?></strong></div>
            </div>
        </section>

        <?php if ($isDetailsPage && $selectedQuestion): ?>

            <?php
                $backParams = [
                    'search' => $search,
                    'category' => $category,
                    'qstatus' => $qstatus,
                    'publication' => $publication,
                    'ai_review' => $aiReview,
                    'reports' => $reportsFilter,
                    'qpage' => $qpage,
                ];

                $backParams = array_filter(
                    $backParams,
                    static fn($value) => $value !== '' && $value !== 'All'
                );

                $backUrl = 'question-answer-management.php' .
                    ($backParams ? '?' . http_build_query($backParams) : '');

                $questionAi = aiReviewStatus($selectedQuestion);
                $publicationLabel = publicationStatusLabel($selectedQuestion['publication_status']);
                $questionActionKey = [
                    'PENDING' => 'approve_question',
                    'APPROVED' => 'reject_question',
                    'REJECTED' => 'restore_question',
                ][$selectedQuestion['publication_status']] ?? null;
                $questionAction = $questionActionKey
                    ? $questionModerationActions[$questionActionKey]
                    : null;
                $questionAuthorId = filter_var(
                    $selectedQuestion['user_id'] ?? null,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                $questionAuthorStatus = (string)($selectedQuestion['author_status'] ?? '');
                $questionAuthorEmail = (string)($selectedQuestion['author_email'] ?? '');
                $questionAuthorIsPrivileged =
                    ($selectedQuestion['author_role'] ?? '') === 'admin' ||
                    (
                        $questionAuthorEmail !== '' &&
                        strcasecmp(
                            $questionAuthorEmail,
                            (string)($_SESSION['admin_email'] ?? '')
                        ) === 0
                    );
                $canChangeQuestionAuthor =
                    $questionAuthorId !== false &&
                    in_array($questionAuthorStatus, ['active', 'blocked'], true) &&
                    !$questionAuthorIsPrivileged;
            ?>

            <!-- SELECTED QUESTION DETAILS -->

            <div class="qam-panel qam-detail">

                <div class="qam-detail-head">

                    <div>
                        <a class="btn btn-outline-secondary btn-sm mb-3" href="<?= e($backUrl) ?>">
                            <i class="bi bi-arrow-left"></i> Back to Questions
                        </a>

                        <h3><?= e($selectedQuestion['question_title']) ?></h3>
                    </div>

                    <div class="qam-actions">
                        <?php if ($questionAction): ?>
                            <button
                                type="button"
                                class="btn <?= $questionActionKey === 'reject_question' ? 'btn-danger' : 'btn-success' ?> btn-sm qam-confirm-action"
                                data-action="<?= e($questionActionKey) ?>"
                                data-action-label="<?= e($questionAction['label'] . ' Question') ?>"
                                data-subject="<?= e('Question #' . $selectedQuestion['id']) ?>"
                                data-content="<?= e($selectedQuestion['question_title']) ?>"
                                data-detail="<?= e($selectedQuestion['question_description']) ?>"
                                data-question-id="<?= e($selectedQuestion['id']) ?>"
                            >
                                <i class="bi bi-shield-check"></i> <?= e($questionAction['label']) ?>
                            </button>
                        <?php endif; ?>

                        <button
                            type="button"
                            class="btn btn-outline-primary btn-sm"
                            data-report-type="question"
                            data-report-id="<?= e($selectedQuestion['id']) ?>"
                        >
                            <i class="bi bi-flag"></i>
                            View Reports (<?= e($selectedQuestion['report_count']) ?>)
                        </button>

                    </div>
                </div>

                <p class="qam-description"><?= e($selectedQuestion['question_description']) ?></p>

                <div class="qam-meta">

                    <div class="qam-meta-item">
                        <small>Question ID</small>
                        <strong>#<?= e($selectedQuestion['id']) ?></strong>
                    </div>

                    <div class="qam-meta-item">
                        <small>Category</small>
                        <strong><?= e($selectedQuestion['category'] ?: 'Uncategorized') ?></strong>
                    </div>

                    <div class="qam-meta-item">
                        <small>Author</small>
                        <strong>
                            <?= e($selectedQuestion['author_name'] ?: 'Unknown user') ?>
                            (ID <?= e($selectedQuestion['user_id']) ?>)
                        </strong>
                        <?php if (in_array($questionAuthorStatus, ['active', 'blocked'], true)): ?>
                            <span class="badge-status <?= $questionAuthorStatus === 'blocked' ? 'rejected' : 'approved' ?>">
                                Account <?= e(ucfirst($questionAuthorStatus)) ?>
                            </span>
                            <button
                                type="button"
                                class="btn <?= $questionAuthorStatus === 'blocked' ? 'btn-outline-primary' : 'btn-outline-danger' ?> btn-sm mt-2 qam-confirm-action"
                                data-action="<?= $questionAuthorStatus === 'blocked' ? 'unblock_user' : 'block_user' ?>"
                                data-action-label="<?= $questionAuthorStatus === 'blocked' ? 'Unblock User' : 'Block User' ?>"
                                data-subject="<?= e($selectedQuestion['author_name'] ?: 'Unknown user') ?>"
                                data-content="<?= e('Email: ' . ($questionAuthorEmail ?: 'Unavailable')) ?>"
                                data-detail="<?= e('Current account status: ' . ucfirst($questionAuthorStatus)) ?>"
                                data-user-id="<?= e($questionAuthorId !== false ? $questionAuthorId : '') ?>"
                                data-record-type="question"
                                data-record-id="<?= e($selectedQuestion['id']) ?>"
                                data-question-id="<?= e($selectedQuestion['id']) ?>"
                                <?= $canChangeQuestionAuthor ? '' : 'disabled' ?>
                                title="<?= $canChangeQuestionAuthor ? '' : 'Administrator accounts cannot be changed' ?>"
                            >
                                <?= $questionAuthorStatus === 'blocked' ? 'Unblock User' : 'Block User' ?>
                            </button>
                        <?php else: ?>
                            <span class="text-muted small">Account status unavailable</span>
                        <?php endif; ?>
                    </div>

                    <div class="qam-meta-item">
                        <small>Submitted</small>
                        <strong><?= e($selectedQuestion['created_at']) ?></strong>
                    </div>

                    <div class="qam-meta-item">
                        <small>Question Status</small>
                        <strong><?= e($selectedQuestion['status']) ?></strong>
                    </div>

                    <div class="qam-meta-item">
                        <small>Publication Status</small>
                        <span class="badge-status <?= e(strtolower($publicationLabel)) ?>">
                            <?= e($publicationLabel) ?>
                        </span>
                    </div>

                    <div class="qam-meta-item">
                        <small>AI Review</small>
                        <span class="badge-status <?= e(strtolower(str_replace('_', '-', $questionAi))) ?>">
                            <?= e(str_replace('_', ' ', $questionAi)) ?>
                        </span>
                    </div>

                    <div class="qam-meta-item">
                        <small>Report Count</small>
                        <strong><?= e($selectedQuestion['report_count']) ?></strong>
                    </div>

                </div>

            </div>

            <!-- RELATED ANSWERS -->

            <div class="qam-panel qam-answer-section">

                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h4 class="mb-0">Related Answers (<?= e($totalAnswers) ?>)</h4>
                </div>

                <div class="qam-answer-filter-header">
                    <strong>Find and filter answers</strong>
                    <span>These filters only affect answers for this question.</span>
                </div>

                <?php
                    $answerTabs = [
                        ['label' => 'All', 'status' => 'All', 'reports' => 'All'],
                        ['label' => 'Pending', 'status' => 'PENDING', 'reports' => 'All'],
                        ['label' => 'Published', 'status' => 'APPROVED', 'reports' => 'All'],
                        ['label' => 'Hidden', 'status' => 'REJECTED', 'reports' => 'All'],
                        ['label' => 'Reported', 'status' => 'All', 'reports' => 'Reported'],
                        ['label' => 'Not reported', 'status' => 'All', 'reports' => 'Not Reported'],
                    ];
                    $answerTabBase = [
                        'question_id' => $selectedQuestionId,
                        'search' => $search,
                        'category' => $category,
                        'qstatus' => $qstatus,
                        'publication' => $publication,
                        'ai_review' => $aiReview,
                        'reports' => $reportsFilter,
                        'qpage' => $qpage,
                        'answer_search' => $answerSearch,
                    ];
                ?>
                <nav class="answer-status-tabs" aria-label="Filter related answers">
                    <?php foreach ($answerTabs as $tab): ?>
                        <?php
                            $tabParams = array_merge($answerTabBase, [
                                'answer_status' => $tab['status'],
                                'answer_report' => $tab['reports'],
                                'answer_page' => 1,
                            ]);
                            $tabParams = array_filter(
                                $tabParams,
                                static fn($value) => $value !== '' && $value !== 'All'
                            );
                            $isTabActive = $answerStatus === $tab['status']
                                && $answerReports === $tab['reports'];
                        ?>
                        <a
                            class="answer-status-tab <?= $isTabActive ? 'is-active' : '' ?>"
                            href="?<?= e(http_build_query($tabParams)) ?>"
                            <?= $isTabActive ? 'aria-current="page"' : '' ?>
                        ><?= e($tab['label']) ?></a>
                    <?php endforeach; ?>
                </nav>

                <form method="get" id="answerFilterForm" class="answer-filters">

                    <input
                        type="hidden"
                        name="question_id"
                        value="<?= e($selectedQuestionId) ?>"
                    >

                    <?php foreach ([
                        'search', 'category', 'qstatus', 'publication',
                        'ai_review', 'reports', 'qpage'
                    ] as $key): ?>

                        <?php if (isset($_GET[$key]) && trim((string)$_GET[$key]) !== ''): ?>

                            <input
                                type="hidden"
                                name="<?= e($key) ?>"
                                value="<?= e($_GET[$key]) ?>"
                            >

                        <?php endif; ?>

                    <?php endforeach; ?>

                    <input
                        type="hidden"
                        name="answer_page"
                        id="answerPageInput"
                        value="<?= e($answerPage) ?>"
                    >
                    <input type="hidden" name="answer_status" value="<?= e($answerStatus) ?>">
                    <input type="hidden" name="answer_report" value="<?= e($answerReports) ?>">

                    <div class="qam-filter-field">
                        <label for="answerSearch">Search answers</label>
                        <input
                            type="search"
                            id="answerSearch"
                            name="answer_search"
                            value="<?= e($answerSearch) ?>"
                            placeholder="Text, answer ID or author"
                        >
                    </div>

                    <div class="qam-filter-actions">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-search"></i> Apply
                        </button>
                        <?php
                            $answerResetParams = [
                                'question_id' => $selectedQuestionId,
                                'search' => $search,
                                'category' => $category,
                                'qstatus' => $qstatus,
                                'publication' => $publication,
                                'ai_review' => $aiReview,
                                'reports' => $reportsFilter,
                                'qpage' => $qpage,
                                'answer_status' => $answerStatus,
                                'answer_report' => $answerReports,
                                'answer_page' => 1,
                            ];
                            $answerResetParams = array_filter(
                                $answerResetParams,
                                static fn($value) => $value !== '' && $value !== 'All'
                            );
                        ?>
                        <a class="btn btn-outline-secondary" href="?<?= e(http_build_query($answerResetParams)) ?>">
                            <i class="bi bi-arrow-counterclockwise"></i> Clear answer filters
                        </a>
                    </div>

                </form>

                <?php if (!$answers): ?>

                    <div class="qam-empty">
                        <i class="bi bi-chat-square-text fs-3 d-block mb-2"></i>
                        No answers match the active filters.
                    </div>

                <?php else: ?>

                    <?php foreach ($answers as $answer): ?>

                        <?php
                            $answerAi = aiReviewStatus($answer);
                            $answerPublicationLabel = publicationStatusLabel($answer['publication_status']);
                            $answerActionKeys = [
                                'APPROVED' => ['hide_answer'],
                                'PENDING' => ['publish_answer', 'hide_answer'],
                                'REJECTED' => ['unhide_answer'],
                            ][$answer['publication_status']] ?? [];
                            $answerAuthorId = filter_var(
                                $answer['author_id'] ?? null,
                                FILTER_VALIDATE_INT,
                                ['options' => ['min_range' => 1]]
                            );
                            $answerAuthorStatus = (string)($answer['author_status'] ?? '');
                            $answerAuthorEmail = (string)($answer['author_email'] ?? '');
                            $answerAuthorIsPrivileged =
                                ($answer['author_role'] ?? '') === 'admin' ||
                                (
                                    $answerAuthorEmail !== '' &&
                                    strcasecmp(
                                        $answerAuthorEmail,
                                        (string)($_SESSION['admin_email'] ?? '')
                                    ) === 0
                                );
                            $canChangeAnswerAuthor =
                                $answerAuthorId !== false &&
                                in_array($answerAuthorStatus, ['active', 'blocked'], true) &&
                                !$answerAuthorIsPrivileged;
                        ?>

                        <article class="answer-card">

                            <div class="answer-card-head">

                                <div class="answer-author">

                                    <img
                                        src="<?= e(avatarUrl($answer['author_profile_image'])) ?>"
                                        alt=""
                                    >

                                    <div>
                                        <strong>
                                            <?= e($answer['author_name'] ?: 'Unknown user') ?>
                                        </strong>

                                        <div class="text-muted small">
                                            User ID <?= e($answer['author_id'] ?: 'N/A') ?>
                                            · Answer #<?= e($answer['id']) ?>
                                            <?php if (in_array($answerAuthorStatus, ['active', 'blocked'], true)): ?>
                                                · Account <?= e(ucfirst($answerAuthorStatus)) ?>
                                            <?php else: ?>
                                                · Account status unavailable
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                </div>

                                <div class="qam-actions">
                                    <?php foreach ($answerActionKeys as $answerActionKey): ?>
                                        <?php $answerAction = $answerModerationActions[$answerActionKey]; ?>
                                        <button
                                            type="button"
                                            class="btn <?= $answerActionKey === 'hide_answer' ? 'btn-danger' : ($answerActionKey === 'unhide_answer' ? 'btn-outline-primary' : 'btn-success') ?> btn-sm qam-confirm-action"
                                            data-action="<?= e($answerActionKey) ?>"
                                            data-action-label="<?= e($answerAction['label'] . ' Answer') ?>"
                                            data-subject="<?= e('Answer #' . $answer['id']) ?>"
                                            data-content="<?= e($answer['answer_text']) ?>"
                                            data-detail="<?= e('Question: ' . $selectedQuestion['question_title'] . ' · Current status: ' . $answerPublicationLabel) ?>"
                                            data-answer-id="<?= e($answer['id']) ?>"
                                            data-question-id="<?= e($selectedQuestionId) ?>"
                                        >
                                            <?= e($answerAction['label']) ?>
                                        </button>
                                    <?php endforeach; ?>

                                    <?php if (in_array($answerAuthorStatus, ['active', 'blocked'], true)): ?>
                                        <button
                                            type="button"
                                            class="btn <?= $answerAuthorStatus === 'blocked' ? 'btn-outline-primary' : 'btn-outline-danger' ?> btn-sm qam-confirm-action"
                                            data-action="<?= $answerAuthorStatus === 'blocked' ? 'unblock_user' : 'block_user' ?>"
                                            data-action-label="<?= $answerAuthorStatus === 'blocked' ? 'Unblock User' : 'Block User' ?>"
                                            data-subject="<?= e($answer['author_name'] ?: 'Unknown user') ?>"
                                            data-content="<?= e('Email: ' . ($answerAuthorEmail ?: 'Unavailable')) ?>"
                                            data-detail="<?= e('Current account status: ' . ucfirst($answerAuthorStatus)) ?>"
                                            data-user-id="<?= e($answerAuthorId !== false ? $answerAuthorId : '') ?>"
                                            data-record-type="answer"
                                            data-record-id="<?= e($answer['id']) ?>"
                                            data-question-id="<?= e($selectedQuestionId) ?>"
                                            <?= $canChangeAnswerAuthor ? '' : 'disabled' ?>
                                            title="<?= $canChangeAnswerAuthor ? '' : 'Administrator accounts cannot be changed' ?>"
                                        >
                                            <?= $answerAuthorStatus === 'blocked' ? 'Unblock User' : 'Block User' ?>
                                        </button>
                                    <?php endif; ?>

                                    <!-- ANSWER REPORTS -->

                                    <button
                                        type="button"
                                        class="btn btn-outline-primary btn-sm"
                                        data-report-type="answer"
                                        data-report-id="<?= e($answer['id']) ?>"
                                    >
                                        <i class="bi bi-flag"></i>
                                        View Reports (<?= e($answer['report_count']) ?>)
                                    </button>

                                </div>

                            </div>

                            <p class="answer-text"><?= e($answer['answer_text']) ?></p>

                            <div class="answer-meta">

                                <span>
                                    Submitted: <?= e($answer['created_at']) ?>
                                </span>

                                <span>
                                    Publication:
                                    <span class="badge-status <?= e(strtolower($answerPublicationLabel)) ?>">
                                        <?= e($answerPublicationLabel) ?>
                                    </span>
                                </span>

                                <span>
                                    AI:
                                    <span class="badge-status <?= e(strtolower(str_replace('_', '-', $answerAi))) ?>">
                                        <?= e(str_replace('_', ' ', $answerAi)) ?>
                                    </span>
                                </span>

                                <span>
                                    Reports: <?= e($answer['report_count']) ?>
                                </span>

                            </div>

                        </article>

                    <?php endforeach; ?>

                <?php endif; ?>

                <!-- ANSWER PAGINATION -->

                <?php if ($totalAnswerPages > 1): ?>

                    <div class="qam-pagination">

                        <span>
                            Showing <?= e(count($answers)) ?>
                            of <?= e($totalAnswers) ?> matching answers
                        </span>

                        <div class="qam-page-controls">

                            <?php for ($i = 1; $i <= $totalAnswerPages; $i++): ?>

                                <?php
                                    $answerUrlParams = [
                                        'question_id' => $selectedQuestionId,
                                        'answer_search' => $answerSearch,
                                        'answer_status' => $answerStatus,
                                        'answer_report' => $answerReports,
                                        'answer_page' => $i,
                                        'search' => $search,
                                        'category' => $category,
                                        'qstatus' => $qstatus,
                                        'publication' => $publication,
                                        'ai_review' => $aiReview,
                                        'reports' => $reportsFilter,
                                        'qpage' => $qpage,
                                    ];

                                    $answerUrlParams = array_filter(
                                        $answerUrlParams,
                                        static fn($value) => $value !== '' && $value !== 'All'
                                    );
                                ?>

                                <a
                                    class="btn btn-sm <?= $i === $answerPage ? 'btn-primary' : 'btn-outline-secondary' ?>"
                                    href="?<?= e(http_build_query($answerUrlParams)) ?>"
                                >
                                    <?= e($i) ?>
                                </a>

                            <?php endfor; ?>

                        </div>
                    </div>

                <?php endif; ?>

            </div>

        <?php else: ?>

            <!-- QUESTION FILTERS -->

            <div class="qam-panel">

                <div class="qam-filter-header">
                    <h3>Search and filter questions</h3>
                    <p>Use the labeled controls below. Results update automatically when you pause typing or change a filter.</p>
                </div>

                <form method="get" id="questionFilterForm" class="qam-filters">

                    <input
                        type="hidden"
                        name="qpage"
                        id="questionPageInput"
                        value="<?= e($qpage) ?>"
                    >

                    <div class="qam-filter-field qam-filter-search">
                        <label for="questionSearch">Search questions</label>
                        <div class="qam-search-wrap">
                            <input
                                type="search"
                                id="questionSearch"
                                name="search"
                                value="<?= e($search) ?>"
                                placeholder="Search title, description, question ID, author or answer text"
                            >
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-search"></i> Search
                            </button>
                        </div>
                    </div>

                    <div class="qam-filter-field">
                    <label for="questionCategory">Category</label>
                    <select name="category" id="questionCategory">

                        <option value="">All categories</option>

                        <?php foreach ($categoryRows as $categoryOption): ?>

                            <option
                                value="<?= e($categoryOption) ?>"
                                <?= $category === $categoryOption ? 'selected' : '' ?>
                            >
                                <?= e($categoryOption) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>
                    </div>

                    <div class="qam-filter-field">
                    <label for="questionStatus">Question status</label>
                    <select name="qstatus" id="questionStatus">

                        <?php foreach (['All' => 'All question statuses', 'Pending' => 'Pending', 'Answered' => 'Answered', 'Closed' => 'Closed'] as $option => $label): ?>

                            <option
                                value="<?= e($option) ?>"
                                <?= $qstatus === $option ? 'selected' : '' ?>
                            >
                                <?= e($label) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>
                    </div>

                    <div class="qam-filter-field">
                    <label for="questionPublication">Publication status</label>
                    <select name="publication" id="questionPublication">

                        <?php foreach (['All' => 'All publication statuses', 'PENDING' => 'Pending', 'APPROVED' => 'Published', 'REJECTED' => 'Hidden'] as $option => $label): ?>

                            <option
                                value="<?= e($option) ?>"
                                <?= $publication === $option ? 'selected' : '' ?>
                            >
                                <?= e($label) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>
                    </div>

                    <div class="qam-filter-field">
                    <label for="questionAiReview">AI review</label>
                    <select name="ai_review" id="questionAiReview">

                        <?php foreach (['All' => 'All AI results', 'APPROVED' => 'Approved', 'REJECTED' => 'Rejected', 'REVIEW' => 'Review', 'FAILED' => 'Failed', 'NOT_REVIEWED' => 'Not reviewed'] as $option => $label): ?>

                            <option
                                value="<?= e($option) ?>"
                                <?= $aiReview === $option ? 'selected' : '' ?>
                            >
                                <?= e($label) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>
                    </div>

                    <div class="qam-filter-field">
                    <label for="questionReports">Question reports</label>
                    <select name="reports" id="questionReports">

                        <?php foreach (['All' => 'All questions', 'Reported' => 'Reported only', 'Not Reported' => 'Not reported'] as $option => $label): ?>

                            <option
                                value="<?= e($option) ?>"
                                <?= $reportsFilter === $option ? 'selected' : '' ?>
                            >
                                <?= e($label) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>
                    </div>

                    <div class="qam-filter-actions">
                        <a class="btn btn-outline-secondary" href="question-answer-management.php">
                            <i class="bi bi-arrow-counterclockwise"></i> Clear all filters
                        </a>
                    </div>

                </form>

                <div class="px-3 py-2 text-muted small">
                    <?= e($totalQuestions) ?> matching questions
                </div>

                <?php if (!$questions): ?>

                    <div class="qam-empty">
                        <i class="bi bi-inbox fs-3 d-block mb-2"></i>
                        No questions match the active filters.
                    </div>

                <?php else: ?>

                    <div class="qam-table-wrap">

                        <table class="qam-table">

                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Question</th>
                                    <th>Category</th>
                                    <th>Author</th>
                                    <th>AI Review</th>
                                    <th>Reports</th>
                                    <th>Action</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php foreach ($questions as $question): ?>

                                    <?php
                                        $ai = aiReviewStatus($question);

                                        $viewParams = [
                                            'question_id' => $question['id'],
                                            'search' => $search,
                                            'category' => $category,
                                            'qstatus' => $qstatus,
                                            'publication' => $publication,
                                            'ai_review' => $aiReview,
                                            'reports' => $reportsFilter,
                                            'qpage' => $qpage,
                                        ];

                                        $viewParams = array_filter(
                                            $viewParams,
                                            static fn($value) => $value !== '' && $value !== 'All'
                                        );
                                    ?>

                                    <tr>

                                        <td>#<?= e($question['id']) ?></td>

                                        <td>
                                            <div class="qam-title">
                                                <?= e($question['question_title']) ?>
                                            </div>

                                            <div class="small">
                                                <?= e(publicationStatusLabel($question['publication_status'])) ?>
                                            </div>
                                        </td>

                                        <td>
                                            <?= e($question['category'] ?: 'Uncategorized') ?>
                                        </td>

                                        <td>
                                            <?= e($question['author_name'] ?: 'Unknown user') ?>
                                        </td>

                                        <td>
                                            <span class="badge-status <?= e(strtolower(str_replace('_', '-', $ai))) ?>">
                                                <?= e(str_replace('_', ' ', $ai)) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <strong><?= e($question['report_count']) ?></strong>
                                        </td>

                                        <td>
                                            <a
                                                class="btn btn-primary btn-sm"
                                                href="question-answer-details.php?<?= e(http_build_query($viewParams)) ?>"
                                            >
                                                <i class="bi bi-eye"></i> View
                                            </a>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php endif; ?>

                <!-- QUESTION PAGINATION -->

                <?php if ($totalQuestionPages > 1): ?>

                    <div class="qam-pagination">

                        <span>
                            Page <?= e($qpage) ?>
                            of <?= e($totalQuestionPages) ?>
                        </span>

                        <div class="qam-page-controls">

                            <?php for ($i = 1; $i <= $totalQuestionPages; $i++): ?>

                                <?php $pageUrl = questionParams(['qpage' => $i]); ?>

                                <a
                                    class="btn btn-sm <?= $i === $qpage ? 'btn-primary' : 'btn-outline-secondary' ?>"
                                    href="<?= e($pageUrl) ?>"
                                >
                                    <?= e($i) ?>
                                </a>

                            <?php endfor; ?>

                        </div>

                    </div>

                <?php endif; ?>

            </div>

        <?php endif; ?>

    </main>
</div>

        <div class="modal fade" id="qamActionConfirmModal" tabindex="-1" aria-labelledby="qamActionConfirmTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <form method="post" id="qamActionForm">
                        <div class="modal-header">
                            <h5 class="modal-title" id="qamActionConfirmTitle">Confirm action</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p class="mb-1">Action: <strong id="qamActionLabel"></strong></p>
                            <p class="mb-2"><strong id="qamActionSubject"></strong></p>
                            <div id="qamActionContent" class="qam-action-content"></div>
                            <p id="qamActionDetail" class="small text-muted mt-2 mb-0"></p>
                            <div id="qamActionWarning" class="alert alert-warning mt-3 mb-0"></div>
                        </div>
                        <div class="modal-footer">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="action" id="qamActionInput">
                            <input type="hidden" name="question_id" id="qamQuestionIdInput">
                            <input type="hidden" name="answer_id" id="qamAnswerIdInput">
                            <input type="hidden" name="user_id" id="qamUserIdInput">
                            <input type="hidden" name="record_type" id="qamRecordTypeInput">
                            <input type="hidden" name="record_id" id="qamRecordIdInput">
                            <?php
                                $actionReturnParams = [
                                    'search' => $search,
                                    'category' => $category,
                                    'qstatus' => $qstatus,
                                    'publication' => $publication,
                                    'ai_review' => $aiReview,
                                    'reports' => $reportsFilter,
                                    'qpage' => $qpage,
                                    'question_id' => $isDetailsPage ? $selectedQuestionId : '',
                                    'answer_search' => $answerSearch,
                                    'answer_status' => $answerStatus,
                                    'answer_report' => $answerReports,
                                    'answer_page' => $answerPage,
                                ];
                            ?>
                            <?php foreach ($actionReturnParams as $key => $value): ?>
                                <?php if ($value !== '' && $value !== false && $value !== 'All'): ?>
                                    <input type="hidden" name="return_<?= e($key) ?>" value="<?= e($value) ?>">
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary" id="qamActionConfirmButton">Confirm</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div
            class="modal fade"
            id="qamActionResultModal"
            tabindex="-1"
            aria-labelledby="qamActionResultTitle"
            aria-hidden="true"
            data-open="<?= is_string($notice) && $notice !== '' ? 'true' : 'false' ?>"
        >
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title <?= $noticeType === 'success' ? 'text-success' : 'text-danger' ?>" id="qamActionResultTitle">
                            <?= $noticeType === 'success' ? 'Action completed' : 'Action could not be completed' ?>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body" role="status"><?= e($notice) ?></div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- REPORTS MODAL -->

        <div class="modal fade" id="reportModal" tabindex="-1" aria-hidden="true">

            <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">

                <div class="modal-content">

                    <div class="modal-header">

                        <h5 class="modal-title" id="reportModalTitle">
                            Reports
                        </h5>

                        <button
                            type="button"
                            class="btn-close"
                            data-bs-dismiss="modal"
                        ></button>

                    </div>

                    <div class="modal-body">

                        <div id="reportContext" class="mb-3"></div>

                        <div class="d-flex justify-content-between mb-2">
                            <strong>Reporting students</strong>
                            <span id="reportTotal" class="badge text-bg-secondary">0</span>
                        </div>

                        <div id="reportLoading" class="text-muted">
                            Loading reports...
                        </div>

                        <div id="reportList" class="report-list"></div>

                    </div>

                </div>

            </div>

        </div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js"></script>

<script>
(function () {

    function debounce(fn, delay) {
        let timer;

        return function (...args) {
            clearTimeout(timer);
            timer = setTimeout(() => fn.apply(this, args), delay);
        };
    }

    /* QUESTION FILTERS */

    const questionForm = document.getElementById('questionFilterForm');

    if (questionForm) {

        const submitPageOne = () => {
            const pageInput = document.getElementById('questionPageInput');

            if (pageInput) {
                pageInput.value = '1';
            }

            questionForm.submit();
        };

        questionForm.addEventListener('submit', () => {
            const pageInput = document.getElementById('questionPageInput');

            if (pageInput) {
                pageInput.value = '1';
            }
        });

        const searchInput = questionForm.querySelector('input[type="search"]');

        if (searchInput) {
            searchInput.addEventListener(
                'input',
                debounce(submitPageOne, 300)
            );
        }

        questionForm.querySelectorAll('select').forEach((select) => {
            select.addEventListener('change', submitPageOne);
        });
    }

    /* ANSWER FILTERS */

    const answerForm = document.getElementById('answerFilterForm');

    if (answerForm) {

        const submitAnswerPageOne = () => {
            const pageInput = document.getElementById('answerPageInput');

            if (pageInput) {
                pageInput.value = '1';
            }

            answerForm.submit();
        };

        answerForm.addEventListener('submit', () => {
            const pageInput = document.getElementById('answerPageInput');

            if (pageInput) {
                pageInput.value = '1';
            }
        });

        const searchInput = answerForm.querySelector('input[type="search"]');

        if (searchInput) {
            searchInput.addEventListener(
                'input',
                debounce(submitAnswerPageOne, 300)
            );
        }

        answerForm.querySelectorAll('select').forEach((select) => {
            select.addEventListener('change', submitAnswerPageOne);
        });
    }

    /* HTML ESCAPING */

    const escapeHtml = (value) => String(value ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');

    const actionConfirmElement = document.getElementById('qamActionConfirmModal');
    const actionForm = document.getElementById('qamActionForm');
    const actionConfirmButton = document.getElementById('qamActionConfirmButton');
    const actionWarnings = {
        approve_question: 'Approve this question and change its publication status to APPROVED?',
        reject_question: 'Reject this question and change its publication status to REJECTED?',
        restore_question: 'Restore this question to APPROVED?',
        publish_answer: 'Publish this answer and change its publication status to APPROVED?',
        hide_answer: 'Hide this answer and change its publication status to REJECTED?',
        unhide_answer: 'Unhide this answer and restore it to APPROVED?',
        block_user: 'Block this account and prevent the user from accessing it. Their content will not be deleted.',
        unblock_user: "Unblock this account and restore the user's access.",
    };

    document.querySelectorAll('.qam-confirm-action:not(:disabled)').forEach((button) => {
        button.addEventListener('click', () => {
            const action = button.dataset.action || '';
            const actionLabel = button.dataset.actionLabel || 'Confirm action';
            const elements = actionForm.elements;

            elements.namedItem('action').value = action;
            elements.namedItem('question_id').value = button.dataset.questionId || '';
            elements.namedItem('answer_id').value = button.dataset.answerId || '';
            elements.namedItem('user_id').value = button.dataset.userId || '';
            elements.namedItem('record_type').value = button.dataset.recordType || '';
            elements.namedItem('record_id').value = button.dataset.recordId || '';

            document.getElementById('qamActionConfirmTitle').textContent = `Confirm ${actionLabel}`;
            document.getElementById('qamActionLabel').textContent = actionLabel;
            document.getElementById('qamActionSubject').textContent = button.dataset.subject || '';

            const content = document.getElementById('qamActionContent');
            content.textContent = button.dataset.content || '';
            content.hidden = content.textContent === '';

            const detail = document.getElementById('qamActionDetail');
            detail.textContent = button.dataset.detail || '';
            detail.hidden = detail.textContent === '';

            document.getElementById('qamActionWarning').textContent =
                actionWarnings[action] || 'Confirm this action?';

            actionConfirmButton.textContent = 'Confirm';
            actionConfirmButton.disabled = false;
            actionConfirmButton.classList.toggle(
                'btn-danger',
                ['reject_question', 'hide_answer', 'block_user'].includes(action)
            );
            actionConfirmButton.classList.toggle(
                'btn-success',
                ['approve_question', 'publish_answer'].includes(action)
            );
            actionConfirmButton.classList.toggle(
                'btn-primary',
                !['reject_question', 'hide_answer', 'block_user', 'approve_question', 'publish_answer'].includes(action)
            );

            bootstrap.Modal.getOrCreateInstance(actionConfirmElement).show();
        });
    });

    actionForm.addEventListener('submit', (event) => {
        if (actionConfirmButton.disabled) {
            event.preventDefault();
            return;
        }

        actionConfirmButton.disabled = true;
        actionConfirmButton.textContent = 'Processing...';
    });

    actionConfirmElement.addEventListener('hidden.bs.modal', () => {
        actionConfirmButton.disabled = false;
        actionConfirmButton.textContent = 'Confirm';
    });

    const actionResultElement = document.getElementById('qamActionResultModal');
    if (actionResultElement.dataset.open === 'true') {
        bootstrap.Modal.getOrCreateInstance(actionResultElement).show();
    }

    /* REPORT MODAL */

    document.querySelectorAll('[data-report-type]').forEach((button) => {

        button.addEventListener('click', async () => {

            const type = button.dataset.reportType;
            const id = button.dataset.reportId;

            const modalElement = document.getElementById('reportModal');
            const modal = bootstrap.Modal.getOrCreateInstance(modalElement);

            document.getElementById('reportModalTitle').textContent =
                type === 'question'
                    ? 'Question Reports'
                    : 'Answer Reports';

            document.getElementById('reportContext').textContent = '';
            document.getElementById('reportTotal').textContent = '0';
            document.getElementById('reportLoading').style.display = 'block';
            document.getElementById('reportList').innerHTML = '';

            modal.show();

            try {

                const response = await fetch(
                    `?ajax_reports=${encodeURIComponent(type)}&id=${encodeURIComponent(id)}`,
                    {
                        headers: {
                            'Accept': 'application/json'
                        }
                    }
                );

                const data = await response.json();

                if (!response.ok || !data.success) {
                    throw new Error(
                        data.message || 'Unable to load reports.'
                    );
                }

                if (type === 'question') {

                    document.getElementById('reportContext').innerHTML =
                        `<strong>Question #${escapeHtml(data.context.id)}</strong><br>` +
                        `${escapeHtml(data.context.question_title)}` +
                        (
                            data.context.question_description
                                ? `<div class="small text-muted mt-1">${escapeHtml(data.context.question_description)}</div>`
                                : ''
                        );

                } else {

                    document.getElementById('reportContext').innerHTML =
                        `<strong>Answer #${escapeHtml(data.context.id)}</strong><br>` +
                        `<span class="small">${escapeHtml(data.context.question_title || 'Unknown question')}</span>` +
                        `<div class="small text-muted mt-1">${escapeHtml(data.context.answer_text)}</div>`;
                }

                document.getElementById('reportTotal').textContent =
                    String(data.total);

                document.getElementById('reportLoading').style.display = 'none';

                const list = document.getElementById('reportList');

                if (!data.reports.length) {

                    list.innerHTML =
                        '<div class="text-muted py-3">No student reports found.</div>';

                    return;
                }

                list.innerHTML = data.reports.map((report) => {

                    const image = report.profile_image
                        ? (
                            String(report.profile_image).startsWith('http')
                                ? String(report.profile_image)
                                : `/AITAMslack/${String(report.profile_image).replace(/^\/+/, '')}`
                        )
                        : '/AITAMslack/assets/images/default-avatar.svg';

                    return `
                        <div class="report-person">

                            <img src="${escapeHtml(image)}" alt="">

                            <div>

                                <strong>
                                    ${escapeHtml(report.full_name || 'Unknown student')}
                                </strong>

                                <div class="small text-muted">
                                    Student ID: ${escapeHtml(report.user_id || 'N/A')}
                                </div>

                                <div class="small text-muted">
                                    Reported: ${escapeHtml(report.reported_at)}
                                </div>

                            </div>

                        </div>
                    `;

                }).join('');

            } catch (error) {

                document.getElementById('reportLoading').style.display = 'none';

                document.getElementById('reportList').innerHTML =
                    `<div class="text-danger">${escapeHtml(error.message)}</div>`;
            }

        });
    });

})();
</script>

</body>
</html>
