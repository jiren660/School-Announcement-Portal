<?php
/**
 * Role-Scoped Announcements Management
 * Follows Role-Based Access Control from PDF Section 2 & 5.
 */

define('APP_INIT', true);
require_once __DIR__ . '/includes/auth.php';
require_admin();

$currentUser = current_user();
$currentRole = current_user_role();
$assignedUnit = get_user_assigned_unit($currentUser);

$page_title = 'My Announcements';
if ($currentRole === ROLE_COLLEGE_ADMIN) {
    $page_title = 'College Announcements';
} elseif ($currentRole === ROLE_DEPARTMENT_ADMIN) {
    $page_title = 'Department Announcements';
} elseif ($currentRole === ROLE_OFFICE_ADMIN) {
    $page_title = 'Office Announcements';
}
$page_subtitle = 'Manage, edit, track status, and inspect readership for ' . $assignedUnit . '.';
$activeNav = 'my_announcements.php';

$pdo = get_db();

$filter_status = trim($_GET['status'] ?? '');
$filter_audience = trim($_GET['audience'] ?? '');
$search = trim($_GET['q'] ?? '');

$announcements = [];
$total_count = 0;
$published_count = 0;
$pending_count = 0;
$draft_count = 0;

if ($pdo) {
    try {
        expire_overdue_announcements($pdo);

        // Enforce role-based scope: My Announcements strictly shows announcements created by the logged-in user
        $where = ["a.created_by = ?"];
        $params = [$currentUser['id']];

        // Metrics for this scope
        $scopeWhere = implode(' AND ', $where);
        $mStmt = $pdo->prepare("
            SELECT 
                COUNT(*) AS total,
                SUM(CASE WHEN status IN ('approved', 'published') THEN 1 ELSE 0 END) AS published,
                SUM(CASE WHEN status IN ('pending', 'pending_approval') THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN status = 'draft' OR summary LIKE '[Draft]%' THEN 1 ELSE 0 END) AS drafts
            FROM announcements a
            WHERE {$scopeWhere}
        ");
        $mStmt->execute($params);
        $mRow = $mStmt->fetch();
        $total_count = (int)($mRow['total'] ?? 0);
        $published_count = (int)($mRow['published'] ?? 0);
        $pending_count = (int)($mRow['pending'] ?? 0);
        $draft_count = (int)($mRow['drafts'] ?? 0);

        // Additional filter by status
        if ($filter_status === 'published') {
            $where[] = "a.status IN ('approved', 'published')";
        } elseif ($filter_status === 'pending') {
            $where[] = "a.status IN ('pending', 'pending_approval')";
        } elseif ($filter_status === 'draft') {
            $where[] = "(a.status = 'draft' OR a.summary LIKE '[Draft]%')";
        } elseif ($filter_status === 'rejected') {
            $where[] = "a.status = 'rejected'";
        }

        // Filter by audience
        if (!empty($filter_audience) && in_array($filter_audience, ['All', 'Students', 'Faculty', 'Parents'], true)) {
            $where[] = "a.target_audience = ?";
            $params[] = $filter_audience;
        }

        // Filter by search
        if (!empty($search)) {
            $where[] = "(a.title LIKE ? OR a.content LIKE ? OR a.author_name LIKE ?)";
            $term = "%{$search}%";
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }

        $finalWhere = implode(' AND ', $where);
        $sql = "
            SELECT a.*, u.name AS author_real_name, u.email AS author_email,
                   rev.name AS reviewer_name
            FROM announcements a
            LEFT JOIN users u ON a.created_by = u.id
            LEFT JOIN users rev ON a.reviewed_by = rev.id
            WHERE {$finalWhere}
            ORDER BY a.is_pinned DESC, a.created_at DESC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $announcements = $stmt->fetchAll();

    } catch (PDOException $e) {
        set_flash('danger', 'Error loading announcements: ' . $e->getMessage());
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<style>
#myAnnouncementsTable th,
#myAnnouncementsTable td {
    padding: 0.9rem 0.9rem;
}
#myAnnouncementsTable .badge,
#myAnnouncementsTable .category-pill {
    white-space: nowrap;
}
.audience-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
    padding: 0.2rem 0.55rem;
    border-radius: var(--radius-full);
    font-size: 0.72rem;
    font-weight: 700;
    white-space: nowrap;
    border: 1px solid #dbeafe;
}
</style>

