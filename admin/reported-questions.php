
<?php

require_once __DIR__ . '/includes/auth.php';
require_admin();

require_once __DIR__ . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/ai_helpers.php';
require_once __DIR__ . '/includes/user-restrictions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/* =========================================
   HELPER FUNCTION
========================================= */

function e($value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

/* =========================================
   HANDLE ADMIN ACTIONS
========================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        !isset($_POST['csrf_token']) ||
        !is_string($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        die('Invalid request.');
    }

    $action = is_string($_POST['action'] ?? null)
        ? $_POST['action']
        : '';

    if (in_array($action, ['update_report_status', 'delete_reported_question'], true)) {
        $reportId = filter_var(
            $_POST['report_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($reportId === false) {
            $_SESSION['flash_message'] = 'Invalid report ID.';
        } else {
            try {
                $pdo->beginTransaction();
                $reportStmt = $pdo->prepare(
                    'SELECT id, question_id FROM reported_questions WHERE id = :id FOR UPDATE'
                );
                $reportStmt->execute([':id' => (int)$reportId]);
                $report = $reportStmt->fetch(PDO::FETCH_ASSOC);
                if (!$report) {
                    throw new RuntimeException('Report not found.');
                }

                if ($action === 'delete_reported_question') {
                    $deleteStmt = $pdo->prepare('DELETE FROM questions WHERE id = :id');
                    $deleteStmt->execute([':id' => (int)$report['question_id']]);
                    $status = 'resolved';
                } else {
                    $status = is_string($_POST['report_status'] ?? null)
                        ? trim($_POST['report_status'])
                        : '';
                    if (!in_array($status, ['pending', 'under_review', 'resolved', 'rejected'], true)) {
                        throw new RuntimeException('Invalid report status.');
                    }
                }

                $adminNote = is_string($_POST['admin_note'] ?? null)
                    ? trim($_POST['admin_note'])
                    : '';
                $updateStmt = $pdo->prepare(
                    'UPDATE reported_questions
                     SET report_status = :status, admin_note = :note, reviewed_at = NOW()
                     WHERE id = :id'
                );
                $updateStmt->execute([
                    ':status' => $status,
                    ':note' => $adminNote,
                    ':id' => (int)$reportId,
                ]);
                $pdo->commit();
                $_SESSION['flash_message'] = $action === 'delete_reported_question'
                    ? 'Reported question deleted successfully.'
                    : 'Report status updated successfully.';
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Reported-question report action failed: ' . $exception->getMessage());
                $_SESSION['flash_message'] = 'Unable to process the report action.';
            }
        }
        $redirectParams = [];
        $returnSearch = is_string($_POST['return_search'] ?? null)
            ? trim($_POST['return_search'])
            : '';
        $returnDecision = is_string($_POST['return_decision'] ?? null)
            ? strtoupper(trim($_POST['return_decision']))
            : '';
        $returnReportSearch = is_string($_POST['return_report_search'] ?? null)
            ? trim($_POST['return_report_search'])
            : '';
        $returnReportStatus = is_string($_POST['return_report_status'] ?? null)
            ? $_POST['return_report_status']
            : '';

        if ($returnSearch !== '') {
            $redirectParams['search'] = $returnSearch;
        }
        if (in_array($returnDecision, ['REVIEW', 'REJECTED', 'FAILED'], true)) {
            $redirectParams['decision'] = $returnDecision;
        }
        if ($returnReportSearch !== '') {
            $redirectParams['report_search'] = $returnReportSearch;
        }
        if (in_array($returnReportStatus, ['pending', 'under_review', 'resolved', 'rejected'], true)) {
            $redirectParams['report_status'] = $returnReportStatus;
        }
        foreach ([
            'page' => 'return_page',
            'per_page' => 'return_per_page',
            'report_page' => 'return_report_page',
            'report_per_page' => 'return_report_per_page',
        ] as $parameter => $postKey) {
            $value = filter_var(
                $_POST[$postKey] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($value !== false) {
                $redirectParams[$parameter] = $value;
            }
        }

        $redirectUrl = 'reported-questions.php';
        if ($redirectParams !== []) {
            $redirectUrl .= '?' . http_build_query($redirectParams);
        }
        header('Location: ' . $redirectUrl . '#user-reported-questions');
        exit;
    }

    if (in_array($action, ['restrict_user', 'unrestrict_user'], true)) {
        $questionId = filter_var(
            $_POST['question_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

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
                error_log('Reported-question user status update failed: ' . $exception->getMessage());
                $_SESSION['flash_message'] =
                    'Unable to update the user account. Please try again.';
            }
        }

        $redirectParams = [];
        $returnSearch = is_string($_POST['return_search'] ?? null)
            ? trim($_POST['return_search'])
            : '';
        $returnDecision = is_string($_POST['return_decision'] ?? null)
            ? strtoupper(trim($_POST['return_decision']))
            : '';

        if ($returnSearch !== '') {
            $redirectParams['search'] = $returnSearch;
        }

        if (in_array($returnDecision, ['REVIEW', 'REJECTED', 'FAILED'], true)) {
            $redirectParams['decision'] = $returnDecision;
        }
        $returnReportSearch = is_string($_POST['return_report_search'] ?? null)
            ? trim($_POST['return_report_search'])
            : '';
        $returnReportStatus = is_string($_POST['return_report_status'] ?? null)
            ? $_POST['return_report_status']
            : '';
        if ($returnReportSearch !== '') {
            $redirectParams['report_search'] = $returnReportSearch;
        }
        if (in_array($returnReportStatus, ['pending', 'under_review', 'resolved', 'rejected'], true)) {
            $redirectParams['report_status'] = $returnReportStatus;
        }
        foreach ([
            'page' => 'return_page',
            'per_page' => 'return_per_page',
            'report_page' => 'return_report_page',
            'report_per_page' => 'return_report_per_page',
        ] as $parameter => $postKey) {
            $value = filter_var(
                $_POST[$postKey] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($value !== false) {
                $redirectParams[$parameter] = $value;
            }
        }

        $redirectUrl = 'reported-questions.php';
        if ($redirectParams !== []) {
            $redirectUrl .= '?' . http_build_query($redirectParams);
        }

        header('Location: ' . $redirectUrl);
        exit;
    }

    $questionId = filter_input(INPUT_POST, 'question_id', FILTER_VALIDATE_INT);

    $adminActions = [
        'approve' => 'APPROVED',
        'reject'  => 'REJECTED'
    ];

    if (
        $questionId &&
        isset($adminActions[$action])
    ) {

        $adminDecision = $adminActions[$action];

        try {

            /*
            |--------------------------------------------------------------------------
            | Verify that the question is still awaiting AI moderation review
            |--------------------------------------------------------------------------
            */

            $checkSql = "
                SELECT me.id

                FROM moderation_events me

                INNER JOIN (
                    SELECT
                        content_type,
                        content_id,
                        MAX(id) AS latest_id

                    FROM moderation_events

                    WHERE content_type = 'question'

                    GROUP BY content_type, content_id

                ) latest
                    ON latest.latest_id = me.id

                INNER JOIN questions q
                    ON q.id = me.content_id

                WHERE me.content_type = 'question'
                  AND me.event_type = 'AI'
                  AND me.publication_status IN ('PENDING', 'REJECTED')
                  AND me.ai_decision IN ('REVIEW', 'REJECTED', 'FAILED')
                  AND me.content_id = ?

                LIMIT 1
            ";

            $checkStmt = $pdo->prepare($checkSql);
            $checkStmt->execute([$questionId]);

            $eligibleQuestion = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if ($eligibleQuestion) {
                $pdo->beginTransaction();
                $updateQuestionStmt = $pdo->prepare(
                    'UPDATE questions SET publication_status = :status WHERE id = :id'
                );
                $updateQuestionStmt->execute([
                    ':status' => $adminDecision,
                    ':id' => (int)$questionId,
                ]);
                $updateReportStmt = $pdo->prepare(
                    'UPDATE reported_questions
                     SET report_status = :status, reviewed_at = NOW(),
                         admin_note = COALESCE(admin_note, :note)
                     WHERE question_id = :question_id'
                );
                $updateReportStmt->execute([
                    ':status' => $adminDecision === 'APPROVED' ? 'resolved' : 'rejected',
                    ':note' => $adminDecision === 'APPROVED'
                        ? 'Approved by administrator'
                        : 'Rejected by administrator',
                    ':question_id' => (int)$questionId,
                ]);

                /*
                |--------------------------------------------------------------------------
                | Record ADMIN moderation event
                |--------------------------------------------------------------------------
                */

                $adminId = (int)(
                    $_SESSION['admin_id']
                    ?? $_SESSION['user_id']
                    ?? 0
                );

                recordModerationEvent(
                    $pdo,
                    'question',
                    (int)$questionId,
                    'ADMIN',
                    $adminDecision,
                    [],
                    $adminId > 0 ? $adminId : null,
                    $adminDecision
                );
                $pdo->commit();

                header(
                    'Location: reported-questions.php?updated=' .
                    strtolower($adminDecision)
                );

                exit;

            } else {

                header('Location: reported-questions.php?updated=unavailable');
                exit;

            }

        } catch (Throwable $exception) {

            error_log(
                'Reported question admin action failed: ' .
                $exception->getMessage()
            );

            header('Location: reported-questions.php?updated=error');
            exit;
        }
    }

    header('Location: reported-questions.php');
    exit;
}

