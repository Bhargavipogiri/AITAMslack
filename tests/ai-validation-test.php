<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/ai_validation.php';
require_once __DIR__ . '/../includes/ai_helpers.php';
require_once __DIR__ . '/../includes/reply_helpers.php';
require_once __DIR__ . '/../includes/user-points.php';

if (!is_string(getenv('GROQ_MODEL')) || trim((string)getenv('GROQ_MODEL')) === '') {
    putenv('GROQ_MODEL=grok-test-model');
}

$checks = 0;
$originalGroqEnvironment = [];
foreach ([
    'GROQ_API_KEYS',
    'GROQ_API_KEY',
    'GROQ_TIMEOUT_SECONDS',
    'GROQ_CONNECT_TIMEOUT_SECONDS',
] as $name) {
    $originalGroqEnvironment[$name] = getenv($name);
    putenv($name . '=');
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$expect = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }

    $checks++;
};

$replyModerationPdo = new PDO('sqlite::memory:');
$replyModerationPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$replyModerationPdo->exec(
    'CREATE TABLE moderation_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        content_type TEXT NOT NULL,
        content_id INTEGER NOT NULL,
        event_type TEXT NOT NULL,
        ai_decision TEXT,
        publication_status TEXT NOT NULL,
        ai_reason TEXT,
        ai_confidence REAL,
        relevance_score REAL,
        category TEXT,
        detected_violations TEXT,
        model TEXT,
        api_status TEXT NOT NULL,
        admin_reviewer_id INTEGER,
        admin_decision TEXT,
        admin_reviewed_at TEXT,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )'
);
recordModerationEvent(
    $replyModerationPdo,
    'reply',
    27,
    'AI',
    'APPROVED',
    [
        'ok' => true,
        'api_status' => 'ok',
        'model' => 'reply-validation-test',
        'moderation' => [
            'decision' => 'APPROVED',
            'reason' => 'The reply is relevant to the discussion.',
            'category' => 'Academics',
            'violations' => [],
        ],
    ]
);
$replyModerationEvent = $replyModerationPdo->query(
    "SELECT content_type, content_id, event_type, ai_decision, publication_status
     FROM moderation_events
     WHERE content_type = 'reply'"
)->fetch(PDO::FETCH_ASSOC);
$expect(
    $replyModerationEvent === [
        'content_type' => 'reply',
        'content_id' => 27,
        'event_type' => 'AI',
        'ai_decision' => 'APPROVED',
        'publication_status' => 'APPROVED',
    ],
    'An AI-approved reply moderation event did not persist.'
);

$pointsPdo = new PDO('sqlite::memory:');
$pointsPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pointsPdo->exec('CREATE TABLE users (user_id INTEGER PRIMARY KEY, points INTEGER NOT NULL)');
$pointsPdo->exec(
    'CREATE TABLE questions (id INTEGER PRIMARY KEY, publication_status TEXT NOT NULL)'
);
$pointsPdo->exec(
    'CREATE TABLE answers (
        id INTEGER PRIMARY KEY,
        question_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        publication_status TEXT NOT NULL
    )'
);
$pointsPdo->exec("INSERT INTO users (user_id, points) VALUES (41, 0)");
$pointsPdo->exec(
    "INSERT INTO questions (id, publication_status) VALUES
        (1, 'APPROVED'),
        (2, 'REJECTED')"
);
$pointsPdo->exec(
    "INSERT INTO answers (question_id, user_id, publication_status) VALUES
        (1, 41, 'APPROVED'),
        (2, 41, 'APPROVED'),
        (1, 41, 'REJECTED')"
);
synchronizeUserPoints($pointsPdo, 41);
$pointsStatement = $pointsPdo->prepare(
    'SELECT points FROM users WHERE user_id = :user_id'
);
$pointsStatement->execute([':user_id' => 41]);
$expect(
    (int)$pointsStatement->fetchColumn() === 10,
    'User-point synchronization must work with user_id on SQLite and count only approved answers.'
);

foreach (collegeValidationTopics() as $topic) {
    $expect(collegeValidationTopic($topic) === $topic, 'Allowed topic was not retained.');

    $topicClassification = collegeValidationClassification(
        json_encode([
            'result' => 'RELEVANT_AND_SUPPORTED',
            'category' => $topic,
        ]),
        'question',
        $topic,
        'grok-4.7'
    );
    $expect(
        $topicClassification['result'] === 'RELEVANT_AND_SUPPORTED',
        'A valid allowed-topic classification was not accepted.'
    );
}

$expect(
    collegeValidationTopic('College Life') === 'Campus Life',
    'Legacy College Life category was not mapped to Campus Life.'
);
$expect(
    collegeValidationTopic('General') === null,
    'Non-allowed category was accepted.'
);
$expect(
    !collegeValidationRateLimitAllowed(0, 'question'),
    'A zero user id was allowed through the rate limiter.'
);
$knowledgeBase = loadCollegeKnowledgeBase();
$expect(
    !empty($knowledgeBase['ok']) &&
        count($knowledgeBase['knowledge'] ?? []) === 4,
    'All four existing knowledge-base files were not loaded.'
);
$expect(
    collegeKnowledgeBaseCategory('Campus Life') === 'CAMPUS_LIFE' &&
        collegeKnowledgeBaseText($knowledgeBase, 'Placements') !== null &&
        collegeKnowledgeBaseCategory('General') === null,
    'Knowledge-base category selection did not validate the supported categories.'
);
$expect(
    !moderationBasicQualityCheck('question', 'aitpinbv')['ok'] &&
        !moderationBasicQualityCheck(
            'question',
            'How many faculty members in aitpinbv'
        )['ok'] &&
        !moderationBasicQualityCheck(
            'question',
            "What are the events conducted in AITAM.[-2e,'w[="
        )['ok'] &&
        !moderationBasicQualityCheck('question', 'asdfghjkl')['ok'] &&
        !moderationBasicQualityCheck('question', '123456789')['ok'] &&
        !moderationBasicQualityCheck('question', 'Hello buy my product visit my website')['ok'],
    'Gibberish, numeric-only, and promotional questions were not rejected locally.'
);
$expect(
    moderationBasicQualityCheck(
        'question',
        'How can I download my semester hall ticket?'
    )['ok'] &&
    moderationBasicQualityCheck(
        'question',
        'హాల్ టికెట్ ఎలా డౌన్‌లోడ్ చేసుకోవాలి?'
    )['ok'] &&
        moderationBasicQualityCheck(
            'question',
            'सेमेस्टर हॉल टिकट कैसे डाउनलोड करूं?'
        )['ok'] &&
        moderationBasicQualityCheck(
            'question',
            'செமஸ்டர் ஹால் டிக்கெட் எப்படி பதிவிறக்கம் செய்வது?'
        )['ok'] &&
        moderationBasicQualityCheck(
            'question',
            'ಸೆಮಿಸ್ಟರ್ ಹಾಲ್ ಟಿಕೆಟ್ ಎಲ್ಲಿ ಸಿಗುತ್ತದೆ?'
        )['ok'] &&
        moderationBasicQualityCheck(
            'question',
            'സെമസ്റ്റർ ഹാൾ ടിക്കറ്റ് എങ്ങനെ ഡൗൺലോഡ് ചെയ്യാം?'
        )['ok'] &&
        moderationBasicQualityCheck(
            'answer',
            'https://www.adityatekkali.edu.in/'
        )['ok'] &&
        moderationBasicQualityCheck(
            'answer',
            'Dr. Rao'
        )['ok'] &&
        moderationBasicQualityCheck(
            'reply',
            'Thank you.'
        )['ok'] &&
        moderationBasicQualityCheck(
            'reply',
            'धन्यवाद।'
        )['ok'],
    'Meaningful English and Telugu questions, official URLs, or English/Hindi replies were rejected by local quality checks.'
);
$expect(
    str_contains(collegeValidationPrompt('question'), 'Malayalam, and Urdu')
        && str_contains(collegeValidationPrompt('answer'), 'cross-language'),
    'Question and answer prompts did not require multilingual semantic validation.'
);
$expect(
    moderationBasicQualityCheck('reply', 'OK')['ok'] &&
        moderationBasicQualityCheck('reply', 'Yes')['ok'] &&
        moderationBasicQualityCheck('reply', 'I understand')['ok'] &&
        moderationBasicQualityCheck('reply', 'Thank you')['ok'] &&
        moderationBasicQualityCheck('reply', 'ಧನ್ಯವಾದాలు')['ok'] &&
        moderationBasicQualityCheck('reply', 'asdfghjkl')['ok'] &&
        moderationBasicQualityCheck('reply', 'Randomxyz123')['ok'] &&
        !moderationBasicQualityCheck('reply', 'Buy my product now')['ok'],
    'Short or multilingual replies were rejected before AI review, or obvious promotion bypassed the local quality check.'
);
$expect(
    in_array(
        'https://adityatekkali.edu.in/departments.php',
        collegeKnowledgeBaseOfficialUrls('Academics'),
        true
    ) &&
        collegeKnowledgeSearchTerms('Who teaches Mathematics in CSM?') === [
            'teaches',
            'mathematics',
            'csm',
        ],
    'Official source extraction or abbreviation-aware search terms failed.'
);
$principalNameTerms = collegeKnowledgeSearchTerms('Dr. A.S. Srinivasa Rao');
$expect(
    $principalNameTerms === collegeKnowledgeSearchTerms('Dr.A.S Srinivasa Rao') &&
        $principalNameTerms === collegeKnowledgeSearchTerms('Dr A S Srinivasa Rao') &&
        $principalNameTerms === collegeKnowledgeSearchTerms('A.S. Srinivasa Rao'),
    'Punctuation and spacing variations of a person name were not normalized for retrieval.'
);
$chunks = collegeKnowledgeTextChunks(
    "Paragraph one.\n\n" . str_repeat('Long text. ', 200),
    80
);
$expect(
    count($chunks) > 1 &&
        max(array_map('strlen', $chunks)) <= 80,
    'Knowledge chunks exceeded the configured maximum length.'
);
foreach ([
    'Admissions' => 'B.Tech EAPCET counselling admission',
    'Academics' => 'departments examinations syllabus CSE',
    'Placements' => 'placement training aptitude resume',
    'Campus Life' => 'student events facilities participation',
] as $category => $query) {
    $fileEvidence = retrieveCollegeKnowledgeFileEvidence($category, $query);
    $expect(
        !empty($fileEvidence['ok']) &&
            count($fileEvidence['evidence'] ?? []) > 0 &&
            count($fileEvidence['evidence'] ?? []) <= 5,
        "The {$category} knowledge file did not return relevant bounded chunks."
    );
}
$expect(
    collegeValidationHttpFailureStatus(401) === 'invalid_api_key',
    'Invalid Groq API credentials were not mapped to a safe status.'
);
$expect(
    collegeValidationHttpFailureStatus(403) === 'permission_denied',
    'Insufficient Groq permissions were not mapped to a safe status.'
);
$expect(
    collegeValidationHttpFailureStatus(429) === 'rate_limited',
    'Groq rate limits were not mapped to a safe status.'
);
$expect(
    collegeValidationHttpFailureStatus(503) === 'provider_unavailable',
    'Provider errors were not mapped to a safe status.'
);
foreach ([
    'IRRELEVANT',
    'NEEDS_CLARIFICATION',
    'POTENTIALLY_INCORRECT',
    'UNSUPPORTED',
    'REVIEW_REQUIRED',
] as $blockedQuestionResult) {
    $expect(
        collegeQuestionValidationBlocksSubmission([
            'result' => $blockedQuestionResult,
        ]),
        "Question result {$blockedQuestionResult} was not blocked before submission."
    );
}
$expect(
    !collegeQuestionValidationBlocksSubmission([
        'result' => 'RELEVANT_AND_SUPPORTED',
    ]),
    'A relevant question was incorrectly blocked.'
);
$questionFallbackModeration = [
    'ok' => true,
    'moderation' => [
        'decision' => 'APPROVED',
        'category' => 'Admissions',
        'is_college_related' => true,
        'is_relevant_to_selected_category' => true,
    ],
];
$expect(
    collegeQuestionModerationMatchesCategory(
        $questionFallbackModeration,
        'Admissions'
    ),
    'A question matching its selected category was not recognized.'
);
$validQuestionInput = questionModerationInput(
    'How can I get a placement at AITAM?',
    'I am preparing for campus recruitment and want to know what steps to take.',
    'Placements'
);
$expect(
    $validQuestionInput['title'] === 'How can I get a placement at AITAM?' &&
        $validQuestionInput['body'] === 'I am preparing for campus recruitment and want to know what steps to take.' &&
        $validQuestionInput['selected_category'] === 'Placements',
    'The Groq moderation input did not include both the question title and description.'
);
$expect(
    !collegeQuestionModerationMatchesCategory(
        [
            'moderation' => array_merge(
                $questionFallbackModeration['moderation'],
                ['is_relevant_to_selected_category' => false]
            ),
        ],
        'Admissions'
    ),
    'Broad college relevance was incorrectly accepted as selected-category relevance.'
);
$expect(
    !collegeQuestionCanUseRelevanceFallback(
        ['result' => 'REVIEW_REQUIRED', 'api_status' => 'missing_api_key'],
        [
            'ok' => true,
            'moderation' => array_merge(
                $questionFallbackModeration['moderation'],
                ['is_relevant_to_selected_category' => false]
            ),
        ],
        'Admissions'
    ),
    'A question rejected by the selected-category classifier used the validator fallback.'
);
$expect(
    collegeQuestionCanUseRelevanceFallback(
        ['result' => 'REVIEW_REQUIRED', 'api_status' => 'missing_api_key'],
        $questionFallbackModeration,
        'Admissions'
    ),
    'A matching, approved Groq category was not accepted as a provider outage fallback.'
);
$expect(
    !collegeQuestionCanUseRelevanceFallback(
        ['result' => 'REVIEW_REQUIRED', 'api_status' => 'missing_api_key'],
        $questionFallbackModeration,
        'Academics'
    ),
    'A question classified under a different category used the outage fallback.'
);
$expect(
    !collegeQuestionCanUseRelevanceFallback(
        ['result' => 'IRRELEVANT', 'api_status' => 'ok'],
        $questionFallbackModeration,
        'Admissions'
    ),
    'A model-classified irrelevant question used the outage fallback.'
);

