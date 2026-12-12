
<?php
require_once __DIR__ . '/includes/auth.php';
require_admin();
require_once dirname(__DIR__) . '/includes/ai_helpers.php';

function e(mixed $value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

$csrfToken = admin_csrf_token();
require_once __DIR__ . '/includes/user-restrictions.php';

/*
|--------------------------------------------------------------------------
| QUESTION MANAGEMENT FILTER
|--------------------------------------------------------------------------
| Show all questions by default so status changes remain visible.
*/

$statusLabels = [
    'all' => 'All',
    'APPROVED' => 'Published',
    'PENDING' => 'Pending',
    'REJECTED' => 'Rejected',
];
$requestedStatus = $_GET['status'] ?? 'all';
$status = is_string($requestedStatus) && array_key_exists($requestedStatus, $statusLabels)
    ? $requestedStatus
    : 'all';

$search = is_string($_GET['search'] ?? null)
    ? trim($_GET['search'])
    : '';

$page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
$page = ($page && $page > 0) ? $page : 1;

$allowedPageSizes = [10, 25, 50, 100];
$requestedPageSize = filter_var(
    $_GET['per_page'] ?? null,
    FILTER_VALIDATE_INT
);
$perPage = in_array($requestedPageSize, $allowedPageSizes, true)
    ? $requestedPageSize
    : 10;

$notice = $_SESSION['flash_message'] ?? '';
unset($_SESSION['flash_message']);


/*
|--------------------------------------------------------------------------
| LATEST MODERATION EVENT FOR EACH QUESTION
|--------------------------------------------------------------------------
*/

$reviewJoin = "
    LEFT JOIN moderation_events current_review
        ON current_review.id = (
            SELECT MAX(me.id)
            FROM moderation_events me
            WHERE me.content_type = 'question'
              AND me.content_id = q.id
        )
";


/*
|--------------------------------------------------------------------------
| ADMIN QUESTION REVIEW
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $questionId = filter_var(
        $_POST['question_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    $action = $_POST['action'] ?? '';

    if (!admin_csrf_verify(
        is_string($_POST['csrf_token'] ?? null)
            ? $_POST['csrf_token']
            : null
    )) {

        $_SESSION['flash_message'] =
            'Your session expired. Refresh and try again.';

    } elseif (in_array($action, ['restrict_user', 'unrestrict_user'], true)) {

        if ($questionId === false) {
            $_SESSION['flash_message'] = 'Invalid question ID.';
        } else {
            try {
                $restrictionResult = update_user_restriction_from_record(
                    $pdo,
                    'question',
                    (int)$questionId,
                    $action === 'restrict_user'
                );
                $_SESSION['flash_message'] = $restrictionResult[1];
            } catch (PDOException $exception) {
                error_log('Question-page user status update failed: ' . $exception->getMessage());
                $_SESSION['flash_message'] =
                    'Unable to update the user account. Please try again.';
            }
        }

    } elseif (
        $questionId === false ||
        !in_array($action, ['approve', 'reject'], true)
    ) {

        $_SESSION['flash_message'] =
            'Invalid question review details.';

    } else {

        $publicationStatus = $action === 'approve'
            ? 'APPROVED'
            : 'REJECTED';

        try {

            $pdo->beginTransaction();

            $exists = $pdo->prepare(
                'SELECT id FROM questions WHERE id = :id FOR UPDATE'
            );

            $exists->execute([
                ':id' => $questionId
            ]);

            if (!$exists->fetchColumn()) {
                throw new RuntimeException('Question not found.');
            }

            $currentReview = $pdo->prepare(
                'SELECT publication_status
                 FROM moderation_events
                 WHERE content_type = \'question\'
                   AND content_id = :id
                 ORDER BY id DESC
                 LIMIT 1'
            );
            $currentReview->execute([':id' => $questionId]);
            $currentStatus = $currentReview->fetchColumn();
            $expectedStatus = $action === 'approve' ? 'REJECTED' : 'APPROVED';

            if ($currentStatus !== $expectedStatus) {
                $pdo->rollBack();
                $_SESSION['flash_message'] =
                    'The question status changed. Refresh and try again.';
            } else {
                recordModerationEvent(
                    $pdo,
                    'question',
                    (int)$questionId,
                    'ADMIN',
                    $publicationStatus,
                    [],
                    (int)($_SESSION['admin_id'] ?? 0),
                    $publicationStatus
                );

                $pdo->commit();

                $_SESSION['flash_message'] =
                    $action === 'approve'
                        ? 'Question rejection undone successfully.'
                        : 'Question rejected successfully.';
            }

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                'Question review update failed: ' .
                get_class($exception) .
                ' (' . $exception->getCode() . ')'
            );

            $_SESSION['flash_message'] =
                'Unable to save the question review decision.';
        }
    }

    $redirectParams = [];
    if ($search !== '') {
        $redirectParams['search'] = $search;
    }
    if (in_array($action, ['approve', 'reject'], true)) {
        $redirectParams['status'] = 'all';
    } elseif ($status !== 'all') {
        $redirectParams['status'] = $status;
    }
    if ($perPage !== 10) {
        $redirectParams['per_page'] = $perPage;
    }
    $redirectUrl = 'questions.php';
    if ($redirectParams !== []) {
        $redirectUrl .= '?' . http_build_query($redirectParams);
    }

    header('Location: ' . $redirectUrl);
    exit;
}


/*
|--------------------------------------------------------------------------
| SEARCH AND PUBLICATION-STATUS FILTERS
|--------------------------------------------------------------------------
*/

$where = [];
$params = [];

if ($search !== '') {

    $where[] = "(
        q.question_title LIKE :title
        OR q.question_description LIKE :description
        OR q.category LIKE :category
        OR CAST(q.user_id AS CHAR) LIKE :user_id
    )";

    $keyword = '%' . $search . '%';

    $params[':title'] = $keyword;
    $params[':description'] = $keyword;
    $params[':category'] = $keyword;
    $params[':user_id'] = $keyword;
}

