<?php
/**
 * Super Admin Analytics Dashboard
 * Displays Overall Analytics (top), College Analytics, and Office Analytics with Year Filter.
 */

define('APP_INIT', true);
require_once __DIR__ . '/includes/auth.php';
require_specific_role([ROLE_SUPER_ADMIN, 'admin']);

$currentUser = current_user();
$page_title = 'Super Admin Analytics';
$page_subtitle = 'University-wide announcement production across colleges and offices by year.';
$activeNav = 'analytics.php';

$pdo = get_db();
if ($pdo) {
    expire_overdue_announcements($pdo);
}

$currentYear = (int)date('Y');
$availableYears = [$currentYear];
$selectedYear = (int)($_GET['year'] ?? $currentYear);

$overall = ['total' => 0, 'colleges_total' => 0, 'offices_total' => 0, 'published' => 0, 'approved' => 0, 'drafts' => 0, 'rejected' => 0, 'views' => 0];
$collegeStats = [];
$officeStats = [];

if ($pdo) {
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $yearExpr = ($driver === 'sqlite')
            ? "CAST(strftime('%Y', a.created_at) AS INTEGER)"
            : "YEAR(a.created_at)";

        $yrRows = $pdo->query("SELECT DISTINCT " . ($driver === 'sqlite' ? "CAST(strftime('%Y', created_at) AS INTEGER)" : "YEAR(created_at)") . " AS yr FROM announcements ORDER BY yr DESC")->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($yrRows)) {
            $availableYears = array_unique(array_merge([$currentYear], array_map('intval', $yrRows)));
            rsort($availableYears);
        }
        if (!in_array($selectedYear, $availableYears, true)) {
            $selectedYear = $availableYears[0] ?? $currentYear;
        }

        // Fetch registered colleges and offices
        $colleges = $pdo->query("SELECT code, name FROM colleges ORDER BY name ASC")->fetchAll();
        $offices = $pdo->query("SELECT code, name FROM offices ORDER BY name ASC")->fetchAll();

        // Fetch all announcements for selected creation year
        $annStmt = $pdo->prepare("
            SELECT a.id, a.publishing_unit, a.author_name, a.status, COALESCE(a.views_count, 0) AS views_count
            FROM announcements a
            WHERE {$yearExpr} = ?
        ");
        $annStmt->execute([$selectedYear]);
        $yearAnns = $annStmt->fetchAll();

        $collegeCounts = [];
        foreach ($colleges as $col) {
            $collegeCounts[$col['name']] = ['code' => $col['code'], 'name' => $col['name'], 'total' => 0, 'published' => 0, 'approved' => 0, 'drafts' => 0, 'rejected' => 0, 'views' => 0];
        }
        $officeCounts = [];
        foreach ($offices as $off) {
            $officeCounts[$off['name']] = ['code' => $off['code'], 'name' => $off['name'], 'total' => 0, 'published' => 0, 'approved' => 0, 'drafts' => 0, 'rejected' => 0, 'views' => 0];
        }

        foreach ($yearAnns as $a) {
            $unit = trim((string)($a['publishing_unit'] ?: $a['author_name'] ?: ''));
            $st = strtolower((string)($a['status'] ?? ''));
            $isPub = ($st === 'published');
            $isApp = ($st === 'approved');
            $isDraft = ($st === 'draft');
            $isRej = ($st === 'rejected');
            $views = (int)$a['views_count'];

            $overall['views'] += $views;
            if ($isPub) $overall['published']++;
            if ($isApp) $overall['approved']++;
            if ($isDraft) $overall['drafts']++;
            if ($isRej) $overall['rejected']++;

            if (isset($collegeCounts[$unit])) {
                $collegeCounts[$unit]['total']++;
                if ($isPub) $collegeCounts[$unit]['published']++;
                if ($isApp) $collegeCounts[$unit]['approved']++;
                if ($isDraft) $collegeCounts[$unit]['drafts']++;
                if ($isRej) $collegeCounts[$unit]['rejected']++;
                $collegeCounts[$unit]['views'] += $views;
                $overall['colleges_total']++;
            } elseif (isset($officeCounts[$unit])) {
                $officeCounts[$unit]['total']++;
                if ($isPub) $officeCounts[$unit]['published']++;
                if ($isApp) $officeCounts[$unit]['approved']++;
                if ($isDraft) $officeCounts[$unit]['drafts']++;
                if ($isRej) $officeCounts[$unit]['rejected']++;
                $officeCounts[$unit]['views'] += $views;
                $overall['offices_total']++;
            }
        }

        $overall['total'] = $overall['colleges_total'] + $overall['offices_total'];
        $overall['all_total'] = count($yearAnns);
        $collegeStats = array_values($collegeCounts);
        $officeStats = array_values($officeCounts);
    } catch (PDOException $e) {
        set_flash('danger', 'Error loading analytics: ' . $e->getMessage());
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<!-- Year Filter Header -->
<div class="content-card" style="margin-bottom: 1.5rem;">
    <div class="card-header">
        <div class="card-header-left">
            <i class="fa-solid fa-chart-line" style="color: var(--primary); font-size: 1.25rem;"></i>
            <h2 class="card-title">Overall Analytics (<?= $selectedYear ?>)</h2>
        </div>
        <div class="card-header-right">
            <form method="GET" action="analytics.php" style="display: flex; align-items: center; gap: 0.5rem;">
                <label for="yearFilter" style="font-size: 0.85rem; font-weight: 600; color: #475569;">Filter Year:</label>
                <select id="yearFilter" name="year" class="form-select-filter" onchange="this.form.submit()">
                    <?php foreach ($availableYears as $yr): ?>
                        <option value="<?= (int)$yr ?>" <?= $yr === $selectedYear ? 'selected' : '' ?>><?= (int)$yr ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
    </div>
    <div class="card-body">
        <div class="metrics-grid" style="margin-bottom: 0;">
            <div class="metric-card">
                <div class="metric-icon-box" style="background: #e0f2fe; color: #0284c7;"><i class="fa-solid fa-layer-group"></i></div>
                <div class="metric-info">
                    <span class="metric-value"><?= number_format($overall['total']) ?></span>
                    <span class="metric-label">Total (All Colleges &amp; Offices)</span>
                </div>
            </div>
            <div class="metric-card">
                <div class="metric-icon-box" style="background: #fef3c7; color: #d97706;"><i class="fa-solid fa-graduation-cap"></i></div>
                <div class="metric-info">
                    <span class="metric-value"><?= number_format($overall['colleges_total']) ?></span>
                    <span class="metric-label">College Announcements</span>
                </div>
            </div>
            <div class="metric-card">
                <div class="metric-icon-box" style="background: #ede9fe; color: #7c3aed;"><i class="fa-solid fa-building-columns"></i></div>
                <div class="metric-info">
                    <span class="metric-value"><?= number_format($overall['offices_total']) ?></span>
                    <span class="metric-label">Office Announcements</span>
                </div>
            </div>
            <div class="metric-card">
                <div class="metric-icon-box" style="background: #fdf2f8; color: #db2777;"><i class="fa-solid fa-eye"></i></div>
                <div class="metric-info">
                    <span class="metric-value"><?= number_format($overall['views']) ?></span>
                    <span class="metric-label">Total Portal Views (<?= $selectedYear ?>)</span>
                </div>
            </div>
        </div>
        <div style="display: flex; gap: 0.75rem; flex-wrap: wrap; margin-top: 1rem; padding-top: 1rem; border-top: 1px solid #f1f5f9;">
            <span class="badge" style="background: #dcfce7; color: #166534; font-size: 0.78rem; padding: 0.35rem 0.75rem;">Published: <strong><?= number_format($overall['published']) ?></strong></span>
            <span class="badge" style="background: #e0f2fe; color: #0369a1; font-size: 0.78rem; padding: 0.35rem 0.75rem;">Approved: <strong><?= number_format($overall['approved']) ?></strong></span>
            <span class="badge" style="background: #f1f5f9; color: #475569; font-size: 0.78rem; padding: 0.35rem 0.75rem;">Drafts: <strong><?= number_format($overall['drafts']) ?></strong></span>
            <span class="badge" style="background: #fee2e2; color: #b91c1c; font-size: 0.78rem; padding: 0.35rem 0.75rem;">Rejected: <strong><?= number_format($overall['rejected']) ?></strong></span>
        </div>
    </div>
</div>

<!-- College & Office Visual Figures -->
<?php
$maxCollege = max(1, ...array_map(static fn($c) => (int)$c['total'], $collegeStats ?: [['total' => 0]]));
$maxOffice = max(1, ...array_map(static fn($o) => (int)$o['total'], $officeStats ?: [['total' => 0]]));
$otherTotal = max(0, (int)($overall['all_total'] ?? 0) - (int)$overall['total']);
$figTotal = max(1, (int)$overall['colleges_total'] + (int)$overall['offices_total'] + $otherTotal);
$colPct = round(($overall['colleges_total'] / $figTotal) * 100, 1);
$offPct = round(($overall['offices_total'] / $figTotal) * 100, 1);
$othPct = round(($otherTotal / $figTotal) * 100, 1);
$circ = 2 * M_PI * 52;
$colDash = ($colPct / 100) * $circ;
$offDash = ($offPct / 100) * $circ;
$othDash = ($othPct / 100) * $circ;
?>
<div class="content-card" style="margin-bottom: 1.5rem;">
    <div class="card-header">
        <div class="card-header-left">
            <i class="fa-solid fa-chart-pie" style="color: var(--primary);"></i>
            <h2 class="card-title">Visual Figures &amp; Distribution (<?= $selectedYear ?>)</h2>
        </div>
    </div>
    <div class="card-body">
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1.75rem; align-items: center;">
            <!-- Figure 1: Overall Share Doughnut -->
            <div style="display: flex; align-items: center; gap: 1.5rem; flex-wrap: wrap; justify-content: center;">
                <svg width="140" height="140" viewBox="0 0 140 140" aria-label="Overall Announcement Distribution">
                    <circle cx="70" cy="70" r="52" fill="none" stroke="#e2e8f0" stroke-width="20"></circle>
                    <circle cx="70" cy="70" r="52" fill="none" stroke="#d97706" stroke-width="20"
                            stroke-dasharray="<?= $colDash ?> <?= $circ ?>"
                            transform="rotate(-90 70 70)"></circle>
                    <circle cx="70" cy="70" r="52" fill="none" stroke="#7c3aed" stroke-width="20"
                            stroke-dasharray="<?= $offDash ?> <?= $circ ?>"
                            stroke-dashoffset="<?= -$colDash ?>"
                            transform="rotate(-90 70 70)"></circle>
                    <circle cx="70" cy="70" r="52" fill="none" stroke="#0284c7" stroke-width="20"
                            stroke-dasharray="<?= $othDash ?> <?= $circ ?>"
                            stroke-dashoffset="<?= -($colDash + $offDash) ?>"
                            transform="rotate(-90 70 70)"></circle>
                    <text x="70" y="66" text-anchor="middle" font-size="20" font-weight="800" fill="#0f172a"><?= (int)($overall['all_total'] ?? 0) ?></text>
                    <text x="70" y="84" text-anchor="middle" font-size="10" font-weight="600" fill="#64748b">TOTAL</text>
                </svg>
                <div style="display: flex; flex-direction: column; gap: 0.55rem; font-size: 0.84rem;">
                    <div style="display: flex; align-items: center; gap: 0.5rem;">
                        <span style="width: 12px; height: 12px; border-radius: 3px; background: #d97706; display: inline-block;"></span>
                        <span>Colleges: <strong><?= (int)$overall['colleges_total'] ?></strong> (<?= $colPct ?>%)</span>
                    </div>
                    <div style="display: flex; align-items: center; gap: 0.5rem;">
                        <span style="width: 12px; height: 12px; border-radius: 3px; background: #7c3aed; display: inline-block;"></span>
                        <span>Offices: <strong><?= (int)$overall['offices_total'] ?></strong> (<?= $offPct ?>%)</span>
                    </div>
                    <div style="display: flex; align-items: center; gap: 0.5rem;">
                        <span style="width: 12px; height: 12px; border-radius: 3px; background: #0284c7; display: inline-block;"></span>
                        <span>University-Wide / Other: <strong><?= $otherTotal ?></strong> (<?= $othPct ?>%)</span>
                    </div>
                </div>
            </div>

            <!-- Figure 2: College Bar Chart -->
            <div>
                <div style="font-size: 0.85rem; font-weight: 800; color: #0f172a; margin-bottom: 0.75rem;">
                    <i class="fa-solid fa-chart-bar" style="color: #d97706;"></i> Announcements by College
                </div>
                <?php if (empty($collegeStats)): ?>
                    <p style="font-size: 0.82rem; color: #64748b;">No college data for <?= $selectedYear ?>.</p>
                <?php else: ?>
                    <div style="display: flex; flex-direction: column; gap: 0.6rem;">
                        <?php foreach ($collegeStats as $cs): ?>
                            <?php $w = $cs['total'] > 0 ? max(6, round(($cs['total'] / $maxCollege) * 100)) : 0; ?>
                            <div>
                                <div style="display: flex; justify-content: space-between; font-size: 0.78rem; margin-bottom: 0.2rem;">
                                    <span style="font-weight: 600; color: #334155;"><?= h($cs['code']) ?></span>
                                    <strong><?= (int)$cs['total'] ?></strong>
                                </div>
                                <div style="height: 10px; background: #f1f5f9; border-radius: 999px; overflow: hidden;">
                                    <div style="height: 100%; width: <?= $w ?>%; background: linear-gradient(90deg, #f59e0b, #d97706); border-radius: 999px;"></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Figure 3: Office Bar Chart -->
            <div>
                <div style="font-size: 0.85rem; font-weight: 800; color: #0f172a; margin-bottom: 0.75rem;">
                    <i class="fa-solid fa-chart-bar" style="color: #7c3aed;"></i> Announcements by Office
                </div>
                <?php if (empty($officeStats)): ?>
                    <p style="font-size: 0.82rem; color: #64748b;">No office data for <?= $selectedYear ?>.</p>
                <?php else: ?>
                    <div style="display: flex; flex-direction: column; gap: 0.6rem;">
                        <?php foreach ($officeStats as $os): ?>
                            <?php $w = $os['total'] > 0 ? max(6, round(($os['total'] / $maxOffice) * 100)) : 0; ?>
                            <div>
                                <div style="display: flex; justify-content: space-between; font-size: 0.78rem; margin-bottom: 0.2rem;">
                                    <span style="font-weight: 600; color: #334155;"><?= h($os['code']) ?></span>
                                    <strong><?= (int)$os['total'] ?></strong>
                                </div>
                                <div style="height: 10px; background: #f1f5f9; border-radius: 999px; overflow: hidden;">
                                    <div style="height: 100%; width: <?= $w ?>%; background: linear-gradient(90deg, #8b5cf6, #7c3aed); border-radius: 999px;"></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- College & Office Breakdown -->
<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 1.5rem;">
    <!-- College Analytics -->
    <div class="content-card">
        <div class="card-header">
            <div class="card-header-left">
                <i class="fa-solid fa-graduation-cap" style="color: #d97706;"></i>
                <h2 class="card-title">College Analytics (<?= $selectedYear ?>)</h2>
            </div>
        </div>
        <div class="card-body">
            <?php if (empty($collegeStats)): ?>
                <div class="empty-state">
                    <p class="empty-state-desc">No colleges registered yet.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="admin-table">
                        <thead>
                            <tr>
                                <th>College</th>
                                <th>Total</th>
                                <th>Published</th>
                                <th>Approved</th>
                                <th>Drafts</th>
                                <th>Rejected</th>
                                <th>Views</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($collegeStats as $cs): ?>
                                <tr>
                                    <td>
                                        <div style="font-weight: 700;"><?= h($cs['name']) ?></div>
                                        <div style="font-size: 0.75rem; color: #64748b;"><?= h($cs['code']) ?></div>
                                    </td>
                                    <td><strong><?= number_format($cs['total']) ?></strong></td>
                                    <td><?= number_format($cs['published']) ?></td>
                                    <td><?= number_format($cs['approved']) ?></td>
                                    <td><?= number_format($cs['drafts']) ?></td>
                                    <td><?= number_format($cs['rejected']) ?></td>
                                    <td><?= number_format($cs['views']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Office Analytics -->
    <div class="content-card">
        <div class="card-header">
            <div class="card-header-left">
                <i class="fa-solid fa-building-columns" style="color: #7c3aed;"></i>
                <h2 class="card-title">Office Analytics (<?= $selectedYear ?>)</h2>
            </div>
        </div>
        <div class="card-body">
            <?php if (empty($officeStats)): ?>
                <div class="empty-state">
                    <p class="empty-state-desc">No offices registered yet.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="admin-table">
                        <thead>
                            <tr>
                                <th>Office</th>
                                <th>Total</th>
                                <th>Published</th>
                                <th>Approved</th>
                                <th>Drafts</th>
                                <th>Rejected</th>
                                <th>Views</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($officeStats as $os): ?>
                                <tr>
                                    <td>
                                        <div style="font-weight: 700;"><?= h($os['name']) ?></div>
                                        <div style="font-size: 0.75rem; color: #64748b;"><?= h($os['code']) ?></div>
                                    </td>
                                    <td><strong><?= number_format($os['total']) ?></strong></td>
                                    <td><?= number_format($os['published']) ?></td>
                                    <td><?= number_format($os['approved']) ?></td>
                                    <td><?= number_format($os['drafts']) ?></td>
                                    <td><?= number_format($os['rejected']) ?></td>
                                    <td><?= number_format($os['views']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
