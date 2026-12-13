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
    $plainBody = "Hello {$recipientName}, your AITAM Slack {$purpose} OTP is: {$otpCode} (valid for 1 minute).";

    $htmlBody = "
        <div style='font-family: Inter, Arial, sans-serif; max-width: 480px; margin: auto; padding: 24px; border: 1px solid #DCE6EF; border-radius: 12px; background: #FFFFFF;'>
            <h2 style='color: #0F2854; margin: 0 0 12px;'>AITAM Slack {$safePurpose}</h2>
            <p style='color: #334155; font-size: 14px; line-height: 1.6;'>Hello <strong>{$safeName}</strong>,</p>
            <p style='color: #334155; font-size: 14px; line-height: 1.6;'>Use the 6-digit One-Time Password (OTP) below to complete your request:</p>
            <div style='font-size: 28px; font-weight: 700; letter-spacing: 8px; color: #1C4D8D; background: #EAF2F9; padding: 14px; text-align: center; border-radius: 8px; margin: 18px 0;'>
                {$safeOtp}
            </div>
            <p style='color: #64748B; font-size: 12px; margin-bottom: 0;'>This code expires in 1 minute. If you did not request this, you can safely ignore this email.</p>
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

function sendAccountStatusEmail(
    string $recipientEmail,
    string $recipientName,
    string $newStatus
): array {
    if ($newStatus !== 'blocked' && $newStatus !== 'active') {
        return ['ok' => false, 'error' => 'Invalid account status.'];
    }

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

    $isBlocked    = ($newStatus === 'blocked');
    $statusLabel  = $isBlocked ? 'Blocked' : 'Unblocked';
    $safeName     = htmlspecialchars($recipientName !== '' ? $recipientName : 'Student', ENT_QUOTES, 'UTF-8');
    $supportEmail = 'aitamslack2000@gmail.com';

    if ($isBlocked) {
        $subject      = 'AITAM Slack Account Blocked';
        $badgeBg      = '#FEE2E2';
        $badgeColor   = '#B91C1C';
        $badgeText    = 'ACCOUNT BLOCKED';
        $bodyMessage  = 'Your AITAM Slack account has been <strong>Blocked</strong> by an administrator. While blocked, you will not be able to sign in or post questions and answers.';
        $actionHref   = 'mailto:' . $supportEmail . '?subject=' . rawurlencode('AITAM Slack Account Blocked - Appeal / Support');
        $actionLabel  = 'Contact Support';
        $actionBg     = '#1C4D8D';
        $plainBody    = "Hello {$recipientName},\n\nYour AITAM Slack account has been Blocked by an administrator.\nFor assistance or review, contact support at: {$supportEmail}";
    } else {
        $subject      = 'AITAM Slack Account Unblocked';
        $badgeBg      = '#DCFCE7';
        $badgeColor   = '#15803D';
        $badgeText    = 'ACCOUNT ACTIVE';
        $bodyMessage  = 'Your AITAM Slack account has been <strong>Unblocked</strong> by an administrator. You can now sign in and participate in campus discussions again.';
        $actionHref   = 'mailto:' . $supportEmail . '?subject=' . rawurlencode('AITAM Slack Support');
        $actionLabel  = 'Need Help? Email Support';
        $actionBg     = '#15803D';
        $plainBody    = "Hello {$recipientName},\n\nYour AITAM Slack account has been Unblocked by an administrator. You can now sign in again.\nSupport: {$supportEmail}";
    }

    $htmlBody = "
        <div style='font-family: Inter, Arial, sans-serif; max-width: 480px; margin: auto; padding: 24px; border: 1px solid #DCE6EF; border-radius: 12px; background: #FFFFFF;'>
            <span style='display: inline-block; padding: 4px 10px; border-radius: 999px; background: {$badgeBg}; color: {$badgeColor}; font-size: 11px; font-weight: 700; letter-spacing: 0.5px;'>
                {$badgeText}
            </span>
            <h2 style='color: #0F2854; margin: 12px 0 12px; font-size: 20px;'>AITAM Slack Account Status</h2>
            <p style='color: #334155; font-size: 14px; line-height: 1.6;'>Hello <strong>{$safeName}</strong>,</p>
            <p style='color: #334155; font-size: 14px; line-height: 1.6;'>{$bodyMessage}</p>
            <div style='margin: 20px 0 16px;'>
                <a href='{$actionHref}' style='display: inline-block; padding: 10px 18px; background: {$actionBg}; color: #FFFFFF; text-decoration: none; border-radius: 8px; font-size: 14px; font-weight: 600;'>
                    {$actionLabel}
                </a>
            </div>
            <hr style='border: 0; border-top: 1px solid #E2E8F0; margin: 16px 0;' />
            <p style='color: #64748B; font-size: 12px; line-height: 1.5; margin: 0;'>
                Need help? Contact us at
                <a href='mailto:{$supportEmail}' style='color: #1C4D8D; font-weight: 600; text-decoration: none;'>{$supportEmail}</a>
            </p>
        </div>
    ";

    $payload = json_encode([
        'secret'    => $secret,
        'to'        => $recipientEmail,
        'subject'   => $subject,
        'plainBody' => $plainBody,
        'htmlBody'  => $htmlBody,
    ], JSON_UNESCAPED_UNICODE);

    if ($payload === false) {
        return ['ok' => false, 'error' => 'Unable to encode the account status email.'];
    }

    $ch = curl_init($webhookUrl);
    if ($ch === false) {
        return ['ok' => false, 'error' => 'Unable to initialize the Google Apps Script mail request.'];
    }

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
    ]);

    $rawResponse = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($rawResponse === false || $curlError !== '') {
        error_log('Apps Script account status cURL Error: ' . $curlError);
        return ['ok' => false, 'error' => 'Network error while contacting Google Apps Script mailer.'];
    }

    $decoded = json_decode($rawResponse, true);
    if ($httpCode !== 200 || !is_array($decoded) || empty($decoded['ok'])) {
        $errMsg = is_array($decoded) && !empty($decoded['error'])
            ? (string)$decoded['error']
            : "Unexpected response from Apps Script (HTTP {$httpCode})";
        error_log('Apps Script account status delivery error: ' . $errMsg);
        return ['ok' => false, 'error' => $errMsg];
    }

    return ['ok' => true];
}

