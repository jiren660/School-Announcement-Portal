<?php
/**
 * Database Seeder & Reset Utility for School Announcement Portal
 *
 * Usage:
 *   php database/seed.php --demo    Seed categories, organizations, and verified demo accounts
 *   php database/seed.php --empty   Empty all accounts/data & reset branding to trigger CMS Setup
 *   php database/seed.php           Default: ensure categories & bootstrap Super Admin exist
 */

require_once dirname(__DIR__) . '/config/database.php';

$pdo = get_db();

if (!$pdo) {
    echo "Error: Database connection is not available.\n";
    exit(1);
}

$mode = $argv[1] ?? 'default';
$driver = get_db_driver();
echo "Database connected successfully ({$driver}). Mode: {$mode}\n";

function seed_default_categories(PDO $pdo): void {
    $categories = [
        ['id' => 1, 'name' => 'Urgent Alert', 'slug' => 'urgent-alert', 'badge_color' => 'danger', 'icon' => 'alert-triangle'],
        ['id' => 2, 'name' => 'Academic Affairs', 'slug' => 'academic-affairs', 'badge_color' => 'primary', 'icon' => 'book-open'],
        ['id' => 3, 'name' => 'Campus Events', 'slug' => 'campus-events', 'badge_color' => 'success', 'icon' => 'calendar'],
        ['id' => 4, 'name' => 'Student Life', 'slug' => 'student-life', 'badge_color' => 'warning', 'icon' => 'users'],
        ['id' => 5, 'name' => 'Admissions & Enrollment', 'slug' => 'admissions', 'badge_color' => 'info', 'icon' => 'file-text'],
    ];
    foreach ($categories as $cat) {
        $stmt = $pdo->prepare("SELECT id FROM categories WHERE id = ? OR slug = ?");
        $stmt->execute([$cat['id'], $cat['slug']]);
        if (!$stmt->fetch()) {
            $ins = $pdo->prepare("INSERT INTO categories (id, name, slug, badge_color, icon) VALUES (?, ?, ?, ?, ?)");
            $ins->execute([$cat['id'], $cat['name'], $cat['slug'], $cat['badge_color'], $cat['icon']]);
        }
    }
}

