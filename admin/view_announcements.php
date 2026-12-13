<?php
/**
 * View Approved Announcements Page
 * Table of approved announcements with live search, category filtering, and pagination.
 */

define('APP_INIT', true);
require_once __DIR__ . '/includes/auth.php';
require_admin();

$currentUser = current_user();

$page_title = 'View Announcements';
$page_subtitle = 'List of all approved announcements currently published to the school portal.';
$activeNav = 'view_announcements.php';

$pdo = get_db();

// Handle Super Admin Expiration Override / Extension
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'extend_expiration') {
    if (!is_super_admin()) {
        set_flash('danger', 'Unauthorized. Only Super Administrators can override or extend announcement expiration.');
    } elseif (!verify_csrf_token()) {
        set_flash('danger', 'Security validation failed.');
    } elseif ($pdo) {
        $annId = (int)($_POST['id'] ?? 0);
        $mode = trim($_POST['extend_mode'] ?? 'add_2m');
        $customDate = trim($_POST['custom_expires_at'] ?? '');

        if ($annId <= 0) {
            set_flash('danger', 'Invalid announcement ID.');
        } else {
            try {
                $curStmt = $pdo->prepare("SELECT id, title, status, expires_at FROM announcements WHERE id = ? LIMIT 1");
                $curStmt->execute([$annId]);
                $targetAnn = $curStmt->fetch();

                if (!$targetAnn) {
                    set_flash('danger', 'Announcement not found.');
                } else {
                    $newExpiresAt = null;
                    $nowTs = time();
                    $baseTs = (!empty($targetAnn['expires_at']) && strtotime($targetAnn['expires_at']) > $nowTs)
                        ? strtotime($targetAnn['expires_at'])
                        : $nowTs;

                    if ($mode === 'never') {
                        $newExpiresAt = null;
                    } elseif ($mode === 'add_1m') {
                        $newExpiresAt = date('Y-m-d H:i:s', strtotime('+1 month', $baseTs));
                    } elseif ($mode === 'add_2m') {
                        $newExpiresAt = date('Y-m-d H:i:s', strtotime('+2 months', $baseTs));
                    } elseif ($mode === 'add_6m') {
                        $newExpiresAt = date('Y-m-d H:i:s', strtotime('+6 months', $baseTs));
                    } elseif ($mode === 'custom' && !empty($customDate)) {
                        $parsed = strtotime($customDate);
                        if (!$parsed) {
                            set_flash('danger', 'Invalid custom expiration date provided.');
                            header('Location: view_announcements.php?' . http_build_query($_GET));
                            exit;
                        }
                        $newExpiresAt = date('Y-m-d H:i:s', $parsed);
                    } else {
                        $newExpiresAt = calculate_default_expires_at();
                    }

                    // Restore expired announcements back to published if new expiration is in the future or never expires
                    $newStatus = $targetAnn['status'];
                    if ($newStatus === 'expired' && ($newExpiresAt === null || strtotime($newExpiresAt) > $nowTs)) {
                        $newStatus = 'published';
                    } elseif ($newExpiresAt !== null && strtotime($newExpiresAt) <= $nowTs && in_array($newStatus, ['published', 'approved'], true)) {
                        $newStatus = 'expired';
                    }

                    $upd = $pdo->prepare("UPDATE announcements SET expires_at = ?, status = ?, updated_at = ? WHERE id = ?");
                    $upd->execute([$newExpiresAt, $newStatus, date('Y-m-d H:i:s'), $annId]);

                    try {
                        $desc = 'Super Admin updated expiration for announcement #' . $annId . ' to ' . ($newExpiresAt ?? 'Never Expires');
                        $pdo->prepare("INSERT INTO activity_logs (user_id, action, description, ip_address, created_at) VALUES (?, 'expiration_override', ?, ?, NOW())")
                            ->execute([$currentUser['id'], $desc, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
                    } catch (Exception $e) {}

                    set_flash('success', 'Expiration updated for "' . h($targetAnn['title']) . '" (' . ($newExpiresAt ? format_datetime($newExpiresAt) : 'Never Expires') . ').');
                }
            } catch (PDOException $e) {
                set_flash('danger', 'Database error updating expiration: ' . $e->getMessage());
            }
        }
    }
    header('Location: view_announcements.php?' . http_build_query($_GET));
    exit;
}

if ($pdo) {
    expire_overdue_announcements($pdo);
}

// Search and Filter parameters
$search = trim($_GET['q'] ?? '');
$filter_category = trim($_GET['cat'] ?? '');
$filter_audience = trim($_GET['audience'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 8;
$offset = ($page - 1) * $per_page;

$announcements = [];
$categories = [];
$total_count = 0;

if ($pdo) {
    try {
        // Fetch categories for the filter dropdown
        $categories = $pdo->query("SELECT DISTINCT category FROM announcements WHERE status IN ('approved', 'published') AND category IS NOT NULL ORDER BY category ASC")->fetchAll(PDO::FETCH_COLUMN);
        
        // Base query
        $status_param = trim($_GET['status'] ?? '');
        if ($status_param === 'pending') {
            $where = ["a.status IN ('pending', 'pending_approval')"];
        } elseif ($status_param === 'rejected') {
            $where = ["a.status = 'rejected'"];
        } elseif ($status_param === 'expired') {
            $where = ["a.status = 'expired'"];
        } elseif ($status_param === 'all') {
            $where = ["1=1"];
        } else {
            $where = ["a.status IN ('approved', 'published')"];
        }
        $params = [];

        if (!empty($search)) {
            $where[] = "(a.title LIKE ? OR a.content LIKE ? OR u.name LIKE ?)";
            $searchTerm = "%{$search}%";
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }

        if (!empty($filter_category)) {
            $where[] = "a.category = ?";
            $params[] = $filter_category;
        }

        if (!empty($filter_audience) && in_array($filter_audience, ['All', 'Students', 'Faculty', 'Parents'], true)) {
            $where[] = "a.target_audience = ?";
            $params[] = $filter_audience;
        }

        if (!is_super_admin()) {
            $where[] = "a.created_by = ?";
            $params[] = $currentUser['id'];
        }

        $whereClause = implode(' AND ', $where);

        // Count total matching records
        $countSql = "
            SELECT COUNT(*) 
            FROM announcements a
            LEFT JOIN users u ON a.created_by = u.id
            WHERE {$whereClause}
        ";
        $countStmt = $pdo->prepare($countSql);
        $countStmt->execute($params);
        $total_count = (int)$countStmt->fetchColumn();

        // Fetch paginated records
        $fetchSql = "
            SELECT a.*, 
                   u.name AS author_name, u.email AS author_email,
                   rev.name AS reviewer_name
            FROM announcements a
            LEFT JOIN users u ON a.created_by = u.id
            LEFT JOIN users rev ON a.reviewed_by = rev.id
            WHERE {$whereClause}
            ORDER BY a.is_pinned DESC, a.created_at DESC
            LIMIT ? OFFSET ?
        ";
        $fetchParams = array_merge($params, [$per_page, $offset]);
        $fetchStmt = $pdo->prepare($fetchSql);
        $fetchStmt->execute($fetchParams);
        $announcements = $fetchStmt->fetchAll();

        // Attach images
        $imgStmt = $pdo->query("SELECT announcement_id, image_path FROM announcement_images ORDER BY id ASC");
        $all_images = [];
        foreach ($imgStmt->fetchAll() as $im) {
            $all_images[$im['announcement_id']][] = $im['image_path'];
        }

        foreach ($announcements as &$annItem) {
            $annItem['images'] = $all_images[$annItem['id']] ?? (!empty($annItem['image_path']) ? [$annItem['image_path']] : []);
        }
        unset($annItem);

    } catch (PDOException $e) {
        set_flash('danger', 'Error retrieving announcements: ' . $e->getMessage());
    }
}

$total_pages = ceil($total_count / $per_page);
$status_param = $status_param ?? trim($_GET['status'] ?? '');
$hasActiveFilters = (!empty($search) || !empty($filter_category) || !empty($filter_audience) || (!empty($status_param) && $status_param !== 'published'));
$cardHeadingMap = [
    'all' => ['All Announcements', 'fa-bullhorn', 'var(--primary)'],
    'pending' => ['Pending Announcements', 'fa-clock-rotate-left', '#d97706'],
    'expired' => ['Expired Announcements', 'fa-hourglass-end', '#dc2626'],
    'rejected' => ['Rejected Announcements', 'fa-circle-xmark', '#dc2626'],
];
$cardHeaderMeta = $cardHeadingMap[$status_param] ?? ['Approved Announcements', 'fa-circle-check', 'var(--success)'];

require_once __DIR__ . '/includes/header.php';
?>

<style>
#approvedAnnouncementsTable th,
#approvedAnnouncementsTable td {
    padding: 0.9rem 0.85rem;
}
#approvedAnnouncementsTable .ann-title-link {
    font-weight: 700;
    color: var(--text-main);
    font-size: 0.94rem;
    line-height: 1.38;
    cursor: pointer;
    transition: color 0.15s ease;
}
#approvedAnnouncementsTable .ann-title-link:hover {
    color: var(--primary);
}
.audience-pill {
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
    padding: 0.2rem 0.55rem;
    border-radius: var(--radius-full);
    font-size: 0.72rem;
    font-weight: 700;
    background: #eff6ff;
    color: #1d4ed8;
    border: 1px solid #dbeafe;
    white-space: nowrap;
}
</style>

<div class="content-card">
    <div class="card-header">
        <div class="card-header-left">
            <i class="fa-solid <?= $cardHeaderMeta[1] ?>" style="color: <?= $cardHeaderMeta[2] ?>; font-size: 1.25rem;"></i>
            <h2 class="card-title"><?= h($cardHeaderMeta[0]) ?></h2>
            <span class="card-count-badge"><?= $total_count ?> total</span>
        </div>
        <div class="card-header-right">
            <a href="../index.php" target="_blank" class="btn btn-outline btn-sm">
                <i class="fa-solid fa-arrow-up-right-from-square"></i> Open Live Public View
            </a>
        </div>
    </div>

    <div class="card-body">
        <!-- Search & Filter Bar -->
        <form method="GET" action="view_announcements.php" class="toolbar-bar">
            <div class="toolbar-filters">
                <!-- Search Input -->
                <div class="search-input-group" style="min-width: 220px;">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" name="q" class="form-control-search" placeholder="Search by title, author, content..." value="<?= h($search) ?>">
                </div>

                <!-- Status Filter -->
                <select name="status" class="form-select-filter" onchange="this.form.submit()" aria-label="Filter by status">
                    <option value="published" <?= ($status_param === '' || $status_param === 'published') ? 'selected' : '' ?>>Published / Approved</option>
                    <option value="expired" <?= $status_param === 'expired' ? 'selected' : '' ?>>Expired</option>
                    <option value="pending" <?= $status_param === 'pending' ? 'selected' : '' ?>>Pending</option>
                    <option value="rejected" <?= $status_param === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                    <option value="all" <?= $status_param === 'all' ? 'selected' : '' ?>>All Statuses</option>
                </select>

                <!-- Category Filter -->
                <select name="cat" class="form-select-filter" onchange="this.form.submit()" aria-label="Filter by category">
                    <option value="">All Categories</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= h($cat) ?>" <?= $filter_category === $cat ? 'selected' : '' ?>>
                            <?= h($cat) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <!-- Target Audience Filter -->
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

                <?php if ($hasActiveFilters): ?>
                    <a href="view_announcements.php" class="btn btn-outline btn-sm" title="Clear filters">
                        <i class="fa-solid fa-rotate-left"></i> Reset
                    </a>
                <?php endif; ?>
            </div>
        </form>

        <!-- Announcements Table -->
        <?php if (empty($announcements)): ?>
            <div class="empty-state">
                <div class="empty-state-icon">
                    <i class="fa-solid fa-file-magnifying-glass"></i>
                </div>
                <h3 class="empty-state-title">No announcements found</h3>
                <p class="empty-state-desc">
                    <?= $hasActiveFilters ? 'No results matched your search or filter selection. Try clearing the filters.' : 'There are currently no announcements matching this status.' ?>
                </p>
                <?php if ($hasActiveFilters): ?>
                    <div style="margin-top: 1rem;">
                        <a href="view_announcements.php" class="btn btn-outline btn-sm">Clear All Filters</a>
                    </div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="admin-table" id="approvedAnnouncementsTable">
                    <thead>
                        <tr>
                            <th style="min-width: 260px;">Announcement</th>
                            <th>Category &amp; Audience</th>
                            <th>Author &amp; Review</th>
                            <th style="text-align: center;">Views</th>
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
                            ?>
                            <tr>
                                <td>
                                    <div class="ann-title-link" onclick="viewAnnouncementModal(<?= h(json_encode($ann)) ?>)">
                                        <?= h($ann['title']) ?>
                                    </div>
                                    <div style="font-size: 0.78rem; color: var(--text-muted); margin-top: 0.35rem; display: flex; gap: 0.4rem; align-items: center; flex-wrap: wrap;">
                                        <span><i class="fa-regular fa-calendar"></i> <?= h(date('M j, Y · g:i A', strtotime($ann['created_at']))) ?></span>
                                        <?php if ($status_param === 'all'): ?>
                                            <?php
                                            $st = $ann['status'] ?? 'pending';
                                            $stBadge = ($st === 'published' || $st === 'approved') ? 'badge-status-approved' : (($st === 'rejected' || $st === 'expired') ? 'badge-status-rejected' : 'badge-status-pending');
                                            ?>
                                            <span class="badge <?= $stBadge ?>" style="font-size: 0.68rem;"><?= h(ucwords(str_replace('_', ' ', $st))) ?></span>
                                        <?php endif; ?>
                                        <?php if (($ann['status'] ?? '') === 'expired'): ?>
                                            <span class="badge" style="background: #fee2e2; color: #b91c1c; font-size: 0.68rem;">
                                                <i class="fa-solid fa-hourglass-end"></i> Expired<?= !empty($ann['expires_at']) ? ' (' . h(date('M j, Y', strtotime($ann['expires_at']))) . ')' : '' ?>
                                            </span>
                                        <?php elseif (!empty($ann['expires_at'])): ?>
                                            <span class="badge" style="background: #f1f5f9; color: #475569; font-size: 0.68rem;">
                                                <i class="fa-solid fa-hourglass-half"></i> Exp: <?= h(date('M j, Y', strtotime($ann['expires_at']))) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="badge" style="background: #dcfce7; color: #166534; font-size: 0.68rem;">
                                                <i class="fa-solid fa-infinity"></i> No Expiry
                                            </span>
                                        <?php endif; ?>
                                        <?php if (!empty($ann['is_urgent'])): ?>
                                            <span class="badge" style="background: #fee2e2; color: #b91c1c; font-size: 0.68rem;">Urgent</span>
                                        <?php endif; ?>
                                        <?php if (!empty($ann['is_pinned'])): ?>
                                            <span class="badge" style="background: #e0f2fe; color: #0284c7; font-size: 0.68rem;">Pinned</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <div style="display: flex; flex-direction: column; align-items: flex-start; gap: 0.35rem;">
                                        <span class="category-pill" style="white-space: nowrap;"><?= h($ann['category'] ?? 'General') ?></span>
                                        <span class="audience-pill" style="background: <?= $audMeta[2] ?>; color: <?= $audMeta[3] ?>; border-color: <?= $audMeta[4] ?>;">
                                            <i class="fa-solid <?= $audMeta[1] ?>"></i> <?= h($audMeta[0]) ?>
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <?php 
                                    $isAuthorMe = ((int)($ann['created_by'] ?? 0) === (int)$currentUser['id']) ||
                                                  (!empty($ann['author_email']) && strcasecmp($ann['author_email'], $currentUser['email'] ?? '') === 0);
                                    $isReviewerMe = ((int)($ann['reviewed_by'] ?? 0) === (int)$currentUser['id']) || 
                                                    ($isAuthorMe && empty($ann['reviewed_by'])) ||
                                                    (is_super_admin() && !empty($ann['reviewed_by']) && (int)$ann['reviewed_by'] === (int)$currentUser['id']);
                                    ?>
                                    <div style="display: flex; flex-direction: column; gap: 0.2rem;">
                                        <?php if ($isAuthorMe): ?>
                                            <div style="font-weight: 700; color: #0284c7; font-size: 0.86rem; display: flex; align-items: center; gap: 0.35rem;">
                                                <i class="fa-solid fa-user-check"></i> You
                                            </div>
                                        <?php else: ?>
                                            <div style="font-weight: 600; font-size: 0.86rem; color: var(--text-main);"><?= h($ann['author_name'] ?? 'Announcer') ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($ann['publishing_unit'])): ?>
                                            <div style="font-size: 0.74rem; color: var(--text-muted); max-width: 210px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?= h($ann['publishing_unit']) ?>">
                                                <?= h($ann['publishing_unit']) ?>
                                            </div>
                                        <?php elseif (!empty($ann['author_email'])): ?>
                                            <div style="font-size: 0.74rem; color: var(--text-muted);"><?= h($ann['author_email']) ?></div>
                                        <?php endif; ?>
                                        <div style="font-size: 0.72rem; color: #64748b; display: flex; align-items: center; gap: 0.3rem; margin-top: 0.1rem;">
                                            <i class="fa-solid fa-circle-check" style="color: #059669;"></i>
                                            <span>
                                                <?= $isReviewerMe ? 'Approved by You' : ('Reviewed by ' . h($ann['reviewer_name'] ?? 'Admin')) ?>
                                                <?= !empty($ann['reviewed_at']) ? ' · ' . h(time_ago($ann['reviewed_at'])) : '' ?>
                                            </span>
                                        </div>
                                    </div>
                                </td>
                                <td style="text-align: center; white-space: nowrap;">
                                    <span style="display: inline-flex; align-items: center; gap: 0.35rem; font-size: 0.84rem; color: var(--text-muted); font-weight: 600;">
                                        <i class="fa-regular fa-eye"></i> <?= number_format($ann['views_count'] ?? 0) ?>
                                    </span>
                                </td>
                                <td style="text-align: right; white-space: nowrap;">
                                    <div class="action-buttons" style="display: inline-flex; align-items: center; gap: 0.35rem; justify-content: flex-end;">
                                        <button type="button" class="btn btn-outline btn-sm" onclick="viewAnnouncementModal(<?= h(json_encode($ann)) ?>)" title="View Announcement">
                                            <i class="fa-solid fa-eye"></i> View
                                        </button>
                                        <?php if (is_super_admin()): ?>
                                            <button type="button" class="btn-icon" style="color: #7c3aed; border-color: #ddd6fe; background: #faf5ff;" onclick="openExpirationModal(<?= (int)$ann['id'] ?>, <?= h(json_encode($ann['title'])) ?>, <?= h(json_encode($ann['expires_at'] ?? '')) ?>)" title="Override / Extend Expiration">
                                                <i class="fa-solid fa-hourglass-half"></i>
                                            </button>
                                        <?php endif; ?>
                                        <?php if (can_manage_announcement($currentUser, $ann)): ?>
                                            <a href="edit.php?id=<?= (int)$ann['id'] ?>" class="btn-icon" style="color: #0284c7; border-color: #bae6fd; background: #f0f9ff;" title="Edit Announcement">
                                                <i class="fa-solid fa-pen-to-square"></i>
                                            </a>
                                            <?php if (($ann['status'] ?? '') !== 'expired'): ?>
                                                <button type="button" class="btn-icon" style="color: #dc2626; border-color: #fecaca; background: #fef2f2;" onclick="openDeleteAnnModal(<?= (int)$ann['id'] ?>, <?= h(json_encode($ann['title'])) ?>)" title="Delete Announcement">
                                                    <i class="fa-solid fa-trash"></i>
                                                </button>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Pagination Controls -->
            <?php if ($total_pages > 1): ?>
                <div class="pagination-wrapper">
                    <div>
                        Showing <?= $offset + 1 ?> to <?= min($offset + $per_page, $total_count) ?> of <?= $total_count ?> announcements
                    </div>
                    <ul class="pagination-links">
                        <!-- Prev -->
                        <li class="page-item <?= ($page <= 1) ? 'disabled' : '' ?>">
                            <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $page - 1])) ?>">
                                <i class="fa-solid fa-chevron-left"></i>
                            </a>
                        </li>

                        <!-- Page numbers -->
                        <?php for ($p = 1; $p <= $total_pages; $p++): ?>
                            <li class="page-item <?= ($p === $page) ? 'active' : '' ?>">
                                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $p])) ?>">
                                    <?= $p ?>
                                </a>
                            </li>
                        <?php endfor; ?>

                        <!-- Next -->
                        <li class="page-item <?= ($page >= $total_pages) ? 'disabled' : '' ?>">
                            <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $page + 1])) ?>">
                                <i class="fa-solid fa-chevron-right"></i>
                            </a>
                        </li>
                    </ul>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<!-- View Announcement Modal -->
