<?php
/**
 * System Settings Page (Super Administrator)
 * Configure institutional portal preferences, publishing workflows, and security policies.
 */

define('APP_INIT', true);
require_once __DIR__ . '/includes/auth.php';
require_once dirname(__DIR__) . '/config/mailer.php';
require_specific_role([ROLE_SUPER_ADMIN, 'admin']);

$currentUser = current_user();
$page_title = 'System Settings';
$page_subtitle = 'Manage institutional portal preferences, announcement expiration, SMTP email, and access configurations.';
$activeNav = 'settings.php';

// Handle Settings Save or SMTP Test
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token()) {
        set_flash('danger', 'Security validation failed.');
    } elseif (($_POST['action'] ?? '') === 'test_smtp') {
        $testTo = trim($_POST['test_email'] ?? $currentUser['email'] ?? '');
        $res = smtp_send_mail(
            $testTo,
            $currentUser['name'] ?? 'Administrator',
            'ISCP Portal - SMTP Configuration Test',
            '<p>This is a test email from the <strong>ISCP Announcement Portal</strong> confirming your SMTP configuration is working.</p>'
        );
        if ($res['success']) {
            set_flash('success', 'Test email sent successfully to ' . h($testTo) . '!');
        } else {
            set_flash('danger', 'SMTP Test Failed: ' . h((string)$res['error']));
        }
    } else {
        set_system_setting('portal_name', trim($_POST['portal_name'] ?? 'International State College of the Philippines'));
        set_system_setting('academic_year', trim($_POST['academic_year'] ?? 'A.Y. 2026-2027'));
        set_system_setting('academic_term', trim($_POST['academic_term'] ?? '1st Semester'));
        set_system_setting('require_approval', isset($_POST['require_approval']) ? '1' : '0');
        set_system_setting('allow_drafts', isset($_POST['allow_drafts']) ? '1' : '0');
        set_system_setting('allow_carousel', isset($_POST['allow_carousel']) ? '1' : '0');

        $expMonths = max(1, min(24, (int)($_POST['default_expiration_months'] ?? 2)));
        set_system_setting('default_expiration_months', (string)$expMonths);

        set_system_setting('smtp_host', trim($_POST['smtp_host'] ?? ''));
        set_system_setting('smtp_port', (string)max(1, (int)($_POST['smtp_port'] ?? 587)));
        set_system_setting('smtp_encryption', trim($_POST['smtp_encryption'] ?? 'tls'));
        set_system_setting('smtp_username', trim($_POST['smtp_username'] ?? ''));
        if (isset($_POST['smtp_password']) && $_POST['smtp_password'] !== '') {
            set_system_setting('smtp_password', $_POST['smtp_password']);
        }
        set_system_setting('smtp_from_email', trim($_POST['smtp_from_email'] ?? ''));
        set_system_setting('smtp_from_name', trim($_POST['smtp_from_name'] ?? 'ISCP Announcement Portal'));

        // CMS Branding & Color Customization
        $validHex = static fn(string $c, string $fb): string => preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? $c : $fb;
        set_system_setting('brand_primary_color', $validHex(trim($_POST['brand_primary_color'] ?? ''), '#0284c7'));
        set_system_setting('brand_secondary_color', $validHex(trim($_POST['brand_secondary_color'] ?? ''), '#0369a1'));
        set_system_setting('brand_accent_color', $validHex(trim($_POST['brand_accent_color'] ?? ''), '#38bdf8'));
        set_system_setting('brand_sidebar_color', $validHex(trim($_POST['brand_sidebar_color'] ?? ''), '#025c8d'));

        if (!empty($_FILES['brand_logo']) && ($_FILES['brand_logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $logoUp = upload_organization_logo($_FILES['brand_logo'], 'brand');
            if ($logoUp['success']) {
                set_system_setting('brand_logo_path', $logoUp['path']);
            } else {
                set_flash('warning', 'Settings saved, but logo upload failed: ' . h((string)$logoUp['error']));
                header('Location: settings.php');
                exit;
            }
        }
        if (!empty($_FILES['brand_bg']) && ($_FILES['brand_bg']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $bgUp = upload_organization_logo($_FILES['brand_bg'], 'brand_bg');
            if ($bgUp['success']) {
                set_system_setting('brand_bg_path', $bgUp['path']);
            } else {
                set_flash('warning', 'Settings saved, but background upload failed: ' . h((string)$bgUp['error']));
                header('Location: settings.php');
                exit;
            }
        }
        set_system_setting('branding_configured', '1');

        set_flash('success', 'Portal configuration, CMS branding, expiration policy, and SMTP settings have been saved.');
    }
    header('Location: settings.php');
    exit;
}

$portalName = get_system_setting('portal_name', 'International State College of the Philippines');
$academicYear = get_system_setting('academic_year', 'A.Y. 2026-2027');
$academicTerm = get_system_setting('academic_term', '1st Semester');
$requireApproval = get_system_setting('require_approval', '1') === '1';
$allowDrafts = get_system_setting('allow_drafts', '1') === '1';
$allowCarousel = get_system_setting('allow_carousel', '1') === '1';
$defaultExpMonths = get_default_expiration_months();
$smtpCfg = get_smtp_config();
$branding = get_institution_branding('../');

require_once __DIR__ . '/includes/header.php';
?>

    <div style="display: grid; grid-template-columns: minmax(0, 1.8fr) minmax(300px, 1fr); gap: 1.75rem; align-items: start;">
        
        <!-- Left Column: Primary Settings Sections -->
        <div>
        <form method="POST" action="settings.php" id="settingsForm" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <!-- Section 1: Institutional Portal Identity -->
            <div class="content-card" style="margin-bottom: 1.5rem;">
                <div class="card-header">
                    <div class="card-header-left">
                        <i class="fa-solid fa-school" style="color: var(--primary); font-size: 1.25rem;"></i>
                        <h2 class="card-title">Institutional Identity &amp; Term</h2>
                    </div>
                </div>

                <div class="card-body">
                    <div class="form-group">
                        <label class="form-label">
                            <i class="fa-solid fa-building-columns" style="color: var(--primary);"></i>
                            <span>University Portal Name</span>
                        </label>
                        <input 
                            type="text" 
                            name="portal_name" 
                            class="form-control" 
                            value="<?= h($portalName) ?>" 
                            required
                        >
                        <div class="form-hint">
                            <i class="fa-solid fa-circle-info"></i>
                            <span>Displayed in the public bulletin header and system emails.</span>
                        </div>
                    </div>

                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem;">
                        <div class="form-group" style="margin-bottom: 0;">
                            <label class="form-label">
                                <i class="fa-regular fa-calendar" style="color: var(--primary);"></i>
                                <span>Academic Year</span>
                            </label>
                            <input 
                                type="text" 
                                name="academic_year" 
                                class="form-control" 
                                value="<?= h($academicYear) ?>" 
                                required
                            >
                        </div>

                        <div class="form-group" style="margin-bottom: 0;">
                            <label class="form-label">
                                <i class="fa-solid fa-clock-rotate-left" style="color: var(--primary);"></i>
                                <span>Current Semester / Term</span>
                            </label>
                            <select name="academic_term" class="form-control">
                                <option value="1st Semester" <?= $academicTerm === '1st Semester' ? 'selected' : '' ?>>1st Semester</option>
                                <option value="2nd Semester" <?= $academicTerm === '2nd Semester' ? 'selected' : '' ?>>2nd Semester</option>
                                <option value="Midyear / Summer" <?= $academicTerm === 'Midyear / Summer' ? 'selected' : '' ?>>Midyear / Summer Term</option>
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Section 2: Announcement Publishing & Review Workflow -->
            <div class="content-card" style="margin-bottom: 1.5rem;">
                <div class="card-header">
                    <div class="card-header-left">
                        <i class="fa-solid fa-code-branch" style="color: var(--primary); font-size: 1.25rem;"></i>
                        <h2 class="card-title">Announcement Workflow &amp; Publishing Rules</h2>
                    </div>
                </div>

                <div class="card-body">
                    <p style="font-size: 0.88rem; color: #64748b; margin-bottom: 1.25rem; line-height: 1.5;">
                        Configure multi-tier authorization workflows and review stages for announcements before they go live on the public bulletin board.
                    </p>

                    <div style="display: flex; flex-direction: column; gap: 1rem;">
                        <!-- Workflow Toggle 1 -->
                        <label class="toggle-option-card" style="padding: 1rem 1.25rem;">
                            <input type="checkbox" name="require_approval" value="1" <?= $requireApproval ? 'checked' : '' ?> style="accent-color: #0284c7; width: 20px; height: 20px;">
                            <div style="flex: 1;">
                                <div style="font-weight: 700; font-size: 0.92rem; color: var(--text-main);">
                                    Require Review &amp; Approval for Department Submissions
                                </div>
                                <div style="font-size: 0.8rem; color: #64748b; margin-top: 0.2rem; line-height: 1.45;">
                                    When enabled, submissions from Department Administrators are routed to <em>Pending Approvals</em>. Super and University Administrators review and authorize them.
                                </div>
                            </div>
                        </label>

                        <!-- Workflow Toggle 2 -->
                        <label class="toggle-option-card" style="padding: 1rem 1.25rem;">
                            <input type="checkbox" name="allow_drafts" value="1" <?= $allowDrafts ? 'checked' : '' ?> style="accent-color: #0284c7; width: 20px; height: 20px;">
                            <div style="flex: 1;">
                                <div style="font-weight: 700; font-size: 0.92rem; color: var(--text-main);">
                                    Enable Announcement Scheduling &amp; Drafts
                                </div>
                                <div style="font-size: 0.8rem; color: #64748b; margin-top: 0.2rem; line-height: 1.45;">
                                    Allows authorized administrators to save in-progress drafts or schedule announcements to auto-publish on a future date and time.
                                </div>
                            </div>
                        </label>

                        <!-- Workflow Toggle 3 -->
                        <label class="toggle-option-card" style="padding: 1rem 1.25rem;">
                            <input type="checkbox" name="allow_carousel" value="1" <?= $allowCarousel ? 'checked' : '' ?> style="accent-color: #0284c7; width: 20px; height: 20px;">
                            <div style="flex: 1;">
                                <div style="font-weight: 700; font-size: 0.92rem; color: var(--text-main);">
                                    Multi-Photo Carousel &amp; Image Attachments
                                </div>
                                <div style="font-size: 0.8rem; color: #64748b; margin-top: 0.2rem; line-height: 1.45;">
                                    Permits authors to upload multiple infographics and images with automatic thumbnail rendering and full-screen gallery modal.
                                </div>
                            </div>
                        </label>

                        <!-- Default Expiration Period -->
                        <div class="form-group" style="margin-top: 0.5rem; margin-bottom: 0; padding: 1rem 1.25rem; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: var(--radius-md);">
                            <label class="form-label" style="margin-bottom: 0.4rem;">
                                <i class="fa-solid fa-hourglass-half" style="color: var(--primary);"></i>
                                <span>Default Announcement Expiration Period (Months)</span>
                            </label>
                            <input type="number" name="default_expiration_months" class="form-control" min="1" max="24" value="<?= (int)$defaultExpMonths ?>" style="max-width: 160px;" required>
                            <div class="form-hint">
                                <i class="fa-solid fa-circle-info"></i>
                                <span>Published announcements automatically expire after this duration (default: 2 months). Super Admins can override or extend expiration per announcement.</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Section 3: SMTP Email Verification Configuration -->
            <div class="content-card" style="margin-bottom: 1.5rem;">
                <div class="card-header">
                    <div class="card-header-left">
                        <i class="fa-solid fa-envelope-circle-check" style="color: var(--primary); font-size: 1.25rem;"></i>
                        <h2 class="card-title">SMTP Email Verification Settings</h2>
                    </div>
                </div>
                <div class="card-body">
                    <p style="font-size: 0.85rem; color: #64748b; margin-bottom: 1.15rem; line-height: 1.5;">
                        Used to send verification links and pre-generated passwords to administrator accounts. Values saved here override <code>.env</code> defaults.
                    </p>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 1rem;">
                        <div class="form-group">
                            <label class="form-label">SMTP Host</label>
                            <input type="text" name="smtp_host" class="form-control" value="<?= h($smtpCfg['host']) ?>" placeholder="e.g. smtp.gmail.com">
                        </div>
                        <div class="form-group">
                            <label class="form-label">SMTP Port</label>
                            <input type="number" name="smtp_port" class="form-control" value="<?= (int)$smtpCfg['port'] ?>" placeholder="587">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Encryption</label>
                            <select name="smtp_encryption" class="form-control">
                                <option value="tls" <?= $smtpCfg['encryption'] === 'tls' ? 'selected' : '' ?>>TLS (STARTTLS - Port 587)</option>
                                <option value="ssl" <?= $smtpCfg['encryption'] === 'ssl' ? 'selected' : '' ?>>SSL (Port 465)</option>
                                <option value="none" <?= $smtpCfg['encryption'] === 'none' ? 'selected' : '' ?>>None (Plain)</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">SMTP Username</label>
                            <input type="text" name="smtp_username" class="form-control" value="<?= h($smtpCfg['username']) ?>" placeholder="your-email@gmail.com">
                        </div>
                        <div class="form-group">
                            <label class="form-label">SMTP Password / App Password</label>
                            <input type="password" name="smtp_password" class="form-control" value="" placeholder="<?= !empty($smtpCfg['password']) ? '•••••••• (Saved - leave blank to keep)' : 'Enter SMTP password' ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label">From Email Address</label>
                            <input type="email" name="smtp_from_email" class="form-control" value="<?= h($smtpCfg['from_email']) ?>" placeholder="noreply@iscp.edu.ph">
                        </div>
                    </div>
                    <div class="form-group" style="margin-bottom: 0;">
                        <label class="form-label">From Display Name</label>
                        <input type="text" name="smtp_from_name" class="form-control" value="<?= h($smtpCfg['from_name']) ?>" placeholder="ISCP Announcement Portal">
                    </div>
                </div>
            </div>

            <!-- Section 4: CMS School Branding & Color Wheel -->
            <div class="content-card" style="margin-bottom: 1.5rem;">
                <div class="card-header">
                    <div class="card-header-left">
                        <i class="fa-solid fa-palette" style="color: var(--primary); font-size: 1.25rem;"></i>
                        <h2 class="card-title">CMS School Branding &amp; Color Customization</h2>
                    </div>
                </div>
                <div class="card-body">
                    <p style="font-size: 0.85rem; color: #64748b; margin-bottom: 1.25rem; line-height: 1.5;">
                        Customize your institution's official logo and color scheme across the entire portal. Use the interactive color wheel and inspect the live preview before saving.
                    </p>

                    <!-- Logo Upload -->
                    <div class="form-group" style="display: flex; align-items: center; gap: 1.25rem; flex-wrap: wrap; padding: 1rem; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; margin-bottom: 1.25rem;">
                        <img id="brandLogoPreview" src="<?= h($branding['logo_path']) ?>" alt="School Logo" style="width: 64px; height: 64px; object-fit: contain; border-radius: 10px; background: #fff; border: 1px solid #cbd5e1; padding: 4px;">
                        <div style="flex: 1; min-width: 220px;">
                            <label class="form-label" style="margin-bottom: 0.35rem;">Official Institution Logo</label>
                            <input type="file" name="brand_logo" id="brandLogoInput" class="form-control" accept="image/png,image/jpeg,image/webp,image/svg+xml">
                            <div class="form-hint">Applied to the navbar, sidebar, login, and public bulletin board.</div>
                        </div>
                    </div>

                    <!-- Background Upload -->
                    <div class="form-group" style="display: flex; align-items: center; gap: 1.25rem; flex-wrap: wrap; padding: 1rem; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; margin-bottom: 1.25rem;">
                        <img id="brandBgPreview" src="<?= h($branding['bg_path']) ?>" alt="Portal Background" style="width: 96px; height: 64px; object-fit: cover; border-radius: 10px; background: #fff; border: 1px solid #cbd5e1;">
                        <div style="flex: 1; min-width: 220px;">
                            <label class="form-label" style="margin-bottom: 0.35rem;">Portal / Login Background Image</label>
                            <input type="file" name="brand_bg" id="brandBgInput" class="form-control" accept="image/png,image/jpeg,image/webp">
                            <div class="form-hint">Applied to the Sign In, Registration, and Password Recovery pages.</div>
                        </div>
                    </div>

                    <!-- Interactive Color Wheel + Color Inputs + Live Preview -->
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 1.5rem; align-items: start;">
                        <div>
                            <label class="form-label">Interactive Color Wheel (Click/Drag to Pick Primary)</label>
                            <div style="display: flex; align-items: center; gap: 1rem; margin-bottom: 1rem;">
                                <canvas id="colorWheelCanvas" width="160" height="160" style="border-radius: 50%; cursor: crosshair; box-shadow: 0 4px 12px rgba(0,0,0,0.12);"></canvas>
                                <div style="display: flex; flex-direction: column; gap: 0.55rem; flex: 1;">
                                    <div>
                                        <label style="font-size: 0.75rem; font-weight: 700; color: #475569; display: block;">Primary Color</label>
                                        <input type="color" name="brand_primary_color" id="brandPrimaryColor" value="<?= h($branding['primary_color']) ?>" style="width: 100%; height: 34px; border: 1px solid #cbd5e1; border-radius: 6px; cursor: pointer;">
                                    </div>
                                    <div>
                                        <label style="font-size: 0.75rem; font-weight: 700; color: #475569; display: block;">Secondary / Hover</label>
                                        <input type="color" name="brand_secondary_color" id="brandSecondaryColor" value="<?= h($branding['primary_dark']) ?>" style="width: 100%; height: 34px; border: 1px solid #cbd5e1; border-radius: 6px; cursor: pointer;">
                                    </div>
                                    <div>
                                        <label style="font-size: 0.75rem; font-weight: 700; color: #475569; display: block;">Accent Color</label>
                                        <input type="color" name="brand_accent_color" id="brandAccentColor" value="<?= h($branding['accent_color']) ?>" style="width: 100%; height: 34px; border: 1px solid #cbd5e1; border-radius: 6px; cursor: pointer;">
                                    </div>
                                    <div>
                                        <label style="font-size: 0.75rem; font-weight: 700; color: #475569; display: block;">Sidebar Background</label>
                                        <input type="color" name="brand_sidebar_color" id="brandSidebarColor" value="<?= h($branding['sidebar_bg']) ?>" style="width: 100%; height: 34px; border: 1px solid #cbd5e1; border-radius: 6px; cursor: pointer;">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Live Preview Box -->
                        <div>
                            <label class="form-label">Live Branding Preview</label>
                            <div id="brandingLivePreview" style="border: 1px solid #cbd5e1; border-radius: 12px; overflow: hidden; background: #f8fafc; box-shadow: 0 4px 14px rgba(15,23,42,0.08);">
                                <div id="prevNavbar" style="background: <?= h($branding['primary_color']) ?>; color: #fff; padding: 0.75rem 1rem; display: flex; align-items: center; gap: 0.6rem;">
                                    <img id="prevLogoImg" src="<?= h($branding['logo_path']) ?>" style="width: 28px; height: 28px; object-fit: contain; background: #fff; border-radius: 50%; padding: 2px;">
                                    <span style="font-weight: 700; font-size: 0.82rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= h($portalName) ?></span>
                                </div>
                                <div style="display: flex; min-height: 120px;">
                                    <div id="prevSidebar" style="width: 90px; background: <?= h($branding['sidebar_bg']) ?>; padding: 0.75rem 0.5rem; color: #fff; font-size: 0.7rem;">
                                        <div style="background: rgba(255,255,255,0.22); padding: 0.35rem 0.45rem; border-radius: 5px; margin-bottom: 0.35rem; font-weight: 700;">Dashboard</div>
                                        <div style="opacity: 0.8; padding: 0.3rem 0.45rem;">Bulletins</div>
                                    </div>
                                    <div style="flex: 1; padding: 0.85rem;">
                                        <span id="prevBadge" style="display: inline-block; background: <?= h($branding['accent_color']) ?>; color: #0f172a; font-size: 0.68rem; font-weight: 800; padding: 0.2rem 0.55rem; border-radius: 999px; margin-bottom: 0.5rem;">Official Notice</span>
                                        <div style="font-size: 0.82rem; font-weight: 700; color: #0f172a; margin-bottom: 0.6rem;">Sample Announcement Card</div>
                                        <button type="button" id="prevBtn" style="background: linear-gradient(135deg, <?= h($branding['primary_color']) ?>, <?= h($branding['primary_dark']) ?>); color: #fff; border: none; border-radius: 6px; padding: 0.35rem 0.8rem; font-size: 0.75rem; font-weight: 700;">Primary Action</button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Action Buttons -->
            <div style="display: flex; gap: 0.75rem; align-items: center; flex-wrap: wrap;">
                <button type="submit" class="btn btn-primary" style="padding: 0.75rem 1.75rem;">
                    <i class="fa-solid fa-floppy-disk"></i>
                    <span>Save Portal Settings</span>
                </button>
                <a href="index.php" class="btn btn-outline" style="padding: 0.75rem 1.25rem;">Cancel</a>
            </div>
        </form>
        </div>

    <!-- Right Column: System Information, SMTP Test & Status Overview -->
    <div>
        <div class="content-card" style="margin-bottom: 1.5rem;">
            <div class="card-header">
                <div class="card-header-left">
                    <i class="fa-solid fa-paper-plane" style="color: var(--primary);"></i>
                    <h3 class="card-title" style="font-size: 1rem;">Test SMTP Delivery</h3>
                </div>
            </div>
            <div class="card-body">
                <form method="POST" action="settings.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="test_smtp">
                    <div class="form-group" style="margin-bottom: 0.75rem;">
                        <label class="form-label" style="font-size: 0.82rem;">Recipient Email</label>
                        <input type="email" name="test_email" class="form-control" value="<?= h($currentUser['email'] ?? '') ?>" required>
                    </div>
                    <button type="submit" class="btn btn-outline btn-sm" style="width: 100%;">
                        <i class="fa-solid fa-envelope"></i> Send Test Email
                    </button>
                </form>
            </div>
        </div>
            <!-- System Status Card -->
            <div class="content-card" style="margin-bottom: 1.5rem;">
                <div class="card-header">
                    <div class="card-header-left">
                        <i class="fa-solid fa-shield-halved" style="color: var(--primary);"></i>
                        <h3 class="card-title" style="font-size: 1rem;">System &amp; Security</h3>
                    </div>
                </div>
                <div class="card-body" style="font-size: 0.88rem; line-height: 1.6;">
                    <div style="display: flex; justify-content: space-between; padding-bottom: 0.75rem; border-bottom: 1px solid #f1f5f9;">
                        <span style="color: #64748b;">Access Control (RBAC):</span>
                        <span style="font-weight: 700; color: #059669;"><i class="fa-solid fa-circle-check"></i> Enforced</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; padding: 0.75rem 0; border-bottom: 1px solid #f1f5f9;">
                        <span style="color: #64748b;">Public Bulletin:</span>
                        <span style="font-weight: 700; color: #0284c7;"><i class="fa-solid fa-globe"></i> Active</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; padding: 0.75rem 0; border-bottom: 1px solid #f1f5f9;">
                        <span style="color: #64748b;">Password Security:</span>
                        <span style="font-weight: 600; color: var(--text-main);">Bcrypt Hashing</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; padding: 0.75rem 0; border-bottom: 1px solid #f1f5f9;">
                        <span style="color: #64748b;">Session Protection:</span>
                        <span style="font-weight: 600; color: var(--text-main);">CSRF Tokenized</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; padding-top: 0.75rem;">
                        <span style="color: #64748b;">Timezone:</span>
                        <span style="font-weight: 600; color: var(--text-main);">Asia/Manila (GMT+8)</span>
                    </div>
                </div>
            </div>

            <!-- Quick Tip Card -->
            <div style="background: linear-gradient(135deg, #025c8d 0%, #0373af 100%); color: #ffffff; border-radius: var(--radius-md); padding: 1.25rem; box-shadow: var(--shadow-sm);">
                <div style="font-size: 0.95rem; font-weight: 700; display: flex; align-items: center; gap: 0.5rem; margin-bottom: 0.5rem;">
                    <i class="fa-solid fa-circle-info"></i>
                    <span>Super Administrator Tip</span>
                </div>
                <p style="font-size: 0.82rem; line-height: 1.5; color: #e0f2fe; margin-bottom: 0;">
                    Changes to institutional terminology and publishing workflows apply immediately across all administrative tiers.
                </p>
            </div>
        </div>

    </div>

<script>
(function() {
    const canvas = document.getElementById('colorWheelCanvas');
    const primaryInput = document.getElementById('brandPrimaryColor');
    const secondaryInput = document.getElementById('brandSecondaryColor');
    const accentInput = document.getElementById('brandAccentColor');
    const sidebarInput = document.getElementById('brandSidebarColor');
    const logoInput = document.getElementById('brandLogoInput');

    function updatePreview() {
        const p = primaryInput.value;
        const s = secondaryInput.value;
        const a = accentInput.value;
        const sb = sidebarInput.value;
        document.getElementById('prevNavbar').style.background = p;
        document.getElementById('prevSidebar').style.background = sb;
        document.getElementById('prevBadge').style.background = a;
        document.getElementById('prevBtn').style.background = 'linear-gradient(135deg, ' + p + ', ' + s + ')';
    }

    [primaryInput, secondaryInput, accentInput, sidebarInput].forEach(el => {
        if (el) el.addEventListener('input', updatePreview);
    });

    if (logoInput) {
        logoInput.addEventListener('change', function() {
            const file = this.files && this.files[0];
            if (file) {
                const reader = new FileReader();
                reader.onload = e => {
                    document.getElementById('brandLogoPreview').src = e.target.result;
                    document.getElementById('prevLogoImg').src = e.target.result;
                };
                reader.readAsDataURL(file);
            }
        });
    }
    const bgInput = document.getElementById('brandBgInput');
    if (bgInput) {
        bgInput.addEventListener('change', function() {
            const file = this.files && this.files[0];
            if (file) {
                const reader = new FileReader();
                reader.onload = e => {
                    document.getElementById('brandBgPreview').src = e.target.result;
                };
                reader.readAsDataURL(file);
            }
        });
    }

    if (canvas) {
        const ctx = canvas.getContext('2d');
        const cx = canvas.width / 2;
        const cy = canvas.height / 2;
        const radius = cx - 2;

        for (let angle = 0; angle < 360; angle++) {
            const start = (angle - 1) * Math.PI / 180;
            const end = (angle + 1) * Math.PI / 180;
            ctx.beginPath();
            ctx.moveTo(cx, cy);
            ctx.arc(cx, cy, radius, start, end);
            ctx.closePath();
            const grad = ctx.createRadialGradient(cx, cy, 0, cx, cy, radius);
            grad.addColorStop(0, '#ffffff');
            grad.addColorStop(1, 'hsl(' + angle + ', 85%, 50%)');
            ctx.fillStyle = grad;
            ctx.fill();
        }

        function rgbToHex(r, g, b) {
            return '#' + [r, g, b].map(x => Math.max(0, Math.min(255, x)).toString(16).padStart(2, '0')).join('');
        }

        function pickFromWheel(e) {
            const rect = canvas.getBoundingClientRect();
            const x = Math.round((e.clientX - rect.left) * (canvas.width / rect.width));
            const y = Math.round((e.clientY - rect.top) * (canvas.height / rect.height));
            const dx = x - cx, dy = y - cy;
            if (dx * dx + dy * dy > radius * radius) return;
            const d = ctx.getImageData(x, y, 1, 1).data;
            primaryInput.value = rgbToHex(d[0], d[1], d[2]);
            secondaryInput.value = rgbToHex(Math.round(d[0] * 0.78), Math.round(d[1] * 0.78), Math.round(d[2] * 0.78));
            sidebarInput.value = rgbToHex(Math.round(d[0] * 0.65), Math.round(d[1] * 0.65), Math.round(d[2] * 0.65));
            updatePreview();
        }

        let dragging = false;
        canvas.addEventListener('mousedown', e => { dragging = true; pickFromWheel(e); });
        window.addEventListener('mouseup', () => { dragging = false; });
        canvas.addEventListener('mousemove', e => { if (dragging) pickFromWheel(e); });
    }
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
