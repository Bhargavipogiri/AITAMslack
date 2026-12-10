<?php

require_once __DIR__ . '/includes/bootstrap.php';

$questions = [];
$publicQuestionCount = 0;
$filteredQuestionCount = 0;
$databaseError = '';
$successMessage = '';

$perPage = 10;
$pageNumber = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
if ($pageNumber === false || $pageNumber === null || $pageNumber < 1) {
    $pageNumber = 1;
}
$totalPages = 1;

$searchTerm = isset($_GET['q']) && is_string($_GET['q'])
    ? trim($_GET['q'])
    : '';
$categories = ['Admissions', 'Academics', 'Placements', 'Campus Life'];
$selectedCategory = isset($_GET['category']) && is_string($_GET['category'])
    ? trim($_GET['category'])
    : '';

if (!in_array($selectedCategory, $categories, true)) {
    $selectedCategory = '';
}

$hasActiveFilters = $searchTerm !== '' || $selectedCategory !== '';

/* =====================================
   HELPER FUNCTION
===================================== */

if (!function_exists('e')) {
    function e($value) {
        return htmlspecialchars(
            (string)($value ?? ''),
            ENT_QUOTES,
            'UTF-8'
        );
    }
}

/* =====================================
   SUCCESS MESSAGE
===================================== */

if (!empty($_SESSION['flash']['success'])) {
    $successMessage = $_SESSION['flash']['success'];
    unset($_SESSION['flash']['success']);
}

/* =====================================
   HELPER FOR PAGINATION URLS
===================================== */

$buildPageUrl = static function (int $targetPage) use ($searchTerm, $selectedCategory): string {
    $params = ['page' => max(1, $targetPage)];

    if ($searchTerm !== '') {
        $params['q'] = $searchTerm;
    }
    if ($selectedCategory !== '') {
        $params['category'] = $selectedCategory;
    }

    return 'question-history.php?' . http_build_query($params);
};

/* =====================================
   FETCH PUBLIC QUESTIONS WITH PAGINATION
===================================== */

<<<<<<< HEAD
try {
    // 1. Overall public approved question count
    $publicQuestionCount = (int) db()
        ->query("SELECT COUNT(*) FROM questions WHERE publication_status = 'APPROVED'")
        ->fetchColumn();

    // 2. Build WHERE clause for active search/category filters
    $whereClauses = ["q.publication_status = 'APPROVED'"];

    if ($searchTerm !== '') {
        $whereClauses[] = "(q.question_title LIKE :search_title OR q.question_description LIKE :search_description)";
    }

    if ($selectedCategory !== '') {
        $whereClauses[] = "q.category = :category";
    }

    $whereSql = implode(' AND ', $whereClauses);

    // 3. Count matching questions for pagination calculation
    $filteredCountSql = "SELECT COUNT(*) FROM questions q WHERE {$whereSql}";
    $filteredCountStmt = db()->prepare($filteredCountSql);

    if ($searchTerm !== '') {
        $searchPattern = '%' . $searchTerm . '%';
        $filteredCountStmt->bindValue(':search_title', $searchPattern, PDO::PARAM_STR);
        $filteredCountStmt->bindValue(':search_description', $searchPattern, PDO::PARAM_STR);
    }

    if ($selectedCategory !== '') {
        $filteredCountStmt->bindValue(':category', $selectedCategory, PDO::PARAM_STR);
    }

    $filteredCountStmt->execute();
    $filteredQuestionCount = (int) $filteredCountStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($filteredQuestionCount / $perPage));
    if ($pageNumber > $totalPages) {
        $pageNumber = $totalPages;
    }
    $offset = ($pageNumber - 1) * $perPage;

    // 4. Fetch current page of 10 questions
    $sql = "
        SELECT
            q.id,
            q.user_id,
            q.question_title,
            q.question_description,
            q.category,
            q.status,
            q.publication_status,
            q.created_at,
            COALESCE(
                NULLIF(u.full_name, ''),
                CONCAT('User #', q.user_id)
            ) AS user_name,
            u.profile_image
        FROM questions q
        LEFT JOIN users u
            ON u.user_id = q.user_id
        WHERE {$whereSql}
        ORDER BY
            q.created_at DESC,
            q.id DESC
        LIMIT :limit OFFSET :offset
    ";