if ($status !== 'all') {
    $where[] = "COALESCE(current_review.publication_status, 'PENDING') = :status";
    $params[':status'] = $status;
}

$whereSql = $where === []
    ? ''
    : ' WHERE ' . implode(' AND ', $where);


/*
|--------------------------------------------------------------------------
| TOTAL FILTERED QUESTIONS
|--------------------------------------------------------------------------
*/

$countStmt = $pdo->prepare(
    'SELECT COUNT(*)
     FROM questions q
     ' . $reviewJoin . '
     ' . $whereSql
);

$countStmt->execute($params);

$totalFilteredQuestions = (int)$countStmt->fetchColumn();

$totalPages = max(
    1,
    (int)ceil($totalFilteredQuestions / $perPage)
);

$page = min($page, $totalPages);

$offset = ($page - 1) * $perPage;


/*
|--------------------------------------------------------------------------
| FETCH APPROVED QUESTIONS
|--------------------------------------------------------------------------
*/

$sql = "
    SELECT
        q.*,

        current_review.publication_status,

        author.user_id AS author_user_id,
        author.full_name AS author_name,
        author.email AS author_email,
        author.department AS author_department,
        author.role AS author_role,
        author.status AS author_status,

        ai.ai_decision,
        ai.ai_reason,
        ai.ai_confidence,
        ai.category AS ai_category,
        ai.detected_violations,
        ai.model AS ai_model,
        ai.api_status,
        validation.result_code AS validation_result,
        validation.reason AS validation_reason,
        validation.category AS validation_category
    FROM questions q

    LEFT JOIN users author
        ON author.user_id = q.user_id

    $reviewJoin

    LEFT JOIN moderation_events ai
        ON ai.id = (
            SELECT MAX(me.id)
            FROM moderation_events me
            WHERE me.content_type = 'question'
              AND me.content_id = q.id
              AND me.event_type = 'AI'
        )
    LEFT JOIN qa_validation_results validation
        ON validation.id = (
            SELECT MAX(qvr.id)
            FROM qa_validation_results qvr
            WHERE qvr.content_type = 'question'
              AND qvr.content_id = q.id
        )
    $whereSql

    ORDER BY q.id DESC

    LIMIT $perPage OFFSET $offset
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$questions = $stmt->fetchAll(PDO::FETCH_ASSOC);


/*
|--------------------------------------------------------------------------
| QUESTION STATISTICS
|--------------------------------------------------------------------------
| Statistics include all questions, not just approved questions.
|--------------------------------------------------------------------------
*/

