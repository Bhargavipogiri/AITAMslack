
<?php

require_once __DIR__ . '/includes/auth.php';
require_admin();

require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/ai_helpers.php';
require_once dirname(__DIR__) . '/includes/user-points.php';

/* -------------------------------------------------
   HELPER FUNCTION
------------------------------------------------- */

if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return htmlspecialchars(
            (string)($value ?? ''),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }
}

/* -------------------------------------------------
   SEARCH, CATEGORY AND STATUS FILTERS
------------------------------------------------- */

$search = is_string($_GET['search'] ?? null)
    ? trim($_GET['search'])
    : '';

$category = is_string($_GET['category'] ?? null)
    ? trim($_GET['category'])
    : '';

$allowedStatuses = ['PENDING', 'APPROVED', 'REJECTED'];

$status = is_string($_GET['status'] ?? null)
    ? trim($_GET['status'])
    : 'PENDING';

$status = $status === '' || in_array($status, $allowedStatuses, true)
    ? $status
    : 'PENDING';

$page = filter_var($_GET['page'] ?? null, FILTER_VALIDATE_INT);
$page = ($page && $page > 0) ? $page : 1;

$allowedPageSizes = [10, 25, 50, 100];
$requestedPageSize = filter_var(
    $_GET['per_page'] ?? null,
    FILTER_VALIDATE_INT
);
$perPage = in_array($requestedPageSize, $allowedPageSizes, true)
    ? $requestedPageSize
    : 10;

/* -------------------------------------------------
   CSRF AND FLASH MESSAGE
------------------------------------------------- */

$csrfToken = admin_csrf_token();

$message = $_SESSION['flash_message'] ?? '';
$message = is_string($message) ? $message : '';

unset($_SESSION['flash_message']);
require_once __DIR__ . '/includes/user-restrictions.php';

/* -------------------------------------------------
   FETCH CATEGORIES
------------------------------------------------- */

$categoryStmt = $pdo->query(
    "SELECT DISTINCT category
     FROM questions
     WHERE category IS NOT NULL
       AND category <> ''
     ORDER BY category ASC"
);

$categories = $categoryStmt->fetchAll(PDO::FETCH_COLUMN);

if (!in_array($category, $categories, true)) {
    $category = '';
}