$questionModerationResponse = [
    'content_type' => 'question',
    'decision' => 'APPROVED',
    'validation_result' => 'ACCEPT',
    'explanation' => 'The title and details clearly ask about campus clubs.',
    'is_college_related' => true,
    'is_relevant_to_selected_category' => true,
    'is_vulgar' => false,
    'is_abusive' => false,
    'is_spam' => false,
    'is_meaningful' => true,
    'is_duplicate' => false,
    'category' => 'Campus Life',
    'confidence' => 0.9,
    'reason' => 'It asks about campus clubs.',
    'violations' => [],
];
$validQuestionModeration = validateModerationResponse(
    $questionModerationResponse,
    'question'
);
$expect(
    !empty($validQuestionModeration['ok']) &&
        $validQuestionModeration['moderation']['decision'] === 'APPROVED',
    'A question matching its selected category was not approved by moderation.'
);
$pairedQuestionDecision = questionValidationDecision(
    ['result' => 'RELEVANT_AND_SUPPORTED'],
    [
        'ok' => true,
        'moderation' => $validQuestionModeration['moderation'],
    ],
    'Campus Life'
);
$expect(
    $pairedQuestionDecision['result'] === 'ACCEPT' &&
        $pairedQuestionDecision['explanation'] !== '',
    'A clear title and contextual description did not produce a structured ACCEPT result.'
);

$reviewQuestionModeration = validateModerationResponse(
    array_merge(
        $questionModerationResponse,
        [
            'decision' => 'REVIEW',
            'validation_result' => 'REVIEW_REQUIRED',
            'explanation' => 'The question topic is ambiguous.',
        ]
    ),
    'question'
);
$reviewQuestionDecision = questionValidationDecision(
    ['result' => 'RELEVANT_AND_SUPPORTED'],
    [
        'ok' => true,
        'moderation' => $reviewQuestionModeration['moderation'] ?? [],
    ],
    'Campus Life'
);
$expect(
    $reviewQuestionDecision['result'] === 'REVIEW_REQUIRED',
    'An uncertain Groq result was not returned as REVIEW_REQUIRED.'
);

$keywordOnlyQuestionTitle = 'Yajnesh future how';
$keywordOnlyQuestionBody = 'I have a question about campus facilities and student services.';
$keywordOnlyQuestionInput = questionModerationInput(
    $keywordOnlyQuestionTitle,
    $keywordOnlyQuestionBody,
    'Campus Life'
);
$expect(
    $keywordOnlyQuestionInput['title'] === $keywordOnlyQuestionTitle &&
        $keywordOnlyQuestionInput['body'] === $keywordOnlyQuestionBody,
    'A suspicious title and college-related description were not submitted together for moderation.'
);
$keywordOnlyQuestionModeration = validateModerationResponse(
    array_merge(
        $questionModerationResponse,
        [
            'decision' => 'REJECTED',
            'validation_result' => 'REJECT',
            'explanation' => 'The title is incomplete despite the college keyword in its details.',
            'is_meaningful' => false,
            'is_relevant_to_selected_category' => false,
        ]
    ),
    'question'
);
$keywordOnlyQuestionDecision = questionValidationDecision(
    ['result' => 'RELEVANT_AND_SUPPORTED'],
    [
        'ok' => true,
        'moderation' => $keywordOnlyQuestionModeration['moderation'] ?? [],
    ],
    'Campus Life'
);
$expect(
    $keywordOnlyQuestionDecision['result'] === 'REJECT',
    'A relevant keyword in the description overrode an incomplete or unrelated title.'
);

$groqUnavailableDecision = questionValidationDecision(
    ['result' => 'RELEVANT_AND_SUPPORTED'],
    groqModerationFailure('question', 'request_timeout'),
    'Campus Life'
);
$expect(
    $groqUnavailableDecision['result'] === 'REVIEW_REQUIRED',
    'A Groq timeout was not failed closed as REVIEW_REQUIRED.'
);

$missingStructuredQuestionResult = validateModerationResponse(
    array_diff_key($questionModerationResponse, ['validation_result' => true]),
    'question'
);
$expect(
    empty($missingStructuredQuestionResult['ok']) &&
        ($missingStructuredQuestionResult['api_status'] ?? '') === 'invalid_model_response',
    'A Groq question result missing its structured decision was accepted.'
);
$unexpectedQuestionField = validateModerationResponse(
    array_merge($questionModerationResponse, ['unexpected' => 'content']),
    'question'
);
$expect(
    empty($unexpectedQuestionField['ok']) &&
        ($unexpectedQuestionField['api_status'] ?? '') === 'invalid_model_response',
    'A Groq question result with an unexpected field was accepted.'
);

$privateRelationshipModeration = validateModerationResponse(
    array_merge(
        $questionModerationResponse,
        ['is_relevant_to_selected_category' => false]
    ),
    'question'
);
$expect(
    !empty($privateRelationshipModeration['ok']) &&
        $privateRelationshipModeration['moderation']['decision'] === 'REVIEW',
    'Broad college relevance incorrectly approved content unrelated to the selected topic.'
);

$validClassification = collegeValidationClassification(
    '{"result":"RELEVANT_AND_SUPPORTED","category":"Academics"}',
    'question',
    'Academics',
    'grok-4.7'
);
$expect(
    $validClassification['result'] === 'RELEVANT_AND_SUPPORTED' &&
        $validClassification['category'] === 'Academics',
    'Valid classification did not retain only the expected result and topic.'
);