<!-- Metric Summary Row -->
<div class="metrics-grid" style="margin-bottom: 1.5rem;">
    <a href="my_announcements.php" class="metric-card">
        <div class="metric-icon-box" style="background:#e0f2fe; color:#0284c7;">
            <i class="fa-solid fa-folder-open"></i>
        </div>
        <div class="metric-info">
            <span class="metric-value"><?= number_format($total_count) ?></span>
            <span class="metric-label">Total In Scope</span>
        </div>
    </a>
    <a href="my_announcements.php?status=published" class="metric-card">
        <div class="metric-icon-box icon-approved">
            <i class="fa-solid fa-globe"></i>
        </div>
        <div class="metric-info">
            <span class="metric-value"><?= number_format($published_count) ?></span>
            <span class="metric-label">Published</span>
        </div>
    </a>
    <a href="my_announcements.php?status=pending" class="metric-card">
        <div class="metric-icon-box icon-pending">
            <i class="fa-solid fa-clock-rotate-left"></i>
        </div>
        <div class="metric-info">
            <span class="metric-value"><?= number_format($pending_count) ?></span>
            <span class="metric-label">Pending / In Review</span>
        </div>
    </a>
    <a href="my_announcements.php?status=draft" class="metric-card">
        <div class="metric-icon-box" style="background:#fef3c7; color:#d97706;">
            <i class="fa-solid fa-file-pen"></i>
        </div>
        <div class="metric-info">
            <span class="metric-value"><?= number_format($draft_count) ?></span>
            <span class="metric-label">Saved Drafts</span>
        </div>
    </a>
</div>

