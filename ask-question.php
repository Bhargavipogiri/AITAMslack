<?php
require_once __DIR__ . '/includes/bootstrap.php';

// Hide deprecated notices on this page only.
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

// Your existing require_once statements continue below.

/* =====================================
   ERROR REPORTING
===================================== */

error_reporting(E_ALL);
ini_set('log_errors', '1');

/* =====================================
   LOGIN PROTECTION
===================================== */

$user = require_login('ask-question.php');

$userId = (int)($user['user_id'] ?? $user['id'] ?? 0);

error_log('ASK QUESTION DEBUG: Login successful. User ID: ' . $userId);

if ($userId <= 0) {
    redirect('login.php');
}

/* =====================================
   LOAD AI HELPERS
===================================== */

require_once __DIR__ . '/includes/ai_helpers.php';
require_once __DIR__ . '/includes/ai_validation.php';
require_once __DIR__ . '/includes/question_hashtags.php';
require_once __DIR__ . '/includes/content_moderation.php';

error_log('ASK QUESTION DEBUG: AI helpers loaded');

/* =====================================
   PAGE VARIABLES
===================================== */

$pageTitle = 'Ask a question';
$pageStylesheet = './assets/css/ask-question.css';

$errors = [];

$old = [
    'title' => '',
    'body' => '',
    'category_id' => '',
];

$categories = [
    'Admissions',
    'Academics',
    'Placements',
    'Campus Life',
];

$textLength = static function (string $value): int {
    return function_exists('mb_strlen')
        ? mb_strlen($value, 'UTF-8')
        : strlen($value);
};