/* =========================================
   SEARCH AND FILTERS
========================================= */

$search = trim($_GET['search'] ?? '');
$decision = strtoupper(trim($_GET['decision'] ?? ''));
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
$flashMessage = $_SESSION['flash_message'] ?? '';
$flashMessage = is_string($flashMessage) ? $flashMessage : '';
unset($_SESSION['flash_message']);

$allowedDecisions = [
    'REVIEW',
    'REJECTED',
    'FAILED'
];

/* =========================================
   LATEST AI-FLAGGED QUESTIONS
========================================= */

$sql = "
    SELECT

        me.id AS moderation_id,
        me.content_id AS question_id,

        me.event_type,
        me.ai_decision,
        me.publication_status,

        me.ai_reason,
        me.ai_confidence,
        me.category,
        me.detected_violations,
        me.detected_language,
        me.translated_content,

        me.model,
        me.api_status,
        me.created_at AS submitted_at,

        q.question_title,
        q.question_description,
        q.status AS question_status,

        u.user_id AS author_user_id,
        u.full_name AS author_name,
        u.email AS author_email,
        u.department AS author_department,
        u.role AS author_role,
        u.status AS author_status

    FROM moderation_events me

    INNER JOIN (

        SELECT
            content_type,
            content_id,
            MAX(id) AS latest_id

        FROM moderation_events

        WHERE content_type = 'question'

        GROUP BY content_type, content_id

    ) latest

        ON latest.latest_id = me.id

    INNER JOIN questions q
        ON q.id = me.content_id

    LEFT JOIN users u
        ON q.user_id = u.user_id

    WHERE me.content_type = 'question'

      AND me.event_type = 'AI'

      AND me.publication_status IN ('PENDING', 'REJECTED')

      AND me.ai_decision IN ('REVIEW', 'REJECTED', 'FAILED')
";

$params = [];

/* SEARCH */

if ($search !== '') {

    $sql .= "
        AND (
            q.question_title LIKE ?
            OR q.question_description LIKE ?
            OR u.full_name LIKE ?
            OR u.email LIKE ?
            OR me.ai_reason LIKE ?
            OR me.category LIKE ?
        )
    ";

    $keyword = '%' . $search . '%';

    $params = array_fill(0, 6, $keyword);
}

/* DECISION FILTER */

if (in_array($decision, $allowedDecisions, true)) {

    $sql .= " AND me.ai_decision = ?";

    $params[] = $decision;
}

$countSql = 'SELECT COUNT(*) FROM (' . $sql . ') filtered_questions';
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$totalFilteredQuestions = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalFilteredQuestions / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$sql .= "
    ORDER BY me.created_at DESC, me.id DESC
    LIMIT $perPage OFFSET $offset
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$questions = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* =========================================
   SUMMARY STATISTICS
========================================= */

