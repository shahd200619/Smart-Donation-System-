<?php
/**
 * Smart Donation - Administrator Profile & Credentials
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireAdmin();

$user = currentUser();
$adminId = (int)$user['id'];
$baseUrl = getBaseUrl();

// Fetch fresh, authenticated admin record
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$adminId]);
$admin = $stmt->fetch();

if (!$admin) {
    setFlashMessage('danger', 'Admin account not found.');
    header("Location: " . $baseUrl . "login.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed.');
    } else {
        $action = $_POST['action'] ?? 'update_profile';

        if ($action === 'update_profile') {
            $name = sanitize($_POST['name'] ?? '');
            $email = sanitize($_POST['email'] ?? '');
            $phone = sanitize($_POST['phone'] ?? '');
            $city = sanitize($_POST['city'] ?? '');
            $address = sanitize($_POST['address'] ?? '');

            if (empty($name) || empty($email)) {
                setFlashMessage('danger', 'Name and email are required.');
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                setFlashMessage('danger', 'Please enter a valid email address.');
            } else {
                try {
                    $avatarName = $admin['avatar'];
                    $oldAvatar = $admin['avatar'];
                    $newUploaded = false;

                    if (!empty($_FILES['avatar']['name'])) {
                        $up = uploadFile($_FILES['avatar'], 'avatars', ['jpg', 'jpeg', 'png', 'webp'], 5242880);
                        if (!$up['success']) {
                            setFlashMessage('danger', 'Profile image upload failed: ' . $up['error']);
                            header("Location: " . $baseUrl . "admin/profile.php");
                            exit;
                        }
                        $avatarName = basename($up['path']);
                        $newUploaded = true;
                    }

                    $stmtUp = $pdo->prepare("UPDATE users SET name = ?, email = ?, phone = ?, city = ?, address = ?, avatar = ? WHERE id = ?");
                    $stmtUp->execute([$name, $email, $phone, $city, $address, $avatarName, $adminId]);

                    // Clean up old avatar if customized and changed
                    if ($newUploaded && !empty($oldAvatar) && $oldAvatar !== 'avatar.svg' && $oldAvatar !== $avatarName) {
                        $oldFilePath = __DIR__ . '/../uploads/avatars/' . basename($oldAvatar);
                        if (file_exists($oldFilePath) && is_file($oldFilePath)) {
                            @unlink($oldFilePath);
                        }
                    }

                    $_SESSION['user_name'] = $name;
                    $_SESSION['user_email'] = $email;
                    $_SESSION['user_city'] = $city;
                    $_SESSION['user_avatar'] = $avatarName;

                    logActivity($pdo, $adminId, 'Admin Profile Updated', 'Updated admin profile and avatar');
                    setFlashMessage('success', 'Admin profile updated successfully.');
                    header("Location: " . $baseUrl . "admin/profile.php");
                    exit;
                } catch (Exception $e) {
                    setFlashMessage('danger', 'Error updating profile: ' . $e->getMessage());
                }
            }
        } elseif ($action === 'change_password') {
            $currPass = $_POST['current_password'] ?? '';
            $newPass = $_POST['new_password'] ?? '';
            $confPass = $_POST['confirm_password'] ?? '';

            if (!password_verify($currPass, $admin['password'])) {
                setFlashMessage('danger', 'Current password is incorrect.');
            } elseif (strlen($newPass) < 8) {
                setFlashMessage('danger', 'New password must be at least 8 characters.');
            } elseif ($newPass !== $confPass) {
                setFlashMessage('danger', 'New passwords do not match.');
            } else {
                $hash = password_hash($newPass, PASSWORD_BCRYPT);
                $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$hash, $adminId]);
                logActivity($pdo, $adminId, 'Admin Password Changed', 'Admin updated master password');
                setFlashMessage('success', 'Admin password updated successfully.');
                header("Location: " . $baseUrl . "admin/profile.php");
                exit;
            }
        }
    }
}

$pageTitle = 'Admin Profile — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="mb-4">
            <a href="<?= $baseUrl ?>admin/dashboard.php" class="text-muted text-decoration-none small fw-semibold hover-gold d-inline-flex align-items-center gap-1">
                <i class="bi bi-arrow-left"></i> Back to Admin Console
            </a>
        </div>

        <?php displayAlerts(); ?>

        <div class="row g-4">
            <!-- Left: Avatar & Identity Card -->
            <div class="col-lg-4">
                <div class="custom-card p-4 text-center">
                    <img src="<?= getAvatarUrl($admin['avatar'] ?? null) ?>" alt="Admin avatar" class="rounded-circle border mb-3 object-fit-cover shadow-sm" width="110" height="110">
                    <h3 class="h4 fw-semibold mb-1"><?= e($admin['name']) ?></h3>
                    <div class="badge-custom badge-navy mb-3"><i class="bi bi-shield-check me-1"></i> System Administrator</div>
                    
                    <div class="small text-muted mb-3">
                        <div><strong>Email:</strong> <?= e($admin['email']) ?></div>
                        <div class="mt-1"><strong>Member Since:</strong> <?= formatDate($admin['created_at']) ?></div>
                    </div>

                    <div class="p-3 bg-parchment rounded-3 text-start small">
                        <div class="fw-semibold text-dark mb-1"><i class="bi bi-key-fill text-gold me-1"></i> Root Privileges</div>
                        <p class="text-muted mb-0" style="font-size:0.8rem;">
                            Full access to manage all donations, organization verifications, user roles, and platform audit logs.
                        </p>
                    </div>
                </div>
            </div>

            <!-- Right: Edit Details & Password -->
            <div class="col-lg-8">
                <div class="custom-card p-4 p-md-5 mb-4">
                    <div class="mb-4">
                        <div class="eyebrow mb-1"><span class="gold-rule"></span> ACCOUNT SETTINGS</div>
                        <h2 class="h4 fw-semibold mb-1">Edit Administrator Profile</h2>
                    </div>

                    <form method="POST" action="<?= $baseUrl ?>admin/profile.php" enctype="multipart/form-data">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update_profile">

                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Admin Full Name *</label>
                                <input type="text" name="name" class="form-control form-control-custom" value="<?= e($admin['name']) ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Admin Email Address *</label>
                                <input type="email" name="email" class="form-control form-control-custom" value="<?= e($admin['email']) ?>" required>
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Phone Number</label>
                                <input type="text" name="phone" class="form-control form-control-custom" value="<?= e($admin['phone'] ?? '') ?>" placeholder="+20 100 000 0000">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">City / Location</label>
                                <input type="text" name="city" class="form-control form-control-custom" value="<?= e($admin['city'] ?? '') ?>" placeholder="Cairo">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Office / Headquarters Address</label>
                            <input type="text" name="address" class="form-control form-control-custom" value="<?= e($admin['address'] ?? '') ?>" placeholder="12 Tahrir Square">
                        </div>

                        <div class="mb-4">
                            <label class="form-label small fw-semibold text-muted">Profile Photo</label>
                            <div class="d-flex align-items-center gap-3 mb-2">
                                <img src="<?= getAvatarUrl($admin['avatar'] ?? null) ?>" alt="Current Avatar" class="rounded-circle border object-fit-cover" width="48" height="48">
                                <div class="small text-muted">JPG, PNG, or WEBP (Max 5MB). Displays in navigation header and admin console.</div>
                            </div>
                            <input type="file" name="avatar" class="form-control form-control-custom" accept="image/jpeg,image/png,image/webp">
                        </div>

                        <button type="submit" class="btn btn-gold px-4 py-2">
                            Save Changes <i class="bi bi-check2 ms-1"></i>
                        </button>
                    </form>
                </div>

                <!-- Password Form -->
                <div class="custom-card p-4 p-md-5">
                    <h3 class="h4 fw-semibold mb-3">Change Administrator Password</h3>
                    <form method="POST" action="<?= $baseUrl ?>admin/profile.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="change_password">

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Current Password *</label>
                            <input type="password" name="current_password" class="form-control form-control-custom" required>
                        </div>
                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">New Password * (Min 8 chars)</label>
                                <input type="password" name="new_password" class="form-control form-control-custom" minlength="8" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Confirm New Password *</label>
                                <input type="password" name="confirm_password" class="form-control form-control-custom" minlength="8" required>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-navy px-4 py-2">
                            Update Password
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