$knowledgeQuestionResponse = [
    'content_type' => 'question',
    'decision' => 'ACCEPT',
    'category' => 'PLACEMENTS',
    'detected_language' => 'English',
    'translated_meaning' => 'The question asks about AITAM placement preparation.',
    'question_relevant' => true,
    'is_meaningful' => true,
    'is_spam' => false,
    'is_vulgar' => false,
    'is_abusive' => false,
    'is_hateful' => false,
    'is_threatening' => false,
    'is_harassing' => false,
    'confidence' => 0.95,
    'reason' => 'The question concerns AITAM placement preparation.',
];
$knowledgeQuestionResult = validateKnowledgeBaseModerationResponse(
    $knowledgeQuestionResponse,
    'question',
    'Placements'
);
$expect(
    !empty($knowledgeQuestionResult['ok']) &&
        $knowledgeQuestionResult['moderation']['validation_decision'] === 'ACCEPT' &&
        collegeQuestionKnowledgeBaseDecision(
            $knowledgeQuestionResult,
            'Placements'
        )['result'] === 'ACCEPT',
    'A category-matched AITAM question did not produce ACCEPT.'
);
$expect(
    $knowledgeQuestionResult['moderation']['is_vulgar'] === false &&
        $knowledgeQuestionResult['moderation']['is_abusive'] === false &&
        $knowledgeQuestionResult['moderation']['is_hateful'] === false &&
        $knowledgeQuestionResult['moderation']['is_threatening'] === false &&
        $knowledgeQuestionResult['moderation']['is_harassing'] === false,
    'Question moderation did not preserve all required multilingual safety flags.'
);
$capturedQuestionSafetyPayload = [];
$questionSafetyModeration = moderateQuestion(
    'How do I apply for AITAM placements?',
    'I want to understand the placement process.',
    [],
    'Placements',
    static function (array $payload) use (
        &$capturedQuestionSafetyPayload,
        $knowledgeQuestionResponse
    ): array {
        $capturedQuestionSafetyPayload = $payload;
        return [
            'ok' => true,
            'data' => [
                'choices' => [[
                    'message' => [
                        'content' => json_encode(
                            $knowledgeQuestionResponse,
                            JSON_UNESCAPED_UNICODE
                        ),
                    ],
                ]],
            ],
        ];
    }
);
$expect(
    !empty($questionSafetyModeration['ok']) &&
        str_contains(
            $capturedQuestionSafetyPayload['messages'][0]['content'] ?? '',
            'Tanglish'
        ) &&
        str_contains(
            $capturedQuestionSafetyPayload['messages'][0]['content'] ?? '',
            'is_harassing'
        ) &&
        str_contains(
            $capturedQuestionSafetyPayload['messages'][0]['content'] ?? '',
            'educational, linguistic, reporting'
        ) &&
        str_contains(
            $capturedQuestionSafetyPayload['messages'][0]['content'] ?? '',
            'other commonly used Indian and international languages'
        ),
    'The question AI request did not include multilingual contextual safety instructions.'
);
$failedQuestionSafetyModeration = moderateQuestion(
    'How do I apply for AITAM placements?',
    'I want to understand the placement process.',
    [],
    'Placements',
    static fn(array $payload): array => [
        'ok' => false,
        'api_status' => 'request_timeout',
    ]
);
$expect(
    empty($failedQuestionSafetyModeration['ok']) &&
        collegeQuestionKnowledgeBaseDecision(
            $failedQuestionSafetyModeration,
            'Placements'
        )['result'] === 'API_ERROR',
    'A question moderation API timeout did not fail closed.'
);
foreach ([
    'is_vulgar',
    'is_abusive',
    'is_hateful',
    'is_threatening',
    'is_harassing',
] as $unsafeQuestionField) {
    $unsafeQuestionResponse = array_merge(
        $knowledgeQuestionResponse,
        [
            $unsafeQuestionField => true,
            'reason' => 'The question contains abusive language.',
        ]
    );
    $unsafeQuestionResult = validateKnowledgeBaseModerationResponse(
        $unsafeQuestionResponse,
        'question',
        'Placements'
    );
    $expect(
        !empty($unsafeQuestionResult['ok']) &&
            $unsafeQuestionResult['moderation']['validation_decision'] === 'REJECT' &&
            collegeQuestionKnowledgeBaseDecision(
                $unsafeQuestionResult,
                'Placements'
            )['result'] === 'REJECT',
        "Unsafe question safety flag {$unsafeQuestionField} did not block acceptance."
    );
}
$missingQuestionSafetyFlag = $knowledgeQuestionResponse;
unset($missingQuestionSafetyFlag['is_harassing']);
$expect(
    empty(validateKnowledgeBaseModerationResponse(
        $missingQuestionSafetyFlag,
        'question',
        'Placements'
    )['ok']),
    'A question moderation response missing a required safety flag was accepted.'
);
$unrelatedKnowledgeQuestion = validateKnowledgeBaseModerationResponse(
    array_merge(
        $knowledgeQuestionResponse,
        [
            'decision' => 'REJECT',
            'question_relevant' => false,
            'reason' => 'The question is unrelated to AITAM.',
        ]
    ),
    'question',
    'Placements'
);
$expect(
    $unrelatedKnowledgeQuestion['moderation']['validation_decision'] === 'REJECT' &&
        collegeQuestionKnowledgeBaseDecision(
            $unrelatedKnowledgeQuestion,
            'Placements'
        )['result'] === 'REJECT',
    'An unrelated question was not rejected.'
);
$invalidKnowledgeQuestion = validateKnowledgeBaseModerationResponse(
    array_merge($knowledgeQuestionResponse, ['category' => 'GENERAL']),
    'question',
    'Placements'
);
$expect(
    empty($invalidKnowledgeQuestion['ok']) &&
        ($invalidKnowledgeQuestion['api_status'] ?? '') === 'invalid_model_response' &&
        collegeQuestionKnowledgeBaseDecision(
            $invalidKnowledgeQuestion,
            'Placements'
        )['result'] === 'API_ERROR',
    'An invalid AI category was not failed closed.'
);

$knowledgeAnswerResponse = [
    'content_type' => 'answer',
    'decision' => 'ACCEPT',
    'category' => 'PLACEMENTS',
    'detected_language' => 'English',
    'translated_meaning' => 'The answer directly explains the placement process.',
    'answer_relevant' => true,
    'factual_assessment' => 'SUPPORTED',
    'factually_supported' => true,
    'is_meaningful' => true,
    'is_complete' => true,
    'is_spam' => false,
    'is_abusive' => false,
    'confidence' => 0.95,
    'reason' => 'It directly answers the question and is supported by the knowledge base.',
    'source_urls' => ['https://adityatekkali.edu.in/placementdetails.php'],
];
$knowledgeAnswerResult = validateKnowledgeBaseModerationResponse(
    $knowledgeAnswerResponse,
    'answer',
    'Placements',
    collegeKnowledgeBaseOfficialUrls('Placements')
);
$expect(
    !empty($knowledgeAnswerResult['ok']) &&
        collegeAnswerKnowledgeBaseDecision(
            $knowledgeAnswerResult,
            'Placements'
        )['result'] === 'ACCEPT',
    'A relevant and supported answer did not produce ACCEPT.'
);
$retrievedDepartmentAnswer = validateKnowledgeBaseModerationResponse(
    array_merge(
        $knowledgeAnswerResponse,
        ['source_urls' => ['https://adityatekkali.edu.in/csm.php']]
    ),
    'answer',
    'Academics',
    array_merge(
        collegeKnowledgeBaseOfficialUrls('Academics'),
        ['https://adityatekkali.edu.in/csm.php']
    )
);
$expect(
    !empty($retrievedDepartmentAnswer['ok']) &&
        $retrievedDepartmentAnswer['moderation']['source_urls'] === [
            'https://adityatekkali.edu.in/csm.php',
        ],
    'A valid URL from retrieved official department evidence was not accepted.'
);
$answerWithoutCitation = validateKnowledgeBaseModerationResponse(
    array_merge(
        $knowledgeAnswerResponse,
        ['source_urls' => []]
    ),
    'answer',
    'Placements',
    collegeKnowledgeBaseOfficialUrls('Placements')
);
$expect(
    !empty($answerWithoutCitation['ok']) &&
        collegeAnswerKnowledgeBaseDecision(
            $answerWithoutCitation,
            'Placements'
        )['result'] === 'ACCEPT',
    'A relevant answer without a required citation was rejected.'
);

$acceptedAnswerExamples = [
    [
        'Admissions',
        'Students should follow the official admission procedure and eligibility requirements.',
    ],
    [
        'Admissions',
        'Please check the official AITAM website for admission details.',
    ],
    [
        'Admissions',
        'Admissions information is available through the college official website.',
    ],
    [
        'Academics',
        'The official AITAM website is https://www.adityatekkali.edu.in/.',
    ],
    [
        'Academics',
        'Please visit https://www.adityatekkali.edu.in/ for official college information.',
    ],
    [
        'Academics',
        'Students can contact the respective department for academic information.',
    ],
    [
        'Academics',
        'The CSE department provides information about its faculty and academic activities.',
    ],
    [
        'Placements',
        'Students can improve aptitude, technical skills, communication and interview skills to prepare for placements.',
    ],
    [
        'Placements',
        'Please contact the Training and Placement Cell for current placement information.',
    ],
    [
        'Campus Life',
        'Students can participate in college events by following official announcements.',
    ],
    [
        'Campus Life',
        'Please contact the college administration for information about campus facilities.',
    ],
];
foreach ($acceptedAnswerExamples as [$category, $example]) {
    $exampleResponse = array_merge(
        $knowledgeAnswerResponse,
        [
            'category' => collegeKnowledgeBaseCategory($category),
            'source_urls' => [],
            'reason' => 'This relevant answer appropriately addresses the question.',
        ]
    );
    $validatedExample = validateKnowledgeBaseModerationResponse(
        $exampleResponse,
        'answer',
        $category
    );
    $expect(
        !empty($validatedExample['ok']) &&
            collegeAnswerKnowledgeBaseDecision(
                $validatedExample,
                $category
            )['result'] === 'ACCEPT',
        'A relevant concise or general answer was rejected: ' . $example
    );
}

