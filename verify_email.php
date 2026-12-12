<?php
/**
 * Admin Email Verification Endpoint
 * Verifies SMTP email verification tokens and handles verification email resends.
 */

session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/mailer.php';

$pdo = get_db();
$status = 'info';
$title = 'Email Verification';
$message = '';

$token = trim($_GET['token'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'resend') {
    $email = trim($_POST['email'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $status = 'danger';
        $title = 'Invalid Email';
        $message = 'Please enter a valid registered email address.';
    } elseif (!$pdo) {
        $status = 'danger';
        $title = 'Database Unavailable';
        $message = 'Unable to connect to the database. Please try again later.';
    } else {
        $stmt = $pdo->prepare("SELECT id, name, email, role, email_verified FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && (is_admin_role($user['role']) || $user['role'] === 'student')) {
            if (!empty($user['email_verified'])) {
                $status = 'success';
                $title = 'Already Verified';
                $message = 'Your email address is already verified. You may sign in using your registered email and password.';
            } else {
                $res = ($user['role'] === 'student')
                    ? send_student_verification_email($pdo, (int)$user['id'], $user['name'], $user['email'])
                    : send_admin_verification_email($pdo, (int)$user['id'], $user['name'], $user['email']);
                if ($res['success']) {
                    $status = 'success';
                    $title = 'Verification Email Sent';
                    $message = 'A new verification link has been sent to ' . htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') . '. Please check your inbox.';
                } else {
                    $status = 'danger';
                    $title = 'SMTP Delivery Failed';
                    $message = 'Could not send verification email: ' . htmlspecialchars((string)$res['error'], ENT_QUOTES, 'UTF-8');
                }
            }
        } else {
            $status = 'info';
            $title = 'Request Processed';
            $message = 'If an unverified administrator account exists for that email, a verification link has been sent.';
        }
    }
} elseif ($token !== '') {
    if (!$pdo) {
        $status = 'danger';
        $title = 'Database Unavailable';
        $message = 'Unable to connect to the database to verify your email.';
    } else {
        $stmt = $pdo->prepare("
            SELECT id, name, email, role, email_verified, verification_expires_at
            FROM users
            WHERE verification_token = ?
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $user = $stmt->fetch();

        if (!$user) {
            $status = 'danger';
            $title = 'Invalid Verification Link';
            $message = 'This verification link is invalid or has already been used.';
        } elseif (!empty($user['verification_expires_at']) && strtotime($user['verification_expires_at']) < time()) {
            $status = 'danger';
            $title = 'Verification Link Expired';
            $message = 'This verification link has expired. Please request a new verification email below.';
        } else {
            if (($user['role'] ?? '') === 'student') {
                $upd = $pdo->prepare("
                    UPDATE users
                    SET email_verified = 1,
                        email_verified_at = ?,
                        status = 'active',
                        verification_token = NULL,
                        verification_expires_at = NULL
                    WHERE id = ?
                ");
                $upd->execute([date('Y-m-d H:i:s'), (int)$user['id']]);
                $status = 'success';
                $title = 'Student Account Activated';
                $message = 'Your student email (' . htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') . ') has been verified and your account is now active. You may now sign in.';
            } else {
                $upd = $pdo->prepare("
                    UPDATE users
                    SET email_verified = 1,
                        email_verified_at = ?,
                        verification_token = NULL,
                        verification_expires_at = NULL
                    WHERE id = ?
                ");
                $upd->execute([date('Y-m-d H:i:s'), (int)$user['id']]);
                $status = 'success';
                $title = 'Email Verified Successfully';
                $message = 'Your administrator email (' . htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') . ') has been verified. You may now sign in using your registered email address.';
            }
        }
    }
} else {
    $status = 'info';
    $title = 'Resend Verification Email';
    $message = 'Enter your registered email address below to receive a new verification link.';
}
$branding = get_institution_branding();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title) ?> - <?= htmlspecialchars($branding['portal_name']) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <?= get_branding_css_vars() ?>
    <style>
        html, body { height: 100%; margin: 0; overflow: hidden; }
        body {
            font-family: 'Plus Jakarta Sans', system-ui, sans-serif;
            height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            position: relative;
            background-color: #0b1329;
            padding: 1.5rem;
            box-sizing: border-box;
        }
        .portal-bg-layer {
            position: fixed; inset: 0; z-index: 0;
            background-size: cover; background-position: center center; background-repeat: no-repeat;
            opacity: 0.35; filter: saturate(1.1);
        }
        .portal-bg-overlay {
            position: fixed; inset: 0; z-index: 1;
            background: linear-gradient(135deg, rgba(11,25,44,0.90) 0%, rgba(15,39,74,0.85) 45%, rgba(3,105,161,0.78) 100%);
            backdrop-filter: blur(2px);
        }
        .card {
            position: relative; z-index: 10;
            background: rgba(255, 255, 255, 0.98);
            backdrop-filter: blur(12px);
            max-width: 460px;
            width: 100%;
            border-radius: 16px;
            padding: 2rem;
            box-shadow: 0 20px 45px rgba(15, 23, 42, 0.35);
            border: 1px solid rgba(255, 255, 255, 0.85);
            text-align: center;
            overflow: hidden;
        }
        .card::before {
            content: ""; position: absolute; top: 0; left: 0; right: 0; height: 4px;
            background: linear-gradient(90deg, var(--primary, #0284c7), var(--accent, #38bdf8), var(--primary-dark, #0369a1));
        }
        .icon-wrap {
            width: 64px;
            height: 64px;
            border-radius: 50%;
            margin: 0 auto 1rem;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.75rem;
        }
        .icon-success { background: #dcfce7; color: #16a34a; }
        .icon-danger { background: #fee2e2; color: #dc2626; }
        .icon-info { background: #e0f2fe; color: #0284c7; }
        h1 { font-size: 1.4rem; color: #0f172a; margin: 0 0 0.75rem; }
        p { color: #475569; font-size: 0.92rem; line-height: 1.6; margin: 0 0 1.5rem; }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            background: #0284c7;
            color: #ffffff;
            text-decoration: none;
            border: none;
            border-radius: 10px;
            padding: 0.75rem 1.4rem;
            font-weight: 700;
            font-size: 0.9rem;
            cursor: pointer;
            width: 100%;
            box-sizing: border-box;
        }
        .btn:hover { background: #0369a1; }
        .form-input {
            width: 100%;
            padding: 0.75rem 0.9rem;
            border: 1.5px solid #cbd5e1;
            border-radius: 10px;
            font-size: 0.92rem;
            margin-bottom: 0.85rem;
            box-sizing: border-box;
        }
    </style>
</head>
<body>
    <div class="portal-bg-layer" style="background-image: url('<?= htmlspecialchars($branding['bg_path'], ENT_QUOTES, 'UTF-8') ?>');" aria-hidden="true"></div>
    <div class="portal-bg-overlay" aria-hidden="true"></div>
    <div class="card">
        <div class="icon-wrap icon-<?= htmlspecialchars($status) ?>">
            <?php if ($status === 'success'): ?>
                <i class="fa-solid fa-circle-check"></i>
            <?php elseif ($status === 'danger'): ?>
                <i class="fa-solid fa-circle-exclamation"></i>
            <?php else: ?>
                <i class="fa-solid fa-envelope-circle-check"></i>
            <?php endif; ?>
        </div>
        <h1><?= htmlspecialchars($title) ?></h1>
        <p><?= $message ?></p>

        <?php if ($status !== 'success'): ?>
            <form method="POST" action="verify_email.php" style="margin-bottom: 1rem;">
                <input type="hidden" name="action" value="resend">
                <input type="email" name="email" class="form-input" placeholder="Enter your registered admin email" required>
                <button type="submit" class="btn">
                    <i class="fa-solid fa-paper-plane"></i> Send Verification Email
                </button>
            </form>
        <?php endif; ?>

        <a href="login.php" class="btn" style="<?= $status !== 'success' ? 'background:#f1f5f9;color:#0f172a;' : '' ?>">
            <i class="fa-solid fa-arrow-right-to-bracket"></i> Go to Sign In
        </a>
    </div>
</body>
</html>
