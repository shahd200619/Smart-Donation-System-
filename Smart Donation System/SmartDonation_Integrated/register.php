<?php
/**
 * Smart Donation - Registration Page
 * Organization & Donor Registration
 */

require_once __DIR__ . '/config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

if (isLoggedIn()) {
    header("Location: " . getBaseUrl() . "index.php");
    exit;
}

$baseUrl = getBaseUrl();
$defaultRole = sanitize($_POST['role'] ?? $_GET['role'] ?? 'donor');
if (!in_array($defaultRole, ['donor', 'organization'])) {
    $defaultRole = 'donor';
}

$name = '';
$email = '';
$phone = '';
$city = 'Cairo';
$address = '';

// Organization specific fields
$orgName = '';
$regNumber = '';
$causes = '';
$sinceYear = (int)date('Y');
$website = '';
$description = '';
$contactTitle = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security token expired. Please try again.');
    } else {
        $selectedRole = sanitize($_POST['role'] ?? 'donor');
        if (!in_array($selectedRole, ['donor', 'organization'])) {
            $selectedRole = 'donor';
        }

        $email = trim(sanitize($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';
        $city = trim(sanitize($_POST['city'] ?? 'Cairo'));
        $phone = trim(sanitize($_POST['phone'] ?? ''));
        $address = trim(sanitize($_POST['address'] ?? ''));

        if ($selectedRole === 'organization') {
            $name = trim(sanitize($_POST['name'] ?? ''));
            $contactTitle = trim(sanitize($_POST['contact_title'] ?? ''));
            $orgName = trim(sanitize($_POST['org_name'] ?? ''));
            $regNumber = trim(sanitize($_POST['registration_number'] ?? ''));
            $causes = trim(sanitize($_POST['causes'] ?? ''));
            $sinceYearRaw = trim($_POST['since_year'] ?? '');
            $sinceYear = !empty($sinceYearRaw) ? (int)$sinceYearRaw : (int)date('Y');
            if ($sinceYear < 1900 || $sinceYear > (int)date('Y')) {
                $sinceYear = (int)date('Y');
            }
            $website = trim(sanitize($_POST['website'] ?? ''));
            $description = trim(sanitize($_POST['description'] ?? ''));

            $validationErrors = [];
            if (empty($name)) {
                $validationErrors[] = 'Please enter the contact person\'s full name.';
            }
            if (empty($phone)) {
                $validationErrors[] = 'Please enter the contact person\'s phone number.';
            }
            if (empty($orgName)) {
                $validationErrors[] = 'Please enter the official organization name.';
            }
            if (empty($regNumber)) {
                $validationErrors[] = 'Please enter the NGO registration / ministry license number.';
            }
            if (empty($causes)) {
                $validationErrors[] = 'Please enter the primary causes or focus areas.';
            }
            if (empty($city)) {
                $validationErrors[] = 'Please enter the city or governorate.';
            }
            if (empty($email)) {
                $validationErrors[] = 'Please enter an account email address.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $validationErrors[] = 'Please enter a valid email address.';
            }
            if (empty($password)) {
                $validationErrors[] = 'Please enter a password.';
            } elseif (strlen($password) < 6) {
                $validationErrors[] = 'Password must be at least 6 characters long.';
            }
            if (empty($confirmPassword)) {
                $validationErrors[] = 'Please confirm your password.';
            } elseif ($password !== $confirmPassword) {
                $validationErrors[] = 'Passwords do not match. Please verify your password.';
            }

            // Optional website validation (only if non-empty)
            if (!empty($website)) {
                $checkUrl = preg_match('#^https?://#i', $website) ? $website : 'https://' . $website;
                if (!filter_var($checkUrl, FILTER_VALIDATE_URL)) {
                    $validationErrors[] = 'Please enter a valid website URL.';
                }
            }

            // Optional document validation (only if provided)
            if (!empty($_FILES['verification_document']['name'])) {
                $allowedExtensions = ['pdf', 'png', 'jpg', 'jpeg'];
                $fileExt = strtolower(pathinfo($_FILES['verification_document']['name'], PATHINFO_EXTENSION));
                if (!in_array($fileExt, $allowedExtensions)) {
                    $validationErrors[] = 'Verification document must be a PDF, PNG, or JPG file.';
                } elseif ($_FILES['verification_document']['size'] > 5 * 1024 * 1024) {
                    $validationErrors[] = 'Verification document must not exceed 5 MB.';
                }
            }

            if (!empty($validationErrors)) {
                foreach ($validationErrors as $err) {
                    setFlashMessage('danger', $err);
                }
            } else {
                // Check if email already exists
                $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
                $stmt->execute([$email]);
                if ($stmt->fetch()) {
                    setFlashMessage('danger', 'This email address is already registered. Please sign in instead.');
                } else {
                    try {
                        $pdo->beginTransaction();

                        $hashedPassword = password_hash($password, PASSWORD_BCRYPT);
                        $stmtUser = $pdo->prepare("
                            INSERT INTO users (name, email, password, role, phone, address, city, status, created_at)
                            VALUES (?, ?, ?, 'organization', ?, ?, ?, 'active', NOW())
                        ");
                        $stmtUser->execute([$name, $email, $hashedPassword, $phone, $address ?: null, $city]);
                        $newUserId = (int)$pdo->lastInsertId();

                        $stmtOrg = $pdo->prepare("
                            INSERT INTO organizations (user_id, org_name, registration_number, causes, description, city, address, contact_person, phone, website, since_year, verification_status, created_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', NOW())
                        ");
                        $stmtOrg->execute([$newUserId, $orgName, $regNumber, $causes, $description ?: null, $city, $address ?: null, $name, $phone, $website ?: null, $sinceYear ?: null]);
                        $newOrgId = (int)$pdo->lastInsertId();

                        // Handle document upload if provided
                        if (!empty($_FILES['verification_document']['name'])) {
                            $docUpload = uploadFile($_FILES['verification_document'], 'documents', ['pdf', 'png', 'jpg', 'jpeg']);
                            if ($docUpload['success']) {
                                $stmtDoc = $pdo->prepare("
                                    INSERT INTO organization_documents (org_id, document_name, file_path, file_type, file_size, uploaded_at)
                                    VALUES (?, ?, ?, ?, ?, NOW())
                                ");
                                $stmtDoc->execute([$newOrgId, $docUpload['filename'], $docUpload['path'], $docUpload['type'], $docUpload['size']]);
                            }
                        }

                        // Create notification for admin
                        $stmtAdmin = $pdo->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1");
                        $adminId = $stmtAdmin->fetchColumn();
                        if ($adminId) {
                            createNotification($pdo, (int)$adminId, 'New Organization Registration', "{$orgName} has registered and is awaiting identity verification.", 'admin/verification.php', 'verification');
                        }

                        // Welcome notification for organization
                        createNotification($pdo, $newUserId, 'Welcome to SmartDonation', 'Your organization account is created. Our administrative team will review your verification documents.', 'organization/verification-status.php', 'system');

                        logActivity($pdo, $newUserId, 'Organization Registration', "Created new organization account: {$orgName} (pending verification)");

                        $pdo->commit();

                        // Automatically sign in the user
                        $stmtNew = $pdo->prepare("SELECT * FROM users WHERE id = ?");
                        $stmtNew->execute([$newUserId]);
                        $newUser = $stmtNew->fetch();
                        loginUser($newUser);

                        setFlashMessage('success', 'Organization account created! Your profile is pending verification by our administrative team.');
                        header("Location: " . $baseUrl . "organization/verification-status.php");
                        exit;
                    } catch (Exception $e) {
                        $pdo->rollBack();
                        setFlashMessage('danger', 'Registration failed: ' . $e->getMessage());
                    }
                }
            }
        } else {
            // Donor Registration
            $name = trim(sanitize($_POST['name'] ?? ''));
            $validationErrors = [];
            if (empty($name)) {
                $validationErrors[] = 'Please enter your full name.';
            }
            if (empty($city)) {
                $validationErrors[] = 'Please enter your city / governorate.';
            }
            if (empty($email)) {
                $validationErrors[] = 'Please enter an account email address.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $validationErrors[] = 'Please enter a valid email address.';
            }
            if (empty($password)) {
                $validationErrors[] = 'Please enter a password.';
            } elseif (strlen($password) < 6) {
                $validationErrors[] = 'Password must be at least 6 characters long.';
            }
            if (empty($confirmPassword)) {
                $validationErrors[] = 'Please confirm your password.';
            } elseif ($password !== $confirmPassword) {
                $validationErrors[] = 'Passwords do not match. Please verify your password.';
            }

            if (!empty($validationErrors)) {
                foreach ($validationErrors as $err) {
                    setFlashMessage('danger', $err);
                }
            } else {
                // Check if email already exists
                $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
                $stmt->execute([$email]);
                if ($stmt->fetch()) {
                    setFlashMessage('danger', 'This email address is already registered. Please sign in instead.');
                } else {
                    try {
                        $pdo->beginTransaction();

                        $hashedPassword = password_hash($password, PASSWORD_BCRYPT);
                        $stmtUser = $pdo->prepare("
                            INSERT INTO users (name, email, password, role, phone, address, city, status, created_at)
                            VALUES (?, ?, ?, 'donor', ?, ?, ?, 'active', NOW())
                        ");
                        $stmtUser->execute([$name, $email, $hashedPassword, $phone, $address, $city]);
                        $newUserId = (int)$pdo->lastInsertId();

                        // Welcome notification for donor
                        createNotification($pdo, $newUserId, 'Welcome to SmartDonation', 'Thank you for joining our community! You can now publish your first donation item.', 'donor/add-donation.php', 'system');

                        logActivity($pdo, $newUserId, 'User Registration', "Created new donor account");

                        $pdo->commit();

                        // Automatically sign in the user
                        $stmtNew = $pdo->prepare("SELECT * FROM users WHERE id = ?");
                        $stmtNew->execute([$newUserId]);
                        $newUser = $stmtNew->fetch();
                        loginUser($newUser);

                        setFlashMessage('success', 'Account created successfully! Welcome to SmartDonation.');
                        header("Location: " . $baseUrl . "donor/dashboard.php");
                        exit;
                    } catch (Exception $e) {
                        $pdo->rollBack();
                        setFlashMessage('danger', 'Registration failed: ' . $e->getMessage());
                    }
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Your Account — SmartDonation</title>
    
    <!-- Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Fira+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    
    <!-- Bootstrap 5.3 & Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    
    <!-- Custom Style -->
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/style.css">
    <style>
        .org-section-card {
            background: #ffffff;
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            padding: 1.25rem 1.5rem;
            margin-bottom: 1.25rem;
            box-shadow: 0 1px 3px rgba(15, 26, 46, 0.04);
            transition: border-color 0.2s ease;
        }
        .org-section-card:hover {
            border-color: #cbd5e1;
        }
        .org-section-header {
            display: flex;
            align-items: center;
            gap: 0.65rem;
            margin-bottom: 1rem;
            padding-bottom: 0.65rem;
            border-bottom: 1px solid var(--border-light);
        }
        .org-section-badge {
            width: 28px;
            height: 28px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: var(--navy);
            color: var(--gold);
            font-size: 0.85rem;
            font-weight: 600;
        }
        .file-upload-box {
            border: 2px dashed #cbd5e1;
            border-radius: var(--radius-lg);
            background: #fbfbfd;
            padding: 1.75rem 1.25rem;
            text-align: center;
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .file-upload-box:hover, .file-upload-box.dragover {
            border-color: var(--gold);
            background: var(--gold-light);
        }
        .req-star {
            color: #dc3545;
            font-weight: 700;
        }

        /* Sticky Introductory Text Requirements (Desktop & Mobile) */
        @media (min-width: 992px) {
            .auth-wrapper {
                display: flex;
                align-items: stretch;
            }
            .auth-aside {
                position: sticky !important;
                top: 0;
                height: 100vh;
                max-height: 100vh;
                overflow-y: auto;
                align-self: flex-start;
                z-index: 10;
            }
        }

        .auth-intro-mobile {
            background-color: var(--navy-deep, #0F1A2E);
            color: var(--cream, #FDFBF7);
            border-bottom: 2px solid var(--gold, #D99A20);
            z-index: 1030;
            box-shadow: 0 2px 10px rgba(15, 26, 46, 0.2);
        }
        .mobile-intro-quote {
            font-family: 'Cormorant Garamond', Georgia, serif;
            font-size: 1.1rem;
            font-weight: 600;
            line-height: 1.25;
            color: var(--cream, #FDFBF7);
            margin: 0;
        }
        .mobile-intro-list {
            list-style: none;
            padding: 0;
            margin: 0;
            display: flex;
            flex-direction: column;
            gap: 0.35rem;
            font-size: 0.78rem;
            color: var(--cream, #FDFBF7);
            opacity: 0.92;
        }
        .mobile-intro-list li {
            display: flex;
            align-items: flex-start;
            gap: 0.45rem;
            line-height: 1.35;
        }
        .mobile-intro-badge {
            width: 16px;
            height: 16px;
            min-width: 16px;
            border-radius: 50%;
            background-color: var(--gold, #D99A20);
            color: var(--navy-deep, #0F1A2E);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 0.65rem;
            margin-top: 1px;
        }
    </style>
</head>
<body class="bg-background">

<div class="auth-wrapper">
    <!-- Mobile / Tablet Sticky Introductory Header (< 992px) -->
    <div class="auth-intro-mobile d-lg-none sticky-top w-100">
        <div class="px-3 py-2">
            <div class="d-flex align-items-center justify-content-between">
                <div class="min-w-0">
                    <h2 class="mobile-intro-quote">
                        One account. <span class="d-inline text-gold">A thousand second homes.</span>
                    </h2>
                </div>
                <button class="btn btn-sm btn-link text-gold p-0 text-decoration-none ms-2 flex-shrink-0"
                        type="button"
                        data-bs-toggle="collapse"
                        data-bs-target="#mobileIntroCollapse"
                        aria-expanded="true"
                        aria-controls="mobileIntroCollapse"
                        style="font-size: 0.75rem;">
                    <span>Key Points</span> <i class="bi bi-chevron-down"></i>
                </button>
            </div>
            <div class="collapse show mt-2" id="mobileIntroCollapse">
                <ul class="mobile-intro-list">
                    <li>
                        <span class="mobile-intro-badge"><i class="bi bi-check2"></i></span>
                        <span>Donors: list items in under two minutes</span>
                    </li>
                    <li>
                        <span class="mobile-intro-badge"><i class="bi bi-check2"></i></span>
                        <span>Organizations: publish verified community needs</span>
                    </li>
                    <li>
                        <span class="mobile-intro-badge"><i class="bi bi-check2"></i></span>
                        <span>Browse needs and respond directly to verified charities</span>
                    </li>
                    <li>
                        <span class="mobile-intro-badge"><i class="bi bi-check2"></i></span>
                        <span>Track every request from offer to delivery</span>
                    </li>
                </ul>
            </div>
        </div>
    </div>

    <!-- Left Navy Hero Aside -->
    <div class="col-lg-5 col-xl-5 auth-aside d-none d-lg-flex">
        <!-- Brand Logo Top Left -->
        <div>
            <a class="site-logo" href="<?= $baseUrl ?>index.php">
                <span class="logo-icon-box">
                    <i class="bi bi-gift-fill"></i>
                </span>
                <span>Smart<span class="text-gold">Donation</span></span>
            </a>
        </div>

        <!-- Center Key Points -->
        <div class="my-auto py-5 pe-lg-4">
            <h2 class="auth-quote">
                One account.<br>
                A thousand second homes.
            </h2>
            <ul class="list-unstyled d-flex flex-column gap-3 text-cream opacity-85 fs-6 mt-4">
                <li class="d-flex align-items-center gap-2.5">
                    <span class="badge rounded-circle bg-gold text-navy-deep p-1"><i class="bi bi-check2"></i></span>
                    <span>Donors: list items in under two minutes</span>
                </li>
                <li class="d-flex align-items-center gap-2.5">
                    <span class="badge rounded-circle bg-gold text-navy-deep p-1"><i class="bi bi-check2"></i></span>
                    <span>Organizations: publish verified community needs</span>
                </li>
                <li class="d-flex align-items-center gap-2.5">
                    <span class="badge rounded-circle bg-gold text-navy-deep p-1"><i class="bi bi-check2"></i></span>
                    <span>Browse needs and respond directly to verified charities</span>
                </li>
                <li class="d-flex align-items-center gap-2.5">
                    <span class="badge rounded-circle bg-gold text-navy-deep p-1"><i class="bi bi-check2"></i></span>
                    <span>Track every request from offer to delivery</span>
                </li>
            </ul>
        </div>

        <!-- Bottom Copyright -->
        <div class="small text-cream opacity-50">
            &copy; <?= date('Y') ?> SmartDonation &middot; Transparent Giving Platform
        </div>
    </div>

    <!-- Right Content Form Column -->
    <div class="col-12 col-lg-7 col-xl-7 auth-main py-4 py-lg-5">
        <div class="auth-form-card" id="auth-form-box" style="max-width: <?= $defaultRole === 'organization' ? '680px' : '520px' ?>;">
            <!-- Mobile Brand Logo -->
            <div class="d-lg-none mb-4 text-center">
                <a class="site-logo justify-content-center" href="<?= $baseUrl ?>index.php">
                    <span class="logo-icon-box">
                        <i class="bi bi-gift-fill"></i>
                    </span>
                    <span class="text-dark">Smart<span class="text-gold">Donation</span></span>
                </a>
            </div>

            <!-- Form Header -->
            <div class="mb-4">
                <div class="eyebrow mb-2">
                    <span class="gold-rule"></span> GET STARTED
                </div>
                <h1 class="display-6 fw-semibold mb-1" id="page-heading">
                    <?= $defaultRole === 'organization' ? 'Organization Registration' : 'Create your account' ?>
                </h1>
                <p class="text-muted small" id="page-subheading">
                    <?= $defaultRole === 'organization' ? 'Register your charitable organization to receive donations and publish needs.' : 'Choose how you want to give.' ?>
                </p>
            </div>

            <?php displayAlerts(); ?>

            <!-- Role Selector Boxes -->
            <div class="row g-3 mb-4">
                <div class="col-6">
                    <div id="role-donor-card" class="role-select-box <?= $defaultRole === 'donor' ? 'active' : '' ?>">
                        <div class="mb-2 text-gold fs-4"><i class="bi bi-person"></i></div>
                        <div class="fw-semibold text-dark small">Individual Donor</div>
                        <div class="text-muted small" style="font-size:0.72rem;">List items to give away</div>
                    </div>
                </div>
                <div class="col-6">
                    <div id="role-org-card" class="role-select-box <?= $defaultRole === 'organization' ? 'active' : '' ?>">
                        <div class="mb-2 text-gold fs-4"><i class="bi bi-building"></i></div>
                        <div class="fw-semibold text-dark small">Organization</div>
                        <div class="text-muted small" style="font-size:0.72rem;">Publish needs, get verified</div>
                    </div>
                </div>
            </div>

            <!-- Registration Form -->
            <form method="POST" action="<?= $baseUrl ?>register.php" enctype="multipart/form-data" id="registration-form">
                <?= csrfField() ?>
                <input type="hidden" name="role" id="role-input" value="<?= e($defaultRole) ?>">

                <!-- ========================================================================= -->
                <!-- A. ORGANIZATION REGISTRATION FIELDS (5 Clearly Separated Sections)        -->
                <!-- ========================================================================= -->
                <div id="org-fields-container" class="<?= $defaultRole === 'organization' ? '' : 'd-none' ?>">
                    
                    <!-- Section 1: Contact Person Information -->
                    <div class="org-section-card">
                        <div class="org-section-header">
                            <span class="org-section-badge"><i class="bi bi-person"></i></span>
                            <div>
                                <h6 class="mb-0 fw-semibold text-navy">1. Contact Person Information</h6>
                                <span class="text-muted small" style="font-size:0.72rem;">Authorized representative managing this charity profile</span>
                            </div>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-7">
                                <label class="form-label small fw-semibold text-muted">Contact Person Full Name <span class="req-star">*</span></label>
                                <div class="input-icon-group">
                                    <i class="bi bi-person input-icon"></i>
                                    <input type="text" name="name" id="org-name-input" class="form-control form-control-custom w-100" placeholder="e.g. Dr. Ahmed Mansoor" value="<?= e($name) ?>" <?= $defaultRole === 'organization' ? 'required' : 'disabled' ?>>
                                </div>
                            </div>
                            <div class="col-md-5">
                                <label class="form-label small fw-semibold text-muted">Role / Title</label>
                                <input type="text" name="contact_title" id="org-contact-title-input" class="form-control form-control-custom" placeholder="e.g. Director of Relief" value="<?= e($contactTitle) ?>" <?= $defaultRole === 'organization' ? '' : 'disabled' ?>>
                            </div>
                            <div class="col-md-12">
                                <label class="form-label small fw-semibold text-muted">Direct Phone / Mobile <span class="req-star">*</span></label>
                                <div class="input-icon-group">
                                    <i class="bi bi-telephone input-icon"></i>
                                    <input type="tel" name="phone" id="org-phone-input" class="form-control form-control-custom w-100" placeholder="+20 100 123 4567" value="<?= e($phone) ?>" <?= $defaultRole === 'organization' ? 'required' : 'disabled' ?>>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Section 2: Organization Information -->
                    <div class="org-section-card">
                        <div class="org-section-header">
                            <span class="org-section-badge"><i class="bi bi-building"></i></span>
                            <div>
                                <h6 class="mb-0 fw-semibold text-navy">2. Organization Information</h6>
                                <span class="text-muted small" style="font-size:0.72rem;">Official non-profit or charitable identity</span>
                            </div>
                        </div>
                        <div class="row g-3">
                            <div class="col-12">
                                <label class="form-label small fw-semibold text-muted">Official Organization Name <span class="req-star">*</span></label>
                                <div class="input-icon-group">
                                    <i class="bi bi-building input-icon"></i>
                                    <input type="text" name="org_name" id="org-org-name-input" class="form-control form-control-custom w-100" placeholder="e.g. Barakat Welfare Foundation" value="<?= e($orgName) ?>" <?= $defaultRole === 'organization' ? 'required' : 'disabled' ?>>
                                </div>
                            </div>
                            <div class="col-md-7">
                                <label class="form-label small fw-semibold text-muted">NGO Registration / Ministry License No. <span class="req-star">*</span></label>
                                <input type="text" name="registration_number" id="org-reg-number-input" class="form-control form-control-custom font-monospace" placeholder="NGO-2024-XXXX" value="<?= e($regNumber) ?>" <?= $defaultRole === 'organization' ? 'required' : 'disabled' ?>>
                            </div>
                            <div class="col-md-5">
                                <label class="form-label small fw-semibold text-muted">Year Established</label>
                                <input type="number" name="since_year" id="org-since-year-input" class="form-control form-control-custom" min="1900" max="<?= date('Y') ?>" value="<?= e($sinceYear) ?>" <?= $defaultRole === 'organization' ? '' : 'disabled' ?>>
                            </div>
                        </div>
                    </div>

                    <!-- Section 3: Organization Details -->
                    <div class="org-section-card">
                        <div class="org-section-header">
                            <span class="org-section-badge"><i class="bi bi-card-text"></i></span>
                            <div>
                                <h6 class="mb-0 fw-semibold text-navy">3. Organization Details</h6>
                                <span class="text-muted small" style="font-size:0.72rem;">Location, focus areas, and website</span>
                            </div>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Primary Causes / Focus Areas <span class="req-star">*</span></label>
                                <input type="text" name="causes" id="org-causes-input" class="form-control form-control-custom" placeholder="e.g. Family Relief, Healthcare, Education" value="<?= e($causes) ?>" <?= $defaultRole === 'organization' ? 'required' : 'disabled' ?>>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">City / Governorate <span class="req-star">*</span></label>
                                <div class="input-icon-group">
                                    <i class="bi bi-geo-alt input-icon"></i>
                                    <input type="text" name="city" id="org-city-input" class="form-control form-control-custom w-100" placeholder="Cairo, Alexandria, Giza..." value="<?= e($city) ?>" <?= $defaultRole === 'organization' ? 'required' : 'disabled' ?>>
                                </div>
                            </div>
                            <div class="col-md-7">
                                <label class="form-label small fw-semibold text-muted">Office / Headquarters Address</label>
                                <input type="text" name="address" id="org-address-input" class="form-control form-control-custom" placeholder="Street, Building, District" value="<?= e($address) ?>" <?= $defaultRole === 'organization' ? '' : 'disabled' ?>>
                            </div>
                            <div class="col-md-5">
                                <label class="form-label small fw-semibold text-muted">Official Website (Optional)</label>
                                <input type="url" name="website" id="org-website-input" class="form-control form-control-custom" placeholder="https://example.org" value="<?= e($website) ?>" <?= $defaultRole === 'organization' ? '' : 'disabled' ?>>
                            </div>
                            <div class="col-12">
                                <label class="form-label small fw-semibold text-muted">Brief Mission & Description</label>
                                <textarea name="description" id="org-description-input" class="form-control form-control-custom" rows="3" placeholder="Describe the mission, communities served, and ongoing relief projects..." <?= $defaultRole === 'organization' ? '' : 'disabled' ?>><?= e($description) ?></textarea>
                            </div>
                        </div>
                    </div>

                    <!-- Section 4: Verification Documents -->
                    <div class="org-section-card">
                        <div class="org-section-header">
                            <span class="org-section-badge"><i class="bi bi-file-earmark-check"></i></span>
                            <div>
                                <h6 class="mb-0 fw-semibold text-navy">4. Verification Documents</h6>
                                <span class="text-muted small" style="font-size:0.72rem;">Official documentation to verify charitable status</span>
                            </div>
                        </div>
                        <div class="file-upload-box" id="file-drop-zone">
                            <i class="bi bi-cloud-arrow-up text-gold fs-1 d-block mb-2"></i>
                            <div class="fw-semibold text-dark small mb-1">Upload Registration Document</div>
                            <div class="text-muted small mb-3" style="font-size:0.75rem;">
                                Supported formats: <span class="badge bg-light text-dark border">PDF</span> <span class="badge bg-light text-dark border">PNG</span> <span class="badge bg-light text-dark border">JPG</span> &middot; Maximum size: 5 MB
                            </div>
                            <input type="file" name="verification_document" id="org-verification-file" class="form-control form-control-custom mx-auto" style="max-width:380px;" accept=".pdf,.png,.jpg,.jpeg" <?= $defaultRole === 'organization' ? '' : 'disabled' ?>>
                            <div id="file-selected-status" class="small text-success mt-2 d-none">
                                <i class="bi bi-check2-circle me-1"></i><span id="selected-file-name"></span>
                            </div>
                            <div class="text-muted small mt-2" style="font-size:0.72rem;">
                                Upload government registration certificate, ministry authorization, or official tax-exempt status document.
                            </div>
                        </div>
                    </div>

                </div>

                <!-- ========================================================================= -->
                <!-- B. DONOR-SPECIFIC COMPACT FIELDS                                          -->
                <!-- ========================================================================= -->
                <div id="donor-fields-container" class="<?= $defaultRole === 'donor' ? '' : 'd-none' ?>">
                    <!-- Full Name -->
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted">Full Name <span class="req-star">*</span></label>
                        <div class="input-icon-group">
                            <i class="bi bi-person input-icon"></i>
                            <input type="text" name="name" id="donor-name-input" class="form-control form-control-custom w-100" placeholder="Yasmin Ahmed" value="<?= e($name) ?>" <?= $defaultRole === 'donor' ? 'required' : 'disabled' ?>>
                        </div>
                    </div>

                    <!-- City -->
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted">City / Governorate <span class="req-star">*</span></label>
                        <div class="input-icon-group">
                            <i class="bi bi-geo-alt input-icon"></i>
                            <input type="text" name="city" id="donor-city-input" class="form-control form-control-custom w-100" placeholder="Cairo, Alexandria, Giza..." value="<?= e($city ?: 'Cairo') ?>" <?= $defaultRole === 'donor' ? 'required' : 'disabled' ?>>
                        </div>
                    </div>
                </div>

                <!-- ========================================================================= -->
                <!-- C. ACCOUNT CREDENTIALS (Common to both, styled as Section 5 for Org)       -->
                <!-- ========================================================================= -->
                <div id="credentials-section" class="<?= $defaultRole === 'organization' ? 'org-section-card' : '' ?>">
                    <div class="org-section-header <?= $defaultRole === 'organization' ? '' : 'd-none' ?>" id="credentials-header">
                        <span class="org-section-badge"><i class="bi bi-shield-lock"></i></span>
                        <div>
                            <h6 class="mb-0 fw-semibold text-navy">5. Account Credentials</h6>
                            <span class="text-muted small" style="font-size:0.72rem;">Login credentials to manage your account</span>
                        </div>
                    </div>

                    <!-- Email Address -->
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted">Account Email Address <span class="req-star">*</span></label>
                        <div class="input-icon-group">
                            <i class="bi bi-envelope input-icon"></i>
                            <input type="email" name="email" class="form-control form-control-custom w-100" placeholder="you@organization.org" required value="<?= e($email) ?>">
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <!-- Password -->
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold text-muted">Password (min. 6 chars) <span class="req-star">*</span></label>
                            <div class="input-icon-group">
                                <i class="bi bi-lock input-icon"></i>
                                <input type="password" name="password" id="reg-password" class="form-control form-control-custom w-100" placeholder="••••••••" minlength="6" required>
                            </div>
                        </div>

                        <!-- Confirm Password -->
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold text-muted">Confirm Password <span class="req-star">*</span></label>
                            <div class="input-icon-group">
                                <i class="bi bi-shield-check input-icon"></i>
                                <input type="password" name="confirm_password" id="reg-confirm-password" class="form-control form-control-custom w-100" placeholder="••••••••" minlength="6" required>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Submit Button -->
                <button type="submit" id="submit-role-btn" class="btn btn-gold btn-lg w-100 py-2.5 fs-6 mb-3 mt-3 shadow-sm">
                    <?= $defaultRole === 'organization' ? 'Complete Organization Registration' : 'Create Donor Account' ?>
                </button>

                <div class="text-center small text-muted">
                    Already have an account? <a href="<?= $baseUrl ?>login.php" class="text-dark fw-semibold text-decoration-none hover-gold">Sign in</a>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= $baseUrl ?>assets/js/main.js"></script>
<script>
// File upload name display
document.addEventListener('DOMContentLoaded', function () {
    const fileInput = document.getElementById('org-verification-file');
    const statusBox = document.getElementById('file-selected-status');
    const fileNameSpan = document.getElementById('selected-file-name');

    if (fileInput && statusBox && fileNameSpan) {
        fileInput.addEventListener('change', function () {
            if (this.files && this.files.length > 0) {
                fileNameSpan.textContent = this.files[0].name + ' (' + (this.files[0].size / 1024 / 1024).toFixed(2) + ' MB)';
                statusBox.classList.remove('d-none');
            } else {
                statusBox.classList.add('d-none');
            }
        });
    }

    // Client-side password match validation
    const regForm = document.getElementById('registration-form');
    const pwd = document.getElementById('reg-password');
    const cpwd = document.getElementById('reg-confirm-password');

    if (pwd && cpwd) {
        function checkPasswordMatch() {
            if (cpwd.value && pwd.value !== cpwd.value) {
                cpwd.setCustomValidity('Passwords do not match. Please verify your password.');
            } else {
                cpwd.setCustomValidity('');
            }
        }
        pwd.addEventListener('input', checkPasswordMatch);
        cpwd.addEventListener('input', checkPasswordMatch);
        if (regForm) {
            regForm.addEventListener('submit', function (e) {
                checkPasswordMatch();
                if (!regForm.checkValidity()) {
                    e.preventDefault();
                }
            });
        }
    }
});
</script>
</body>
</html>