/* -------------------------------------------------
   HANDLE PUBLISH / HIDE ACTION
------------------------------------------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $answerId = filter_var(
        $_POST['answer_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    $action = is_string($_POST['action'] ?? null)
        ? $_POST['action']
        : '';

    $csrfValue = is_string($_POST['csrf_token'] ?? null)
        ? $_POST['csrf_token']
        : null;

    if (!admin_csrf_verify($csrfValue)) {

        $_SESSION['flash_message'] =
            'Your session expired. Refresh and try again.';

    } elseif (in_array($action, ['restrict_user', 'unrestrict_user'], true)) {

        if ($answerId === false) {
            $_SESSION['flash_message'] = 'Invalid answer ID.';
        } else {
            try {
                $restrictionResult = update_user_restriction_from_record(
                    $pdo,
                    'answer',
                    (int)$answerId,
                    $action === 'restrict_user'
                );
                $_SESSION['flash_message'] = $restrictionResult[1];
            } catch (PDOException $exception) {
                error_log('Answer-page user status update failed: ' . $exception->getMessage());
                $_SESSION['flash_message'] =
                    'Unable to update the user account. Please try again.';
            }
        }

    } elseif (
        $answerId === false ||
        !in_array($action, ['approve', 'reject'], true)
    ) {

        $_SESSION['flash_message'] =
            'Invalid answer review details.';

    } else {

        $answerStatus = $action === 'approve'
            ? 'APPROVED'
            : 'REJECTED';

        $publicationStatus = $answerStatus;

        try {

            $pdo->beginTransaction();

            /* FETCH ANSWER */

            $lookup = $pdo->prepare(
                'SELECT question_id, user_id, publication_status
                 FROM answers
                 WHERE id = :id
                 FOR UPDATE'
            );

            $lookup->execute([
                ':id' => $answerId
            ]);

            $answerDetails = $lookup->fetch(PDO::FETCH_ASSOC);

            if (!$answerDetails) {
                throw new RuntimeException('Answer not found.');
            }

            $questionId = (int)$answerDetails['question_id'];

            $allowedCurrentStatuses = $action === 'approve'
                ? ['PENDING', 'REJECTED']
                : ['PENDING', 'APPROVED'];

            if (!in_array($answerDetails['publication_status'], $allowedCurrentStatuses, true)) {
                $pdo->rollBack();
                $_SESSION['flash_message'] =
                    'The answer status changed. Refresh and try again.';
            } else {
                /* UPDATE ANSWER STATUS */

                $update = $pdo->prepare(
                    'UPDATE answers
                     SET publication_status = :status
                     WHERE id = :id'
                );

                $update->execute([
                    ':status' => $answerStatus,
                    ':id' => $answerId
                ]);

                /* UPDATE RELATED QUESTION STATUS */

                if ($answerStatus === 'APPROVED') {

                    $questionUpdate = $pdo->prepare(
                        "UPDATE questions
                         SET status = 'Answered'
                         WHERE id = :question_id
                           AND status = 'Pending'"
                    );

                    $questionUpdate->execute([
                        ':question_id' => $questionId
                    ]);

                } else {

                    /*
                     * Return the question to Pending only when
                     * no other published answers exist.
                     *
                     * Closed questions remain Closed.
                     */

                    $questionUpdate = $pdo->prepare(
                        "UPDATE questions
                         SET status = 'Pending'
                         WHERE id = :question_id
                           AND status = 'Answered'
                           AND NOT EXISTS (
                               SELECT 1
                               FROM answers
                               WHERE question_id = :question_id
                                 AND publication_status = 'APPROVED'
                           )"
                    );

                    $questionUpdate->execute([
                        ':question_id' => $questionId
                    ]);
                }

                /* RECORD ADMIN MODERATION EVENT */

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
                    $publicationStatus,
                    [],
                    $adminId !== false ? (int)$adminId : null,
                    $publicationStatus
                );

                synchronizeUserPoints($pdo, (int)$answerDetails['user_id']);

                $pdo->commit();

                $_SESSION['flash_message'] = $action === 'reject'
                    ? 'Answer hidden successfully.'
                    : ($answerDetails['publication_status'] === 'REJECTED'
                        ? 'Answer unhidden successfully.'
                        : 'Answer published successfully.');
            }

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                'Answer review update failed: ' .
                get_class($exception) .
                ' (' . $exception->getCode() . ')'
            );

            $_SESSION['flash_message'] =
                'Unable to save the answer review decision.';
        }
    }

    /* REDIRECT WITH FILTERS */

    $redirectParams = [];

    if ($search !== '') {
        $redirectParams['search'] = $search;
    }

    if ($category !== '') {
        $redirectParams['category'] = $category;
    }

    $redirectParams['status'] = in_array($action, ['approve', 'reject'], true)
        ? ''
        : $status;
    if ($perPage !== 10) {
        $redirectParams['per_page'] = $perPage;
    }

    $redirectUrl = 'answers.php';

    if ($redirectParams !== []) {
        $redirectUrl .= '?' . http_build_query($redirectParams);
    }

    header('Location: ' . $redirectUrl);
    exit;
}

/* -------------------------------------------------
   ANSWER STATISTICS
------------------------------------------------- */

$statsStmt = $pdo->query(
    "SELECT
        COUNT(*) AS total_answers,

        COALESCE(
            SUM(CASE WHEN publication_status = 'APPROVED' THEN 1 ELSE 0 END),
            0
        ) AS published_answers,

        COALESCE(
            SUM(CASE WHEN publication_status = 'PENDING' THEN 1 ELSE 0 END),
            0
        ) AS pending_answers,

        COALESCE(
            SUM(CASE WHEN publication_status = 'REJECTED' THEN 1 ELSE 0 END),
            0
        ) AS hidden_answers

     FROM answers"
);

$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

$totalAnswers = (int)($stats['total_answers'] ?? 0);
$publishedAnswers = (int)($stats['published_answers'] ?? 0);
$pendingAnswers = (int)($stats['pending_answers'] ?? 0);
$hiddenAnswers = (int)($stats['hidden_answers'] ?? 0);

/* -------------------------------------------------
   FETCH ANSWERS
------------------------------------------------- */

$where = [];
$params = [];

/* SEARCH FILTER */

if ($search !== '') {

    $where[] = "(
        a.answer_text LIKE :answer
        OR q.question_title LIKE :title
        OR author.full_name LIKE :author
        OR author.email LIKE :email
        OR CAST(a.user_id AS CHAR) LIKE :user_id
        OR CAST(a.id AS CHAR) LIKE :answer_id
    )";

    $searchValue = '%' . $search . '%';

    $params[':answer'] = $searchValue;
    $params[':title'] = $searchValue;
    $params[':author'] = $searchValue;
    $params[':email'] = $searchValue;
    $params[':user_id'] = $searchValue;
    $params[':answer_id'] = $searchValue;
}

