
<?php

require_once __DIR__ . '/includes/ai_helpers.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not found.');
}

$keys = groqConfiguredApiKeys();
$model = groqModerationModel();

if ($keys === []) {
    fwrite(STDOUT, "No Groq API keys are configured.\n");
    exit(1);
}

if ($model === '') {
    fwrite(STDOUT, "GROQ_MODEL is not configured.\n");
    exit(1);
}

foreach ($keys as $entry) {
    $slot = (int)$entry['slot'];
    $modelsResponse = groqClientRequest('GET', 'models', null, null, $slot);

    if (empty($modelsResponse['ok'])) {
        printf(
            "key_slot=%d endpoint=failed status=%s\n",
            $slot,
            (string)($modelsResponse['api_status'] ?? 'request_failed')
        );
        continue;
    }

    $models = $modelsResponse['data']['data'] ?? [];
    $modelAvailable = is_array($models) &&
        count(array_filter(
            $models,
            static fn($item): bool => is_array($item) &&
                ($item['id'] ?? null) === $model
        )) > 0;
    printf(
        "key_slot=%d endpoint=ok http_status=%d model_available=%s\n",
        $slot,
        (int)($modelsResponse['http_status'] ?? 0),
        $modelAvailable ? 'yes' : 'no'
    );

    if (!$modelAvailable) {
        continue;
    }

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
        $slot
    );
    if (empty($completion['ok'])) {
        printf(
            "key_slot=%d completion=failed status=%s\n",
            $slot,
            (string)($completion['api_status'] ?? 'request_failed')
        );
        continue;
    }

    $content = $completion['data']['choices'][0]['message']['content'] ?? null;
    $decodedContent = is_string($content) ? json_decode($content, true) : null;
    printf(
        "key_slot=%d completion=ok http_status=%d response_json=%s\n",
        $slot,
        (int)($completion['http_status'] ?? 0),
        is_array($decodedContent) && ($decodedContent['ok'] ?? null) === true
            ? 'valid'
            : 'invalid'
    );
}
