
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

foreach ($lines as $line) {
    $line = trim($line);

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

    if (getenv($name) === false) {
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
    }
}

if (!getenv('XAI_API_KEY')) {
    error_log('AI CONFIGURATION ERROR: XAI_API_KEY is missing.');
}

if (!getenv('XAI_MODEL')) {
    putenv('XAI_MODEL=grok-4.7');
}
