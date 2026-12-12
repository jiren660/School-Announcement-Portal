<?php
/**
 * Announcement Historical Records (Super Admin Only)
 * Automatically organizes announcements by year so records are preserved across years.
 */

define('APP_INIT', true);
require_once __DIR__ . '/includes/auth.php';
require_specific_role([ROLE_SUPER_ADMIN, 'admin']);

$currentUser = current_user();
$page_title = 'Historical Records';
$page_subtitle = 'Year-based archive of all university, college, office, and department announcements.';
$activeNav = 'historical_records.php';

$pdo = get_db();
if ($pdo) {
    expire_overdue_announcements($pdo);
}

$currentYear = (int)date('Y');
$availableYears = [$currentYear];
$selectedYear = (int)($_GET['year'] ?? $currentYear);
$search = trim($_GET['q'] ?? '');
$filterStatus = trim($_GET['status'] ?? '');

$records = [];
$stats = ['total' => 0, 'published' => 0, 'expired' => 0, 'pending' => 0, 'rejected' => 0, 'views' => 0];

if ($pdo) {
    try {
        $yearRows = $pdo->query("
            SELECT DISTINCT COALESCE(record_year, YEAR(created_at)) AS yr
            FROM announcements
            ORDER BY yr DESC
        ")->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($yearRows)) {
            $availableYears = array_unique(array_merge([$currentYear], array_map('intval', $yearRows)));
            rsort($availableYears);
        }
    } catch (Exception $e) {
        try {
            $yearRows = $pdo->query("
                SELECT DISTINCT COALESCE(record_year, CAST(strftime('%Y', created_at) AS INTEGER)) AS yr
                FROM announcements
                ORDER BY yr DESC
            ")->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($yearRows)) {
                $availableYears = array_unique(array_merge([$currentYear], array_map('intval', $yearRows)));
                rsort($availableYears);
            }
        } catch (Exception $e2) {}
    }

    if (!in_array($selectedYear, $availableYears, true)) {
        $selectedYear = $availableYears[0] ?? $currentYear;
    }

    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $yearExpr = ($driver === 'sqlite')
            ? "COALESCE(a.record_year, CAST(strftime('%Y', a.created_at) AS INTEGER))"
            : "COALESCE(a.record_year, YEAR(a.created_at))";

        // Year stats
        $statStmt = $pdo->prepare("
            SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN a.status IN ('published', 'approved') THEN 1 ELSE 0 END) AS published,
                SUM(CASE WHEN a.status = 'expired' THEN 1 ELSE 0 END) AS expired,
                SUM(CASE WHEN a.status IN ('pending', 'pending_approval') THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN a.status = 'rejected' THEN 1 ELSE 0 END) AS rejected,
                SUM(COALESCE(a.views_count, 0)) AS views
            FROM announcements a
            WHERE {$yearExpr} = ?
        ");
        $statStmt->execute([$selectedYear]);
        $sRow = $statStmt->fetch();
        if ($sRow) {
            $stats = [
                'total' => (int)($sRow['total'] ?? 0),
                'published' => (int)($sRow['published'] ?? 0),
                'expired' => (int)($sRow['expired'] ?? 0),
                'pending' => (int)($sRow['pending'] ?? 0),
                'rejected' => (int)($sRow['rejected'] ?? 0),
                'views' => (int)($sRow['views'] ?? 0),
            ];
        }

        // Fetch records for selected year
        $where = ["{$yearExpr} = ?"];
        $params = [$selectedYear];

        if ($filterStatus !== '') {
            if ($filterStatus === 'published') {
                $where[] = "a.status IN ('published', 'approved')";
            } elseif ($filterStatus === 'pending') {
                $where[] = "a.status IN ('pending', 'pending_approval')";
            } else {
                $where[] = "a.status = ?";
                $params[] = $filterStatus;
            }
        }

        if ($search !== '') {
            $where[] = "(a.title LIKE ? OR a.content LIKE ? OR a.publishing_unit LIKE ? OR a.author_name LIKE ?)";
            $term = "%{$search}%";
            $params = array_merge($params, [$term, $term, $term, $term]);
        }

        $sql = "
            SELECT a.*, u.name AS creator_name, u.email AS creator_email
            FROM announcements a
            LEFT JOIN users u ON a.created_by = u.id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY a.created_at DESC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $records = $stmt->fetchAll();
    } catch (PDOException $e) {
        set_flash('danger', 'Error loading historical records: ' . $e->getMessage());
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<!-- Year Selector & Summary Banner -->
<div class="content-card" style="margin-bottom: 1.5rem;">
    <div class="card-header">
        <div class="card-header-left">
            <i class="fa-solid fa-box-archive" style="color: var(--primary); font-size: 1.25rem;"></i>
            <h2 class="card-title">Yearly Announcement Archive</h2>
        </div>
        <div class="card-header-right" style="display: flex; gap: 0.45rem; flex-wrap: wrap;">
            <?php foreach ($availableYears as $yr): ?>
                <a href="historical_records.php?year=<?= (int)$yr ?>"
                   class="btn btn-sm <?= $yr === $selectedYear ? 'btn-primary' : 'btn-outline' ?>">
                    <i class="fa-regular fa-calendar"></i> <?= (int)$yr ?>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="card-body">
        <div class="metrics-grid" style="margin-bottom: 0;">
            <div class="metric-card">
                <div class="metric-icon-box" style="background: #e0f2fe; color: #0284c7;"><i class="fa-solid fa-bullhorn"></i></div>
                <div class="metric-info">
                    <span class="metric-value"><?= number_format($stats['total']) ?></span>
                    <span class="metric-label"><?= $selectedYear ?> Total Records</span>
                </div>
            </div>
            <div class="metric-card">
                <div class="metric-icon-box icon-approved"><i class="fa-solid fa-circle-check"></i></div>
                <div class="metric-info">
                    <span class="metric-value"><?= number_format($stats['published']) ?></span>
                    <span class="metric-label">Published</span>
                </div>
            </div>
            <div class="metric-card">
                <div class="metric-icon-box" style="background: #fee2e2; color: #dc2626;"><i class="fa-solid fa-hourglass-end"></i></div>
                <div class="metric-info">
                    <span class="metric-value"><?= number_format($stats['expired']) ?></span>
                    <span class="metric-label">Expired</span>
                </div>
            </div>
            <div class="metric-card">
                <div class="metric-icon-box" style="background: #fdf2f8; color: #db2777;"><i class="fa-solid fa-eye"></i></div>
                <div class="metric-info">
                    <span class="metric-value"><?= number_format($stats['views']) ?></span>
                    <span class="metric-label"><?= $selectedYear ?> Total Views</span>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Records Table -->
<div class="content-card">
    <div class="card-header">
        <div class="card-header-left">
            <i class="fa-solid fa-folder-open" style="color: var(--primary);"></i>
            <h2 class="card-title"><?= $selectedYear ?> Historical Records</h2>
            <span class="card-count-badge"><?= count($records) ?> entries</span>
        </div>
    </div>
    <div class="card-body">
        <form method="GET" action="historical_records.php" class="toolbar-bar">
            <input type="hidden" name="year" value="<?= (int)$selectedYear ?>">
            <div class="toolbar-filters">
                <div class="search-input-group">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" name="q" class="form-control-search" placeholder="Search <?= $selectedYear ?> records..." value="<?= h($search) ?>">
                </div>
                <select name="status" class="form-select-filter" onchange="this.form.submit()">
                    <option value="">All Statuses</option>
                    <option value="published" <?= $filterStatus === 'published' ? 'selected' : '' ?>>Published</option>
                    <option value="expired" <?= $filterStatus === 'expired' ? 'selected' : '' ?>>Expired</option>
                    <option value="pending" <?= $filterStatus === 'pending' ? 'selected' : '' ?>>Pending</option>
                    <option value="rejected" <?= $filterStatus === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                    <option value="draft" <?= $filterStatus === 'draft' ? 'selected' : '' ?>>Draft</option>
                </select>
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-filter"></i> Filter</button>
            </div>
        </form>

        <?php if (empty($records)): ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="fa-solid fa-box-open"></i></div>
                <h3 class="empty-state-title">No records found for <?= $selectedYear ?></h3>
                <p class="empty-state-desc">Announcements created in <?= $selectedYear ?> will be stored and preserved under this year automatically.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th>Title &amp; Category</th>
                            <th>Publishing Unit</th>
                            <th>Status</th>
                            <th>Created Date</th>
                            <th>Views</th>
                            <th style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($records as $rec): ?>
                            <tr>
                                <td>
                                    <div style="font-weight: 700; color: var(--text-main);"><?= h($rec['title']) ?></div>
                                    <div style="font-size: 0.76rem; color: var(--text-muted); margin-top: 0.2rem;">
                                        <span class="category-pill"><?= h($rec['category'] ?? 'General') ?></span>
                                    </div>
                                </td>
                                <td><?= h($rec['publishing_unit'] ?: $rec['author_name'] ?: 'Administration') ?></td>
                                <td>
                                    <span class="badge badge-status-<?= h($rec['status'] === 'published' ? 'approved' : $rec['status']) ?>">
                                        <?= h(ucwords(str_replace('_', ' ', $rec['status']))) ?>
                                    </span>
                                </td>
                                <td><?= h(format_datetime($rec['created_at'])) ?></td>
                                <td><?= number_format((int)($rec['views_count'] ?? 0)) ?></td>
                                <td style="text-align: right;">
                                    <button type="button" class="btn btn-outline btn-sm" onclick="openHistModal(<?= h(json_encode($rec)) ?>)">
                                        <i class="fa-solid fa-eye"></i> View
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Historical Record Detail Modal -->
<div class="modal-overlay" id="histModal">
    <div class="modal-dialog">
        <div class="modal-header">
            <h3 class="modal-title" id="histTitle">Record Details</h3>
            <button type="button" class="modal-close" onclick="closeModal('histModal')">&times;</button>
        </div>
        <div class="modal-body">
            <div style="font-size: 0.85rem; color: #64748b; margin-bottom: 0.75rem;" id="histMeta"></div>
            <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 1rem; white-space: pre-wrap; line-height: 1.65;" id="histContent"></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-outline" onclick="closeModal('histModal')">Close</button>
        </div>
    </div>
</div>

<script>
function openHistModal(rec) {
    document.getElementById('histTitle').textContent = rec.title || '';
    document.getElementById('histMeta').textContent = (rec.publishing_unit || rec.author_name || '') + ' • ' + (rec.created_at || '');
    document.getElementById('histContent').textContent = rec.content || rec.summary || '';
    openModal('histModal');
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