$statsSql = "

    SELECT

        COUNT(*) AS total_flagged,

        COALESCE(
            SUM(me.ai_decision = 'REVIEW'),
            0
        ) AS review_count,

        COALESCE(
            SUM(me.ai_decision = 'REJECTED'),
            0
        ) AS rejected_count,

        COALESCE(
            SUM(me.ai_decision = 'FAILED'),
            0
        ) AS failed_count

    FROM moderation_events me

    INNER JOIN (

        SELECT
            content_type,
            content_id,
            MAX(id) AS latest_id

        FROM moderation_events

        WHERE content_type = 'question'

        GROUP BY content_type, content_id

    ) latest

        ON latest.latest_id = me.id

    INNER JOIN questions q
        ON q.id = me.content_id

    WHERE me.content_type = 'question'

      AND me.event_type = 'AI'

      AND me.publication_status IN ('PENDING', 'REJECTED')

      AND me.ai_decision IN ('REVIEW', 'REJECTED', 'FAILED')
";

$stats = $pdo->query($statsSql)->fetch(PDO::FETCH_ASSOC);

$totalFlagged = (int)($stats['total_flagged'] ?? 0);
$reviewCount = (int)($stats['review_count'] ?? 0);
$rejectedCount = (int)($stats['rejected_count'] ?? 0);
$failedCount = (int)($stats['failed_count'] ?? 0);

$userReportStatuses = ['pending', 'under_review', 'resolved', 'rejected'];
$userReportSearch = is_string($_GET['report_search'] ?? null)
    ? trim($_GET['report_search'])
    : '';
$userReportStatus = is_string($_GET['report_status'] ?? null)
    ? trim($_GET['report_status'])
    : '';
if (!in_array($userReportStatus, $userReportStatuses, true)) {
    $userReportStatus = '';
}
$userReportPage = filter_var($_GET['report_page'] ?? null, FILTER_VALIDATE_INT);
$userReportPage = ($userReportPage && $userReportPage > 0) ? $userReportPage : 1;
$requestedUserReportPageSize = filter_var(
    $_GET['report_per_page'] ?? null,
    FILTER_VALIDATE_INT
);
$userReportPerPage = in_array($requestedUserReportPageSize, $allowedPageSizes, true)
    ? $requestedUserReportPageSize
    : 10;

$userReportsFromSql = "
    FROM reported_questions rq
    LEFT JOIN questions q ON q.id = rq.question_id
    LEFT JOIN users reporter ON reporter.user_id = rq.reported_by
    LEFT JOIN users author ON author.user_id = q.user_id
";
$userReportsWhereSql = ' WHERE 1 = 1';
$userReportParams = [];

if ($userReportSearch !== '') {
    $userReportsWhereSql .= "
        AND (
            CAST(rq.id AS CHAR) LIKE :report_search_id
            OR CAST(rq.question_id AS CHAR) LIKE :report_search_question_id
            OR rq.reason LIKE :report_search_reason
            OR rq.report_description LIKE :report_search_description
            OR reporter.full_name LIKE :report_search_reporter
            OR reporter.email LIKE :report_search_reporter_email
            OR author.full_name LIKE :report_search_author
            OR q.question_title LIKE :report_search_title
            OR q.question_description LIKE :report_search_question
        )
    ";
    $userReportSearchValue = '%' . $userReportSearch . '%';
    foreach ([
        ':report_search_id',
        ':report_search_question_id',
        ':report_search_reason',
        ':report_search_description',
        ':report_search_reporter',
        ':report_search_reporter_email',
        ':report_search_author',
        ':report_search_title',
        ':report_search_question',
    ] as $parameter) {
        $userReportParams[$parameter] = $userReportSearchValue;
    }
}

if ($userReportStatus !== '') {
    $userReportsWhereSql .= ' AND rq.report_status = :report_status';
    $userReportParams[':report_status'] = $userReportStatus;
}

$userReportsCountStmt = $pdo->prepare(
    'SELECT COUNT(*) ' . $userReportsFromSql . $userReportsWhereSql
);
$userReportsCountStmt->execute($userReportParams);
$totalFilteredUserReports = (int)$userReportsCountStmt->fetchColumn();
$totalUserReportPages = max(
    1,
    (int)ceil($totalFilteredUserReports / $userReportPerPage)
);
$userReportPage = min($userReportPage, $totalUserReportPages);
$userReportOffset = ($userReportPage - 1) * $userReportPerPage;

$userReportsStmt = $pdo->prepare(
    "SELECT
        rq.id,
        rq.question_id,
        rq.reported_by,
        rq.reason,
        rq.report_description,
        rq.report_status,
        rq.admin_note,
        rq.reported_at,
        rq.reviewed_at,
        q.question_title,
        q.question_description,
        q.publication_status,
        reporter.full_name AS reporter_name,
        reporter.email AS reporter_email,
        author.user_id AS author_user_id,
        author.full_name AS author_name,
        author.email AS author_email,
        author.department AS author_department,
        author.role AS author_role,
        author.status AS author_status
     " . $userReportsFromSql . $userReportsWhereSql . "
     ORDER BY rq.reported_at DESC, rq.id DESC
     LIMIT $userReportPerPage OFFSET $userReportOffset"
);
$userReportsStmt->execute($userReportParams);
$userReports = $userReportsStmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Reported Questions | AITAM Slack</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
        rel="stylesheet"
    >

    <link rel="stylesheet" href="../assets/css/root.css">
    <link rel="stylesheet" href="../assets/css/admin.css">
    <link rel="stylesheet" href="../assets/css/reported-questions.css">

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
            background: var(--bg-surface);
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

</head>

<body>

<?php include 'includes/sidebar.php'; ?>