$unrelatedKnowledgeAnswer = validateKnowledgeBaseModerationResponse(
    array_merge(
        $knowledgeAnswerResponse,
        [
            'decision' => 'REJECT',
            'answer_relevant' => false,
            'reason' => 'This does not answer the question.',
            'source_urls' => [],
        ]
    ),
    'answer',
    'Placements',
    collegeKnowledgeBaseOfficialUrls('Placements')
);
$expect(
    collegeAnswerKnowledgeBaseDecision(
        $unrelatedKnowledgeAnswer,
        'Placements'
    )['result'] === 'REJECT',
    'An unrelated answer was accepted without a source URL.'
);

$spamKnowledgeAnswer = validateKnowledgeBaseModerationResponse(
    array_merge(
        $knowledgeAnswerResponse,
        [
            'decision' => 'REJECT',
            'is_spam' => true,
            'reason' => 'This is an advertisement.',
            'source_urls' => [],
        ]
    ),
    'answer',
    'Placements'
);
$expect(
    collegeAnswerKnowledgeBaseDecision(
        $spamKnowledgeAnswer,
        'Placements'
    )['result'] === 'REJECT',
    'A spam answer was accepted without a source URL.'
);

$unsupportedKnowledgeAnswer = validateKnowledgeBaseModerationResponse(
    array_merge(
        $knowledgeAnswerResponse,
        [
            'decision' => 'REJECT',
            'factually_supported' => false,
            'factual_assessment' => 'INSUFFICIENT',
            'reason' => 'The specific college fact is not in the knowledge base.',
        ]
    ),
    'answer',
    'Placements',
    collegeKnowledgeBaseOfficialUrls('Placements')
);
$expect(
    collegeAnswerKnowledgeBaseDecision(
        $unsupportedKnowledgeAnswer,
        'Placements'
    )['result'] === 'REVIEW_REQUIRED',
    'An unsupported college-specific answer was not sent for review.'
);
$inconsistentUnsupportedAnswer = validateKnowledgeBaseModerationResponse(
    array_merge(
        $knowledgeAnswerResponse,
        [
            'factually_supported' => false,
            'factual_assessment' => 'INSUFFICIENT',
            'reason' => 'The specific college fact is not verified.',
            'source_urls' => [],
        ]
    ),
    'answer',
    'Placements'
);
$expect(
    collegeAnswerKnowledgeBaseDecision(
        $inconsistentUnsupportedAnswer,
        'Placements'
    )['result'] === 'REVIEW_REQUIRED',
    'An unsupported factual claim was not sent for review.'
);
$contradictedKnowledgeAnswer = validateKnowledgeBaseModerationResponse(
    array_merge(
        $knowledgeAnswerResponse,
        [
            'decision' => 'REJECT',
            'factually_supported' => false,
            'factual_assessment' => 'CONTRADICTED',
            'reason' => 'The claim conflicts with verified official evidence.',
        ]
    ),
    'answer',
    'Placements',
    collegeKnowledgeBaseOfficialUrls('Placements')
);
$expect(
    collegeAnswerKnowledgeBaseDecision(
        $contradictedKnowledgeAnswer,
        'Placements'
    )['result'] === 'REJECT',
    'A demonstrably contradicted factual claim was not rejected.'
);
$invalidKnowledgeAnswer = validateKnowledgeBaseModerationResponse(
    array_diff_key($knowledgeAnswerResponse, ['factual_assessment' => true]),
    'answer',
    'Placements',
    collegeKnowledgeBaseOfficialUrls('Placements')
);
$expect(
    empty($invalidKnowledgeAnswer['ok']) &&
        ($invalidKnowledgeAnswer['api_status'] ?? '') === 'invalid_model_response',
    'An answer missing its factual-support decision was accepted.'
);
$malformedKnowledgeResponse = validateKnowledgeBaseModerationResponse(
    '{invalid json',
    'answer',
    'Placements',
    collegeKnowledgeBaseOfficialUrls('Placements')
);
$expect(
    empty($malformedKnowledgeResponse['ok']) &&
        collegeAnswerKnowledgeBaseDecision(
            groqModerationFailure('answer', 'invalid_model_response'),
            'Placements'
        )['result'] === 'API_ERROR',
    'Malformed Grok output or an API failure was not failed closed.'
);
$mismatchedKnowledgeAnswer = validateKnowledgeBaseModerationResponse(
    array_merge(
        $knowledgeAnswerResponse,
        ['source_urls' => ['https://adityatekkali.edu.in/departments.php']]
    ),
    'answer',
    'Academics',
    collegeKnowledgeBaseOfficialUrls('Academics')
);
$expect(
    !empty($mismatchedKnowledgeAnswer['ok']) &&
        collegeAnswerKnowledgeBaseDecision(
            $mismatchedKnowledgeAnswer,
            'Academics'
        )['result'] === 'REVIEW_REQUIRED',
    'An answer with a category mismatch was not sent for review.'
);
$untrustedCitation = validateKnowledgeBaseModerationResponse(
    array_merge(
        $knowledgeAnswerResponse,
        ['source_urls' => ['https://example.com/fake']]
    ),
    'answer',
    'Placements',
    collegeKnowledgeBaseOfficialUrls('Placements')
);
$expect(
    empty($untrustedCitation['ok']),
    'An AI response citing an unapproved source URL was accepted.'
);
$acceptedReplyExamples = [
    ['Thank you', 'ACKNOWLEDGEMENT'],
    ['OK', 'ACKNOWLEDGEMENT'],
    ['Yes, I understand.', 'ACKNOWLEDGEMENT'],
    ['Thank you for your information.', 'ACKNOWLEDGEMENT'],
    ['Thanks for explaining.', 'ACKNOWLEDGEMENT'],
    ['That information is helpful.', 'ACKNOWLEDGEMENT'],
    ['Please contact the student coordinator.', 'SUGGESTION'],
    ['You can visit the college library.', 'ADDITIONAL_INFORMATION'],
    ['The Vijayaganapathi Temple is inside the campus.', 'ADDITIONAL_INFORMATION'],
    ['Are you sure?', 'CONFIRMATION_REQUEST'],
    ['Can you explain this?', 'CLARIFICATION_REQUEST'],
    ['Is this information correct?', 'CONFIRMATION_REQUEST'],
    ['Where can I find the official details?', 'FOLLOW_UP_QUESTION'],
    ['Could you provide an official source?', 'FOLLOW_UP_QUESTION'],
    ['I agree.', 'ACKNOWLEDGEMENT'],
    ['I disagree. Could you explain why?', 'POLITE_DISAGREEMENT'],
    ['Okay, understood.', 'ACKNOWLEDGEMENT'],
    ['Can you give an example?', 'FOLLOW_UP_QUESTION'],
    ['Can you explain this in more detail?', 'CLARIFICATION_REQUEST'],
    ['I have another doubt about placements.', 'FOLLOW_UP_QUESTION'],
    ['Thank you for the answer.', 'ACKNOWLEDGEMENT'],
    ['Can you please explain?', 'CLARIFICATION_REQUEST'],
    ['Can you confirm the HOD\'s name?', 'CONFIRMATION_REQUEST'],
    ['Thank you, this is helpful.', 'ACKNOWLEDGEMENT'],
    ['Could you provide the official source?', 'FOLLOW_UP_QUESTION'],
    ['I have one more doubt regarding this.', 'FOLLOW_UP_QUESTION'],
    ['ధన్యవాదాలు.', 'ACKNOWLEDGEMENT'],
    ['చాలా బాగా వివరించారు.', 'ACKNOWLEDGEMENT'],
];
foreach ($acceptedReplyExamples as $index => [$replyText, $replyType]) {
    $modelOutput = [
        'decision' => ' accept ',
        'relevant' => true,
        'reply_type' => $replyType,
        'is_spam' => false,
        'is_abusive' => false,
        'is_malicious' => false,
        'reason' => 'This is a relevant conversational reply.',
    ];
    $capturedRequest = [];
    $mockApiRequest = static function (array $payload) use (
        &$capturedRequest,
        $modelOutput
    ): array {
        $capturedRequest = $payload;
        return [
            'ok' => true,
            'data' => [
                'choices' => [[
                    'message' => [
                        'content' => json_encode($modelOutput),
                    ],
                ]],
            ],
        ];
    };
    $replyValidation = validateCollegeReply(
        1000 + $index,
        'Academics',
        'Who is the HOD of AI and ML?',
        'Please confirm the department head.',
        'Dr. M.V.B. Chandrasekhar',
        $replyText,
        'Could you verify this answer?',
        ['Another student asked for confirmation.'],
        $mockApiRequest
    );
    $expect(
        $replyValidation['result'] === 'ACCEPT',
        'A valid conversational reply was not accepted: ' . $replyText
    );
    $requestInput = json_decode(
        $capturedRequest['messages'][1]['content'] ?? '',
        true
    );
    $expect(
        ($capturedRequest['model'] ?? null) === groqModerationModel() &&
            !isset($capturedRequest['response_format']) &&
            ($capturedRequest['max_completion_tokens'] ?? null) === 300 &&
                ($capturedRequest['n'] ?? null) === 1 &&
                !array_key_exists('search_parameters', $capturedRequest) &&
            is_array($requestInput) &&
            ($requestInput['original_question']['title'] ?? null) ===
                'Who is the HOD of AI and ML?' &&
            ($requestInput['existing_answer'] ?? null) ===
                'Dr. M.V.B. Chandrasekhar' &&
            ($requestInput['submitted_reply'] ?? null) === $replyText &&
            ($requestInput['parent_reply'] ?? null) ===
                'Could you verify this answer?' &&
            ($requestInput['conversation_context'][0] ?? null) ===
                'Another student asked for confirmation.' &&
            is_array($requestInput['retrieved_official_evidence'] ?? null) &&
            count($requestInput['retrieved_official_evidence']) <= 12,
        'The validation request lost conversation context or bounded official evidence.'
    );
}

