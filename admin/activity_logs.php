<?php
/**
 * Activity Logs Audit Page
 * Super Admin sees overall system activity logs; individual admins see only their own activities.
 */

define('APP_INIT', true);
require_once __DIR__ . '/includes/auth.php';
require_admin();

$currentUser = current_user();
$isSuper = is_super_admin();
$page_title = $isSuper ? 'System Activity Logs' : 'My Activity Logs';
$page_subtitle = $isSuper
    ? 'Audit trail of all administrative actions, reviews, and publishing events.'
    : 'Personal audit trail of your own announcement creations, edits, and publishing actions.';
$activeNav = 'activity_logs.php';

$pdo = get_db();
$activity_logs = [];
$filterUserId = (int)($_GET['user_id'] ?? 0);
$adminUsers = [];

if ($pdo) {
    try {
        if ($isSuper) {
            $adminUsers = $pdo->query("SELECT id, name, role FROM users WHERE role != 'student' ORDER BY name ASC")->fetchAll();
            if ($filterUserId > 0) {
                $stmt = $pdo->prepare("
                    SELECT al.*, u.name AS user_name, u.role AS user_role
                    FROM activity_logs al
                    LEFT JOIN users u ON al.user_id = u.id
                    WHERE al.user_id = ?
                    ORDER BY al.id DESC
                    LIMIT 100
                ");
                $stmt->execute([$filterUserId]);
            } else {
                $stmt = $pdo->query("
                    SELECT al.*, u.name AS user_name, u.role AS user_role
                    FROM activity_logs al
                    LEFT JOIN users u ON al.user_id = u.id
                    ORDER BY al.id DESC
                    LIMIT 100
                ");
            }
            $activity_logs = $stmt->fetchAll();
        } else {
            // Individual admin: strictly their own activity logs only
            $stmt = $pdo->prepare("
                SELECT al.*, u.name AS user_name, u.role AS user_role
                FROM activity_logs al
                LEFT JOIN users u ON al.user_id = u.id
                WHERE al.user_id = ?
                ORDER BY al.id DESC
                LIMIT 100
            ");
            $stmt->execute([(int)$currentUser['id']]);
            $activity_logs = $stmt->fetchAll();
        }
    } catch (Exception $e) {
        $activity_logs = [];
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="content-card">
    <div class="card-header">
        <div class="card-header-left">
            <i class="fa-solid fa-timeline" style="color: var(--primary); font-size: 1.25rem;"></i>
            <h2 class="card-title"><?= $isSuper ? 'Overall System Activity Log' : 'My Activity Log' ?></h2>
            <span class="card-count-badge"><?= count($activity_logs) ?> events</span>
            <span class="badge" style="background: #dcfce7; color: #166534; font-size: 0.72rem;" title="Database triggers prevent modification or deletion">
                <i class="fa-solid fa-lock"></i> Immutable
            </span>
        </div>
        <?php if ($isSuper && !empty($adminUsers)): ?>
            <div class="card-header-right">
                <form method="GET" action="activity_logs.php" style="display: flex; gap: 0.5rem; align-items: center;">
                    <select name="user_id" class="form-select-filter" onchange="this.form.submit()">
                        <option value="0">All Administrators</option>
                        <?php foreach ($adminUsers as $au): ?>
                            <option value="<?= (int)$au['id'] ?>" <?= $filterUserId === (int)$au['id'] ? 'selected' : '' ?>>
                                <?= h($au['name']) ?> (<?= h(format_role_label($au['role'])) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>
        <?php endif; ?>
    </div>

    <div class="card-body">
        <?php if (empty($activity_logs)): ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="fa-regular fa-clock"></i></div>
                <h3 class="empty-state-title">No activity logs recorded yet</h3>
                <p class="empty-state-desc">
                    <?= $isSuper ? 'Administrative activities and publishing events will appear here.' : 'You have not performed any recorded actions yet.' ?>
                </p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th>Timestamp</th>
                            <th>User</th>
                            <th>Role</th>
                            <th>Action</th>
                            <th>Event Description</th>
                            <th>IP Address</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($activity_logs as $log): ?>
                            <tr>
                                <td>
                                    <span title="<?= h($log['created_at'] ?? '') ?>"><?= h(format_datetime($log['created_at'] ?? '')) ?></span>
                                </td>
                                <td>
                                    <strong><?= h($log['user_name'] ?? 'User #' . (int)($log['user_id'] ?? 0)) ?></strong>
                                </td>
                                <td>
                                    <span class="badge" style="background:#e0f2fe; color:#0369a1; font-size:0.7rem;">
                                        <?= h(format_role_label($log['user_role'] ?? 'admin')) ?>
                                    </span>
                                </td>
                                <td>
                                    <code><?= h($log['action'] ?? 'ACTION') ?></code>
                                </td>
                                <td><?= h($log['description'] ?? $log['details'] ?? '') ?></td>
                                <td><span style="font-size:0.75rem; color:#64748b;"><?= h($log['ip_address'] ?? '127.0.0.1') ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