$statsStmt = $pdo->query("
    SELECT

        COUNT(*) AS total_questions,

        SUM(
            CASE
                WHEN COALESCE(
                    current_review.publication_status,
                    'PENDING'
                ) = 'PENDING'
                THEN 1 ELSE 0
            END
        ) AS pending_questions,

        SUM(
            CASE
                WHEN current_review.publication_status = 'APPROVED'
                THEN 1 ELSE 0
            END
        ) AS published_questions,

        SUM(
            CASE
                WHEN current_review.publication_status = 'REJECTED'
                THEN 1 ELSE 0
            END
        ) AS hidden_questions

    FROM questions q

    $reviewJoin
");

$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

$totalQuestions = (int)($stats['total_questions'] ?? 0);
$pendingQuestions = (int)($stats['pending_questions'] ?? 0);
$publishedQuestions = (int)($stats['published_questions'] ?? 0);
$hiddenQuestions = (int)($stats['hidden_questions'] ?? 0);

?>


<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Question Management | AITAM Slack</title>

    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
          rel="stylesheet">

    <!-- Project CSS -->
    <link rel="stylesheet" href="../assets/css/root.css">
    <link rel="stylesheet" href="../assets/css/admin.css">
    <link rel="stylesheet" href="../assets/css/questions.css?v=1">

    <style>
        .admin-pagination {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            padding: 14px 18px;
            margin: 0 0 18px;
            border: 1px solid #e5e7eb;
            border-radius: 0 0 10px 10px;
            background: #fff;
            box-shadow: 0 4px 12px rgba(15, 23, 42, .06);
        }
        .admin-pagination-left,
        .admin-page-controls,
        .admin-pagination-size {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .admin-pagination-left {
            flex-wrap: wrap;
            color: #475569;
            font-size: .9rem;
        }
        .admin-pagination-size {
            margin: 0;
            font-weight: 600;
            white-space: nowrap;
        }
        .admin-pagination-size select {
            min-width: 72px;
            padding: 6px 28px 6px 10px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            background-color: #fff;
            color: #1e293b;
        }
        .admin-pagination-summary { white-space: nowrap; }
        .admin-page-controls { justify-content: flex-end; gap: 7px; }
        .admin-pagination-link {
            display: inline-flex;
            min-width: 40px;
            min-height: 36px;
            align-items: center;
            justify-content: center;
            padding: 6px 12px;
            border: 1px solid #dbe2ea;
            border-radius: 6px;
            background: #fff;
            color: #334155;
            font-size: .9rem;
            font-weight: 600;
            text-decoration: none;
        }
        .admin-pagination-link:hover { border-color: #94a3b8; color: #0f172a; }
        .admin-pagination-link.is-current { border-color: #2563eb; background: #2563eb; color: #fff; }
        .admin-pagination-link.is-disabled { background: #f8fafc; color: #94a3b8; cursor: not-allowed; opacity: .7; }
        @media (max-width: 575.98px) {
            .admin-pagination { align-items: stretch; padding: 12px; }
            .admin-pagination-left { align-items: flex-start; flex-direction: column; gap: 8px; }
            .admin-pagination-summary { white-space: normal; }
            .admin-page-controls { justify-content: space-between; }
        }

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

<?php include "includes/sidebar.php"; ?>

<div class="main-content">

    <?php include "includes/topbar.php"; ?>

    <main class="page-content questions-page">

        <!-- Page Heading -->
        <div class="page-heading">

            <h2>Question Management</h2>

            <p>Review and filter questions by publication status</p>

        </div>

        <?php if ($notice !== ''): ?>
            <div class="alert alert-info" role="status">
                <?= e($notice) ?>
            </div>
        <?php endif; ?>

        <!-- Summary Cards -->
        <div class="question-stats">

            <div class="question-card">

                <i class="bi bi-chat-square-text"></i>

                <div>
                    <p>Total Questions</p>
                    <h3><?= e($totalQuestions) ?></h3>
                </div>

            </div>

            <div class="question-card">

                <i class="bi bi-clock-history"></i>

                <div>
                    <p>Pending Questions</p>
                    <h3><?= e($pendingQuestions) ?></h3>
                </div>

            </div>

            <div class="question-card">

                <i class="bi bi-check-circle"></i>

                <div>
                    <p>Published Questions</p>
                    <h3><?= e($publishedQuestions) ?></h3>
                </div>

            </div>

            <div class="question-card">

                <i class="bi bi-eye-slash"></i>

                <div>
                    <p>Hidden Questions</p>
                    <h3><?= e($hiddenQuestions) ?></h3>
                </div>

            </div>

        </div>

        <!-- Questions Panel -->
        <section class="questions-panel">

            <div class="panel-heading">

                <h4><?= e($statusLabels[$status]) ?> Questions</h4>

                <p>Filter questions by publication status or search their title, description, category, or author ID.</p>

            </div>

            <!-- Search and Filters -->
            <form method="GET" class="question-filters">
                <input type="hidden" name="per_page" value="<?= e($perPage) ?>">

                <input
                    type="search"
                    name="search"
                    placeholder="Search questions..."
                    value="<?= e($search) ?>"
                >

                <select name="status" aria-label="Filter by publication status">
                    <?php foreach ($statusLabels as $statusValue => $statusLabel): ?>
                        <option value="<?= e($statusValue) ?>" <?= $status === $statusValue ? 'selected' : '' ?>>
                            <?= e($statusLabel) ?> Questions
                        </option>
                    <?php endforeach; ?>
                </select>

                <button type="submit">
                    Search
                </button>

                <a href="questions.php">
                    Reset
                </a>

            </form>

            <!-- Questions Table -->
            <div class="table-responsive">

                <table class="table questions-table">

                    <thead>

                        <tr>
                            <th>ID</th>
                            <th>Question Title</th>
                            <th>Category</th>
                            <th>Author</th>
                            <th>Publication</th>
                            <th>AI Review</th>
                            <th>Created At</th>
                            <th>User Actions</th>
                            <th>Action</th>
                        </tr>

                    </thead>

                    <tbody>

                    <?php if (count($questions) > 0): ?>

                        <?php foreach ($questions as $question): ?>

                            <tr>

                                <td>
                                    <?= e($question["id"]) ?>
                                </td>

                                <td>

                                    <div class="question-title">
                                        <?= e($question["question_title"]) ?>
                                    </div>

                                    <details class="question-details">

                                        <summary>
                                            View Description
                                        </summary>

                                        <p>
                                            <?= nl2br(e($question["question_description"])) ?>
                                        </p>

                                    </details>

                                </td>

                                <td>

                                    <span class="category-label">
                                        <?= e($question["category"]) ?>
                                    </span>

                                </td>

                                <td>
                                    <?= e($question['author_name'] ?: 'User #' . $question['user_id']) ?>

                                    <div class="small text-muted">
                                        <?= e($question['author_email'] ?? '') ?>
                                    </div>

                                    <div class="small text-muted">
                                        <?= e($question['author_department'] ?? '') ?>
                                        <?= !empty($question['author_role']) ? ' · ' . e($question['author_role']) : '' ?>
                                    </div>
                                </td>

                                <td>

                                    <?php
                                    $currentStatus = (string)($question["publication_status"] ?? 'PENDING');
                                    ?>

                                    <span class="question-status <?= e(strtolower($currentStatus)) ?>">
                                        <?= e(ucfirst(strtolower($currentStatus))) ?>
                                    </span>

                                </td>

                                <td>

                                    <strong>
                                        <?= e($question['ai_decision'] ?? 'FAILED') ?>
                                    </strong>

                                    <div class="small text-muted">

                                        <?= e($question['ai_category'] ?? 'No category') ?>
                                        · <?= e($question['api_status'] ?? 'not checked') ?>

                                        <?php if ($question['ai_confidence'] !== null): ?>
                                            · <?= e($question['ai_confidence']) ?> confidence
                                        <?php endif; ?>

                                    </div>

                                    <?php if (!empty($question['ai_model'])): ?>

                                        <div class="small text-muted">
                                            <?= e($question['ai_model']) ?>
                                        </div>

                                    <?php endif; ?>

                                    <?php if (!empty($question['ai_reason'])): ?>

                                        <details class="question-details">

                                            <summary>
                                                Review details
                                            </summary>

                                            <p>
                                                <?= e($question['ai_reason']) ?>
                                            </p>

                                            <?php if (!empty($question['detected_violations'])): ?>

                                                <p>
                                                    Flags:
                                                    <?= e($question['detected_violations']) ?>
                                                </p>

                                            <?php endif; ?>

                                        </details>

                                    <?php endif; ?>
                                    <?php if (!empty($question['validation_result'])): ?>
                                        <div class="small mt-2">
                                            Validation:
                                            <?= e($question['validation_result']) ?>
                                            · <?= e($question['validation_category']) ?>
                                            <div><?= e($question['validation_reason']) ?></div>
                                        </div>
                                    <?php endif; ?>
                                </td>

                                <td>

                                    <?= !empty($question["created_at"])
                                        ? e(date("d M Y", strtotime($question["created_at"])))
                                        : "N/A" ?>

                                </td>

                                <td>

                                    <?php if (!empty($question['author_user_id'])): ?>
                                        <div class="user-action-buttons">
                                            <button
                                                type="button"
                                                class="user-details-trigger"
                                                title="View User Details"
                                                aria-label="View user details"
                                                data-name="<?= e($question['author_name']) ?>"
                                                data-email="<?= e($question['author_email']) ?>"
                                                data-role="<?= e($question['author_role']) ?>"
                                                data-department="<?= e($question['author_department']) ?>"
                                                data-phone="Not available"
                                                data-user-id="<?= e($question['author_user_id']) ?>"
                                                data-status="<?= e($question['author_status']) ?>"
                                            >
                                                <i class="bi bi-eye"></i>
                                            </button>
                                            <button
                                                type="button"
                                                class="restrict-user-btn"
                                                title="<?= $question['author_status'] === 'blocked' ? 'Unblock User' : ($question['author_status'] !== 'active' ? 'User status cannot be changed' : ($question['author_role'] === 'admin' ? 'Administrator accounts cannot be restricted' : 'Restrict User')) ?>"
                                                aria-label="<?= $question['author_status'] === 'blocked' ? 'Unblock User' : ($question['author_status'] !== 'active' ? 'User status cannot be changed' : ($question['author_role'] === 'admin' ? 'Administrator account restriction unavailable' : 'Restrict User')) ?>"
                                                data-question-id="<?= e($question['id']) ?>"
                                                data-name="<?= e($question['author_name']) ?>"
                                                data-email="<?= e($question['author_email']) ?>"
                                                data-status="<?= e($question['author_status']) ?>"
                                                <?= !in_array($question['author_status'], ['active', 'blocked'], true) || $question['author_role'] === 'admin' || strcasecmp((string)$question['author_email'], (string)($_SESSION['admin_email'] ?? '')) === 0 ? 'disabled' : '' ?>
                                            >
                                                <i class="bi <?= $question['author_status'] === 'blocked' ? 'bi-person-check' : 'bi-person-slash' ?>"></i>
                                            </button>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-muted">Unavailable</span>
                                    <?php endif; ?>

                                </td>

                                <td>

                                    <div class="question-actions">

                                        <?php if (in_array($currentStatus, ['APPROVED', 'REJECTED'], true)): ?>

                                            <button
                                                type="button"
                                                class="question-moderation-trigger <?= $currentStatus === 'REJECTED' ? 'publish-btn' : 'hide-btn' ?>"
                                                data-action="<?= $currentStatus === 'REJECTED' ? 'approve' : 'reject' ?>"
                                                data-question-id="<?= e($question['id']) ?>"
                                                data-question-title="<?= e($question['question_title']) ?>"
                                                title="<?= $currentStatus === 'REJECTED' ? 'Undo Rejection' : 'Reject Question' ?>"
                                                aria-label="<?= $currentStatus === 'REJECTED' ? 'Undo rejection and restore question' : 'Reject question' ?>"
                                            >
                                                <i class="bi <?= $currentStatus === 'REJECTED' ? 'bi-arrow-counterclockwise' : 'bi-eye-slash' ?>"></i>
                                            </button>

                                        <?php endif; ?>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>

                            <td colspan="9" class="text-center">
                                No questions found for this search and status.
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
                        <input type="hidden" name="status" value="<?= e($status) ?>">
                        <label for="questionsPerPage">Rows per page:</label>
                        <select id="questionsPerPage" name="per_page" onchange="this.form.submit()">
                            <?php foreach ($allowedPageSizes as $pageSize): ?>
                                <option value="<?= e($pageSize) ?>" <?= $perPage === $pageSize ? 'selected' : '' ?>><?= e($pageSize) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <span class="admin-pagination-summary">
                        Showing <?= $totalFilteredQuestions > 0 ? e($offset + 1) : 0 ?>
                        to <?= e(min($offset + $perPage, $totalFilteredQuestions)) ?>
                        of <?= e($totalFilteredQuestions) ?> entries
                    </span>
                </div>
                <nav class="admin-page-controls" aria-label="Question table pagination">
                    <?php if ($page > 1): ?>
                        <a class="admin-pagination-link" href="?<?= e(http_build_query(['search' => $search, 'status' => $status, 'per_page' => $perPage, 'page' => $page - 1])) ?>">Previous</a>
                    <?php else: ?>
                        <span class="admin-pagination-link is-disabled" aria-disabled="true">Previous</span>
                    <?php endif; ?>
                    <span class="admin-pagination-link is-current" aria-current="page"><?= e($page) ?> / <?= e($totalPages) ?></span>
                    <?php if ($page < $totalPages): ?>
                        <a class="admin-pagination-link" href="?<?= e(http_build_query(['search' => $search, 'status' => $status, 'per_page' => $perPage, 'page' => $page + 1])) ?>">Next</a>
                    <?php else: ?>
                        <span class="admin-pagination-link is-disabled" aria-disabled="true">Next</span>
                    <?php endif; ?>
                </nav>
            </div>

        </section>

    </main>

</div>

<div class="modal fade" id="questionModerationModal" tabindex="-1" aria-labelledby="questionModerationTitle" aria-describedby="questionModerationMessage" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" id="questionModerationForm">
                <div class="modal-header">
                    <h5 class="modal-title" id="questionModerationTitle"></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p id="questionModerationMessage" class="mb-2"></p>
                    <strong id="questionModerationName" class="text-break"></strong>
                </div>
                <div class="modal-footer">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="question_id" id="questionModerationId">
                    <input type="hidden" name="action" id="questionModerationAction">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger" id="questionModerationSubmit"></button>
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
                    <input type="hidden" name="question_id" id="restrictionQuestionId">
                    <input type="hidden" name="action" id="restrictionAction" value="restrict_user">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger" id="restrictionSubmit">Restrict User</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js"></script>

<!-- Project JavaScript -->
<script src="../assets/js/admin.js"></script>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const detailsModal = document.getElementById('userDetailsModal');
        const restrictionModal = document.getElementById('userRestrictionModal');
        const moderationModal = document.getElementById('questionModerationModal');
        const moderationForm = document.getElementById('questionModerationForm');
        const moderationTitle = document.getElementById('questionModerationTitle');
        const moderationMessage = document.getElementById('questionModerationMessage');
        const moderationName = document.getElementById('questionModerationName');
        const moderationAction = document.getElementById('questionModerationAction');
        const moderationSubmit = document.getElementById('questionModerationSubmit');
        const restrictionForm = document.getElementById('userRestrictionForm');
        const restrictionTitle = document.getElementById('userRestrictionTitle');
        const restrictionMessage = document.getElementById('restrictionMessage');
        const restrictionAction = document.getElementById('restrictionAction');
        const restrictionSubmit = document.getElementById('restrictionSubmit');

        document.querySelectorAll('.question-moderation-trigger').forEach(function (button) {
            button.addEventListener('click', function () {
                const undoing = button.dataset.action === 'approve';
                moderationTitle.textContent = undoing ? 'Undo Rejection' : 'Reject Question';
                moderationMessage.textContent = undoing
                    ? 'Undo this rejection and restore the question?'
                    : 'Are you sure you want to reject this question?';
                moderationName.textContent = button.dataset.questionTitle || '';
                moderationAction.value = button.dataset.action;
                document.getElementById('questionModerationId').value = button.dataset.questionId || '';
                moderationSubmit.textContent = undoing ? 'Restore Question' : 'Reject Question';
                moderationSubmit.classList.toggle('btn-danger', !undoing);
                moderationSubmit.classList.toggle('btn-primary', undoing);
                window.bootstrap.Modal.getOrCreateInstance(moderationModal).show();
            });
        });

        moderationForm.addEventListener('submit', function () {
            moderationSubmit.disabled = true;
            moderationSubmit.textContent = 'Processing...';
        });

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
                document.getElementById('restrictionQuestionId').value = button.dataset.questionId || '';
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
