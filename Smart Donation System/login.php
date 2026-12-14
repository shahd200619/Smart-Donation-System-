<?php
/**
 * Smart Donation - Login Page
 * Faithfully reproducing screenshot WhatsApp Image 2026-11-15 at 6.59.29 PM (1).jpeg
 */

require_once __DIR__ . '/config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

// Redirect if already logged in
if (isLoggedIn()) {
    $role = userRole();
    if ($role === 'admin') header("Location: " . getBaseUrl() . "admin/dashboard.php");
    elseif ($role === 'organization') header("Location: " . getBaseUrl() . "organization/dashboard.php");
    else header("Location: " . getBaseUrl() . "donor/dashboard.php");
    exit;
}

$baseUrl = getBaseUrl();
$redirectUrl = sanitize($_GET['redirect'] ?? '');

$email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
        || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
        || (isset($_POST['ajax']) && $_POST['ajax'] === '1');

    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $msg = 'Security token expired. Please reload the page and try again.';
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $msg]);
            exit;
        }
        setFlashMessage('danger', $msg);
    } else {
        $email = trim(sanitize($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';

        if (empty($email) || empty($password)) {
            $msg = 'Please enter your email and password.';
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => $msg]);
                exit;
            }
            setFlashMessage('danger', $msg);
        } else {
            $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if ($user && password_verify($password, $user['password'])) {
                if ($user['status'] === 'suspended') {
                    $msg = 'Your account has been suspended by an administrator. Please contact support.';
                    if ($isAjax) {
                        header('Content-Type: application/json');
                        echo json_encode(['success' => false, 'message' => $msg]);
                        exit;
                    }
                    setFlashMessage('danger', $msg);
                } else {
                    loginUser($user);
                    logActivity($pdo, $user['id'], 'User Login', 'Signed in successfully');
                    setFlashMessage('success', 'Welcome back, ' . htmlspecialchars($user['name']) . '!');

                    // Safe redirect validation (internal relative paths only, role-aware)
                    $cleanRedirect = '';
                    if (!empty($redirectUrl) && !preg_match('#^https?://#i', $redirectUrl) && !str_starts_with($redirectUrl, '//')) {
                        $targetCandidate = ltrim($redirectUrl, '/');
                        if ($user['role'] === 'donor' && (strpos($targetCandidate, 'admin') === 0 || strpos($targetCandidate, 'organization') === 0)) {
                            $cleanRedirect = 'donor/dashboard.php';
                        } elseif ($user['role'] === 'organization' && (strpos($targetCandidate, 'admin') === 0 || strpos($targetCandidate, 'donor') === 0)) {
                            $cleanRedirect = 'organization/dashboard.php';
                        } elseif ($user['role'] === 'admin') {
                            $cleanRedirect = $targetCandidate;
                        } else {
                            $cleanRedirect = $targetCandidate;
                        }
                    }

                    if (!empty($cleanRedirect)) {
                        $dest = $baseUrl . $cleanRedirect;
                    } elseif ($user['role'] === 'admin') {
                        $dest = $baseUrl . "admin/dashboard.php";
                    } elseif ($user['role'] === 'organization') {
                        $orgRec = getOrganizationRecord((int)$user['id'], $pdo);
                        if ($orgRec && $orgRec['verification_status'] !== 'approved') {
                            $dest = $baseUrl . "organization/verification-status.php";
                        } else {
                            $dest = $baseUrl . "organization/dashboard.php";
                        }
                    } else {
                        $dest = $baseUrl . "donor/dashboard.php";
                    }

                    if ($isAjax) {
                        header('Content-Type: application/json');
                        echo json_encode(['success' => true, 'redirect' => $dest]);
                        exit;
                    }

                    header("Location: " . $dest);
                    exit;
                }
            } else {
                $msg = 'Invalid email or password. Please try again.';
                if ($isAjax) {
                    header('Content-Type: application/json');
                    echo json_encode(['success' => false, 'message' => $msg]);
                    exit;
                }
                setFlashMessage('danger', $msg);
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
    <title>Sign In — SmartDonation</title>
    
    <!-- Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Fira+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    
    <!-- Bootstrap 5.3 & Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    
    <!-- Custom Style -->
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/style.css">
</head>
<body class="bg-background">

<div class="auth-wrapper">
    <!-- Left Navy Hero Aside (Exact screenshot) -->
    <div class="col-lg-5 col-xl-6 auth-aside d-none d-lg-flex">
        <!-- Brand Logo Top Left -->
        <div>
            <a class="site-logo" href="<?= $baseUrl ?>index.php">
                <span class="logo-icon-box">
                    <i class="bi bi-gift-fill"></i>
                </span>
                <span>Smart<span class="text-gold">Donation</span></span>
            </a>
        </div>

        <!-- Center Quote -->
        <div class="my-auto py-5 pe-lg-4">
            <h2 class="auth-quote">
                "Charity does not decrease wealth — it multiplies it in ways we cannot count."
            </h2>
            <p class="text-cream opacity-70 fs-6">
                Join thousands of donors and 38 verified organizations working through SmartDonation.
            </p>
        </div>

        <!-- Bottom Copyright -->
        <div class="small text-cream opacity-50">
            © <?= date('Y') ?> SmartDonation
        </div>
    </div>

    <!-- Right Content Form Column (Exact screenshot) -->
    <div class="col-12 col-lg-7 col-xl-6 auth-main">
        <div class="auth-form-card">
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
                    <span class="gold-rule"></span> WELCOME BACK
                </div>
                <h1 class="display-6 fw-semibold mb-1">Sign in to your account</h1>
                <p class="text-muted small">Manage your listings, track requests, and stay connected.</p>
            </div>

            <div id="login-alert-container">
                <?php displayAlerts(); ?>
            </div>

            <!-- Login Form -->
            <form id="login-form" method="POST" action="<?= $baseUrl ?>login.php<?= !empty($redirectUrl) ? '?redirect=' . urlencode($redirectUrl) : '' ?>">
                <?= csrfField() ?>

                <div class="mb-3">
                    <label class="form-label small fw-semibold text-muted">Email address</label>
                    <div class="input-icon-group">
                        <i class="bi bi-envelope input-icon"></i>
                        <input type="email" id="login-email" name="email" class="form-control form-control-custom w-100" placeholder="you@example.com" required value="<?= e($email) ?>">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold text-muted">Password</label>
                    <div class="input-icon-group">
                        <i class="bi bi-lock input-icon"></i>
                        <input type="password" id="login-password" name="password" class="form-control form-control-custom w-100" placeholder="••••••••" required autocomplete="current-password">
                    </div>
                </div>

                <div class="d-flex justify-content-between align-items-center mb-4">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="rememberMe" name="remember_me">
                        <label class="form-check-label small text-muted" for="rememberMe">
                            Remember me
                        </label>
                    </div>
                    <a href="<?= $baseUrl ?>forgot-password.php" class="small text-muted text-decoration-none hover-gold">
                        Forgot password?
                    </a>
                </div>

                <button type="submit" id="login-submit-btn" class="btn btn-gold btn-lg w-100 py-2.5 fs-6 mb-3">
                    Sign in
                </button>

                <div class="text-center small text-muted">
                    New to SmartDonation? <a href="<?= $baseUrl ?>register.php" class="text-dark fw-semibold text-decoration-none hover-gold">Create an account</a>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const loginForm = document.getElementById('login-form');
    const submitBtn = document.getElementById('login-submit-btn');
    const emailInput = document.getElementById('login-email');
    const passwordInput = document.getElementById('login-password');
    const alertBox = document.getElementById('login-alert-container');

    function displayErrorAlert(msg) {
        if (!alertBox) return;
        alertBox.innerHTML = `
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                ${msg}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        `;
    }

    if (loginForm && submitBtn) {
        let isSubmitting = false;

        loginForm.addEventListener('submit', function (e) {
            e.preventDefault();

            // Prevent duplicate form submissions while a request is in progress
            if (isSubmitting) {
                return false;
            }

            const emailVal = emailInput ? emailInput.value.trim() : '';
            const passVal = passwordInput ? passwordInput.value : '';

            if (!emailVal || !passVal) {
                displayErrorAlert('Please enter your email and password.');
                return false;
            }

            isSubmitting = true;
            submitBtn.disabled = true;
            submitBtn.classList.add('disabled');
            const originalContent = submitBtn.innerHTML;
            submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Signing in...';

            // Clear previous alerts
            if (alertBox) alertBox.innerHTML = '';

            const formData = new FormData(loginForm);
            formData.append('ajax', '1');

            fetch(loginForm.action || window.location.href, {
                method: 'POST',
                body: formData,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                }
            })
            .then(res => {
                if (!res.ok && res.status !== 400 && res.status !== 401 && res.status !== 403) {
                    throw new Error('Network error');
                }
                return res.json();
            })
            .then(data => {
                if (data && data.success) {
                    window.location.href = data.redirect;
                } else {
                    displayErrorAlert(data && data.message ? data.message : 'Invalid email or password. Please try again.');
                    // Restore button state
                    submitBtn.disabled = false;
                    submitBtn.classList.remove('disabled');
                    submitBtn.innerHTML = originalContent;
                    isSubmitting = false;

                    // Clear password field, keep email intact, and focus password
                    if (passwordInput) {
                        passwordInput.value = '';
                        passwordInput.focus();
                    }
                }
            })
            .catch(err => {
                displayErrorAlert('Invalid email or password. Please try again.');
                submitBtn.disabled = false;
                submitBtn.classList.remove('disabled');
                submitBtn.innerHTML = originalContent;
                isSubmitting = false;
                if (passwordInput) {
                    passwordInput.value = '';
                    passwordInput.focus();
                }
            });
        });
    }
});
</script>

</body>
</html>