<div class="main-content">

    <?php include 'includes/topbar.php'; ?>

    <main class="page-content reported-page">

        <!-- PAGE HEADING -->

        <div class="page-heading reported-heading">

            <div>

                <h2>Reported Questions</h2>

                <p>
                    Review questions flagged by AI moderation
                    and decide whether they should be published.
                </p>

            </div>

        </div>


        <!-- ACTION MESSAGES -->

        <?php if (isset($_GET['updated'])): ?>

            <?php

            $messages = [
                'approved' => [
                    'type' => 'success',
                    'text' => 'Question approved successfully.'
                ],
                'rejected' => [
                    'type' => 'success',
                    'text' => 'Question rejected successfully.'
                ],
                'unavailable' => [
                    'type' => 'warning',
                    'text' => 'This question has already been reviewed or is no longer available.'
                ],
                'error' => [
                    'type' => 'danger',
                    'text' => 'Unable to process the action. Please try again.'
                ]
            ];

            $message = $messages[$_GET['updated']] ?? null;

            ?>

            <?php if ($message): ?>

                <div class="alert alert-<?= e($message['type']) ?> alert-dismissible fade show">

                    <?= e($message['text']) ?>

                    <button
                        type="button"
                        class="btn-close"
                        data-bs-dismiss="alert"
                    ></button>

                </div>

            <?php endif; ?>

        <?php endif; ?>


        <?php if ($flashMessage !== ''): ?>
            <div class="alert alert-info alert-dismissible fade show" role="status">
                <?= e($flashMessage) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- SUMMARY CARDS -->

        <div class="report-stats">

            <div class="report-stat-card">

                <div class="report-stat-icon total-icon">
                    <i class="bi bi-shield-exclamation"></i>
                </div>

                <div>

                    <p>Total Flagged</p>

                    <h3><?= e($totalFlagged) ?></h3>

                </div>

            </div>


            <div class="report-stat-card">

                <div class="report-stat-icon pending-icon">
                    <i class="bi bi-eye"></i>
                </div>

                <div>

                    <p>Needs Review</p>

                    <h3><?= e($reviewCount) ?></h3>

                </div>

            </div>


            <div class="report-stat-card">

                <div class="report-stat-icon dismissed-icon">
                    <i class="bi bi-x-circle"></i>
                </div>

                <div>

                    <p>AI Rejected</p>

                    <h3><?= e($rejectedCount) ?></h3>

                </div>

            </div>


            <div class="report-stat-card">

                <div class="report-stat-icon resolved-icon">
                    <i class="bi bi-exclamation-triangle"></i>
                </div>

                <div>

                    <p>Moderation Failed</p>

                    <h3><?= e($failedCount) ?></h3>

                </div>

            </div>

        </div>


        <section class="reports-panel" id="user-reported-questions">
            <div class="reports-panel-header">
                <div>
                    <h4>User-Reported Questions</h4>
                    <p>Review reports submitted by users and manage the original question.</p>
                </div>
                <span class="report-status reviewed"><?= e($totalFilteredUserReports) ?> found</span>
            </div>

            <form method="GET" class="report-filter-bar">
                <input type="hidden" name="search" value="<?= e($search) ?>">
                <input type="hidden" name="decision" value="<?= e($decision) ?>">
                <input type="hidden" name="page" value="<?= e($page) ?>">
                <input type="hidden" name="per_page" value="<?= e($perPage) ?>">
                <input type="hidden" name="report_per_page" value="<?= e($userReportPerPage) ?>">
                <div class="search-box">
                    <i class="bi bi-search"></i>
                    <input
                        type="search"
                        name="report_search"
                        placeholder="Search question, reporter or reason..."
                        value="<?= e($userReportSearch) ?>"
                    >
                </div>
                <select name="report_status" aria-label="Filter user-reported question status">
                    <option value="">All Statuses</option>
                    <?php foreach ($userReportStatuses as $reportStatus): ?>
                        <option
                            value="<?= e($reportStatus) ?>"
                            <?= $userReportStatus === $reportStatus ? 'selected' : '' ?>
                        >
                            <?= e(ucwords(str_replace('_', ' ', $reportStatus))) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="filter-btn">
                    <i class="bi bi-funnel"></i>
                    Filter
                </button>
                <a
                    href="reported-questions.php?<?= e(http_build_query([
                        'search' => $search,
                        'decision' => $decision,
                        'page' => $page,
                        'per_page' => $perPage,
                        'report_per_page' => $userReportPerPage,
                    ])) ?>#user-reported-questions"
                    class="reset-btn"
                >
                    Reset
                </a>
            </form>

            <div class="table-responsive">
                <table class="table reports-table">
                    <thead>
                        <tr>
                            <th>Report ID</th>
                            <th>Question ID</th>
                            <th>Reported By</th>
                            <th>Reason</th>
                            <th>Reported Date</th>
                            <th>Status</th>
                            <th>User Actions</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($userReports !== []): ?>
                    <?php foreach ($userReports as $report): ?>
                        <?php
                        $reportStatusClass = match ($report['report_status']) {
                            'pending' => 'pending',
                            'under_review' => 'reviewed',
                            'resolved' => 'resolved',
                            'rejected' => 'dismissed',
                            default => 'pending',
                        };
                        ?>
                        <tr>
                            <td>
                                #<?= e($report['id']) ?>
                            </td>
                            <td>
                                #<?= e($report['question_id']) ?>
                                <div class="small text-muted"><?= e($report['publication_status']) ?></div>
                            </td>
                            <td>
                                <div class="reporter-cell">
                                    <strong><?= e($report['reporter_name'] ?: 'User #' . $report['reported_by']) ?></strong>
                                    <small><?= e($report['reporter_email'] ?: 'Email unavailable') ?></small>
                                </div>
                            </td>
                            <td><?= e($report['reason']) ?></td>
                            <td>
                                <?= !empty($report['reported_at'])
                                    ? e(date('d M Y, h:i A', strtotime($report['reported_at'])))
                                    : 'Not available' ?>
                            </td>
                            <td>
                                <span class="report-status <?= e($reportStatusClass) ?>">
                                    <?= e(ucwords(str_replace('_', ' ', $report['report_status']))) ?>
                                </span>
                            </td>
                            <td>
                                <?php if (!empty($report['author_user_id'])): ?>
                                    <div class="user-action-buttons">
                                        <button
                                            type="button"
                                            class="user-details-trigger"
                                            title="View User Details"
                                            aria-label="View user details"
                                            data-name="<?= e($report['author_name']) ?>"
                                            data-email="<?= e($report['author_email']) ?>"
                                            data-role="<?= e($report['author_role']) ?>"
                                            data-department="<?= e($report['author_department']) ?>"
                                            data-phone="Not available"
                                            data-user-id="<?= e($report['author_user_id']) ?>"
                                            data-status="<?= e($report['author_status']) ?>"
                                        >
                                            <i class="bi bi-eye"></i>
                                        </button>
                                        <button
                                            type="button"
                                            class="restrict-user-btn"
                                            title="<?= $report['author_status'] === 'blocked' ? 'Unblock User' : ($report['author_status'] !== 'active' ? 'User status cannot be changed' : ($report['author_role'] === 'admin' ? 'Administrator accounts cannot be restricted' : 'Restrict User')) ?>"
                                            aria-label="<?= $report['author_status'] === 'blocked' ? 'Unblock User' : ($report['author_status'] !== 'active' ? 'User status cannot be changed' : ($report['author_role'] === 'admin' ? 'Administrator account restriction unavailable' : 'Restrict User')) ?>"
                                            data-question-id="<?= e($report['question_id']) ?>"
                                            data-name="<?= e($report['author_name']) ?>"
                                            data-email="<?= e($report['author_email']) ?>"
                                            data-status="<?= e($report['author_status']) ?>"
                                            <?= !in_array($report['author_status'], ['active', 'blocked'], true) || $report['author_role'] === 'admin' || strcasecmp((string)$report['author_email'], (string)($_SESSION['admin_email'] ?? '')) === 0 ? 'disabled' : '' ?>
                                        >
                                            <i class="bi <?= $report['author_status'] === 'blocked' ? 'bi-person-check' : 'bi-person-slash' ?>"></i>
                                        </button>
                                    </div>
                                <?php else: ?>
                                    <span class="text-muted">Unavailable</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="report-actions">
                                    <button
                                        type="button"
                                        class="action-btn view-btn"
                                        title="View report details"
                                        aria-label="View report details"
                                        data-bs-toggle="modal"
                                        data-bs-target="#userReportedQuestionModal"
                                        data-report-id="<?= e($report['id']) ?>"
                                        data-question-id="<?= e($report['question_id']) ?>"
                                        data-question-title="<?= e($report['question_title'] ?: 'Question unavailable') ?>"
                                        data-question-description="<?= e($report['question_description'] ?: '') ?>"
                                        data-reporter="<?= e($report['reporter_name'] ?: 'User #' . $report['reported_by']) ?>"
                                        data-reporter-email="<?= e($report['reporter_email'] ?: 'Email unavailable') ?>"
                                        data-author="<?= e($report['author_name'] ?: 'Unknown User') ?>"
                                        data-reason="<?= e($report['reason']) ?>"
                                        data-description="<?= e($report['report_description']) ?>"
                                        data-status="<?= e($report['report_status']) ?>"
                                        data-note="<?= e($report['admin_note']) ?>"
                                        data-date="<?= e($report['reported_at']) ?>"
                                        data-reviewed="<?= e($report['reviewed_at']) ?>"
                                    >
                                        <i class="bi bi-eye"></i>
                                    </button>
                                    <?php if (!empty($report['question_id'])): ?>
                                        <form
                                            method="POST"
                                            data-confirm-title="Delete reported question?"
                                            data-confirm-message="Delete this reported question permanently? This cannot be undone."
                                            data-confirm-button="Delete Question"
                                            data-confirm-variant="btn-danger"
                                        >
                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                            <input type="hidden" name="action" value="delete_reported_question">
                                            <input type="hidden" name="report_id" value="<?= e($report['id']) ?>">
                                            <input type="hidden" name="return_search" value="<?= e($search) ?>">
                                            <input type="hidden" name="return_decision" value="<?= e($decision) ?>">
                                            <input type="hidden" name="return_page" value="<?= e($page) ?>">
                                            <input type="hidden" name="return_per_page" value="<?= e($perPage) ?>">
                                            <input type="hidden" name="return_report_search" value="<?= e($userReportSearch) ?>">
                                            <input type="hidden" name="return_report_status" value="<?= e($userReportStatus) ?>">
                                            <input type="hidden" name="return_report_page" value="<?= e($userReportPage) ?>">
                                            <input type="hidden" name="return_report_per_page" value="<?= e($userReportPerPage) ?>">
                                            <button type="submit" class="action-btn dismiss-btn" title="Delete content" aria-label="Delete content">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="8" class="empty-state">
                                <i class="bi bi-inbox"></i>
                                <p>No user-reported questions found.</p>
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
                        <input type="hidden" name="decision" value="<?= e($decision) ?>">
                        <input type="hidden" name="page" value="<?= e($page) ?>">
                        <input type="hidden" name="per_page" value="<?= e($perPage) ?>">
                        <input type="hidden" name="report_search" value="<?= e($userReportSearch) ?>">
                        <input type="hidden" name="report_status" value="<?= e($userReportStatus) ?>">
                        <label for="userQuestionReportsPerPage">Rows per page:</label>
                        <select id="userQuestionReportsPerPage" name="report_per_page" onchange="this.form.submit()">
                            <?php foreach ($allowedPageSizes as $pageSize): ?>
                                <option value="<?= e($pageSize) ?>" <?= $userReportPerPage === $pageSize ? 'selected' : '' ?>>
                                    <?= e($pageSize) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <span class="admin-pagination-summary">
                        Showing <?= $totalFilteredUserReports > 0 ? e($userReportOffset + 1) : 0 ?>
                        to <?= e(min($userReportOffset + $userReportPerPage, $totalFilteredUserReports)) ?>
                        of <?= e($totalFilteredUserReports) ?> entries
                    </span>
                </div>
                <nav class="admin-page-controls" aria-label="User-reported question pagination">
                    <?php foreach ([
                        'Previous' => $userReportPage - 1,
                        'Next' => $userReportPage + 1,
                    ] as $label => $targetPage): ?>
                        <?php if (($label === 'Previous' && $userReportPage > 1) || ($label === 'Next' && $userReportPage < $totalUserReportPages)): ?>
                            <a class="admin-pagination-link" href="?<?= e(http_build_query([
                                'search' => $search,
                                'decision' => $decision,
                                'page' => $page,
                                'per_page' => $perPage,
                                'report_search' => $userReportSearch,
                                'report_status' => $userReportStatus,
                                'report_per_page' => $userReportPerPage,
                                'report_page' => $targetPage,
                            ])) ?>#user-reported-questions"><?= e($label) ?></a>
                        <?php else: ?>
                            <span class="admin-pagination-link is-disabled" aria-disabled="true"><?= e($label) ?></span>
                        <?php endif; ?>
                        <?php if ($label === 'Previous'): ?>
                            <span class="admin-pagination-link is-current" aria-current="page">
                                <?= e($userReportPage) ?> / <?= e($totalUserReportPages) ?>
                            </span>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </nav>
            </div>
        </section>

        <!-- QUESTIONS PANEL -->

        <section class="reports-panel">

            <div class="reports-panel-header">

                <div>

                    <h4>AI-Flagged Questions</h4>

                    <p>
                        Review AI moderation results and manage question publication.
                    </p>

                </div>

            </div>


            <!-- SEARCH AND FILTER -->

            <form method="GET" class="report-filter-bar">
                <input type="hidden" name="per_page" value="<?= e($perPage) ?>">
                <input type="hidden" name="report_search" value="<?= e($userReportSearch) ?>">
                <input type="hidden" name="report_status" value="<?= e($userReportStatus) ?>">
                <input type="hidden" name="report_page" value="<?= e($userReportPage) ?>">
                <input type="hidden" name="report_per_page" value="<?= e($userReportPerPage) ?>">

                <div class="search-box">

                    <i class="bi bi-search"></i>

                    <input
                        type="search"
                        name="search"
                        placeholder="Search questions or authors..."
                        value="<?= e($search) ?>"
                    >

                </div>


                <select name="decision">

                    <option value="">All AI Decisions</option>

                    <?php foreach ($allowedDecisions as $item): ?>

                        <option
                            value="<?= e($item) ?>"
                            <?= $decision === $item ? 'selected' : '' ?>
                        >

                            <?= e(ucfirst(strtolower($item))) ?>

                        </option>

                    <?php endforeach; ?>

                </select>


                <button type="submit" class="filter-btn">

                    <i class="bi bi-funnel"></i>

                    Filter

                </button>


                <a href="reported-questions.php?<?= e(http_build_query([
                    'report_search' => $userReportSearch,
                    'report_status' => $userReportStatus,
                    'report_page' => $userReportPage,
                    'report_per_page' => $userReportPerPage,
                ])) ?>" class="reset-btn">
                    Reset
                </a>

            </form>


            <!-- QUESTIONS TABLE -->

            <div class="table-responsive">

                <table class="table reports-table">

                    <thead>

                        <tr>

                            <th>Question ID</th>
                            <th>Question</th>
                            <th>Author</th>
                            <th>AI Decision</th>
                            <th>Confidence</th>
                            <th>Submitted Date</th>
                            <th>User Actions</th>
                            <th>Action</th>

                        </tr>

                    </thead>


                    <tbody>

                    <?php if (!empty($questions)): ?>

                        <?php foreach ($questions as $question): ?>

                            <?php

                            $violations = json_decode(
                                $question['detected_violations'] ?? '[]',
                                true
                            );

                            if (!is_array($violations)) {
                                $violations = [];
                            }

                            $decisionLabel = ucfirst(
                                strtolower($question['ai_decision'] ?? 'Unknown')
                            );

                            ?>

                            <tr>

                                <!-- QUESTION ID -->

                                <td>
                                    #<?= e($question['question_id']) ?>
                                </td>


                                <!-- QUESTION -->

                                <td>

                                    <div class="question-cell">

                                        <strong>
                                            <?= e($question['question_title']) ?>
                                        </strong>

                                        <small>
                                            Category:
                                            <?= e($question['category'] ?: 'Not available') ?>
                                        </small>

                                    </div>

                                </td>


                                <!-- AUTHOR -->

                                <td>

                                    <div class="reporter-cell">

                                        <strong>
                                            <?= e($question['author_name'] ?: 'Unknown User') ?>
                                        </strong>

                                        <small>
                                            <?= e($question['author_email'] ?: 'Email unavailable') ?>
                                        </small>

                                    </div>

                                </td>


                                <!-- AI DECISION -->

                                <td>

                                    <span class="report-status <?= e(strtolower($question['ai_decision'])) ?>">

                                        <?= e($decisionLabel) ?>

                                    </span>

                                </td>


                                <!-- CONFIDENCE -->

                                <td>

                                    <?php if ($question['ai_confidence'] !== null): ?>

                                        <?= e(number_format(
                                            (float)$question['ai_confidence'] * 100,
                                            1
                                        )) ?>%

                                    <?php else: ?>

                                        <span class="text-muted">
                                            N/A
                                        </span>

                                    <?php endif; ?>

                                </td>


                                <!-- SUBMITTED DATE -->

                                <td>

                                    <?= e(
                                        date(
                                            'd M Y, h:i A',
                                            strtotime($question['submitted_at'])
                                        )
                                    ) ?>

                                </td>


                                <!-- USER ACTIONS -->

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
                                                data-question-id="<?= e($question['question_id']) ?>"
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

                                <!-- ACTIONS -->

                                <td>

                                    <div class="report-actions">

                                        <!-- VIEW BUTTON -->

                                        <button
                                            type="button"
                                            class="action-btn view-btn"
                                            title="View Question"
                                            data-bs-toggle="modal"
                                            data-bs-target="#questionModal"

                                            data-question-id="<?= e($question['question_id']) ?>"
                                            data-title="<?= e($question['question_title']) ?>"
                                            data-description="<?= e($question['question_description']) ?>"
                                            data-category="<?= e($question['category']) ?>"
                                            data-author="<?= e($question['author_name']) ?>"
                                            data-email="<?= e($question['author_email']) ?>"
                                            data-department="<?= e($question['author_department']) ?>"
                                            data-decision="<?= e($question['ai_decision']) ?>"
                                            data-confidence="<?= e($question['ai_confidence']) ?>"
                                            data-reason="<?= e($question['ai_reason']) ?>"
                                            data-language="<?= e($question['detected_language'] ?: moderationDetectedLanguage((string)$question['question_title'] . ' ' . (string)$question['question_description'])) ?>"
                                            data-translation="<?= e($question['translated_content'] ?: '') ?>"
                                            data-violations="<?= e(implode(', ', $violations)) ?>"
                                            data-model="<?= e($question['model']) ?>"
                                            data-api-status="<?= e($question['api_status']) ?>"
                                            data-date="<?= e($question['submitted_at']) ?>"
                                        >

                                            <i class="bi bi-eye"></i>

                                        </button>


                                        <!-- APPROVE BUTTON -->

                                        <form
                                            method="POST"
                                            data-confirm-title="Approve question?"
                                            data-confirm-message="Approve this question and make it visible to users?"
                                            data-confirm-button="Approve Question"
                                            data-confirm-variant="btn-success"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e($_SESSION['csrf_token']) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="question_id"
                                                value="<?= e($question['question_id']) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="approve"
                                            >

                                            <button
                                                type="submit"
                                                class="action-btn resolve-btn"
                                                title="Approve Question"
                                            >

                                                <i class="bi bi-check-lg"></i>

                                            </button>

                                        </form>


                                        <!-- REJECT BUTTON -->

                                        <form
                                            method="POST"
                                            data-confirm-title="Reject question?"
                                            data-confirm-message="Reject this question? It will remain hidden from users."
                                            data-confirm-button="Reject Question"
                                            data-confirm-variant="btn-danger"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e($_SESSION['csrf_token']) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="question_id"
                                                value="<?= e($question['question_id']) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="reject"
                                            >

                                            <button
                                                type="submit"
                                                class="action-btn dismiss-btn"
                                                title="Reject Question"
                                            >

                                                <i class="bi bi-x-lg"></i>

                                            </button>

                                        </form>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>


                    <?php else: ?>

                        <tr>

                            <td colspan="8" class="empty-state">

                                <i class="bi bi-inbox"></i>

                                <p>No AI-flagged questions found.</p>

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
                        <input type="hidden" name="decision" value="<?= e($decision) ?>">
                        <input type="hidden" name="report_search" value="<?= e($userReportSearch) ?>">
                        <input type="hidden" name="report_status" value="<?= e($userReportStatus) ?>">
                        <input type="hidden" name="report_page" value="<?= e($userReportPage) ?>">
                        <input type="hidden" name="report_per_page" value="<?= e($userReportPerPage) ?>">
                        <label for="reportedQuestionsPerPage">Rows per page:</label>
                        <select id="reportedQuestionsPerPage" name="per_page" onchange="this.form.submit()">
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
                <nav class="admin-page-controls" aria-label="Reported question pagination">
                    <?php if ($page > 1): ?>
                        <a class="admin-pagination-link" href="?<?= e(http_build_query([
                            'search' => $search,
                            'decision' => $decision,
                            'per_page' => $perPage,
                            'page' => $page - 1,
                            'report_search' => $userReportSearch,
                            'report_status' => $userReportStatus,
                            'report_page' => $userReportPage,
                            'report_per_page' => $userReportPerPage,
                        ])) ?>">Previous</a>
                    <?php else: ?>
                        <span class="admin-pagination-link is-disabled" aria-disabled="true">Previous</span>
                    <?php endif; ?>
                    <span class="admin-pagination-link is-current" aria-current="page"><?= e($page) ?> / <?= e($totalPages) ?></span>
                    <?php if ($page < $totalPages): ?>
                        <a class="admin-pagination-link" href="?<?= e(http_build_query([
                            'search' => $search,
                            'decision' => $decision,
                            'per_page' => $perPage,
                            'page' => $page + 1,
                            'report_search' => $userReportSearch,
                            'report_status' => $userReportStatus,
                            'report_page' => $userReportPage,
                            'report_per_page' => $userReportPerPage,
                        ])) ?>">Next</a>
                    <?php else: ?>
                        <span class="admin-pagination-link is-disabled" aria-disabled="true">Next</span>
                    <?php endif; ?>
                </nav>
            </div>

        </section>

    </main>