$questionIntentPrecheck = static function (string $text): array {
    $text = trim($text);
    $normalized = function_exists('mb_strtolower')
        ? mb_strtolower($text, 'UTF-8')
        : strtolower($text);

    if (function_exists('Normalizer') && class_exists('Normalizer')) {
        $unicodeNormalized = Normalizer::normalize($normalized, Normalizer::FORM_C);
        if (is_string($unicodeNormalized)) {
            $normalized = $unicodeNormalized;
        }
    }

    $normalized = preg_replace('/[\p{Z}\p{Cc}\p{Cf}]+/u', ' ', $normalized) ?? $normalized;
    $normalized = preg_replace('/([A-Za-z])\1{2,}/', '$1', $normalized) ?? $normalized;
    $normalized = trim(preg_replace('/\s+/u', ' ', $normalized) ?? $normalized);
    $compact = preg_replace('/[^a-z0-9]/', '', $normalized) ?? $normalized;

    $collegeTarget = preg_match(
        '/\b(?:aitam|college|clg|avishkar|faculty|students?|management|principal|hod|department|buses?|hostel|library)\b/u',
        $normalized
    ) === 1;

    $personalNegative = (
        preg_match('/\b(?:bagodhu|bagovu|bagodu|nachavu|nachadhu|nachaledhu|ledhu|ledu|assalu|bekar|ghatiya|worst|pathetic|bad|useless|garbage)\b/u', $normalized) === 1
        && preg_match('/\b(?:join|joining|chese|chesetunnaru|nachadhu|ledhu|ledu|bagodhu|bagodu)\b/u', $normalized) === 1
    );

    $abusiveSlang = (
        preg_match('/\b(?:dobbi|pedda bokka|bokka|lanja|lanjakodaka|madarchod|motherfucker|fuck|idiot|stupid|bitch|whore)\b/u', $normalized) === 1
        || str_contains($compact, 'dobbi')
        || str_contains($compact, 'bokka')
    );

    $targetedInsult = (
        $collegeTarget
        && preg_match('/\b(?:worst|useless|garbage|fraud|fake|pathetic|corrupt|stupid|idiot|dirty|shameful|nonsense|bloody|bakwas|bekar|ghatiya|bagodhu|bagodu|nachadhu|nachaledhu)\b/u', $normalized) === 1
    );

    $negativeRant = (
        preg_match('/\b(?:andharu|all|everyone)\b/u', $normalized) === 1
        && preg_match('/\b(?:dobbi|dobi|corrupt|dirty|fraud|stupid|waste|nonsense)\b/u', $normalized) === 1
    );
    $negativeEventOrCollege = (
        preg_match('/\b(?:aitam|college|clg|collage|avishkar|event|events|programme|program)\b/u', $normalized) === 1
        && preg_match('/\b(?:bagovu|bagodhu|bagodu|nachavu|nachadhu|nachaledhu|bokka|pedda|worst|bad|waste|useless|bekar|ghatiya|baledhu|baledhu)\b/u', $normalized) === 1
    );

    $bokkaLaClaim = preg_match(
        '/\b(?:aitam|college|avishkar|faculty|management)\b.{0,80}\b(?:bokka|bokka la|garbage|worst|bagodhu|bagodu)\b/u',
        $normalized
    ) === 1;
    $negativeEventClaim = (
        preg_match('/\b(?:avishkar|event|programme|program|festival)\b/u', $normalized) === 1
        && preg_match('/\b(?:bagodhu|bagodu|nachadhu|nachaledhu|worst|bad|useless|pathetic|bekar|ghatiya)\b/u', $normalized) === 1
    );

    if ($abusiveSlang) {
        return [
            'matched' => true,
            'violation' => 'abusive_or_vulgar',
            'reason' => 'Abusive or vulgar language is not allowed.',
        ];
    }
    if ($bokkaLaClaim) {
        return [
            'matched' => true,
            'violation' => 'disrespectful_claim',
            'reason' => 'The question uses disrespectful wording or presents an unsupported negative claim.',
        ];
    }
    if ($negativeEventOrCollege) {
        return [
            'matched' => true,
            'violation' => 'negative_college_or_event',
            'reason' => 'The statement negatively disparages AITAM, a college event, or college community rather than asking a respectful information question.',
        ];
    }
    if ($negativeEventClaim) {
        return [
            'matched' => true,
            'violation' => 'negative_event_statement',
            'reason' => 'The statement disparages a college event or programme rather than asking a genuine or constructive question.',
        ];
    }
    if ($personalNegative) {
        return [
            'matched' => true,
            'violation' => 'personal_negative_statement',
            'reason' => 'This is a personal negative statement without a genuine college-related request.',
        ];
    }
    if ($negativeRant) {
        return [
            'matched' => true,
            'violation' => 'insulting_negative_rant',
            'reason' => 'The statement makes a disrespectful generalization or insulting accusation.',
        ];
    }
    if ($targetedInsult) {
        return [
            'matched' => true,
            'violation' => 'targeted_insult',
            'reason' => 'The question insults or damages the reputation of AITAM or its community.',
        ];
    }

    return ['matched' => false];
};

