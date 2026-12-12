<?php
/**
 * Native PHP SMTP Mailer & Admin Email Verification Helper
 * Supports STARTTLS (587), SSL (465), and plain SMTP (25/1025) without external dependencies.
 */

require_once __DIR__ . '/database.php';

/**
 * Generates a cryptographically secure random password for new admin accounts.
 */
function generate_secure_password(int $length = 14): string {
    $length = max(12, $length);
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghijkmnopqrstuvwxyz';
    $digits = '23456789';
    $symbols = '!@#$%&*?';
    $all = $upper . $lower . $digits . $symbols;

    $chars = [
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
        $symbols[random_int(0, strlen($symbols) - 1)],
    ];

    for ($i = count($chars); $i < $length; $i++) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }

    // Cryptographic Fisher-Yates shuffle
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }

    return implode('', $chars);
}

/**
 * Retrieves active SMTP configuration from System Settings DB (priority) or .env fallback.
 */
function get_smtp_config(): array {
    $host = trim((string)get_system_setting('smtp_host', $_ENV['SMTP_HOST'] ?? ''));
    $port = (int)get_system_setting('smtp_port', $_ENV['SMTP_PORT'] ?? 587);
    $encryption = strtolower(trim((string)get_system_setting('smtp_encryption', $_ENV['SMTP_ENCRYPTION'] ?? 'tls')));
    $username = trim((string)get_system_setting('smtp_username', $_ENV['SMTP_USERNAME'] ?? ''));
    $password = (string)get_system_setting('smtp_password', $_ENV['SMTP_PASSWORD'] ?? '');
    $fromEmail = trim((string)get_system_setting('smtp_from_email', $_ENV['SMTP_FROM_EMAIL'] ?? $username));
    $fromName = trim((string)get_system_setting('smtp_from_name', $_ENV['SMTP_FROM_NAME'] ?? 'ISCP Announcement Portal'));

    return [
        'host' => $host,
        'port' => $port > 0 ? $port : 587,
        'encryption' => in_array($encryption, ['tls', 'ssl', 'none'], true) ? $encryption : 'tls',
        'username' => $username,
        'password' => $password,
        'from_email' => $fromEmail,
        'from_name' => $fromName !== '' ? $fromName : 'ISCP Announcement Portal',
    ];
}

/**
 * Checks if minimum SMTP configuration is present.
 */
function is_smtp_configured(?array $cfg = null): bool {
    $cfg = $cfg ?? get_smtp_config();
    return !empty($cfg['host']) && !empty($cfg['from_email']) && filter_var($cfg['from_email'], FILTER_VALIDATE_EMAIL);
}

/**
 * Reads a multi-line SMTP server response and validates the expected status code.
 */
function smtp_expect($socket, array $expectedCodes, string &$lastResponse = ''): bool {
    $response = '';
    while (($line = fgets($socket, 515)) !== false) {
        $response .= $line;
        // Fourth char is space on final line of response
        if (isset($line[3]) && $line[3] === ' ') {
            break;
        }
        if (strlen($line) < 4) {
            break;
        }
    }
    $lastResponse = trim($response);
    $code = (int)substr($lastResponse, 0, 3);
    return in_array($code, $expectedCodes, true);
}

/**
 * Sends an SMTP command and checks the expected response code.
 */
function smtp_command($socket, string $command, array $expectedCodes, string &$lastResponse = ''): bool {
    fwrite($socket, $command . "\r\n");
    return smtp_expect($socket, $expectedCodes, $lastResponse);
}

/**
 * Sends an email using SMTP with STARTTLS / SSL / AUTH LOGIN support.
 * Returns ['success' => bool, 'error' => ?string]
 */