<!-- Announcements Table Container -->
<div class="content-card">
    <div class="card-header">
        <div class="card-header-left">
            <i class="fa-solid fa-list-check" style="color: var(--primary);"></i>
            <h2 class="card-title"><?= h($page_title) ?></h2>
            <span class="card-count-badge"><?= count($announcements) ?> records</span>
        </div>
        <div class="card-header-right">
            <a href="create.php" class="btn btn-primary btn-sm">
                <i class="fa-solid fa-plus"></i> New Announcement
            </a>
        </div>
    </div>

    <div class="card-body">
        <!-- Search and Filter Form -->
        <form method="GET" action="my_announcements.php" class="toolbar-bar">
            <div class="toolbar-filters">
                <div class="search-input-group">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" name="q" class="form-control-search" placeholder="Search title or content..." value="<?= h($search) ?>">
                </div>

                <select name="status" class="form-select-filter" onchange="this.form.submit()" aria-label="Filter by status">
                    <option value="">All Statuses (<?= $total_count ?>)</option>
                    <option value="published" <?= $filter_status === 'published' ? 'selected' : '' ?>>Published (<?= $published_count ?>)</option>
                    <option value="pending" <?= $filter_status === 'pending' ? 'selected' : '' ?>>Pending Review (<?= $pending_count ?>)</option>
                    <option value="draft" <?= $filter_status === 'draft' ? 'selected' : '' ?>>Drafts (<?= $draft_count ?>)</option>
                    <option value="rejected" <?= $filter_status === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                </select>

                <select name="audience" class="form-select-filter" onchange="this.form.submit()" aria-label="Filter by target audience">
                    <option value="">All Audiences</option>
                    <option value="All" <?= $filter_audience === 'All' ? 'selected' : '' ?>>All Campus Members</option>
                    <option value="Students" <?= $filter_audience === 'Students' ? 'selected' : '' ?>>Students Only</option>
                    <option value="Faculty" <?= $filter_audience === 'Faculty' ? 'selected' : '' ?>>Faculty &amp; Staff</option>
                    <option value="Parents" <?= $filter_audience === 'Parents' ? 'selected' : '' ?>>Parents &amp; Guardians</option>
                </select>

                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="fa-solid fa-filter"></i> Filter
                </button>
                <?php if (!empty($search) || !empty($filter_status) || !empty($filter_audience)): ?>
                    <a href="my_announcements.php" class="btn btn-outline btn-sm">
                        <i class="fa-solid fa-rotate-left"></i> Reset
                    </a>
                <?php endif; ?>
            </div>
        </form>

        <?php if (empty($announcements)): ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="fa-regular fa-folder-open"></i></div>
                <h3 class="empty-state-title">No announcements found</h3>
                <p class="empty-state-desc">No announcements matched your search or status filter within <?= h($assignedUnit) ?>.</p>
                <div style="margin-top: 1rem;">
                    <a href="create.php" class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i> Create Announcement</a>
                </div>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="admin-table" id="myAnnouncementsTable">
                    <thead>
                        <tr>
                            <th style="min-width: 240px;">Announcement Title</th>
                            <th>Category &amp; Audience</th>
                            <th>Publishing Scope</th>
                            <th>Status</th>
                            <th style="white-space: nowrap;">Date</th>
                            <th style="text-align: right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($announcements as $ann): ?>
                            <?php
                            $aud = trim((string)($ann['target_audience'] ?? 'All'));
                            if ($aud === '') $aud = 'All';
                            $audLabels = [
                                'All' => ['All Campus', 'fa-users', '#eff6ff', '#1d4ed8', '#dbeafe'],
                                'Students' => ['Students', 'fa-user-graduate', '#ecfeff', '#0e7490', '#cffafe'],
                                'Faculty' => ['Faculty & Staff', 'fa-chalkboard-user', '#f5f3ff', '#6d28d9', '#ede9fe'],
                                'Parents' => ['Parents', 'fa-people-roof', '#fffbeb', '#b45309', '#fde68a'],
                            ];
                            $audMeta = $audLabels[$aud] ?? [$aud, 'fa-users', '#f1f5f9', '#334155', '#e2e8f0'];
                            $scopeText = !empty($ann['publishing_unit']) ? $ann['publishing_unit'] : ($ann['author_name'] ?? $assignedUnit);
                            ?>
                            <tr>
                                <td>
                                    <div style="font-weight: 700; color: var(--text-main); font-size: 0.94rem; line-height: 1.38;">
                                        <?= h($ann['title']) ?>
                                    </div>
                                    <?php if (!empty($ann['is_urgent']) || !empty($ann['is_pinned'])): ?>
                                        <div style="display: flex; align-items: center; gap: 0.35rem; flex-wrap: wrap; margin-top: 0.3rem;">
                                            <?php if (!empty($ann['is_urgent'])): ?>
                                                <span class="badge" style="background:#fee2e2; color:#b91c1c; font-size:0.68rem;">
                                                    <i class="fa-solid fa-triangle-exclamation"></i> Urgent
                                                </span>
                                            <?php endif; ?>
                                            <?php if (!empty($ann['is_pinned'])): ?>
                                                <span class="badge" style="background:#e0f2fe; color:#0369a1; font-size:0.68rem;">
                                                    <i class="fa-solid fa-thumbtack"></i> Pinned
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div style="display: flex; flex-direction: column; align-items: flex-start; gap: 0.35rem;">
                                        <span class="category-pill"><?= h($ann['category'] ?? 'General') ?></span>
                                        <span class="audience-pill" style="background: <?= $audMeta[2] ?>; color: <?= $audMeta[3] ?>; border-color: <?= $audMeta[4] ?>;">
                                            <i class="fa-solid <?= $audMeta[1] ?>"></i> <?= h($audMeta[0]) ?>
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <div style="font-size: 0.84rem; font-weight: 600; color: #334155; line-height: 1.35; max-width: 240px;">
                                        <?= h($scopeText) ?>
                                    </div>
                                </td>
                                <td>
                                    <?php
                                    $st = strtolower($ann['status']);
                                    $is_draft = ($st === 'draft') || (strpos($ann['summary'] ?? '', '[Draft]') === 0);
                                    $badgeClass = 'badge-status-pending';
                                    $statusIcon = 'fa-clock-rotate-left';
                                    $displayStatus = 'Pending Approval';

                                    if ($is_draft) {
                                        $badgeClass = 'badge';
                                        $statusIcon = 'fa-file-pen';
                                        $displayStatus = 'Draft';
                                    } elseif (in_array($st, ['approved', 'published'], true)) {
                                        $badgeClass = 'badge-status-approved';
                                        $statusIcon = 'fa-circle-check';
                                        $displayStatus = 'Published';
                                    } elseif ($st === 'rejected') {
                                        $badgeClass = 'badge-status-rejected';
                                        $statusIcon = 'fa-ban';
                                        $displayStatus = 'Rejected';
                                    } elseif ($st === 'expired') {
                                        $badgeClass = 'badge-status-rejected';
                                        $statusIcon = 'fa-hourglass-end';
                                        $displayStatus = 'Expired';
                                    }
                                    ?>
                                    <span class="badge <?= $badgeClass ?>" <?= $is_draft ? 'style="background:#fef3c7; color:#d97706;"' : '' ?>>
                                        <i class="fa-solid <?= $statusIcon ?>"></i> <?= $displayStatus ?>
                                    </span>
                                </td>
                                <td style="white-space: nowrap; font-size: 0.84rem; color: var(--text-muted);">
                                    <span title="<?= h(format_datetime($ann['created_at'])) ?>">
                                        <?= h(time_ago($ann['created_at'])) ?>
                                    </span>
                                </td>
                                <td style="text-align: right; white-space: nowrap;">
                                    <div class="action-buttons" style="display: inline-flex; align-items: center; gap: 0.35rem; justify-content: flex-end;">
                                        <a href="edit.php?id=<?= (int)$ann['id'] ?>" class="btn btn-outline btn-sm" title="Edit Announcement">
                                            <i class="fa-solid fa-pen-to-square"></i> Edit
                                        </a>
                                        <button type="button" class="btn-icon" style="color: #dc2626; border-color: #fecaca; background: #fef2f2;" onclick="confirmDelete(<?= (int)$ann['id'] ?>, <?= h(json_encode($ann['title'])) ?>)" title="Delete Announcement">
                                            <i class="fa-solid fa-trash"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal-overlay" id="deleteModal">
    <div class="modal-dialog" style="max-width: 440px;">
        <form method="POST" action="delete.php">
            <?= csrf_field() ?>
            <input type="hidden" name="id" id="deleteId">
            <div class="modal-header">
                <h3 class="modal-title" style="color: var(--danger);"><i class="fa-solid fa-trash"></i> Delete Announcement</h3>
                <button type="button" class="modal-close" onclick="closeModal('deleteModal')">&times;</button>
            </div>
            <div class="modal-body">
                <p>Are you sure you want to permanently delete this announcement?</p>
                <div style="padding: 0.75rem 1rem; background: #fff1f2; border: 1px solid #fecdd3; border-radius: var(--radius-md); font-weight: 600; color: #9f1239; margin-top: 0.75rem;" id="deleteTitle"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('deleteModal')">Cancel</button>
                <button type="submit" class="btn btn-danger">Yes, Delete</button>
            </div>
        </form>
    </div>
</div>

<script>
function confirmDelete(id, title) {
    document.getElementById('deleteId').value = id;
    document.getElementById('deleteTitle').textContent = title;
    openModal('deleteModal');
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