<div class="modal-overlay" id="announcementModal">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title">Approved Announcement Details</h3>
            <button type="button" class="modal-close" onclick="closeModal('announcementModal')">&times;</button>
        </div>
        <div class="modal-body">
            <div style="display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap; margin-bottom: 1rem;">
                <span class="category-pill" id="modalCat">Category</span>
                <span class="audience-pill" id="modalAudience"><i class="fa-solid fa-users"></i> All</span>
                <span class="badge badge-status-approved"><i class="fa-solid fa-check"></i> Approved</span>
                <span style="font-size: 0.8rem; color: var(--text-muted); margin-left: auto;" id="modalDate"></span>
            </div>

            <h2 style="font-size: 1.25rem; font-weight: 800; color: var(--text-main); margin-bottom: 0.75rem;" id="modalTitle"></h2>

            <!-- Photo Slider Carousel -->
            <div id="approvedModalCarouselContainer"></div>

            <div style="background: #f8fafc; border: 1px solid var(--card-border); border-radius: var(--radius-md); padding: 0.85rem 1rem; margin-bottom: 1.25rem; font-size: 0.85rem;">
                <div style="margin-bottom: 0.25rem;"><strong>Author:</strong> <span id="modalAuthor"></span></div>
                <div><strong>Reviewed By:</strong> <span id="modalReviewer"></span></div>
            </div>

            <div class="form-group">
                <label class="form-label">Full Content</label>
                <div style="background: #ffffff; border: 1px solid var(--card-border); border-radius: var(--radius-md); padding: 1.25rem; font-size: 0.95rem; line-height: 1.65; white-space: pre-wrap;" id="modalContent"></div>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-outline" onclick="closeModal('announcementModal')">Close</button>
        </div>
    </div>
