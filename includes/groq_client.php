<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/ai.php';

function groqConfiguredApiKeys(): array
{
    $keys = [];
    $seen = [];
    $configuredValue = getenv('GROQ_API_KEYS');
    if (!is_string($configuredValue) || trim($configuredValue) === '') {
        $configuredValue = getenv('GROQ_API_KEY');
    }
    if (!is_string($configuredValue) || trim($configuredValue) === '') {
        $configuredValue = getenv('AI_API_KEYS');
    }
    if (!is_string($configuredValue) || trim($configuredValue) === '') {
        return [];
    }

    $configuredValue = trim((string)$configuredValue);
    if (str_starts_with($configuredValue, '[')) {
        $configuredValue = substr($configuredValue, 1);
    }
    $configuredValue = rtrim(trim($configuredValue), "];,\r\n");

    foreach (preg_split('/[,\r\n]+/', $configuredValue) ?: [] as $key) {
        $key = trim((string)$key);
        $key = trim($key, " \t\n\r\0\x0B\"'");
        $key = rtrim($key, ';');
        $key = trim($key);
        if ($key === '') {
            continue;
        }

        $fingerprint = hash('sha256', $key);
        if (isset($seen[$fingerprint])) {
            continue;
        }

        $seen[$fingerprint] = true;
        $keys[] = [
            'slot' => count($keys) + 1,
            'key' => $key,
            'fingerprint' => $fingerprint,
        ];
    }

    if (count($keys) > 4) {
        error_log('GROQ configuration has more than four distinct keys; using the first four.');
        $keys = array_slice($keys, 0, 4);
    }

    return $keys;
}

function groqDisabledKeyMarkerPath(int $slot, string $fingerprint): string
{
    $name = 'aitamslack-groq-disabled-' .
        hash('sha256', $slot . ':' . $fingerprint) .
        '.marker';

    return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) .
        DIRECTORY_SEPARATOR . $name;
}

function groqProviderCooldownMarkerPath(): string
{
    return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) .
        DIRECTORY_SEPARATOR . 'aitamslack-groq-provider-cooldown.marker';
}

function groqProviderCooldownSecondsRemaining(): int
{
    $path = groqProviderCooldownMarkerPath();
    if (!is_file($path)) {
        return 0;
    }

    $until = filter_var(
        file_get_contents($path),
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    if ($until === false) {
        @unlink($path);
        return 0;
    }

    $remaining = (int)$until - time();
    if ($remaining <= 0) {
        @unlink($path);
        return 0;
    }

    return $remaining;
}

function groqSetProviderCooldown(int $seconds): void
{
    $seconds = max(30, min(3600, $seconds));
    $until = time() + $seconds;
    @file_put_contents(
        groqProviderCooldownMarkerPath(),
        (string)$until,
        LOCK_EX
    );
}

function groqKeyIsDisabled(
    int $slot,
    string $fingerprint,
    bool $persistent = true
): bool {
    $cacheKey = 'aitam_groq_invalid_key_' . $slot . '_' . $fingerprint;
    if (
        isset($GLOBALS['groq_disabled_key_fingerprints'][$cacheKey]) ||
        session_status() === PHP_SESSION_ACTIVE &&
            isset($_SESSION['groq_disabled_key_fingerprints'][$cacheKey])
    ) {
        return true;
    }

    if (function_exists('apcu_enabled') && apcu_enabled()) {
        $disabled = apcu_fetch($cacheKey, $found);
        if ($found && $disabled === true) {
            $GLOBALS['groq_disabled_key_fingerprints'][$cacheKey] = true;
            return true;
        }
    }

    return $persistent && is_file(groqDisabledKeyMarkerPath($slot, $fingerprint));
}

function groqDisableKey(
    int $slot,
    string $fingerprint,
    bool $persistent = true
): void {
    $cacheKey = 'aitam_groq_invalid_key_' . $slot . '_' . $fingerprint;
    $GLOBALS['groq_disabled_key_fingerprints'][$cacheKey] = true;
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['groq_disabled_key_fingerprints'][$cacheKey] = true;
    }

    if (function_exists('apcu_enabled') && apcu_enabled()) {
        apcu_store($cacheKey, true);
    }
    if (
        $persistent &&
        file_put_contents(
            groqDisabledKeyMarkerPath($slot, $fingerprint),
            'disabled',
            LOCK_EX
        ) === false
    ) {
        error_log('GROQ API key state could not be persisted: slot=' . $slot);
    }
}

