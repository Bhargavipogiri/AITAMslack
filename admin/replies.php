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
    : 'PENDING';
$allowedStatuses = ['PENDING', 'APPROVED', 'REJECTED', 'DELETED'];

if (!in_array($status, $allowedStatuses, true)) {
    $status = 'PENDING';
}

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
        || !in_array($action, ['approve', 'reject', 'delete'], true)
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

            if ($action === 'approve') {
                $update = $pdo->prepare(
                    'UPDATE answer_replies
                     SET publication_status = \'APPROVED\',
                         deleted_at = NULL
                     WHERE id = :id'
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
            } else {
                $update = $pdo->prepare(
                    'UPDATE answer_replies
                     SET publication_status = \'REJECTED\',
                         deleted_at = NOW()
                     WHERE id = :id'
                );
                $publicationStatus = 'REJECTED';
            }

            $update->execute([':id' => (int)$replyId]);

            if ($update->rowCount() > 0) {
                $activityAction = [
                    'approve' => ['approved', 'Administrator approved a reply', 'APPROVED'],
                    'reject' => ['hidden', 'Administrator hid a reply', 'REJECTED'],
                    'delete' => ['deleted', 'Administrator removed a reply', 'REJECTED']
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
            }

            $pdo->commit();
            $_SESSION['flash_message'] = 'Reply moderation saved.';
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Reply moderation failed: ' . $ex->getMessage());
            $_SESSION['flash_message'] =
                'Unable to save reply moderation.';
        }
    }

    header('Location: replies.php?status=' . rawurlencode($status));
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
     LIMIT 300"
);
$statement->execute($params);
$replies = $statement->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reply Moderation | AITAM Slack</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/root.css">
    <link rel="stylesheet" href="../assets/css/admin.css">
</head>
<body>
<?php include 'includes/sidebar.php'; ?>
<div class="main-content">
    <?php include 'includes/topbar.php'; ?>
    <main class="page-content">
        <div class="page-heading">
            <h2>Reply Moderation</h2>
            <p>Review, approve, reject, or remove answer replies.</p>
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

                                    <?php if ($reply['deleted_at'] === null): ?>
                                        <?php if ($reply['publication_status'] !== 'APPROVED'): ?>
                                            <button
                                                type="submit"
                                                name="action"
                                                value="approve"
                                                class="btn btn-sm btn-success"
                                            >
                                                Approve
                                            </button>
                                        <?php endif; ?>

                                        <?php if ($reply['publication_status'] !== 'REJECTED'): ?>
                                            <button
                                                type="submit"
                                                name="action"
                                                value="reject"
                                                class="btn btn-sm btn-warning"
                                            >
                                                Reject
                                            </button>
                                        <?php endif; ?>

                                        <button
                                            type="submit"
                                            name="action"
                                            value="delete"
                                            class="btn btn-sm btn-danger"
                                            onclick="return confirm('Delete this reply?')"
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
    </main>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
