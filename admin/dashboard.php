<?php
require_once __DIR__ . '/includes/auth.php';
require_admin();

$counts = [
    'users' => null,
    'active_users' => null,
    'blocked_users' => null,
    'questions' => null,
    'published_questions' => null,
    'answers' => null,
    'total_answers' => null,
    'reported_questions' => null,
    'reported_answers' => null,
];

try {
    $counts['users'] = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $counts['active_users'] = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE status = 'active'")->fetchColumn();
    $counts['blocked_users'] = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE status = 'blocked'")->fetchColumn();
    $counts['questions'] = (int)$pdo->query('SELECT COUNT(*) FROM questions')->fetchColumn();
    $counts['reported_questions'] = (int)$pdo->query('SELECT COUNT(*) FROM reported_questions')->fetchColumn();
    $counts['reported_answers'] = (int)$pdo->query('SELECT COUNT(*) FROM reported_answers')->fetchColumn();
} catch (PDOException $exception) {
    // Preserve independent metrics when one table or query is unavailable.
}

try {
    $counts['answers'] = (int)$pdo->query(
        "SELECT COUNT(*) FROM answers WHERE publication_status = 'APPROVED'"
    )->fetchColumn();
} catch (PDOException $exception) {
    // Keep the approved-answer metric unavailable if answer data cannot be queried.
}

try {
    $counts['published_questions'] = (int)$pdo->query(
        "SELECT COUNT(*)
         FROM questions q
         INNER JOIN moderation_events current_review
             ON current_review.id = (
                 SELECT MAX(me.id)
                 FROM moderation_events me
                 WHERE me.content_type = 'question'
                   AND me.content_id = q.id
             )
         WHERE current_review.publication_status = 'APPROVED'"
    )->fetchColumn();
} catch (PDOException $exception) {
    error_log('Dashboard published-question count failed: ' . $exception->getMessage());
}

try {
    $counts['total_answers'] = (int)$pdo->query(
        'SELECT COUNT(*) FROM answers'
    )->fetchColumn();
} catch (PDOException $exception) {
    error_log('Dashboard total-answer count failed: ' . $exception->getMessage());
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>AITAM-SLACK | Admin Dashboard</title>

    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css"
        rel="stylesheet">

    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
        rel="stylesheet">

    <!-- Root CSS -->
    <link rel="stylesheet" href="../assets/css/root.css">

    <!-- Admin CSS -->
    <link rel="stylesheet" href="../assets/css/admin.css">
</head>

<body>

    <!-- Sidebar -->
    <?php include 'includes/sidebar.php'; ?>

    <!-- Main Content -->
    <div class="main-content">

        <!-- Topbar -->
        <?php include 'includes/topbar.php'; ?>

        <!-- Page Content -->
        <main class="page-content">

            <div class="dashboard-header">
                <div>
                    <h3>Dashboard Overview</h3>
                    <p>Monitor and manage your College Connect community.</p>
                </div>
            </div>

            <div class="dashboard-cards">

                <a href="users.php" class="dashboard-card">
                    <div class="card-icon users-icon">
                        <i class="bi bi-people-fill"></i>
                    </div>
                    <div class="card-details">
                        <p>Total Users</p>
                        <h3><?= $counts['users'] === null ? 'Unavailable' : (int)$counts['users'] ?></h3>
                    </div>
                </a>

                <a href="users.php?status=active" class="dashboard-card">
                    <div class="card-icon users-icon">
                        <i class="bi bi-person-check-fill"></i>
                    </div>
                    <div class="card-details">
                        <p>Total Active Users</p>
                        <h3><?= $counts['active_users'] === null ? 'Unavailable' : (int)$counts['active_users'] ?></h3>
                    </div>
                </a>

                <a href="users.php?status=blocked" class="dashboard-card">
                    <div class="card-icon blocked-icon">
                        <i class="bi bi-person-x-fill"></i>
                    </div>
                    <div class="card-details">
                        <p>Blocked / Suspended Users</p>
                        <h3><?= $counts['blocked_users'] === null ? 'Unavailable' : (int)$counts['blocked_users'] ?></h3>
                    </div>
                </a>

                <a href="questions.php" class="dashboard-card">
                    <div class="card-icon questions-icon">
                        <i class="bi bi-chat-square-text-fill"></i>
                    </div>
                    <div class="card-details">
                        <p>Total Questions</p>
                        <h3><?= $counts['questions'] === null ? 'Unavailable' : (int)$counts['questions'] ?></h3>
                    </div>
                </a>

                <a href="questions.php" class="dashboard-card">
                    <div class="card-icon questions-icon">
                        <i class="bi bi-patch-check-fill"></i>
                    </div>
                    <div class="card-details">
                        <p>Published Questions</p>
                        <h3><?= $counts['published_questions'] === null ? 'Unavailable' : (int)$counts['published_questions'] ?></h3>
                    </div>
                </a>

                <a href="answers.php" class="dashboard-card">
                    <div class="card-icon answers-icon">
                        <i class="bi bi-chat-left-text"></i>
                    </div>
                    <div class="card-details">
                        <p>Total Answers</p>
                        <h3><?= $counts['total_answers'] === null ? 'Unavailable' : (int)$counts['total_answers'] ?></h3>
                    </div>
                </a>

                <a href="answers.php" class="dashboard-card">
                    <div class="card-icon answers-icon">
                        <i class="bi bi-chat-left-text-fill"></i>
                    </div>
                    <div class="card-details">
                        <p>Approved Answers</p>
                        <h3><?= $counts['answers'] === null ? 'Unavailable' : (int)$counts['answers'] ?></h3>
                    </div>
                </a>

                <a href="reported-questions.php" class="dashboard-card">
                    <div class="card-icon reported-icon">
                        <i class="bi bi-flag-fill"></i>
                    </div>
                    <div class="card-details">
                        <p>Reported Questions</p>
                        <h3><?= $counts['reported_questions'] === null ? 'Unavailable' : (int)$counts['reported_questions'] ?></h3>
                    </div>
                </a>

                <a href="reported-answers.php" class="dashboard-card">
                    <div class="card-icon reported-answers-icon">
                        <i class="bi bi-exclamation-triangle-fill"></i>
                    </div>
                    <div class="card-details">
                        <p>Reported Answers</p>
                        <h3><?= $counts['reported_answers'] === null ? 'Unavailable' : (int)$counts['reported_answers'] ?></h3>
                    </div>
                </a>

            </div>

        </main>
    </div>

    <!-- Bootstrap JavaScript -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js"></script>

    <!-- Custom JavaScript -->
    <script src="../assets/js/admin.js"></script>

</body>
</html>
