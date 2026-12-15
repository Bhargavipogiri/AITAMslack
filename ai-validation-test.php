<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not found.');
}

require_once __DIR__ . '/includes/ai_helpers.php';

function groqDiagnosticPrintResult(
    int $slot,
    string $phase,
    array $result,
    array $keys
): bool {
    $providerError = is_array($result['provider_error'] ?? null)
        ? $result['provider_error']
        : [];
    $errorCode = groqClientSanitizeDiagnosticText(
        (string)($providerError['code'] ?? ''),
        $keys
    );
    $errorMessage = groqClientSanitizeDiagnosticText(
        (string)($providerError['message'] ?? ''),
        $keys
    );
    $messageJson = json_encode(
        $errorMessage,
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    $ok = !empty($result['ok']);

    printf(
        "key_slot=%d phase=%s status=%s http_status=%d duration_ms=%d " .
            "attempts=%d failover_attempted=%s error_code=%s error_message=%s\n",
        $slot,
        $phase,
        (string)($result['api_status'] ?? 'request_failed'),
        (int)($result['http_status'] ?? 0),
        (int)($result['request_duration_ms'] ?? 0),
        (int)($result['attempt_count'] ?? 0),
        !empty($result['failover_attempted']) ? 'yes' : 'no',
        $errorCode === '' ? '-' : $errorCode,
        is_string($messageJson) ? $messageJson : '""'
    );

    return $ok;
}

$keys = groqConfiguredApiKeys();
$model = groqModerationModel();
printf("configured_unique_keys=%d\n", count($keys));
printf("configured_model=%s\n", $model === '' ? 'missing' : $model);

if ($keys === []) {
    fwrite(STDOUT, "final_status=missing_api_key\n");
    exit(1);
}
if ($model === '') {
    fwrite(STDOUT, "final_status=model_not_configured\n");
    exit(1);
}

$allPassed = true;
foreach ($keys as $entry) {
    $slot = (int)$entry['slot'];
    $modelsResponse = groqClientRequest(
        'GET',
        'models',
        null,
        null,
        $slot,
        null,
        true
    );
    $modelListPassed = groqDiagnosticPrintResult(
        $slot,
        'models',
        $modelsResponse,
        $keys
    );
    if (!$modelListPassed) {
        $allPassed = false;
        continue;
    }

    $availableModels = $modelsResponse['data']['data'] ?? null;
    if (!is_array($availableModels)) {
        printf("key_slot=%d model_list=invalid_response\n", $slot);
        $allPassed = false;
        continue;
    }

    $modelAvailable = false;
    foreach ($availableModels as $availableModel) {
        if (is_array($availableModel) && ($availableModel['id'] ?? null) === $model) {
            $modelAvailable = true;
            break;
        }
    }
    printf(
        "key_slot=%d configured_model_available=%s\n",
        $slot,
        $modelAvailable ? 'yes' : 'no'
    );

    $completion = groqClientRequest(
        'POST',
        'chat/completions',
        [
            'model' => $model,
            'messages' => [
                [
                    'role' => 'system',
                    'content' => 'Return exactly one JSON object with the key "ok" set to true.',
                ],
                ['role' => 'user', 'content' => 'Connectivity check.'],
            ],
            'response_format' => ['type' => 'json_object'],
            'max_completion_tokens' => 64,
            'n' => 1,
            'stream' => false,
            'temperature' => 0,
        ],
        null,
        $slot,
        null,
        true
    );
    $completionPassed = groqDiagnosticPrintResult(
        $slot,
        'chat_completions',
        $completion,
        $keys
    );
    $content = $completion['data']['choices'][0]['message']['content'] ?? null;
    $decodedContent = is_string($content) ? json_decode($content, true) : null;
    $jsonResponseValid = is_array($decodedContent) &&
        ($decodedContent['ok'] ?? null) === true;
    printf(
        "key_slot=%d completion_json_valid=%s\n",
        $slot,
        $jsonResponseValid ? 'yes' : 'no'
    );

    if (!$modelAvailable || !$completionPassed || !$jsonResponseValid) {
        $allPassed = false;
    }
}

printf("final_status=%s\n", $allPassed ? 'all_tested_keys_passed' : 'one_or_more_checks_failed');
exit($allPassed ? 0 : 1);
