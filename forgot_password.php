<?php
/**
 * Super Admin Account & Password Recovery
 * Requires email verification via SMTP before allowing a password reset.
 * Students are explicitly blocked and instructed to contact the Super Administrator.
 */

session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/mailer.php';
require_once __DIR__ . '/admin/includes/auth.php';

$pdo = get_db();
$branding = get_institution_branding();
$status = 'request'; // 'request', 'reset_form', 'done'
$error = '';
$info = '';

$token = trim($_GET['token'] ?? $_POST['token'] ?? '');

if ($token !== '') {
    if (!$pdo) {
        $error = 'Database is currently unavailable.';
    } else {
        $stmt = $pdo->prepare("
            SELECT id, name, email, role, password_reset_expires_at
            FROM users
            WHERE password_reset_token = ?
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $user = $stmt->fetch();

        if (!$user || !is_admin_role($user['role'] ?? '')) {
            $error = 'Invalid or already used password recovery verification link.';
        } elseif (!empty($user['password_reset_expires_at']) && strtotime($user['password_reset_expires_at']) < time()) {
            $error = 'This password recovery link has expired. Please request a new one below.';
        } else {
            $status = 'reset_form';

            if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reset_password') {
                if (!verify_csrf_token()) {
                    $error = 'Security validation failed. Please resubmit.';
                } else {
                    $newPw = $_POST['new_password'] ?? '';
                    $confirmPw = $_POST['confirm_password'] ?? '';

                    if (strlen($newPw) < 8) {
                        $error = 'New password must be at least 8 characters long.';
                    } elseif ($newPw !== $confirmPw) {
                        $error = 'New password and confirmation password do not match.';
                    } else {
                        $hash = password_hash($newPw, PASSWORD_DEFAULT);
                        $upd = $pdo->prepare("
                            UPDATE users
                            SET password_hash = ?,
                                password_reset_token = NULL,
                                password_reset_expires_at = NULL,
                                must_change_password = 0
                            WHERE id = ?
                        ");
                        $upd->execute([$hash, (int)$user['id']]);
                        log_activity('admin_password_reset', 'Administrator reset password via verified recovery email.', (int)$user['id']);
                        $status = 'done';
                        $info = 'Your administrator password has been successfully updated. You may now sign in.';
                    }
                }
            }
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request_reset') {
    if (!verify_csrf_token()) {
        $error = 'Security validation failed. Please try again.';
    } else {
        $email = trim($_POST['email'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid registered email address.';
        } elseif (!$pdo) {
            $error = 'Database is currently unavailable.';
        } else {
            $stmt = $pdo->prepare("SELECT id, name, email, role, status FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if ($user && $user['role'] === 'student') {
                $error = 'Students cannot reset their passwords through Forgot Password. Please contact the Super Administrator to request a password change.';
            } elseif ($user && is_admin_role($user['role'] ?? '')) {
                $mailRes = send_super_admin_reset_email($pdo, (int)$user['id'], $user['name'], $user['email']);
                if ($mailRes['success']) {
                    $info = 'A verification link has been sent to your registered administrator email address (' . h($user['email']) . '). Please check your inbox to proceed.';
                } else {
                    $error = 'Could not send recovery email via SMTP: ' . h((string)$mailRes['error']);
                }
            } else {
                $info = 'If an administrator account exists for that email, a verification link has been sent.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Administrator Password Recovery - <?= h($branding['portal_name']) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <?= get_branding_css_vars() ?>
    <style>
        html, body {
            height: 100%;
            margin: 0;
            overflow: hidden;
        }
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
            position: fixed;
            inset: 0;
            z-index: 0;
            background-image: url('assets/images/iscp_school.jpg');
            background-size: cover;
            background-position: center center;
            background-repeat: no-repeat;
            opacity: 0.35;
            filter: saturate(1.1);
        }
        .portal-bg-overlay {
            position: fixed;
            inset: 0;
            z-index: 1;
            background: linear-gradient(
                135deg,
                rgba(11, 25, 44, 0.90) 0%,
                rgba(15, 39, 74, 0.85) 45%,
                rgba(3, 105, 161, 0.78) 100%
            );
            backdrop-filter: blur(2px);
        }
        .card {
            position: relative;
            z-index: 10;
            background: rgba(255, 255, 255, 0.98);
            backdrop-filter: blur(12px);
            max-width: 440px;
            width: 100%;
            border-radius: 16px;
            padding: 2rem;
            box-shadow: 0 20px 45px rgba(15, 23, 42, 0.35);
            border: 1px solid rgba(255, 255, 255, 0.85);
            overflow: hidden;
        }
        .card::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: linear-gradient(90deg, var(--primary, #0284c7), var(--accent, #38bdf8), var(--primary-dark, #0369a1));
        }
        .brand { text-align: center; margin-bottom: 1.25rem; }
        .brand img { width: 64px; height: 64px; object-fit: contain; margin-bottom: 0.6rem; }
        .brand h1 { font-size: 1.3rem; color: #0f172a; margin: 0 0 0.25rem; }
        .brand p { font-size: 0.84rem; color: #64748b; margin: 0; }
        .alert { padding: 0.85rem 1rem; border-radius: 10px; font-size: 0.85rem; margin-bottom: 1rem; line-height: 1.5; }
        .alert-danger { background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; }
        .alert-info { background: #f0f9ff; border: 1px solid #bae6fd; color: #0369a1; }
        .form-group { margin-bottom: 1rem; }
        .form-label { display: block; font-size: 0.82rem; font-weight: 700; color: #334155; margin-bottom: 0.35rem; }
        .form-input { width: 100%; padding: 0.72rem 0.9rem; border: 1.5px solid #cbd5e1; border-radius: 10px; font-size: 0.9rem; box-sizing: border-box; }
        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 0.5rem; width: 100%; padding: 0.78rem 1.25rem; border: none; border-radius: 10px; font-weight: 700; font-size: 0.92rem; cursor: pointer; text-decoration: none; box-sizing: border-box; background: var(--primary, #0284c7); color: #fff; }
        .btn:hover { background: var(--primary-dark, #0369a1); }
        .back-link { display: block; text-align: center; margin-top: 1rem; font-size: 0.84rem; color: #64748b; text-decoration: none; font-weight: 600; }
        .back-link:hover { color: var(--primary, #0284c7); }
    </style>
</head>
<body>
    <div class="portal-bg-layer" style="background-image: url('<?= h($branding['bg_path']) ?>');" aria-hidden="true"></div>
    <div class="portal-bg-overlay" aria-hidden="true"></div>
    <div class="card">
        <div class="brand">
            <img src="<?= h($branding['logo_path']) ?>" alt="Logo">
            <h1>Password Recovery</h1>
            <p><?= h($branding['portal_name']) ?></p>
        </div>

        <?php if (!empty($error)): ?>
            <div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i> <?= h($error) ?></div>
        <?php endif; ?>
        <?php if (!empty($info)): ?>
            <div class="alert alert-info"><i class="fa-solid fa-circle-check"></i> <?= h($info) ?></div>
        <?php endif; ?>

        <?php if ($status === 'reset_form'): ?>
            <form method="POST" action="forgot_password.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="reset_password">
                <input type="hidden" name="token" value="<?= h($token) ?>">

                <div class="form-group">
                    <label class="form-label">New Password (min. 8 characters)</label>
                    <input type="password" name="new_password" class="form-input" minlength="8" required>
                </div>
                <div class="form-group">
                    <label class="form-label">Confirm New Password</label>
                    <input type="password" name="confirm_password" class="form-input" minlength="8" required>
                </div>
                <button type="submit" class="btn"><i class="fa-solid fa-key"></i> Save New Password</button>
            </form>
        <?php elseif ($status === 'done'): ?>
            <a href="login.php" class="btn"><i class="fa-solid fa-arrow-right-to-bracket"></i> Sign In to Portal</a>
        <?php else: ?>
            <form method="POST" action="forgot_password.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="request_reset">
                <div class="form-group">
                    <label class="form-label">Registered Email</label>
                    <input type="email" name="email" class="form-input" placeholder="your-email@iscp.edu.ph" required>
                </div>
                <button type="submit" class="btn"><i class="fa-solid fa-paper-plane"></i> Send Verification Link</button>
            </form>
        <?php endif; ?>

        <a href="login.php" class="back-link"><i class="fa-solid fa-arrow-left"></i> Back to Sign In</a>
    </div>
</body>
</html>
