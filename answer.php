<?php

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/ai_helpers.php';
require_once __DIR__ . '/includes/ai_validation.php';
require_once __DIR__ . '/lesder-db.php';

$databaseError = '';

<<<<<<< HEAD
$perPage = 10;
$pageInput = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['page'] ?? 1)
    : ($_GET['page'] ?? 1);
$pageNumber = is_string($pageInput) || is_int($pageInput)
    ? filter_var($pageInput, FILTER_VALIDATE_INT)
    : false;
if ($pageNumber === false || $pageNumber === null || $pageNumber < 1) {
    $pageNumber = 1;
}
$totalPages = 1;
$filteredQuestionCount = 0;

$categories = ['Admissions', 'Academics', 'Placements', 'Campus Life'];
$requestSearchInput = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['q'] ?? '')
    : ($_GET['q'] ?? '');
$searchQuery = is_string($requestSearchInput)
    ? trim($requestSearchInput)
    : '';
$requestCategoryInput = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['category'] ?? '')
    : ($_GET['category'] ?? '');
$selectedCategory = is_string($requestCategoryInput)
    ? trim($requestCategoryInput)
    : '';

if (!in_array($selectedCategory, $categories, true)) {
    $selectedCategory = '';
}

$questionIdInput = $_GET['question_id'] ?? null;
$selectedQuestionId = is_string($questionIdInput) || is_int($questionIdInput)
    ? filter_var($questionIdInput, FILTER_VALIDATE_INT)
    : false;

if ($selectedQuestionId === false || $selectedQuestionId < 1) {
    $selectedQuestionId = null;
}

$hasActiveFilters = $searchQuery !== '' || $selectedCategory !== '';
$clearFilterParams = $selectedQuestionId !== null
    ? ['question_id' => $selectedQuestionId]
    : [];
$clearFiltersUrl = 'answer.php' . ($clearFilterParams
    ? '?' . http_build_query($clearFilterParams)
    : '');

$buildAnswerUrl = static function (
    ?int $questionId,
    string $searchQuery,
    string $category,
    array $extra = []
): string {
    $params = [];

    if ($questionId !== null && $questionId > 0) {
        $params['question_id'] = $questionId;
    }

    if ($searchQuery !== '') {
        $params['q'] = $searchQuery;
    }

    if ($category !== '') {
        $params['category'] = $category;
    }

    foreach ($extra as $key => $value) {
        $params[$key] = $value;
    }

    return 'answer.php' . ($params ? '?' . http_build_query($params) : '');
};

$buildPageUrl = static function (int $targetPage) use (
    $buildAnswerUrl,
    $selectedQuestionId,
    $searchQuery,
    $selectedCategory
): string {
    return $buildAnswerUrl(
        $selectedQuestionId,
        $searchQuery,
        $selectedCategory,
        ['page' => max(1, $targetPage)]
    );
};

$answerValidationNotice = $_SESSION['flash']['answer_validation'] ?? null;
unset($_SESSION['flash']['answer_validation']);