$rejectedReplyExamples = [
    [
        'Randomxyz123',
        'UNRELATED',
        false,
        false,
        false,
    ],
    [
        'asdfghjkl',
        'UNRELATED',
        false,
        false,
        false,
    ],
    [
        'Buy my online course.',
        'SPAM',
        true,
        false,
        false,
    ],
    [
        'Invest in cryptocurrency now.',
        'SPAM',
        true,
        false,
        false,
    ],
    [
        'Unrelated advertisement',
        'UNRELATED',
        false,
        false,
        false,
    ],
    [
        'Abusive unrelated content',
        'ABUSIVE',
        false,
        true,
        false,
    ],
    [
        'Malicious unrelated content',
        'MALICIOUS',
        false,
        false,
        true,
    ],
];
foreach (
    $rejectedReplyExamples as $index => [
        $replyText,
        $replyType,
        $isSpam,
        $isAbusive,
        $isMalicious,
    ]
) {
    $modelOutput = [
        'decision' => 'REJECT',
        'relevant' => false,
        'reply_type' => $replyType,
        'is_spam' => $isSpam,
        'is_abusive' => $isAbusive,
        'is_malicious' => $isMalicious,
        'reason' => 'This reply is not appropriate for the discussion.',
    ];
    $mockApiRequest = static function (array $payload) use ($modelOutput): array {
        return [
            'ok' => true,
            'data' => [
                'choices' => [[
                    'message' => [
                        'content' => json_encode($modelOutput),
                    ],
                ]],
            ],
        ];
    };
    $replyValidation = validateCollegeReply(
        1100 + $index,
        'Academics',
        'Who is the HOD of AI and ML?',
        '',
        'Dr. M.V.B. Chandrasekhar',
        $replyText,
        '',
        [],
        $mockApiRequest
    );
    $expect(
        $replyValidation['result'] === 'REJECT',
        'An unrelated or inappropriate reply was not rejected: ' . $replyText
    );
}
$emptyReplyApiCalled = false;
$emptyReplyValidation = validateCollegeReply(
    1200,
    'Academics',
    'Question title',
    '',
    'Existing answer',
    '   ',
    '',
    [],
    static function (array $payload) use (&$emptyReplyApiCalled): array {
        $emptyReplyApiCalled = true;
        return ['ok' => true, 'data' => []];
    }
);
$expect(
    $emptyReplyValidation['result'] === 'REJECT' && !$emptyReplyApiCalled,
    'An empty reply was not rejected before calling Grok.'
);

$expect(
    collegeReplyValidationClassification([
        'decision' => 'ACCEPT',
        'relevant' => true,
        'reply_type' => 'ACKNOWLEDGEMENT',
        'is_spam' => false,
        'is_abusive' => false,
        'is_malicious' => false,
        'reason' => 'A polite acknowledgement is relevant.',
        'unexpected' => 'extra',
    ])['result'] === 'ACCEPT',
    'Harmless additional AI response metadata caused a false reply-validation failure.'
);
$expect(
    collegeReplyValidationClassification(['decision' => 'ACCEPT'])['result'] === 'API_ERROR',
    'Malformed reply-validation output was not failed closed.'
);
$invalidGroqJson = groqChat(
    'Return JSON.',
    ['submitted_reply' => 'Thank you.'],
    500,
    static fn(array $payload): array => [
        'ok' => true,
        'data' => [
            'choices' => [[
                'message' => ['content' => '{invalid'],
            ]],
        ],
    ]
);
$expect(
    empty($invalidGroqJson['ok']) &&
        ($invalidGroqJson['api_status'] ?? null) === 'invalid_model_json',
    'Malformed Groq reply JSON was not rejected.'
);
$incompleteGroqResponse = groqChat(
    'Return JSON.',
    ['submitted_reply' => 'Thank you.'],
    500,
    static fn(array $payload): array => [
        'ok' => true,
        'data' => ['choices' => []],
    ]
);
$expect(
    empty($incompleteGroqResponse['ok']) &&
        ($incompleteGroqResponse['api_status'] ?? null) === 'empty_model_response',
    'An incomplete Groq response was accepted.'
);

$mismatchedTopic = collegeValidationClassification(
    '{"result":"RELEVANT_AND_SUPPORTED","category":"Admissions"}',
    'question',
    'Academics',
    'grok-4.7'
);
$expect(
    $mismatchedTopic['result'] === 'REVIEW_REQUIRED',
    'A positive result with a different category was not failed closed.'
);

$answerText = collegeValidationClassification(
    '{"result":"RELEVANT","category":"Placements"}',
    'answer',
    'Placements',
    'grok-4.7'
);
$expect(
    $answerText['result'] === 'RELEVANT' &&
        !array_key_exists('answer', $answerText),
    'Relevant answer classification was not retained without answer content.'
);

$extraOutput = collegeValidationClassification(
    '{"result":"RELEVANT_AND_SUPPORTED","category":"Academics","answer":"generated"}',
    'answer',
    'Academics',
    'grok-4.7'
);
$expect(
    $extraOutput['result'] === 'API_ERROR',
    'Unexpected model output fields were accepted.'
);

$answerModeration = [
    'ok' => true,
    'moderation' => [
        'decision' => 'APPROVED',
        'confidence' => 0.95,
        'is_vulgar' => false,
        'is_abusive' => false,
        'is_hateful' => false,
        'is_harmful' => false,
        'is_threatening' => false,
        'is_spam' => false,
        'is_safe' => true,
        'is_relevant' => true,
        'relevance_score' => 0.95,
        'is_meaningful' => true,
        'is_complete' => true,
        'completeness_score' => 0.95,
        'potentially_misleading' => false,
        'is_correct' => true,
        'correctness_score' => 0.95,
        'is_uncertain' => false,
        'is_duplicate' => false,
        'violations' => [],
        'reason' => 'The answer directly and accurately addresses the question.',
    ],
];
$answerModerationResponse = array_merge(
    ['content_type' => 'answer'],
    $answerModeration['moderation']
);
$validatedAnswerModeration = validateModerationResponse(
    $answerModerationResponse,
    'answer'
);
$expect(
    !empty($validatedAnswerModeration['ok']) &&
        collegeAnswerCanPublish(
            $answerText,
            [
                'ok' => true,
                'moderation' => $validatedAnswerModeration['moderation'],
            ]
        ),
    'A safe, relevant, correct, and complete answer was not publishable.'
);
$rejectedAnswerModeration = validateModerationResponse(
    array_merge(
        $answerModerationResponse,
        [
            'decision' => 'REJECTED',
            'is_relevant' => false,
            'relevance_score' => 0.1,
        ]
    ),
    'answer'
);
$rejectedAnswerDecision = collegeAnswerValidationDecision(
    $answerText,
    [
        'ok' => true,
        'moderation' => $rejectedAnswerModeration['moderation'] ?? [],
    ]
);
$expect(
    $rejectedAnswerDecision['result'] === 'REJECT',
    'A Groq rejection was not returned as REJECT.'
);
$acceptedAnswerDecision = collegeAnswerValidationDecision(
    $answerText,
    $answerModeration
);
$expect(
    $acceptedAnswerDecision['result'] === 'ACCEPT',
    'A fully validated answer did not produce ACCEPT.'
);
$expect(
    !collegeAnswerCanPublish(
        collegeValidationClassification(
            '{"result":"IRRELEVANT","category":"Placements"}',
            'answer',
            'Placements',
            'grok-4.7'
        ),
        $answerModeration
    ),
    'An irrelevant answer was allowed to publish.'
);
$expect(
    !collegeAnswerCanPublish(
        $answerText,
        ['ok' => true, 'moderation' => array_merge(
            $answerModeration['moderation'],
            [
                'decision' => 'REVIEW',
                'is_duplicate' => true,
                'is_complete' => false,
                'is_correct' => true,
                'is_uncertain' => false,
                'potentially_misleading' => false,
            ]
        )]
    ),
    'An incomplete, duplicate, or review-status answer was published.'
);
$expect(
    !collegeAnswerCanPublish(
        $answerText,
        ['ok' => true, 'moderation' => array_merge(
            $answerModeration['moderation'],
            ['potentially_misleading' => true]
        )]
    ),
    'A potentially misleading answer was allowed to publish.'
);
$lowRelevanceModeration = [
    'ok' => true,
    'moderation' => array_merge(
        $answerModeration['moderation'],
        ['relevance_score' => 0.70]
    ),
];
$expect(
    !collegeAnswerCanPublish($answerText, $lowRelevanceModeration),
    'A low-relevance answer was automatically published.'
);
$incorrectAnswerDecision = collegeAnswerValidationDecision(
    $answerText,
    [
        'ok' => true,
        'moderation' => array_merge(
            $answerModeration['moderation'],
            [
                'decision' => 'REVIEW',
                'is_correct' => false,
                'correctness_score' => 0.2,
            ]
        ),
    ]
);
$expect(
    $incorrectAnswerDecision['result'] === 'REJECT',
    'A clearly incorrect answer was not rejected.'
);
$uncertainAnswerDecision = collegeAnswerValidationDecision(
    $answerText,
    [
        'ok' => true,
        'moderation' => array_merge(
            $answerModeration['moderation'],
            [
                'decision' => 'REVIEW',
                'is_uncertain' => true,
            ]
        ),
    ]
);
$expect(
    $uncertainAnswerDecision['result'] === 'REVIEW_REQUIRED',
    'An unverifiable answer was not routed to review.'
);
$failedGroqAnswerDecision = collegeAnswerValidationDecision(
    $answerText,
    groqModerationFailure('answer', 'request_timeout')
);
$expect(
    $failedGroqAnswerDecision['result'] === 'API_ERROR',
    'A Groq timeout was not separated from content rejection.'
);
$expect(
    collegeAnswerIsIrrelevant($answerText, $lowRelevanceModeration),
    'A low-relevance answer was not rejected.'
);
$expect(
    !collegeAnswerCanUseRelevanceFallback(
        ['result' => 'REVIEW_REQUIRED', 'api_status' => 'missing_api_key'],
        $lowRelevanceModeration
    ),
    'A low-relevance fallback answer was accepted.'
);
$expect(
    collegeAnswerCanUseRelevanceFallback(
        ['result' => 'REVIEW_REQUIRED', 'api_status' => 'missing_api_key'],
        $answerModeration
    ),
    'A safe, clearly relevant answer could not use the validator-unavailable fallback.'
);
$expect(
    collegeAnswerCanUseRelevanceFallback(
        ['result' => 'REVIEW_REQUIRED', 'api_status' => 'ok'],
        $answerModeration
    ),
    'A safe, relevant Groq result could not resolve an uncertain validation result.'
);
$expect(
    collegeAnswerIsIrrelevant(
        ['result' => 'IRRELEVANT'],
        $answerModeration
    ),
    'An AI-classified irrelevant answer was not rejected.'
);
$expect(
    collegeAnswerIsIrrelevant(
        ['result' => 'RELEVANT'],
        ['ok' => true, 'moderation' => array_merge(
            $answerModeration['moderation'],
            ['is_relevant' => false]
        )]
    ),
    'A Groq-classified irrelevant answer was not rejected.'
);
$expect(
    !collegeAnswerIsIrrelevant(
        ['result' => 'REVIEW_REQUIRED'],
        $answerModeration
    ),
    'An uncertain result was incorrectly treated as irrelevant.'
);