function smtp_send_mail(string $toEmail, string $toName, string $subject, string $htmlBody, string $plainBody = ''): array {
    $cfg = get_smtp_config();

    if (!is_smtp_configured($cfg)) {
        return [
            'success' => false,
            'error' => 'SMTP is not configured. Please set SMTP_HOST, SMTP_PORT, SMTP_USERNAME, SMTP_PASSWORD, and SMTP_FROM_EMAIL in System Settings or .env.'
        ];
    }

    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'error' => 'Invalid recipient email address.'];
    }

    $transport = ($cfg['encryption'] === 'ssl') ? 'ssl://' : 'tcp://';
    $remote = $transport . $cfg['host'] . ':' . $cfg['port'];

    $ctx = stream_context_create([
        'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
        ]
    ]);

    $errno = 0;
    $errstr = '';
    $socket = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);

    if (!$socket) {
        return ['success' => false, 'error' => "SMTP connection failed ({$remote}): {$errstr} ({$errno})"];
    }

    stream_set_timeout($socket, 15);
    $resp = '';

    try {
        if (!smtp_expect($socket, [220], $resp)) {
            throw new RuntimeException("SMTP greeting failed: {$resp}");
        }

        $ehloHost = gethostname() ?: 'localhost';
        if (!smtp_command($socket, "EHLO {$ehloHost}", [250], $resp)) {
            if (!smtp_command($socket, "HELO {$ehloHost}", [250], $resp)) {
                throw new RuntimeException("EHLO/HELO failed: {$resp}");
            }
        }

        if ($cfg['encryption'] === 'tls') {
            if (!smtp_command($socket, 'STARTTLS', [220], $resp)) {
                throw new RuntimeException("STARTTLS failed: {$resp}");
            }
            $cryptoMethod = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                $cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
            }
            if (!@stream_socket_enable_crypto($socket, true, $cryptoMethod)) {
                throw new RuntimeException('Failed to negotiate TLS encryption with SMTP server.');
            }
            if (!smtp_command($socket, "EHLO {$ehloHost}", [250], $resp)) {
                throw new RuntimeException("Post-TLS EHLO failed: {$resp}");
            }
        }

        if ($cfg['username'] !== '') {
            if (!smtp_command($socket, 'AUTH LOGIN', [334], $resp)) {
                throw new RuntimeException("SMTP AUTH LOGIN rejected: {$resp}");
            }
            if (!smtp_command($socket, base64_encode($cfg['username']), [334], $resp)) {
                throw new RuntimeException("SMTP username rejected: {$resp}");
            }
            if (!smtp_command($socket, base64_encode($cfg['password']), [235], $resp)) {
                throw new RuntimeException("SMTP authentication failed: {$resp}");
            }
        }

        if (!smtp_command($socket, "MAIL FROM:<{$cfg['from_email']}>", [250], $resp)) {
            throw new RuntimeException("MAIL FROM rejected: {$resp}");
        }

        if (!smtp_command($socket, "RCPT TO:<{$toEmail}>", [250, 251], $resp)) {
            throw new RuntimeException("RCPT TO rejected: {$resp}");
        }

        if (!smtp_command($socket, 'DATA', [354], $resp)) {
            throw new RuntimeException("DATA command rejected: {$resp}");
        }

        if ($plainBody === '') {
            $plainBody = trim(preg_replace('/\s+/', ' ', strip_tags($htmlBody)));
        }

        $boundary = 'bnd_' . bin2hex(random_bytes(12));
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $encodedFromName = '=?UTF-8?B?' . base64_encode($cfg['from_name']) . '?=';
        $encodedToName = '=?UTF-8?B?' . base64_encode($toName) . '?=';

        $headers = [
            "Date: " . date('r'),
            "From: {$encodedFromName} <{$cfg['from_email']}>",
            "To: {$encodedToName} <{$toEmail}>",
            "Subject: {$encodedSubject}",
            "MIME-Version: 1.0",
            "Content-Type: multipart/alternative; boundary=\"{$boundary}\"",
        ];

        $message = implode("\r\n", $headers) . "\r\n\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($plainBody)) . "\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($htmlBody)) . "\r\n"
            . "--{$boundary}--\r\n.";

        if (!smtp_command($socket, $message, [250], $resp)) {
            throw new RuntimeException("SMTP message body rejected: {$resp}");
        }

        @smtp_command($socket, 'QUIT', [221], $resp);
        fclose($socket);

        return ['success' => true, 'error' => null];
    } catch (Throwable $e) {
        if (is_resource($socket)) {
            fclose($socket);
        }
        error_log('SMTP Mailer Error: ' . $e->getMessage());
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Builds the application base URL for verification links.
 */
function get_portal_base_url(): string {
    $envUrl = rtrim((string)($_ENV['APP_URL'] ?? ''), '/');
    if ($envUrl !== '') {
        return $envUrl;
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost:8000';
    return "{$scheme}://{$host}";
}

/**
 * Enforces rate limits for verification and password recovery emails
 * (60-second cooldown between sends, max 5 emails per hour per recipient).
 */
function check_email_rate_limit(PDO $pdo, string $email, string $purpose = 'verification', int $cooldownSeconds = 60, int $maxPerHour = 5): array {
    try {
        $normEmail = strtolower(trim($email));
        $now = time();
        $oneHourAgo = date('Y-m-d H:i:s', $now - 3600);

        $stmt = $pdo->prepare("
            SELECT sent_at FROM email_rate_limits
            WHERE email = ? AND purpose = ? AND sent_at >= ?
            ORDER BY sent_at DESC
        ");
        $stmt->execute([$normEmail, $purpose, $oneHourAgo]);
        $recent = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (count($recent) >= $maxPerHour) {
            return [
                'allowed' => false,
                'error' => 'Rate limit exceeded: maximum ' . $maxPerHour . ' emails per hour. Please wait before requesting another link.'
            ];
        }

        if (!empty($recent)) {
            $lastTs = strtotime($recent[0]);
            $elapsed = $now - $lastTs;
            if ($elapsed < $cooldownSeconds) {
                $wait = $cooldownSeconds - $elapsed;
                return [
                    'allowed' => false,
                    'error' => 'Please wait ' . $wait . ' seconds before requesting another email.'
                ];
            }
        }

        return ['allowed' => true, 'error' => null];
    } catch (Exception $e) {
        return ['allowed' => true, 'error' => null];
    }
}

/**
 * Records an outbound verification/recovery email timestamp for rate limiting.
 */
function record_email_rate_limit(PDO $pdo, string $email, string $purpose = 'verification'): void {
    try {
        $stmt = $pdo->prepare("INSERT INTO email_rate_limits (email, purpose, sent_at) VALUES (?, ?, ?)");
        $stmt->execute([strtolower(trim($email)), $purpose, date('Y-m-d H:i:s')]);
    } catch (Exception $e) {}
}

/**
 * Generates a fresh verification token for an admin user and sends the SMTP verification email.
 * Optionally includes their pre-generated password (for newly created or reset admin accounts).
 */
function send_admin_verification_email(PDO $pdo, int $userId, string $name, string $email, ?string $plainPassword = null): array {
    $rl = check_email_rate_limit($pdo, $email, 'admin_verify');
    if (!$rl['allowed']) {
        return ['success' => false, 'error' => $rl['error'], 'token' => '', 'verify_url' => ''];
    }
    $token = bin2hex(random_bytes(32));
    $expiresAt = date('Y-m-d H:i:s', strtotime('+24 hours'));

    $stmt = $pdo->prepare("
        UPDATE users
        SET verification_token = ?,
            verification_expires_at = ?,
            email_verified = 0
        WHERE id = ?
    ");
    $stmt->execute([$token, $expiresAt, $userId]);

    $verifyUrl = get_portal_base_url() . '/verify_email.php?token=' . urlencode($token);
    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
    $safeUrl = htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8');

    $credentialsBlock = '';
    $plainCreds = '';
    if ($plainPassword !== null && $plainPassword !== '') {
        $safePass = htmlspecialchars($plainPassword, ENT_QUOTES, 'UTF-8');
        $credentialsBlock = "
            <div style='background:#f8fafc;border:1px solid #cbd5e1;border-radius:8px;padding:16px;margin:18px 0;'>
                <p style='margin:0 0 8px;font-weight:700;color:#0f172a;'>Your Pre-Generated Administrator Credentials:</p>
                <p style='margin:4px 0;color:#334155;'><strong>Registered Email:</strong> {$safeEmail}</p>
                <p style='margin:4px 0;color:#334155;'><strong>Temporary Password:</strong> <code style='background:#e2e8f0;padding:3px 8px;border-radius:4px;font-weight:700;'>{$safePass}</code></p>
                <p style='margin:8px 0 0;font-size:12px;color:#64748b;'>After verifying your email and signing in with your registered email address, you may change your password in Profile Settings.</p>
            </div>
        ";
        $plainCreds = "\nRegistered Email: {$email}\nTemporary Password: {$plainPassword}\n(You can change your password after verifying your email and logging in with your registered email address.)\n";
    }

    $htmlBody = "
        <div style='font-family:Segoe UI,Arial,sans-serif;max-width:580px;margin:0 auto;padding:24px;background:#ffffff;border:1px solid #e2e8f0;border-radius:12px;'>
            <h2 style='color:#0284c7;margin:0 0 12px;'>ISCP Announcement Portal — Admin Email Verification</h2>
            <p style='color:#334155;line-height:1.6;'>Hello <strong>{$safeName}</strong>,</p>
            <p style='color:#334155;line-height:1.6;'>Please verify your registered administrator email address (<strong>{$safeEmail}</strong>) to activate login access to the ISCP Announcement Portal.</p>
            {$credentialsBlock}
            <p style='margin:24px 0;'>
                <a href='{$safeUrl}' style='display:inline-block;background:#0284c7;color:#ffffff;text-decoration:none;font-weight:700;padding:12px 24px;border-radius:8px;'>Verify Email Address</a>
            </p>
            <p style='font-size:13px;color:#64748b;line-height:1.5;'>If the button does not work, copy and paste this link into your browser:<br><a href='{$safeUrl}' style='color:#0284c7;'>{$safeUrl}</a></p>
            <p style='font-size:12px;color:#94a3b8;margin-top:24px;border-top:1px solid #e2e8f0;padding-top:12px;'>This verification link expires in 24 hours. If you did not expect this email, please contact the Super Administrator.</p>
        </div>
    ";

    $plainBody = "ISCP Announcement Portal - Admin Email Verification\n\n"
        . "Hello {$name},\n\n"
        . "Please verify your registered administrator email ({$email}) using the link below:\n{$verifyUrl}\n"
        . $plainCreds
        . "\nThis link expires in 24 hours.\n";

    $result = smtp_send_mail($email, $name, 'Verify Your ISCP Administrator Email Address', $htmlBody, $plainBody);
    if ($result['success']) {
        record_email_rate_limit($pdo, $email, 'admin_verify');
    }
    $result['token'] = $token;
    $result['verify_url'] = $verifyUrl;
    return $result;
}

/**
 * Generates a verification token for a newly registered student and sends the SMTP verification email.
 */
function send_student_verification_email(PDO $pdo, int $userId, string $name, string $email): array {
    $rl = check_email_rate_limit($pdo, $email, 'student_verify');
    if (!$rl['allowed']) {
        return ['success' => false, 'error' => $rl['error'], 'token' => '', 'verify_url' => ''];
    }
    $token = bin2hex(random_bytes(32));
    $expiresAt = date('Y-m-d H:i:s', strtotime('+24 hours'));

    $stmt = $pdo->prepare("
        UPDATE users
        SET verification_token = ?,
            verification_expires_at = ?,
            email_verified = 0
        WHERE id = ?
    ");
    $stmt->execute([$token, $expiresAt, $userId]);

    $verifyUrl = get_portal_base_url() . '/verify_email.php?token=' . urlencode($token);
    $branding = get_institution_branding();
    $portalName = htmlspecialchars($branding['portal_name'], ENT_QUOTES, 'UTF-8');
    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
    $safeUrl = htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8');

    $htmlBody = "
        <div style='font-family:Segoe UI,Arial,sans-serif;max-width:580px;margin:0 auto;padding:24px;background:#ffffff;border:1px solid #e2e8f0;border-radius:12px;'>
            <h2 style='color:#0284c7;margin:0 0 12px;'>{$portalName} — Student Email Verification</h2>
            <p style='color:#334155;line-height:1.6;'>Hello <strong>{$safeName}</strong>,</p>
            <p style='color:#334155;line-height:1.6;'>Thank you for registering! Please verify your school email address (<strong>{$safeEmail}</strong>) to activate your student account.</p>
            <p style='margin:24px 0;'>
                <a href='{$safeUrl}' style='display:inline-block;background:#0284c7;color:#ffffff;text-decoration:none;font-weight:700;padding:12px 24px;border-radius:8px;'>Verify &amp; Activate Account</a>
            </p>
            <p style='font-size:13px;color:#64748b;line-height:1.5;'>If the button does not work, copy and paste this link into your browser:<br><a href='{$safeUrl}' style='color:#0284c7;'>{$safeUrl}</a></p>
            <p style='font-size:12px;color:#94a3b8;margin-top:24px;border-top:1px solid #e2e8f0;padding-top:12px;'>This verification link expires in 24 hours.</p>
        </div>
    ";

    $plainBody = "{$branding['portal_name']} - Student Email Verification\n\n"
        . "Hello {$name},\n\n"
        . "Please verify your email ({$email}) to activate your student account:\n{$verifyUrl}\n\n"
        . "This link expires in 24 hours.\n";

    $result = smtp_send_mail($email, $name, 'Verify Your Student Account Email', $htmlBody, $plainBody);
    if ($result['success']) {
        record_email_rate_limit($pdo, $email, 'student_verify');
    }
    $result['token'] = $token;
    $result['verify_url'] = $verifyUrl;
    return $result;
}

/**
 * Sends a Super Admin password recovery verification link via SMTP.
 */
function send_super_admin_reset_email(PDO $pdo, int $userId, string $name, string $email): array {
    $rl = check_email_rate_limit($pdo, $email, 'admin_reset');
    if (!$rl['allowed']) {
        return ['success' => false, 'error' => $rl['error'], 'token' => '', 'reset_url' => ''];
    }
    $token = bin2hex(random_bytes(32));
    $expiresAt = date('Y-m-d H:i:s', strtotime('+1 hour'));

    $stmt = $pdo->prepare("
        UPDATE users
        SET password_reset_token = ?,
            password_reset_expires_at = ?
        WHERE id = ?
    ");
    $stmt->execute([$token, $expiresAt, $userId]);

    $resetUrl = get_portal_base_url() . '/forgot_password.php?token=' . urlencode($token);
    $branding = get_institution_branding();
    $portalName = htmlspecialchars($branding['portal_name'], ENT_QUOTES, 'UTF-8');
    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
    $safeUrl = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');

    $htmlBody = "
        <div style='font-family:Segoe UI,Arial,sans-serif;max-width:580px;margin:0 auto;padding:24px;background:#ffffff;border:1px solid #e2e8f0;border-radius:12px;'>
            <h2 style='color:#0284c7;margin:0 0 12px;'>{$portalName} — Administrator Password Recovery</h2>
            <p style='color:#334155;line-height:1.6;'>Hello <strong>{$safeName}</strong>,</p>
            <p style='color:#334155;line-height:1.6;'>We received a password reset request for your administrator account (<strong>{$safeEmail}</strong>).</p>
            <p style='margin:24px 0;'>
                <a href='{$safeUrl}' style='display:inline-block;background:#0284c7;color:#ffffff;text-decoration:none;font-weight:700;padding:12px 24px;border-radius:8px;'>Verify Email &amp; Reset Password</a>
            </p>
            <p style='font-size:13px;color:#64748b;line-height:1.5;'>If the button does not work, copy and paste this link into your browser:<br><a href='{$safeUrl}' style='color:#0284c7;'>{$safeUrl}</a></p>
            <p style='font-size:12px;color:#94a3b8;margin-top:24px;border-top:1px solid #e2e8f0;padding-top:12px;'>This link expires in 1 hour. If you did not request a password reset, you can safely ignore this email.</p>
        </div>
    ";

    $plainBody = "{$branding['portal_name']} - Administrator Password Recovery\n\n"
        . "Hello {$name},\n\n"
        . "Click the link below to verify your email and set a new password:\n{$resetUrl}\n\n"
        . "This link expires in 1 hour.\n";

    $result = smtp_send_mail($email, $name, 'Administrator Password Recovery Verification', $htmlBody, $plainBody);
    if ($result['success']) {
        record_email_rate_limit($pdo, $email, 'admin_reset');
    }
    $result['token'] = $token;
    $result['reset_url'] = $resetUrl;
    return $result;
}

/**
 * Generates a Super-Admin-authorized password reset link for a student and sends it via SMTP.
 */
function send_student_password_reset_link(PDO $pdo, int $userId, string $name, string $email): array {
    $rl = check_email_rate_limit($pdo, $email, 'student_reset');
    if (!$rl['allowed']) {
        return ['success' => false, 'error' => $rl['error'], 'token' => '', 'reset_url' => ''];
    }
    $token = bin2hex(random_bytes(32));
    $expiresAt = date('Y-m-d H:i:s', strtotime('+24 hours'));

    $stmt = $pdo->prepare("
        UPDATE users
        SET password_reset_token = ?,
            password_reset_expires_at = ?,
            password_change_requested = 0
        WHERE id = ? AND role = 'student'
    ");
    $stmt->execute([$token, $expiresAt, $userId]);

    $resetUrl = get_portal_base_url() . '/student_reset_password.php?token=' . urlencode($token);
    $branding = get_institution_branding();
    $portalName = htmlspecialchars($branding['portal_name'], ENT_QUOTES, 'UTF-8');
    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeUrl = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');

    $htmlBody = "
        <div style='font-family:Segoe UI,Arial,sans-serif;max-width:580px;margin:0 auto;padding:24px;background:#ffffff;border:1px solid #e2e8f0;border-radius:12px;'>
            <h2 style='color:#0284c7;margin:0 0 12px;'>{$portalName} — Student Password Reset Authorized</h2>
            <p style='color:#334155;line-height:1.6;'>Hello <strong>{$safeName}</strong>,</p>
            <p style='color:#334155;line-height:1.6;'>The Super Administrator has authorized your password change request. Click the button below to set your new password:</p>
            <p style='margin:24px 0;'>
                <a href='{$safeUrl}' style='display:inline-block;background:#0284c7;color:#ffffff;text-decoration:none;font-weight:700;padding:12px 24px;border-radius:8px;'>Change My Password</a>
            </p>
            <p style='font-size:13px;color:#64748b;line-height:1.5;'>If the button does not work, copy and paste this link into your browser:<br><a href='{$safeUrl}' style='color:#0284c7;'>{$safeUrl}</a></p>
            <p style='font-size:12px;color:#94a3b8;margin-top:24px;border-top:1px solid #e2e8f0;padding-top:12px;'>This authorized link expires in 24 hours.</p>
        </div>
    ";

    $plainBody = "{$branding['portal_name']} - Student Password Reset Authorized\n\n"
        . "Hello {$name},\n\n"
        . "The Super Administrator has authorized your password change. Open this link to set your new password:\n{$resetUrl}\n\n"
        . "This link expires in 24 hours.\n";

    $result = smtp_send_mail($email, $name, 'Student Password Change Link Authorized', $htmlBody, $plainBody);
    if ($result['success']) {
        record_email_rate_limit($pdo, $email, 'student_reset');
    }
    $result['token'] = $token;
    $result['reset_url'] = $resetUrl;
    return $result;
}