</div>

<?php if (is_super_admin()): ?>
<!-- Super Admin Expiration Override / Extend Modal -->
<div class="modal-overlay" id="expirationOverrideModal">
    <div class="modal-dialog" style="max-width: 480px;">
        <form method="POST" action="view_announcements.php?<?= h(http_build_query($_GET)) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="extend_expiration">
            <input type="hidden" name="id" id="exp_ann_id">

            <div class="modal-header">
                <h3 class="modal-title">
                    <i class="fa-solid fa-hourglass-half" style="color: #7c3aed;"></i> Override / Extend Expiration
                </h3>
                <button type="button" class="modal-close" onclick="closeModal('expirationOverrideModal')">&times;</button>
            </div>
            <div class="modal-body">
                <p style="font-size: 0.88rem; margin-bottom: 0.75rem;">
                    Announcement: <strong id="exp_ann_title"></strong>
                </p>
                <p style="font-size: 0.8rem; color: var(--text-muted); margin-bottom: 1rem;">
                    Current expiration: <strong id="exp_current_display">None</strong>
                </p>

                <div class="form-group">
                    <label class="form-label">Expiration Action</label>
                    <select name="extend_mode" id="exp_mode_select" class="form-control" onchange="document.getElementById('exp_custom_wrap').style.display = (this.value === 'custom') ? 'block' : 'none';">
                        <option value="add_1m">Extend by +1 Month</option>
                        <option value="add_2m" selected>Extend by +2 Months (Default Period)</option>
                        <option value="add_6m">Extend by +6 Months</option>
                        <option value="custom">Set Custom Expiration Date &amp; Time</option>
                        <option value="never">Override: Never Expire</option>
                    </select>
                </div>

                <div class="form-group" id="exp_custom_wrap" style="display: none;">
                    <label class="form-label">Custom Expiration Date &amp; Time</label>
                    <input type="datetime-local" name="custom_expires_at" id="exp_custom_input" class="form-control" value="<?= date('Y-m-d\TH:i', strtotime('+2 months')) ?>">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('expirationOverrideModal')">Cancel</button>
                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-check"></i> Apply Expiration
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Delete Announcement Confirmation Modal -->
<div class="modal-overlay" id="deleteAnnModal">
    <div class="modal-dialog" style="max-width: 460px;">
        <div class="modal-header">
            <h3 class="modal-title" style="color: var(--danger);"><i class="fa-solid fa-trash"></i> Delete Announcement</h3>
            <button type="button" class="modal-close" onclick="closeModal('deleteAnnModal')">&times;</button>
        </div>
        <div class="modal-body" style="padding: 1.5rem 1.25rem;">
            <div style="width: 52px; height: 52px; border-radius: 50%; background: #fef2f2; color: #dc2626; font-size: 1.4rem; display: flex; align-items: center; justify-content: center; margin: 0 auto 1rem; border: 1px solid #fee2e2;">
                <i class="fa-solid fa-triangle-exclamation"></i>
            </div>
            <h4 style="font-size: 1.05rem; font-weight: 800; color: #0f172a; text-align: center; margin-bottom: 0.5rem;">
                Are you sure you want to delete this announcement?
            </h4>
            <div id="deleteAnnTitleDisplay" style="padding: 0.75rem 1rem; border-radius: var(--radius-md); background: #fef2f2; border: 1px solid #fee2e2; color: #991b1b; font-size: 0.85rem; font-weight: 700; text-align: center;"></div>
        </div>
        <div class="modal-footer" style="display: flex; gap: 0.75rem; justify-content: flex-end; background: #f8fafc; padding: 1rem 1.25rem; border-top: 1px solid #e2e8f0;">
            <button type="button" class="btn btn-outline" onclick="closeModal('deleteAnnModal')">Cancel</button>
            <a href="#" id="deleteAnnConfirmLink" class="btn btn-danger"><i class="fa-solid fa-trash"></i> Delete</a>
        </div>
    </div>
