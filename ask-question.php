
<?php
require_once __DIR__ . '/includes/bootstrap.php';

/* =====================================
   ERROR REPORTING
===================================== */

error_reporting(E_ALL);
ini_set('log_errors', '1');

/* =====================================
   LOGIN PROTECTION
===================================== */

$user = require_login();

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

error_log('ASK QUESTION DEBUG: AI helpers loaded');

/* =====================================
   PAGE VARIABLES
===================================== */

$pageTitle = 'Ask a question';

$pageStylesheet = '/AITAMslack/assets/css/ask-question.css';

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

<<<<<<< HEAD

            $moderation = groqRateLimitAllowed($userId, 'question')
                ? moderateQuestion(
                    $old['title'],
                    $old['body']
                )
                : groqModerationFailure('question', 'rate_limited');
=======
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87

            /* COLLEGE CONTENT VALIDATION */

<<<<<<< HEAD
            
            $publicationStatus = moderationPublicationStatus($moderation);
            error_log('========== QUESTION AI DEBUG ==========');
            error_log('AI OK: ' . var_export($moderation['ok'] ?? null, true));
            error_log('API STATUS: ' . ($moderation['api_status'] ?? 'missing'));
            error_log('AI MODEL: ' . ($moderation['model'] ?? 'missing'));
            error_log('AI DECISION: ' . ($moderation['moderation']['decision'] ?? 'missing'));
            error_log('AI REASON: ' . ($moderation['moderation']['reason'] ?? 'missing'));
            error_log('AI CONFIDENCE: ' . var_export($moderation['moderation']['confidence'] ?? null, true));
            error_log('COLLEGE RELATED: ' . var_export($moderation['moderation']['is_college_related'] ?? null, true));
            error_log('MEANINGFUL: ' . var_export($moderation['moderation']['is_meaningful'] ?? null, true));
            error_log('DUPLICATE: ' . var_export($moderation['moderation']['is_duplicate'] ?? null, true));
            error_log('VULGAR: ' . var_export($moderation['moderation']['is_vulgar'] ?? null, true));
            error_log('ABUSIVE: ' . var_export($moderation['moderation']['is_abusive'] ?? null, true));
            error_log('SPAM: ' . var_export($moderation['moderation']['is_spam'] ?? null, true));
            error_log('FINAL PUBLICATION STATUS: ' . $publicationStatus);
            error_log('======================================');

            $insert = $connection->prepare(
                'INSERT INTO questions
                (
                    user_id,
                    question_title,
                    question_description,
                    category,
                    status,
                    created_at
                )
                VALUES (?, ?, ?, ?, ?, NOW())'
            );

            $insert->execute([
                $userId,
                $old['title'],
                $old['body'],
                $selectedCategory,
                'Pending'
            ]);


            $questionId = (int)$connection->lastInsertId();

            if ($insert->rowCount() !== 1 || $questionId <= 0) {
                throw new RuntimeException(
                    'Question insert did not complete.'
                );
            }