=======
$answerValidationNotice = $_SESSION['flash']['answer_validation'] ?? null;
unset($_SESSION['flash']['answer_validation']);
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
$currentUserId = filter_var(
    $_SESSION['user_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

$canAnswer = $currentUserId !== false && $currentUserId !== null;

/* =====================================
   SUBMIT ANSWER
===================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $questionIdInput = $_POST['question_id'] ?? '';
    $questionId = is_string($questionIdInput) || is_int($questionIdInput)
        ? filter_var($questionIdInput, FILTER_VALIDATE_INT)
        : false;

    $answerInput = $_POST['answer_text'] ?? '';
    $answerText = is_string($answerInput) ? trim($answerInput) : '';

    $redirectPageExtra = $pageNumber > 1 ? ['page' => $pageNumber] : [];

    if (!$canAnswer) {
        header('Location: login.php');
        exit();
    }

    if ($questionId === false || $questionId < 1 || $answerText === '') {
        header('Location: ' . $buildAnswerUrl(
            $questionId === false ? null : (int)$questionId,
            $searchQuery,
            $selectedCategory,
            array_merge($redirectPageExtra, ['error' => 'invalid'])
        ));
        exit();
    }

    try {

        /*
         * Check that the question is approved
         * and retrieve its owner's user ID.
         */

        $check = $conn->prepare(
            "SELECT
                id,
                user_id,
                question_title,
                question_description,
                category
             FROM questions q
             WHERE q.id = :id
               AND q.publication_status = 'APPROVED'
             LIMIT 1"
        );

        $check->execute(['id' => $questionId]);

        $question = $check->fetch(PDO::FETCH_ASSOC);

        if (!$question) {
            header('Location: ' . $buildAnswerUrl(
                (int)$questionId,
                $searchQuery,
                $selectedCategory,
                array_merge($redirectPageExtra, ['error' => 'notfound'])
            ));
            exit();
        }

        /*
<<<<<<< HEAD
         * PREVENT USERS FROM ANSWERING
         * THEIR OWN QUESTIONS.
         */

        if ((int)$question['user_id'] === (int)$currentUserId) {
            header('Location: ' . $buildAnswerUrl(
                (int)$questionId,
                $searchQuery,
                $selectedCategory,
                array_merge($redirectPageExtra, ['error' => 'ownquestion'])
            ));
            exit();
        }

        /*
=======
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
         * Validate submission token.
         */

        if (!consumeModerationSubmissionToken(
            'answer',
            $questionId,
            $_POST['submission_token'] ?? null
        )) {
            header('Location: ' . $buildAnswerUrl(
                (int)$questionId,
                $searchQuery,
                $selectedCategory,
                array_merge($redirectPageExtra, ['error' => 'invalid'])
            ));
            exit();
        }

        /*
         * Validate answer length.
         */

        $answerLength = function_exists('mb_strlen')
            ? mb_strlen($answerText, 'UTF-8')
            : strlen($answerText);

        if ($answerLength > 10000) {
            header('Location: ' . $buildAnswerUrl(
                (int)$questionId,
                $searchQuery,
                $selectedCategory,
                array_merge($redirectPageExtra, ['error' => 'invalid'])
            ));
            exit();
        }

        /*
         * Check for duplicate answers.
         */

        $duplicateCheck = findPotentialDuplicateAnswers(
            $conn,
            (int)$questionId,
            $answerText
        );

        $possibleDuplicates = !empty($duplicateCheck['ok'])
            && is_array($duplicateCheck['matches'] ?? null)
            ? $duplicateCheck['matches']
            : [];


<<<<<<< HEAD
        /*
         * AI MODERATION
         */

=======
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
        $validation = validateCollegeContent(
            $conn,
            (int)$currentUserId,
            'answer',
            (string)($question['category'] ?? ''),
            $answerText,
            (string)$question['question_title'],
            (string)$question['question_description']
        );
<<<<<<< HEAD

=======
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87

        $moderation = groqRateLimitAllowed((int)$currentUserId, 'answer')
            ? moderateAnswer(
                (string)$question['question_title'],
                (string)$question['question_description'],
                $answerText,
                $possibleDuplicates,
                (string)($question['category'] ?? '')
            )
            : groqModerationFailure('answer', 'rate_limited');


<<<<<<< HEAD
        $publicationStatus = moderationPublicationStatus($moderation);

=======
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
        if (collegeAnswerCanUseRelevanceFallback($validation, $moderation)) {
            $validation = collegeValidationResult(
                'answer',
                'RELEVANT',
                (string)($question['category'] ?? 'Unknown'),
                'groq_relevance_fallback',
                $moderation['model'] ?? null
            );
        }

        if (collegeAnswerIsIrrelevant($validation, $moderation)) {
            $rejectedValidation = collegeValidationResult(
                'answer',
                'IRRELEVANT',
                (string)($question['category'] ?? 'Unknown')
            );
            $_SESSION['flash']['answer_validation'] = [
                'result' => $rejectedValidation['result'],
                'reason' => $rejectedValidation['reason'],
                'category' => $rejectedValidation['category'],
            ];
            header('Location: ' . $buildAnswerUrl(
                (int)$questionId,
                $searchQuery,
                $selectedCategory,
                array_merge($redirectPageExtra, ['success' => 'irrelevant'])
            ));
            exit();
        }

        $publicationStatus = collegeAnswerCanPublish($validation, $moderation)
            ? 'APPROVED'
            : 'PENDING';


        /*
         * Keep the answer's moderation state in publication_status
         * and the existing display state in status.
         */

        $answerStatus = $publicationStatus === 'APPROVED'
            ? 'Published'
            : 'Pending';

<<<<<<< HEAD
        /*
         * INSERT ANSWER
         */
=======

        $conn->beginTransaction();
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87

        $sql = "INSERT INTO answers
                (
                    question_id,
                    user_id,
                    answer_text,
<<<<<<< HEAD
                    status,
                    publication_status
=======
                    publication_status,
                    created_at
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
                )
                VALUES
                (
                    :question_id,
                    :user_id,
                    :answer_text,
<<<<<<< HEAD
                    :status,
                    :publication_status
=======
                    :publication_status,
                    NOW()
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
                )";

        $stmt = $conn->prepare($sql);

        $stmt->execute([
            'question_id' => $questionId,
            'user_id' => $currentUserId,
            'answer_text' => $answerText,
<<<<<<< HEAD
            'status' => $answerStatus,
            'publication_status' => $publicationStatus,
=======
            'publication_status' => $publicationStatus
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
        ]);

        $answerId = (int)$conn->lastInsertId();

        if ($answerId < 1) {
            throw new RuntimeException('Answer insert did not complete.');
        }

        /*
         * RECORD AI MODERATION HISTORY
         */

        recordModerationEvent(
            $conn,
            'answer',
            $answerId,
            'AI',
            $publicationStatus,
            $moderation
        );
        recordCollegeValidationResult(
            $conn,
            'answer',
            $answerId,
            $validation
        );

        /*
         * Update question status only
         * when the answer is published.
         */

        if ($publicationStatus === 'APPROVED') {

            $updateQuestion = $conn->prepare(
                "UPDATE questions
                 SET status = 'Answered'
                 WHERE id = :id
                   AND publication_status = 'APPROVED'
                   AND status = 'Pending'"
            );

            $updateQuestion->execute([
                'id' => $questionId
            ]);
        }

        $conn->commit();
        $_SESSION['flash']['answer_validation'] = [
            'result' => $validation['result'],
            'reason' => $validation['reason'],
            'category' => $validation['category'],
        ];

        header('Location: ' . $buildAnswerUrl(
            (int)$questionId,
            $searchQuery,
            $selectedCategory,
            array_merge(
                $redirectPageExtra,
                ['success' => $publicationStatus === 'APPROVED' ? 'approved' : 'pending']
            )
        ));

        exit();

    } catch (Throwable $ex) {

        if ($conn->inTransaction()) {
            $conn->rollBack();
        }

        error_log(
            'Answer submission failed: ' .
            get_class($ex) . ' (' . $ex->getCode() . ')'
        );

        header('Location: ' . $buildAnswerUrl(
            (int)$questionId,
            $searchQuery,
            $selectedCategory,
            array_merge($redirectPageExtra, ['error' => 'database'])
        ));
        exit();
    }
}

