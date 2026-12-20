<?php

$envFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';

if (!is_file($envFile) || !is_readable($envFile)) {
    error_log('AI CONFIGURATION ERROR: .env file is missing or unreadable.');
    return;
}
$lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

if ($lines === false) {
    error_log('AI CONFIGURATION ERROR: Unable to read .env file.');
    return;
}
for ($index = 0, $lineCount = count($lines); $index < $lineCount; $index++) {
    $line = trim($lines[$index]);

    if ($line === '' || strpos($line, '#') === 0) {
        continue;
    }

    if (strpos($line, 'export ') === 0) {
        $line = trim(substr($line, 7));
    }

    $separator = strpos($line, '=');

    if ($separator === false) {
        continue;
    }

    $name = trim(substr($line, 0, $separator));
    $value = trim(substr($line, $separator + 1));

    if (in_array($name, ['GROQ_API_KEYS', 'GROQ_API_KEY', 'AI_API_KEYS'], true)) {
        while (str_ends_with($value, ',') && $index + 1 < $lineCount) {
            $index++;
            $value .= trim($lines[$index]);
        }
    }

    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
        continue;
    }

    if (
        strlen($value) >= 2 &&
        (
            ($value[0] === '"' && substr($value, -1) === '"') ||
            ($value[0] === "'" && substr($value, -1) === "'")
        )
    ) {
        $value = substr($value, 1, -1);
    }

    $currentValue = getenv($name);
    if ($currentValue === false || trim($currentValue) === '') {
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
    }
}