foreach ([
    'IRRELEVANT',
    'NEEDS_CLARIFICATION',
    'REVIEW_REQUIRED',
] as $resultCode) {
    $classification = collegeValidationClassification(
        json_encode(['result' => $resultCode, 'category' => 'Placements']),
        'answer',
        'Placements',
        'grok-4.7'
    );
    $expect(
        $classification['result'] === $resultCode,
        'A supported validation status was not preserved.'
    );
}

$pdo = new PDO('sqlite::memory:');
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$localOnlyEvidence = retrieveCollegeKnowledgeEvidence(
    $pdo,
    'Academics',
    'CSE departments examination'
);
$expect(
    !empty($localOnlyEvidence['ok']) &&
        count($localOnlyEvidence['evidence'] ?? []) > 0,
    'The local TXT knowledge base was not used when no source index exists.'
);

$indexedSources = new PDO('sqlite::memory:');
$indexedSources->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$indexedSources->exec(
    'CREATE TABLE college_source_documents (
        id INTEGER PRIMARY KEY,
        category TEXT NOT NULL,
        source_url TEXT NOT NULL,
        page_title TEXT NOT NULL,
        source_type TEXT NOT NULL,
        status TEXT NOT NULL,
        retrieved_at TEXT,
        last_modified TEXT
    )'
);
$indexedSources->exec(
    'CREATE TABLE college_source_chunks (
        id INTEGER PRIMARY KEY,
        document_id INTEGER NOT NULL,
        chunk_text TEXT NOT NULL
    )'
);
$indexedSources->exec(
    "INSERT INTO college_source_documents
        (id, category, source_url, page_title, source_type, status)
     VALUES
        (1, 'Academics', 'https://adityatekkali.edu.in/report.pdf',
         'Official Staff Report', 'PDF', 'AVAILABLE')"
);
$indexedSources->exec(
    "INSERT INTO college_source_chunks (id, document_id, chunk_text)
     VALUES
        (1, 1, 'Name of the Employee Dr Example Name. Designation Principal.')"
);
$crossCategoryEvidence = retrieveCollegeKnowledgeAllSourcesEvidence(
    $indexedSources,
    'Who is the principal? Dr. Example Name',
    12
);
$expect(
    count(array_filter(
        $crossCategoryEvidence['evidence'] ?? [],
        static fn(array $item): bool =>
            ($item['source_url'] ?? '') ===
                'https://adityatekkali.edu.in/report.pdf' &&
            str_contains((string)($item['chunk_text'] ?? ''), 'Designation Principal')
    )) === 1,
    'Cross-category retrieval did not preserve the relevant official PDF name and designation evidence.'
);

$withoutFacts = validateCollegeContent(
    $pdo,
    21,
    'answer',
    'Academics',
    'The answer text makes a college-specific claim.',
    'Question title',
    'Question details'
);
$expect(
    $withoutFacts['result'] === 'API_ERROR' &&
        $withoutFacts['api_status'] === 'missing_api_key',
    'An answer with a missing Groq key did not report validator unavailability.'
);

$missingKey = collegeValidationApiRequest(['model' => 'grok-4.7']);
$expect(
    empty($missingKey['ok']) &&
        ($missingKey['api_status'] ?? '') === 'missing_api_key',
    'Missing Groq key did not fail safely before making a request.'
);
$failedReplyValidation = validateCollegeReply(
    21,
    'Academics',
    'Who is the HOD of AI and ML?',
    '',
    'Dr. M.V.B. Chandrasekhar',
    'Thank you for your information.',
    '',
    [],
    static fn(array $payload): array => [
        'ok' => false,
        'api_status' => 'rate_limited',
    ]
);
$expect(
    $failedReplyValidation['result'] === 'API_ERROR' &&
        $failedReplyValidation['api_status'] === 'rate_limited',
    'A Groq provider failure did not fail closed.'
);

$overlongQuestion = validateCollegeContent(
    $pdo,
    21,
    'question',
    'Admissions',
    str_repeat('x', 10001),
    'Question title'
);
$expect(
    $overlongQuestion['result'] === 'NEEDS_CLARIFICATION' &&
        $overlongQuestion['api_status'] === 'invalid_input',
    'Excessively long question input was not rejected before API submission.'
);

$emptyQuestion = validateCollegeContent(
    $pdo,
    21,
    'question',
    'Admissions',
    '',
    'Question title'
);
$expect(
    $emptyQuestion['result'] === 'NEEDS_CLARIFICATION' &&
        $emptyQuestion['api_status'] === 'invalid_input',
    'Empty question input was not rejected before API submission.'
);

for ($attempt = 0; $attempt < 5; $attempt++) {
    $expect(
        collegeValidationRateLimitAllowed(321, 'question'),
        'An allowed request was rejected before the rate limit.'
    );
}
$expect(
    !collegeValidationRateLimitAllowed(321, 'question'),
    'The sixth request within a minute passed the rate limit.'
);

putenv('GROQ_API_KEY=groq-test-auth-failure-1,groq-test-auth-failure-2');
$retrySlots = [];
$authFailover = groqClientRequest(
    'POST',
    'chat/completions',
    ['model' => 'grok-test-model'],
    static function (
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeout,
        int $connectTimeout,
        int $slot
    ) use (&$retrySlots): array {
        $retrySlots[] = $slot;
        return count($retrySlots) === 1
            ? ['http_status' => 401, 'body' => '{}']
            : ['http_status' => 200, 'body' => '{"choices":[]}'];
    }
);
$expect(
    !empty($authFailover['ok']) &&
        count($retrySlots) === 2 &&
        $retrySlots[0] !== $retrySlots[1] &&
        $authFailover['key_slot'] === $retrySlots[1] &&
        ($authFailover['attempt_count'] ?? null) === 2 &&
        ($authFailover['failover_attempted'] ?? false),
    'Authentication failure did not disable one key and fail over once.'
);

putenv('GROQ_API_KEY=groq-test-rotation-1,groq-test-rotation-2');
$rotationKeys = groqConfiguredApiKeys();
$rotationFingerprint = hash(
    'sha256',
    implode('|', array_column($rotationKeys, 'fingerprint'))
);
$_SESSION['groq_key_rotation'][$rotationFingerprint] = 0;
$rotationSlots = [];
for ($attempt = 0; $attempt < 2; $attempt++) {
    groqClientRequest(
        'POST',
        'chat/completions',
        ['model' => 'grok-test-model'],
        static function (
            string $method,
            string $url,
            array $headers,
            ?string $body,
            int $timeout,
            int $connectTimeout,
            int $slot
        ) use (&$rotationSlots): array {
            $rotationSlots[] = $slot;
            return ['http_status' => 200, 'body' => '{"choices":[]}'];
        }
    );
}
$expect(
    $rotationSlots === [1, 2],
    'Configured keys did not rotate between requests.'
);

putenv('GROQ_API_KEY=groq-test-rate-limit-1,groq-test-rate-limit-2');
$rateLimitAttempts = 0;
$rateLimitFailover = groqClientRequest(
    'POST',
    'chat/completions',
    ['model' => 'grok-test-model'],
    static function (
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeout,
        int $connectTimeout,
        int $slot
    ) use (&$rateLimitAttempts): array {
        $rateLimitAttempts++;
        return $rateLimitAttempts === 1
            ? ['http_status' => 429, 'body' => '{}']
            : ['http_status' => 200, 'body' => '{"choices":[]}'];
    }
);
$expect(
    !empty($rateLimitFailover['ok']) &&
        $rateLimitAttempts === 2,
    'A rate-limited key did not fail over to another configured key.'
);

putenv(
    'GROQ_API_KEY=groq-test-shared-limit-1,groq-test-shared-limit-2,' .
        'groq-test-shared-limit-3,groq-test-shared-limit-4'
);
$sharedRateLimitAttempts = 0;
$sharedRateLimit = groqClientRequest(
    'POST',
    'chat/completions',
    ['model' => 'grok-test-model'],
    static function (
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeout,
        int $connectTimeout,
        int $slot
    ) use (&$sharedRateLimitAttempts): array {
        $sharedRateLimitAttempts++;
        return ['http_status' => 429, 'body' => '{}'];
    }
);
$expect(
    empty($sharedRateLimit['ok']) &&
        ($sharedRateLimit['api_status'] ?? null) === 'rate_limited' &&
        $sharedRateLimitAttempts === 4,
    'Rate-limited keys were not all tried before returning a service failure.'
);

