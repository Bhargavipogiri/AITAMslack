<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (!isset($_SESSION['user_id'])) {
    redirect('login.php');
}

$userId = (int)$_SESSION['user_id'];
$activeTab = $_GET['tab'] ?? 'questions';
if (!in_array($activeTab, ['questions', 'answers', 'community'], true)) {
    $activeTab = 'questions';
}

$questions = [];
$answers = [];
$recentActivity = [];
$points = 0;
$databaseError = '';

try {
    $questionStmt = db()->prepare(
        "SELECT q.id, q.question_title, q.question_description, q.category,
                q.publication_status, q.created_at,
                (SELECT COUNT(*)
                 FROM answers a
                 WHERE a.question_id = q.id
                   AND a.publication_status = 'APPROVED') AS reply_count
         FROM questions q
         WHERE q.user_id = :user_id
           AND q.publication_status = 'APPROVED'
         ORDER BY q.created_at DESC, q.id DESC"
    );
    $questionStmt->execute([':user_id' => (int)$_SESSION['user_id']]);
    $questions = $questionStmt->fetchAll(PDO::FETCH_ASSOC);

    $answerStmt = db()->prepare(
        "SELECT a.id, a.answer_text, a.publication_status, a.created_at,
                q.id AS question_id, q.question_title
         FROM answers a
         INNER JOIN questions q ON q.id = a.question_id
         WHERE a.user_id = :user_id
           AND a.publication_status = 'APPROVED'
           AND q.publication_status = 'APPROVED'
         ORDER BY a.created_at DESC, a.id DESC"
    );
    $answerStmt->execute([':user_id' => (int)$_SESSION['user_id']]);
    $answers = $answerStmt->fetchAll(PDO::FETCH_ASSOC);

    $userStmt = db()->prepare(
        'SELECT points FROM users WHERE user_id = :user_id LIMIT 1'
    );
    $userStmt->execute([':user_id' => (int)$_SESSION['user_id']]);
    $points = (int)$userStmt->fetchColumn();

    $activityStmt = db()->prepare(
        "SELECT activity_type, title, created_at
         FROM (
             SELECT 'Question' AS activity_type,
                    question_title AS title,
                    created_at
             FROM questions
             WHERE user_id = :question_user_id
               AND publication_status = 'APPROVED'
             UNION ALL
             SELECT 'Answer' AS activity_type,
                    q.question_title AS title,
                    a.created_at
             FROM answers a
             INNER JOIN questions q ON q.id = a.question_id
             WHERE a.user_id = :answer_user_id
               AND a.publication_status = 'APPROVED'
               AND q.publication_status = 'APPROVED'
         ) AS user_activity
         ORDER BY created_at DESC
         LIMIT 8"
    );
    $activityStmt->execute([
        ':question_user_id' => (int)$_SESSION['user_id'],
        ':answer_user_id' => (int)$_SESSION['user_id'],
    ]);
    $recentActivity = $activityStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $error) {
    error_log('Questions history load error: ' . $error->getMessage());
    $databaseError = 'Unable to load your questions history right now. Please try again later.';
}

