<?php
// StickyFlow Brevo Transactional Email Helper (REST API v3)

function isBrevoConfigured(): bool {
    $cfg = getAppConfig();
    $apiKey = trim((string)($cfg['BREVO_API_KEY'] ?? ''));
    $fromEmail = trim((string)($cfg['MAIL_FROM_EMAIL'] ?? ''));
    if ($apiKey !== '' && $fromEmail !== '') {
        return true;
    }
    return false;
}

// Verify email syntax and live MX/DNS deliverability when calling external Brevo
function checkDeliverableEmail(string $email): array {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['valid' => false, 'reason' => 'Please enter a valid email address format.'];
    }

    $cfg = getAppConfig();
    $apiUrl = trim((string)($cfg['BREVO_API_URL'] ?? 'https://api.brevo.com/v3/smtp/email'));
    $isLocalMock = str_contains($apiUrl, '127.0.0.1') || str_contains($apiUrl, 'localhost');

    if (isBrevoConfigured() && !$isLocalMock) {
        $atPos = strrpos($email, '@');
        $domain = '';
        if ($atPos !== false) {
            $domain = substr($email, $atPos + 1);
        }
        if ($domain === '' || (!checkdnsrr($domain, 'MX') && !checkdnsrr($domain, 'A'))) {
            return ['valid' => false, 'reason' => "No mail server exists for domain \"{$domain}\". Please enter an active email address."];
        }
    }

    return ['valid' => true, 'reason' => ''];
}

// Send an email through Brevo REST API v3 (/v3/smtp/email)
function sendBrevoEmail(string $toEmail, string $toName, string $subject, string $htmlContent, string $textContent = ''): array {
    $cfg = getAppConfig();
    $apiKey = trim((string)($cfg['BREVO_API_KEY'] ?? ''));
    $apiUrl = trim((string)($cfg['BREVO_API_URL'] ?? 'https://api.brevo.com/v3/smtp/email'));
    $fromEmail = trim((string)($cfg['MAIL_FROM_EMAIL'] ?? ''));
    $fromName = trim((string)($cfg['MAIL_FROM_NAME'] ?? 'StickyFlow'));
    if ($fromName === '') {
        $fromName = 'StickyFlow';
    }

    if ($apiKey === '' || $fromEmail === '') {
        return [
            'ok' => false,
            'configured' => false,
            'error_type' => 'config',
            'status_code' => 0,
            'message_id' => '',
            'error' => 'Brevo API key or sender email is not configured yet.',
        ];
    }

    $deliverable = checkDeliverableEmail($toEmail);
    if (!$deliverable['valid']) {
        return [
            'ok' => false,
            'configured' => true,
            'error_type' => 'recipient',
            'status_code' => 400,
            'message_id' => '',
            'error' => $deliverable['reason'],
        ];
    }

    if ($textContent === '') {
        $textContent = trim(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>'], "\n", $htmlContent)));
    }

    $recipientName = trim($toName);
    if ($recipientName === '') {
        $recipientName = $toEmail;
    }

    $payload = [
        'sender' => [
            'name' => $fromName,
            'email' => $fromEmail,
        ],
        'to' => [
            [
                'email' => $toEmail,
                'name' => $recipientName,
            ],
        ],
        'subject' => $subject,
        'htmlContent' => $htmlContent,
        'textContent' => $textContent,
    ];

    if (!function_exists('curl_init')) {
        return [
            'ok' => false,
            'configured' => true,
            'error_type' => 'network',
            'status_code' => 0,
            'message_id' => '',
            'error' => 'PHP cURL extension is not enabled on this server.',
        ];
    }

    $curlOpts = [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'accept: application/json',
            'content-type: application/json',
            'api-key: ' . $apiKey,
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
    ];
    // Force IPv4 DNS resolution on Windows libcurl to avoid dual-stack AAAA resolving timeouts
    if (!str_contains($apiUrl, '[::1]')) {
        $curlOpts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
    }

    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, $curlOpts);

    $responseBody = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    if (PHP_VERSION_ID < 80000) {
        curl_close($ch);
    } else {
        $ch = null;
    }

    if ($curlErr !== '' || $responseBody === false) {
        $curlDetail = 'Unknown network error';
        if ($curlErr !== '') {
            $curlDetail = $curlErr;
        }
        return [
            'ok' => false,
            'configured' => true,
            'error_type' => 'network',
            'status_code' => $httpCode,
            'message_id' => '',
            'error' => 'Could not connect to Brevo API: ' . $curlDetail,
        ];
    }

    $decoded = json_decode((string)$responseBody, true);
    if ($httpCode >= 200 && $httpCode < 300) {
        $msgId = '';
        if (is_array($decoded) && isset($decoded['messageId'])) {
            $msgId = (string)$decoded['messageId'];
        }
        return [
            'ok' => true,
            'configured' => true,
            'error_type' => '',
            'status_code' => $httpCode,
            'message_id' => $msgId,
            'error' => '',
        ];
    }

    $apiError = "Brevo API returned HTTP {$httpCode}.";
    if (is_array($decoded) && !empty($decoded['message'])) {
        $apiError = (string)$decoded['message'];
    }
    $errType = 'api';
    if ($httpCode === 401 || $httpCode === 403) {
        $errType = 'auth';
    } elseif ($httpCode === 400) {
        $errType = 'recipient';
    }
    return [
        'ok' => false,
        'configured' => true,
        'error_type' => $errType,
        'status_code' => $httpCode,
        'message_id' => '',
        'error' => $apiError,
    ];
}