/* =====================================
   PROCESS FORM SUBMISSION
===================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $titleInput = $_POST['title'] ?? '';
    $bodyInput = $_POST['body'] ?? '';
    $categoryInput = $_POST['category_id'] ?? '';

    $old['title'] = is_string($titleInput)
        ? trim($titleInput)
        : '';

    $old['body'] = is_string($bodyInput)
        ? trim($bodyInput)
        : '';

    $old['category_id'] = is_string($categoryInput)
        ? trim($categoryInput)
        : '';

    $selectedCategory = '';

    /* TITLE VALIDATION */

    $titleLength = $textLength($old['title']);

    if ($titleLength < 15 || $titleLength > 220) {
        $errors[] = 'Question title must contain between 15 and 220 characters.';
    }

    /* DESCRIPTION VALIDATION */

    $bodyLength = $textLength($old['body']);

    if ($bodyLength < 30 || $bodyLength > 10000) {
        $errors[] = 'Question details must contain between 30 and 10,000 characters.';
    }

    /* CATEGORY VALIDATION */

    if (!in_array($old['category_id'], $categories, true)) {
        $errors[] = 'Please select a valid question category.';
    } else {
        $selectedCategory = $old['category_id'];
    }

    /* DATABASE AND AI VALIDATION */

    if ($errors === []) {
        $basicQuality = moderationBasicQualityCheck('question', $old['title'] . ' ' . $old['body']);
        if (!$basicQuality['ok']) {
            $errors[] = (string)$basicQuality['reason'];
        }
        if ($errors === []) {
            $connection = db();
            $duplicateCheck = findPotentialDuplicateQuestions(
                $connection,
                $old['title']
            );
            if (!empty($duplicateCheck['matches'])) {
                $errors[] = 'A similar question may already exist. Please search the existing questions before submitting.';
            }
        }
    }

    if ($errors === []) {

        $connection = db();

        try {

            /* CHECK SUBMISSION TOKEN */

            $submissionToken = $_POST['submission_token'] ?? null;

            if (!consumeModerationSubmissionToken(
                'question',
                0,
                $submissionToken
            )) {
                throw new InvalidArgumentException(
                    'The submission token is invalid or expired.'
                );
            }

            /* AI validation must approve both the title and description before saving. */

            if (groqRateLimitAllowed($userId, 'question')) {
                $pairPrecheck = moderationValidateQuestionPair(
                    $old['title'],
                    $old['body']
                );
                $localPrecheck = $pairPrecheck['decision'] === 'REJECT'
                    ? [
                        'matched' => true,
                        'violation' => 'title_description_validation',
                        'reason' => (string)$pairPrecheck['reason'],
                        'title_relevant' => (bool)$pairPrecheck['title_relevant'],
                        'description_relevant' => (bool)$pairPrecheck['description_relevant'],
                        'title_meaningful' => (bool)$pairPrecheck['title_meaningful'],
                        'description_meaningful' => (bool)$pairPrecheck['description_meaningful'],
                        'title_description_related' => (bool)$pairPrecheck['topic_match'],
                        'contains_unrelated_question' => !(bool)$pairPrecheck['topic_match'],
                        'title_abusive' => (bool)$pairPrecheck['title_abusive'],
                        'description_abusive' => (bool)$pairPrecheck['description_abusive'],
                    ]
                    : $questionIntentPrecheck(
                        $old['title'] . "\n" . $old['body']
                    );
                if (!empty($localPrecheck['matched'])) {
                    $moderation = [
                        'ok' => true,
                        'api_status' => 'local_semantic_precheck',
                        'model' => 'multilingual-local-precheck',
                        'moderation' => [
                            'content_type' => 'question',
                            'decision' => 'REJECTED',
                            'validation_decision' => 'REJECT',
                            'category' => collegeKnowledgeBaseCategory($selectedCategory) === 'CAMPUS_LIFE'
                                ? 'Campus Life'
                                : ucfirst(strtolower((string)collegeKnowledgeBaseCategory($selectedCategory))),
                            'confidence' => 0.96,
                            'reason' => (string)$localPrecheck['reason'],
                            'violations' => [(string)$localPrecheck['violation']],
                            'is_college_related' => false,
                            'is_relevant_to_selected_category' => false,
                            'is_meaningful' => false,
                            'is_spam' => false,
                            'is_vulgar' => $localPrecheck['violation'] === 'abusive_or_vulgar',
                            'is_abusive' => in_array(
                                $localPrecheck['violation'],
                                ['abusive_or_vulgar', 'disrespectful_claim', 'targeted_insult', 'negative_college_or_event', 'negative_event_statement'],
                                true
                            ),
                            'is_hateful' => false,
                            'is_threatening' => false,
                            'is_harassing' => false,
                            'title_relevant' => (bool)($localPrecheck['title_relevant'] ?? false),
                            'description_relevant' => (bool)($localPrecheck['description_relevant'] ?? false),
                            'title_meaningful' => (bool)($localPrecheck['title_meaningful'] ?? false),
                            'description_meaningful' => (bool)($localPrecheck['description_meaningful'] ?? false),
                            'title_description_related' => (bool)($localPrecheck['title_description_related'] ?? false),
                            'contains_unrelated_question' => (bool)($localPrecheck['contains_unrelated_question'] ?? false),
                            'title_abusive' => (bool)($localPrecheck['title_abusive'] ?? false),
                            'description_abusive' => (bool)($localPrecheck['description_abusive'] ?? false),
                        ],
                    ];
                } else {
                    $moderation = moderateQuestion(
                        $old['title'],
                        $old['body'],
                        [],
                        $selectedCategory
                    );
                }
            } else {
                $moderation = groqModerationFailure(
                    'question',
                    'rate_limited'
                );
            }

            error_log(
                'Question AI validation status: ' .
                ($moderation['api_status'] ?? 'unknown')
            );
            $questionDecision = collegeQuestionKnowledgeBaseDecision(
                $moderation,
                $selectedCategory
            );

            /* Save only an explicit AI acceptance. */

            if (($questionDecision['result'] ?? '') === 'API_ERROR') {
                try {
                    $connection->beginTransaction();
                    $insert = $connection->prepare(
                        "INSERT INTO questions
                         (user_id, question_title, question_description, category, status, publication_status, created_at)
                         VALUES (:user_id, :title, :description, :category, 'Pending', 'PENDING', NOW())"
                    );
                    $insert->execute([
                        ':user_id' => $userId,
                        ':title' => $old['title'],
                        ':description' => $old['body'],
                        ':category' => $selectedCategory,
                    ]);
                    $questionId = (int)$connection->lastInsertId();
                    moderationStoreReportedQuestion(
                        $connection,
                        $questionId,
                        $userId,
                        'AI moderation was unavailable; the submission requires administrator review.',
                        groqModerationFailure('question', 'FAILED')
                    );
                    recordModerationEvent(
                        $connection,
                        'question',
                        $questionId,
                        'AI',
                        'PENDING',
                        groqModerationFailure('question', 'FAILED'),
                        null,
                        null,
                        ['detected_language' => moderationDetectedLanguage($old['title'] . ' ' . $old['body'])]
                    );
                    $connection->commit();
                } catch (Throwable $storageError) {
                    if ($connection->inTransaction()) {
                        $connection->rollBack();
                    }
                    error_log('Question moderation-review storage failed: ' . get_class($storageError));
                }
                $errors[] = 'AI moderation is temporarily unavailable. Your question was withheld for administrator review.';
            } elseif (($questionDecision['result'] ?? '') === 'REJECT') {
                try {
                    $connection->beginTransaction();
                    $insert = $connection->prepare(
                        "INSERT INTO questions
                         (user_id, question_title, question_description, category, status, publication_status, created_at)
                         VALUES (:user_id, :title, :description, :category, 'Pending', 'REJECTED', NOW())"
                    );
                    $insert->execute([
                        ':user_id' => $userId,
                        ':title' => $old['title'],
                        ':description' => $old['body'],
                        ':category' => $selectedCategory,
                    ]);
                    $questionId = (int)$connection->lastInsertId();
                    moderationStoreReportedQuestion(
                        $connection,
                        $questionId,
                        $userId,
                        (string)($questionDecision['explanation'] ?? 'The question was rejected by AI moderation.'),
                        $moderation
                    );
                    recordModerationEvent(
                        $connection,
                        'question',
                        $questionId,
                        'AI',
                        'REJECTED',
                        $moderation,
                        null,
                        null,
                        ['detected_language' => moderationDetectedLanguage($old['title'] . ' ' . $old['body'])]
                    );
                    $connection->commit();
                } catch (Throwable $storageError) {
                    if ($connection->inTransaction()) {
                        $connection->rollBack();
                    }
                    error_log('Rejected question storage failed: ' . get_class($storageError));
                }
                $errors[] = moderationClearRejectionMessage(
                    $moderation,
                    ['content_type' => 'question']
                );

            } elseif (($questionDecision['result'] ?? '') === 'REVIEW_REQUIRED') {
                try {
                    $connection->beginTransaction();
                    $insert = $connection->prepare(
                        "INSERT INTO questions
                         (user_id, question_title, question_description, category, status, publication_status, created_at)
                         VALUES (:user_id, :title, :description, :category, 'Pending', 'PENDING', NOW())"
                    );
                    $insert->execute([
                        ':user_id' => $userId,
                        ':title' => $old['title'],
                        ':description' => $old['body'],
                        ':category' => $selectedCategory,
                    ]);
                    $questionId = (int)$connection->lastInsertId();
                    moderationStoreReportedQuestion(
                        $connection,
                        $questionId,
                        $userId,
                        (string)($questionDecision['explanation'] ?? 'The question requires administrator review.'),
                        $moderation
                    );
                    recordModerationEvent(
                        $connection,
                        'question',
                        $questionId,
                        'AI',
                        'PENDING',
                        $moderation,
                        null,
                        null,
                        ['detected_language' => moderationDetectedLanguage($old['title'] . ' ' . $old['body'])]
                    );
                    $connection->commit();
                } catch (Throwable $storageError) {
                    if ($connection->inTransaction()) {
                        $connection->rollBack();
                    }
                    error_log('Question review storage failed: ' . get_class($storageError));
                }
                $errors[] = 'AI moderation requires administrator review. Your question was not submitted.';
            } elseif (($questionDecision['result'] ?? '') === 'ACCEPT') {

                $publicationStatus = 'APPROVED';
                $moderationCategory = collegeKnowledgeBaseCategory(
                    (string)($moderation['moderation']['category'] ?? '')
                );
                if ($moderationCategory !== null) {
                    $selectedCategory = $moderationCategory === 'CAMPUS_LIFE'
                        ? 'Campus Life'
                        : ucwords(strtolower(str_replace('_', ' ', $moderationCategory)));
                }
                $validation = collegeValidationResult(
                    'question',
                    'RELEVANT_AND_SUPPORTED',
                    $selectedCategory,
                    'xai_knowledge_base',
                    $moderation['model'] ?? null
                );

                /* SAVE QUESTION */

                $connection->beginTransaction();
                $accountStatusStmt = $connection->prepare(
                    'SELECT status FROM users WHERE user_id = :user_id FOR UPDATE'
                );
                $accountStatusStmt->execute([':user_id' => $userId]);

                if ($accountStatusStmt->fetchColumn() !== 'active') {
                    $connection->rollBack();
                    unset(
                        $_SESSION['user_id'],
                        $_SESSION['full_name'],
                        $_SESSION['email'],
                        $_SESSION['department'],
                        $_SESSION['role'],
                        $_SESSION['profile_image']
                    );
                    $_SESSION['login_error'] =
                        'Your account has been suspended. Contact the administrator.';
                    redirect('login.php');
                }

                $insert = $connection->prepare(
                    "INSERT INTO questions
                    (
                        user_id,
                        question_title,
                        question_description,
                        category,
                        status,
                        publication_status,
                        created_at
                    )
                    VALUES
                    (
                        :user_id,
                        :question_title,
                        :question_description,
                        :category,
                        :status,
                        :publication_status,
                        NOW()
                    )"
                );

                $insert->execute([
                    ':user_id' => $userId,
                    ':question_title' => $old['title'],
                    ':question_description' => $old['body'],
                    ':category' => $selectedCategory,
                    ':status' => 'Pending',
                    ':publication_status' => $publicationStatus,
                ]);

                $questionId = (int)$connection->lastInsertId();

                if ($insert->rowCount() !== 1 || $questionId <= 0) {
                    throw new RuntimeException(
                        'Question could not be inserted.'
                    );
                }

                if ($publicationStatus === 'PENDING') {
                    moderationStoreReportedQuestion(
                        $connection,
                        $questionId,
                        $userId,
                        (string)($questionDecision['explanation'] ?? 'The question requires administrator verification.'),
                        $moderation
                    );
                }

                generateAndStoreQuestionHashtags(
                    $connection,
                    $questionId,
                    $old['title'],
                    $old['body'],
                    $selectedCategory
                );

                /* RECORD AI MODERATION EVENT */

                recordModerationEvent(
                    $connection,
                    'question',
                    $questionId,
                    'AI',
                    $publicationStatus,
                    $moderation,
                    null,
                    null,
                    ['detected_language' => moderationDetectedLanguage($old['title'] . ' ' . $old['body'])]
                );

                /* RECORD COLLEGE VALIDATION */

                recordCollegeValidationResult(
                    $connection,
                    'question',
                    $questionId,
                    $validation
                );

                /* COMMIT TRANSACTION */

                $connection->commit();

                /* SUCCESS MESSAGE */

                set_flash(
                    'success',
                    $publicationStatus === 'APPROVED'
                        ? 'Question submitted successfully!'
                        : 'Your submission has been received and is awaiting administrator verification. It is not publicly visible yet.'
                );

                redirect('question-history.php');
            }

        } catch (Throwable $exception) {

            /* ROLLBACK */

            if (
                isset($connection) &&
                $connection instanceof PDO &&
                $connection->inTransaction()
            ) {
                $connection->rollBack();
            }

            /* SAFE ERROR LOGGING */

            $privateValues = array_values(array_filter([
                $old['title'],
                $old['body'],
            ], static fn($value) => $value !== ''));

            $safeMessage = str_replace(
                $privateValues,
                '[content redacted]',
                $exception->getMessage()
            );

            $safeMessage = preg_replace(
                '/[\r\n\t]+/',
                ' ',
                $safeMessage
            ) ?? '';

            error_log(
                'ASK QUESTION SUBMISSION ERROR: ' .
                substr($safeMessage, 0, 1000)
            );

            if ($exception instanceof InvalidArgumentException) {

                $errors[] =
                    'Your form has expired or was already submitted. Please refresh the page and try again.';

            } else {

                $errors[] =
                    'Something went wrong while submitting your question. Please try again later.';
            }
        }
    }
}