=======
if ($currentUserId === false || $currentUserId === null) {

    $databaseError = 'Unable to identify your account. Please log in again.';

} else {

    try {

        $sql = "
            SELECT
                q.id,
                q.user_id,
                q.question_title,
                q.question_description,
                q.category,
                q.status,
                q.created_at,

                validation.result_code AS validation_result,
                validation.reason AS validation_reason,
                validation.category AS validation_category,
                validation.api_status AS validation_api_status,

<<<<<<< HEAD
                COALESCE(
                    current_review.publication_status,
                    'PENDING'
                ) AS publication_status,

                COALESCE(
                    NULLIF(u.full_name, ''),
                    CONCAT('User #', q.user_id)
                ) AS user_name

            FROM questions q
=======
        LEFT JOIN moderation_events current_review
            ON current_review.id = (
                SELECT MAX(me.id)
                FROM moderation_events me
                WHERE me.content_type = 'question'
                  AND me.content_id = q.id
            )
        LEFT JOIN qa_validation_results validation
            ON validation.id = (
                SELECT MAX(qvr.id)
                FROM qa_validation_results qvr
                WHERE qvr.content_type = 'question'
                  AND qvr.content_id = q.id
            )

        WHERE
            current_review.publication_status = 'APPROVED'
            OR q.user_id = :current_user_id
>>>>>>> c6b1dfa2c9c2ce43f2ebd6c708cc3b1d260ab4cd

            LEFT JOIN users u
                ON u.user_id = q.user_id
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87

            LEFT JOIN moderation_events current_review
                ON current_review.id = (
                    SELECT MAX(me.id)
                    FROM moderation_events me
                    WHERE me.content_type = 'question'
                      AND me.content_id = q.id
                )

            LEFT JOIN qa_validation_results validation
                ON validation.id = (
                    SELECT MAX(qvr.id)
                    FROM qa_validation_results qvr
                    WHERE qvr.content_type = 'question'
                      AND qvr.content_id = q.id
                )

            WHERE
                current_review.publication_status = 'APPROVED'
                OR q.user_id = :current_user_id

            ORDER BY
                q.created_at DESC,
                q.id DESC
        ";

        $stmt = db()->prepare($sql);

<<<<<<< HEAD
    if ($searchTerm !== '') {
        $searchPattern = '%' . $searchTerm . '%';
        $stmt->bindValue(':search_title', $searchPattern, PDO::PARAM_STR);
        $stmt->bindValue(':search_description', $searchPattern, PDO::PARAM_STR);
    }

    if ($selectedCategory !== '') {
        $stmt->bindValue(':category', $selectedCategory, PDO::PARAM_STR);
    }

    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $questions = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $error) {
    error_log('Question History Error: ' . $error->getMessage());
    $databaseError = 'Unable to load questions. Please try again later.';
=======
        $stmt->bindValue(
            ':current_user_id',
            $currentUserId,
            PDO::PARAM_INT
        );

        $stmt->execute();

        $questions = $stmt->fetchAll(PDO::FETCH_ASSOC);

        /* =====================================
           COUNT PUBLIC QUESTIONS
        ===================================== */

        $countSql = "
            SELECT COUNT(*)
            FROM questions q

            INNER JOIN moderation_events current_review
                ON current_review.id = (
                    SELECT MAX(me.id)
                    FROM moderation_events me
                    WHERE me.content_type = 'question'
                      AND me.content_id = q.id
                )

            WHERE current_review.publication_status = 'APPROVED'
        ";

        $countStmt = db()->query($countSql);

        $publicQuestionCount = (int) $countStmt->fetchColumn();

    } catch (PDOException $error) {

        error_log(
            'Question History Error: ' . $error->getMessage()
        );

        $databaseError =
            'Unable to load questions. Please try again later.';
    }
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
}

$rangeStart = $filteredQuestionCount > 0 ? (($pageNumber - 1) * $perPage) + 1 : 0;
$rangeEnd = min($filteredQuestionCount, $pageNumber * $perPage);

?>
<<<<<<< HEAD
=======