// Wrap email body inside StickyFlow warm editorial card layout
function buildStickyFlowEmailHtml(string $kicker, string $heading, string $bodyHtml, string $ctaLabel = '', string $ctaUrl = '', string $footerNote = ''): string {
    $safeKicker = htmlspecialchars($kicker, ENT_QUOTES, 'UTF-8');
    $safeHeading = htmlspecialchars($heading, ENT_QUOTES, 'UTF-8');
    $safeFooter = htmlspecialchars($footerNote, ENT_QUOTES, 'UTF-8');

    $buttonBlock = '';
    if ($ctaLabel !== '' && $ctaUrl !== '') {
        $safeLabel = htmlspecialchars($ctaLabel, ENT_QUOTES, 'UTF-8');
        $safeUrl = htmlspecialchars($ctaUrl, ENT_QUOTES, 'UTF-8');
        $buttonBlock = '<div style="margin:26px 0 18px;">'
            . '<a href="' . $safeUrl . '" style="display:inline-block;padding:13px 24px;background:#235c47;color:#ffffff;text-decoration:none;font-weight:700;font-size:14px;border-radius:12px;">'
            . $safeLabel
            . '</a></div>';
    }

    $footerBlock = '';
    if ($safeFooter !== '') {
        $footerBlock = '<p style="margin:18px 0 0;color:#777b75;font-size:12px;line-height:1.5;">' . $safeFooter . '</p>';
    }

    return '<!doctype html><html><body style="margin:0;padding:28px;background:#f5f5f0;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;color:#1c1e1c;">'
        . '<div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #dedfd8;border-radius:18px;padding:30px;">'
        . '<div style="font-size:11px;font-weight:800;letter-spacing:0.08em;text-transform:uppercase;color:#235c47;margin-bottom:8px;">' . $safeKicker . '</div>'
        . '<h1 style="margin:0 0 14px;font-size:24px;line-height:1.2;color:#1c1e1c;">' . $safeHeading . '</h1>'
        . '<div style="font-size:14px;line-height:1.65;color:#35372f;">' . $bodyHtml . '</div>'
        . $buttonBlock
        . $footerBlock
        . '<hr style="border:0;border-top:1px solid #dedfd8;margin:22px 0 14px;" />'
        . '<div style="font-size:12px;color:#777b75;">StickyFlow &bull; Ideas into action</div>'
        . '</div></body></html>';
}

