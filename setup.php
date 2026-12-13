<?php
/**
 * Initial Institution CMS & Super Admin Setup
 * Vertical 2-Step Wizard:
 *   Step 1: Institution Branding (Name, Logo, Background, Color Wheel & Live Preview)
 *   Step 2: Super Administrator Account Creation
 *   Completion: "You're All Set!" Modal directing to Admin Dashboard
 */

session_start();
require_once __DIR__ . '/config/database.php';

$pdo = get_db();
$isDoneModal = (isset($_GET['done']) && $_GET['done'] === '1' && !empty($_SESSION['user_id']) && ($_SESSION['user_role'] ?? '') === 'super_admin');
$hasSuperAdmin = false;

if ($pdo) {
    try {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role IN ('super_admin', 'admin')")->fetchColumn();
        $hasSuperAdmin = ($count > 0);
    } catch (Exception $e) {
        $hasSuperAdmin = false;
    }
}

// If a Super Admin already exists and we are not showing the post-setup completion modal, redirect
if ($hasSuperAdmin && !$isDoneModal) {
    header('Location: login.php');
    exit;
}

$branding = get_institution_branding();
$error = '';
$activeStep = 1;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isDoneModal) {
    $portalName = trim($_POST['portal_name'] ?? '');
    $adminName = trim($_POST['admin_name'] ?? '');
    $adminEmail = trim($_POST['admin_email'] ?? '');
    $adminPassword = $_POST['admin_password'] ?? '';
    $adminConfirm = $_POST['admin_confirm_password'] ?? '';

    $validHex = static fn(string $c, string $fb): string => preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? $c : $fb;
    $primaryColor = $validHex(trim($_POST['brand_primary_color'] ?? ''), '#0284c7');
    $secondaryColor = $validHex(trim($_POST['brand_secondary_color'] ?? ''), '#0369a1');
    $accentColor = $validHex(trim($_POST['brand_accent_color'] ?? ''), '#38bdf8');
    $sidebarColor = $validHex(trim($_POST['brand_sidebar_color'] ?? ''), '#025c8d');

    if (empty($portalName)) {
        $error = 'Institution / University name is required.';
        $activeStep = 1;
    } elseif (empty($adminName) || strlen($adminName) < 2) {
        $error = 'Super Administrator full name is required.';
        $activeStep = 2;
    } elseif (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
        $error = 'A valid Super Administrator email address is required.';
        $activeStep = 2;
    } elseif (strlen($adminPassword) < 8) {
        $error = 'Super Administrator password must be at least 8 characters.';
        $activeStep = 2;
    } elseif ($adminPassword !== $adminConfirm) {
        $error = 'Password and confirmation password do not match.';
        $activeStep = 2;
    } elseif (!$pdo) {
        $error = 'Database is currently unreachable.';
    } else {
        try {
            if (!empty($_FILES['brand_logo']) && ($_FILES['brand_logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $logoUp = upload_organization_logo($_FILES['brand_logo'], 'brand');
                if ($logoUp['success']) {
                    set_system_setting('brand_logo_path', $logoUp['path']);
                } else {
                    $error = 'Logo upload failed: ' . $logoUp['error'];
                    $activeStep = 1;
                }
            }
            if ($error === '' && !empty($_FILES['brand_bg']) && ($_FILES['brand_bg']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $bgUp = upload_organization_logo($_FILES['brand_bg'], 'brand_bg');
                if ($bgUp['success']) {
                    set_system_setting('brand_bg_path', $bgUp['path']);
                } else {
                    $error = 'Background upload failed: ' . $bgUp['error'];
                    $activeStep = 1;
                }
            }

            if ($error === '') {
                set_system_setting('portal_name', $portalName);
                set_system_setting('brand_primary_color', $primaryColor);
                set_system_setting('brand_secondary_color', $secondaryColor);
                set_system_setting('brand_accent_color', $accentColor);
                set_system_setting('brand_sidebar_color', $sidebarColor);
                set_system_setting('branding_configured', '1');

                $brandingNow = get_institution_branding();
                save_initial_setup_snapshot([
                    'portal_name' => $portalName,
                    'brand_logo_path' => $brandingNow['raw_logo_path'],
                    'brand_bg_path' => $brandingNow['raw_bg_path'],
                    'brand_primary_color' => $primaryColor,
                    'brand_secondary_color' => $secondaryColor,
                    'brand_accent_color' => $accentColor,
                    'brand_sidebar_color' => $sidebarColor,
                ], true);

                $hash = password_hash($adminPassword, PASSWORD_DEFAULT);
                $now = date('Y-m-d H:i:s');
                $ins = $pdo->prepare("
                    INSERT INTO users (name, email, password_hash, role, email_verified, email_verified_at, status, created_at)
                    VALUES (?, ?, ?, 'super_admin', 1, ?, 'active', ?)
                ");
                $ins->execute([$adminName, $adminEmail, $hash, $now, $now]);
                $newAdminId = (int)$pdo->lastInsertId();

                log_activity('cms_setup_complete', 'Initial CMS branding configured and Super Admin account created.', $newAdminId);

                // Sign in the new Super Admin and show the "You're All Set!" modal directing to dashboard
                session_regenerate_id(true);
                $_SESSION['user_id'] = $newAdminId;
                $_SESSION['user_name'] = $adminName;
                $_SESSION['user_email'] = $adminEmail;
                $_SESSION['user_role'] = 'super_admin';
                $_SESSION['logged_in_with_email'] = true;

                header('Location: setup.php?done=1');
                exit;
            }
        } catch (PDOException $e) {
            $error = 'Setup failed: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Institution CMS &amp; Super Admin Setup</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <?= get_branding_css_vars() ?>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        html, body {
            height: 100%;
            margin: 0;
            padding: 0;
            overflow: hidden;
        }
        body {
            font-family: 'Plus Jakarta Sans', system-ui, sans-serif;
            height: 100vh;
            background-color: #ffffff;
            color: #0f172a;
        }
        .setup-shell {
            width: 100%;
            max-width: 100%;
            height: 100vh;
            margin: 0;
            background: #ffffff;
            border-radius: 0;
            box-shadow: none;
            border: none;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            position: relative;
        }
        /* Subtle Abstract Background Shapes on Clean White */
        .abstract-shapes {
            position: absolute;
            inset: 0;
            pointer-events: none;
            z-index: 0;
            overflow: hidden;
        }
        .shape-blob-1 {
            position: absolute;
            top: -110px;
            right: -90px;
            width: 360px;
            height: 360px;
            border-radius: 44% 56% 65% 35% / 41% 52% 48% 59%;
            background: radial-gradient(circle at 30% 30%, rgba(56, 189, 248, 0.16), rgba(2, 132, 199, 0.05));
        }
        .shape-blob-2 {
            position: absolute;
            bottom: -130px;
            left: -100px;
            width: 420px;
            height: 420px;
            border-radius: 61% 39% 48% 52% / 53% 38% 62% 47%;
            background: radial-gradient(circle at 60% 40%, rgba(99, 102, 241, 0.12), rgba(14, 165, 233, 0.04));
        }
        .shape-ring {
            position: absolute;
            bottom: 70px;
            right: 5%;
            width: 190px;
            height: 190px;
            border-radius: 50%;
            border: 24px solid rgba(2, 132, 199, 0.06);
        }
        .shape-dots {
            position: absolute;
            top: 120px;
            left: 28px;
            width: 110px;
            height: 110px;
            background-image: radial-gradient(rgba(2, 132, 199, 0.18) 2px, transparent 2px);
            background-size: 16px 16px;
            opacity: 0.7;
        }
        .setup-header, .h-stepper, .setup-body { position: relative; z-index: 2; }
        .setup-shell::before {
            content: "";
            display: block;
            height: 4px;
            flex-shrink: 0;
            background: linear-gradient(90deg, var(--primary, #0284c7), var(--accent, #38bdf8), var(--primary-dark, #0369a1));
        }
        .setup-header {
            padding: 0.9rem 2rem 0.75rem;
            border-bottom: 1px solid #e2e8f0;
            text-align: center;
            flex-shrink: 0;
        }
        .setup-header h1 { font-size: 1.35rem; font-weight: 800; color: #0f172a; margin-bottom: 0.2rem; }
        .setup-header p { font-size: 0.85rem; color: #64748b; }

        /* Horizontal Stepper Bar */
        .h-stepper {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.75rem;
            padding: 0.65rem 2rem;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            flex-shrink: 0;
        }
        .h-step {
            display: flex;
            align-items: center;
            gap: 0.6rem;
            cursor: pointer;
        }
        .h-step-circle {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: 0.85rem;
            background: #e2e8f0;
            color: #64748b;
            transition: all 0.25s ease;
        }
        .h-step-label {
            font-size: 0.86rem;
            font-weight: 700;
            color: #64748b;
        }
        .h-step.is-active .h-step-circle {
            background: var(--primary, #0284c7);
            color: #ffffff;
            box-shadow: 0 0 0 4px rgba(2, 132, 199, 0.16);
        }
        .h-step.is-active .h-step-label { color: #0f172a; }
        .h-step.is-done .h-step-circle {
            background: #10b981;
            color: #ffffff;
        }
        .h-step.is-done .h-step-label { color: #059669; }
        .h-step-line {
            flex: 1;
            max-width: 110px;
            height: 2px;
            background: #cbd5e1;
            transition: background 0.25s ease;
        }
        .h-step-line.is-done { background: #10b981; }

        .setup-body { flex: 1; padding: 1.25rem clamp(1.5rem, 4vw, 3.5rem); overflow: hidden; display: flex; flex-direction: column; }
        #setupWizardForm { flex: 1; display: flex; flex-direction: column; min-height: 0; }
        .step-pane { display: none; }
        .step-pane.is-active { display: flex; flex-direction: column; justify-content: space-between; flex: 1; min-height: 0; animation: fadeStep 0.25s ease; }
        @keyframes fadeStep { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: translateY(0); } }

        .form-group { margin-bottom: 0.75rem; }
        .form-label { display: block; font-size: 0.8rem; font-weight: 700; color: #334155; margin-bottom: 0.3rem; }
        .form-control {
            width: 100%;
            padding: 0.58rem 0.85rem;
            border: 1.5px solid #cbd5e1;
            border-radius: 10px;
            font-size: 0.88rem;
            font-family: inherit;
        }
        .form-control:focus { outline: none; border-color: var(--primary, #0284c7); box-shadow: 0 0 0 3px rgba(2,132,199,0.14); }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            padding: 0.68rem 1.25rem;
            border-radius: 10px;
            font-weight: 700;
            font-size: 0.88rem;
            cursor: pointer;
            border: none;
            text-decoration: none;
            font-family: inherit;
            transition: all 0.2s ease;
        }
        .btn-primary { background: var(--primary, #0284c7); color: #ffffff; }
        .btn-primary:hover { background: var(--primary-dark, #0369a1); }
        .btn-outline { background: #f8fafc; color: #334155; border: 1.5px solid #cbd5e1; }
        .btn-outline:hover { background: #f1f5f9; }

        .step-actions {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            margin-top: 0.85rem;
            padding-top: 0.75rem;
            border-top: 1px solid #f1f5f9;
        }

        /* Completion Modal */
        .done-modal-overlay {
            position: fixed;
            inset: 0;
            z-index: 100;
            background: rgba(15, 23, 42, 0.7);
            backdrop-filter: blur(6px);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.25rem;
        }
        .done-modal-card {
            background: #ffffff;
            max-width: 440px;
            width: 100%;
            border-radius: 18px;
            padding: 2.25rem 2rem;
            text-align: center;
            box-shadow: 0 25px 50px rgba(15, 23, 42, 0.45);
            animation: fadeStep 0.3s ease;
        }
        .done-icon {
            width: 72px;
            height: 72px;
            border-radius: 50%;
            background: #dcfce7;
            color: #16a34a;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2rem;
            margin: 0 auto 1.15rem;
            box-shadow: 0 8px 20px rgba(22, 163, 74, 0.22);
        }
        .progress-track {
            height: 6px;
            background: #e2e8f0;
            border-radius: 999px;
            overflow: hidden;
            margin: 1.15rem 0 1.35rem;
        }
        .progress-fill {
            height: 100%;
            width: 0%;
            background: linear-gradient(90deg, #10b981, var(--primary, #0284c7));
            animation: fillRedirect 2.4s linear forwards;
        }
        @keyframes fillRedirect { from { width: 0%; } to { width: 100%; } }
    </style>
</head>
<body>
    <?php if ($isDoneModal): ?>
        <div class="done-modal-overlay" role="dialog" aria-modal="true" aria-labelledby="doneModalTitle">
            <div class="done-modal-card">
                <div class="done-icon"><i class="fa-solid fa-circle-check"></i></div>
                <h2 id="doneModalTitle" style="font-size: 1.45rem; font-weight: 800; color: #0f172a; margin-bottom: 0.45rem;">You're All Set!</h2>
                <p style="font-size: 0.9rem; color: #475569; line-height: 1.6;">
                    Your institution branding and Super Administrator account are configured. Directing you to your dashboard...
                </p>
                <div class="progress-track"><div class="progress-fill"></div></div>
                <a href="admin/index.php" class="btn btn-primary" style="width: 100%;">
                    <i class="fa-solid fa-gauge-high"></i> Go to Dashboard Now
                </a>
            </div>
        </div>
        <script>
            setTimeout(function() { window.location.href = 'admin/index.php'; }, 2400);
        </script>
    <?php endif; ?>

    <div class="setup-shell">
        <div class="abstract-shapes" aria-hidden="true">
            <div class="shape-blob-1"></div>
            <div class="shape-blob-2"></div>
            <div class="shape-ring"></div>
            <div class="shape-dots"></div>
        </div>
        <div class="setup-header">
            <h1><i class="fa-solid fa-wand-magic-sparkles" style="color: var(--primary, #0284c7);"></i> Institution CMS Setup</h1>
            <p>Follow the steps below to customize your school portal and create the Super Administrator account.</p>
        </div>

        <!-- Horizontal Stepper -->
        <div class="h-stepper">
            <div class="h-step <?= $activeStep === 1 ? 'is-active' : 'is-done' ?>" id="hStep1" onclick="goToStep(1)">
                <div class="h-step-circle" id="hStep1Circle"><?= $activeStep === 1 ? '1' : '<i class="fa-solid fa-check"></i>' ?></div>
                <span class="h-step-label">1. Branding &amp; Theme</span>
            </div>
            <div class="h-step-line <?= $activeStep === 2 ? 'is-done' : '' ?>" id="hStepLine"></div>
            <div class="h-step <?= $activeStep === 2 ? 'is-active' : '' ?>" id="hStep2" onclick="nextToStep2()">
                <div class="h-step-circle" id="hStep2Circle">2</div>
                <span class="h-step-label">2. Super Admin Account</span>
            </div>
        </div>

        <div class="setup-body">
            <?php if (!empty($error)): ?>
                <div style="background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; padding: 0.85rem 1rem; border-radius: 10px; margin-bottom: 1.25rem; font-size: 0.86rem;">
                    <i class="fa-solid fa-circle-exclamation"></i> <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="setup.php" enctype="multipart/form-data" id="setupWizardForm">
                <!-- STEP 1 PAGE: INSTITUTION BRANDING -->
                <div class="step-pane <?= $activeStep === 1 ? 'is-active' : '' ?>" id="step1Pane">
                    <div>
                    <h2 style="font-size: 1.02rem; font-weight: 800; color: #0f172a; margin-bottom: 0.65rem;">
                        Customize Portal, Logo, Background &amp; Theme
                    </h2>

                    <div class="form-group">
                        <label class="form-label">Institution / University Name *</label>
                        <input type="text" name="portal_name" id="setupPortalName" class="form-control" value="<?= htmlspecialchars($_POST['portal_name'] ?? $branding['portal_name']) ?>" required>
                    </div>

                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 0.85rem; margin-bottom: 0.8rem;">
                        <div style="display: flex; align-items: center; gap: 0.75rem; padding: 0.65rem 0.85rem; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px;">
                            <img id="setupLogoPreview" src="<?= htmlspecialchars($branding['logo_path']) ?>" alt="Logo" style="width: 46px; height: 46px; object-fit: contain; border-radius: 10px; background: #fff; border: 1px solid #cbd5e1; padding: 3px; flex-shrink: 0;">
                            <div style="flex: 1; min-width: 0;">
                                <label class="form-label">Official School Logo</label>
                                <input type="file" name="brand_logo" id="setupLogoInput" class="form-control" accept="image/png,image/jpeg,image/webp,image/svg+xml" style="padding: 0.4rem; font-size: 0.78rem;">
                            </div>
                        </div>
                        <div style="display: flex; align-items: center; gap: 0.75rem; padding: 0.65rem 0.85rem; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px;">
                            <img id="setupBgPreview" src="<?= htmlspecialchars($branding['bg_path']) ?>" alt="Background" style="width: 64px; height: 46px; object-fit: cover; border-radius: 10px; border: 1px solid #cbd5e1; flex-shrink: 0;">
                            <div style="flex: 1; min-width: 0;">
                                <label class="form-label">Portal Background Image</label>
                                <input type="file" name="brand_bg" id="setupBgInput" class="form-control" accept="image/png,image/jpeg,image/webp" style="padding: 0.4rem; font-size: 0.78rem;">
                            </div>
                        </div>
                    </div>

                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 1.15rem; align-items: start;">
                        <div style="display: flex; align-items: center; gap: 0.9rem;">
                            <canvas id="setupColorWheel" width="128" height="128" style="border-radius: 50%; cursor: crosshair; box-shadow: 0 4px 12px rgba(0,0,0,0.12);"></canvas>
                            <div style="flex: 1; display: flex; flex-direction: column; gap: 0.3rem;">
                                <div>
                                    <label style="font-size: 0.7rem; font-weight: 700;">Primary</label>
                                    <input type="color" name="brand_primary_color" id="setupPrimary" value="<?= htmlspecialchars($branding['primary_color']) ?>" style="width:100%;height:26px;border:1px solid #cbd5e1;border-radius:6px;">
                                </div>
                                <div>
                                    <label style="font-size: 0.7rem; font-weight: 700;">Secondary</label>
                                    <input type="color" name="brand_secondary_color" id="setupSecondary" value="<?= htmlspecialchars($branding['primary_dark']) ?>" style="width:100%;height:26px;border:1px solid #cbd5e1;border-radius:6px;">
                                </div>
                                <div>
                                    <label style="font-size: 0.7rem; font-weight: 700;">Accent</label>
                                    <input type="color" name="brand_accent_color" id="setupAccent" value="<?= htmlspecialchars($branding['accent_color']) ?>" style="width:100%;height:26px;border:1px solid #cbd5e1;border-radius:6px;">
                                </div>
                                <div>
                                    <label style="font-size: 0.7rem; font-weight: 700;">Sidebar</label>
                                    <input type="color" name="brand_sidebar_color" id="setupSidebar" value="<?= htmlspecialchars($branding['sidebar_bg']) ?>" style="width:100%;height:26px;border:1px solid #cbd5e1;border-radius:6px;">
                                </div>
                            </div>
                        </div>
                        <div style="border: 1px solid #cbd5e1; border-radius: 12px; overflow: hidden; background: #fff; box-shadow: 0 6px 20px rgba(15,23,42,0.06);">
                            <div id="setupPrevNav" style="background: <?= htmlspecialchars($branding['primary_color']) ?>; color: #fff; padding: 0.75rem 1rem; font-weight: 700; font-size: 0.85rem; display: flex; align-items: center; gap: 0.55rem;">
                                <img id="setupPrevLogo" src="<?= htmlspecialchars($branding['logo_path']) ?>" style="width: 26px; height: 26px; object-fit: contain; background: #fff; border-radius: 50%; padding: 2px;">
                                <span id="setupPrevName" style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= htmlspecialchars($branding['portal_name']) ?></span>
                            </div>
                            <div style="display: flex; min-height: 155px;">
                                <div id="setupPrevSide" style="width: 96px; background: <?= htmlspecialchars($branding['sidebar_bg']) ?>; color: #fff; padding: 0.75rem; font-size: 0.72rem; display: flex; flex-direction: column; gap: 0.4rem;">
                                    <div style="background: rgba(255,255,255,0.22); padding: 0.35rem 0.5rem; border-radius: 6px; font-weight: 700;">Dashboard</div>
                                    <div style="opacity: 0.8; padding: 0.25rem 0.5rem;">Bulletins</div>
                                    <div style="opacity: 0.8; padding: 0.25rem 0.5rem;">Users</div>
                                </div>
                                <div style="flex: 1; padding: 1rem; background: #f8fafc; display: flex; flex-direction: column; justify-content: space-between;">
                                    <div>
                                        <span id="setupPrevBadge" style="display: inline-block; background: <?= htmlspecialchars($branding['accent_color']) ?>; color: #0f172a; font-size: 0.7rem; font-weight: 800; padding: 0.2rem 0.6rem; border-radius: 999px; margin-bottom: 0.5rem;">Official Notice</span>
                                        <div style="font-size: 0.86rem; font-weight: 800; color: #0f172a; margin-bottom: 0.25rem;">Portal Live Theme Preview</div>
                                        <div style="font-size: 0.75rem; color: #64748b;">Your logo and selected palette apply across all pages.</div>
                                    </div>
                                    <div>
                                        <button type="button" id="setupPrevBtn" style="background: <?= htmlspecialchars($branding['primary_color']) ?>; color: #fff; border: none; border-radius: 8px; padding: 0.42rem 0.9rem; font-size: 0.76rem; font-weight: 700;">Sample Action</button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    </div>

                    <div class="step-actions" style="justify-content: flex-end;">
                        <button type="button" class="btn btn-primary" onclick="nextToStep2()">
                            <span>Continue to Step 2</span> <i class="fa-solid fa-arrow-right"></i>
                        </button>
                    </div>
                </div>

                <!-- STEP 2 PAGE: SUPER ADMIN ACCOUNT -->
                <div class="step-pane <?= $activeStep === 2 ? 'is-active' : '' ?>" id="step2Pane">
                    <div>
                    <h2 style="font-size: 1.1rem; font-weight: 800; color: #0f172a; margin-bottom: 0.35rem;">
                        Create Super Administrator Account
                    </h2>
                    <p style="font-size: 0.84rem; color: #64748b; margin-bottom: 1.15rem;">
                        Create the primary Super Administrator account that will manage this portal.
                    </p>

                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem;">
                        <div class="form-group">
                            <label class="form-label">Super Admin Full Name *</label>
                            <input type="text" name="admin_name" class="form-control" value="<?= htmlspecialchars($_POST['admin_name'] ?? '') ?>" placeholder="e.g. System Administrator" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Registered Email Address *</label>
                            <input type="email" name="admin_email" class="form-control" value="<?= htmlspecialchars($_POST['admin_email'] ?? '') ?>" placeholder="admin@school.edu.ph" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Password (min. 8 characters) *</label>
                            <input type="password" name="admin_password" class="form-control" minlength="8" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Confirm Password *</label>
                            <input type="password" name="admin_confirm_password" class="form-control" minlength="8" required>
                        </div>
                    </div>
                    </div>

                    <div class="step-actions">
                        <button type="button" class="btn btn-outline" onclick="goToStep(1)">
                            <i class="fa-solid fa-arrow-left"></i> <span>Back to Step 1</span>
                        </button>
                        <button type="submit" class="btn btn-primary">
                            <i class="fa-solid fa-check-double"></i> <span>Complete Setup &amp; Launch</span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

<script>
function goToStep(step) {
    const p1 = document.getElementById('step1Pane');
    const p2 = document.getElementById('step2Pane');
    const h1 = document.getElementById('hStep1');
    const h2 = document.getElementById('hStep2');
    const c1 = document.getElementById('hStep1Circle');
    const line = document.getElementById('hStepLine');

    if (step === 1) {
        p1.className = 'step-pane is-active';
        p2.className = 'step-pane';
        h1.className = 'h-step is-active';
        h2.className = 'h-step';
        c1.innerHTML = '1';
        line.className = 'h-step-line';
    } else {
        p1.className = 'step-pane';
        p2.className = 'step-pane is-active';
        h1.className = 'h-step is-done';
        h2.className = 'h-step is-active';
        c1.innerHTML = '<i class="fa-solid fa-check"></i>';
        line.className = 'h-step-line is-done';
    }
}

function nextToStep2() {
    const nameInput = document.getElementById('setupPortalName');
    if (!nameInput.value.trim()) {
        nameInput.focus();
        nameInput.reportValidity();
        return;
    }
    goToStep(2);
}

(function() {
    const p = document.getElementById('setupPrimary');
    const s = document.getElementById('setupSecondary');
    const a = document.getElementById('setupAccent');
    const sb = document.getElementById('setupSidebar');
    const pn = document.getElementById('setupPortalName');
    const c = document.getElementById('setupColorWheel');
    const li = document.getElementById('setupLogoInput');
    const bi = document.getElementById('setupBgInput');

    function sync() {
        document.getElementById('setupPrevNav').style.background = p.value;
        document.getElementById('setupPrevSide').style.background = sb.value;
        document.getElementById('setupPrevBadge').style.background = a.value;
        document.getElementById('setupPrevBtn').style.background = p.value;
        if (pn) document.getElementById('setupPrevName').textContent = pn.value || 'School Announcement Portal';
    }
    [p, s, a, sb, pn].forEach(el => { if (el) el.addEventListener('input', sync); });

    if (li) li.addEventListener('change', function() {
        if (this.files && this.files[0]) {
            const r = new FileReader();
            r.onload = e => {
                document.getElementById('setupLogoPreview').src = e.target.result;
                document.getElementById('setupPrevLogo').src = e.target.result;
            };
            r.readAsDataURL(this.files[0]);
        }
    });
    if (bi) bi.addEventListener('change', function() {
        if (this.files && this.files[0]) {
            const r = new FileReader();
            r.onload = e => {
                document.getElementById('setupBgPreview').src = e.target.result;
            };
            r.readAsDataURL(this.files[0]);
        }
    });

    if (c) {
        const ctx = c.getContext('2d'), cx = c.width / 2, cy = c.height / 2, rad = cx - 2;
        for (let ang = 0; ang < 360; ang++) {
            ctx.beginPath();
            ctx.moveTo(cx, cy);
            ctx.arc(cx, cy, rad, (ang - 1) * Math.PI / 180, (ang + 1) * Math.PI / 180);
            ctx.closePath();
            const g = ctx.createRadialGradient(cx, cy, 0, cx, cy, rad);
            g.addColorStop(0, '#fff');
            g.addColorStop(1, 'hsl(' + ang + ', 85%, 50%)');
            ctx.fillStyle = g;
            ctx.fill();
        }
        const hex = (r, g, b) => '#' + [r, g, b].map(x => x.toString(16).padStart(2, '0')).join('');
        function pick(e) {
            const rect = c.getBoundingClientRect();
            const x = Math.round((e.clientX - rect.left) * (c.width / rect.width));
            const y = Math.round((e.clientY - rect.top) * (c.height / rect.height));
            if ((x - cx) ** 2 + (y - cy) ** 2 > rad * rad) return;
            const d = ctx.getImageData(x, y, 1, 1).data;
            p.value = hex(d[0], d[1], d[2]);
            s.value = hex(Math.round(d[0] * 0.78), Math.round(d[1] * 0.78), Math.round(d[2] * 0.78));
            sb.value = hex(Math.round(d[0] * 0.65), Math.round(d[1] * 0.65), Math.round(d[2] * 0.65));
            sync();
        }
        let down = false;
        c.addEventListener('mousedown', e => { down = true; pick(e); });
        window.addEventListener('mouseup', () => { down = false; });
        c.addEventListener('mousemove', e => { if (down) pick(e); });
    }
})();
</script>
</body>
</html>
