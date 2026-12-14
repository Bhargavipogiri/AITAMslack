<?php
require_once __DIR__ . '/includes/auth.php';
require_admin();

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
$allowedStatuses = ['APPROVED', 'REJECTED', 'DELETED'];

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
    $action = $_POST['action'] ?? '';
    $submittedCsrf = is_string($_POST['csrf_token'] ?? null)
        ? $_POST['csrf_token']
        : null;

    if (!admin_csrf_verify($submittedCsrf)) {
        $_SESSION['flash_message'] =
            'Your session expired. Refresh and try again.';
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
            if ($action === 'approve' && $reply['publication_status'] !== 'REJECTED') {
                throw new RuntimeException('Only rejected replies can be approved.');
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
                $update = $pdo->prepare(
                    'UPDATE answer_replies
                     SET publication_status = \'REJECTED\',
                         deleted_at = NOW()
                     WHERE id = :id'
                );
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

            $update->execute([':id' => (int)$replyId]);

            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Reply status was not changed.');
            }

            $activityAction = [
                'approve' => ['approved', 'Administrator approved a reply', 'APPROVED'],
                'reject' => ['hidden', 'Administrator hid a reply', 'REJECTED'],
                'delete' => ['deleted', 'Administrator removed a reply', 'REJECTED'],
                'restore' => ['restored', 'Administrator restored a reply', 'REJECTED']
            ][$action];
            $activity = $pdo->prepare(
                'INSERT INTO admin_activity_logs
                    (admin_id, module, action_type, target_id, description, old_values, new_values, ip_address)
                 VALUES
                    (:admin_id, :module, :action_type, :target_id, :description, :old_values, :new_values, :ip_address)'
            );
            $activity->execute([
                ':admin_id' => (int)$_SESSION['admin_id'],
                ':module' => 'replies',
                ':action_type' => $activityAction[0],
                ':target_id' => (int)$replyId,
                ':description' => $activityAction[1],
                ':old_values' => json_encode(
                    [
                        'publication_status' => $reply['publication_status'],
                        'is_deleted' => $reply['deleted_at'] !== null
                    ],
                    JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                ),
                ':new_values' => json_encode(
                    [
                        'publication_status' => $publicationStatus,
                        'is_deleted' => $action === 'delete'
                    ],
                    JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
                ),
                ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
            ]);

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
        q.question_title
     FROM answer_replies r
     JOIN users u ON u.user_id = r.user_id
     JOIN answers a ON a.id = r.answer_id
     JOIN questions q ON q.id = a.question_id
     $whereSql
     ORDER BY r.created_at DESC, r.id DESC
     LIMIT $perPage OFFSET $offset"
);
$statement->execute($params);
$replies = $statement->fetchAll(PDO::FETCH_ASSOC);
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
                    <th>Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php if ($replies === []): ?>
                    <tr>
                        <td colspan="5" class="text-center">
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
                                            data-confirm-message="Delete this reply permanently?"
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