function groqClientTimeouts(): array
{
    $timeout = filter_var(
        getenv('GROQ_TIMEOUT_SECONDS'),
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 5, 'max_range' => 60]]
    );
    $connectTimeout = filter_var(
        getenv('GROQ_CONNECT_TIMEOUT_SECONDS'),
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 2, 'max_range' => 15]]
    );

    return [
        'timeout' => $timeout === false ? 12 : $timeout,
        'connect_timeout' => $connectTimeout === false ? 5 : $connectTimeout,
    ];
}

function groqClientHttpRequest(
    string $method,
    string $url,
    array $headers,
    ?string $body,
    int $timeout,
    int $connectTimeout
): array {
    if (!function_exists('curl_init')) {
        return groqClientStreamHttpRequest(
            $method,
            $url,
            $headers,
            $body,
            $timeout
        );
    }

    $handle = curl_init($url);
    if ($handle === false) {
        return [
            'http_status' => 0,
            'body' => null,
            'curl_errno' => 0,
            'retry_after' => null,
        ];
    }

    $retryAfter = null;
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => $connectTimeout,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_MAXFILESIZE => 2097152,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $headerLine) use (&$retryAfter): int {
            if (stripos($headerLine, 'Retry-After:') === 0) {
                $retryAfter = trim(substr($headerLine, strlen('Retry-After:')));
            }

            return strlen($headerLine);
        },
    ];
    if ($method === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($handle, $options);

    $responseBody = curl_exec($handle);
    $httpStatus = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $curlError = curl_errno($handle);
    curl_close($handle);

    return [
        'http_status' => $httpStatus,
        'body' => is_string($responseBody) ? $responseBody : null,
        'curl_errno' => $curlError,
        'retry_after' => $retryAfter,
    ];
}

function groqClientStreamHttpRequest(
    string $method,
    string $url,
    array $headers,
    ?string $body,
    int $timeout
): array {
    $httpOptions = [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'timeout' => max(1, $timeout),
        'ignore_errors' => true,
        'follow_location' => 0,
        'max_redirects' => 0,
        'protocol_version' => 1.1,
    ];
    if ($body !== null) {
        $httpOptions['content'] = $body;
    }

    $sslOptions = [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'allow_self_signed' => false,
    ];
    $caFile = trim((string)ini_get('openssl.cafile'));
    if ($caFile !== '' && is_readable($caFile)) {
        $sslOptions['cafile'] = $caFile;
    }

    $context = stream_context_create([
        'http' => $httpOptions,
        'ssl' => $sslOptions,
    ]);

    $warning = '';
    set_error_handler(
        static function (int $severity, string $message) use (&$warning): bool {
            if ($warning === '') {
                $warning = $message;
            }
            return true;
        }
    );
    try {
        $responseBody = file_get_contents($url, false, $context);
    } finally {
        restore_error_handler();
    }

    $responseHeaders = isset($http_response_header) && is_array($http_response_header)
        ? $http_response_header
        : [];
    $httpStatus = 0;
    $retryAfter = null;
    foreach ($responseHeaders as $headerLine) {
        if ($httpStatus === 0 && preg_match(
            '~^HTTP/\S+\s+(\d{3})\b~i',
            $headerLine,
            $statusMatch
        )) {
            $httpStatus = (int)$statusMatch[1];
        }
        if (stripos($headerLine, 'Retry-After:') === 0) {
            $retryAfter = trim(substr($headerLine, strlen('Retry-After:')));
        }
    }

    $timedOut = preg_match('/timed?\s*out|timeout/i', $warning) === 1;
    return [
        'http_status' => $httpStatus,
        'body' => is_string($responseBody) ? $responseBody : null,
        'curl_errno' => 0,
        'retry_after' => $retryAfter,
        'transport_status' => !is_string($responseBody) || $httpStatus === 0
            ? ($timedOut ? 'timeout' : 'network_error')
            : null,
    ];
}

function groqClientFailureStatus(int $httpStatus): string
{
    return match (true) {
        $httpStatus === 401 => 'invalid_api_key',
        $httpStatus === 403 => 'permission_denied',
        $httpStatus === 429 => 'rate_limited',
        $httpStatus >= 500 => 'provider_unavailable',
        $httpStatus === 404 => 'model_unavailable',
        default => 'provider_error',
    };
}