if ($mode === '--empty' || $mode === 'empty') {
    echo "Emptying portal tables for fresh CMS Setup...\n";
    if ($driver === 'mysql') {
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
        // Temporarily drop immutability triggers to allow full reset
        try { $pdo->exec("DROP TRIGGER IF EXISTS trg_activity_logs_no_update"); } catch (Exception $e) {}
        try { $pdo->exec("DROP TRIGGER IF EXISTS trg_activity_logs_no_delete"); } catch (Exception $e) {}
        foreach (['announcement_images', 'announcements', 'activity_logs', 'email_rate_limits', 'users', 'offices', 'colleges', 'departments', 'system_settings'] as $tbl) {
            try { $pdo->exec("TRUNCATE TABLE `{$tbl}`"); } catch (Exception $e) {}
        }
        try { $pdo->exec("CREATE TRIGGER trg_activity_logs_no_update BEFORE UPDATE ON activity_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Activity logs are immutable'"); } catch (Exception $e) {}
        try { $pdo->exec("CREATE TRIGGER trg_activity_logs_no_delete BEFORE DELETE ON activity_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Activity logs are immutable'"); } catch (Exception $e) {}
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
    } else {
        try { $pdo->exec("DROP TRIGGER IF EXISTS trg_activity_logs_no_update"); } catch (Exception $e) {}
        try { $pdo->exec("DROP TRIGGER IF EXISTS trg_activity_logs_no_delete"); } catch (Exception $e) {}
        foreach (['announcement_images', 'announcements', 'activity_logs', 'email_rate_limits', 'users', 'offices', 'colleges', 'departments', 'system_settings'] as $tbl) {
            try { $pdo->exec("DELETE FROM {$tbl}"); } catch (Exception $e) {}
        }
        try { $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_activity_logs_no_update BEFORE UPDATE ON activity_logs BEGIN SELECT RAISE(ABORT, 'Activity logs are immutable'); END;"); } catch (Exception $e) {}
        try { $pdo->exec("CREATE TRIGGER IF NOT EXISTS trg_activity_logs_no_delete BEFORE DELETE ON activity_logs BEGIN SELECT RAISE(ABORT, 'Activity logs are immutable'); END;"); } catch (Exception $e) {}
    }
    seed_default_categories($pdo);
    echo "✓ Database emptied and categories preserved.\n";
    echo "✓ Next visit to the portal (index.php or login.php) will launch setup.php for CMS Setup.\n";
    exit(0);
}

seed_default_categories($pdo);
echo "✓ Categories checked/seeded.\n";

if ($mode === '--demo' || $mode === 'demo') {
    $now = date('Y-m-d H:i:s');

    // Seed Demo Colleges
    $colleges = [
        ['CCS', 'College of Computing Studies', 'Dr. Elena Reyes'],
        ['CLA', 'College of Liberal Arts', 'Dr. Roberto Cruz'],
    ];
    foreach ($colleges as $col) {
        $chk = $pdo->prepare("SELECT id FROM colleges WHERE code = ?");
        $chk->execute([$col[0]]);
        if (!$chk->fetch()) {
            $pdo->prepare("INSERT INTO colleges (code, name, dean, created_at) VALUES (?, ?, ?, ?)")->execute([$col[0], $col[1], $col[2], $now]);
        }
    }

    // Seed Demo Offices
    $offices = [
        ['OUR', 'Office of the University Registrar', 'registrar@iscp.edu.ph', 'Dr. Felipe Sanchez'],
        ['OSA', 'Office of Student Affairs', 'osa@iscp.edu.ph', 'Ms. Clarissa Mendoza'],
    ];
    foreach ($offices as $off) {
        $chk = $pdo->prepare("SELECT id FROM offices WHERE code = ?");
        $chk->execute([$off[0]]);
        if (!$chk->fetch()) {
            $pdo->prepare("INSERT INTO offices (code, name, email, head, created_at) VALUES (?, ?, ?, ?, ?)")->execute([$off[0], $off[1], $off[2], $off[3], $now]);
        }
    }

    // Seed Demo Departments
    $departments = [
        ['CS', 'Department of Computer Science', 'College of Computing Studies', 'Engr. Michael Jackson'],
        ['IT', 'Department of Information Technology', 'College of Computing Studies', 'Prof. Mark Villanueva'],
        ['POLSCI', 'Department of Political Science', 'College of Liberal Arts', 'Prof. Ana Bautista'],
    ];
    foreach ($departments as $dep) {
        $chk = $pdo->prepare("SELECT id FROM departments WHERE code = ?");
        $chk->execute([$dep[0]]);
        if (!$chk->fetch()) {
            $pdo->prepare("INSERT INTO departments (code, name, college, chairperson, status, created_at) VALUES (?, ?, ?, ?, 'active', ?)")->execute([$dep[0], $dep[1], $dep[2], $dep[3], $now]);
        }
    }
    echo "✓ Demo colleges, offices, and departments seeded.\n";

    // Seed Demo Accounts (all email_verified = 1, active)
    $superHash = password_hash('AdminPass123!', PASSWORD_DEFAULT);
    $demoHash = password_hash('DemoPass123!', PASSWORD_DEFAULT);

    $demoUsers = [
        ['System Administrator', 'admin@iscp.edu.ph', $superHash, 'super_admin', null, null, null, null],
        ['University Admin', 'univ.admin@iscp.edu.ph', $demoHash, 'university_admin', null, null, null, null],
        ['Dr. Felipe Sanchez', 'registrar@iscp.edu.ph', $demoHash, 'office_admin', null, 'Office of the University Registrar', null, null],
        ['Mr. Mark Flores', 'ccs.dean@iscp.edu.ph', $demoHash, 'college_admin', 'College of Computing Studies', null, null, null],
        ['Engr. Michael Jackson', 'cs.chair@iscp.edu.ph', $demoHash, 'department_admin', 'College of Computing Studies', null, 'Department of Computer Science', null],
        ['Maria Clara Santos', 'student@iscp.edu.ph', $demoHash, 'student', 'College of Computing Studies', null, 'Department of Computer Science', '2026-10001'],
    ];

    foreach ($demoUsers as $u) {
        $chk = $pdo->prepare("SELECT id FROM users WHERE LOWER(email) = LOWER(?)");
        $chk->execute([$u[1]]);
        if (!$chk->fetch()) {
            $pdo->prepare("
                INSERT INTO users (name, email, password_hash, role, assigned_college, assigned_office, assigned_department, student_id, email_verified, email_verified_at, status, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, 'active', ?)
            ")->execute([$u[0], $u[1], $u[2], $u[3], $u[4], $u[5], $u[6], $u[7], $now, $now]);
        }
    }
    echo "✓ Demo accounts seeded (Password: AdminPass123! for admin@iscp.edu.ph, DemoPass123! for all other demo accounts).\n";
    exit(0);
}

// Default mode: ensure bootstrap Super Admin exists
$admin_pass_hash = password_hash('AdminPass123!', PASSWORD_DEFAULT);
$stmt = $pdo->prepare("SELECT id FROM users WHERE email = 'admin@iscp.edu.ph' OR id = 1");
$stmt->execute();
if (!$stmt->fetch()) {
    $now = date('Y-m-d H:i:s');
    $ins = $pdo->prepare("INSERT INTO users (id, name, email, password_hash, role, email_verified, email_verified_at, status, created_at) VALUES (1, 'System Administrator', 'admin@iscp.edu.ph', ?, 'super_admin', 1, ?, 'active', ?)");
    $ins->execute([$admin_pass_hash, $now, $now]);
}
echo "✓ Administrator verified.\n";
echo "Done! Database initial setup complete.\n";