>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Question History | AITAM Slack</title>

    <link rel="stylesheet" href="./assets/css/root.css">

    <style>

/* =====================================
   GLOBAL STYLES
===================================== */

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: var(--font-family-base);
    background: var(--bg-app, var(--color-white));
    color: var(--text-primary);
    transition: background 0.3s ease, color 0.3s ease;
}

/* =====================================
   HISTORY CONTAINER
===================================== */

.history-container {
    --history-bg: var(--bg-app, #f5f7fb);
    --history-card: var(--bg-surface, #ffffff);
    --history-text: var(--text-primary, #172033);
    --history-muted: var(--text-secondary, #64748b);
    --history-border: var(--border-color, #dce3ed);
    --history-soft: var(--surface-secondary, #f1f5f9);
    --history-heading: var(--color-navy-950, #102b50);

    max-width: 1150px;
    width: 100%;

    margin: 40px auto;
    padding: 25px;

    background: var(--history-bg);
    color: var(--history-text);

    transition: background 0.3s ease, color 0.3s ease;
}

/* =====================================
   DARK THEME
===================================== */

html[data-theme="dark"] .history-container,
body[data-theme="dark"] .history-container {
    --history-bg: #0b1730;
    --history-card: #112544;
    --history-text: #f5f7ff;
    --history-muted: #c1cee0;
    --history-border: #29476b;
    --history-soft: #192f4e;
    --history-heading: #ffffff;
}

/* =====================================
   PAGE HEADER
===================================== */

.history-header {
    margin-bottom: 30px;
}

.history-header h1 {
    margin: 0 0 10px;
    color: var(--history-heading);
    font-size: 32px;
    font-weight: 800;
}

.history-header p {
    color: var(--history-muted);
    font-size: 16px;
    line-height: 1.7;
    margin: 0;
}

/* =====================================
   SUCCESS MESSAGE
===================================== */

.success-message {
    margin-bottom: 18px;
    padding: 14px 18px;
    border: 1px solid #198754;
    border-radius: 8px;
    background: #d1e7dd;
    color: #0f5132;
}

/* =====================================
   QUESTION COUNT & PAGE RANGE
===================================== */

.history-meta-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 22px;
}

.history-count {
    display: inline-block;
    padding: 10px 16px;
    background: var(--history-soft);
    border: 1px solid var(--history-border);
    border-radius: 9px;
    color: var(--history-text);
    font-size: 15px;
    font-weight: 700;
}

.page-indicator {
    color: var(--history-muted);
    font-size: 14px;
    font-weight: 600;
}

/* =====================================
   SEARCH AND CATEGORY FILTERS
===================================== */

.question-filters {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(190px, 230px) auto auto;
    gap: 12px;
    margin-bottom: 24px;
}

.question-filters input,
.question-filters select {
    min-width: 0;
    padding: 12px 14px;
    color: var(--history-text);
    background: var(--history-card);
    border: 1px solid var(--history-border);
    border-radius: 9px;
}

.question-filters input::placeholder {
    color: var(--history-muted);
}

.filter-button {
    padding: 11px 18px;
    border: 0;
    border-radius: 9px;
    color: var(--text-on-brand);
    background: var(--gradient-brand);
    font-weight: 700;
    cursor: pointer;
    transition: var(--transition-fast);
}

.filter-button:hover {
    opacity: 0.9;
}

.filter-clear {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 10px 16px;
    border: 1px solid var(--history-border);
    border-radius: 9px;
    color: var(--history-text);
    background: var(--history-card);
    text-decoration: none;
    font-weight: 700;
}

.filter-clear[hidden] {
    display: none;
}

/* =====================================
   QUESTION LIST
===================================== */

.question-list {
    display: grid;
    gap: 20px;
}

/* =====================================
   QUESTION CARD
===================================== */

.question-card {
    padding: 25px;
    background: var(--history-card);
    border: 1px solid var(--history-border);
    border-radius: 13px;
    box-shadow: 0 4px 15px rgba(0, 0, 0, 0.04);
    transition:
        background 0.3s ease,
        border 0.3s ease,
        transform 0.2s ease;
}

html[data-theme="dark"] .question-card,
body[data-theme="dark"] .question-card {
    box-shadow: 0 5px 18px rgba(0, 0, 0, 0.18);
}

.question-card:hover {
    transform: translateY(-2px);
}

/* =====================================
   QUESTION TOP
===================================== */

.question-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 18px;
}

.status-row {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 8px;
}

.question-card h3 {
    margin: 0 0 12px;
    color: var(--history-heading);
    font-size: 20px;
    font-weight: 700;
    line-height: 1.5;
    overflow-wrap: anywhere;
}

/* =====================================
   QUESTION DESCRIPTION
===================================== */

.question-description {
    color: var(--history-muted);
    font-size: 15px;
    line-height: 1.8;
    margin: 10px 0 20px;
    overflow-wrap: anywhere;
}

/* =====================================
   QUESTION META
===================================== */

.question-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 12px 20px;
    color: var(--history-muted);
    font-size: 13px;
    line-height: 1.6;
}

.question-meta span {
    overflow-wrap: anywhere;
}

/* =====================================
   STATUS LABELS
===================================== */

.status {
    display: inline-block;
    padding: 7px 13px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: 700;
    white-space: nowrap;
}

.publication-status {
    display: inline-block;
    padding: 7px 13px;
    border-radius: 20px;
    background: #d4edda;
    color: #155724;
    font-size: 12px;
    font-weight: 700;
    white-space: nowrap;
}

.pending,
.pending-review {
    background: #fff3cd;
    color: #856404;
}

.rejected-review {
    background: #f8d7da;
    color: #842029;
}

.answered {
    background: #d4edda;
    color: #155724;
}

.closed {
    background: #e2e3e5;
    color: #383d41;
}

<<<<<<< HEAD
.status:not(.pending):not(.answered):not(.closed) {
=======
.status:not(.pending):not(.pending-review):not(.answered):not(.closed):not(.rejected-review) {
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
    background: var(--history-soft);
    color: var(--history-text);
    border: 1px solid var(--history-border);
}

<<<<<<< HEAD
=======
/* =====================================
   VALIDATION RESULT
===================================== */

.validation-result {
    margin-top: 16px;
    padding: 12px 14px;
    border: 1px solid var(--history-border);
    border-radius: 9px;
    background: var(--history-soft);
    color: var(--history-text);
    font-size: 13px;
    line-height: 1.6;
    overflow-wrap: anywhere;
}

.validation-result strong {
    display: block;
}

>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
/* =====================================
   ANSWER BUTTON
===================================== */

.question-actions {
    margin-top: 22px;
    padding-top: 18px;
    border-top: 1px solid var(--history-border);
}

.answer-btn {
    display: inline-block;
    padding: 11px 22px;
    background: var(--gradient-brand);
    color: var(--text-on-brand);
    text-decoration: none;
    border-radius: 9px;
    font-size: 14px;
    font-weight: 700;
    transition: var(--transition-fast);
}

.answer-btn:hover {
    opacity: 0.9;
    transform: translateY(-2px);
}

.answer-btn:focus-visible {
    outline: 2px solid var(--color-blue-500);
    outline-offset: 3px;
}

/* =====================================
   PAGINATION (REFERENCE PILL DESIGN WITH ROOT.CSS)
===================================== */

.pagination-nav {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: center;
    gap: 10px;
    margin-top: 32px;
    padding: 16px 0 8px;
}

.page-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 42px;
    height: 42px;
    padding: 0 12px;
    border-radius: 10px;
    border: 1px solid transparent;
    background: transparent;
    color: var(--history-text, var(--text-primary));
    text-decoration: none;
    font-family: var(--font-family-base);
    font-size: 16px;
    font-weight: 500;
    transition: background 0.18s ease, color 0.18s ease, border-color 0.18s ease;
}

.page-btn:hover:not(.disabled):not(.active) {
    background: var(--history-soft, var(--surface-secondary));
    color: var(--color-blue-800, #1c4d8d);
}

.page-btn.active {
    background: rgba(73, 136, 196, 0.16);
    color: var(--color-blue-800, #1c4d8d);
    font-weight: 700;
}

.page-btn.nav-arrow {
    color: var(--history-muted, var(--text-secondary));
}

.page-btn.disabled {
    opacity: 0.35;
    pointer-events: none;
}

.page-ellipsis {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 32px;
    height: 42px;
    color: var(--history-muted, var(--text-secondary));
    font-size: 16px;
    font-weight: 600;
    letter-spacing: 1.5px;
    user-select: none;
}

html[data-theme="dark"] .page-btn.active,
body[data-theme="dark"] .page-btn.active {
    background: rgba(189, 232, 245, 0.18);
    color: var(--color-cyan-100, #bde8f5);
}

/* =====================================
   EMPTY STATE
===================================== */

.empty-state {
    text-align: center;
    padding: 50px 20px;
    background: var(--history-card);
    border: 1px dashed var(--history-border);
    border-radius: 13px;
}

.empty-state h3 {
    color: var(--history-heading);
    font-size: 21px;
    margin: 0 0 12px;
}

.empty-state p {
    color: var(--history-muted);
    font-size: 15px;
    line-height: 1.7;
}

/* =====================================
   DATABASE ERROR
===================================== */

.database-error {
    margin-bottom: 22px;
    padding: 15px 18px;
    background: rgba(220, 38, 38, 0.12);
    border: 1px solid #dc3545;
    border-radius: 9px;
    color: var(--history-text);
    font-size: 14px;
    line-height: 1.6;
}

/* =====================================
   BACK LINK
===================================== */

.back-link {
    display: inline-block;
    margin-top: 25px;
    padding: 12px 20px;
    background: var(--color-blue-600);
    color: var(--text-on-brand);
    text-decoration: none;
    border-radius: 9px;
    font-size: 14px;
    font-weight: 700;
    transition: var(--transition-fast);
}

.back-link:hover {
    opacity: 0.9;
    transform: translateY(-2px);
}

/* =====================================
   TABLET RESPONSIVE
===================================== */

@media (max-width: 768px) {
    .history-container {
        margin: 25px auto;
        padding: 18px;
    }

    .history-header h1 {
        font-size: 28px;
    }

    .question-card {
        padding: 20px;
    }

    .question-filters {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    }
}

/* =====================================
   MOBILE RESPONSIVE
===================================== */

@media (max-width: 600px) {
    .history-container {
        margin: 18px auto;
        padding: 14px;
    }

    .history-header h1 {
        font-size: 25px;
    }

    .history-header p {
        font-size: 14px;
    }

    .question-top {
        flex-direction: column;
        gap: 12px;
    }

    .status-row {
        justify-content: flex-start;
    }

    .question-card h3 {
        font-size: 18px;
    }

    .question-meta {
        flex-direction: column;
        gap: 8px;
    }

    .question-filters {
        grid-template-columns: 1fr;
    }

    .question-filters input,
    .question-filters select,
    .filter-button,
    .filter-clear {
        width: 100%;
    }

    .answer-btn,
    .back-link {
        width: 100%;
        text-align: center;
    }
}

    </style>

</head>

<body>

<?php include 'nav.php'; ?>

<main class="history-container">

    <!-- PAGE HEADER -->

    <header class="history-header">
        <h1>Question History</h1>
        <p>Browse public questions by keyword or category.</p>
    </header>

    <!-- SUCCESS MESSAGE -->

    <?php if ($successMessage !== ''): ?>
        <div class="success-message" role="status">
            <?= e($successMessage) ?>
        </div>
    <?php endif; ?>

    <!-- DATABASE ERROR -->

    <?php if ($databaseError !== ''): ?>
        <div class="database-error" role="alert">
            <?= e($databaseError) ?>
        </div>
    <?php endif; ?>

<<<<<<< HEAD
    <!-- TOTAL & PAGE RANGE -->
    <div class="history-meta-bar">
        <div class="history-count">
            Public Questions: <?= e((string)$publicQuestionCount) ?>
        </div>
        <?php if ($filteredQuestionCount > 0): ?>
            <div class="page-indicator">
                Showing <?= e((string)$rangeStart) ?>–<?= e((string)$rangeEnd) ?> of <?= e((string)$filteredQuestionCount) ?>
                (Page <?= e((string)$pageNumber) ?> of <?= e((string)$totalPages) ?>)
            </div>
        <?php endif; ?>
=======
    <!-- TOTAL QUESTIONS -->

    <div class="history-count">
        Public Questions: <?= e((string)$publicQuestionCount) ?>
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
    </div>

    <form class="question-filters" method="get" action="question-history.php" role="search">
        <input
            type="search"
            name="q"
            id="question-search"
            value="<?= e($searchTerm) ?>"
            placeholder="Search questions by keyword, subject, or topic..."
            aria-label="Search public questions"
        >

        <select name="category" id="question-category" aria-label="Filter by category">
            <option value="">All Categories</option>
            <?php foreach ($categories as $category): ?>
                <option
                    value="<?= e($category) ?>"
                    <?= $selectedCategory === $category ? 'selected' : '' ?>
                >
                    <?= e($category) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <button class="filter-button" type="submit">Search</button>
        <a
            class="filter-clear"
            id="clear-question-filters"
            href="question-history.php"
            <?= $hasActiveFilters ? '' : 'hidden' ?>
        >Clear</a>
    </form>

    <!-- QUESTION LIST -->
<<<<<<< HEAD
    <section class="question-list" id="question-list">
=======

    <section class="question-list">
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87

        <?php if (!empty($questions)): ?>

            <?php foreach ($questions as $question): ?>

                <?php
<<<<<<< HEAD
                $publicationStatus = strtoupper((string)($question['publication_status'] ?? ''));
=======

                $publicationStatus = strtoupper(
                    (string)($question['publication_status'] ?? '')
                );

>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
                $isPublished = $publicationStatus === 'APPROVED';

                $isPendingReview = $publicationStatus === 'PENDING';

                $displayStatus = $isPublished
                    ? (string)($question['status'] ?? '')
                    : (
                        $isPendingReview
                            ? 'Pending review'
                            : 'Not published'
                    );

                $statusClass = $isPendingReview
                    ? 'pending-review'
                    : (
                        $isPublished
                            ? strtolower(trim($displayStatus))
                            : 'rejected-review'
                    );

                $createdAt = strtotime((string)($question['created_at'] ?? ''));
                ?>

                <article
                    class="question-card"
                    data-category="<?= e((string)$question['category']) ?>"
                    data-search="<?= e(implode(' ', [
                        (string)$question['question_title'],
                        (string)$question['question_description'],
                        (string)$question['category'],
                    ])) ?>"
                >

                    <!-- QUESTION TITLE AND STATUS -->

                    <div class="question-top">
                        <h3><?= e((string)$question['question_title']) ?></h3>

                        <div class="status-row">

                            <span class="status <?= e($statusClass) ?>">
                                <?= e($displayStatus) ?>
                            </span>

                            <?php if ($isPublished): ?>

                                <span class="publication-status">
                                    Published
                                </span>

                            <?php endif; ?>

                        </div>
                    </div>

                    <!-- QUESTION DESCRIPTION -->

                    <p class="question-description">
<<<<<<< HEAD
                        <?= nl2br(e((string)$question['question_description'])) ?>
=======
                        <?= nl2br(e($question['question_description'])) ?>
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
                    </p>

                    <!-- QUESTION DETAILS -->

                    <div class="question-meta">
                        <span>Question ID: #<?= e((string)$question['id']) ?></span>
                        <span>User: <?= e((string)$question['user_name']) ?></span>
                        <span>Category: <?= e((string)$question['category']) ?></span>
                        <span>
                            Date:
                            <?= e($createdAt ? date('d M Y, h:i A', $createdAt) : 'Unknown') ?>
                        </span>
                    </div>

<<<<<<< HEAD
=======
                    <!-- AI VALIDATION DETAILS -->

                    <?php if (!empty($question['validation_result'])): ?>

                        <div class="validation-result" role="status">

                            <?php if (
                                $isPublished &&
                                $question['validation_result'] === 'REVIEW_REQUIRED' &&
                                $question['validation_api_status'] !== 'ok'
                            ): ?>

                                <strong>
                                    Topic validation unavailable ·
                                    <?= e($question['validation_category']) ?>
                                </strong>

                                This question was published after its selected
                                topic and existing moderation checks passed.
                                Answers are open.

                            <?php else: ?>

                                <strong>
                                    Validation:
                                    <?= e($question['validation_result']) ?>
                                    ·
                                    <?= e($question['validation_category']) ?>
                                </strong>

                                <?= e($question['validation_reason']) ?>

                            <?php endif; ?>

                        </div>

                    <?php endif; ?>

>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
                    <!-- ANSWER BUTTON -->

                    <div class="question-actions">
                        <?php if ($isPublished): ?>
                            <a
                                href="answer.php?question_id=<?= urlencode((string)$question['id']) ?>"
                                class="answer-btn"
                                aria-label="Answer: <?= e($question['question_title']) ?>"
                            >
                                Answer →
                            </a>
                        <?php elseif ($isPendingReview): ?>
                            <span class="question-meta">
                                This question is visible only to you
                                while it awaits review.
                            </span>
                        <?php else: ?>
                            <span class="question-meta">
                                This submission was not published.
                                Contact an administrator if you need
                                more information.
                            </span>
                        <?php endif; ?>
                    </div>

                </article>

            <?php endforeach; ?>

        <?php else: ?>

<<<<<<< HEAD
            <div class="empty-state" id="question-empty-state">
                <h3>No matching questions found</h3>
                <p>Try a different keyword or category.</p>
=======
            <!-- EMPTY STATE -->

            <div class="empty-state">

                <h3>No Questions Found</h3>

                <p>
                    No public questions or personal submissions were found.
                </p>

>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
            </div>

        <?php endif; ?>

    </section>

    <!-- PAGINATION CONTROLS: < [1] 2 3 ... N > -->
    <?php if ($filteredQuestionCount > 0): ?>
        <?php
        $pageItems = [];

        if ($totalPages <= 8) {
            for ($i = 1; $i <= $totalPages; $i++) {
                $pageItems[] = $i;
            }
        } elseif ($pageNumber <= 5) {
            $pageItems = [1, 2, 3, 4, 5, 6, 7, '...', $totalPages];
        } elseif ($pageNumber >= $totalPages - 4) {
            $pageItems = [
                1,
                '...',
                $totalPages - 6,
                $totalPages - 5,
                $totalPages - 4,
                $totalPages - 3,
                $totalPages - 2,
                $totalPages - 1,
                $totalPages,
            ];
        } else {
            $pageItems = [
                1,
                '...',
                $pageNumber - 2,
                $pageNumber - 1,
                $pageNumber,
                $pageNumber + 1,
                $pageNumber + 2,
                '...',
                $totalPages,
            ];
        }
        ?>

        <nav class="pagination-nav" aria-label="Question history pagination">
            <a
                class="page-btn nav-arrow <?= $pageNumber <= 1 ? 'disabled' : '' ?>"
                href="<?= e($buildPageUrl(max(1, $pageNumber - 1))) ?>"
                aria-label="Previous page"
            >
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <polyline points="15 18 9 12 15 6"></polyline>
                </svg>
            </a>

            <?php foreach ($pageItems as $item): ?>
                <?php if ($item === '...'): ?>
                    <span class="page-ellipsis" aria-hidden="true">&hellip;</span>
                <?php else: ?>
                    <a
                        class="page-btn <?= (int)$item === $pageNumber ? 'active' : '' ?>"
                        href="<?= e($buildPageUrl((int)$item)) ?>"
                        <?= (int)$item === $pageNumber ? 'aria-current="page"' : '' ?>
                    >
                        <?= e((string)$item) ?>
                    </a>
                <?php endif; ?>
            <?php endforeach; ?>

            <a
                class="page-btn nav-arrow <?= $pageNumber >= $totalPages ? 'disabled' : '' ?>"
                href="<?= e($buildPageUrl(min($totalPages, $pageNumber + 1))) ?>"
                aria-label="Next page"
            >
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <polyline points="9 18 15 12 9 6"></polyline>
                </svg>
            </a>
        </nav>
    <?php endif; ?>

    <!-- BACK TO DASHBOARD -->

    <a href="index.php" class="back-link">
        ← Back to Dashboard
    </a>

</main>

<?php include __DIR__ . '/footer.php'; ?>

</body>
</html>