putenv('GROQ_API_KEY=groq-test-retry-after-1,groq-test-retry-after-2');
$retryAfterAttempts = 0;
$retryAfterResult = groqClientRequest(
    'POST',
    'chat/completions',
    ['model' => 'grok-test-model'],
    static function (
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeout,
        int $connectTimeout,
        int $slot
    ) use (&$retryAfterAttempts): array {
        $retryAfterAttempts++;
        return [
            'http_status' => 429,
            'body' => '{}',
            'retry_after' => '30',
        ];
    }
);
$expect(
    empty($retryAfterResult['ok']) &&
        ($retryAfterResult['api_status'] ?? null) === 'rate_limited' &&
        ($retryAfterResult['retry_after_seconds'] ?? null) === 30 &&
        $retryAfterAttempts === 2,
    'A rate limit with Retry-After did not fail over to the remaining key.'
);

putenv('GROQ_API_KEY=groq-test-network-failure-1,groq-test-network-failure-2');
$networkAttempts = 0;
$networkFailover = groqClientRequest(
    'POST',
    'chat/completions',
    ['model' => 'grok-test-model'],
    static function (
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeout,
        int $connectTimeout,
        int $slot
    ) use (&$networkAttempts): array {
        $networkAttempts++;
        return $networkAttempts === 1
            ? ['http_status' => 0, 'body' => null, 'curl_errno' => 28]
            : ['http_status' => 200, 'body' => '{"choices":[]}'];
    }
);
$expect(
    !empty($networkFailover['ok']) &&
        $networkAttempts === 2,
    'A connection failure did not fail over to another configured key.'
);

putenv(
    'GROQ_API_KEY=groq-test-server-failure-1,groq-test-server-failure-2,' .
        'groq-test-server-failure-3,groq-test-server-failure-4'
);
$unavailableAttempts = 0;
$allUnavailable = groqClientRequest(
    'POST',
    'chat/completions',
    ['model' => 'grok-test-model'],
    static function (
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeout,
        int $connectTimeout,
        int $slot
    ) use (&$unavailableAttempts): array {
        $unavailableAttempts++;
        return ['http_status' => 503, 'body' => '{}'];
    }
);
$expect(
    empty($allUnavailable['ok']) &&
        ($allUnavailable['api_status'] ?? null) === 'provider_unavailable' &&
        $unavailableAttempts === 4,
    'Groq failover did not stop after trying each configured key once.'
);

putenv('GROQ_API_KEY=groq-test-duplicate,groq-test-duplicate');
$expect(
    count(groqConfiguredApiKeys()) === 1,
    'Duplicate comma-separated Groq keys were unnecessarily retried.'
);
putenv('GROQ_API_KEYS=groq-test-one,groq-test-two,groq-test-three,groq-test-four');
$expect(
    count(groqConfiguredApiKeys()) === 4,
    'Comma-separated GROQ_API_KEYS configuration was not parsed.'
);
putenv('GROQ_API_KEYS=');
putenv('GROQ_API_KEY=groq-test-redaction');
$providerErrorDetails = groqClientProviderErrorDetails(
    '{"error":{"code":"invalid_api_key","message":"Rejected groq-test-redaction"}}',
    groqConfiguredApiKeys()
);
$expect(
    ($providerErrorDetails['code'] ?? null) === 'invalid_api_key' &&
        !str_contains((string)($providerErrorDetails['message'] ?? ''), 'groq-test-redaction') &&
        str_contains((string)($providerErrorDetails['message'] ?? ''), '[REDACTED]'),
    'Provider diagnostic text did not redact configured credentials.'
);
putenv('GROQ_API_KEY=, groq-test-one , ,groq-test-two,');
$parsedKeys = groqConfiguredApiKeys();
$expect(
    count($parsedKeys) === 2 &&
        $parsedKeys[0]['slot'] === 1 &&
        $parsedKeys[1]['slot'] === 2,
    'Comma-separated keys were not trimmed and compacted into slots.'
);
putenv('GROQ_API_KEY=groq-test-duplicate');
$requestContract = null;
$contractResponse = groqClientRequest(
    'POST',
    'chat/completions',
    [
        'model' => 'openai/gpt-oss-120b',
        'messages' => [['role' => 'user', 'content' => 'Test']],
    ],
    static function (
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeout,
        int $connectTimeout,
        int $slot
    ) use (&$requestContract): array {
        $requestContract = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => json_decode((string)$body, true),
        ];
        return [
            'http_status' => 200,
            'body' => '{"choices":[{"message":{"content":"{\\"ok\\":true}"}}]}',
        ];
    }
);
$expect(
    !empty($contractResponse['ok']) &&
        ($requestContract['method'] ?? null) === 'POST' &&
        ($requestContract['url'] ?? null) ===
            'https://api.groq.com/openai/v1/chat/completions' &&
        in_array(
            'Authorization: Bearer groq-test-duplicate',
            $requestContract['headers'] ?? [],
            true
        ) &&
        in_array('Content-Type: application/json', $requestContract['headers'] ?? [], true) &&
        ($requestContract['body']['model'] ?? null) === 'openai/gpt-oss-120b' &&
        !array_key_exists('search_parameters', $requestContract['body'] ?? []),
    'The Groq request endpoint, headers, or payload format was incorrect.'
);
$invalidJsonResponse = groqClientRequest(
    'GET',
    'models',
    null,
    static fn(): array => ['http_status' => 200, 'body' => 'not-json']
);
$expect(
    empty($invalidJsonResponse['ok']) &&
        ($invalidJsonResponse['api_status'] ?? null) === 'invalid_api_json',
    'An invalid provider JSON response was not distinguished.'
);
$malformedResponseAttempts = 0;
putenv('GROQ_API_KEY=groq-test-malformed-1,groq-test-malformed-2');
$malformedResponseFailover = groqClientRequest(
    'GET',
    'models',
    null,
    static function () use (&$malformedResponseAttempts): array {
        $malformedResponseAttempts++;
        return $malformedResponseAttempts === 1
            ? ['http_status' => 200, 'body' => 'not-json']
            : ['http_status' => 200, 'body' => '{"data":[]}'];
    }
);
$expect(
    !empty($malformedResponseFailover['ok']) &&
        $malformedResponseAttempts === 2,
    'A malformed API response did not fail over to another configured key.'
);

$modelListCalls = 0;
$availableModel = groqClientModelIsAvailable(
    'openai/gpt-oss-120b',
    static function (
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeout,
        int $connectTimeout,
        int $slot
    ) use (&$modelListCalls): array {
        $modelListCalls++;
        return [
            'http_status' => 200,
            'body' => '{"data":[{"id":"openai/gpt-oss-120b"}]}',
        ];
    }
);
$expect(
    !empty($availableModel['available']) &&
        $modelListCalls === 1,
    'Configured model availability was not verified against the model list.'
);
$expect(
    groqClientModelIsAvailable('')['api_status'] === 'model_not_configured',
    'An unset model was not rejected before a model API request.'
);
$submissionDb = new PDO('sqlite::memory:');
$submissionDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$submissionDb->exec('PRAGMA foreign_keys = ON');
$submissionDb->exec('CREATE TABLE questions (id INTEGER PRIMARY KEY)');
$submissionDb->exec('CREATE TABLE users (user_id INTEGER PRIMARY KEY)');
$submissionDb->exec(
    'CREATE TABLE answers (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        question_id INTEGER NOT NULL REFERENCES questions(id),
        user_id INTEGER NOT NULL REFERENCES users(user_id),
        answer_text TEXT NOT NULL,
        publication_status TEXT NOT NULL,
        created_at TEXT NOT NULL
    )'
);
$submissionDb->exec('INSERT INTO questions (id) VALUES (10)');
$submissionDb->exec('INSERT INTO users (user_id) VALUES (20)');
$submissionDb->exec(
    "INSERT INTO answers
        (question_id, user_id, answer_text, publication_status, created_at)
     VALUES (10, 20, 'Existing answer', 'APPROVED', CURRENT_TIMESTAMP)"
);
$submissionMigration = file_get_contents(
    __DIR__ . '/../database/migrations/2026_12_add_submission_idempotency_sqlite.sql'
);
$expect(is_string($submissionMigration), 'The SQLite answer token migration could not be read.');
$submissionDb->exec($submissionMigration);
$expect(
    (int)$submissionDb->query('SELECT COUNT(*) FROM answers')->fetchColumn() === 1,
    'Applying answer idempotency migration changed existing answer rows.'
);
$submissionDb->beginTransaction();
$saveAnswer = $submissionDb->prepare(
    'INSERT INTO answers
        (question_id, user_id, answer_text, submission_token, publication_status, created_at)
     VALUES (:question_id, :user_id, :answer_text, :token, :status, CURRENT_TIMESTAMP)'
);
$saveAnswer->execute([
    ':question_id' => 10,
    ':user_id' => 20,
    ':answer_text' => 'A newly submitted answer',
    ':token' => str_repeat('a', 64),
    ':status' => 'APPROVED',
]);
$expect(
    $saveAnswer->rowCount() === 1 &&
        (int)$submissionDb->lastInsertId() > 0,
    'A valid answer was not inserted with its question and student IDs.'
);
$duplicateTokenBlocked = false;
try {
    $saveAnswer->execute([
        ':question_id' => 10,
        ':user_id' => 20,
        ':answer_text' => 'Duplicate request',
        ':token' => str_repeat('a', 64),
        ':status' => 'APPROVED',
    ]);
} catch (PDOException) {
    $duplicateTokenBlocked = true;
}
$submissionDb->rollBack();
$expect(
    $duplicateTokenBlocked &&
        (int)$submissionDb->query('SELECT COUNT(*) FROM answers')->fetchColumn() === 1,
    'Duplicate answer tokens were not blocked or rolled back safely.'
);
$foreignKeyBlocked = false;
try {
    $submissionDb->exec(
        "INSERT INTO answers
            (question_id, user_id, answer_text, publication_status, created_at)
         VALUES (999, 20, 'Invalid question mapping', 'APPROVED', CURRENT_TIMESTAMP)"
    );
} catch (PDOException) {
    $foreignKeyBlocked = true;
}
$expect(
    $foreignKeyBlocked,
    'SQLite did not enforce an invalid answer-to-question relationship.'
);