/* =====================================
   GENERATE FORM TOKEN
===================================== */

$moderationToken = moderationSubmissionToken('question', 0);

/* =====================================
   FLASH MESSAGES
===================================== */

$successMessage = $_SESSION['flash']['success'] ?? '';
$errorMessage = $_SESSION['flash']['error'] ?? '';

unset($_SESSION['flash']['success']);
unset($_SESSION['flash']['error']);

/* =====================================
   LOAD HEADER
===================================== */

require __DIR__ . '/includes/header.php';
?>

<link rel="stylesheet" href="./assets/css/root.css">
<link rel="stylesheet" href="./assets/css/ask-question.css?v=3">

<main id="ask-question-page" class="ask-question-page">

    <div class="ask-question-heading">
        <h1 >Ask a Question</h1>
        <p>
            Have a doubt or need help? Share your question with the AITAM
            community and get answers from fellow students.
        </p>
    </div>

    <div class="ask-question-layout">

        <section class="ask-question-card">

            <h2 class="ask-question-form-title">
                Write your question
            </h2>

            <p class="ask-question-form-subtitle">
                Provide a clear title, select the correct category, and
                explain your question in detail.
            </p>

            <?php if ($successMessage !== ''): ?>
                <div class="aq-success-box" role="status">
                    <?= e($successMessage) ?>
                </div>
            <?php endif; ?>

            <?php if ($errorMessage !== ''): ?>
                <div class="aq-error-box" role="alert">
                    <?= e($errorMessage) ?>
                </div>
            <?php endif; ?>

            <?php if ($errors !== []): ?>
                <div class="aq-error-box" role="alert">
                    <strong>Please correct the following:</strong>

                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?= e($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form
                id="askQuestionForm"
                method="POST"
                action=""
                autocomplete="off"
            >

                <?= csrf_field() ?>

                <input
                    type="hidden"
                    name="submission_token"
                    value="<?= e($moderationToken) ?>"
                >

                <div class="aq-field">

                    <div class="aq-label-row">
                        <label class="aq-label" for="questionTitle">
                            Question Title <span class="aq-required">*</span>
                        </label>

                        <span class="aq-counter" id="titleCounter">
                            <?= $textLength($old['title']) ?>/220
                        </span>
                    </div>

                    <input
                        type="text"
                        id="questionTitle"
                        name="title"
                        class="aq-input"
                        placeholder="Enter a clear title for your question"
                        minlength="15"
                        maxlength="220"
                        value="<?= e($old['title']) ?>"
                        required
                    >

                    <small class="aq-help">
                        Write a short and meaningful title that clearly
                        explains what you want to know. Minimum 15 characters.
                    </small>

                </div>

                <div class="aq-field">

                    <div class="aq-label-row">
                        <label class="aq-label" for="questionCategory">
                            Category <span class="aq-required">*</span>
                        </label>
                    </div>

                    <select
                        id="questionCategory"
                        name="category_id"
                        class="aq-select"
                        required
                    >

                        <option value="">
                            Select a question category
                        </option>

                        <?php foreach ($categories as $category): ?>
                            <option
                                value="<?= e($category) ?>"
                                <?= $old['category_id'] === $category ? 'selected' : '' ?>
                            >
                                <?= e($category) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>

                    <div class="aq-category-note">
                        <strong>Choose the appropriate category:</strong>
                        Admissions for admission-related queries, Academics
                        for courses and exams, Placements for career and
                        placement queries, and Campus Life for campus
                        facilities and student activities.
                    </div>

                </div>

                <div class="aq-field">

                    <div class="aq-label-row">
                        <label class="aq-label" for="questionBody">
                            Question Details <span class="aq-required">*</span>
                        </label>

                        <span class="aq-counter" id="bodyCounter">
                            <?= $textLength($old['body']) ?>/10,000
                        </span>
                    </div>

                    <textarea
                        id="questionBody"
                        name="body"
                        class="aq-textarea"
                        placeholder="Explain your question clearly. Include the necessary details so other students can understand and answer it."
                        minlength="30"
                        maxlength="10000"
                        required
                    ><?= e($old['body']) ?></textarea>

                    <small class="aq-help">
                        Provide enough information to help other students
                        understand your question. Minimum 30 characters.
                    </small>

                </div>

                <div class="aq-category-note">
                    <strong>AI moderation:</strong>
                    After submission, your question is checked for college
                    relevance, category matching, and appropriate content.
                    Questions that do not pass validation are not saved.
                </div>

                <div class="aq-form-actions">

                    <a
                        href="question-history.php"
                        class="aq-button aq-button-cancel"
                    >
                        Cancel
                    </a>

                    <button
                        type="submit"
                        id="submitQuestionButton"
                        class="aq-button aq-button-submit"
                    >
                        Submit Question
                    </button>

                </div>

            </form>

        </section>

        <aside class="aq-sidebar">

            <section class="ask-question-sidebar-card">

                <h3 class="aq-sidebar-title">
                    How to Ask a Great Question
                </h3>

                <ul class="aq-tips-list">
                    <li>Use a clear and specific title.</li>
                    <li>Select the correct category.</li>
                    <li>Explain your doubt in detail.</li>
                    <li>Include relevant information.</li>
                    <li>Check your question before submitting.</li>
                </ul>

            </section>

            <section class="ask-question-sidebar-card">

                <div class="aq-ai-info">

                    <div class="aq-ai-icon">
                        &#10022;
                    </div>

                    <div>
                        <strong>AI Moderation</strong>

                        <p>
                            Your question is checked by AI to help maintain
                            a relevant, safe, and useful student community.
                        </p>
                    </div>

                </div>

            </section>

            <section class="ask-question-sidebar-card">

                <h3 class="aq-sidebar-title">
                    Need Help?
                </h3>

                <p class="aq-sidebar-card-text">
                    Make sure your question belongs to one of the available
                    categories. Write clearly so other students can
                    understand your doubt and provide useful answers.
                </p>

            </section>

        </aside>

    </div>

</main>

<?php include __DIR__ . '/footer.php'; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const titleInput = document.getElementById('questionTitle');
    const bodyInput = document.getElementById('questionBody');

    const titleCounter = document.getElementById('titleCounter');
    const bodyCounter = document.getElementById('bodyCounter');

    const form = document.getElementById('askQuestionForm');
    const submitButton = document.getElementById('submitQuestionButton');

    function updateCounter(input, counter, maximum) {
        const currentLength = input.value.length;

        counter.textContent =
            currentLength.toLocaleString() +
            '/' +
            maximum.toLocaleString();
    }

    titleInput.addEventListener('input', function () {
        updateCounter(titleInput, titleCounter, 220);
    });

    bodyInput.addEventListener('input', function () {
        updateCounter(bodyInput, bodyCounter, 10000);
    });

    updateCounter(titleInput, titleCounter, 220);
    updateCounter(bodyInput, bodyCounter, 10000);

    form.addEventListener('submit', function () {
        submitButton.disabled = true;
        submitButton.textContent = 'Validating and submitting...';
    });

});
</script>
</body>
</html>