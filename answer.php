<?php

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/ai_helpers.php';
require_once __DIR__ . '/includes/ai_validation.php';
require_once __DIR__ . '/includes/user-points.php';
require_once __DIR__ . '/includes/content_moderation.php';
require_once __DIR__ . '/lesder-db.php';

$databaseError = '';
$answerRepliesAvailable = false;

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
$answerSubmissionDraft = $_SESSION['flash']['answer_submission_draft'] ?? null;
unset($_SESSION['flash']['answer_submission_draft']);
$answerRejectionReason = $_SESSION['flash']['answer_rejection_reason'] ?? null;
unset($_SESSION['flash']['answer_rejection_reason']);
$answerDraftQuestionId = is_array($answerSubmissionDraft)
    ? filter_var(
        $answerSubmissionDraft['question_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    )
    : false;
$answerDraftText = $answerDraftQuestionId === $selectedQuestionId
    && is_string($answerSubmissionDraft['answer_text'] ?? null)
    ? $answerSubmissionDraft['answer_text']
    : '';
$answerRejectionReason = is_string($answerRejectionReason)
    ? substr($answerRejectionReason, 0, 600)
    : '';

$currentUserId = filter_var(
    $_SESSION['user_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

$hasUserSession = $currentUserId !== false && $currentUserId !== null;
$canAnswer = $hasUserSession;
$accountRestricted = false;
$answerRequestExpectsJson = static function (): bool {
    return str_contains(
        strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')),
        'application/json'
    ) || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
};
$respondAnswerJson = static function (
    int $status,
    string $result,
    string $message,
    array $details = [],
    ?int $questionId = null
): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $payload = array_merge([
        'ok' => in_array($result, ['approved', 'review', 'duplicate'], true),
        'result' => $result,
        'message' => $message,
    ], $details);
    if ($questionId !== null && $questionId > 0) {
        $payload['submission_token'] = moderationSubmissionToken(
            'answer',
            $questionId
        );
    }
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES |
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG |
            JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
    exit();
};

if ($canAnswer) {
    $accountStatusStmt = $conn->prepare(
        'SELECT status FROM users WHERE user_id = :user_id LIMIT 1'
    );
    $accountStatusStmt->execute([':user_id' => $currentUserId]);
    $canAnswer = $accountStatusStmt->fetchColumn() === 'active';
    $accountRestricted = !$canAnswer;
}

/* =====================================
   SUBMIT ANSWER
===================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $expectsJson = $answerRequestExpectsJson();
    if ($expectsJson) {
        $submittedToken = $_POST['csrf_token'] ?? null;
        $sessionToken = $_SESSION['csrf_token'] ?? null;
        if (
            !is_string($submittedToken) ||
            !is_string($sessionToken) ||
            $sessionToken === '' ||
            !hash_equals($sessionToken, $submittedToken)
        ) {
            $respondAnswerJson(
                403,
                'error',
                'Your session security check expired. Refresh the page and try again.'
            );
        }
    } else {
        verify_csrf();
    }

    $questionIdInput = $_POST['question_id'] ?? '';
    $questionId = is_string($questionIdInput) || is_int($questionIdInput)
        ? filter_var($questionIdInput, FILTER_VALIDATE_INT)
        : false;

    $answerInput = $_POST['answer_text'] ?? '';
    $answerText = is_string($answerInput) ? trim($answerInput) : '';
    $submissionTokenInput = $_POST['submission_token'] ?? null;
    $submissionToken = is_string($submissionTokenInput)
        && preg_match('/^[a-f0-9]{64}$/i', $submissionTokenInput) === 1
        ? strtolower($submissionTokenInput)
        : null;

    $redirectPageExtra = $pageNumber > 1 ? ['page' => $pageNumber] : [];

    if (!$canAnswer) {
        if ($expectsJson) {
            $respondAnswerJson(401, 'error', 'Please sign in before submitting an answer.');
        }
        if ($accountRestricted) {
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
        }
        header('Location: login.php');
        exit();
    }

    if ($questionId === false || $questionId < 1 || $answerText === '') {
        if ($expectsJson) {
            $respondAnswerJson(
                422,
                'error',
                'Enter a meaningful answer before submitting.',
                [],
                $questionId === false || $questionId < 1 ? null : (int)$questionId
            );
        }
        header('Location: ' . $buildAnswerUrl(
            $questionId === false ? null : (int)$questionId,
            $searchQuery,
            $selectedCategory,
            array_merge($redirectPageExtra, ['error' => 'invalid'])
        ));
        exit();
    }

    $question = [];
    $redirectAfterSuccessfulAnswer = static function (
        string $category,
        string $reason = 'Your answer was saved successfully.',
        string $successStatus = 'approved',
        string $successMessage = ''
    ) use (
        $buildAnswerUrl,
        $expectsJson,
        $respondAnswerJson,
        $questionId,
        $searchQuery,
        $selectedCategory,
        $redirectPageExtra
    ): void {
        if ($expectsJson) {
            $answerStmt = db()->prepare(
                'SELECT a.id, a.question_id, a.user_id, a.answer_text,
                        a.publication_status, a.created_at,
                        u.full_name AS author_name, u.department AS author_department
                 FROM answers a
                 LEFT JOIN users u ON u.user_id = a.user_id
                 WHERE a.submission_token = :submission_token
                 LIMIT 1'
            );
            $answerStmt->execute([
                ':submission_token' => $_POST['submission_token'] ?? '',
            ]);
            $savedAnswer = $answerStmt->fetch(PDO::FETCH_ASSOC);
            $status = $successStatus === 'approved' ? 201 : 202;
            $respondAnswerJson(
                $status,
                $successStatus === 'approved' ? 'approved' : 'review',
                $successMessage !== ''
                    ? $successMessage
                    : ($successStatus === 'approved'
                    ? 'Your answer has been submitted successfully!'
                    : 'Your answer has been submitted for review.'),
                [
                    'category' => $category,
                    'answer' => is_array($savedAnswer) ? [
                        'id' => (int)$savedAnswer['id'],
                        'question_id' => (int)$savedAnswer['question_id'],
                        'user_id' => (int)$savedAnswer['user_id'],
                        'text' => (string)$savedAnswer['answer_text'],
                        'author_name' => (string)($savedAnswer['author_name'] ?? ''),
                        'author_department' => (string)($savedAnswer['author_department'] ?? ''),
                        'created_at' => (string)$savedAnswer['created_at'],
                        'publication_status' => (string)$savedAnswer['publication_status'],
                    ] : null,
                    'question_status' => $successStatus === 'approved'
                        ? 'Answered'
                        : 'Pending',
                ],
                (int)$questionId
            );
        }
        $_SESSION['flash']['answer_validation'] = [
            'result' => $successStatus === 'approved'
                ? 'ACCEPT'
                : 'REVIEW_REQUIRED',
            'reason' => $reason,
            'message' => $successMessage !== ''
                ? $successMessage
                : ($successStatus === 'approved'
                    ? 'Your answer has been submitted successfully!'
                    : 'Your answer has been submitted for review.'),
            'category' => $category,
        ];
        header('Location: ' . $buildAnswerUrl(
            (int)$questionId,
            $searchQuery,
            $selectedCategory,
            array_merge($redirectPageExtra, ['success' => $successStatus])
        ));
        exit();
    };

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
            if ($expectsJson) {
                $respondAnswerJson(
                    404,
                    'error',
                    'The selected question is no longer available.',
                    [],
                    (int)$questionId
                );
            }
            header('Location: ' . $buildAnswerUrl(
                (int)$questionId,
                $searchQuery,
                $selectedCategory,
                array_merge($redirectPageExtra, ['error' => 'notfound'])
            ));
            exit();
        }

        if ($submissionToken === null) {
            if ($expectsJson) {
                $respondAnswerJson(
                    422,
                    'error',
                    'Refresh the page before submitting this answer.',
                    [],
                    (int)$questionId
                );
            }
            header('Location: ' . $buildAnswerUrl(
                (int)$questionId,
                $searchQuery,
                $selectedCategory,
                array_merge($redirectPageExtra, ['error' => 'invalid'])
            ));
            exit();
        }

        $existingSubmissionStmt = $conn->prepare(
            'SELECT id, question_id, user_id, answer_text, publication_status
             FROM answers
             WHERE submission_token = :submission_token
             LIMIT 1'
        );
        $existingSubmissionStmt->execute([
            ':submission_token' => $submissionToken,
        ]);
        $existingSubmission = $existingSubmissionStmt->fetch(PDO::FETCH_ASSOC);
        if ($existingSubmission) {
            if (
                (int)$existingSubmission['question_id'] === (int)$questionId &&
                (int)$existingSubmission['user_id'] === (int)$currentUserId &&
                (string)$existingSubmission['answer_text'] === $answerText &&
                in_array(
                    $existingSubmission['publication_status'],
                    ['APPROVED', 'PENDING'],
                    true
                )
            ) {
                $redirectAfterSuccessfulAnswer(
                    (string)($question['category'] ?? 'Unknown'),
                    'Your answer was already saved.',
                    $existingSubmission['publication_status'] === 'APPROVED'
                        ? 'approved'
                        : 'review'
                );
            }

            if ($expectsJson) {
                $respondAnswerJson(
                    409,
                    'error',
                    'This submission token was already used. Refresh before trying again.',
                    [],
                    (int)$questionId
                );
            }
            header('Location: ' . $buildAnswerUrl(
                (int)$questionId,
                $searchQuery,
                $selectedCategory,
                array_merge($redirectPageExtra, ['error' => 'invalid'])
            ));
            exit();
        }

        /*
         * Validate submission token.
         */

        if (!consumeModerationSubmissionToken(
            'answer',
            $questionId,
            $submissionToken
        )) {
            if ($expectsJson) {
                $respondAnswerJson(
                    409,
                    'error',
                    'This answer is already being processed. Please refresh before trying again.',
                    [],
                    (int)$questionId
                );
            }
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
            if ($expectsJson) {
                $respondAnswerJson(
                    422,
                    'error',
                    'Your answer must not exceed 10,000 characters.',
                    [],
                    (int)$questionId
                );
            }
            header('Location: ' . $buildAnswerUrl(
                (int)$questionId,
                $searchQuery,
                $selectedCategory,
                array_merge($redirectPageExtra, ['error' => 'invalid'])
            ));
            exit();
        }

        $basicQuality = moderationBasicQualityCheck('answer', $answerText);
        if (!$basicQuality['ok']) {
            if ($expectsJson) {
                $respondAnswerJson(
                    422,
                    'rejected',
                    'Your answer was rejected because it violates community guidelines.',
                    [],
                    (int)$questionId
                );
            }
            $_SESSION['flash']['answer_submission_draft'] = [
                'question_id' => (int)$questionId,
                'answer_text' => $answerText,
            ];
            $_SESSION['flash']['answer_rejection_reason'] =
                (string)$basicQuality['reason'];
            header('Location: ' . $buildAnswerUrl(
                (int)$questionId,
                $searchQuery,
                $selectedCategory,
                array_merge($redirectPageExtra, ['error' => 'rejected'])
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


        /* AI validates the answer against the question and its category knowledge. */
        try {
            $moderation = groqRateLimitAllowed((int)$currentUserId, 'answer')
                ? moderateAnswer(
                    (string)$question['question_title'],
                    (string)$question['question_description'],
                    $answerText,
                    $possibleDuplicates,
                    (string)($question['category'] ?? '')
                )
                : groqModerationFailure('answer', 'rate_limited');
        } catch (Throwable $moderationError) {
            error_log(
                'Answer AI validation exception: ' .
                get_class($moderationError) . ' (' .
                $moderationError->getCode() . ')'
            );
            $moderation = groqModerationFailure('answer', 'validation_exception');
        }

        $answerDecision = collegeAnswerKnowledgeBaseDecision(
            $moderation,
            (string)($question['category'] ?? '')
        );
        if (!in_array(
            $answerDecision['result'] ?? null,
            ['ACCEPT', 'REJECT', 'REVIEW_REQUIRED', 'API_ERROR'],
            true
        )) {
            $answerDecision = [
                'result' => 'REVIEW_REQUIRED',
                'api_status' => 'invalid_model_response',
                'explanation' => 'The answer needs moderator review.',
            ];
        }

        if (($answerDecision['result'] ?? '') === 'API_ERROR') {
            $validationStatus = (string)($answerDecision['api_status'] ??
                $moderation['api_status'] ?? 'request_failed');
            try {
                $conn->beginTransaction();
                $insert = $conn->prepare(
                    "INSERT INTO answers
                     (question_id, user_id, answer_text, submission_token, publication_status, created_at)
                     VALUES (:question_id, :user_id, :answer_text, :submission_token, 'PENDING', NOW())"
                );
                $insert->execute([
                    ':question_id' => $questionId,
                    ':user_id' => $currentUserId,
                    ':answer_text' => $answerText,
                    ':submission_token' => $submissionToken,
                ]);
                $answerId = (int)$conn->lastInsertId();
                moderationStoreReportedAnswer(
                    $conn,
                    $answerId,
                    (int)$currentUserId,
                    'AI moderation was temporarily unavailable. Administrator verification is required.',
                    groqModerationFailure('answer', 'FAILED')
                );
                recordModerationEvent(
                    $conn,
                    'answer',
                    $answerId,
                    'AI',
                    'PENDING',
                    groqModerationFailure('answer', 'FAILED'),
                    null,
                    null,
                    ['detected_language' => moderationDetectedLanguage($answerText)]
                );
                $conn->commit();
            } catch (Throwable $storageError) {
                if ($conn->inTransaction()) $conn->rollBack();
                error_log('Answer manual-review storage failed: ' . get_class($storageError));
            }
            error_log(
                'Answer validation unavailable: ' .
                $validationStatus
            );
            $message = 'Your submission has been received and is awaiting administrator verification. It is not publicly visible yet.';
            if ($expectsJson) {
                $respondAnswerJson(
                    503,
                    'validation_unavailable',
                    $message,
                    [],
                    (int)$questionId
                );
            }
            header('Location: ' . $buildAnswerUrl(
                (int)$questionId,
                $searchQuery,
                $selectedCategory,
                array_merge($redirectPageExtra, [
                    'error' => 'validation',
                    'validation_status' => $validationStatus,
                ])
            ));
            exit();
        }

        if (($answerDecision['result'] ?? '') === 'REJECT') {
            $isModerationViolation = !empty($moderation['ok']) && (
                ($moderation['moderation']['is_spam'] ?? false) === true ||
                ($moderation['moderation']['is_abusive'] ?? false) === true ||
                ($moderation['moderation']['is_hateful'] ?? false) === true ||
                ($moderation['moderation']['is_harmful'] ?? false) === true ||
                ($moderation['moderation']['is_threatening'] ?? false) === true
            );
            try {
                $conn->beginTransaction();
                $insert = $conn->prepare(
                    "INSERT INTO answers
                     (question_id, user_id, answer_text, submission_token, publication_status, created_at)
                     VALUES (:question_id, :user_id, :answer_text, :submission_token, 'REJECTED', NOW())"
                );
                $insert->execute([
                    ':question_id' => $questionId,
                    ':user_id' => $currentUserId,
                    ':answer_text' => $answerText,
                    ':submission_token' => $submissionToken,
                ]);
                $answerId = (int)$conn->lastInsertId();
                moderationStoreReportedAnswer(
                    $conn,
                    $answerId,
                    (int)$currentUserId,
                    (string)($answerDecision['explanation'] ?? 'The answer was rejected by AI moderation.'),
                    $moderation
                );
                recordModerationEvent(
                    $conn,
                    'answer',
                    $answerId,
                    'AI',
                    'REJECTED',
                    $moderation,
                    null,
                    null,
                    ['detected_language' => moderationDetectedLanguage($answerText)]
                );
                $conn->commit();
            } catch (Throwable $storageError) {
                if ($conn->inTransaction()) $conn->rollBack();
                error_log('AI-rejected answer storage failed: ' . get_class($storageError));
            }
            $clearMessage = moderationClearRejectionMessage(
                $moderation,
                [
                    'content_type' => 'answer',
                    'incorrect_answer' => (
                        ($moderation['moderation']['is_correct'] ?? null) === false
                    ),
                ]
            );
            if ($expectsJson) {
                $respondAnswerJson(
                    422,
                    'rejected',
                    $clearMessage,
                    [],
                    (int)$questionId
                );
            }
            $_SESSION['flash']['answer_submission_draft'] = [
                'question_id' => (int)$questionId,
                'answer_text' => $answerText,
            ];
            $_SESSION['flash']['answer_rejection_reason'] =
                $clearMessage;
            header('Location: ' . $buildAnswerUrl(
                (int)$questionId,
                $searchQuery,
                $selectedCategory,
                array_merge($redirectPageExtra, ['error' => 'rejected'])
            ));
            exit();
        }

        $publicationStatus = ($answerDecision['result'] ?? '') === 'ACCEPT'
            ? 'APPROVED'
            : 'PENDING';
        $validation = collegeValidationResult(
            'answer',
            $publicationStatus === 'APPROVED' ? 'RELEVANT' : 'REVIEW_REQUIRED',
            (string)($question['category'] ?? 'Unknown'),
            (string)($moderation['api_status'] ?? 'groq_knowledge_base'),
            $moderation['model'] ?? null
        );

        /*
         * INSERT ANSWER
         */

        $conn->beginTransaction();
        $accountStatusStmt = $conn->prepare(
            'SELECT status FROM users WHERE user_id = :user_id FOR UPDATE'
        );
        $accountStatusStmt->execute([':user_id' => $currentUserId]);

        if ($accountStatusStmt->fetchColumn() !== 'active') {
            $conn->rollBack();
            if ($expectsJson) {
                $respondAnswerJson(
                    401,
                    'error',
                    'Your account cannot submit answers. Please sign in again.'
                );
            }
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
            header('Location: login.php');
            exit();
        }

        $duplicateAnswerStmt = $conn->prepare(
            'SELECT id
             FROM answers
             WHERE question_id = :question_id
               AND user_id = :user_id
               AND publication_status IN (\'APPROVED\', \'PENDING\')
               AND answer_text = :answer_text
             LIMIT 1
             FOR UPDATE'
        );
        $duplicateAnswerStmt->execute([
            'question_id' => $questionId,
            'user_id' => $currentUserId,
            'answer_text' => $answerText,
        ]);

        if ($duplicateAnswerStmt->fetchColumn() !== false) {
            $conn->rollBack();
            if ($expectsJson) {
                $respondAnswerJson(
                    409,
                    'duplicate',
                    'You have already submitted this answer for the selected question.',
                    [],
                    (int)$questionId
                );
            }
            header('Location: ' . $buildAnswerUrl(
                (int)$questionId,
                $searchQuery,
                $selectedCategory,
                array_merge($redirectPageExtra, ['error' => 'duplicate'])
            ));
            exit();
        }

        $sql = "INSERT INTO answers
                (
                    question_id,
                    user_id,
                    answer_text,
                    submission_token,
                    publication_status,
                    created_at
                )
                VALUES
                (
                    :question_id,
                    :user_id,
                    :answer_text,
                    :submission_token,
                    :publication_status,
                    NOW()
                )";

        $stmt = $conn->prepare($sql);

        $stmt->execute([
            'question_id' => $questionId,
            'user_id' => $currentUserId,
            'answer_text' => $answerText,
            'submission_token' => $submissionToken,
            'publication_status' => $publicationStatus,
        ]);

        $answerId = (int)$conn->lastInsertId();

        if ($answerId < 1) {
            throw new RuntimeException('Answer insert did not complete.');
        }
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Answer insert did not affect exactly one row.');
        }

        if ($publicationStatus === 'PENDING') {
            moderationStoreReportedAnswer(
                $conn,
                $answerId,
                (int)$currentUserId,
                (string)($answerDecision['explanation'] ?? 'The answer requires administrator verification.'),
                $moderation
            );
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
            $moderation,
            null,
            null,
            ['detected_language' => moderationDetectedLanguage($answerText)]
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

        synchronizeUserPoints($conn, (int)$currentUserId);

        $conn->commit();
        $submissionMessage = $publicationStatus === 'PENDING' &&
                empty($moderation['ok'])
            ? 'Your submission has been received and is awaiting administrator verification. It is not publicly visible yet.'
            : ($publicationStatus === 'APPROVED'
                ? 'Your answer has been submitted successfully!'
                : 'Your answer has been received and is awaiting administrator verification. It is not publicly visible yet.');
        $redirectAfterSuccessfulAnswer(
            (string)$validation['category'],
            $publicationStatus === 'APPROVED'
                ? (string)$answerDecision['explanation']
                : 'Your answer was submitted for moderator review.',
            $publicationStatus === 'APPROVED' ? 'approved' : 'review',
            $submissionMessage
        );

    } catch (Throwable $ex) {

        if ($conn->inTransaction()) {
            $conn->rollBack();
        }

        if ($submissionToken !== null) {
            try {
                $savedSubmissionStmt = $conn->prepare(
                    'SELECT question_id, user_id, answer_text, publication_status
                     FROM answers
                     WHERE submission_token = :submission_token
                     LIMIT 1'
                );
                $savedSubmissionStmt->execute([
                    ':submission_token' => $submissionToken,
                ]);
                $savedSubmission = $savedSubmissionStmt->fetch(PDO::FETCH_ASSOC);
                if (
                    $savedSubmission &&
                    (int)$savedSubmission['question_id'] === (int)$questionId &&
                    (int)$savedSubmission['user_id'] === (int)$currentUserId &&
                    (string)$savedSubmission['answer_text'] === $answerText &&
                    in_array(
                        $savedSubmission['publication_status'],
                        ['APPROVED', 'PENDING'],
                        true
                    )
                ) {
                    $redirectAfterSuccessfulAnswer(
                        (string)($question['category'] ?? 'Unknown'),
                        'Your answer was already saved.',
                        $savedSubmission['publication_status'] === 'APPROVED'
                            ? 'approved'
                            : 'review'
                    );
                }
            } catch (PDOException $lookupException) {
                error_log(
                    'Answer retry lookup failed: ' .
                    get_class($lookupException) . ' (' .
                    $lookupException->getCode() . ')'
                );
            }
        }

        $technicalMessage = $ex->getMessage();
        if ($answerText !== '') {
            $technicalMessage = str_replace(
                $answerText,
                '[answer redacted]',
                $technicalMessage
            );
        }
        $technicalMessage = preg_replace(
            '/[\r\n\t]+/',
            ' ',
            $technicalMessage
        ) ?? '';
        error_log(
            'Answer submission failed: ' .
            get_class($ex) . ' (' . $ex->getCode() . '): ' .
            substr($technicalMessage, 0, 1000)
        );

        if ($expectsJson) {
            $respondAnswerJson(
                500,
                'database_error',
                'Unable to save your answer due to a database error. Please try again.',
                [],
                $questionId !== false && $questionId > 0
                    ? (int)$questionId
                    : null
            );
        }
        $_SESSION['flash']['answer_submission_draft'] = [
            'question_id' => (int)$questionId,
            'answer_text' => $answerText,
        ];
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
$answerRepliesAvailable = false;

try {
    $whereClauses = ["q.publication_status = 'APPROVED'"];
    $questionParams = [];

    if ($selectedQuestionId !== null) {
        $whereClauses[] = 'q.id = :question_id';
        $questionParams['question_id'] = $selectedQuestionId;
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
                q.status,
                (
                    SELECT COUNT(*)
                    FROM answers answer_count
                    WHERE answer_count.question_id = q.id
                      AND answer_count.publication_status = 'APPROVED'
                ) AS answer_count,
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

    try {
        $replyTableCheckSql = $conn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :table_name"
            : 'SELECT COUNT(*)
               FROM information_schema.tables
               WHERE table_schema = DATABASE()
                 AND table_name = :table_name';
        $replyTableCheck = $conn->prepare($replyTableCheckSql);
        $replyTableCheck->execute(['table_name' => 'answer_replies']);
        $answerRepliesAvailable = (int)$replyTableCheck->fetchColumn() > 0;
    } catch (PDOException $replyTableError) {
        error_log('Answer reply table check failed: ' . $replyTableError->getMessage());
    }
    $replyCountSelect = $answerRepliesAvailable
        ? "(
                SELECT COUNT(*)
                FROM answer_replies ar
                WHERE ar.answer_id = a.id
                  AND ar.publication_status = 'APPROVED'
                  AND ar.deleted_at IS NULL
            ) AS reply_count,"
        : '0 AS reply_count,';

    /* Fetch approved answers only. */

    $answerQuery = $conn->prepare(
        "SELECT
            a.id,
            a.user_id,
            a.answer_text,
            a.created_at,
            a.publication_status,
            {$replyCountSelect}
            u.full_name AS author_name,
            u.department AS author_department
         FROM answers a
         LEFT JOIN users u ON u.user_id = a.user_id
         WHERE a.question_id = :question_id
           AND a.publication_status = 'APPROVED'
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
    <link rel="stylesheet" href="./assets/css/answer-replies.css">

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

.question-summary-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 9px;
}

.question-answer-status {
    color: var(--answer-muted);
    font-size: 13px;
    font-weight: 700;
}

.content-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 14px;
}

.report-content-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    min-height: 34px;
    padding: 7px 10px;
    border: 1px solid var(--answer-border);
    border-radius: 8px;
    background: var(--answer-card);
    color: var(--answer-muted);
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
}

.report-content-btn:hover {
    color: #1C4D8D;
    border-color: #4988C4;
    background: var(--answer-soft);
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

.answer-form button:disabled {
    opacity: 0.65;
    cursor: wait;
    transform: none;
}

.answer-submit-feedback {
    margin: 14px 0 0;
}

.answer-submit-feedback[hidden] {
    display: none;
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
    <?php if (isset($_GET['success']) && !is_array($answerValidationNotice)): ?>

        <div class="message <?= $_GET['success'] === 'approved' ? 'success' : 'review' ?>" role="status">
            <?php if ($_GET['success'] === 'approved'): ?>
                Your answer has been submitted successfully!
            <?php elseif ($_GET['success'] === 'irrelevant'): ?>
                Your answer does not address this question and was not submitted.
            <?php else: ?>
                Your answer has been received and is awaiting administrator verification. It is not publicly visible yet.
            <?php endif; ?>
        </div>

    <?php endif; ?>

    <?php if (is_array($answerValidationNotice)): ?>
        <?php
        $validationNoticeResult = (string)($answerValidationNotice['result'] ?? 'REVIEW_REQUIRED');
        $validationNoticeClass = in_array(
            $validationNoticeResult,
            ['ACCEPT', 'RELEVANT'],
            true
        )
            ? 'success'
            : ($validationNoticeResult === 'REJECT' ? 'error' : 'review');
        ?>
        <div class="message <?= e($validationNoticeClass) ?>" role="status">
            <?= e((string)($answerValidationNotice['message'] ??
                ($validationNoticeResult === 'REVIEW_REQUIRED'
                    ? 'Your answer has been received and is awaiting administrator verification. It is not publicly visible yet.'
                    : ($answerValidationNotice['reason'] ?? 'Your answer has been submitted successfully.')))) ?>
        </div>
    <?php endif; ?>


    <!-- ERROR MESSAGE -->
    <?php if (isset($_GET['error'])): ?>

        <div class="message error" role="alert">

            <?php

            if ($_GET['error'] === 'database') {

                echo 'Unable to save your answer due to a database error. Please try again.';

            } elseif ($_GET['error'] === 'validation') {

                $validationStatus = (string)($_GET['validation_status'] ?? 'request_failed');
                echo e(collegeValidationUnavailableMessage($validationStatus)) .
                    ' Your answer was not submitted.';

            } elseif ($_GET['error'] === 'rejected') {

                echo 'Your answer was not saved. ' .
                    e($answerRejectionReason !== ''
                        ? $answerRejectionReason
                        : 'Please revise it to be relevant and factually supported.');

            } elseif ($_GET['error'] === 'duplicate') {

                echo 'You have already submitted this answer for the selected question.';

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

                <div class="question-summary-meta">
                    <span class="category">
                        <?= e((string)$question['category']) ?>
                    </span>
                    <span
                        class="question-answer-status"
                        data-question-status
                    ><?= strcasecmp((string)$question['status'], 'Answered') === 0
                        ? 'Answered'
                        : 'Unanswered' ?></span>
                </div>

                <div class="content-actions">
                    <button
                        type="button"
                        class="report-content-btn"
                        data-report-content="question"
                        data-report-id="<?= e((string)$question['id']) ?>"
                    >
                        <i class="bi bi-flag" aria-hidden="true"></i>
                        Report Question
                    </button>
                </div>


                <!-- ANSWERS SECTION -->
                <div class="answers-section">

                    <h4>
                        Answers
                        (<span data-answer-count><?= e((string)$question['answer_count']) ?></span>)
                    </h4>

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

                            foreach ($answers as &$answerRow) {
                                $answerRow['reply_count'] = 0;
                            }
                            unset($answerRow);

                            if ($answers !== []) {
                                $answerIds = array_map(
                                    static function (array $answerRow): int {
                                        return (int)$answerRow['id'];
                                    },
                                    $answers
                                );
                                $placeholders = implode(
                                    ',',
                                    array_fill(0, count($answerIds), '?')
                                );

                                try {
                                    $replyCountQuery = $conn->prepare(
                                        "SELECT answer_id, COUNT(*) AS reply_count
                                         FROM answer_replies
                                         WHERE answer_id IN ({$placeholders})
                                           AND publication_status = 'APPROVED'
                                           AND deleted_at IS NULL
                                         GROUP BY answer_id"
                                    );
                                    $replyCountQuery->execute($answerIds);
                                    $replyCounts = $replyCountQuery->fetchAll(
                                        PDO::FETCH_KEY_PAIR
                                    );

                                    foreach ($answers as &$answerRow) {
                                        $answerRow['reply_count'] = (int)(
                                            $replyCounts[$answerRow['id']] ?? 0
                                        );
                                    }
                                    unset($answerRow);
                                } catch (PDOException $replyCountError) {
                                    error_log(
                                        'Answer reply count lookup failed: ' .
                                        $replyCountError->getMessage()
                                    );
                                }
                            }
                        } catch (PDOException $e) {
                            error_log(
                                'Answer Fetch Error (' . $e->getCode() . '): ' .
                                $e->getMessage()
                            );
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

                            <div
                                class="answer-item"
                                data-answer-id="<?= e($answer['id']) ?>"
                            >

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

                                <div class="content-actions answer-content-actions">
                                    <button
                                        type="button"
                                        class="report-content-btn"
                                        data-report-content="answer"
                                        data-report-id="<?= e((string)$answer['id']) ?>"
                                    >
                                        <i class="bi bi-flag" aria-hidden="true"></i>
                                        Report Answer
                                    </button>
                                </div>

                                <?php if ($answerRepliesAvailable): ?>
                                    <div class="answer-actions">
                                        <button
                                            type="button"
                                            class="reply-toggle"
                                            data-action="toggle-replies"
                                            aria-expanded="false"
                                            aria-label="Show replies"
                                            aria-controls="reply-thread-<?= e($answer['id']) ?>"
                                        >
                                            Reply
                                            <span
                                                class="reply-count"
                                            >
                                                <span data-reply-count><?= e($answer['reply_count']) ?></span>
                                                Replies
                                            </span>
                                            <span class="reply-toggle-arrow" aria-hidden="true"></span>
                                        </button>
                                    </div>

                                    <div
                                        id="reply-thread-<?= e($answer['id']) ?>"
                                        class="reply-thread"
                                        data-reply-thread
                                        hidden
                                    >
                                    <div
                                        class="reply-loading"
                                        data-reply-loading
                                        hidden
                                    >
                                        Loading replies...
                                        </div>

                                    <div
                                        class="reply-list"
                                        data-reply-list
                                    ></div>

                                    <div
                                        class="reply-feedback"
                                        data-reply-feedback
                                        role="status"
                                        aria-live="polite"
                                    ></div>

                                    <?php if ($canAnswer): ?>
                                        <form
                                            method="POST"
                                            action="answer-replies.php"
                                            class="reply-form"
                                            data-reply-form
                                        >
                                            <?= csrf_field() ?>
                                            <input
                                                type="hidden"
                                                name="action"
                                                value="create"
                                            >
                                            <input
                                                type="hidden"
                                                name="answer_id"
                                                value="<?= e($answer['id']) ?>"
                                            >
                                            <input
                                                type="hidden"
                                                name="submission_token"
                                                value="<?= e(bin2hex(random_bytes(32))) ?>"
                                            >
                                            <label for="reply-content-<?= e($answer['id']) ?>">
                                                Add a reply
                                            </label>
                                            <textarea
                                                id="reply-content-<?= e($answer['id']) ?>"
                                                name="content"
                                                maxlength="2000"
                                                rows="3"
                                                placeholder="Write a helpful reply..."
                                                required
                                            ></textarea>
                                            <button type="submit">
                                                Submit Reply
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <p class="reply-sign-in">
                                            <a href="login.php">Sign in</a> to reply.
                                        </p>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>

                            </div>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <p class="answer-meta" data-empty-answers>
                            No answers yet. Be the first to answer!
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
                        ><?= e($answerDraftText) ?></textarea>

                        <button type="submit" data-answer-submit>
                            Submit Answer
                        </button>
                        <p
                            class="message answer-submit-feedback"
                            data-answer-validation-status
                            role="status"
                            aria-live="polite"
                            hidden
                        >Validating your answer...</p>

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

<div
    class="report-modal"
    id="contentReportModal"
    role="dialog"
    aria-modal="true"
    aria-labelledby="contentReportTitle"
>
    <div class="report-dialog">
        <div class="report-dialog-header">
            <h2 id="contentReportTitle">Report content</h2>
            <button type="button" class="report-cancel-btn" data-report-close aria-label="Close report dialog">
                <span aria-hidden="true">&times;</span>
            </button>
        </div>
        <form id="contentReportForm">
            <div class="report-dialog-body">
                <?= csrf_field() ?>
                <input type="hidden" name="content_type" id="reportContentType">
                <input type="hidden" name="content_id" id="reportContentId">
                <label for="reportReason">Reason</label>
                <select name="reason" id="reportReason" required>
                    <option value="">Select a reason</option>
                    <option value="Spam or misleading content">Spam or misleading content</option>
                    <option value="Harassment or bullying">Harassment or bullying</option>
                    <option value="Inappropriate or vulgar content">Inappropriate or vulgar content</option>
                    <option value="Incorrect information">Incorrect information</option>
                    <option value="Irrelevant content">Irrelevant content</option>
                    <option value="Other">Other</option>
                </select>
                <label for="reportDescription">Additional description (optional)</label>
                <textarea
                    name="description"
                    id="reportDescription"
                    maxlength="2000"
                    placeholder="Explain why this content should be reviewed..."
                ></textarea>
                <div class="message error" id="reportFeedback" role="alert" hidden></div>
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

<?php include __DIR__ . '/footer.php'; ?>

<script>
    const answerRepliesAvailable = <?= $answerRepliesAvailable ? 'true' : 'false' ?>;
    const answerReplyFormAvailable = <?= $canAnswer ? 'true' : 'false' ?>;

    function createReplySubmissionToken() {
        if (
            !window.crypto
            || typeof window.crypto.getRandomValues !== 'function'
        ) {
            return null;
        }

        const bytes = new Uint8Array(32);
        window.crypto.getRandomValues(bytes);
        return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    }

    function appendReplyControls(answerItem, answerData, answerForm) {
        if (!answerRepliesAvailable) {
            return;
        }

        const answerId = String(answerData.id);
        const threadId = 'reply-thread-' + answerId;
        const actions = document.createElement('div');
        actions.className = 'answer-actions';

        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'reply-toggle';
        toggle.dataset.action = 'toggle-replies';
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('aria-label', 'Show replies');
        toggle.setAttribute('aria-controls', threadId);
        toggle.append(document.createTextNode('Reply '));

        const count = document.createElement('span');
        count.className = 'reply-count';
        const countValue = document.createElement('span');
        countValue.dataset.replyCount = '';
        countValue.textContent = '0';
        count.append(countValue, document.createTextNode(' Replies'));

        const arrow = document.createElement('span');
        arrow.className = 'reply-toggle-arrow';
        arrow.setAttribute('aria-hidden', 'true');
        toggle.append(count, arrow);
        actions.appendChild(toggle);
        answerItem.appendChild(actions);

        const thread = document.createElement('div');
        thread.id = threadId;
        thread.className = 'reply-thread';
        thread.dataset.replyThread = '';
        thread.hidden = true;

        const loading = document.createElement('div');
        loading.className = 'reply-loading';
        loading.dataset.replyLoading = '';
        loading.hidden = true;
        loading.textContent = 'Loading replies...';

        const list = document.createElement('div');
        list.className = 'reply-list';
        list.dataset.replyList = '';

        const feedback = document.createElement('div');
        feedback.className = 'reply-feedback';
        feedback.dataset.replyFeedback = '';
        feedback.setAttribute('role', 'status');
        feedback.setAttribute('aria-live', 'polite');
        thread.append(loading, list, feedback);

        if (answerReplyFormAvailable && answerForm) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'answer-replies.php';
            form.className = 'reply-form';
            form.dataset.replyForm = '';

            const csrf = answerForm.querySelector('input[name="csrf_token"]');
            const submissionToken = createReplySubmissionToken();
            if (csrf && submissionToken) {
                [
                    ['csrf_token', csrf.value],
                    ['action', 'create'],
                    ['answer_id', answerId],
                    ['submission_token', submissionToken],
                ].forEach(([name, value]) => {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = name;
                    input.value = value;
                    form.appendChild(input);
                });

                const label = document.createElement('label');
                label.htmlFor = 'reply-content-' + answerId;
                label.textContent = 'Add a reply';

                const textarea = document.createElement('textarea');
                textarea.id = label.htmlFor;
                textarea.name = 'content';
                textarea.maxLength = 2000;
                textarea.rows = 3;
                textarea.placeholder = 'Write a helpful reply...';
                textarea.required = true;

                const submit = document.createElement('button');
                submit.type = 'submit';
                submit.textContent = 'Submit Reply';
                form.append(label, textarea, submit);
                thread.appendChild(form);
            } else {
                feedback.textContent =
                    'Secure reply submission is unavailable in this browser.';
                feedback.classList.add('is-error');
            }
        } else {
            const signIn = document.createElement('p');
            signIn.className = 'reply-sign-in';
            const link = document.createElement('a');
            link.href = 'login.php';
            link.textContent = 'Sign in';
            signIn.append(link, document.createTextNode(' to reply.'));
            thread.appendChild(signIn);
        }

        answerItem.appendChild(thread);
    }

    document.querySelectorAll('form.answer-form').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (form.dataset.submitting === 'true') {
                return;
            }

            form.dataset.submitting = 'true';
            const submitButton = form.querySelector('[data-answer-submit]');
            const validationStatus = form.querySelector(
                '[data-answer-validation-status]'
            );
            const answerField = form.querySelector('[name="answer_text"]');
            const tokenField = form.querySelector('[name="submission_token"]');
            const originalButtonText = submitButton.textContent;
            submitButton.disabled = true;
            submitButton.textContent = 'Validating and submitting...';
            validationStatus.hidden = false;
            validationStatus.className = 'message answer-submit-feedback review';
            validationStatus.textContent = 'Validating your answer...';

            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    body: new FormData(form),
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                });
                const payload = await response.json();
                if (typeof payload.submission_token === 'string') {
                    tokenField.value = payload.submission_token;
                }
                validationStatus.hidden = false;
                validationStatus.textContent = payload.message
                    || 'Unable to submit your answer. Please try again.';
                validationStatus.className = 'message answer-submit-feedback ' +
                    (payload.result === 'approved' || payload.result === 'review'
                        ? (payload.result === 'approved' ? 'success' : 'review')
                        : 'error');

                if (payload.ok && payload.result === 'approved' && payload.answer) {
                    const answerSection = form.closest('.question-card')
                        .querySelector('.answers-section');
                    const answerData = payload.answer;
                    const existingAnswer = answerSection.querySelector(
                        '[data-answer-id="' + String(answerData.id) + '"]'
                    );
                    if (!existingAnswer) {
                        const emptyMessage = answerSection.querySelector(
                            '[data-empty-answers]'
                        );
                        if (emptyMessage) {
                            emptyMessage.remove();
                        }

                        const answerItem = document.createElement('div');
                        answerItem.className = 'answer-item';
                        answerItem.dataset.answerId = String(answerData.id);
                        const answerText = document.createElement('p');
                        answerText.className = 'answer-search-text';
                        answerText.textContent = answerData.text;
                        answerText.style.whiteSpace = 'pre-line';
                        const answerMeta = document.createElement('div');
                        answerMeta.className = 'answer-meta';
                        const author = answerData.author_name || 'Student #' + answerData.user_id;
                        const department = answerData.author_department
                            ? ' · ' + answerData.author_department
                            : '';
                        const date = new Date(
                            String(answerData.created_at).replace(' ', 'T') + 'Z'
                        );
                        const displayDate = Number.isNaN(date.getTime())
                            ? 'Just now'
                            : date.toLocaleString();
                        answerMeta.textContent = author + department + ' | ' + displayDate;
                        answerItem.append(answerText, answerMeta);
                        appendReplyControls(answerItem, answerData, form);
                        const answerForm = answerSection.querySelector('form.answer-form');
                        answerSection.insertBefore(answerItem, answerForm);

                        const countElement = answerSection.querySelector('[data-answer-count]');
                        if (countElement) {
                            countElement.textContent = String(
                                Number.parseInt(countElement.textContent || '0', 10) + 1
                            );
                        }
                    }

                    const statusElement = form.closest('.question-card')
                        .querySelector('[data-question-status]');
                    if (statusElement) {
                        statusElement.textContent = 'Answered';
                    }
                }

                if (payload.ok) {
                    answerField.value = '';
                } else if (response.status >= 500) {
                    validationStatus.textContent =
                        'Unable to save your answer due to a database error. Please try again.';
                }
            } catch (error) {
                validationStatus.hidden = false;
                validationStatus.className = 'message answer-submit-feedback error';
                validationStatus.textContent =
                    'Unable to submit your answer right now. Your text is preserved; please try again.';
                console.error('Answer submission request failed.', error);
            } finally {
                form.dataset.submitting = 'false';
                submitButton.disabled = false;
                submitButton.textContent = originalButtonText;
            }
        });
    });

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
        reportTitle.textContent = 'Report content';
        reportFeedback.hidden = true;
        reportFeedback.textContent = '';
    }

    const reportTitles = {
        question: 'Report Question',
        answer: 'Report Answer',
        reply: 'Report Reply'
    };

    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-report-content]');
        if (!button) return;

        const contentType = button.dataset.reportContent;
        if (!Object.prototype.hasOwnProperty.call(reportTitles, contentType)) return;

        document.getElementById('reportContentType').value = contentType;
        document.getElementById('reportContentId').value = button.dataset.reportId;
        reportForm.hidden = false;
        reportSuccessView.hidden = true;
        reportTitle.textContent = reportTitles[contentType];
        reportFeedback.hidden = true;
        reportModal.classList.add('is-open');
        document.getElementById('reportReason').focus();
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
        reportSubmit.disabled = true;
        reportSubmit.textContent = 'Submitting...';
        reportFeedback.hidden = true;

        try {
            const response = await fetch('./content-report.php', {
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

<script src="./assets/js/answer-replies.js" defer></script>

</body>
</html>
