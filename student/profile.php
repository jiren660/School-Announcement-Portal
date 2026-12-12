<?php
/**
 * Student Profile Page
 * Follows PDF Section 2.F: Student account information.
 */

define('STUDENT_INIT', true);
require_once __DIR__ . '/includes/auth.php';

$currentStudent = current_student();
$page_title = 'Student Profile';
$page_subtitle = 'Your enrolled academic information and notification preferences.';

$pdo = get_db();
$pwMsg = '';
$pwRequested = false;

if ($pdo && !empty($currentStudent['id'])) {
    try {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request_password_change') {
            $upd = $pdo->prepare("UPDATE users SET password_change_requested = 1 WHERE id = ? AND role = 'student'");
            $upd->execute([(int)$currentStudent['id']]);
            log_activity('student_password_request', 'Student requested a password change from Super Administrator.', (int)$currentStudent['id']);
            $pwMsg = 'Your password change request has been sent to the Super Administrator for authorization.';
        }
        $st = $pdo->prepare("SELECT password_change_requested FROM users WHERE id = ? LIMIT 1");
        $st->execute([(int)$currentStudent['id']]);
        $pwRequested = ((int)$st->fetchColumn() === 1);
    } catch (Exception $e) {}
}

require_once __DIR__ . '/includes/header.php';
?>

<div style="max-width: 680px; margin: 0 auto;">
    <div class="content-card">
        <div class="card-header">
            <div class="card-header-left">
                <i class="fa-solid fa-user-graduate" style="color: var(--primary); font-size: 1.25rem;"></i>
                <h2 class="card-title">Academic Profile</h2>
            </div>
        </div>

        <div class="card-body">
            <div style="text-align: center; margin-bottom: 1.75rem;">
                <div class="avatar-circle" style="width: 72px; height: 72px; font-size: 1.8rem; margin: 0 auto 1rem; background: linear-gradient(135deg, #0284c7, #38bdf8);">
                    S
                </div>
                <h3 style="font-size: 1.25rem; font-weight: 800; color: #0f172a;"><?= h($currentStudent['name']) ?></h3>
                <p style="font-size: 0.88rem; color: #64748b;"><?= h($currentStudent['email']) ?></p>
                <span class="badge" style="background:#e0f2fe; color:#0369a1; font-size:0.75rem; margin-top:0.4rem;">
                    Enrolled Student
                </span>
            </div>

            <div style="background: #f8fafc; border: 1px solid var(--card-border); border-radius: var(--radius-md); padding: 1.25rem;">
                <div class="form-group">
                    <label class="form-label">Affiliated College</label>
                    <input type="text" class="form-control" value="<?= h($currentStudent['enrolled_college']) ?>" readonly style="background:#ffffff;">
                </div>

                <div class="form-group">
                    <label class="form-label">Degree Program</label>
                    <input type="text" class="form-control" value="<?= h($currentStudent['enrolled_program']) ?>" readonly style="background:#ffffff;">
                </div>

                <div class="form-group" style="margin-bottom: 0;">
                    <label class="form-label">Portal Access Level</label>
                    <input type="text" class="form-control" value="Student (View-Only & Bookmark)" readonly style="background:#ffffff;">
                </div>
            </div>

            <div style="margin-top: 1.5rem; background: #fffbeb; border: 1px solid #fde68a; border-radius: var(--radius-md); padding: 1.25rem;">
                <h4 style="font-size: 0.95rem; font-weight: 800; color: #92400e; margin-bottom: 0.45rem;">
                    <i class="fa-solid fa-lock"></i> Password Management
                </h4>
                <p style="font-size: 0.84rem; color: #78350f; line-height: 1.5; margin-bottom: 0.85rem;">
                    Students cannot change their passwords independently or use Forgot Password. Please contact the <strong>Super Administrator</strong> or submit a request below to authorize a password change.
                </p>
                <?php if (!empty($pwMsg)): ?>
                    <div style="background: #dcfce7; border: 1px solid #86efac; color: #166534; padding: 0.65rem 0.9rem; border-radius: 8px; font-size: 0.83rem; font-weight: 600; margin-bottom: 0.75rem;">
                        <i class="fa-solid fa-circle-check"></i> <?= h($pwMsg) ?>
                    </div>
                <?php endif; ?>
                <?php if ($pwRequested): ?>
                    <span class="badge" style="background: #fef3c7; color: #b45309; font-weight: 700;">
                        <i class="fa-solid fa-clock"></i> Password Change Request Pending Super Admin Authorization
                    </span>
                <?php else: ?>
                    <form method="POST" action="profile.php">
                        <input type="hidden" name="action" value="request_password_change">
                        <button type="submit" class="btn btn-primary btn-sm">
                            <i class="fa-solid fa-paper-plane"></i> Request Password Change from Super Admin
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
