<?php
/**
 * Smart Donation - Edit Donor Profile
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireDonor();

$user = currentUser();
$donorId = (int)$user['id'];
$baseUrl = getBaseUrl();

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$donorId]);
$donor = $stmt->fetch();

if (!$donor) {
    setFlashMessage('danger', 'User account not found.');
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
            $phone = sanitize($_POST['phone'] ?? '');
            $city = sanitize($_POST['city'] ?? '');
            $address = sanitize($_POST['address'] ?? '');

            if (empty($name)) {
                setFlashMessage('danger', 'Name cannot be empty.');
            } else {
                try {
                    $avatarName = $donor['avatar'];
                    $oldAvatar = $donor['avatar'];
                    $newUploaded = false;

                    if (!empty($_FILES['avatar']['name'])) {
                        $up = uploadFile($_FILES['avatar'], 'avatars', ['jpg', 'jpeg', 'png', 'webp'], 5242880);
                        if (!$up['success']) {
                            setFlashMessage('danger', 'Profile image upload failed: ' . $up['error']);
                            header("Location: " . $baseUrl . "donor/edit-profile.php");
                            exit;
                        }
                        $avatarName = basename($up['path']);
                        $newUploaded = true;
                    }

                    $stmtUp = $pdo->prepare("UPDATE users SET name = ?, phone = ?, city = ?, address = ?, avatar = ? WHERE id = ?");
                    $stmtUp->execute([$name, $phone, $city, $address, $avatarName, $donorId]);

                    // Safe cleanup of previous image file only after successful DB persistence
                    if ($newUploaded && !empty($oldAvatar) && $oldAvatar !== 'avatar.svg' && $oldAvatar !== $avatarName) {
                        $oldFilePath = __DIR__ . '/../uploads/avatars/' . basename($oldAvatar);
                        if (file_exists($oldFilePath) && is_file($oldFilePath)) {
                            @unlink($oldFilePath);
                        }
                    }

                    $_SESSION['user_name'] = $name;
                    $_SESSION['user_city'] = $city;
                    $_SESSION['user_avatar'] = $avatarName;

                    logActivity($pdo, $donorId, 'Profile Updated', 'Updated contact details and avatar');
                    setFlashMessage('success', 'Profile updated successfully.');
                    header("Location: " . $baseUrl . "donor/profile.php");
                    exit;
                } catch (Exception $e) {
                    setFlashMessage('danger', 'Update failed: ' . $e->getMessage());
                }
            }
        } elseif ($action === 'change_password') {
            $currPass = $_POST['current_password'] ?? '';
            $newPass = $_POST['new_password'] ?? '';
            $confPass = $_POST['confirm_password'] ?? '';

            if (!password_verify($currPass, $donor['password'])) {
                setFlashMessage('danger', 'Current password is incorrect.');
            } elseif (strlen($newPass) < 6) {
                setFlashMessage('danger', 'New password must be at least 6 characters.');
            } elseif ($newPass !== $confPass) {
                setFlashMessage('danger', 'New passwords do not match.');
            } else {
                $hash = password_hash($newPass, PASSWORD_BCRYPT);
                $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$hash, $donorId]);
                logActivity($pdo, $donorId, 'Password Changed', 'User changed account password');
                setFlashMessage('success', 'Password changed successfully.');
                header("Location: " . $baseUrl . "donor/profile.php");
                exit;
            }
        }
    }
}

$pageTitle = 'Edit Profile — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="mb-4">
            <a href="<?= $baseUrl ?>donor/profile.php" class="text-muted text-decoration-none small fw-semibold hover-gold d-inline-flex align-items-center gap-1">
                <i class="bi bi-arrow-left"></i> Back to Profile
            </a>
        </div>

        <div class="row g-4 justify-content-center">
            <!-- Profile Details Form -->
            <div class="col-lg-7">
                <div class="custom-card p-4 p-md-5">
                    <h3 class="h4 fw-semibold mb-3">Edit Profile</h3>
                    <?php displayAlerts(); ?>

                    <form method="POST" action="<?= $baseUrl ?>donor/edit-profile.php" enctype="multipart/form-data">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update_profile">

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Full Name *</label>
                            <input type="text" name="name" class="form-control form-control-custom" value="<?= e($donor['name']) ?>" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Email Address (Read-only)</label>
                            <input type="email" class="form-control form-control-custom" value="<?= e($donor['email']) ?>" readonly disabled>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Phone Number</label>
                                <input type="text" name="phone" class="form-control form-control-custom" value="<?= e($donor['phone'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">City / Area</label>
                                <input type="text" name="city" class="form-control form-control-custom" value="<?= e($donor['city'] ?? '') ?>">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Default Pickup Address</label>
                            <textarea name="address" class="form-control form-control-custom" rows="2"><?= e($donor['address'] ?? '') ?></textarea>
                        </div>

                        <div class="mb-4">
                            <label class="form-label small fw-semibold text-muted">Profile Photo</label>
                            <div class="d-flex align-items-center gap-3 mb-2">
                                <img src="<?= getAvatarUrl($donor['avatar'] ?? null) ?>" alt="Current Avatar" class="rounded-circle border object-fit-cover" width="56" height="56">
                                <div class="small text-muted">JPG, PNG, or WEBP (Max 5MB). Will display as a circle in navbar and profile.</div>
                            </div>
                            <input type="file" name="avatar" class="form-control form-control-custom" accept="image/jpeg,image/png,image/webp">
                        </div>

                        <button type="submit" class="btn btn-gold px-4 py-2">
                            Save Changes
                        </button>
                    </form>
                </div>
            </div>

            <!-- Password Change Form -->
            <div class="col-lg-5">
                <div class="custom-card p-4 p-md-5">
                    <h3 class="h4 fw-semibold mb-3">Change Password</h3>
                    <form method="POST" action="<?= $baseUrl ?>donor/edit-profile.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="change_password">

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Current Password *</label>
                            <input type="password" name="current_password" class="form-control form-control-custom" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">New Password * (Min 6 chars)</label>
                            <input type="password" name="new_password" class="form-control form-control-custom" minlength="6" required>
                        </div>

                        <div class="mb-4">
                            <label class="form-label small fw-semibold text-muted">Confirm New Password *</label>
                            <input type="password" name="confirm_password" class="form-control form-control-custom" minlength="6" required>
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
