<?php
/**
 * Database Configuration & Connector
 * Reads settings from .env file or environment variables.
 * Supports MySQL / MariaDB and provides an automatic SQLite fallback
 * so development, WSL, and local testing work seamlessly.
 */

// Set default timezone to Philippine Standard Time
date_default_timezone_set('Asia/Manila');

// Simple .env parser
function load_env($filePath) {
    if (!file_exists($filePath)) {
        return [];
    }
    $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $env = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if (empty($line) || strpos($line, '#') === 0) {
            continue;
        }
        if (strpos($line, '=') !== false) {
            list($key, $value) = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            $value = trim($value, '"\'');
            $env[$key] = $value;
            $_ENV[$key] = $value;
        }
    }
    return $env;
}

// Load .env from project root
$envPath = dirname(__DIR__) . '/.env';
$config = load_env($envPath);

$db_connection = strtolower($config['DB_CONNECTION'] ?? 'mysql');
$db_host = $config['DB_HOST'] ?? '127.0.0.1';
$db_port = $config['DB_PORT'] ?? '3306';
$db_name = $config['DB_DATABASE'] ?? 'school_portal';
$db_user = $config['DB_USERNAME'] ?? 'school_user';
$db_pass = $config['DB_PASSWORD'] ?? 'SchoolPass123!';

$db_connected = false;
$db_error_message = '';
$pdo = null;
$active_driver = 'none';

// Attempt MySQL connection if not explicitly configured to sqlite
if ($db_connection !== 'sqlite') {
    try {
        $dsn = "mysql:host={$db_host};port={$db_port};dbname={$db_name};charset=utf8mb4";
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 2,
        ];
        $pdo = new PDO($dsn, $db_user, $db_pass, $options);
        $db_connected = true;
        $active_driver = 'mysql';
    } catch (PDOException $e) {
        $db_connected = false;
        $db_error_message = $e->getMessage();
    }
}

