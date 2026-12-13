<?php
// includes/otp_mailer.php

function sendOtpViaAppsScript(
    string $recipientEmail,
    string $recipientName,
    string $otpCode,
    string $purpose = 'Account Recovery'
): array {
    $configPath = __DIR__ . '/../config/apps_script_mail.php';
    if (!file_exists($configPath)) {
        return ['ok' => false, 'error' => 'Mail configuration file (config/apps_script_mail.php) is missing.'];
    }

    $config = require $configPath;
    $webhookUrl = trim((string)($config['webhook_url'] ?? ''));
    $secret = trim((string)($config['secret'] ?? ''));
    $timeout = (int)($config['timeout'] ?? 15);

    if (
        $webhookUrl === ''
        || str_contains($webhookUrl, 'PASTE_YOUR_DEPLOYMENT_ID_HERE')
        || !filter_var($webhookUrl, FILTER_VALIDATE_URL)
    ) {
        return ['ok' => false, 'error' => 'Google Apps Script webhook URL is not configured in config/apps_script_mail.php.'];
    }

    if ($secret === '' || $secret === 'REPLACE_WITH_A_LONG_RANDOM_SECRET_KEY_2026') {
        return ['ok' => false, 'error' => 'Google Apps Script shared secret is not configured in config/apps_script_mail.php.'];
    }

    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'PHP cURL extension is not enabled in XAMPP.'];
    }

    $safeName = htmlspecialchars($recipientName !== '' ? $recipientName : 'Student', ENT_QUOTES, 'UTF-8');
    $safeOtp = htmlspecialchars($otpCode, ENT_QUOTES, 'UTF-8');
    $safePurpose = htmlspecialchars($purpose, ENT_QUOTES, 'UTF-8');

    $subject = "AITAM Slack - {$purpose} OTP";
    $plainBody = "Hello {$recipientName}, your AITAM Slack {$purpose} OTP is: {$otpCode} (valid for 10 minutes).";

    $htmlBody = "
        <div style='font-family: Inter, Arial, sans-serif; max-width: 480px; margin: auto; padding: 24px; border: 1px solid #DCE6EF; border-radius: 12px; background: #FFFFFF;'>
            <h2 style='color: #0F2854; margin: 0 0 12px;'>AITAM Slack {$safePurpose}</h2>
            <p style='color: #334155; font-size: 14px; line-height: 1.6;'>Hello <strong>{$safeName}</strong>,</p>
            <p style='color: #334155; font-size: 14px; line-height: 1.6;'>Use the 6-digit One-Time Password (OTP) below to complete your request:</p>
            <div style='font-size: 28px; font-weight: 700; letter-spacing: 8px; color: #1C4D8D; background: #EAF2F9; padding: 14px; text-align: center; border-radius: 8px; margin: 18px 0;'>
                {$safeOtp}
            </div>
            <p style='color: #64748B; font-size: 12px; margin-bottom: 0;'>This code expires in 10 minutes. If you did not request this, you can safely ignore this email.</p>
        </div>
    ";

    $payload = json_encode([
        'secret'    => $secret,
        'to'        => $recipientEmail,
        'subject'   => $subject,
        'plainBody' => $plainBody,
        'htmlBody'  => $htmlBody,
    ], JSON_UNESCAPED_UNICODE);

    $ch = curl_init($webhookUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => $timeout,
    ]);

    $rawResponse = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($rawResponse === false || $curlError !== '') {
        error_log('Apps Script OTP cURL Error: ' . $curlError);
        return ['ok' => false, 'error' => 'Network error while contacting Google Apps Script mailer.'];
    }

    $decoded = json_decode($rawResponse, true);
    if ($httpCode !== 200 || !is_array($decoded) || empty($decoded['ok'])) {
        $errMsg = is_array($decoded) && !empty($decoded['error'])
            ? (string)$decoded['error']
            : "Unexpected response from Apps Script (HTTP {$httpCode})";
        error_log('Apps Script OTP Delivery Error: ' . $errMsg);
        return ['ok' => false, 'error' => $errMsg];
    }

    return [
        'ok'             => true,
        'remainingQuota' => $decoded['remainingQuota'] ?? null,
    ];
}