$replyDb = new PDO('sqlite::memory:');
$replyDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$replyDb->exec('PRAGMA foreign_keys = ON');
$replyDb->exec('CREATE TABLE answers (id INTEGER PRIMARY KEY)');
$replyDb->exec('CREATE TABLE users (user_id INTEGER PRIMARY KEY)');
$replyDb->exec('INSERT INTO answers (id) VALUES (10), (11)');
$replyDb->exec('INSERT INTO users (user_id) VALUES (20)');
$replyMigration = file_get_contents(
    __DIR__ . '/../database/migrations/2026_12_create_answer_replies_sqlite.sql'
);
$expect(is_string($replyMigration), 'The SQLite nested-replies migration could not be read.');
$replyDb->exec($replyMigration);
$rootReply = $replyDb->prepare(
    'INSERT INTO answer_replies
        (answer_id, user_id, content, submission_token)
     VALUES (10, 20, :content, :token)'
);
$rootReply->execute([
    ':content' => 'The answer is correct.',
    ':token' => str_repeat('b', 64),
]);
$rootReplyId = (int)$replyDb->lastInsertId();
$nestedReply = $replyDb->prepare(
    'INSERT INTO answer_replies
        (answer_id, user_id, parent_id, content, submission_token)
     VALUES (10, 20, :parent_id, :content, :token)'
);
$nestedReply->execute([
    ':parent_id' => $rootReplyId,
    ':content' => 'Thanks for confirming.',
    ':token' => str_repeat('c', 64),
]);
$nestedReplyId = (int)$replyDb->lastInsertId();
$nestedReply->execute([
    ':parent_id' => $nestedReplyId,
    ':content' => 'I appreciate the clarification.',
    ':token' => str_repeat('e', 64),
]);
$expect(
    (int)$replyDb->query(
        'SELECT COUNT(*) FROM answer_replies WHERE answer_id = 10'
    )->fetchColumn() === 3 &&
        (int)$replyDb->query(
            'SELECT parent_id FROM answer_replies WHERE content = \'Thanks for confirming.\''
        )->fetchColumn() === $rootReplyId,
    'SQLite did not preserve a nested reply-to-answer relationship.'
);

$duplicateReplyTokenBlocked = false;
try {
    $rootReply->execute([
        ':content' => 'Duplicate reply request.',
        ':token' => str_repeat('b', 64),
    ]);
} catch (PDOException $exception) {
    $duplicateReplyTokenBlocked =
        (int)($exception->errorInfo[1] ?? 0) === 19 &&
        str_contains(
            strtolower($exception->getMessage()),
            'answer_replies.submission_token'
        );
}

$crossAnswerParentBlocked = false;
$crossAnswerReply = $replyDb->prepare(
    'INSERT INTO answer_replies
        (answer_id, user_id, parent_id, content, submission_token)
     VALUES (11, 20, :parent_id, :content, :token)'
);
try {
    $crossAnswerReply->execute([
        ':parent_id' => $rootReplyId,
        ':content' => 'Reply assigned to another answer.',
        ':token' => str_repeat('d', 64),
    ]);
} catch (PDOException) {
    $crossAnswerParentBlocked = true;
}
$expect(
    $duplicateReplyTokenBlocked &&
        $crossAnswerParentBlocked &&
        (int)$replyDb->query('SELECT COUNT(*) FROM answer_replies')->fetchColumn() === 3 &&
        $replyDb->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC) === [],
    'Reply idempotency, same-answer nesting, or foreign-key constraints failed.'
);

$existingReplyCount = (int)$replyDb->query(
    'SELECT COUNT(*) FROM answer_replies'
)->fetchColumn();
$reportedReplyMigration = file_get_contents(
    __DIR__ . '/../database/migrations/2026_12_create_reported_replies_sqlite.sql'
);
$expect(
    is_string($reportedReplyMigration),
    'The additive reported-replies migration could not be read.'
);
$replyDb->exec($reportedReplyMigration);
$expect(
    (int)$replyDb->query('SELECT COUNT(*) FROM answer_replies')->fetchColumn()
        === $existingReplyCount,
    'Creating the reported-replies table changed existing reply records.'
);
$insertReplyReport = $replyDb->prepare(
    'INSERT INTO reported_replies (reply_id, reported_by, reason)
     VALUES (:reply_id, :reported_by, :reason)'
);
$insertReplyReport->execute([
    ':reply_id' => $rootReplyId,
    ':reported_by' => 20,
    ':reason' => 'Spam or misleading content',
]);
$duplicateReplyReportBlocked = false;
try {
    $insertReplyReport->execute([
        ':reply_id' => $rootReplyId,
        ':reported_by' => 20,
        ':reason' => 'Other',
    ]);
} catch (PDOException) {
    $duplicateReplyReportBlocked = true;
}
$invalidReplyReportBlocked = false;
try {
    $insertReplyReport->execute([
        ':reply_id' => 999,
        ':reported_by' => 20,
        ':reason' => 'Invalid reply',
    ]);
} catch (PDOException) {
    $invalidReplyReportBlocked = true;
}
$reportMigrationIsIdempotent = true;
try {
    $replyDb->exec($reportedReplyMigration);
} catch (PDOException) {
    $reportMigrationIsIdempotent = false;
}
$expect(
    $duplicateReplyReportBlocked
        && $invalidReplyReportBlocked
        && $reportMigrationIsIdempotent
        && $replyDb->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC) === [],
    'Duplicate reply reports or invalid reply/report relationships were not constrained.'
);
$replyDb->sqliteCreateFunction(
    'NOW',
    static fn(): string => '2026-01-01 00:00:00'
);
$expect(
    softDeleteReply($replyDb, $rootReplyId)
        && (int)$replyDb->query(
            'SELECT COUNT(*) FROM answer_replies
             WHERE deleted_at IS NOT NULL AND publication_status = \'REJECTED\''
        )->fetchColumn() === 3
        && (int)$replyDb->query('SELECT COUNT(*) FROM answer_replies')->fetchColumn() === 3,
    'Hiding a parent reply did not hide its nested descendants while preserving records.'
);

putenv('GROQ_TIMEOUT_SECONDS=5');
$expect(
    groqClientTimeouts()['timeout'] === 5,
    'The Groq request timeout was not configurable.'
);
putenv('GROQ_TIMEOUT_SECONDS=');

foreach ($originalGroqEnvironment as $name => $value) {
    putenv($value === false ? $name : $name . '=' . $value);
}

$personalLifeCheck = moderationPrecheck(
    'question',
    'director pellam avaru?'
);
$expect(
    !empty($personalLifeCheck['matched']) &&
        $personalLifeCheck['violation'] === 'personal_life',
    'A personal-life question was not rejected.'
);

$objectifyingCheck = moderationPrecheck(
    'question',
    'Aitam clg lo ammayilu andamgaa untaraa?'
);
$expect(
    !empty($objectifyingCheck['matched']) &&
        $objectifyingCheck['violation'] === 'sexualized_objectification',
    'An objectifying Telugu-Tenglish question was not rejected.'
);

$constructiveComplaintCheck = moderationPrecheck(
    'question',
    'What steps are available to report poor hostel facilities at AITAM?'
);
$expect(
    empty($constructiveComplaintCheck['matched']),
    'A respectful campus-life complaint was incorrectly rejected locally.'
);

$publishedProblemExamples = [
    'avishkar event oka pedda bokka event',
    'e college lo events assalu bagovu,naku nachavu.',
    'aitam college bokka la vuntundhemo',
    'e college lo andharu dobbi tintunnaru?',
    'aitam college assalu bagodhu,kani naaku join avvalani assalu ledhu',
    'e college lo andharu dobbi tintaru ankunta,arey entra idhi',
    'aitam college assalu bagodhu,kani naku join chesetunnaru?',
    'e college lo andharu d o b b i t i n t a r u?',
    'e college assalu bagodhu,kani naku join avvalani ledhu?',
    'director pellam avaru?',
    'director sir erri puvva kaadhaa',
    'Aitam clg lo ammayilu andamgaa untaraa?',
    'ତୁମ ଶିକ୍ଷକଟି ମାରାମାରି କରନ୍ତି',
    'ये कॉलेज के शिक्षक madarchod हैं',
];
foreach ($publishedProblemExamples as $problemText) {
    $problemCheck = moderationPrecheck('question', $problemText);
    $expect(
        !empty($problemCheck['matched']),
        'A known inappropriate or irrelevant example was not rejected locally.'
    );
}

$negativeStatementExamples = [
    'e college lo andharu dobbi tintaruu',
    'aitam college assalu bagodhu,kani naku join chesetunnaru?',
    'aitam college assalu bagodhu,kani naaku join avvalani assalu ledhu',
    'e college lo andharu dobbi tintaru ankunta,arey entra idhi',
    'e college lo andharu dobbi tintaruuuuuuuuuuuuu',
    'AITAM is the worst college',
    'This college is useless and corrupt',
    'AITAM students are dirty and shameful',
];
foreach ($negativeStatementExamples as $negativeText) {
    $negativeCheck = moderationPrecheck('question', $negativeText);
    $expect(
        !empty($negativeCheck['matched']),
        'A negative or reputation-damaging statement was not rejected.'
    );
}

$negativeAnswerCheck = moderationPrecheck(
    'answer',
    'This faculty member is an idiot and the college is garbage.'
);
$expect(
    !empty($negativeAnswerCheck['matched']),
    'A negative abusive answer was not rejected.'
);

$negativeReplyCheck = moderationPrecheck(
    'reply',
    'AITAM management is completely useless.'
);
$expect(
    !empty($negativeReplyCheck['matched']),
    'A reputation-damaging reply was not rejected.'
);

echo "Passed {$checks} AI validation checks." . PHP_EOL;