function groqClientRetryAfterSeconds(mixed $value): ?int
{
    if (!is_string($value) && !is_int($value)) {
        return null;
    }

    $value = trim((string)$value);
    if ($value === '') {
        return null;
    }
    if (ctype_digit($value)) {
        return min(3600, (int)$value);
    }

    $timestamp = strtotime($value);
    return $timestamp === false
        ? null
        : min(3600, max(0, $timestamp - time()));
}

function groqClientSanitizeDiagnosticText(string $value, array $keys): string
{
    foreach ($keys as $entry) {
        $key = (string)($entry['key'] ?? '');
        if ($key !== '') {
            $value = str_replace($key, '[REDACTED]', $value);
        }
    }

    $value = preg_replace('/Bearer\s+[^\s,;]+/i', 'Bearer [REDACTED]', $value) ?? '';
    $value = preg_replace('/\bgsk_[A-Za-z0-9_-]+\b/', '[REDACTED]', $value) ?? '';
    $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';

    return substr(trim($value), 0, 240);
}

function groqClientProviderErrorDetails(?string $responseBody, array $keys): array
{
    if (!is_string($responseBody) || $responseBody === '') {
        return ['code' => '', 'message' => ''];
    }

    $decoded = json_decode($responseBody, true);
    $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;
    if (!is_array($error)) {
        return ['code' => '', 'message' => ''];
    }

    $code = is_scalar($error['code'] ?? null)
        ? (string)$error['code']
        : (is_scalar($error['type'] ?? null) ? (string)$error['type'] : '');
    $message = is_string($error['message'] ?? null) ? $error['message'] : '';

    return [
        'code' => groqClientSanitizeDiagnosticText($code, $keys),
        'message' => groqClientSanitizeDiagnosticText($message, $keys),
    ];
}

function groqClientLogDiagnostic(
    string $requestType,
    string $slot,
    int $httpStatus,
    string $reason,
    string $model,
    int $durationMs,
    bool $failoverAttempted,
    array $providerError = [],
    int $curlError = 0,
    ?int $retryAfterSeconds = null,
    string $transport = 'not_used'
): void {
    $fields = [
        'request_type=' . $requestType,
        'slot=' . $slot,
        'http_status=' . $httpStatus,
        'error_code=' . (string)($providerError['code'] ?? ''),
        'error_message=' . (string)($providerError['message'] ?? ''),
        'model=' . $model,
        'duration_ms=' . $durationMs,
        'failover_attempted=' . ($failoverAttempted ? 'yes' : 'no'),
        'reason=' . $reason,
        'transport=' . $transport,
    ];
    if ($curlError > 0) {
        $fields[] = 'curl_errno=' . $curlError;
    }
    if ($retryAfterSeconds !== null) {
        $fields[] = 'retry_after_seconds=' . $retryAfterSeconds;
    }

    error_log('GROQ API diagnostic: ' . implode(' ', $fields));
}

function groqClientRotationStart(array $keys): int
{
    $fingerprint = hash(
        'sha256',
        implode('|', array_column($keys, 'fingerprint'))
    );

    if (session_status() === PHP_SESSION_ACTIVE) {
        $cursor = (int)($_SESSION['groq_key_rotation'][$fingerprint] ?? 0);
        $_SESSION['groq_key_rotation'][$fingerprint] = ($cursor + 1) % count($keys);
        return $cursor % count($keys);
    }

    static $cursors = [];
    $cursor = (int)($cursors[$fingerprint] ?? 0);
    $cursors[$fingerprint] = ($cursor + 1) % count($keys);
    return $cursor % count($keys);
}

