<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/ai_validation.php';
require_once __DIR__ . '/../includes/ai_helpers.php';
require_once __DIR__ . '/../includes/user-points.php';

if (!is_string(getenv('GROQ_MODEL')) || trim((string)getenv('GROQ_MODEL')) === '') {
    putenv('GROQ_MODEL=grok-test-model');
}

$checks = 0;
$originalGroqEnvironment = [];
foreach ([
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
            'answer',
            'https://www.adityatekkali.edu.in/'
        )['ok'] &&
        moderationBasicQualityCheck(
            'reply',
            'Thank you.'
        )['ok'],
    'Meaningful questions, official URLs, and conversational replies were rejected by local quality checks.'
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
    'question_relevant' => true,
    'is_meaningful' => true,
    'is_spam' => false,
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
    'answer_relevant' => true,
    'factually_supported' => true,
    'is_meaningful' => true,
    'is_complete' => true,
    'is_spam' => false,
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
    'Placements'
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
    )['result'] === 'REJECT',
    'An unsupported college-specific answer was not rejected.'
);
$inconsistentUnsupportedAnswer = validateKnowledgeBaseModerationResponse(
    array_merge(
        $knowledgeAnswerResponse,
        [
            'factually_supported' => false,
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
    )['result'] === 'REJECT',
    'An unsupported factual claim was accepted when the model decision was inconsistent.'
);
$invalidKnowledgeAnswer = validateKnowledgeBaseModerationResponse(
    array_diff_key($knowledgeAnswerResponse, ['factually_supported' => true]),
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
        )['result'] === 'REJECT',
    'An answer classified under a different category was not rejected.'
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
    ['Thank you for your information.', 'ACKNOWLEDGEMENT'],
    ['Thanks for explaining.', 'ACKNOWLEDGEMENT'],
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
            !array_key_exists('retrieved_official_evidence', $requestInput),
        'The validation request lost conversation context or its knowledge-base evidence.'
    );
}

$rejectedReplyExamples = [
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
    ])['result'] === 'API_ERROR',
    'Unexpected reply-validation output was not failed closed.'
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
        $sharedRateLimitAttempts === 2,
    'A shared rate limit triggered unnecessary key retries.'
);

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
        $retryAfterAttempts === 1,
    'A positive Retry-After header did not prevent an immediate key retry.'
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
putenv('GROQ_TIMEOUT_SECONDS=5');
$expect(
    groqClientTimeouts()['timeout'] === 5,
    'The Groq request timeout was not configurable.'
);
putenv('GROQ_TIMEOUT_SECONDS=');

foreach ($originalGroqEnvironment as $name => $value) {
    putenv($value === false ? $name : $name . '=' . $value);
}

echo "Passed {$checks} AI validation checks." . PHP_EOL;