</div>

<script>
function openDeleteAnnModal(id, title) {
    document.getElementById('deleteAnnTitleDisplay').textContent = title || 'Selected announcement';
    document.getElementById('deleteAnnConfirmLink').href = 'delete.php?id=' + encodeURIComponent(id);
    openModal('deleteAnnModal');
}

function openExpirationModal(id, title, currentExpiresAt) {
    document.getElementById('exp_ann_id').value = id;
    document.getElementById('exp_ann_title').textContent = title || '';
    document.getElementById('exp_current_display').textContent = currentExpiresAt ? currentExpiresAt : 'No Expiration (Never Expires)';
    document.getElementById('exp_mode_select').value = 'add_2m';
    document.getElementById('exp_custom_wrap').style.display = 'none';
    openModal('expirationOverrideModal');
}

function viewAnnouncementModal(ann) {
    document.getElementById('modalTitle').textContent = ann.title || '';
    document.getElementById('modalCat').textContent = ann.category || 'General';
    document.getElementById('modalAudience').innerHTML = '<i class="fa-solid fa-users"></i> ' + (ann.target_audience || 'All');
    document.getElementById('modalDate').textContent = 'Created: ' + (ann.created_at || '');
    document.getElementById('modalAuthor').textContent = (ann.author_name || 'Announcer') + (ann.author_email ? ' (' + ann.author_email + ')' : '');
    document.getElementById('modalReviewer').textContent = (ann.reviewer_name || 'Admin') + (ann.reviewed_at ? ' on ' + ann.reviewed_at : '');
    document.getElementById('modalContent').textContent = ann.content || ann.summary || '';

    // Render Photo Slider Carousel
    window.renderInstagramCarousel(ann.images || [], 'approvedModalCarouselContainer', '../');

    openModal('announcementModal');
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