</div>


<!-- QUESTION DETAILS MODAL -->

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
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="question_id" id="restrictionQuestionId">
                    <input type="hidden" name="action" id="restrictionAction" value="restrict_user">
                    <input type="hidden" name="return_search" value="<?= e($search) ?>">
                    <input type="hidden" name="return_decision" value="<?= e($decision) ?>">
                    <input type="hidden" name="return_page" value="<?= e($page) ?>">
                    <input type="hidden" name="return_per_page" value="<?= e($perPage) ?>">
                    <input type="hidden" name="return_report_search" value="<?= e($userReportSearch) ?>">
                    <input type="hidden" name="return_report_status" value="<?= e($userReportStatus) ?>">
                    <input type="hidden" name="return_report_page" value="<?= e($userReportPage) ?>">
                    <input type="hidden" name="return_report_per_page" value="<?= e($userReportPerPage) ?>">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger" id="restrictionSubmit">Restrict User</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="userReportedQuestionModal" tabindex="-1" aria-labelledby="userReportedQuestionTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="userReportedQuestionTitle">Reported Question Details</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST">
                <div class="modal-body report-admin-modal-body">
                    <section class="report-admin-section">
                        <h6>Question Details</h6>
                        <div class="report-admin-grid">
                            <div class="detail-row"><strong>Report ID:</strong><span id="userReportDetailId"></span></div>
                            <div class="detail-row"><strong>Question ID:</strong><span id="userReportQuestionId"></span></div>
                            <div class="detail-section report-admin-wide"><strong>Question:</strong><p id="userReportQuestionTitle"></p></div>
                            <div class="detail-section report-admin-wide"><strong>Description:</strong><p id="userReportQuestionDescription"></p></div>
                        </div>
                    </section>
                    <hr>
                    <section class="report-admin-section">
                        <h6>Report Details</h6>
                        <div class="report-admin-grid">
                            <div class="detail-row"><strong>Reported By:</strong><span id="userReportReporter"></span></div>
                            <div class="detail-row"><strong>Reporter Email:</strong><span id="userReportReporterEmail"></span></div>
                            <div class="detail-row"><strong>Question Author:</strong><span id="userReportAuthor"></span></div>
                            <div class="detail-row"><strong>Reason:</strong><span id="userReportReason"></span></div>
                            <div class="detail-section report-admin-wide"><strong>Description:</strong><p id="userReportDescription"></p></div>
                            <div class="detail-row"><strong>Reported Date:</strong><span id="userReportDate"></span></div>
                            <div class="detail-row"><strong>Reviewed Date:</strong><span id="userReportReviewed"></span></div>
                        </div>
                    </section>
                    <hr>
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="action" value="update_report_status">
                    <input type="hidden" name="report_id" id="userReportUpdateId">
                    <input type="hidden" name="return_search" value="<?= e($search) ?>">
                    <input type="hidden" name="return_decision" value="<?= e($decision) ?>">
                    <input type="hidden" name="return_page" value="<?= e($page) ?>">
                    <input type="hidden" name="return_per_page" value="<?= e($perPage) ?>">
                    <input type="hidden" name="return_report_search" value="<?= e($userReportSearch) ?>">
                    <input type="hidden" name="return_report_status" value="<?= e($userReportStatus) ?>">
                    <input type="hidden" name="return_report_page" value="<?= e($userReportPage) ?>">
                    <input type="hidden" name="return_report_per_page" value="<?= e($userReportPerPage) ?>">
                    <div class="report-admin-action-grid">
                        <div class="mb-3">
                            <label for="userReportStatusSelect" class="form-label">Update Report Status</label>
                            <select name="report_status" id="userReportStatusSelect" class="form-select" required>
                                <?php foreach ($userReportStatuses as $reportStatus): ?>
                                    <option value="<?= e($reportStatus) ?>">
                                        <?= e(ucwords(str_replace('_', ' ', $reportStatus))) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label for="userReportAdminNote" class="form-label">Admin Note</label>
                            <textarea name="admin_note" id="userReportAdminNote" class="form-control" rows="2" placeholder="Enter admin remarks..."></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-primary">Update Report</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="questionModal" tabindex="-1">

    <div class="modal-dialog modal-lg modal-dialog-centered">

        <div class="modal-content">

            <div class="modal-header">

                <h5 class="modal-title">
                    Question Moderation Details
                </h5>

                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="modal"
                ></button>

            </div>


            <div class="modal-body">

                <!-- QUESTION DETAILS -->

                <div class="detail-section">

                    <h6>Question Details</h6>

                    <p>
                        <strong>Question ID:</strong>
                        <span id="modalQuestionId"></span>
                    </p>

                    <p>
                        <strong>Title:</strong>
                        <span id="modalTitle"></span>
                    </p>

                    <p>
                        <strong>Description:</strong>
                    </p>

                    <p
                        class="detail-description"
                        id="modalDescription"
                    ></p>

                    <p>
                        <strong>Category:</strong>
                        <span id="modalCategory"></span>
                    </p>

                </div>


                <hr>


                <!-- AUTHOR DETAILS -->

                <div class="detail-section">

                    <h6>Author Details</h6>

                    <p>
                        <strong>Author:</strong>
                        <span id="modalAuthor"></span>
                    </p>

                    <p>
                        <strong>Email:</strong>
                        <span id="modalEmail"></span>
                    </p>

                    <p>
                        <strong>Department:</strong>
                        <span id="modalDepartment"></span>
                    </p>

                </div>

                <hr>

                <!-- AI MODERATION DETAILS -->

                <div class="detail-section">

                    <h6>AI Moderation Details</h6>

                    <p>
                        <strong>AI Decision:</strong>
                        <span id="modalDecision"></span>
                    </p>

                    <p>
                        <strong>Confidence:</strong>
                        <span id="modalConfidence"></span>
                    </p>

                    <p>
                        <strong>Detected Language:</strong>
                        <span id="modalLanguage"></span>
                    </p>

                    <p>
                        <strong>English Meaning / Translation:</strong>
                    </p>
                    <p class="detail-description" id="modalTranslation"></p>

                    <p>
                        <strong>AI Reason:</strong>
                    </p>

                    <p
                        class="detail-description"
                        id="modalReason"
                    ></p>

                    <p>
                        <strong>Detected Violations:</strong>
                    </p>

                    <p
                        class="detail-description"
                        id="modalViolations"
                    ></p>

                    <p>
                        <strong>AI Model:</strong>
                        <span id="modalModel"></span>
                    </p>

                    <p>
                        <strong>API Status:</strong>
                        <span id="modalApiStatus"></span>
                    </p>

                    <p>
                        <strong>Moderation Date:</strong>
                        <span id="modalDate"></span>
                    </p>

                </div>


            </div>


            <div class="modal-footer">

                <button
                    type="button"
                    class="btn btn-secondary"
                    data-bs-dismiss="modal"
                >
                    Close
                </button>

            </div>

        </div>

    </div>