function sendSignupOtpEmail(string $toEmail, string $toName, string $otp): array {
    $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
    $safeOtp = htmlspecialchars($otp, ENT_QUOTES, 'UTF-8');

    $body = '<p style="margin:0 0 14px;">Hi ' . $safeName . ',</p>'
        . '<p style="margin:0 0 16px;">Use the 6-digit verification code below to verify your email address and finish creating your StickyFlow account:</p>'
        . '<div style="margin:18px 0;padding:18px;border-radius:14px;background:#f5f5f0;border:1px dashed #235c47;text-align:center;">'
        . '<div style="font-size:11px;font-weight:700;color:#777b75;letter-spacing:0.08em;text-transform:uppercase;margin-bottom:6px;">StickyFlow OTP Code</div>'
        . '<div style="font-size:32px;font-weight:800;letter-spacing:8px;color:#235c47;">' . $safeOtp . '</div>'
        . '</div>';

    $html = buildStickyFlowEmailHtml(
        'Email Verification',
        'Verify your StickyFlow email',
        $body,
        '',
        '',
        'This 6-digit OTP expires in 10 minutes. If you did not sign up for StickyFlow, you can ignore this email.'
    );
    $text = "Hi {$toName},\n\nYour StickyFlow 6-digit verification code is: {$otp}\n\nThis code expires in 10 minutes.";

    return sendBrevoEmail($toEmail, $toName, "StickyFlow Verification Code: {$otp}", $html, $text);
}

function sendPasswordResetEmail(string $toEmail, string $toName, string $resetUrl): array {
    $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
    $safeUrl = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');

    $body = '<p style="margin:0 0 12px;">Hi ' . $safeName . ',</p>'
        . '<p style="margin:0 0 12px;">We received a request to reset your StickyFlow password. Click the button below to choose a new password:</p>';

    $html = buildStickyFlowEmailHtml(
        'Password Recovery',
        'Reset your StickyFlow password',
        $body,
        'Reset My Password',
        $resetUrl,
        "If the button does not open, copy this link into your browser: {$safeUrl}. This reset link expires in 1 hour."
    );
    $text = "Hi {$toName},\n\nReset your StickyFlow password using this link:\n{$resetUrl}\n\nThis link expires in 1 hour.";

    return sendBrevoEmail($toEmail, $toName, 'Reset Your StickyFlow Password', $html, $text);
}

function sendProjectInvitationEmail(
    string $toEmail,
    string $toName,
    string $inviterName,
    string $projectTitle,
    string $role,
    string $subTeamName,
    string $accessTier,
    string $note,
    string $actionUrl
): array {
    $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
    $safeInviter = htmlspecialchars($inviterName, ENT_QUOTES, 'UTF-8');
    $safeProject = htmlspecialchars($projectTitle, ENT_QUOTES, 'UTF-8');
    $safeRole = htmlspecialchars($role, ENT_QUOTES, 'UTF-8');
    $safeTrack = htmlspecialchars($subTeamName, ENT_QUOTES, 'UTF-8');
    $safeNote = htmlspecialchars($note, ENT_QUOTES, 'UTF-8');
    $tierLabel = 'Sub-Team Member';
    if ($accessTier === 'leader') {
        $tierLabel = 'Sub-Team Leader';
    }

    $body = '<p style="margin:0 0 12px;">Hi ' . $safeName . ',</p>'
        . '<p style="margin:0 0 14px;"><strong>' . $safeInviter . '</strong> invited you to collaborate on <strong>' . $safeProject . '</strong> in StickyFlow.</p>'
        . '<div style="padding:14px 16px;border-radius:12px;background:#f5f5f0;border:1px solid #dedfd8;margin:14px 0;">'
        . '<div><strong>Track / Sub-Team:</strong> ' . $safeTrack . '</div>'
        . '<div style="margin-top:4px;"><strong>Role &amp; Access:</strong> ' . $safeRole . ' (' . $tierLabel . ')</div>'
        . '<div style="margin-top:8px;font-style:italic;color:#456154;">&ldquo;' . $safeNote . '&rdquo;</div>'
        . '</div>'
        . '<p style="margin:0;">Click the button below to sign in (or create an account if you are new), open your notification, and accept or decline the invitation:</p>';

    $html = buildStickyFlowEmailHtml(
        'Project Invitation',
        "You're invited to {$projectTitle}",
        $body,
        'Open Invitation in StickyFlow',
        $actionUrl,
        'If you already have a StickyFlow account, log in to review the notification. If not, create an account with this email address and accept from your notifications.'
    );
    $text = "{$inviterName} invited you to join {$projectTitle} ({$subTeamName} - {$role}) on StickyFlow.\nOpen StickyFlow to accept or decline:\n{$actionUrl}";

    return sendBrevoEmail($toEmail, $toName, "{$inviterName} invited you to {$projectTitle} — StickyFlow", $html, $text);
}