/* CATEGORY FILTER */

if ($category !== '') {

    $where[] = 'q.category = :category';

    $params[':category'] = $category;
}

/* STATUS FILTER */

if ($status !== '') {

    $where[] = 'a.publication_status = :status';

    $params[':status'] = $status;
}

$whereSql = $where !== []
    ? 'WHERE ' . implode(' AND ', $where)
    : '';

/* -------------------------------------------------
   ANSWERS QUERY
------------------------------------------------- */

$sql = "
    SELECT
        a.id,
        a.answer_text,
        a.question_id,
        a.user_id,
        a.publication_status,
        a.created_at,

        q.question_title,
        q.question_description,
        q.category,

        author.user_id AS author_user_id,
        author.full_name AS author_name,
        author.email AS author_email,
        author.department AS author_department,
        author.role AS author_role,
        author.status AS author_status,

        ai.ai_decision,
        ai.publication_status AS ai_publication_status,
        ai.ai_reason,
        ai.ai_confidence,
        ai.relevance_score,
        ai.detected_violations,
        ai.model AS ai_model,
        ai.api_status,
        admin_review.admin_decision,
        admin_review.publication_status AS admin_publication_status,
        admin_review.admin_reviewed_at,
        admin_review.admin_reviewer_id,
        validation.result_code AS validation_result,
        validation.reason AS validation_reason,
        validation.category AS validation_category

    FROM answers a

    LEFT JOIN questions q
        ON q.id = a.question_id

    LEFT JOIN users author
        ON author.user_id = a.user_id

    LEFT JOIN moderation_events ai
        ON ai.id = (
            SELECT MAX(me.id)
            FROM moderation_events me
            WHERE me.content_type = 'answer'
              AND me.content_id = a.id
              AND me.event_type = 'AI'
        )

    LEFT JOIN moderation_events admin_review
        ON admin_review.id = (
            SELECT MAX(me.id)
            FROM moderation_events me
            WHERE me.content_type = 'answer'
              AND me.content_id = a.id
              AND me.event_type = 'ADMIN'
        )
    LEFT JOIN qa_validation_results validation
        ON validation.id = (
            SELECT MAX(qvr.id)
            FROM qa_validation_results qvr
            WHERE qvr.content_type = 'answer'
              AND qvr.content_id = a.id
        )

    $whereSql

";