</div>

<div class="modal fade" id="actionConfirmationModal" tabindex="-1" aria-labelledby="actionConfirmationTitle" aria-describedby="actionConfirmationMessage" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="actionConfirmationTitle">Confirm action</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="actionConfirmationMessage"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="actionConfirmationSubmit">Continue</button>
            </div>
        </div>
    </div>
</div>


<!-- JAVASCRIPT -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js"></script>

<script src="../assets/js/admin.js"></script>
<script src="../assets/js/admin-confirmation.js"></script>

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


<script>

document.addEventListener('DOMContentLoaded', function () {

    const questionModal = document.getElementById('questionModal');

    if (!questionModal) {
        return;
    }

    questionModal.addEventListener('show.bs.modal', function (event) {

        const button = event.relatedTarget;

        if (!button) {
            return;
        }

        function setText(id, value) {

            const element = document.getElementById(id);

            if (element) {
                element.textContent = value || 'Not available';
            }

        }

        setText('modalQuestionId', button.dataset.questionId);
        setText('modalTitle', button.dataset.title);
        setText('modalDescription', button.dataset.description);
        setText('modalCategory', button.dataset.category);

        setText('modalAuthor', button.dataset.author);
        setText('modalEmail', button.dataset.email);
        setText('modalDepartment', button.dataset.department);

        setText('modalDecision', button.dataset.decision);

        const confidence = button.dataset.confidence;

        setText(
            'modalConfidence',
            confidence !== '' && confidence !== undefined
                ? (Number(confidence) * 100).toFixed(1) + '%'
                : 'Not available'
        );

        setText('modalReason', button.dataset.reason);
        setText('modalLanguage', button.dataset.language);
        setText('modalTranslation', button.dataset.translation);
        setText('modalViolations', button.dataset.violations);
        setText('modalModel', button.dataset.model);
        setText('modalApiStatus', button.dataset.apiStatus);
        setText('modalDate', button.dataset.date);

    });

});

</script>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const modal = document.getElementById('userReportedQuestionModal');

    if (!modal) {
        return;
    }

    modal.addEventListener('show.bs.modal', function (event) {
        const button = event.relatedTarget;
        if (!button) {
            return;
        }

        const fields = {
            userReportDetailId: 'reportId',
            userReportQuestionId: 'questionId',
            userReportQuestionTitle: 'questionTitle',
            userReportQuestionDescription: 'questionDescription',
            userReportReporter: 'reporter',
            userReportReporterEmail: 'reporterEmail',
            userReportAuthor: 'author',
            userReportReason: 'reason',
            userReportDescription: 'description',
            userReportDate: 'date',
            userReportReviewed: 'reviewed',
        };

        Object.keys(fields).forEach(function (fieldId) {
            const element = document.getElementById(fieldId);
            if (element) {
                element.textContent = button.dataset[fields[fieldId]] || 'Not available';
            }
        });

        document.getElementById('userReportUpdateId').value = button.dataset.reportId || '';
        document.getElementById('userReportStatusSelect').value = button.dataset.status || 'pending';
        document.getElementById('userReportAdminNote').value = button.dataset.note || '';
    });
});
</script>

</body>
</html>
