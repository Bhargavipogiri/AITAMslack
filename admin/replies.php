<?php
require_once __DIR__ . '/includes/auth.php';
require_admin();
require_once dirname(__DIR__) . '/includes/ai_helpers.php';
require_once dirname(__DIR__) . '/includes/reply_helpers.php';

function e(mixed $value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

$csrfToken = admin_csrf_token();
$message = $_SESSION['flash_message'] ?? '';
unset($_SESSION['flash_message']);

$status = is_string($_GET['status'] ?? null)
    ? $_GET['status']
    : 'APPROVED';
$allowedStatuses = ['APPROVED', 'PENDING', 'REJECTED', 'DELETED'];

if (!in_array($status, $allowedStatuses, true)) {
    $status = 'APPROVED';
}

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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $replyId = filter_var(
        $_POST['reply_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    $reportId = filter_var(
        $_POST['report_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    $action = is_string($_POST['action'] ?? null)
        ? $_POST['action']
        : '';
    $adminNote = is_string($_POST['admin_note'] ?? null)
        ? trim($_POST['admin_note'])
        : '';
    $submittedCsrf = is_string($_POST['csrf_token'] ?? null)
        ? $_POST['csrf_token']
        : null;

    if (!admin_csrf_verify($submittedCsrf)) {
        $_SESSION['flash_message'] =
            'Your session expired. Refresh and try again.';
    } elseif (in_array($action, ['dismiss_report', 'hide_reported_reply'], true)) {
        if ($reportId === false || mb_strlen($adminNote) > 2000) {
            $_SESSION['flash_message'] = 'Invalid reply report details.';
        } else {
            try {
                $pdo->beginTransaction();
                $reportLookup = $pdo->prepare(
                    'SELECT
                        rr.reply_id,
                        rr.report_status,
                        r.publication_status,
                        r.deleted_at
                     FROM reported_replies rr
                     INNER JOIN answer_replies r ON r.id = rr.reply_id
                     WHERE rr.id = :id
                     FOR UPDATE'
                );
                $reportLookup->execute([':id' => (int)$reportId]);
                $report = $reportLookup->fetch(PDO::FETCH_ASSOC);
                if (
                    !$report
                    || !in_array(
                        $report['report_status'],
                        ['pending', 'under_review'],
                        true
                    )
                ) {
                    throw new RuntimeException('This reply report is no longer pending.');
                }

                $replyId = (int)$report['reply_id'];
                $publicationStatus = (string)$report['publication_status'];
                if ($action === 'hide_reported_reply') {
                    if (
                        $report['deleted_at'] === null
                        && !softDeleteReply($pdo, $replyId)
                    ) {
                        throw new RuntimeException('The reported reply could not be hidden.');
                    }
                    $publicationStatus = 'REJECTED';
                }

                $reportStatus = $action === 'dismiss_report'
                    ? 'dismissed'
                    : 'resolved';
                $updateReport = $pdo->prepare(
                    'UPDATE reported_replies
                     SET report_status = :status,
                         admin_note = :admin_note,
                         reviewed_at = NOW()
                     WHERE id = :id
                       AND report_status IN (\'pending\', \'under_review\')'
                );
                $updateReport->execute([
                    ':status' => $reportStatus,
                    ':admin_note' => $adminNote !== '' ? $adminNote : null,
                    ':id' => (int)$reportId,
                ]);
                if ($updateReport->rowCount() !== 1) {
                    throw new RuntimeException('Reply report status was not updated.');
                }

                recordModerationEvent(
                    $pdo,
                    'reply',
                    $replyId,
                    'ADMIN',
                    $publicationStatus,
                    [],
                    (int)$_SESSION['admin_id'],
                    $action === 'dismiss_report' ? 'DISMISSED' : 'REJECTED'
                );
                $pdo->commit();
                $_SESSION['flash_message'] = $action === 'dismiss_report'
                    ? 'Reply report dismissed.'
                    : 'Reported reply hidden and report resolved.';
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Reply report review failed: ' . $ex->getMessage());
                $_SESSION['flash_message'] = 'Unable to update the reply report.';
            }
        }
    } elseif (
        $replyId === false
        || !in_array($action, ['approve', 'reject', 'delete', 'restore'], true)
    ) {
        $_SESSION['flash_message'] = 'Invalid reply review details.';
    } else {
        try {
            $pdo->beginTransaction();

            $lookup = $pdo->prepare(
                'SELECT id, publication_status, deleted_at
                 FROM answer_replies
                 WHERE id = :id
                 FOR UPDATE'
            );
            $lookup->execute([':id' => (int)$replyId]);
            $reply = $lookup->fetch(PDO::FETCH_ASSOC);

            if (!$reply) {
                throw new RuntimeException('Reply not found.');
            }

            if ($action === 'restore' && $reply['deleted_at'] === null) {
                throw new RuntimeException('Reply is not deleted.');
            }
            if ($action !== 'restore' && $reply['deleted_at'] !== null) {
                throw new RuntimeException('Deleted replies can only be restored.');
            }
            if (
                $action === 'approve'
                && !in_array($reply['publication_status'], ['REJECTED', 'PENDING'], true)
            ) {
                throw new RuntimeException('Only rejected or pending replies can be approved.');
            }

            if ($action === 'approve') {
                $update = $pdo->prepare(
                    'UPDATE answer_replies
                     SET publication_status = \'APPROVED\',
                         deleted_at = NULL
                     WHERE id = :id
                       AND publication_status = \'REJECTED\'
                       AND deleted_at IS NULL'
                );
                $publicationStatus = 'APPROVED';
            } elseif ($action === 'reject') {
                $update = $pdo->prepare(
                    'UPDATE answer_replies
                     SET publication_status = \'REJECTED\',
                         deleted_at = NULL
                     WHERE id = :id'
                );
                $publicationStatus = 'REJECTED';
            } elseif ($action === 'delete') {
                if (!softDeleteReply($pdo, (int)$replyId)) {
                    throw new RuntimeException('The reply thread could not be hidden.');
                }
                $update = null;
                $publicationStatus = 'REJECTED';
            } else {
                $update = $pdo->prepare(
                    'UPDATE answer_replies
                     SET publication_status = \'REJECTED\',
                         deleted_at = NULL
                     WHERE id = :id
                       AND deleted_at IS NOT NULL'
                );
                $publicationStatus = 'REJECTED';
            }

            if ($update !== null) {
                $update->execute([':id' => (int)$replyId]);
                if ($update->rowCount() !== 1) {
                    throw new RuntimeException('Reply status was not changed.');
                }
            }

            $adminDecision = [
                'approve' => 'APPROVED',
                'reject' => 'REJECTED',
                'delete' => 'DELETED',
                'restore' => 'RESTORED',
            ][$action];
            recordModerationEvent(
                $pdo,
                'reply',
                (int)$replyId,
                'ADMIN',
                $publicationStatus,
                [],
                (int)$_SESSION['admin_id'],
                $adminDecision
            );

            $pdo->commit();
            $_SESSION['flash_message'] = match ($action) {
                'approve' => 'Reply approved and published.',
                'restore' => 'Reply restored successfully. It remains hidden until approved.',
                default => 'Reply management saved.'
            };
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Reply management failed: ' . $ex->getMessage());
            $_SESSION['flash_message'] =
                'Unable to update reply.';
        }
    }

    header('Location: replies.php?' . http_build_query([
        'status' => $status,
        'page' => $page,
        'per_page' => $perPage
    ]));
    exit;
}

$conditions = [];
$params = [];

if ($status === 'DELETED') {
    $conditions[] = 'r.deleted_at IS NOT NULL';
} else {
    $conditions[] = 'r.publication_status = :status';
    $conditions[] = 'r.deleted_at IS NULL';
    $params[':status'] = $status;
}

$whereSql = 'WHERE ' . implode(' AND ', $conditions);

$countStatement = $pdo->prepare(
    "SELECT COUNT(*)
     FROM answer_replies r
     JOIN users u ON u.user_id = r.user_id
     JOIN answers a ON a.id = r.answer_id
     JOIN questions q ON q.id = a.question_id
     $whereSql"
);
$countStatement->execute($params);
$totalReplies = (int)$countStatement->fetchColumn();
$totalPages = max(1, (int)ceil($totalReplies / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$statement = $pdo->prepare(
    "SELECT
        r.id,
        r.answer_id,
        r.parent_id,
        r.content,
        r.publication_status,
        r.deleted_at,
        r.created_at,
        u.full_name AS author_name,
        u.role AS author_role,
        a.answer_text,
        q.question_title,
        ai.ai_decision AS validation_decision,
        ai.ai_reason AS validation_reason,
        ai.api_status AS validation_api_status
     FROM answer_replies r
     JOIN users u ON u.user_id = r.user_id
     JOIN answers a ON a.id = r.answer_id
     JOIN questions q ON q.id = a.question_id
     LEFT JOIN moderation_events ai
        ON ai.id = (
            SELECT MAX(me.id)
            FROM moderation_events me
            WHERE me.content_type = 'reply'
              AND me.content_id = r.id
              AND me.event_type = 'AI'
        )
     $whereSql
     ORDER BY r.created_at DESC, r.id DESC
     LIMIT $perPage OFFSET $offset"
);
$statement->execute($params);
$replies = $statement->fetchAll(PDO::FETCH_ASSOC);

$reportedRepliesStatement = $pdo->query(
    "SELECT
        rr.id AS report_id,
        rr.reply_id,
        rr.reported_by,
        rr.reason,
        rr.report_description,
        rr.reported_at,
        r.parent_id,
        r.content,
        r.publication_status,
        a.answer_text,
        q.question_title,
        reporter.full_name AS reporter_name,
        author.full_name AS author_name
     FROM reported_replies rr
     INNER JOIN answer_replies r ON r.id = rr.reply_id
     INNER JOIN answers a ON a.id = r.answer_id
     INNER JOIN questions q ON q.id = a.question_id
     LEFT JOIN users reporter ON reporter.user_id = rr.reported_by
     LEFT JOIN users author ON author.user_id = r.user_id
     WHERE rr.report_status IN ('pending', 'under_review')
     ORDER BY rr.reported_at DESC, rr.id DESC
     LIMIT 50"
);
$pendingReplyReports = $reportedRepliesStatement->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reply Management | AITAM Slack</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/root.css">
    <link rel="stylesheet" href="../assets/css/admin.css">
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
    <main class="page-content">
        <div class="page-heading">
            <h2>Reply Management</h2>
            <p>View published replies or reject and remove inappropriate content.</p>
        </div>

        <?php if (is_string($message) && $message !== ''): ?>
            <div class="alert alert-info"><?= e($message) ?></div>
        <?php endif; ?>

        <section class="mb-4">
            <h3>Pending reply reports (<?= e(count($pendingReplyReports)) ?>)</h3>
            <?php if ($pendingReplyReports === []): ?>
                <p>No pending reply reports.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-striped align-middle">
                        <thead>
                        <tr>
                            <th>Reported reply</th>
                            <th>Report</th>
                            <th>Reporter</th>
                            <th>Actions</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($pendingReplyReports as $report): ?>
                            <tr>
                                <td class="text-break" style="max-width: 380px">
                                    <strong><?= e($report['author_name'] ?? 'User') ?></strong>
                                    <div><?= e($report['content']) ?></div>
                                    <?php if ($report['parent_id'] !== null): ?>
                                        <div class="small text-muted">
                                            Nested under reply #<?= e($report['parent_id']) ?>
                                        </div>
                                    <?php endif; ?>
                                    <div class="small text-muted">
                                        <?= e($report['question_title']) ?>
                                    </div>
                                </td>
                                <td class="text-break" style="max-width: 280px">
                                    <strong><?= e($report['reason']) ?></strong>
                                    <div><?= e($report['report_description']) ?></div>
                                    <div class="small text-muted">
                                        <?= e($report['reported_at']) ?>
                                    </div>
                                </td>
                                <td><?= e($report['reporter_name'] ?? 'User') ?></td>
                                <td>
                                    <form method="POST" class="d-grid gap-2">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                        <input type="hidden" name="report_id" value="<?= e($report['report_id']) ?>">
                                        <textarea
                                            name="admin_note"
                                            maxlength="2000"
                                            class="form-control"
                                            rows="2"
                                            aria-label="Administrator note"
                                            placeholder="Optional moderator note"
                                        ></textarea>
                                        <button
                                            type="submit"
                                            name="action"
                                            value="hide_reported_reply"
                                            class="btn btn-sm btn-danger"
                                        >Hide reply and resolve</button>
                                        <button
                                            type="submit"
                                            name="action"
                                            value="dismiss_report"
                                            class="btn btn-sm btn-secondary"
                                        >Dismiss report</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <form method="GET" class="d-flex gap-2 mb-4">
            <select name="status" class="form-select" style="max-width: 240px">
                <?php foreach ($allowedStatuses as $option): ?>
                    <option
                        value="<?= e($option) ?>"
                        <?= $status === $option ? 'selected' : '' ?>
                    >
                        <?= e(ucfirst(strtolower($option))) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <input type="hidden" name="per_page" value="<?= e($perPage) ?>">
            <button type="submit" class="btn btn-primary">Filter</button>
        </form>

        <div class="table-responsive">
            <table class="table table-striped align-middle">
                <thead>
                <tr>
                    <th>Reply</th>
                    <th>Answer / Question</th>
                    <th>Author</th>
                    <th>Status</th>
                    <th>AI validation</th>
                    <th>Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php if ($replies === []): ?>
                    <tr>
                        <td colspan="6" class="text-center">
                            No replies found.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($replies as $reply): ?>
                        <tr>
                            <td class="text-break" style="max-width: 360px">
                                <?= e($reply['content']) ?>
                                <?php if ($reply['parent_id'] !== null): ?>
                                    <div class="small text-muted">
                                        Nested under reply #<?= e($reply['parent_id']) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="text-break" style="max-width: 320px">
                                <strong><?= e($reply['question_title']) ?></strong>
                                <div class="small text-muted">
                                    <?= e(mb_substr((string)$reply['answer_text'], 0, 120)) ?>
                                </div>
                            </td>
                            <td>
                                <?= e($reply['author_name']) ?>
                                <div class="small text-muted">
                                    <?= e($reply['author_role']) ?>
                                </div>
                            </td>
                            <td>
                                <?php if ($reply['deleted_at'] !== null): ?>
                                    <span class="badge text-bg-secondary">Deleted</span>
                                <?php else: ?>
                                    <span class="badge text-bg-info">
                                        <?= e($reply['publication_status']) ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="text-break" style="max-width: 260px">
                                <?= e($reply['validation_decision'] ?? 'Not recorded') ?>
                                <?php if (is_string($reply['validation_api_status'] ?? null)): ?>
                                    <div class="small text-muted">
                                        <?= e($reply['validation_api_status']) ?>
                                    </div>
                                <?php endif; ?>
                                <?php if (is_string($reply['validation_reason'] ?? null)): ?>
                                    <div><?= e($reply['validation_reason']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <form method="POST" class="d-flex flex-wrap gap-2">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="reply_id" value="<?= e($reply['id']) ?>">

                                    <?php if ($reply['deleted_at'] !== null): ?>
                                        <button
                                            type="submit"
                                            name="action"
                                            value="restore"
                                            class="btn btn-sm btn-success"
                                            title="Restore reply"
                                            data-confirm-title="Restore reply?"
                                            data-confirm-message="Restore this reply? It will remain hidden until approved."
                                            data-confirm-button="Restore Reply"
                                            data-confirm-variant="btn-success"
                                        >
                                            <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
                                            Restore
                                        </button>
                                    <?php else: ?>
                                        <?php if ($reply['publication_status'] === 'REJECTED'): ?>
                                            <button
                                                type="submit"
                                                name="action"
                                                value="approve"
                                                class="btn btn-sm btn-success"
                                                title="Approve reply"
                                                data-confirm-title="Approve reply?"
                                                data-confirm-message="Approve this reply and make it visible to users?"
                                                data-confirm-button="Approve Reply"
                                                data-confirm-variant="btn-success"
                                            >
                                                <i class="bi bi-check-lg" aria-hidden="true"></i>
                                                Approve
                                            </button>
                                        <?php else: ?>
                                            <button
                                                type="submit"
                                                name="action"
                                                value="reject"
                                                class="btn btn-sm btn-warning"
                                                data-confirm-title="Confirm reply rejection"
                                                data-confirm-message="Reject this reply? It will be hidden from users."
                                                data-confirm-button="Reject Reply"
                                                data-confirm-variant="btn-warning"
                                            >
                                                Reject
                                            </button>
                                        <?php endif; ?>

                                        <button
                                            type="submit"
                                            name="action"
                                            value="delete"
                                            class="btn btn-sm btn-danger"
                                            data-confirm-title="Confirm reply deletion"
                                            data-confirm-message="Hide this reply and its nested replies? Existing records will be preserved."
                                            data-confirm-button="Delete Reply"
                                            data-confirm-variant="btn-danger"
                                        >
                                            Delete
                                        </button>
                                    <?php endif; ?>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="admin-pagination">
            <div class="admin-pagination-left">
                <form method="GET" class="admin-pagination-size">
                    <input type="hidden" name="status" value="<?= e($status) ?>">
                    <label for="repliesPerPage">Rows per page:</label>
                    <select id="repliesPerPage" name="per_page" onchange="this.form.submit()">
                        <?php foreach ($allowedPageSizes as $pageSize): ?>
                            <option value="<?= e($pageSize) ?>" <?= $perPage === $pageSize ? 'selected' : '' ?>>
                                <?= e($pageSize) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <span class="admin-pagination-summary">
                    Showing <?= $totalReplies > 0 ? e($offset + 1) : 0 ?>
                    to <?= e(min($offset + $perPage, $totalReplies)) ?>
                    of <?= e($totalReplies) ?> entries
                </span>
            </div>
            <nav class="admin-page-controls" aria-label="Reply table pagination">
                <?php if ($page > 1): ?>
                    <a class="admin-pagination-link" href="?<?= e(http_build_query([
                        'status' => $status,
                        'per_page' => $perPage,
                        'page' => $page - 1
                    ])) ?>">Previous</a>
                <?php else: ?>
                    <span class="admin-pagination-link is-disabled" aria-disabled="true">Previous</span>
                <?php endif; ?>
                <span class="admin-pagination-link is-current" aria-current="page">
                    <?= e($page) ?> / <?= e($totalPages) ?>
                </span>
                <?php if ($page < $totalPages): ?>
                    <a class="admin-pagination-link" href="?<?= e(http_build_query([
                        'status' => $status,
                        'per_page' => $perPage,
                        'page' => $page + 1
                    ])) ?>">Next</a>
                <?php else: ?>
                    <span class="admin-pagination-link is-disabled" aria-disabled="true">Next</span>
                <?php endif; ?>
            </nav>
        </div>
    </main>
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
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js"></script>
<script src="../assets/js/admin-confirmation.js"></script>
</body>
</html>