$countSql = 'SELECT COUNT(*) FROM (' . $sql . ') filtered_answers';
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$totalFilteredAnswers = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalFilteredAnswers / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$sql .= "
    ORDER BY a.created_at DESC, a.id DESC
    LIMIT $perPage OFFSET $offset
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$answers = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>AITAM Slack | Answer Management</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <link
        rel="stylesheet"
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
    >

    <link rel="stylesheet" href="../assets/css/root.css">
    <link rel="stylesheet" href="../assets/css/admin.css">
    <link rel="stylesheet" href="../assets/css/answers.css">

    <style>
        .admin-pagination { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:14px; padding:14px 18px; margin:0 0 18px; border:1px solid #e5e7eb; border-radius:0 0 10px 10px; background:#fff; box-shadow:0 4px 12px rgba(15,23,42,.06); }
        .admin-pagination-left, .admin-page-controls, .admin-pagination-size { display:flex; align-items:center; gap:10px; }
        .admin-pagination-left { flex-wrap:wrap; color:#475569; font-size:.9rem; }
        .admin-pagination-size { margin:0; font-weight:600; white-space:nowrap; }
        .admin-pagination-size select { min-width:72px; padding:6px 28px 6px 10px; border:1px solid #cbd5e1; border-radius:6px; background:#fff; color:#1e293b; }
        .admin-pagination-summary { white-space:nowrap; }
        .admin-page-controls { justify-content:flex-end; gap:7px; }
        .admin-pagination-link { display:inline-flex; min-width:40px; min-height:36px; align-items:center; justify-content:center; padding:6px 12px; border:1px solid #dbe2ea; border-radius:6px; background:#fff; color:#334155; font-size:.9rem; font-weight:600; text-decoration:none; }
        .admin-pagination-link:hover { border-color:#94a3b8; color:#0f172a; }
        .admin-pagination-link.is-current { border-color:#2563eb; background:#2563eb; color:#fff; }
        .admin-pagination-link.is-disabled { background:#f8fafc; color:#94a3b8; cursor:not-allowed; opacity:.7; }
        @media (max-width:575.98px) { .admin-pagination { align-items:stretch; padding:12px; } .admin-pagination-left { align-items:flex-start; flex-direction:column; gap:8px; } .admin-pagination-summary { white-space:normal; } .admin-page-controls { justify-content:space-between; } }
    </style>

    <style>
        .user-action-buttons {
            display: flex;
            align-items: center;
            gap: 7px;
        }

        .user-action-buttons button {
            width: 34px;
            height: 34px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 1px solid var(--border-default);
            border-radius: var(--radius-sm);
            background: var(--bg-surface);
            color: var(--color-primary);
            transition: background var(--transition-fast), border-color var(--transition-fast), transform var(--transition-fast);
        }

        .user-action-buttons .restrict-user-btn {
            color: var(--color-danger);
        }

        .user-action-buttons button:hover:not(:disabled) {
            border-color: var(--border-strong);
            background: var(--bg-surface-muted);
            transform: translateY(-1px);
        }

        .user-action-buttons button:disabled {
            cursor: not-allowed;
            opacity: 0.55;
        }

        #userDetailsModal .modal-content,
        #userRestrictionModal .modal-content {
            overflow: hidden;
            border: 1px solid var(--border-default);
            border-radius: var(--radius-lg);
            background: #fff;
            box-shadow: var(--shadow-lg);
        }

        #userDetailsModal .modal-header,
        #userRestrictionModal .modal-header {
            padding: 22px 24px 16px;
            border-bottom: 1px solid var(--border-default);
        }

        #userDetailsModal .modal-title,
        #userRestrictionModal .modal-title {
            color: var(--text-primary);
            font-size: 19px;
            font-weight: 700;
        }

        #userDetailsModal .modal-body,
        #userRestrictionModal .modal-body {
            padding: 20px 24px 24px;
            color: var(--text-secondary);
        }

        .user-detail-row {
            display: flex;
            justify-content: space-between;
            gap: 18px;
            padding: 11px 0;
            border-bottom: 1px solid var(--border-default);
        }

        .user-detail-row:first-child {
            padding-top: 0;
        }

        .user-detail-row:last-child {
            padding-bottom: 0;
            border-bottom: 0;
        }

        .user-detail-row strong {
            color: var(--text-primary);
            font-weight: 650;
        }

        .user-detail-row span {
            text-align: right;
            overflow-wrap: anywhere;
        }

        #userRestrictionModal .modal-footer {
            padding: 16px 24px 22px;
            border-top: 0;
        }

        @media (max-width: 575.98px) {
            #userDetailsModal .modal-header,
            #userRestrictionModal .modal-header {
                padding: 18px 18px 14px;
            }

            #userDetailsModal .modal-body,
            #userRestrictionModal .modal-body {
                padding: 18px;
            }

            #userRestrictionModal .modal-footer {
                padding: 12px 18px 18px;
            }
        }
    </style>

</head>

