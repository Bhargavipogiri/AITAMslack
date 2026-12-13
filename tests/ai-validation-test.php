<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/ai_validation.php';
require_once __DIR__ . '/../includes/ai_helpers.php';

$checks = 0;
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$expect = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }

    $checks++;
};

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
$expect(
    collegeValidationHttpFailureStatus(401) === 'invalid_api_key',
    'Invalid xAI API credentials were not mapped to a safe status.'
);
$expect(
    collegeValidationHttpFailureStatus(429) === 'rate_limited',
    'xAI rate limits were not mapped to a safe status.'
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
    'A matching, approved Groq category was not accepted as an xAI outage fallback.'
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
        ($invalidKnowledgeQuestion['api_status'] ?? '') === 'invalid_model_response',
    'An invalid AI category was not failed closed.'
);

$knowledgeAnswerResponse = [
    'content_type' => 'answer',
    'decision' => 'ACCEPT',
    'category' => 'PLACEMENTS',
    'question_relevant' => true,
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
        )['result'] === 'REJECT',
    'An answer without a supporting official source was accepted.'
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
        )['result'] === 'UNAVAILABLE',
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
    ['Are you sure?', 'CONFIRMATION_REQUEST'],
    ['Can you explain this?', 'CLARIFICATION_REQUEST'],
    ['Is this information correct?', 'CONFIRMATION_REQUEST'],
    ['Where can I find the official details?', 'FOLLOW_UP_QUESTION'],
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
            ($capturedRequest['response_format']['type'] ?? null) === 'json_object' &&
            ($capturedRequest['max_completion_tokens'] ?? null) === 500 &&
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
        'Grok did not receive conversation context or the reply relied on knowledge-base evidence.'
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
    ])['result'] === 'UNAVAILABLE',
    'Unexpected reply-validation output was not failed closed.'
);
$expect(
    collegeReplyValidationClassification(['decision' => 'ACCEPT'])['result'] === 'UNAVAILABLE',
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
    $extraOutput['result'] === 'REVIEW_REQUIRED',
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
    $failedGroqAnswerDecision['result'] === 'REVIEW_REQUIRED',
    'A Groq timeout was not routed to review.'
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
    'A safe, relevant Groq result could not resolve an uncertain xAI result.'
);
$expect(
    collegeAnswerIsIrrelevant(
        ['result' => 'IRRELEVANT'],
        $answerModeration
    ),
    'An xAI-classified irrelevant answer was not rejected.'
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
putenv('XAI_API_KEY=');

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
    $withoutFacts['result'] === 'REVIEW_REQUIRED' &&
        $withoutFacts['api_status'] === 'missing_api_key',
    'An answer with a missing xAI key did not report validator unavailability.'
);

$missingKey = collegeValidationApiRequest(['model' => 'grok-4.7']);
$expect(
    empty($missingKey['ok']) &&
        ($missingKey['api_status'] ?? '') === 'missing_api_key',
    'Missing xAI key did not fail safely before making a request.'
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
    $failedReplyValidation['result'] === 'UNAVAILABLE' &&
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

echo "Passed {$checks} AI validation checks." . PHP_EOL;