// If MySQL is not reachable or SQLite is explicitly requested, fall back to SQLite
if (!$db_connected) {
    try {
        $sqlite_dir = dirname(__DIR__) . '/database';
        if (!is_dir($sqlite_dir)) {
            mkdir($sqlite_dir, 0777, true);
        }
        $sqlite_file = $sqlite_dir . '/school_portal.sqlite';
        $pdo = new PDO("sqlite:" . $sqlite_file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec("PRAGMA foreign_keys = ON;");
        $db_connected = true;
        $active_driver = 'sqlite';
        $db_error_message = ''; // Cleared because fallback is active
    } catch (PDOException $e) {
        $db_connected = false;
        $db_error_message .= " | SQLite fallback error: " . $e->getMessage();
    }
}

/**
 * Auto-creates schema tables if they do not exist
 */
function ensure_schema_exists(PDO $db, string $driver) {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    try {
        if ($driver === 'sqlite') {
            $db->exec("
                CREATE TABLE IF NOT EXISTS users (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL,
                    email TEXT NOT NULL UNIQUE,
                    password_hash TEXT NOT NULL,
                    role TEXT NOT NULL DEFAULT 'announcer',
                    status TEXT NOT NULL DEFAULT 'active',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS categories (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL UNIQUE,
                    slug TEXT NOT NULL UNIQUE,
                    badge_color TEXT DEFAULT 'primary',
                    icon TEXT DEFAULT 'megaphone',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS announcements (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    title TEXT NOT NULL,
                    summary TEXT DEFAULT NULL,
                    content TEXT NOT NULL,
                    category TEXT NOT NULL,
                    category_id INTEGER DEFAULT NULL,
                    image_path TEXT DEFAULT NULL,
                    created_by INTEGER NOT NULL,
                    status TEXT NOT NULL DEFAULT 'pending',
                    rejection_reason TEXT DEFAULT NULL,
                    reviewed_by INTEGER DEFAULT NULL,
                    reviewed_at DATETIME DEFAULT NULL,
                    target_audience TEXT DEFAULT 'All',
                    is_urgent INTEGER DEFAULT 0,
                    is_pinned INTEGER DEFAULT 0,
                    views_count INTEGER DEFAULT 0,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE,
                    FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL,
                    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
                );

                CREATE TABLE IF NOT EXISTS announcement_images (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    announcement_id INTEGER NOT NULL,
                    image_path TEXT NOT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (announcement_id) REFERENCES announcements(id) ON DELETE CASCADE
                );
            ");
        } else {
            // MySQL tables
            $db->exec("
                CREATE TABLE IF NOT EXISTS users (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(100) NOT NULL,
                    email VARCHAR(150) NOT NULL UNIQUE,
                    password_hash VARCHAR(255) NOT NULL,
                    role ENUM('admin', 'announcer') NOT NULL DEFAULT 'announcer',
                    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS categories (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(100) NOT NULL UNIQUE,
                    slug VARCHAR(100) NOT NULL UNIQUE,
                    badge_color VARCHAR(50) DEFAULT 'primary',
                    icon VARCHAR(50) DEFAULT 'megaphone',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS announcements (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    title VARCHAR(255) NOT NULL,
                    summary VARCHAR(350) DEFAULT NULL,
                    content TEXT NOT NULL,
                    category VARCHAR(100) NOT NULL,
                    category_id INT DEFAULT NULL,
                    image_path VARCHAR(255) DEFAULT NULL,
                    created_by INT NOT NULL,
                    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
                    rejection_reason TEXT DEFAULT NULL,
                    reviewed_by INT DEFAULT NULL,
                    reviewed_at DATETIME DEFAULT NULL,
                    target_audience ENUM('All', 'Students', 'Faculty', 'Parents') DEFAULT 'All',
                    is_urgent TINYINT(1) DEFAULT 0,
                    is_pinned TINYINT(1) DEFAULT 0,
                    views_count INT DEFAULT 0,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE CASCADE,
                    FOREIGN KEY (`reviewed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
                    FOREIGN KEY (`category_id`) REFERENCES `categories`(`id`) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS announcement_images (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    announcement_id INT NOT NULL,
                    image_path VARCHAR(255) NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_announcement (announcement_id),
                    CONSTRAINT fk_images_announcement FOREIGN KEY (announcement_id) REFERENCES announcements(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
        }

        // Ensure organization tables and logo_path columns exist in all drivers
        if ($driver === 'sqlite') {
            $db->exec("
                CREATE TABLE IF NOT EXISTS offices (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    code TEXT NOT NULL UNIQUE,
                    name TEXT NOT NULL,
                    email TEXT DEFAULT NULL,
                    head TEXT DEFAULT NULL,
                    logo_path TEXT DEFAULT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS colleges (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    code TEXT NOT NULL UNIQUE,
                    name TEXT NOT NULL,
                    dean TEXT DEFAULT NULL,
                    logo_path TEXT DEFAULT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS departments (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    code TEXT NOT NULL UNIQUE,
                    name TEXT NOT NULL,
                    college TEXT NOT NULL,
                    chairperson TEXT DEFAULT NULL,
                    logo_path TEXT DEFAULT NULL,
                    status TEXT NOT NULL DEFAULT 'active',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );
            ");
            foreach (['offices', 'colleges', 'departments'] as $tbl) {
                try { $db->exec("ALTER TABLE {$tbl} ADD COLUMN logo_path TEXT DEFAULT NULL"); } catch (Exception $e) {}
            }
            $db->exec("
                CREATE TABLE IF NOT EXISTS system_settings (
                    setting_key TEXT PRIMARY KEY,
                    setting_value TEXT DEFAULT NULL,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );
            ");
            foreach ([
                "ALTER TABLE users ADD COLUMN email_verified INTEGER NOT NULL DEFAULT 0",
                "ALTER TABLE users ADD COLUMN email_verified_at DATETIME DEFAULT NULL",
                "ALTER TABLE users ADD COLUMN verification_token TEXT DEFAULT NULL",
                "ALTER TABLE users ADD COLUMN verification_expires_at DATETIME DEFAULT NULL",
                "ALTER TABLE users ADD COLUMN must_change_password INTEGER NOT NULL DEFAULT 0",
                "ALTER TABLE users ADD COLUMN password_reset_token TEXT DEFAULT NULL",
                "ALTER TABLE users ADD COLUMN password_reset_expires_at DATETIME DEFAULT NULL",
                "ALTER TABLE users ADD COLUMN password_change_requested INTEGER NOT NULL DEFAULT 0",
                "ALTER TABLE users ADD COLUMN institution_id INTEGER NOT NULL DEFAULT 1",
                "ALTER TABLE announcements ADD COLUMN expires_at DATETIME DEFAULT NULL",
                "ALTER TABLE announcements ADD COLUMN record_year INTEGER DEFAULT NULL",
                "ALTER TABLE announcements ADD COLUMN institution_id INTEGER NOT NULL DEFAULT 1",
                "ALTER TABLE offices ADD COLUMN institution_id INTEGER NOT NULL DEFAULT 1",
                "ALTER TABLE colleges ADD COLUMN institution_id INTEGER NOT NULL DEFAULT 1",
                "ALTER TABLE departments ADD COLUMN institution_id INTEGER NOT NULL DEFAULT 1",
            ] as $alterSql) {
                try { $db->exec($alterSql); } catch (Exception $e) {}
            }
        } else {
            $db->exec("
                CREATE TABLE IF NOT EXISTS offices (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    code VARCHAR(50) NOT NULL UNIQUE,
                    name VARCHAR(150) NOT NULL,
                    email VARCHAR(150) DEFAULT NULL,
                    head VARCHAR(100) DEFAULT NULL,
                    logo_path VARCHAR(255) DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS colleges (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    code VARCHAR(50) NOT NULL UNIQUE,
                    name VARCHAR(150) NOT NULL,
                    dean VARCHAR(100) DEFAULT NULL,
                    logo_path VARCHAR(255) DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS departments (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    code VARCHAR(50) NOT NULL UNIQUE,
                    name VARCHAR(150) NOT NULL,
                    college VARCHAR(150) NOT NULL,
                    chairperson VARCHAR(100) DEFAULT NULL,
                    logo_path VARCHAR(255) DEFAULT NULL,
                    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

                CREATE TABLE IF NOT EXISTS system_settings (
                    setting_key VARCHAR(100) PRIMARY KEY,
                    setting_value TEXT DEFAULT NULL,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
            foreach (['offices', 'colleges', 'departments'] as $tbl) {
                try { $db->exec("ALTER TABLE `{$tbl}` ADD COLUMN IF NOT EXISTS `logo_path` VARCHAR(255) DEFAULT NULL"); } catch (Exception $e) {}
            }
            try { $db->exec("ALTER TABLE `departments` ADD COLUMN IF NOT EXISTS `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active'"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `email_verified` TINYINT(1) NOT NULL DEFAULT 0"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `email_verified_at` DATETIME DEFAULT NULL"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `verification_token` VARCHAR(128) DEFAULT NULL"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `verification_expires_at` DATETIME DEFAULT NULL"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `must_change_password` TINYINT(1) NOT NULL DEFAULT 0"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `password_reset_token` VARCHAR(128) DEFAULT NULL"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `password_reset_expires_at` DATETIME DEFAULT NULL"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `password_change_requested` TINYINT(1) NOT NULL DEFAULT 0"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `institution_id` INT NOT NULL DEFAULT 1"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `announcements` ADD COLUMN IF NOT EXISTS `expires_at` DATETIME DEFAULT NULL"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `announcements` ADD COLUMN IF NOT EXISTS `record_year` INT DEFAULT NULL"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `announcements` ADD COLUMN IF NOT EXISTS `institution_id` INT NOT NULL DEFAULT 1"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `offices` ADD COLUMN IF NOT EXISTS `institution_id` INT NOT NULL DEFAULT 1"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `colleges` ADD COLUMN IF NOT EXISTS `institution_id` INT NOT NULL DEFAULT 1"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `departments` ADD COLUMN IF NOT EXISTS `institution_id` INT NOT NULL DEFAULT 1"); } catch (Exception $e) {}
            try { $db->exec("ALTER TABLE `announcements` MODIFY COLUMN `status` ENUM('draft', 'pending_approval', 'pending', 'approved', 'published', 'rejected', 'scheduled', 'expired') NOT NULL DEFAULT 'draft'"); } catch (Exception $e) {}
        }

        // Ensure bootstrap Super Admin (id = 1) is marked email_verified so initial setup is not locked out
        try {
            $db->exec("UPDATE users SET email_verified = 1, email_verified_at = COALESCE(email_verified_at, created_at) WHERE id = 1 AND role IN ('admin', 'super_admin') AND email_verified = 0");
        } catch (Exception $e) {}

        // Backfill expires_at for existing published/approved announcements that have none (default 2 months)
        try {
            if ($driver === 'sqlite') {
                $db->exec("UPDATE announcements SET expires_at = datetime(COALESCE(reviewed_at, created_at), '+2 months') WHERE status IN ('published', 'approved') AND expires_at IS NULL");
                $db->exec("UPDATE announcements SET record_year = CAST(strftime('%Y', COALESCE(created_at, datetime('now'))) AS INTEGER) WHERE record_year IS NULL");
                $db->exec("CREATE TABLE IF NOT EXISTS email_rate_limits (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, purpose TEXT NOT NULL, sent_at DATETIME NOT NULL)");
                $db->exec("CREATE TRIGGER IF NOT EXISTS trg_activity_logs_no_update BEFORE UPDATE ON activity_logs BEGIN SELECT RAISE(ABORT, 'Activity logs are immutable'); END;");
                $db->exec("CREATE TRIGGER IF NOT EXISTS trg_activity_logs_no_delete BEFORE DELETE ON activity_logs BEGIN SELECT RAISE(ABORT, 'Activity logs are immutable'); END;");
            } else {
                $db->exec("UPDATE announcements SET expires_at = DATE_ADD(COALESCE(reviewed_at, created_at), INTERVAL 2 MONTH) WHERE status IN ('published', 'approved') AND expires_at IS NULL");
                $db->exec("UPDATE announcements SET record_year = YEAR(COALESCE(created_at, NOW())) WHERE record_year IS NULL");
                $db->exec("CREATE TABLE IF NOT EXISTS email_rate_limits (id INT AUTO_INCREMENT PRIMARY KEY, email VARCHAR(150) NOT NULL, purpose VARCHAR(50) NOT NULL, sent_at DATETIME NOT NULL, INDEX idx_email_purpose (email, purpose, sent_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                try { $db->exec("CREATE TRIGGER trg_activity_logs_no_update BEFORE UPDATE ON activity_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Activity logs are immutable'"); } catch (Exception $e) {}
                try { $db->exec("CREATE TRIGGER trg_activity_logs_no_delete BEFORE DELETE ON activity_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Activity logs are immutable'"); } catch (Exception $e) {}
            }
        } catch (Exception $e) {}

        // Auto-sync legacy single image_path into announcement_images table so photos never get lost
        try {
            $db->exec("
                INSERT INTO announcement_images (announcement_id, image_path, created_at)
                SELECT a.id, a.image_path, COALESCE(a.created_at, NOW())
                FROM announcements a
                LEFT JOIN announcement_images ai ON a.id = ai.announcement_id
                WHERE a.image_path IS NOT NULL AND a.image_path != '' AND ai.id IS NULL
            ");
        } catch (Exception $e) {
            try {
                $db->exec("
                    INSERT INTO announcement_images (announcement_id, image_path, created_at)
                    SELECT a.id, a.image_path, COALESCE(a.created_at, datetime('now'))
                    FROM announcements a
                    LEFT JOIN announcement_images ai ON a.id = ai.announcement_id
                    WHERE a.image_path IS NOT NULL AND a.image_path != '' AND ai.id IS NULL
                ");
            } catch (Exception $e2) {}
        }

        // Ensure default categories exist (do not auto-seed users so setup.php runs on empty DB)
        $catCount = (int)$db->query("SELECT COUNT(*) FROM categories")->fetchColumn();
        if ($catCount === 0) {
            $cats = [
                [1, 'Urgent Alert', 'urgent-alert', 'danger', 'alert-triangle'],
                [2, 'Academic Affairs', 'academic-affairs', 'primary', 'book-open'],
                [3, 'Campus Events', 'campus-events', 'success', 'calendar'],
                [4, 'Student Life', 'student-life', 'warning', 'users'],
                [5, 'Admissions & Enrollment', 'admissions', 'info', 'file-text'],
            ];
            foreach ($cats as $cat) {
                $db->prepare("INSERT INTO categories (id, name, slug, badge_color, icon) VALUES (?, ?, ?, ?, ?)")
                   ->execute($cat);
            }
        }
    } catch (Exception $e) {
        error_log("Schema initialization error: " . $e->getMessage());
    }
}

if ($db_connected && $pdo) {
    ensure_schema_exists($pdo, $active_driver);
}

/**
 * Returns active PDO instance or null
 */
function get_db() {
    global $pdo;
    return $pdo;
}

/**
 * Check if database is currently reachable
 */
function is_db_connected() {
    global $db_connected;
    return $db_connected;
}

/**
 * Get active database driver name ('mysql' or 'sqlite')
 */
function get_db_driver() {
    global $active_driver;
    return $active_driver;
}

/**
 * Get error details if connection failed
 */
function get_db_error() {
    global $db_error_message, $db_host, $db_port, $active_driver;
    return [
        'driver' => $active_driver,
        'host' => $db_host,
        'port' => $db_port,
        'message' => $db_error_message
    ];
}

/**
 * Fetch all image paths for a given announcement
 */
function get_announcement_images(int $announcement_id): array {
    $pdo = get_db();
    if (!$pdo || $announcement_id <= 0) return [];

    try {
        $stmt = $pdo->prepare("SELECT id, image_path FROM announcement_images WHERE announcement_id = ? ORDER BY id ASC");
        $stmt->execute([$announcement_id]);
        $rows = $stmt->fetchAll();

        if (!empty($rows)) {
            return $rows;
        }

        // Fallback to legacy single image_path column if present
        $stmtSingle = $pdo->prepare("SELECT image_path FROM announcements WHERE id = ?");
        $stmtSingle->execute([$announcement_id]);
        $single = $stmtSingle->fetchColumn();
        if (!empty($single)) {
            return [['id' => 0, 'image_path' => $single]];
        }
    } catch (Exception $e) {
        error_log("Error fetching announcement images: " . $e->getMessage());
    }

    return [];
}

/**
 * Upload and save multiple images for an announcement
 */
function save_announcement_images(int $announcement_id, array $files_array): array {
    $pdo = get_db();
    if (!$pdo || $announcement_id <= 0 || empty($files_array['name'])) {
        return [];
    }

    $uploadDir = dirname(__DIR__) . '/assets/uploads/announcements/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }

    $saved = [];
    $allowed_exts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    $allowed_mimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/pjpeg', 'image/x-png'];

    // Normalize multiple file arrays if needed
    $names = (array)$files_array['name'];
    $tmps = (array)$files_array['tmp_name'];
    $errors = (array)$files_array['error'];
    $sizes = (array)$files_array['size'];

    for ($i = 0; $i < count($names); $i++) {
        if (($errors[$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            continue;
        }

        $tmpName = $tmps[$i];
        $origName = $names[$i];
        $size = $sizes[$i];

        if ($size > 15 * 1024 * 1024) { // 15MB max per photo
            continue;
        }

        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed_exts, true)) {
            continue;
        }

        // Verify real mime type if finfo available
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $mime = finfo_file($finfo, $tmpName);
                finfo_close($finfo);
                if ($mime && !in_array($mime, $allowed_mimes, true)) {
                    continue;
                }
            }
        }

        // Generate safe unique filename
        $fileName = 'ann_' . $announcement_id . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        $destPath = $uploadDir . $fileName;

        if (move_uploaded_file($tmpName, $destPath)) {
            @chmod($destPath, 0666);
            $webPath = 'assets/uploads/announcements/' . $fileName;

            // Insert into announcement_images table
            try {
                $ins = $pdo->prepare("INSERT INTO announcement_images (announcement_id, image_path, created_at) VALUES (?, ?, ?)");
                $ins->execute([$announcement_id, $webPath, date('Y-m-d H:i:s')]);
                $saved[] = $webPath;
            } catch (Exception $e) {
                error_log("DB image insert error: " . $e->getMessage());
            }
        } else {
            error_log("Failed to move uploaded file: " . $tmpName . " to " . $destPath);
        }
    }

    // Set first image as primary in announcements.image_path
    if (!empty($saved)) {
        try {
            $upd = $pdo->prepare("UPDATE announcements SET image_path = ? WHERE id = ?");
            $upd->execute([$saved[0], $announcement_id]);
        } catch (Exception $e) {
            // ignore
        }
    }

    return $saved;
}

/**
 * Upload an organization logo (office, college, department)
 * Validates extension, mime type, size, and saves to assets/uploads/logos/
 * Returns array: ['success' => bool, 'path' => ?string, 'error' => ?string]
 */
function upload_organization_logo(array $file, string $prefix = 'logo_'): array {
    if (empty($file['name']) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $errorCode = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($errorCode === UPLOAD_ERR_NO_FILE) {
            return ['success' => false, 'path' => null, 'error' => 'No file uploaded.'];
        }
        $errorMsg = match ($errorCode) {
            UPLOAD_ERR_INI_SIZE => 'File exceeds upload_max_filesize directive in php.ini.',
            UPLOAD_ERR_FORM_SIZE => 'File exceeds MAX_FILE_SIZE specified in the form.',
            UPLOAD_ERR_PARTIAL => 'File was only partially uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary upload directory on server.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk.',
            UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the file upload.',
            default => 'Upload failed (error code ' . $errorCode . ').'
        };
        return ['success' => false, 'path' => null, 'error' => $errorMsg];
    }

    $uploadDir = dirname(__DIR__) . '/assets/uploads/logos/';
    if (!is_dir($uploadDir)) {
        if (!mkdir($uploadDir, 0777, true) && !is_dir($uploadDir)) {
            return ['success' => false, 'path' => null, 'error' => 'Failed to create logo upload directory.'];
        }
    }

    $size = $file['size'] ?? 0;
    if ($size > 5 * 1024 * 1024) { // 5MB max
        return ['success' => false, 'path' => null, 'error' => 'File size exceeds 5MB limit.'];
    }

    $allowed_exts = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg'];
    $allowed_mimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/svg+xml'];

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed_exts, true)) {
        return ['success' => false, 'path' => null, 'error' => 'Invalid file format (.' . $ext . '). Please upload JPG, PNG, WEBP, GIF, or SVG.'];
    }

    // Check MIME type if available
    if (function_exists('finfo_open') && !empty($file['tmp_name']) && file_exists($file['tmp_name'])) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        if ($mime && !in_array($mime, $allowed_mimes, true) && $ext !== 'svg') {
            return ['success' => false, 'path' => null, 'error' => 'Invalid file MIME type (' . $mime . ').'];
        }
    }

    $cleanPrefix = preg_replace('/[^a-zA-Z0-9_-]/', '', $prefix);
    if (empty($cleanPrefix)) $cleanPrefix = 'logo_';
    $fileName = $cleanPrefix . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $destPath = $uploadDir . $fileName;

    if (move_uploaded_file($file['tmp_name'], $destPath)) {
        return ['success' => true, 'path' => 'assets/uploads/logos/' . $fileName, 'error' => null];
    }

    return ['success' => false, 'path' => null, 'error' => 'Unable to save uploaded logo to disk. Check permissions on assets/uploads/logos/.'];
}

/**
 * Retrieve logo path for a university office, college, or department by name
 */
function get_organization_logo(?string $org_name, ?string $default = 'assets/images/iscp_logo.png'): string {
    if (empty($org_name)) {
        return $default;
    }

    static $logo_cache = [];
    if (isset($logo_cache[$org_name])) {
        return $logo_cache[$org_name];
    }

    $pdo = get_db();
    if ($pdo) {
        try {
            // Check offices
            $stmt = $pdo->prepare("SELECT logo_path FROM offices WHERE name = ? OR code = ? LIMIT 1");
            $stmt->execute([$org_name, $org_name]);
            $logo = $stmt->fetchColumn();
            if ($logo && file_exists(dirname(__DIR__) . '/' . $logo)) {
                return $logo_cache[$org_name] = $logo;
            }

            // Check colleges
            $stmt = $pdo->prepare("SELECT logo_path FROM colleges WHERE name = ? OR code = ? LIMIT 1");
            $stmt->execute([$org_name, $org_name]);
            $logo = $stmt->fetchColumn();
            if ($logo && file_exists(dirname(__DIR__) . '/' . $logo)) {
                return $logo_cache[$org_name] = $logo;
            }

            // Check departments
            $stmt = $pdo->prepare("SELECT logo_path FROM departments WHERE name = ? OR code = ? LIMIT 1");
            $stmt->execute([$org_name, $org_name]);
            $logo = $stmt->fetchColumn();
            if ($logo && file_exists(dirname(__DIR__) . '/' . $logo)) {
                return $logo_cache[$org_name] = $logo;
            }
        } catch (Exception $e) {
            // Fallback
        }
    }

    return $logo_cache[$org_name] = $default;
}

/**
 * Retrieve a persisted system setting from the database (with request cache)
 */
function get_system_setting(string $key, $default = null) {
    if (!isset($GLOBALS['_system_settings_cache']) || !is_array($GLOBALS['_system_settings_cache'])) {
        $GLOBALS['_system_settings_cache'] = [];
    }
    if (array_key_exists($key, $GLOBALS['_system_settings_cache'])) {
        return $GLOBALS['_system_settings_cache'][$key];
    }
    $db = get_db();
    if ($db) {
        try {
            $stmt = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1");
            $stmt->execute([$key]);
            $val = $stmt->fetchColumn();
            if ($val !== false && $val !== null) {
                return $GLOBALS['_system_settings_cache'][$key] = $val;
            }
        } catch (Exception $e) {
            // Fallback to default
        }
    }
    return $default;
}

/**
 * Persist a system setting into the database
 */
function set_system_setting(string $key, ?string $value): bool {
    $db = get_db();
    if (!$db) return false;
    try {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $db->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?) ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_at = excluded.updated_at");
        } else {
            $stmt = $db->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)");
        }
        $ok = $stmt->execute([$key, $value, date('Y-m-d H:i:s')]);
        if ($ok && isset($GLOBALS['_system_settings_cache']) && is_array($GLOBALS['_system_settings_cache'])) {
            if ($value === null) {
                unset($GLOBALS['_system_settings_cache'][$key]);
            } else {
                $GLOBALS['_system_settings_cache'][$key] = $value;
            }
        }
        return $ok;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Returns built-in factory default portal identity, workflow, and CMS branding settings.
 */
function get_default_portal_settings(): array {
    return [
        'portal_name' => 'International State College of the Philippines',
        'academic_year' => 'A.Y. 2026-2027',
        'academic_term' => '1st Semester',
        'require_approval' => '1',
        'allow_drafts' => '1',
        'allow_carousel' => '1',
        'default_expiration_months' => '2',
        'brand_logo_path' => 'assets/images/iscp_logo.png',
        'brand_bg_path' => 'assets/images/iscp_school.jpg',
        'brand_primary_color' => '#0284c7',
        'brand_secondary_color' => '#0369a1',
        'brand_accent_color' => '#38bdf8',
        'brand_sidebar_color' => '#025c8d',
    ];
}

/**
 * Returns the snapshot of settings captured during initial CMS setup, if available.
 */
function get_initial_setup_snapshot(): ?array {
    $raw = get_system_setting('initial_setup_snapshot', '');
    if (!is_string($raw) || trim($raw) === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || empty($decoded)) {
        return null;
    }
    $defaults = get_default_portal_settings();
    $clean = [];
    foreach ($defaults as $key => $fallback) {
        $val = isset($decoded[$key]) ? trim((string)$decoded[$key]) : $fallback;
        if (($key === 'brand_logo_path' || $key === 'brand_bg_path') && ($val === '' || !file_exists(dirname(__DIR__) . '/' . ltrim($val, '/')))) {
            $val = $fallback;
        }
        $clean[$key] = $val !== '' ? $val : $fallback;
    }
    return $clean;
}

/**
 * Saves the initial setup snapshot so admins can reset back to what was originally configured.
 */
function save_initial_setup_snapshot(array $values, bool $overwrite = false): bool {
    if (!$overwrite && get_initial_setup_snapshot() !== null) {
        return true;
    }
    $defaults = get_default_portal_settings();
    $snapshot = [];
    foreach ($defaults as $key => $fallback) {
        $val = isset($values[$key]) ? trim((string)$values[$key]) : $fallback;
        $snapshot[$key] = $val !== '' ? $val : $fallback;
    }
    return set_system_setting('initial_setup_snapshot', json_encode($snapshot, JSON_UNESCAPED_SLASHES));
}

/**
 * Resets portal identity, workflow policies, and CMS branding back to initial setup or factory defaults.
 */
function reset_portal_settings(string $mode = 'initial'): array {
    $snapshot = get_initial_setup_snapshot();
    $useInitial = ($mode === 'initial' && $snapshot !== null);
    $target = $useInitial ? $snapshot : get_default_portal_settings();

    foreach ($target as $key => $value) {
        if (!set_system_setting($key, (string)$value)) {
            return ['success' => false, 'mode' => $useInitial ? 'initial' : 'factory'];
        }
    }
    set_system_setting('branding_configured', $useInitial ? '1' : '0');

    return ['success' => true, 'mode' => $useInitial ? 'initial' : 'factory'];
}

/**
 * Returns default announcement expiration period in months (default: 2)
 */
function get_default_expiration_months(): int {
    $val = (int)get_system_setting('default_expiration_months', 2);
    return $val > 0 ? $val : 2;
}

/**
 * Computes default expiration datetime (+N months from given date or now)
 */
function calculate_default_expires_at(?string $fromDate = null): string {
    $months = get_default_expiration_months();
    $base = $fromDate ? strtotime($fromDate) : time();
    if (!$base) $base = time();
    return date('Y-m-d H:i:s', strtotime("+{$months} months", $base));
}

/**
 * Automatically expires published/approved announcements whose expires_at timestamp has passed.
 */
function expire_overdue_announcements(?PDO $db = null): int {
    $db = $db ?? get_db();
    if (!$db) return 0;
    try {
        $now = date('Y-m-d H:i:s');
        $stmt = $db->prepare("
            UPDATE announcements
            SET status = 'expired', updated_at = ?
            WHERE status IN ('published', 'approved')
              AND expires_at IS NOT NULL
              AND expires_at <= ?
        ");
        $stmt->execute([$now, $now]);
        return $stmt->rowCount();
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * Checks whether a given role is an administrative/staff role requiring email verification
 */
function is_admin_role(?string $role): bool {
    return in_array($role, [
        'super_admin',
        'admin',
        'university_admin',
        'office_admin',
        'college_admin',
        'department_admin',
        'announcer',
    ], true);
}

/**
 * Records an individual user activity log entry.
 */
function log_activity(string $action, string $description, ?int $userId = null): void {
    $db = get_db();
    if (!$db) return;
    $uid = $userId ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
    if (!$uid) return;
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $stmt = $db->prepare("INSERT INTO activity_logs (user_id, action, description, ip_address, created_at) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$uid, $action, $description, $ip, date('Y-m-d H:i:s')]);
    } catch (Exception $e) {
        // Silently ignore logging failures
    }
}

/**
 * Returns CMS institution branding configuration (logo, name, colors).
 */
function get_institution_branding(string $pathPrefix = ''): array {
    $portalName = trim((string)get_system_setting('portal_name', 'International State College of the Philippines'));
    $logoRel = trim((string)get_system_setting('brand_logo_path', 'assets/images/iscp_logo.png'));
    if ($logoRel === '' || !file_exists(dirname(__DIR__) . '/' . ltrim($logoRel, '/'))) {
        $logoRel = 'assets/images/iscp_logo.png';
    }
    $bgRel = trim((string)get_system_setting('brand_bg_path', 'assets/images/iscp_school.jpg'));
    if ($bgRel === '' || !file_exists(dirname(__DIR__) . '/' . ltrim($bgRel, '/'))) {
        $bgRel = 'assets/images/iscp_school.jpg';
    }
    $primary = trim((string)get_system_setting('brand_primary_color', '#0284c7'));
    $primaryDark = trim((string)get_system_setting('brand_secondary_color', '#0369a1'));
    $accent = trim((string)get_system_setting('brand_accent_color', '#38bdf8'));
    $sidebarBg = trim((string)get_system_setting('brand_sidebar_color', '#025c8d'));

    $validHex = static fn(string $c, string $fallback): string => preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? $c : $fallback;

    return [
        'portal_name' => $portalName !== '' ? $portalName : 'International State College of the Philippines',
        'logo_path' => $pathPrefix . ltrim($logoRel, '/'),
        'raw_logo_path' => ltrim($logoRel, '/'),
        'bg_path' => $pathPrefix . ltrim($bgRel, '/'),
        'raw_bg_path' => ltrim($bgRel, '/'),
        'primary_color' => $validHex($primary, '#0284c7'),
        'primary_dark' => $validHex($primaryDark, '#0369a1'),
        'accent_color' => $validHex($accent, '#38bdf8'),
        'sidebar_bg' => $validHex($sidebarBg, '#025c8d'),
        'configured' => get_system_setting('branding_configured', '0') === '1',
    ];
}

/**
 * Outputs CSS custom property overrides for CMS institution branding.
 */
function get_branding_css_vars(string $pathPrefix = ''): string {
    $b = get_institution_branding($pathPrefix);
    $hexToRgb = static function (string $hex, string $fallback = '2, 132, 199'): string {
        $clean = ltrim($hex, '#');
        if (strlen($clean) !== 6 || !ctype_xdigit($clean)) {
            return $fallback;
        }
        return implode(', ', [
            hexdec(substr($clean, 0, 2)),
            hexdec(substr($clean, 2, 2)),
            hexdec(substr($clean, 4, 2)),
        ]);
    };

    $p = htmlspecialchars($b['primary_color'], ENT_QUOTES, 'UTF-8');
    $pd = htmlspecialchars($b['primary_dark'], ENT_QUOTES, 'UTF-8');
    $ac = htmlspecialchars($b['accent_color'], ENT_QUOTES, 'UTF-8');
    $sb = htmlspecialchars($b['sidebar_bg'], ENT_QUOTES, 'UTF-8');
    $pRgb = $hexToRgb($b['primary_color'], '2, 132, 199');
    $pdRgb = $hexToRgb($b['primary_dark'], '3, 105, 161');
    $acRgb = $hexToRgb($b['accent_color'], '56, 189, 248');
    $sbRgb = $hexToRgb($b['sidebar_bg'], '2, 92, 141');
    $bgUrl = str_replace(["'", "\\", "\n", "\r"], ["%27", "/", "", ""], $b['bg_path']);

    return "<style>:root{"
        . "--primary:{$p};--primary-dark:{$pd};--primary-hover:{$pd};--accent:{$ac};--sidebar-bg:{$sb};"
        . "--primary-rgb:{$pRgb};--primary-dark-rgb:{$pdRgb};--accent-rgb:{$acRgb};--sidebar-rgb:{$sbRgb};"
        . "--primary-light:rgba({$pRgb},0.1);"
        . "--primary-gradient:linear-gradient(135deg,{$p} 0%,{$pd} 100%);"
        . "--brand-bg-image:url('{$bgUrl}');"
        . "}</style>";
}

/**
 * Returns the active institution ID for multi-institution data isolation.
 */
function get_current_institution_id(): int {
    $id = (int)($_ENV['INSTITUTION_ID'] ?? get_system_setting('institution_id', 1));
    return $id > 0 ? $id : 1;
}