<body>

    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">

        <?php include 'includes/topbar.php'; ?>

        <main class="page-content answers-page">

            <div class="page-heading">

                <h2>Answer Management</h2>

                <p>Review and manage submitted answers.</p>

            </div>

            <!-- FLASH MESSAGE -->

            <?php if ($message !== ''): ?>

                <div class="alert alert-info alert-dismissible fade show" role="alert">

                    <?= e($message) ?>

                    <button
                        type="button"
                        class="btn-close"
                        data-bs-dismiss="alert"
                        aria-label="Close"
                    ></button>

                </div>

            <?php endif; ?>

            <!-- STATISTICS -->

            <div class="answer-stats">

                <div class="answer-card">

                    <div class="answer-icon total-icon">
                        <i class="bi bi-chat-left-text"></i>
                    </div>

                    <div class="answer-details">

                        <p>Total Answers</p>

                        <h3><?= e($totalAnswers) ?></h3>

                    </div>

                </div>

                <div class="answer-card">

                    <div class="answer-icon published-icon">
                        <i class="bi bi-check-circle"></i>
                    </div>

                    <div class="answer-details">

                        <p>Published Answers</p>

                        <h3><?= e($publishedAnswers) ?></h3>

                    </div>

                </div>

                <div class="answer-card">

                    <div class="answer-icon pending-icon">
                        <i class="bi bi-hourglass-split"></i>
                    </div>

                    <div class="answer-details">

                        <p>Pending Answers</p>

                        <h3><?= e($pendingAnswers) ?></h3>

                    </div>

                </div>

                <div class="answer-card">

                    <div class="answer-icon hidden-icon">
                        <i class="bi bi-eye-slash"></i>
                    </div>

                    <div class="answer-details">

                        <p>Hidden Answers</p>

                        <h3><?= e($hiddenAnswers) ?></h3>

                    </div>

                </div>

            </div>

            <!-- ANSWERS TABLE PANEL -->

            <div class="answers-panel">

                <div class="panel-heading">

                    <h4>Answers</h4>

                    <p>
                        Review the original question and the AI moderation
                        details before deciding.
                    </p>

                </div>

                <!-- SEARCH AND FILTER -->

                <form method="GET" class="answer-filters">
                    <input type="hidden" name="per_page" value="<?= e($perPage) ?>">

                    <div class="search-box">

                        <i class="bi bi-search"></i>

                        <input
                            type="text"
                            name="search"
                            placeholder="Search answers, questions or users..."
                            value="<?= e($search) ?>"
                        >

                    </div>

                    <select name="category">

                        <option value="">All Categories</option>

                        <?php foreach ($categories as $cat): ?>

                            <option
                                value="<?= e($cat) ?>"
                                <?= $category === $cat ? 'selected' : '' ?>
                            >
                                <?= e($cat) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                    <select name="status">

                        <option value="">All Statuses</option>

                        <?php foreach ($allowedStatuses as $item): ?>

                            <option
                                value="<?= e($item) ?>"
                                <?= $status === $item ? 'selected' : '' ?>
                            >
                                <?= e($item) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                    <button type="submit" class="filter-btn">

                        <i class="bi bi-funnel"></i>

                        Filter

                    </button>

                    <a href="answers.php" class="reset-btn">
                        Reset
                    </a>

                </form>

                <!-- ANSWERS TABLE -->

                <div class="table-responsive">

                    <table class="table answers-table">

                        <thead>

                            <tr>

                                <th>Answer ID</th>
                                <th>Answer Content</th>
                                <th>Question</th>
                                <th>Author</th>
                                <th>Status</th>
                                <th>Submitted Date</th>
                                <th>User Actions</th>
                                <th>Manage</th>

                            </tr>

                        </thead>

                        <tbody>

                            <?php if (!empty($answers)): ?>

                                <?php foreach ($answers as $answer): ?>

                                    <tr>

                                        <td>
                                            #<?= e($answer['id']) ?>
                                        </td>

                                        <td class="answer-content">

                                            <?= e($answer['answer_text']) ?>

                                            <details>

                                                <summary>AI review details</summary>

                                                <p>
                                                    Decision:
                                                    <?= e($answer['ai_decision'] ?? 'Not available') ?>
                                                </p>

                                                <p>
                                                    AI Publication:
                                                    <?= e($answer['ai_publication_status'] ?? 'Not available') ?>
                                                </p>

                                                <p>
                                                    API:
                                                    <?= e($answer['api_status'] ?? 'Not checked') ?>
                                                </p>

                                                <?php if (!empty($answer['ai_reason'])): ?>

                                                    <p>
                                                        <?= e($answer['ai_reason']) ?>
                                                    </p>

                                                <?php endif; ?>

                                                <?php if ($answer['ai_confidence'] !== null): ?>

                                                    <p>
                                                        Confidence:
                                                        <?= e($answer['ai_confidence']) ?>
                                                    </p>

                                                <?php endif; ?>

                                                <?php if ($answer['relevance_score'] !== null): ?>

                                                    <p>
                                                        Relevance:
                                                        <?= e($answer['relevance_score']) ?>
                                                    </p>

                                                <?php endif; ?>

                                                <?php if (!empty($answer['ai_model'])): ?>

                                                    <p>
                                                        Model:
                                                        <?= e($answer['ai_model']) ?>
                                                    </p>

                                                <?php endif; ?>

                                                <?php if (!empty($answer['validation_result'])): ?>

                                                    <hr>
                                                    <p>
                                                        College validation:
                                                        <?= e($answer['validation_result']) ?>
                                                    </p>
                                                    <p>
                                                        Topic:
                                                        <?= e($answer['validation_category']) ?>
                                                    </p>
                                                    <p>
                                                        <?= e($answer['validation_reason']) ?>
                                                    </p>

                                                <?php endif; ?>

                                                <?php if (!empty($answer['detected_violations'])): ?>

                                                    <p>
                                                        Flags:
                                                        <?= e($answer['detected_violations']) ?>
                                                    </p>

                                                <?php endif; ?>

                                            </details>

                                            <?php if (!empty($answer['admin_decision'])): ?>

                                                <details>

                                                    <summary>Admin review details</summary>

                                                    <p>
                                                        Decision:
                                                        <?= e($answer['admin_decision']) ?>
                                                    </p>

                                                    <p>
                                                        Publication:
                                                        <?= e($answer['admin_publication_status'] ?? '') ?>
                                                    </p>

                                                    <p>
                                                        Reviewer ID:
                                                        <?= e($answer['admin_reviewer_id'] ?? '') ?>
                                                    </p>

                                                    <p>
                                                        Reviewed:
                                                        <?= e($answer['admin_reviewed_at'] ?? '') ?>
                                                    </p>

                                                </details>

                                            <?php endif; ?>

                                        </td>

                                        <td>

                                            <strong>
                                                <?= e($answer['question_title'] ?? 'Question unavailable') ?>
                                            </strong>

                                            <?php if (!empty($answer['category'])): ?>

                                                <div class="small text-muted">
                                                    <?= e($answer['category']) ?>
                                                </div>

                                            <?php endif; ?>

                                            <?php if (!empty($answer['question_description'])): ?>

                                                <details>

                                                    <summary>Question context</summary>

                                                    <p>
                                                        <?= e($answer['question_description']) ?>
                                                    </p>

                                                </details>

                                            <?php endif; ?>

                                        </td>

                                        <td>

                                            <?= e(
                                                $answer['author_name']
                                                ?: 'User #' . $answer['user_id']
                                            ) ?>

                                            <div class="small text-muted">
                                                <?= e($answer['author_email'] ?? '') ?>
                                            </div>

                                            <div class="small text-muted">

                                                <?= e($answer['author_department'] ?? '') ?>

                                                <?= !empty($answer['author_role'])
                                                    ? ' · ' . e($answer['author_role'])
                                                    : '' ?>

                                            </div>

                                        </td>

                                        <td>

                                            <span class="status-badge <?= e(strtolower($answer['publication_status'])) ?>">

                                                <?= e($answer['publication_status']) ?>

                                            </span>

                                        </td>

                                        <td>

                                            <?php if (!empty($answer['created_at'])): ?>

                                                <?= e(
                                                    date(
                                                        'd M Y, h:i A',
                                                        strtotime($answer['created_at'])
                                                    )
                                                ) ?>

                                            <?php else: ?>

                                                Not available

                                            <?php endif; ?>

                                        </td>

                                        <td>

                                            <?php if (!empty($answer['author_user_id'])): ?>
                                                <div class="user-action-buttons">
                                                    <button
                                                        type="button"
                                                        class="user-details-trigger"
                                                        title="View User Details"
                                                        aria-label="View user details"
                                                        data-name="<?= e($answer['author_name']) ?>"
                                                        data-email="<?= e($answer['author_email']) ?>"
                                                        data-role="<?= e($answer['author_role']) ?>"
                                                        data-department="<?= e($answer['author_department']) ?>"
                                                        data-phone="Not available"
                                                        data-user-id="<?= e($answer['author_user_id']) ?>"
                                                        data-status="<?= e($answer['author_status']) ?>"
                                                    >
                                                        <i class="bi bi-eye"></i>
                                                    </button>
                                                    <button
                                                        type="button"
                                                        class="restrict-user-btn"
                                                        title="<?= $answer['author_status'] === 'blocked' ? 'Unblock User' : ($answer['author_status'] !== 'active' ? 'User status cannot be changed' : ($answer['author_role'] === 'admin' ? 'Administrator accounts cannot be restricted' : 'Restrict User')) ?>"
                                                        aria-label="<?= $answer['author_status'] === 'blocked' ? 'Unblock User' : ($answer['author_status'] !== 'active' ? 'User status cannot be changed' : ($answer['author_role'] === 'admin' ? 'Administrator account restriction unavailable' : 'Restrict User')) ?>"
                                                        data-answer-id="<?= e($answer['id']) ?>"
                                                        data-name="<?= e($answer['author_name']) ?>"
                                                        data-email="<?= e($answer['author_email']) ?>"
                                                        data-status="<?= e($answer['author_status']) ?>"
                                                        <?= !in_array($answer['author_status'], ['active', 'blocked'], true) || $answer['author_role'] === 'admin' || strcasecmp((string)$answer['author_email'], (string)($_SESSION['admin_email'] ?? '')) === 0 ? 'disabled' : '' ?>
                                                    >
                                                        <i class="bi <?= $answer['author_status'] === 'blocked' ? 'bi-person-check' : 'bi-person-slash' ?>"></i>
                                                    </button>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-muted">Unavailable</span>
                                            <?php endif; ?>

                                        </td>

                                        <td>

                                            <div class="answer-actions">
                                                <?php if ($answer['publication_status'] === 'PENDING'): ?>
                                                    <button
                                                        type="button"
                                                        class="btn btn-sm btn-success answer-moderation-trigger"
                                                        data-action="approve"
                                                        data-operation="publish"
                                                        data-answer-id="<?= e($answer['id']) ?>"
                                                        data-answer-label="Answer #<?= e($answer['id']) ?>"
                                                    >
                                                        Publish
                                                    </button>
                                                <?php endif; ?>

                                                <?php if (in_array($answer['publication_status'], ['PENDING', 'APPROVED'], true)): ?>
                                                    <button
                                                        type="button"
                                                        class="btn btn-sm btn-outline-danger answer-moderation-trigger"
                                                        data-action="reject"
                                                        data-operation="hide"
                                                        data-answer-id="<?= e($answer['id']) ?>"
                                                        data-answer-label="Answer #<?= e($answer['id']) ?>"
                                                    >
                                                        Hide
                                                    </button>
                                                <?php elseif ($answer['publication_status'] === 'REJECTED'): ?>
                                                    <button
                                                        type="button"
                                                        class="btn btn-sm btn-outline-primary answer-moderation-trigger"
                                                        data-action="approve"
                                                        data-operation="unhide"
                                                        data-answer-id="<?= e($answer['id']) ?>"
                                                        data-answer-label="Answer #<?= e($answer['id']) ?>"
                                                    >
                                                        Unhide
                                                    </button>
                                                <?php endif; ?>
                                            </div>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php else: ?>

                                <tr>

                                    <td colspan="8" class="no-data text-center">

                                        <i class="bi bi-inbox"></i>

                                        <p>No answers found.</p>

                                    </td>

                                </tr>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

                <div class="admin-pagination">
                    <div class="admin-pagination-left">
                        <form method="GET" class="admin-pagination-size">
                            <input type="hidden" name="search" value="<?= e($search) ?>">
                            <input type="hidden" name="category" value="<?= e($category) ?>">
                            <input type="hidden" name="status" value="<?= e($status) ?>">
                            <label for="answersPerPage">Rows per page:</label>
                            <select id="answersPerPage" name="per_page" onchange="this.form.submit()">
                                <?php foreach ($allowedPageSizes as $pageSize): ?>
                                    <option value="<?= e($pageSize) ?>" <?= $perPage === $pageSize ? 'selected' : '' ?>><?= e($pageSize) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                        <span class="admin-pagination-summary">
                            Showing <?= $totalFilteredAnswers > 0 ? e($offset + 1) : 0 ?>
                            to <?= e(min($offset + $perPage, $totalFilteredAnswers)) ?>
                            of <?= e($totalFilteredAnswers) ?> entries
                        </span>
                    </div>
                    <nav class="admin-page-controls" aria-label="Answer table pagination">
                        <?php if ($page > 1): ?>
                            <a class="admin-pagination-link" href="?<?= e(http_build_query(['search' => $search, 'category' => $category, 'status' => $status, 'per_page' => $perPage, 'page' => $page - 1])) ?>">Previous</a>
                        <?php else: ?>
                            <span class="admin-pagination-link is-disabled" aria-disabled="true">Previous</span>
                        <?php endif; ?>
                        <span class="admin-pagination-link is-current" aria-current="page"><?= e($page) ?> / <?= e($totalPages) ?></span>
                        <?php if ($page < $totalPages): ?>
                            <a class="admin-pagination-link" href="?<?= e(http_build_query(['search' => $search, 'category' => $category, 'status' => $status, 'per_page' => $perPage, 'page' => $page + 1])) ?>">Next</a>
                        <?php else: ?>
                            <span class="admin-pagination-link is-disabled" aria-disabled="true">Next</span>
                        <?php endif; ?>
                    </nav>
                </div>

            </div>

        </main>

    </div>

    <div class="modal fade" id="answerModerationModal" tabindex="-1" aria-labelledby="answerModerationTitle" aria-describedby="answerModerationMessage" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" id="answerModerationForm">
                    <div class="modal-header">
                        <h5 class="modal-title" id="answerModerationTitle"></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p id="answerModerationMessage" class="mb-2"></p>
                        <strong id="answerModerationLabel"></strong>
                    </div>
                    <div class="modal-footer">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="answer_id" id="answerModerationId">
                        <input type="hidden" name="action" id="answerModerationAction">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="answerModerationSubmit"></button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade" id="userDetailsModal" tabindex="-1" aria-labelledby="userDetailsTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="userDetailsTitle">User Details</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="user-detail-row"><strong>Name</strong><span id="userDetailsName"></span></div>
                    <div class="user-detail-row"><strong>User ID</strong><span id="userDetailsId"></span></div>
                    <div class="user-detail-row"><strong>Email</strong><span id="userDetailsEmail"></span></div>
                    <div class="user-detail-row"><strong>Role</strong><span id="userDetailsRole"></span></div>
                    <div class="user-detail-row"><strong>Department</strong><span id="userDetailsDepartment"></span></div>
                    <div class="user-detail-row"><strong>Phone</strong><span id="userDetailsPhone">Not available</span></div>
                    <div class="user-detail-row"><strong>Account Status</strong><span id="userDetailsStatus"></span></div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="userRestrictionModal" tabindex="-1" aria-labelledby="userRestrictionTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" id="userRestrictionForm">
                    <div class="modal-header">
                        <h5 class="modal-title" id="userRestrictionTitle">Restrict User</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-1"><strong id="restrictionUserName"></strong></p>
                        <p class="mb-0" id="restrictionUserEmail"></p>
                        <p class="mt-3 mb-0" id="restrictionMessage">Are you sure you want to restrict this user's account? The user will no longer be able to access their account.</p>
                    </div>
                    <div class="modal-footer">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="answer_id" id="restrictionAnswerId">
                        <input type="hidden" name="action" id="restrictionAction" value="restrict_user">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger" id="restrictionSubmit">Restrict User</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js"></script>

    <script src="../assets/js/admin.js"></script>

    <script src="../assets/js/answers.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const detailsModal = document.getElementById('userDetailsModal');
            const restrictionModal = document.getElementById('userRestrictionModal');
            const restrictionForm = document.getElementById('userRestrictionForm');
            const restrictionTitle = document.getElementById('userRestrictionTitle');
            const restrictionMessage = document.getElementById('restrictionMessage');
            const restrictionAction = document.getElementById('restrictionAction');
            const restrictionSubmit = document.getElementById('restrictionSubmit');

            document.querySelectorAll('.user-details-trigger').forEach(function (button) {
                button.addEventListener('click', function () {
                    document.getElementById('userDetailsName').textContent = button.dataset.name || 'Not available';
                    document.getElementById('userDetailsEmail').textContent = button.dataset.email || 'Not available';
                    document.getElementById('userDetailsRole').textContent = button.dataset.role || 'Not available';
                    document.getElementById('userDetailsDepartment').textContent = button.dataset.department || 'Not available';
                    document.getElementById('userDetailsPhone').textContent = button.dataset.phone || 'Not available';
                    document.getElementById('userDetailsId').textContent = button.dataset.userId || 'Not available';
                    document.getElementById('userDetailsStatus').textContent = button.dataset.status || 'Not available';
                    window.bootstrap.Modal.getOrCreateInstance(detailsModal).show();
                });
            });

            document.querySelectorAll('.restrict-user-btn:not(:disabled)').forEach(function (button) {
                button.addEventListener('click', function () {
                    document.getElementById('restrictionUserName').textContent = button.dataset.name || '';
                    document.getElementById('restrictionUserEmail').textContent = button.dataset.email || '';
                    restrictionSubmit.disabled = false;
                    document.getElementById('restrictionAnswerId').value = button.dataset.answerId || '';
                    const unrestricting = button.dataset.status === 'blocked';
                    restrictionAction.value = unrestricting ? 'unrestrict_user' : 'restrict_user';
                    restrictionTitle.textContent = unrestricting ? 'Unblock User' : 'Restrict User';
                    restrictionMessage.textContent = unrestricting
                        ? 'Are you sure you want to unblock this user account?'
                        : "Are you sure you want to restrict this user's account? The user will no longer be able to access their account.";
                    restrictionSubmit.textContent = unrestricting ? 'Unblock User' : 'Restrict User';
                    restrictionSubmit.classList.toggle('btn-danger', !unrestricting);
                    restrictionSubmit.classList.toggle('btn-primary', unrestricting);
                    window.bootstrap.Modal.getOrCreateInstance(restrictionModal).show();
                });
            });

            restrictionForm.addEventListener('submit', function (event) {
                if (restrictionSubmit.disabled) {
                    event.preventDefault();
                    return;
                }

                restrictionSubmit.disabled = true;
                restrictionSubmit.textContent = 'Processing...';
            });
        });
    </script>

</body>
</html>