$formatDate = static function ($value): string {
    $timestamp = is_string($value) ? strtotime($value) : false;
    return $timestamp === false ? 'Date unavailable' : date('M j, Y', $timestamp);
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Questions History | AITAM Slack</title>
    <link rel="stylesheet" href="./assets/css/root.css">
    <style>
        * { box-sizing: border-box; }
        body { font-family: var(--font-family-base); }
        .history-page {
            width: min(100% - 32px, 920px);
            margin: 40px auto;
        }
        .history-tabs {
            display: flex;
            gap: 4px;
            width: fit-content;
            max-width: 100%;
            margin-bottom: 28px;
            padding: 5px;
            border: 1px solid var(--border-default);
            border-radius: var(--radius-lg);
            background: var(--bg-surface-muted);
        }
        .history-tabs a {
            padding: 10px 18px;
            border-radius: var(--radius-md);
            color: var(--text-secondary);
            font-size: 14px;
            font-weight: 700;
            text-decoration: none;
            transition: background-color var(--transition-fast), color var(--transition-fast);
        }
        .history-tabs a[aria-current="page"] {
            background: var(--bg-surface);
            color: var(--color-primary);
            box-shadow: var(--shadow-sm);
        }
        .section-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 18px;
        }
        .section-heading h1 {
            margin: 0;
            color: var(--text-primary);
            font-size: 24px;
        }
        .count-badge, .category-badge, .status-badge {
            display: inline-flex;
            align-items: center;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
        }
        .count-badge {
            padding: 8px 13px;
            border: 1px solid var(--border-default);
            background: var(--bg-surface);
            color: var(--text-secondary);
            white-space: nowrap;
        }
        .history-list { display: grid; gap: 14px; }
        .history-card, .community-card, .empty-state, .error-message {
            border: 1px solid var(--border-default);
            border-radius: var(--radius-lg);
            background: var(--bg-surface);
            box-shadow: var(--shadow-sm);
        }
        .history-card { padding: 20px; }
        .card-heading {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 12px;
        }
        .category-badge {
            padding: 6px 10px;
            background: var(--bg-surface-muted);
            color: var(--color-primary);
            letter-spacing: .04em;
            text-transform: uppercase;
        }
        .status-badge { padding: 6px 10px; text-transform: capitalize; }
        .status-pending { background: #fef3c7; color: #92400e; }
        .status-rejected { background: #fee2e2; color: #991b1b; }
        .history-card h2 {
            margin: 12px 0 8px;
            color: var(--text-primary);
            font-size: 18px;
            line-height: 1.45;
            overflow-wrap: anywhere;
        }
        .history-card p {
            margin: 0;
            color: var(--text-secondary);
            line-height: 1.65;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
        }
        .card-meta {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px 18px;
            margin-top: 18px;
            color: var(--text-muted);
            font-size: 13px;
        }
        .card-date { margin-left: auto; }
        .empty-state, .error-message { padding: 22px; color: var(--text-secondary); }
        .error-message { border-color: var(--color-danger); }
        .community-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 24px;
        }
        .community-card { padding: 18px; }
        .community-card span { display: block; color: var(--text-secondary); font-size: 14px; }
        .community-card strong { display: block; margin-top: 8px; color: var(--color-primary); font-size: 25px; }
        .activity-list { display: grid; gap: 10px; }
        .activity-item {
            display: flex;
            justify-content: space-between;
            gap: 16px;
            padding: 14px 0;
            border-bottom: 1px solid var(--border-default);
            color: var(--text-primary);
        }
        .activity-item:last-child { border-bottom: 0; }
        .activity-item small { color: var(--text-muted); white-space: nowrap; }
        @media (max-width: 600px) {
            .history-page { margin: 24px auto; }
            .history-tabs { width: 100%; }
            .history-tabs a { flex: 1; padding: 9px 8px; text-align: center; }
            .history-card { padding: 16px; }
            .card-date { margin-left: 0; }
            .community-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<?php include __DIR__ . '/nav.php'; ?>
<main class="history-page">
    <nav class="history-tabs" aria-label="My activity">
        <?php foreach (['questions' => 'Questions', 'answers' => 'Answers', 'community' => 'Community'] as $tab => $label): ?>
            <a href="questions-history.php?tab=<?= e($tab) ?>"<?= $activeTab === $tab ? ' aria-current="page"' : '' ?>>
                <?= e($label) ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <?php if ($databaseError !== ''): ?>
        <div class="error-message" role="alert"><?= e($databaseError) ?></div>
    <?php elseif ($activeTab === 'questions'): ?>
        <section aria-labelledby="questions-heading">
            <div class="section-heading">
                <h1 id="questions-heading">| My Questions</h1>
                <span class="count-badge"><?= e((string)count($questions)) ?> <?= count($questions) === 1 ? 'Question' : 'Questions' ?></span>
            </div>
            <?php if ($questions): ?>
                <div class="history-list">
                    <?php foreach ($questions as $question): ?>
                        <?php
                        $status = strtoupper((string)($question['publication_status'] ?? ''));
                        $statusClass = $status === 'PENDING' ? 'status-pending' : 'status-rejected';
                        ?>
                        <article class="history-card">
                            <div class="card-heading">
                                <span class="category-badge"><?= e($question['category'] ?: 'General') ?></span>
                                <?php if (in_array($status, ['PENDING', 'REJECTED'], true)): ?>
                                    <span class="status-badge <?= e($statusClass) ?>"><?= e(strtolower($status)) ?></span>
                                <?php endif; ?>
                            </div>
                            <h2><?= e($question['question_title']) ?></h2>
                            <p><?= e($question['question_description']) ?></p>
                            <div class="card-meta">
                                <span>♡ 0 Likes</span>
                                <span>○ <?= e((string)$question['reply_count']) ?> Replies</span>
                                <time class="card-date" datetime="<?= e((string)$question['created_at']) ?>"><?= e($formatDate($question['created_at'])) ?></time>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="empty-state">You haven’t asked any questions yet.</div>
            <?php endif; ?>
        </section>
    <?php elseif ($activeTab === 'answers'): ?>
        <section aria-labelledby="answers-heading">
            <div class="section-heading">
                <h1 id="answers-heading">| My Answers</h1>
                <span class="count-badge"><?= e((string)count($answers)) ?> <?= count($answers) === 1 ? 'Answer' : 'Answers' ?></span>
            </div>
            <?php if ($answers): ?>
                <div class="history-list">
                    <?php foreach ($answers as $answer): ?>
                        <?php
                        $status = strtoupper((string)($answer['publication_status'] ?? ''));
                        $statusClass = $status === 'PENDING' ? 'status-pending' : 'status-rejected';
                        ?>
                        <article class="history-card">
                            <div class="card-heading">
                                <span class="category-badge">Answer</span>
                                <?php if (in_array($status, ['PENDING', 'REJECTED'], true)): ?>
                                    <span class="status-badge <?= e($statusClass) ?>"><?= e(strtolower($status)) ?></span>
                                <?php endif; ?>
                            </div>
                            <h2><?= e($answer['question_title']) ?></h2>
                            <p><?= e($answer['answer_text']) ?></p>
                            <div class="card-meta">
                                <span>Answer to question #<?= e((string)$answer['question_id']) ?></span>
                                <time class="card-date" datetime="<?= e((string)$answer['created_at']) ?>"><?= e($formatDate($answer['created_at'])) ?></time>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="empty-state">You haven’t submitted any answers yet.</div>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <section aria-labelledby="community-heading">
            <div class="section-heading">
                <h1 id="community-heading">| Community</h1>
            </div>
            <div class="community-grid">
                <div class="community-card"><span>Questions asked</span><strong><?= e((string)count($questions)) ?></strong></div>
                <div class="community-card"><span>Answers given</span><strong><?= e((string)count($answers)) ?></strong></div>
                <div class="community-card"><span>Points</span><strong><?= e((string)$points) ?></strong></div>
            </div>
            <h2>Recent activity</h2>
            <?php if ($recentActivity): ?>
                <div class="activity-list">
                    <?php foreach ($recentActivity as $activity): ?>
                        <div class="activity-item">
                            <span><?= e($activity['activity_type']) ?>: <?= e($activity['title']) ?></span>
                            <small><?= e($formatDate($activity['created_at'])) ?></small>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="empty-state">Your recent activity will appear here.</div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
<?php include __DIR__ . '/footer.php'; ?>
</body>
</html>