/* =====================================
   FETCH QUESTIONS WITH PAGINATION
===================================== */

$questions = [];
$answerQuery = null;
$answerFetchError = false;

try {
    $whereClauses = ["q.publication_status = 'APPROVED'"];
    $questionParams = [];

<<<<<<< HEAD
    if ($selectedQuestionId !== null) {
        $whereClauses[] = 'q.id = :question_id';
        $questionParams['question_id'] = $selectedQuestionId;
=======
    $selectedQuestionId = filter_input(
        INPUT_GET,
        'question_id',
        FILTER_VALIDATE_INT
    );

    /*
     * If a specific question is selected, fetch it only if it is approved.
     * Authors may view their own question and its relevant answers, but cannot
     * submit an answer to their own question.
     */

    if ($selectedQuestionId !== false && $selectedQuestionId !== null) {

        if ($canAnswer) {

            $sql = "SELECT
                        id,
                        user_id,
                        question_title,
                        question_description,
                        category,
                        created_at
                    FROM questions
                    WHERE id = :id
                      AND publication_status = 'APPROVED'";

            $stmt = $conn->prepare($sql);

            $stmt->execute([
                'id' => $selectedQuestionId
            ]);

        } else {

            $sql = "SELECT
                        id,
                        user_id,
                        question_title,
                        question_description,
                        category,
                        created_at
                    FROM questions
                    WHERE id = :id
                      AND publication_status = 'APPROVED'";

            $stmt = $conn->prepare($sql);

            $stmt->execute([
                'id' => $selectedQuestionId
            ]);
        }

    } else {

        /*
         * Fetch all approved questions
         * except the logged-in user's questions.
         */

        if ($canAnswer) {

            $sql = "SELECT
                        id,
                        user_id,
                        question_title,
                        question_description,
                        category,
                        created_at
                    FROM questions
                    WHERE publication_status = 'APPROVED'
                      AND user_id <> :user_id
                    ORDER BY created_at DESC";

            $stmt = $conn->prepare($sql);

            $stmt->execute([
                'user_id' => $currentUserId
            ]);

        } else {

            $sql = "SELECT
                        id,
                        user_id,
                        question_title,
                        question_description,
                        category,
                        created_at
                    FROM questions
                    WHERE publication_status = 'APPROVED'
                    ORDER BY created_at DESC";

            $stmt = $conn->prepare($sql);
            $stmt->execute();
        }
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
    }

    if ($canAnswer) {
        $whereClauses[] = 'q.user_id <> :user_id';
        $questionParams['user_id'] = $currentUserId;
    }

    if ($searchQuery !== '') {
        $whereClauses[] = "(
            q.question_title LIKE :search_title
            OR q.question_description LIKE :search_desc
            OR EXISTS (
                SELECT 1
                FROM answers a_search
                WHERE a_search.question_id = q.id
                  AND a_search.publication_status = 'APPROVED'
                  AND a_search.answer_text LIKE :search_answer
            )
        )";
        $searchPattern = '%' . $searchQuery . '%';
        $questionParams['search_title'] = $searchPattern;
        $questionParams['search_desc'] = $searchPattern;
        $questionParams['search_answer'] = $searchPattern;
    }

    if ($selectedCategory !== '') {
        $whereClauses[] = 'q.category = :category';
        $questionParams['category'] = $selectedCategory;
    }

    $whereSql = implode(' AND ', $whereClauses);

    // 1. Count total matching questions for pagination
    $countSql = "SELECT COUNT(*) FROM questions q WHERE {$whereSql}";
    $countStmt = $conn->prepare($countSql);
    $countStmt->execute($questionParams);
    $filteredQuestionCount = (int)$countStmt->fetchColumn();

    $totalPages = max(1, (int)ceil($filteredQuestionCount / $perPage));
    if ($pageNumber > $totalPages) {
        $pageNumber = $totalPages;
    }
    $offset = ($pageNumber - 1) * $perPage;

    // 2. Fetch current page of 10 questions
    $sql = "SELECT
                q.id,
                q.user_id,
                q.question_title,
                q.question_description,
                q.category,
                q.created_at
            FROM questions q
            WHERE {$whereSql}
            ORDER BY q.created_at DESC, q.id DESC
            LIMIT :limit OFFSET :offset";

    $stmt = $conn->prepare($sql);
    foreach ($questionParams as $paramKey => $paramValue) {
        $stmt->bindValue(':' . $paramKey, $paramValue);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $questions = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /*
<<<<<<< HEAD
     * FETCH ONLY APPROVED ANSWERS.
=======
     * Show approved answers only after relevance validation. Authors may also
     * see their own pending or rejected answers privately.
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
     */

    $answerQuery = $conn->prepare(
        "SELECT
            a.id,
            a.user_id,
            a.answer_text,
            a.created_at,
            a.publication_status,
            u.full_name AS author_name,
            u.department AS author_department
         FROM answers a
         LEFT JOIN users u ON u.user_id = a.user_id
         WHERE a.question_id = :question_id
<<<<<<< HEAD
           AND a.publication_status = 'APPROVED'
=======
<<<<<<< HEAD
           AND a.status = 'Published'
=======
>>>>>>> c6b1dfa2c9c2ce43f2ebd6c708cc3b1d260ab4cd
           AND (
                (
                    a.publication_status = 'APPROVED'
                    AND validation.result_code = 'RELEVANT'
                )
                OR (
                    a.user_id = :viewer_id
                    AND a.publication_status IN ('PENDING', 'REJECTED')
                )
           )
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
         ORDER BY a.created_at ASC, a.id ASC"
    );

} catch (PDOException $e) {

    error_log("Question Fetch Error: " . $e->getMessage());

    $databaseError = 'Unable to load questions and answers.';
    $answerQuery = null;
    $answerFetchError = true;
}

$rangeStart = $filteredQuestionCount > 0 ? (($pageNumber - 1) * $perPage) + 1 : 0;
$rangeEnd = min($filteredQuestionCount, $pageNumber * $perPage);

?>
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Answers | AITAM Slack</title>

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
   ANSWER PAGE - LIGHT THEME
===================================== */

.answer-container {

    --answer-bg: var(--bg-app, #f5f7fb);
    --answer-card: var(--bg-surface, #ffffff);
    --answer-text: var(--text-primary, #172033);
    --answer-muted: var(--text-secondary, #64748b);
    --answer-border: var(--border-color, #dce3ed);
    --answer-soft: var(--surface-secondary, #f1f5f9);
    --answer-heading: var(--color-navy-950, #102b50);
    --answer-input: var(--bg-surface, #ffffff);
    --answer-category-bg: var(--color-cyan-100, #cffafe);
    --answer-category-text: var(--color-navy-950, #102b50);

    width: 100%;
    max-width: 1100px;

    margin: 40px auto;
    padding: 25px;

    background: var(--answer-bg);
    color: var(--answer-text);

    transition: background 0.3s ease, color 0.3s ease;
}

/* =====================================
   DARK THEME
===================================== */

html[data-theme="dark"] .answer-container,
body[data-theme="dark"] .answer-container {

    --answer-bg: #0b1730;
    --answer-card: #112544;
    --answer-text: #f5f7ff;
    --answer-muted: #c1cee0;
    --answer-border: #29476b;
    --answer-soft: #192f4e;
    --answer-heading: #ffffff;
    --answer-input: #102442;
    --answer-category-bg: #20476a;
    --answer-category-text: #d9f5ff;
}

/* =====================================
   PAGE HEADER
===================================== */

.page-header {
    margin-bottom: 30px;
}

.page-header h1 {
    color: var(--answer-heading);
    font-size: 32px;
    font-weight: 800;
    margin: 0 0 10px;
}

.page-header p {
    color: var(--answer-muted);
    font-size: 16px;
    line-height: 1.7;
    margin: 0;
}

/* =====================================
   SEARCH AND FILTERS
===================================== */

.feed-filters {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(190px, 230px) auto auto;
    gap: 12px;
    margin-bottom: 14px;
}

.feed-filters input,
.feed-filters select {
    min-width: 0;
    padding: 12px 14px;
    color: var(--answer-text);
    background: var(--answer-input);
    border: 1px solid var(--answer-border);
    border-radius: 9px;
}

.feed-filters input::placeholder {
    color: var(--answer-muted);
}

.feed-filter-button {
    padding: 11px 18px;
    border: 0;
    border-radius: 9px;
    color: var(--text-on-brand);
    background: var(--gradient-brand);
    font-weight: 700;
    cursor: pointer;
    transition: var(--transition-fast);
}

.feed-filter-button:hover {
    opacity: 0.9;
}

.feed-clear {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 10px 16px;
    border: 1px solid var(--answer-border);
    border-radius: 9px;
    color: var(--answer-text);
    background: var(--answer-card);
    text-decoration: none;
    font-weight: 700;
}

.feed-clear[hidden],
.question-card[hidden],
.empty-state[hidden] {
    display: none;
}

.feed-meta-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin: 0 0 20px;
}

.feed-count {
    display: inline-block;
    padding: 9px 14px;
    border: 1px solid var(--answer-border);
    border-radius: 20px;
    color: var(--answer-text);
    background: var(--answer-soft);
    font-size: 13px;
    font-weight: 700;
}

.page-indicator {
    color: var(--answer-muted);
    font-size: 14px;
    font-weight: 600;
}

/* =====================================
   QUESTION CARD
===================================== */

.question-card {

    background: var(--answer-card);

    border: 1px solid var(--answer-border);
    border-radius: 14px;

    padding: 25px;
    margin-bottom: 25px;

    box-shadow: 0 4px 15px rgba(0, 0, 0, 0.04);

    transition: background 0.3s ease, border 0.3s ease;
}

html[data-theme="dark"] .question-card,
body[data-theme="dark"] .question-card {
    box-shadow: 0 5px 18px rgba(0, 0, 0, 0.18);
}

.question-card h3 {
    color: var(--answer-heading);
    font-size: 21px;
    font-weight: 700;
    line-height: 1.5;
    margin: 0 0 15px;
}

.question-description {
    color: var(--answer-muted);
    font-size: 15px;
    line-height: 1.8;
    margin-bottom: 18px;
    overflow-wrap: anywhere;
}

/* =====================================
   CATEGORY
===================================== */

.category {
    display: inline-block;

    background: var(--answer-category-bg);
    color: var(--answer-category-text);

    padding: 7px 14px;

    border-radius: 20px;

    font-size: 13px;
    font-weight: 700;
}

/* =====================================
   ANSWERS SECTION
===================================== */

.answers-section {
    margin-top: 25px;
}

.answers-section h4 {
    color: var(--answer-heading);
    font-size: 18px;
    margin: 0 0 15px;
}

/* Individual Answer */

.answer-item {

    background: var(--answer-soft);

    border: 1px solid var(--answer-border);
    border-radius: 10px;

    padding: 17px;
    margin-bottom: 13px;
}

.answer-item p {
    color: var(--answer-text);
    font-size: 15px;
    line-height: 1.8;

    margin: 0 0 12px;

    overflow-wrap: anywhere;
}

.answer-meta {
    color: var(--answer-muted);
    font-size: 13px;
    line-height: 1.6;
}

/* =====================================
   ANSWER FORM
===================================== */

.answer-form {
    margin-top: 25px;
    padding-top: 20px;
    border-top: 1px solid var(--answer-border);
}

.answer-form label {
    display: block;

    color: var(--answer-text);

    font-size: 15px;
    font-weight: 700;

    margin-bottom: 12px;
}

.answer-form textarea {

    width: 100%;
    min-height: 120px;

    padding: 15px;

    background: var(--answer-input);
    color: var(--answer-text);

    border: 1px solid var(--answer-border);
    border-radius: 10px;

    font-family: var(--font-family-base);
    font-size: 15px;
    line-height: 1.6;

    resize: vertical;
    outline: none;

    transition: 0.2s ease;
}

.answer-form textarea::placeholder {
    color: var(--answer-muted);
    opacity: 0.8;
}

.answer-form textarea:focus {
    border-color: var(--color-blue-500, #3182ce);
    box-shadow: 0 0 0 3px rgba(49, 130, 206, 0.15);
}

/* =====================================
   SUBMIT BUTTON
===================================== */

.answer-form button {

    display: inline-block;

    margin-top: 15px;
    padding: 12px 25px;

    background: var(--gradient-brand);
    color: var(--text-on-brand);

    border: none;
    border-radius: 9px;

    font-family: var(--font-family-base);
    font-size: 15px;
    font-weight: 700;

    cursor: pointer;

    transition: var(--transition-fast);
}

.answer-form button:hover {
    opacity: 0.9;
    transform: translateY(-2px);
}

.answer-form button:focus-visible {
    outline: 2px solid var(--color-blue-500, #3182ce);
    outline-offset: 3px;
}

/* =====================================
   SUCCESS AND ERROR MESSAGES
===================================== */

.message {

    padding: 15px 18px;

    border-radius: 9px;
    margin-bottom: 22px;

    font-size: 14px;
    line-height: 1.6;
}

.message.success {
    background: rgba(22, 163, 74, 0.12);
    color: var(--answer-text);
    border: 1px solid #16a34a;
}

.message.review {
    background: rgba(217, 153, 32, 0.13);
    color: var(--answer-text);
    border: 1px solid #d69e2e;
}

.message.error,
.message.database-error {
    background: rgba(220, 38, 38, 0.12);
    color: var(--answer-text);
    border: 1px solid #dc2626;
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
    margin-top: 28px;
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
    color: var(--answer-text, var(--text-primary));
    text-decoration: none;
    font-family: var(--font-family-base);
    font-size: 16px;
    font-weight: 500;
    transition: background 0.18s ease, color 0.18s ease, border-color 0.18s ease;
}

.page-btn:hover:not(.disabled):not(.active) {
    background: var(--answer-soft, var(--surface-secondary));
    color: var(--color-blue-800, #1c4d8d);
}

.page-btn.active {
    background: rgba(73, 136, 196, 0.16);
    color: var(--color-blue-800, #1c4d8d);
    font-weight: 700;
}

.page-btn.nav-arrow {
    color: var(--answer-muted, var(--text-secondary));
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
    color: var(--answer-muted, var(--text-secondary));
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

    padding: 45px 20px;

    background: var(--answer-card);

    border: 1px dashed var(--answer-border);
    border-radius: 14px;
}

.empty-state h3 {
    color: var(--answer-heading);
    font-size: 21px;
    margin: 0 0 10px;
}

.empty-state p {
    color: var(--answer-muted);
    font-size: 15px;
    line-height: 1.7;
}

/* =====================================
   BACK LINK
===================================== */

.back-link {

    display: inline-block;

    margin-top: 15px;
    padding: 12px 20px;

    background: var(--color-blue-600);
    color: var(--text-on-brand);

    border-radius: 9px;

    text-decoration: none;
    font-size: 14px;
    font-weight: 700;

    transition: var(--transition-fast);
}

.back-link:hover {
    opacity: 0.9;
    transform: translateY(-2px);
}

/* =====================================
   RESPONSIVE DESIGN
===================================== */

@media (max-width: 768px) {

    .answer-container {
        margin: 25px auto;
        padding: 18px;
    }

    .page-header h1 {
        font-size: 27px;
    }

    .question-card {
        padding: 20px;
    }

    .feed-filters {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    }

}

@media (max-width: 480px) {

    .answer-container {
        margin: 15px auto;
        padding: 13px;
    }

    .page-header h1 {
        font-size: 24px;
    }

    .page-header p {
        font-size: 14px;
    }

    .question-card {
        padding: 16px;
    }

    .question-card h3 {
        font-size: 18px;
    }

    .feed-filters {
        grid-template-columns: 1fr;
    }

    .feed-filters input,
    .feed-filters select,
    .feed-filter-button,
    .feed-clear {
        width: 100%;
    }

    .answer-form button {
        width: 100%;
    }

}

    </style>

</head>

<body>

<?php include 'nav.php'; ?>

<main class="answer-container">

    <!-- PAGE HEADER -->
    <header class="page-header">

        <h1>Questions & Answers</h1>

        <p>
            View questions and share your knowledge with others.
        </p>

    </header>


    <!-- SUCCESS MESSAGE -->
    <?php if (isset($_GET['success'])): ?>

        <div class="message <?= $_GET['success'] === 'approved' ? 'success' : 'review' ?>" role="status">
<<<<<<< HEAD
=======

>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
            <?php if ($_GET['success'] === 'approved'): ?>
                Your answer has been published successfully!
            <?php elseif ($_GET['success'] === 'irrelevant'): ?>
                Your answer does not address this question and was not submitted.
            <?php else: ?>
                Your answer could not be confirmed as safe and relevant, so it was not published. The original submission is retained.
            <?php endif; ?>
<<<<<<< HEAD
=======
        <?php if ($_GET['success'] === 'approved'): ?>
            Your answer has been published successfully!
        <?php elseif ($_GET['success'] === 'irrelevant'): ?>
            Your answer does not address this question and was not submitted.
        <?php else: ?>
            Your answer could not be confirmed as safe and relevant, so it was not published. The original submission is retained.
        <?php endif; ?>
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
        </div>

    <?php endif; ?>

    <?php if (is_array($answerValidationNotice)): ?>
        <div class="message <?= ($answerValidationNotice['result'] ?? '') === 'RELEVANT' ? 'success' : 'review' ?>" role="status">
            <strong>
                Validation: <?= e((string)($answerValidationNotice['result'] ?? 'REVIEW_REQUIRED')) ?>
                · <?= e((string)($answerValidationNotice['category'] ?? 'Unknown')) ?>
            </strong>
            <?= e((string)($answerValidationNotice['reason'] ?? 'Moderator review is required.')) ?>
        </div>
    <?php endif; ?>


    <!-- ERROR MESSAGE -->
    <?php if (isset($_GET['error'])): ?>

        <div class="message error" role="alert">

            <?php

            if ($_GET['error'] === 'database') {

                echo 'Unable to save your answer. Please try again.';

            } elseif ($_GET['error'] === 'notfound') {

                echo 'The selected question was not found or is not available for answering.';

            } else {

                echo 'Unable to submit your answer. Please check your input.';

            }

            ?>

        </div>

    <?php endif; ?>


    <!-- DATABASE ERROR -->
    <?php if ($databaseError !== ''): ?>

        <div class="message database-error" role="alert">
            <?= e($databaseError) ?>
        </div>

    <?php endif; ?>


    <form class="feed-filters" method="get" action="answer.php" role="search">
        <?php if ($selectedQuestionId !== null): ?>
            <input
                type="hidden"
                name="question_id"
                value="<?= e((string)$selectedQuestionId) ?>"
            >
        <?php endif; ?>

        <input
            type="search"
            name="q"
            id="question-search"
            value="<?= htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8') ?>"
            placeholder="Search questions or answers by keyword..."
            aria-label="Search questions or answers"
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

        <button class="feed-filter-button" type="submit">Search</button>
        <a
            class="feed-clear"
            id="clear-feed-filters"
            href="<?= e($clearFiltersUrl) ?>"
            <?= $hasActiveFilters ? '' : 'hidden' ?>
        >Clear</a>
    </form>

    <div class="feed-meta-bar">
        <div class="feed-count" role="status">
            Total <span id="visible-question-count"><?= e((string)$filteredQuestionCount) ?></span>
            <?= $filteredQuestionCount === 1 ? 'question' : 'questions' ?>
        </div>

        <?php if ($filteredQuestionCount > 0): ?>
            <div class="page-indicator">
                Showing <?= e((string)$rangeStart) ?>–<?= e((string)$rangeEnd) ?> of <?= e((string)$filteredQuestionCount) ?>
                (Page <?= e((string)$pageNumber) ?> of <?= e((string)$totalPages) ?>)
            </div>
        <?php endif; ?>
    </div>

    <!-- DISPLAY QUESTIONS -->
    <section id="question-feed">
    <?php if (count($questions) > 0): ?>

        <?php foreach ($questions as $question): ?>

            <article
                class="question-card"
                id="question-<?= e((string)$question['id']) ?>"
                data-category="<?= e((string)$question['category']) ?>"
            >

                <h3>
                    <?= e((string)$question['question_title']) ?>
                </h3>

                <p class="question-description">
                    <?= nl2br(e((string)$question['question_description'])) ?>
                </p>

                <span class="category">
                    <?= e((string)$question['category']) ?>
                </span>


                <!-- ANSWERS SECTION -->
                <div class="answers-section">

                    <h4>Answers</h4>

                    <?php

                    $answers = [];

                    if ($answerQuery !== null) {
                        try {
                            $answerQuery->execute([
                                'question_id' => $question['id'],
                            ]);

                            $answers = $answerQuery->fetchAll(
                                PDO::FETCH_ASSOC
                            );
                        } catch (PDOException $e) {
                            error_log('Answer Fetch Error: ' . $e->getMessage());
                            $answerFetchError = true;
                            $answerQuery = null;
                        }

                    }

                    ?>


                    <!-- EXISTING ANSWERS -->
                    <?php if ($answerFetchError): ?>

                        <p class="answer-meta" role="alert">
                            Unable to load answers.
                        </p>

                    <?php elseif (count($answers) > 0): ?>

                        <?php foreach ($answers as $answer): ?>

                            <div class="answer-item">

                                <p class="answer-search-text">
                                    <?= nl2br(e((string)$answer['answer_text'])) ?>
                                </p>

                                <div class="answer-meta">

                                    <?php if (!empty($answer['author_name'])): ?>

                                        <?= e((string)$answer['author_name']) ?>

                                        <?php if (!empty($answer['author_department'])): ?>
                                            · <?= e((string)$answer['author_department']) ?>
                                        <?php endif; ?>

                                    <?php else: ?>

                                        <?= (int)$answer['user_id'] > 0
                                            ? 'Student #' . e((string)$answer['user_id'])
                                            : 'Answered publicly' ?>

                                    <?php endif; ?>

                                    |

                                    <?php
                                    $answerDate = strtotime(
                                        (string)($answer['created_at'] ?? '')
                                    );
                                    ?>

                                    <?= e($answerDate ? date('d M Y, h:i A', $answerDate) : 'Unknown') ?>

                                </div>

                            </div>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <p class="answer-meta">
                            No answers yet
                        </p>

                    <?php endif; ?>

                </div>


                <!-- SUBMIT ANSWER FORM -->
                <?php if ($canAnswer): ?>

                    <form method="POST"
                          action="answer.php"
                          class="answer-form">

                        <input
                            type="hidden"
                            name="question_id"
                            value="<?= e((string)$question['id']) ?>"
                        >

                        <input
                            type="hidden"
                            name="page"
                            value="<?= e((string)$pageNumber) ?>"
                        >

                        <input
                            type="hidden"
                            name="q"
                            value="<?= htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8') ?>"
                        >

                        <input
                            type="hidden"
                            name="category"
                            value="<?= e($selectedCategory) ?>"
                        >

                        <?= csrf_field() ?>

                        <input
                            type="hidden"
                            name="submission_token"
                            value="<?= e(moderationSubmissionToken('answer', (int)$question['id'])) ?>"
                        >

                        <label for="answer-<?= e((string)$question['id']) ?>">
                            Write Your Answer (up to 10,000 characters)
                        </label>

                        <textarea
                            id="answer-<?= e((string)$question['id']) ?>"
                            name="answer_text"
                            maxlength="10000"
                            placeholder="Type your answer here..."
                            required
                        ></textarea>

                        <button type="submit">
                            Submit Answer
                        </button>

                    </form>

                <?php elseif (!$canAnswer): ?>

                    <p class="answer-meta">
                        <a href="login.php">Sign in</a> to submit an answer.
                    </p>

                <?php endif; ?>

            </article>

        <?php endforeach; ?>

    <?php endif; ?>
    <div
        class="empty-state"
        id="question-empty-state"
        <?= count($questions) > 0 || $databaseError !== '' ? 'hidden' : '' ?>
    >
        <h3>No matching questions or answers found</h3>
        <p>Try a different keyword or category.</p>
    </div>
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

        <nav class="pagination-nav" aria-label="Questions and answers pagination">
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


    <!-- BACK LINK -->
    <a href="question-history.php" class="back-link">
        View Questions
    </a>

</main>

<?php include __DIR__ . '/footer.php'; ?>

<script>
    const questionSearch = document.getElementById('question-search');
    const questionCategory = document.getElementById('question-category');
    const clearFeedFilters = document.getElementById('clear-feed-filters');

    function syncClearButtonVisibility() {
        clearFeedFilters.hidden =
            questionSearch.value.trim() === '' && questionCategory.value === '';
    }

    questionSearch.addEventListener('input', syncClearButtonVisibility);
    questionCategory.addEventListener('change', () => {
        syncClearButtonVisibility();
        questionCategory.form.submit();
    });
    syncClearButtonVisibility();
</script>

</body>
</html>
