<?php
/**
 * Authorized Student Password Reset Endpoint
 * Accessible only via a Super-Admin-authorized one-time link.
 */

session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/admin/includes/auth.php';

$pdo = get_db();
$branding = get_institution_branding();
$token = trim($_GET['token'] ?? $_POST['token'] ?? '');
$status = 'form'; // 'form', 'done', 'invalid'
$error = '';
$info = '';
$student = null;

if ($token === '' || !$pdo) {
    $status = 'invalid';
    $error = 'Invalid or missing password reset link. Please contact the Super Administrator to authorize a password change.';
} else {
    $stmt = $pdo->prepare("
        SELECT id, name, email, role, password_reset_expires_at
        FROM users
        WHERE password_reset_token = ? AND role = 'student'
        LIMIT 1
    ");
    $stmt->execute([$token]);
    $student = $stmt->fetch();

    if (!$student) {
        $status = 'invalid';
        $error = 'This password reset link is invalid or has already been used.';
    } elseif (!empty($student['password_reset_expires_at']) && strtotime($student['password_reset_expires_at']) < time()) {
        $status = 'invalid';
        $error = 'This password reset link has expired. Please ask the Super Administrator to authorize a new link.';
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verify_csrf_token()) {
            $error = 'Security validation failed. Please resubmit.';
        } else {
            $confirmEmail = trim($_POST['confirm_email'] ?? '');
            $newPw = $_POST['new_password'] ?? '';
            $confirmPw = $_POST['confirm_password'] ?? '';
            if (strcasecmp($confirmEmail, $student['email']) !== 0) {
                $error = 'The email address you entered does not match this student account.';
            } elseif (strlen($newPw) < 6) {
                $error = 'New password must be at least 6 characters long.';
            } elseif ($newPw !== $confirmPw) {
                $error = 'New password and confirmation password do not match.';
            } else {
                $hash = password_hash($newPw, PASSWORD_DEFAULT);
                $upd = $pdo->prepare("
                    UPDATE users
                    SET password_hash = ?,
                        password_reset_token = NULL,
                        password_reset_expires_at = NULL,
                        password_change_requested = 0
                    WHERE id = ?
                ");
                $upd->execute([$hash, (int)$student['id']]);
                log_activity('student_password_changed', 'Student updated password using Super-Admin-authorized reset link.', (int)$student['id']);
                $status = 'done';
                $info = 'Your student password has been successfully updated! You may now sign in with your new password.';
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
    <title>Student Password Reset - <?= h($branding['portal_name']) ?></title>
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
            background-image: url('assets/images/iscp_school.jpg');
            background-size: cover; background-position: center; background-repeat: no-repeat;
            opacity: 0.35; filter: saturate(1.1);
        }
        .portal-bg-overlay {
            position: fixed; inset: 0; z-index: 1;
            background: linear-gradient(135deg, rgba(11,25,44,0.90) 0%, rgba(15,39,74,0.85) 45%, rgba(3,105,161,0.78) 100%);
            backdrop-filter: blur(2px);
        }
        .card {
            position: relative; z-index: 10;
            background: rgba(255,255,255,0.98); backdrop-filter: blur(12px);
            max-width: 440px; width: 100%; border-radius: 16px; padding: 2rem;
            box-shadow: 0 20px 45px rgba(15,23,42,0.35); border: 1px solid rgba(255,255,255,0.85);
            overflow: hidden;
        }
        .card::before {
            content: ""; position: absolute; top: 0; left: 0; right: 0; height: 4px;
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
    </style>
</head>
<body>
    <div class="portal-bg-layer" style="background-image: url('<?= h($branding['bg_path']) ?>');" aria-hidden="true"></div>
    <div class="portal-bg-overlay" aria-hidden="true"></div>
    <div class="card">
        <div class="brand">
            <img src="<?= h($branding['logo_path']) ?>" alt="Logo">
            <h1>Student Password Reset</h1>
            <p><?= h($branding['portal_name']) ?></p>
        </div>

        <?php if (!empty($error)): ?>
            <div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i> <?= h($error) ?></div>
        <?php endif; ?>
        <?php if (!empty($info)): ?>
            <div class="alert alert-info"><i class="fa-solid fa-circle-check"></i> <?= h($info) ?></div>
        <?php endif; ?>

        <?php if ($status === 'form' && $student): ?>
            <p style="font-size: 0.84rem; color: #475569; margin: 0 0 1rem; text-align: center;">
                Account: <strong><?= h($student['email']) ?></strong>
            </p>
            <form method="POST" action="student_reset_password.php">
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= h($token) ?>">
                <div class="form-group">
                    <label class="form-label">Confirm Registered School Email</label>
                    <input type="email" name="confirm_email" class="form-input" placeholder="your-email@iscp.edu.ph" required>
                </div>
                <div class="form-group">
                    <label class="form-label">New Password (min. 6 characters)</label>
                    <input type="password" name="new_password" class="form-input" minlength="6" required>
                </div>
                <div class="form-group">
                    <label class="form-label">Confirm New Password</label>
                    <input type="password" name="confirm_password" class="form-input" minlength="6" required>
                </div>
                <button type="submit" class="btn"><i class="fa-solid fa-key"></i> Update Student Password</button>
            </form>
        <?php elseif ($status === 'done'): ?>
            <a href="login.php" class="btn"><i class="fa-solid fa-arrow-right-to-bracket"></i> Sign In to Portal</a>
        <?php endif; ?>

        <a href="login.php" class="back-link"><i class="fa-solid fa-arrow-left"></i> Back to Sign In</a>
    </div>
</body>
</html>