function groqClientRequest(
    string $method,
    string $endpoint,
    ?array $payload = null,
    ?callable $transport = null,
    ?int $onlySlot = null,
    ?float $overallDeadline = null,
    bool $forceKeyTest = false
): array {
    $requestStarted = microtime(true);
    $requestType = $method . ' ' . $endpoint;
    $configuredModel = is_string($payload['model'] ?? null)
        ? trim($payload['model'])
        : trim((string)(getenv('GROQ_MODEL') ?: ''));
    $allowedRequests = [
        'GET' => ['models'],
        'POST' => ['chat/completions'],
    ];
    if (!in_array($endpoint, $allowedRequests[$method] ?? [], true)) {
        return ['ok' => false, 'api_status' => 'invalid_endpoint'];
    }
    $keys = array_values(array_filter(
        groqConfiguredApiKeys(),
        static fn(array $entry): bool => $onlySlot === null
            || $entry['slot'] === $onlySlot
    ));
    if ($keys === []) {
        groqClientLogDiagnostic(
            $requestType,
            'none',
            0,
            'missing_api_key',
            $configuredModel,
            (int)round((microtime(true) - $requestStarted) * 1000),
            false
        );
        return [
            'ok' => false,
            'api_status' => 'missing_api_key',
            'request_duration_ms' => (int)round((microtime(true) - $requestStarted) * 1000),
        ];
    }

    if ($method === 'POST') {
        $cooldownRemaining = groqProviderCooldownSecondsRemaining();
        if ($cooldownRemaining > 0) {
            groqClientLogDiagnostic(
                $requestType,
                'none',
                429,
                'provider_cooldown_active',
                $configuredModel,
                (int)round((microtime(true) - $requestStarted) * 1000),
                false,
                [],
                0,
                $cooldownRemaining
            );
            return [
                'ok' => false,
                'api_status' => 'rate_limited',
                'http_status' => 429,
                'attempt_count' => 0,
                'failover_attempted' => false,
                'request_duration_ms' => (int)round((microtime(true) - $requestStarted) * 1000),
                'retry_after_seconds' => $cooldownRemaining,
            ];
        }
    }

    if ($method === 'POST') {
        try {
            $requestBody = json_encode(
                $payload ?? [],
                JSON_UNESCAPED_SLASHES |
                    JSON_INVALID_UTF8_SUBSTITUTE |
                    JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            groqClientLogDiagnostic(
                $requestType,
                'none',
                0,
                'request_encoding_failed',
                $configuredModel,
                (int)round((microtime(true) - $requestStarted) * 1000),
                false
            );
            return [
                'ok' => false,
                'api_status' => 'request_encoding_failed',
                'request_duration_ms' => (int)round((microtime(true) - $requestStarted) * 1000),
            ];
        }
    } else {
        $requestBody = null;
    }

    if ($onlySlot === null && count($keys) > 1) {
        $start = groqClientRotationStart($keys);
        $keys = array_merge(array_slice($keys, $start), array_slice($keys, 0, $start));
    }

    $timeouts = groqClientTimeouts();
    $transportName = $transport !== null
        ? 'custom'
        : (function_exists('curl_init') ? 'curl' : 'php_stream');
    $deadline = $overallDeadline ?? microtime(true) + min(
        30,
        $timeouts['timeout'] * max(1, count($keys))
    );
    $lastStatus = 'invalid_api_key';
    $rateLimitedCount = 0;
    $maxRetryAfterSeconds = null;
    $attemptCount = 0;
    $lastSlot = 0;
    $lastHttpStatus = 0;
    $lastCurlError = 0;
    $lastProviderError = [];
    $lastRetryAfterSeconds = null;
    foreach ($keys as $entry) {
        $slot = (int)$entry['slot'];
        $key = (string)$entry['key'];
        $fingerprint = (string)$entry['fingerprint'];
        $persistent = $transport === null && !$forceKeyTest;
        if (
            !$forceKeyTest &&
            groqKeyIsDisabled($slot, $fingerprint, $persistent)
        ) {
            continue;
        }

        $remainingSeconds = (int)ceil($deadline - microtime(true));
        if ($remainingSeconds < 1) {
            $lastStatus = 'request_timeout';
            break;
        }

        $attemptCount++;
        $lastSlot = $slot;
        $attemptStarted = microtime(true);
        $attemptTimeout = min($timeouts['timeout'], $remainingSeconds);
        $headers = [
            'Authorization: Bearer ' . $key,
            'Content-Type: application/json',
        ];
        $url = 'https://api.groq.com/openai/v1/' . $endpoint;
        $response = $transport === null
            ? groqClientHttpRequest(
                $method,
                $url,
                $headers,
                $requestBody,
                $attemptTimeout,
                min($timeouts['connect_timeout'], $attemptTimeout)
            )
            : $transport(
                $method,
                $url,
                $headers,
                $requestBody,
                $attemptTimeout,
                min($timeouts['connect_timeout'], $attemptTimeout),
                $slot
            );

        $httpStatus = is_array($response)
            ? (int)($response['http_status'] ?? 0)
            : 0;
        $responseBody = is_array($response)
            ? ($response['body'] ?? null)
            : null;
        $curlError = is_array($response)
            ? (int)($response['curl_errno'] ?? 0)
            : 0;
        $retryAfterSeconds = groqClientRetryAfterSeconds(
            $response['retry_after'] ?? null
        );
        $lastHttpStatus = $httpStatus;
        $lastCurlError = $curlError;
        $lastProviderError = [];
        $lastRetryAfterSeconds = $retryAfterSeconds;
        $attemptDurationMs = (int)round((microtime(true) - $attemptStarted) * 1000);

        if (!is_string($responseBody) || $httpStatus === 0) {
            $timeoutError = defined('CURLE_OPERATION_TIMEDOUT')
                ? constant('CURLE_OPERATION_TIMEDOUT')
                : 28;
            $lastStatus = $curlError === $timeoutError ||
                ($response['transport_status'] ?? null) === 'timeout'
                ? 'request_timeout'
                : 'network_error';
            groqClientLogDiagnostic(
                $requestType,
                (string)$slot,
                $httpStatus,
                $lastStatus,
                groqClientSanitizeDiagnosticText($configuredModel, $keys),
                $attemptDurationMs,
                $attemptCount > 1,
                [],
                $curlError,
                null,
                $transportName
            );
            continue;
        }

        if ($httpStatus >= 200 && $httpStatus < 300) {
            $data = json_decode($responseBody, true);
            if (!is_array($data)) {
                $lastStatus = 'invalid_api_json';
                groqClientLogDiagnostic(
                    $requestType,
                    (string)$slot,
                    $httpStatus,
                    $lastStatus,
                    groqClientSanitizeDiagnosticText($configuredModel, $keys),
                    $attemptDurationMs,
                    $attemptCount > 1,
                    [],
                    0,
                    null,
                    $transportName
                );
                continue;
            }

            groqClientLogDiagnostic(
                $requestType,
                (string)$slot,
                $httpStatus,
                'ok',
                groqClientSanitizeDiagnosticText($configuredModel, $keys),
                $attemptDurationMs,
                $attemptCount > 1,
                [],
                0,
                null,
                $transportName
            );
            return [
                'ok' => true,
                'api_status' => 'ok',
                'data' => $data,
                'key_slot' => $slot,
                'http_status' => $httpStatus,
                'attempt_count' => $attemptCount,
                'failover_attempted' => $attemptCount > 1,
                'request_duration_ms' => (int)round((microtime(true) - $requestStarted) * 1000),
            ];
        }

        $lastStatus = groqClientFailureStatus($httpStatus);
        $lastProviderError = groqClientProviderErrorDetails($responseBody, $keys);
        groqClientLogDiagnostic(
            $requestType,
            (string)$slot,
            $httpStatus,
            $lastStatus,
            groqClientSanitizeDiagnosticText($configuredModel, $keys),
            $attemptDurationMs,
            $attemptCount > 1,
            $lastProviderError,
            0,
            $retryAfterSeconds,
            $transportName
        );

        if ($httpStatus === 401 || $httpStatus === 403) {
            groqDisableKey($slot, $fingerprint, $persistent);
            continue;
        }
        if ($httpStatus === 429) {
            $rateLimitedCount++;
            if (
                $retryAfterSeconds !== null &&
                ($maxRetryAfterSeconds === null ||
                    $retryAfterSeconds > $maxRetryAfterSeconds)
            ) {
                $maxRetryAfterSeconds = $retryAfterSeconds;
            }
            continue;
        }
        if ($httpStatus >= 500 || $httpStatus === 404) {
            continue;
        }

        return [
            'ok' => false,
            'api_status' => $lastStatus,
            'http_status' => $httpStatus,
            'attempt_count' => $attemptCount,
            'failover_attempted' => $attemptCount > 1,
            'provider_error' => $lastProviderError,
            'request_duration_ms' => (int)round((microtime(true) - $requestStarted) * 1000),
            'retry_after_seconds' => $lastRetryAfterSeconds,
        ];
    }

    if ($rateLimitedCount > 0) {
        $lastStatus = 'rate_limited';
        $lastRetryAfterSeconds = $maxRetryAfterSeconds;
        if (
            $transport === null &&
            $method === 'POST' &&
            $rateLimitedCount === count($keys) &&
            $maxRetryAfterSeconds !== null
        ) {
            groqSetProviderCooldown(max(30, $maxRetryAfterSeconds));
        }
    }

    groqClientLogDiagnostic(
        $requestType,
        $lastSlot > 0 ? (string)$lastSlot : 'none',
        $lastHttpStatus,
        $lastStatus,
        groqClientSanitizeDiagnosticText($configuredModel, $keys),
        (int)round((microtime(true) - $requestStarted) * 1000),
        $attemptCount > 1,
        $lastProviderError,
        $lastCurlError,
        $lastRetryAfterSeconds,
        $transportName
    );

    return [
        'ok' => false,
        'api_status' => $lastStatus,
        'http_status' => $lastHttpStatus,
        'attempt_count' => $attemptCount,
        'failover_attempted' => $attemptCount > 1,
        'provider_error' => $lastProviderError,
        'request_duration_ms' => (int)round((microtime(true) - $requestStarted) * 1000),
        'retry_after_seconds' => $lastRetryAfterSeconds,
    ];
}

function groqClientModelIsAvailable(
    string $model,
    ?callable $transport = null
): array {
    static $availabilityCache = [];
    $model = trim($model);
    if (
        $model === '' ||
        strlen($model) > 100 ||
        !preg_match('/^[A-Za-z0-9._-]+(?:\/[A-Za-z0-9._-]+)*$/', $model)
    ) {
        return ['available' => false, 'api_status' => 'model_not_configured'];
    }

    $keys = groqConfiguredApiKeys();
    $keyFingerprint = hash(
        'sha256',
        implode('|', array_column($keys, 'fingerprint'))
    );
    $cacheKey = hash('sha256', $model . '|' . $keyFingerprint);
    $now = time();
    if (
        isset($availabilityCache[$cacheKey]) &&
        $availabilityCache[$cacheKey]['checked_at'] > $now - 600
    ) {
        return $availabilityCache[$cacheKey]['result'];
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $cached = $_SESSION['groq_model_availability'][$cacheKey] ?? null;
        if (
            is_array($cached) &&
            is_bool($cached['available'] ?? null) &&
            is_int($cached['checked_at'] ?? null) &&
            $cached['checked_at'] > $now - 600
        ) {
            return [
                'available' => $cached['available'],
                'api_status' => (string)($cached['api_status'] ?? 'ok'),
            ];
        }
    }

    $lastStatus = $keys === [] ? 'missing_api_key' : 'model_unavailable';
    $modelCheckDeadline = microtime(true) + groqClientTimeouts()['timeout'];
    $modelCheckStarted = microtime(true);
    $lastModelSlot = 0;
    $lastModelHttpStatus = 0;
    $modelAttempts = 0;
    foreach ($keys as $entry) {
        $modelAttempts++;
        $lastModelSlot = (int)$entry['slot'];
        $response = groqClientRequest(
            'GET',
            'models',
            null,
            $transport,
            (int)$entry['slot'],
            $modelCheckDeadline
        );
        $lastModelHttpStatus = (int)($response['http_status'] ?? 0);
        if (empty($response['ok'])) {
            $lastStatus = (string)($response['api_status'] ?? 'model_check_failed');
            continue;
        }

        $models = $response['data']['data'] ?? null;
        if (!is_array($models)) {
            $lastStatus = 'invalid_model_list';
            continue;
        }

        $lastStatus = 'model_unavailable';
        foreach ($models as $availableModel) {
            if (is_array($availableModel) && ($availableModel['id'] ?? null) === $model) {
                $result = ['available' => true, 'api_status' => 'ok'];
                $availabilityCache[$cacheKey] = [
                    'result' => $result,
                    'checked_at' => $now,
                ];
                if (session_status() === PHP_SESSION_ACTIVE) {
                    $_SESSION['groq_model_availability'][$cacheKey] = [
                        'available' => true,
                        'api_status' => 'ok',
                        'checked_at' => $now,
                    ];
                }
                return $result;
            }
        }
    }

    $result = ['available' => false, 'api_status' => $lastStatus];
    groqClientLogDiagnostic(
        'GET models',
        $lastModelSlot > 0 ? (string)$lastModelSlot : 'none',
        $lastModelHttpStatus,
        $lastStatus,
        groqClientSanitizeDiagnosticText($model, $keys),
        (int)round((microtime(true) - $modelCheckStarted) * 1000),
        $modelAttempts > 1
    );
    if ($lastStatus === 'model_unavailable') {
        $availabilityCache[$cacheKey] = [
            'result' => $result,
            'checked_at' => $now,
        ];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['groq_model_availability'][$cacheKey] = [
                'available' => false,
                'api_status' => 'model_unavailable',
                'checked_at' => $now,
            ];
        }
    }

    return $result;
}