=======
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
            $validation = validateCollegeContent(
                $connection,
                $userId,
                'question',
                $selectedCategory,
                $old['body'],
                $old['title']
            );
            
            error_log('========== COLLEGE VALIDATION RESULT ==========');
            error_log('RESULT: ' . ($validation['result'] ?? 'missing'));
            error_log('API STATUS: ' . ($validation['api_status'] ?? 'missing'));
            error_log('MODEL: ' . ($validation['model'] ?? 'missing'));
            error_log('CATEGORY: ' . ($validation['category'] ?? 'missing'));
            error_log('REASON: ' . ($validation['reason'] ?? 'missing'));
            error_log('===============================================');
            /* DETERMINE WHETHER GROQ CHECK IS NEEDED */

            $needsGroqCheck =
                ($validation['result'] ?? '') === 'RELEVANT_AND_SUPPORTED' ||
                (
                    ($validation['result'] ?? '') === 'REVIEW_REQUIRED' &&
                    ($validation['api_status'] ?? 'ok') !== 'ok'
                );

            /* GROQ AI MODERATION */

            if (
                $needsGroqCheck &&
                groqRateLimitAllowed($userId, 'question')
            ) {

                $moderation = moderateQuestion(
                    $old['title'],
                    $old['body'],
                    [],
                    $selectedCategory
                );

            } elseif ($needsGroqCheck) {

                $moderation = groqModerationFailure(
                    'question',
                    'rate_limited'
                );

            } else {

                $moderation = groqModerationFailure(
                    'question',
                    'not_required'
                );
            }

            /* RELEVANCE FALLBACK */

            if (
                collegeQuestionCanUseRelevanceFallback(
                    $validation,
                    $moderation,
                    $selectedCategory
                )
            ) {

                $validation = collegeValidationResult(
                    'question',
                    'RELEVANT_AND_SUPPORTED',
                    $selectedCategory,
                    'groq_relevance_fallback',
                    $moderation['model'] ?? null
<<<<<<< HEAD

=======
>>>>>>> fabe5c5a47e745cc5f60878753cd1cba43d57e87
                );
            }

            /* CATEGORY MATCH CHECK */

            $groqCategoryMismatch =
                !empty($moderation['ok']) &&
                !collegeQuestionModerationMatchesCategory(
                    $moderation,
                    $selectedCategory
                );

            /* DEBUG LOGGING */

            error_log('========== QUESTION AI DEBUG ==========');

            error_log(
                'AI OK: ' .
                var_export($moderation['ok'] ?? false, true)
            );

            error_log(
                'API STATUS: ' .
                ($moderation['api_status'] ?? 'missing')
            );

            error_log(
                'AI MODEL: ' .
                ($moderation['model'] ?? 'missing')
            );

            error_log(
                'AI DECISION: ' .
                ($moderation['moderation']['decision'] ?? 'missing')
            );

            error_log(
                'AI REASON: ' .
                ($moderation['moderation']['reason'] ?? 'missing')
            );

            error_log(
                'VALIDATION RESULT: ' .
                ($validation['result'] ?? 'missing')
            );

            error_log(
                'VALIDATION API STATUS: ' .
                ($validation['api_status'] ?? 'missing')
            );

            error_log('CATEGORY: ' . $selectedCategory);

            error_log(
                'CATEGORY MISMATCH: ' .
                var_export($groqCategoryMismatch, true)
            );

            error_log('======================================');

            /* BLOCK INVALID QUESTIONS */

            if (
                collegeQuestionValidationBlocksSubmission($validation) ||
                $groqCategoryMismatch
            ) {

                if ($groqCategoryMismatch) {

                    $errors[] =
                        'Your question does not match the selected category. Please review your question and category.';

                } else {

                    $validationResult = $validation['result'] ?? '';

                    $errors[] = match ($validationResult) {

                        'IRRELEVANT' =>
                            'Your question is not relevant to the selected category. Please select the correct category.',

                        'NEEDS_CLARIFICATION' =>
                            'Your question needs more clarification. Please provide clear details.',

                        'POTENTIALLY_INCORRECT', 'UNSUPPORTED' =>
                            'Your question could not be validated against the selected category. Please review it and try again.',

                        'REVIEW_REQUIRED' =>
                            'Topic validation could not be completed. Please try again later.',

                        default =>
                            'Your question could not be validated. Please try again.',
                    };
                }

            } else {

                /* PUBLICATION STATUS */

                $publicationStatus = moderationPublicationStatus(
                    $moderation
                );

                error_log(
                    'FINAL PUBLICATION STATUS: ' . $publicationStatus
                );

                /* SAVE QUESTION */

                $connection->beginTransaction();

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

                /* RECORD AI MODERATION EVENT */

                recordModerationEvent(
                    $connection,
                    'question',
                    $questionId,
                    'AI',
                    $publicationStatus,
                    $moderation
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
                        ? 'Your question has been published successfully!'
                        : 'Your question has been submitted and forwarded to the administrator for review.'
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

error_log('ASK QUESTION DEBUG: Before header');

require __DIR__ . '/includes/header.php';

error_log('ASK QUESTION DEBUG: Header loaded');
?>

<main id="ask-question-page" class="ask-question-page">

    <div class="ask-question-heading">
        <h1>Ask a Question</h1>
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
                    relevance, category matching, duplicate content, and
                    inappropriate content. Questions requiring additional
                    review are forwarded to the administrator.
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
        submitButton.textContent = 'Submitting...';
    });

});
</script>

</body>
</html>
