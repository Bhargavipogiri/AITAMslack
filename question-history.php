<?php

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/question_hashtags.php';

$questionReportReasons = [
    'Spam or misleading question',
    'Irrelevant to college or academics',
    'Duplicate question',
    'Inappropriate or offensive content',
    'Contains personal information',
    'False or misleading information',
    'Advertisement or promotional content',
    'Other',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['report_action'] ?? '') === 'question') {
    header('Content-Type: application/json; charset=utf-8');

    $reportJson = static function (array $payload, int $status = 200): void {
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    };

    $userId = filter_var(
        $_SESSION['user_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    if ($userId === false) {
        $reportJson(['ok' => false, 'error' => 'Please sign in before reporting a question.'], 401);
    }

    $submittedToken = $_POST['csrf_token'] ?? null;
    $sessionToken = $_SESSION['csrf_token'] ?? null;
    if (
        !is_string($submittedToken)
        || !is_string($sessionToken)
        || $sessionToken === ''
        || !hash_equals($sessionToken, $submittedToken)
    ) {
        $reportJson(['ok' => false, 'error' => 'Invalid security token. Please refresh and try again.'], 403);
    }

    $questionId = filter_var(
        $_POST['content_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    $reason = is_string($_POST['reason'] ?? null) ? trim($_POST['reason']) : '';
    $otherExplanation = is_string($_POST['other_explanation'] ?? null)
        ? trim($_POST['other_explanation'])
        : '';

    if ($questionId === false || !in_array($reason, $questionReportReasons, true)) {
        $reportJson(['ok' => false, 'error' => 'Please select a valid report reason and question.'], 422);
    }
    if ($reason === 'Other' && $otherExplanation === '') {
        $reportJson(['ok' => false, 'error' => 'Please explain the reason for your report.'], 422);
    }
    if (mb_strlen($otherExplanation) > 2000) {
        $reportJson(['ok' => false, 'error' => 'Your explanation must not exceed 2000 characters.'], 422);
    }

    try {
        $pdo = db();

        $statusStmt = $pdo->prepare('SELECT status FROM users WHERE user_id = :id LIMIT 1');
        $statusStmt->execute([':id' => (int)$userId]);
        if ($statusStmt->fetchColumn() !== 'active') {
            $reportJson(['ok' => false, 'error' => 'Your account cannot submit reports.'], 403);
        }

        $pdo->beginTransaction();

        $questionStmt = $pdo->prepare(
            "SELECT id
             FROM questions
             WHERE id = :id
               AND publication_status = 'APPROVED'
             LIMIT 1
             FOR UPDATE"
        );
        $questionStmt->execute([':id' => (int)$questionId]);
        if (!$questionStmt->fetchColumn()) {
            $pdo->rollBack();
            $reportJson(['ok' => false, 'error' => 'The reported question no longer exists.'], 404);
        }

        $duplicateStmt = $pdo->prepare(
            'SELECT id
             FROM reported_questions
             WHERE question_id = :question_id
               AND reported_by = :reported_by
             LIMIT 1'
        );
        $duplicateStmt->execute([
            ':question_id' => (int)$questionId,
            ':reported_by' => (int)$userId,
        ]);
        if ($duplicateStmt->fetchColumn()) {
            $pdo->rollBack();
            $reportJson(['ok' => false, 'error' => 'You have already reported this question.'], 409);
        }

        $insertStmt = $pdo->prepare(
            "INSERT INTO reported_questions
             (question_id, reported_by, reason, report_description, report_status, reported_at)
             VALUES
             (:question_id, :reported_by, :reason, :report_description, 'pending', NOW())"
        );
        $insertStmt->execute([
            ':question_id' => (int)$questionId,
            ':reported_by' => (int)$userId,
            ':reason' => $reason,
            ':report_description' => $reason === 'Other' ? $otherExplanation : null,
        ]);

        $pdo->commit();
        $reportJson([
            'ok' => true,
            'message' => 'Report submitted successfully. It is now pending review.',
        ]);
    } catch (PDOException $error) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        error_log('Question report submission error: ' . $error->getMessage());
        $reportJson(['ok' => false, 'error' => 'Unable to submit the report. Please try again.'], 500);
    }
}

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

$selectedHashtag = isset($_GET['hashtag']) && is_string($_GET['hashtag'])
    ? normalizeQuestionHashtag(trim((string)$_GET['hashtag']))
    : '';

$hasActiveFilters = $searchTerm !== '' || $selectedCategory !== '' || $selectedHashtag !== '';
$currentUserId = filter_var(
    $_SESSION['user_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
$canReport = $currentUserId !== false && $currentUserId !== null;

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

$buildPageUrl = static function (int $targetPage) use ($searchTerm, $selectedCategory, $selectedHashtag): string {
    $params = ['page' => max(1, $targetPage)];

    if ($searchTerm !== '') {
        $params['q'] = $searchTerm;
    }
    if ($selectedCategory !== '') {
        $params['category'] = $selectedCategory;
    }
    if ($selectedHashtag !== '') {
        $params['hashtag'] = $selectedHashtag;
    }

    return 'question-history.php?' . http_build_query($params);
};

/* =====================================
   FETCH PUBLIC QUESTIONS WITH PAGINATION
===================================== */

try {
    $connection = db();
    ensureExistingQuestionHashtags($connection);
    $publicQuestionCount = (int) $connection
        ->query("SELECT COUNT(*) FROM questions WHERE publication_status = 'APPROVED'")
        ->fetchColumn();

    $whereClauses = ["q.publication_status = 'APPROVED'"];
    $queryParams = [];

    if ($searchTerm !== '') {
        $whereClauses[] = '(q.question_title LIKE :search_title OR q.question_description LIKE :search_description)';
        $searchPattern = '%' . $searchTerm . '%';
        $queryParams['search_title'] = $searchPattern;
        $queryParams['search_description'] = $searchPattern;
    }

    if ($selectedCategory !== '') {
        $whereClauses[] = "q.category = :category";
        $queryParams['category'] = $selectedCategory;
    }

    if ($selectedHashtag !== '') {
        $whereClauses[] =
            'EXISTS (
                SELECT 1 FROM question_hashtags qh
                WHERE qh.question_id = q.id
                  AND qh.hashtag = :hashtag
            )';
        $queryParams['hashtag'] = $selectedHashtag;
    }

    $whereSql = implode(' AND ', $whereClauses);

    $filteredCountSql = "SELECT COUNT(*) FROM questions q WHERE {$whereSql}";
    $filteredCountStmt = $connection->prepare($filteredCountSql);
    $filteredCountStmt->execute($queryParams);
    $filteredQuestionCount = (int) $filteredCountStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($filteredQuestionCount / $perPage));
    if ($pageNumber > $totalPages) {
        $pageNumber = $totalPages;
    }
    $offset = ($pageNumber - 1) * $perPage;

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
            (
                SELECT COUNT(*)
                FROM answers a
                WHERE a.question_id = q.id
                  AND a.publication_status = 'APPROVED'
            ) AS answer_count,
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
    $stmt = $connection->prepare($sql);
    foreach ($queryParams as $paramName => $paramValue) {
        $stmt->bindValue(':' . $paramName, $paramValue);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $questions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($questions as &$question) {
        $question['hashtags'] = getQuestionHashtags(
            $connection,
            (int)$question['id']
        );
    }
    unset($question);

} catch (PDOException $error) {
    error_log('Question History Error: ' . $error->getMessage());
    $databaseError = 'Unable to load questions. Please try again later.';
}

$rangeStart = $filteredQuestionCount > 0 ? (($pageNumber - 1) * $perPage) + 1 : 0;
$rangeEnd = min($filteredQuestionCount, $pageNumber * $perPage);

?>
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

.question-hashtags {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin: -4px 0 16px;
}

.question-hashtag {
    display: inline-flex;
    align-items: center;
    min-height: 28px;
    padding: 5px 10px;
    border-radius: 999px;
    border: 1px solid var(--history-border);
    background: var(--history-soft);
    color: var(--history-heading);
    text-decoration: none;
    font-size: 13px;
    font-weight: 700;
}

.question-hashtag:hover,
.question-hashtag.selected {
    border-color: var(--color-brand, #2563eb);
    color: var(--color-brand, #2563eb);
}

.hashtag-filter-banner {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin: -8px 0 18px;
    padding: 12px 14px;
    border: 1px solid var(--history-border);
    border-radius: 9px;
    background: var(--history-card);
    color: var(--history-text);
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

.status:not(.pending):not(.pending-review):not(.answered):not(.closed):not(.rejected-review) {
    background: var(--history-soft);
    color: var(--history-text);
    border: 1px solid var(--history-border);
}

/* =====================================
   ANSWER BUTTON
===================================== */

.question-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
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

.report-content-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    min-height: 34px;
    padding: 7px 10px;
    border: 1px solid var(--history-border);
    border-radius: 8px;
    background: var(--history-card);
    color: var(--history-muted);
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
}

.report-content-btn:hover {
    color: #1C4D8D;
    border-color: #4988C4;
    background: var(--history-soft);
}

.report-modal {
    position: fixed;
    inset: 0;
    z-index: 2000;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 20px;
    background: rgba(15, 40, 84, 0.58);
}

.report-modal.is-open {
    display: flex;
}

.report-dialog {
    width: min(520px, 100%);
    max-height: 90vh;
    overflow-y: auto;
    border-radius: 14px;
    background: #FFFFFF;
    color: #172033;
    border: 1px solid #CBD5E1;
    box-shadow: 0 20px 60px rgba(15, 40, 84, 0.38);
    position: relative;
    z-index: 2001;
    opacity: 1;
}

.report-dialog-header,
.report-dialog-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 16px 20px;
}

.report-dialog-header {
    border-bottom: 1px solid #DCE3ED;
    background: #FFFFFF;
}

.report-dialog-header h2 {
    margin: 0;
    color: #0F2854;
    font-size: 19px;
    font-weight: 800;
}

.report-dialog-body {
    display: grid;
    gap: 14px;
    padding: 20px;
    background: #FFFFFF;
}

.report-dialog-body label {
    color: #172033;
    font-size: 14px;
    font-weight: 700;
}

.report-dialog-body select,
.report-dialog-body textarea {
    width: 100%;
    border: 1px solid #9FB1C7;
    border-radius: 9px;
    background: #FFFFFF;
    color: #172033;
    padding: 11px 12px;
    opacity: 1;
}

.report-dialog-body textarea {
    min-height: 110px;
    resize: vertical;
}

.report-dialog-footer {
    justify-content: flex-end;
    border-top: 1px solid #DCE3ED;
    background: #FFFFFF;
}

.report-dialog-footer button {
    min-height: 38px;
    border-radius: 8px;
    padding: 8px 14px;
    font-weight: 700;
}

.report-cancel-btn,
.report-submit-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 40px;
    padding: 9px 16px;
    border-radius: 8px;
    font-size: 14px;
    line-height: 1.2;
    cursor: pointer;
    transition: background-color 0.18s ease, border-color 0.18s ease, color 0.18s ease;
}

.report-dialog-header .report-cancel-btn {
    width: 36px;
    height: 36px;
    min-height: 36px;
    padding: 0;
    font-size: 25px;
    line-height: 1;
}

.report-cancel-btn {
    border: 1px solid #9FB1C7;
    background: #FFFFFF;
    color: #172033;
}

.report-cancel-btn:hover {
    border-color: #70849D;
    background: #F1F5F9;
    color: #0F2854;
}

.report-submit-btn {
    border: 1px solid #1C4D8D;
    background: #1C4D8D;
    color: #fff;
}

.report-submit-btn:not(:disabled):hover {
    border-color: #163D73;
    background: #163D73;
}

.report-cancel-btn:focus-visible,
.report-submit-btn:focus-visible {
    outline: 3px solid rgba(73, 136, 196, 0.4);
    outline-offset: 2px;
}

.report-submit-btn:disabled {
    opacity: 0.65;
    cursor: wait;
}

.report-success-view {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 12px;
    padding: 28px 24px;
    text-align: center;
    background: #FFFFFF;
}

.report-success-view[hidden] {
    display: none !important;
}

.report-success-icon {
    display: grid;
    width: 52px;
    height: 52px;
    place-items: center;
    border-radius: 50%;
    background: #E6F5EF;
    color: #16835D;
    font-size: 25px;
}

.report-success-view h3 {
    margin: 0;
    color: #0F2854;
    font-size: 19px;
    font-weight: 800;
}

.report-success-view p {
    margin: 0 0 4px;
    color: #52657B;
    line-height: 1.5;
}

@media (max-width: 600px) {
    .report-modal {
        padding: 12px;
    }

    .report-dialog {
        width: 100%;
        max-height: calc(100vh - 24px);
    }

    .report-dialog-header,
    .report-dialog-footer,
    .report-dialog-body {
        padding-left: 16px;
        padding-right: 16px;
    }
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
    </div>

    <form class="question-filters" method="get" action="question-history.php" role="search">
        <?php if ($selectedHashtag !== ''): ?>
            <input type="hidden" name="hashtag" value="<?= e($selectedHashtag) ?>">
        <?php endif; ?>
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

    <?php if ($selectedHashtag !== ''): ?>
        <?php
        $clearHashtagParams = [];
        if ($searchTerm !== '') {
            $clearHashtagParams['q'] = $searchTerm;
        }
        if ($selectedCategory !== '') {
            $clearHashtagParams['category'] = $selectedCategory;
        }
        $clearHashtagUrl = 'question-history.php' .
            ($clearHashtagParams ? '?' . http_build_query($clearHashtagParams) : '');
        ?>
        <div class="hashtag-filter-banner">
            <strong>Filtered by <?= e($selectedHashtag) ?></strong>
            <a class="filter-clear" href="<?= e($clearHashtagUrl) ?>">Clear hashtag</a>
        </div>
    <?php endif; ?>

    <!-- QUESTION LIST -->
    <section class="question-list" id="question-list">

        <?php if (!empty($questions)): ?>

            <?php foreach ($questions as $question): ?>

                <?php
                $publicationStatus = strtoupper((string)($question['publication_status'] ?? ''));
                $isPublished = $publicationStatus === 'APPROVED';

                $isPendingReview = $publicationStatus === 'PENDING';
                $questionStatus = (string)($question['status'] ?? '');

                $displayStatus = $isPublished
                    ? (
                        strcasecmp(trim($questionStatus), 'Pending') === 0
                            ? 'Unanswered'
                            : $questionStatus
                    )
                    : (
                        $isPendingReview
                            ? 'Pending review'
                            : 'Not published'
                    );

                $statusClass = $isPendingReview
                    ? 'pending-review'
                    : (
                        $isPublished
                            ? strtolower(trim($questionStatus))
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

                        </div>
                    </div>

                    <!-- QUESTION DESCRIPTION -->

                    <p class="question-description">
                        <?= nl2br(e((string)$question['question_description'])) ?>
                    </p>

                    <?php if (!empty($question['hashtags'])): ?>
                        <div class="question-hashtags" aria-label="Question hashtags">
                            <?php foreach ($question['hashtags'] as $hashtag): ?>
                                <?php
                                $hashtagParams = ['hashtag' => $hashtag];
                                if ($searchTerm !== '') {
                                    $hashtagParams['q'] = $searchTerm;
                                }
                                if ($selectedCategory !== '') {
                                    $hashtagParams['category'] = $selectedCategory;
                                }
                                $hashtagUrl = 'question-history.php?' . http_build_query($hashtagParams);
                                ?>
                                <a
                                    class="question-hashtag <?= $selectedHashtag === $hashtag ? 'selected' : '' ?>"
                                    href="<?= e($hashtagUrl) ?>"
                                ><?= e($hashtag) ?></a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <!-- QUESTION DETAILS -->

                    <div class="question-meta">
                        <span>Answers: <?= e((string)$question['answer_count']) ?></span>
                        <span>User: <?= e((string)$question['user_name']) ?></span>
                        <span>Category: <?= e((string)$question['category']) ?></span>
                        <span>
                            Date:
                            <?= e($createdAt ? date('d M Y, h:i A', $createdAt) : 'Unknown') ?>
                        </span>
                    </div>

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
                            <?php if ($canReport): ?>
                                <button
                                    type="button"
                                    class="report-content-btn"
                                    data-report-content="question"
                                    data-report-id="<?= e((string)$question['id']) ?>"
                                    aria-label="Report question: <?= e($question['question_title']) ?>"
                                >
                                    <i class="bi bi-flag" aria-hidden="true"></i>
                                    Report
                                </button>
                            <?php endif; ?>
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

            <div class="empty-state" id="question-empty-state">
                <h3>No matching questions found</h3>
                <p>Try a different keyword or category.</p>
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

<?php if ($canReport): ?>
<div
    class="report-modal"
    id="contentReportModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="contentReportTitle"
>
    <div class="report-dialog">
        <div class="report-dialog-header">
            <h2 id="contentReportTitle">Report Question</h2>
            <button type="button" class="report-cancel-btn" data-report-close aria-label="Close report dialog">
                <span aria-hidden="true">&times;</span>
            </button>
        </div>
        <form id="contentReportForm">
            <div class="report-dialog-body">
                <?= csrf_field() ?>
                <input type="hidden" name="report_action" value="question">
                <input type="hidden" name="content_type" id="reportContentType">
                <input type="hidden" name="content_id" id="reportContentId">
                <label for="reportReason">Reason</label>
                <select name="reason" id="reportReason" required>
                    <option value="">Select a reason for reporting</option>
                    <option value="Spam or misleading question">Spam or misleading question</option>
                    <option value="Irrelevant to college or academics">Irrelevant to college or academics</option>
                    <option value="Duplicate question">Duplicate question</option>
                    <option value="Inappropriate or offensive content">Inappropriate or offensive content</option>
                    <option value="Contains personal information">Contains personal information</option>
                    <option value="False or misleading information">False or misleading information</option>
                    <option value="Advertisement or promotional content">Advertisement or promotional content</option>
                    <option value="Other">Other</option>
                </select>
                <div id="otherReasonGroup" hidden>
                    <label for="otherExplanation">Explain why this question should be reported</label>
                </div>
                <textarea
                    name="other_explanation"
                    id="otherExplanation"
                    maxlength="2000"
                    placeholder="Describe the issue..."
                    hidden
                ></textarea>
                <div id="reportFeedback" role="alert" aria-live="polite" hidden></div>
            </div>
            <div class="report-dialog-footer">
                <button type="button" class="report-cancel-btn" data-report-close>Cancel</button>
                <button type="submit" class="report-submit-btn" id="reportSubmit">Submit Report</button>
            </div>
        </form>
        <div class="report-success-view" id="reportSuccessView" role="status" aria-live="polite" hidden>
            <span class="report-success-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round">
                    <path d="m5 12 4 4L19 6"></path>
                </svg>
            </span>
            <h3>Report submitted</h3>
            <p id="reportSuccessMessage"></p>
            <button type="button" class="report-submit-btn" id="reportSuccessDone" data-report-close>Done</button>
        </div>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/footer.php'; ?>

<?php if ($canReport): ?>
<script>
    const reportModal = document.getElementById('contentReportModal');
    const reportForm = document.getElementById('contentReportForm');
    const reportFeedback = document.getElementById('reportFeedback');
    const reportSubmit = document.getElementById('reportSubmit');
    const reportSuccessView = document.getElementById('reportSuccessView');
    const reportSuccessMessage = document.getElementById('reportSuccessMessage');
    const reportTitle = document.getElementById('contentReportTitle');

    function closeReportModal() {
        reportModal.classList.remove('is-open');
        reportForm.reset();
        reportForm.hidden = false;
        reportSuccessView.hidden = true;
        reportTitle.textContent = 'Report Question';
        otherReasonGroup.hidden = true;
        otherExplanation.hidden = true;
        otherExplanation.required = false;
        reportFeedback.hidden = true;
        reportFeedback.textContent = '';
    }

    document.querySelectorAll('[data-report-content="question"]').forEach((button) => {
        button.addEventListener('click', () => {
            document.getElementById('reportContentType').value = 'question';
            document.getElementById('reportContentId').value = button.dataset.reportId;
            reportForm.hidden = false;
            reportSuccessView.hidden = true;
            reportTitle.textContent = 'Report Question';
            reportFeedback.hidden = true;
            reportModal.classList.add('is-open');
            document.getElementById('reportReason').focus();
        });
    });

    const reportReason = document.getElementById('reportReason');
    const otherReasonGroup = document.getElementById('otherReasonGroup');
    const otherExplanation = document.getElementById('otherExplanation');

    reportReason.addEventListener('change', () => {
        const showOther = reportReason.value === 'Other';
        otherReasonGroup.hidden = !showOther;
        otherExplanation.hidden = !showOther;
        otherExplanation.required = showOther;
        if (!showOther) otherExplanation.value = '';
    });

    document.querySelectorAll('[data-report-close]').forEach((button) => {
        button.addEventListener('click', closeReportModal);
    });

    reportModal.addEventListener('click', (event) => {
        if (event.target === reportModal) closeReportModal();
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && reportModal.classList.contains('is-open')) {
            closeReportModal();
        }
    });

    reportForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!reportReason.value) {
            reportFeedback.textContent = 'Please select a reason for reporting.';
            reportFeedback.hidden = false;
            reportReason.focus();
            return;
        }
        if (reportReason.value === 'Other' && otherExplanation.value.trim() === '') {
            reportFeedback.textContent = 'Please explain the reason for your report.';
            reportFeedback.hidden = false;
            otherExplanation.focus();
            return;
        }
        reportSubmit.disabled = true;
        reportSubmit.textContent = 'Submitting...';
        reportFeedback.hidden = true;

        try {
            const response = await fetch('./question-history.php', {
                method: 'POST',
                body: new FormData(reportForm),
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            });
            const payload = await response.json();
            if (!response.ok || !payload.ok) {
                throw new Error(payload.error || 'Unable to submit the report.');
            }
            reportSuccessMessage.textContent = payload.message;
            reportForm.hidden = true;
            reportTitle.textContent = 'Report submitted';
            reportSuccessView.hidden = false;
            document.getElementById('reportSuccessDone').focus();
        } catch (error) {
            reportFeedback.textContent = error.message;
            reportFeedback.hidden = false;
        } finally {
            reportSubmit.disabled = false;
            reportSubmit.textContent = 'Submit Report';
        }
    });
</script>
<?php endif; ?>

</body>
</html>
