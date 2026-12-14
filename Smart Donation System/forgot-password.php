<?php
/**
 * Smart Donation - Forgot Password & Reset Password
 */

require_once __DIR__ . '/config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

$baseUrl = getBaseUrl();
$token = sanitize($_GET['token'] ?? '');
$mode = !empty($token) ? 'reset' : 'request';

// Handle Reset Request or Password Update
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed.');
    } elseif ($mode === 'request') {
        $email = sanitize($_POST['email'] ?? '');
        if (empty($email)) {
            setFlashMessage('danger', 'Please enter your email address.');
        } else {
            $stmt = $pdo->prepare("SELECT id, name FROM users WHERE email = ?");
            $stmt->execute([$email]);
            $usr = $stmt->fetch();

            if ($usr) {
                $resetToken = bin2hex(random_bytes(24));
                $expires = date('Y-m-d H:i:s', time() + 3600);
                $pdo->prepare("UPDATE users SET reset_token = ?, reset_token_expires = ? WHERE id = ?")
                    ->execute([$resetToken, $expires, $usr['id']]);

                $resetLink = $baseUrl . "forgot-password.php?token=" . $resetToken;
                setFlashMessage('success', 'Password reset link generated! For demo/local purposes, click here: <a href="' . $resetLink . '" class="fw-bold text-dark">Reset My Password Now</a>');
            } else {
                // Generic feedback to avoid email enumeration
                setFlashMessage('info', 'If an account exists with that email address, a password recovery link has been created.');
            }
        }
    } elseif ($mode === 'reset') {
        $newPass = $_POST['new_password'] ?? '';
        $confirmPass = $_POST['confirm_password'] ?? '';

        if (strlen($newPass) < 6) {
            setFlashMessage('danger', 'New password must be at least 6 characters.');
        } elseif ($newPass !== $confirmPass) {
            setFlashMessage('danger', 'Passwords do not match.');
        } else {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE reset_token = ? AND reset_token_expires > NOW()");
            $stmt->execute([$token]);
            $usr = $stmt->fetch();

            if ($usr) {
                $hash = password_hash($newPass, PASSWORD_BCRYPT);
                $pdo->prepare("UPDATE users SET password = ?, reset_token = NULL, reset_token_expires = NULL WHERE id = ?")
                    ->execute([$hash, $usr['id']]);
                
                logActivity($pdo, $usr['id'], 'Password Reset', 'Password changed via recovery token');
                setFlashMessage('success', 'Your password has been updated successfully! You can now sign in.');
                header("Location: " . $baseUrl . "login.php");
                exit;
            } else {
                setFlashMessage('danger', 'This password reset link is invalid or has expired.');
                $mode = 'request';
            }
        }
    }
}

$pageTitle = 'Forgot Password — SmartDonation';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $pageTitle ?></title>
    
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Fira+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/style.css">
</head>
<body class="bg-background">

<div class="auth-wrapper">
    <!-- Left Navy Hero Aside -->
    <div class="col-lg-5 col-xl-6 auth-aside d-none d-lg-flex">
        <div>
            <a class="site-logo" href="<?= $baseUrl ?>index.php">
                <span class="logo-icon-box"><i class="bi bi-gift-fill"></i></span>
                <span>Smart<span class="text-gold">Donation</span></span>
            </a>
        </div>
        <div class="my-auto py-5 pe-lg-4">
            <h2 class="auth-quote">Account Security & Access Recovery</h2>
            <p class="text-cream opacity-70 fs-6">
                Enter your registered email address to receive instructions for resetting your account credentials.
            </p>
        </div>
        <div class="small text-cream opacity-50">
            © <?= date('Y') ?> SmartDonation
        </div>
    </div>

    <!-- Right Form -->
    <div class="col-12 col-lg-7 col-xl-6 auth-main">
        <div class="auth-form-card">
            <div class="mb-4">
                <div class="eyebrow mb-2"><span class="gold-rule"></span> PASSWORD RECOVERY</div>
                <h1 class="display-6 fw-semibold mb-1">
                    <?= $mode === 'reset' ? 'Set New Password' : 'Reset your password' ?>
                </h1>
                <p class="text-muted small">
                    <?= $mode === 'reset' ? 'Please enter a strong new password for your account.' : 'We will help you regain access in a few steps.' ?>
                </p>
            </div>

            <?php displayAlerts(); ?>

            <?php if ($mode === 'request'): ?>
                <form method="POST" action="<?= $baseUrl ?>forgot-password.php">
                    <?= csrfField() ?>
                    <div class="mb-4">
                        <label class="form-label small fw-semibold text-muted">Email address</label>
                        <div class="input-icon-group">
                            <i class="bi bi-envelope input-icon"></i>
                            <input type="email" name="email" class="form-control form-control-custom w-100" placeholder="you@example.com" required>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-gold btn-lg w-100 py-2.5 fs-6 mb-3">
                        Send Recovery Link
                    </button>

                    <div class="text-center small text-muted">
                        Remember your password? <a href="<?= $baseUrl ?>login.php" class="text-dark fw-semibold text-decoration-none hover-gold">Sign in</a>
                    </div>
                </form>
            <?php else: ?>
                <form method="POST" action="<?= $baseUrl ?>forgot-password.php?token=<?= e($token) ?>">
                    <?= csrfField() ?>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted">New Password (Min 6 characters)</label>
                        <div class="input-icon-group">
                            <i class="bi bi-lock input-icon"></i>
                            <input type="password" name="new_password" class="form-control form-control-custom w-100" placeholder="••••••••" required>
                        </div>
                    </div>

                    <div class="mb-4">
                        <label class="form-label small fw-semibold text-muted">Confirm New Password</label>
                        <div class="input-icon-group">
                            <i class="bi bi-lock-fill input-icon"></i>
                            <input type="password" name="confirm_password" class="form-control form-control-custom w-100" placeholder="••••••••" required>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-gold btn-lg w-100 py-2.5 fs-6 mb-3">
                        Update Password & Sign In
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
