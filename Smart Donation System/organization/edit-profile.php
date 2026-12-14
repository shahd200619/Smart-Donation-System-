<?php
/**
 * Smart Donation - Edit Organization Profile
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
$org = requireVerifiedOrganization($pdo);

$user = currentUser();
$userId = (int)$user['id'];
$baseUrl = getBaseUrl();
$orgId = $org['id'];

// Fresh user row for avatar
$stmtUserRow = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmtUserRow->execute([$userId]);
$userRow = $stmtUserRow->fetch();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed.');
    } else {
        $action = $_POST['action'] ?? 'update_org';

        if ($action === 'update_org') {
            $orgName = sanitize($_POST['org_name'] ?? '');
            $causes = sanitize($_POST['causes'] ?? '');
            $description = sanitize($_POST['description'] ?? '');
            $city = sanitize($_POST['city'] ?? '');
            $address = sanitize($_POST['address'] ?? '');
            $contactPerson = sanitize($_POST['contact_person'] ?? '');
            $phone = sanitize($_POST['phone'] ?? '');
            $website = sanitize($_POST['website'] ?? '');
            $sinceYear = max(1950, min((int)date('Y'), (int)($_POST['since_year'] ?? 2020)));

            if (empty($orgName) || empty($causes)) {
                setFlashMessage('danger', 'Organization name and causes are required.');
            } else {
                try {
                    $pdo->beginTransaction();

                    $stmtUp = $pdo->prepare("
                        UPDATE organizations 
                        SET org_name = ?, causes = ?, description = ?, city = ?, address = ?, contact_person = ?, phone = ?, website = ?, since_year = ?
                        WHERE id = ?
                    ");
                    $stmtUp->execute([$orgName, $causes, $description, $city, $address, $contactPerson, $phone, $website, $sinceYear, $orgId]);

                    // Fetch current user avatar
                    $stmtUserRow = $pdo->prepare("SELECT avatar FROM users WHERE id = ?");
                    $stmtUserRow->execute([$userId]);
                    $oldAvatar = $stmtUserRow->fetchColumn();
                    $avatarName = $oldAvatar;
                    $newUploaded = false;

                    if (!empty($_FILES['avatar']['name'])) {
                        $up = uploadFile($_FILES['avatar'], 'avatars', ['jpg', 'jpeg', 'png', 'webp'], 5242880);
                        if (!$up['success']) {
                            $pdo->rollBack();
                            setFlashMessage('danger', 'Profile photo upload failed: ' . $up['error']);
                            header("Location: " . $baseUrl . "organization/edit-profile.php");
                            exit;
                        }
                        $avatarName = basename($up['path']);
                        $newUploaded = true;
                    }

                    // Update user table for name, city, and avatar
                    $pdo->prepare("UPDATE users SET name = ?, city = ?, avatar = ? WHERE id = ?")->execute([$orgName, $city, $avatarName, $userId]);
                    $_SESSION['user_name'] = $orgName;
                    $_SESSION['user_city'] = $city;
                    $_SESSION['user_avatar'] = $avatarName;

                    if ($newUploaded && !empty($oldAvatar) && $oldAvatar !== 'avatar.svg' && $oldAvatar !== $avatarName) {
                        $oldFilePath = __DIR__ . '/../uploads/avatars/' . basename($oldAvatar);
                        if (file_exists($oldFilePath) && is_file($oldFilePath)) {
                            @unlink($oldFilePath);
                        }
                    }

                    logActivity($pdo, $userId, 'Org Profile Updated', "Updated details for {$orgName}");
                    $pdo->commit();

                    setFlashMessage('success', 'Organization profile updated successfully.');
                    header("Location: " . $baseUrl . "organization/dashboard.php");
                    exit;
                } catch (Exception $e) {
                    $pdo->rollBack();
                    setFlashMessage('danger', 'Update failed: ' . $e->getMessage());
                }
            }
        } elseif ($action === 'change_password') {
            $stmtUser = $pdo->prepare("SELECT password FROM users WHERE id = ?");
            $stmtUser->execute([$userId]);
            $currentHash = $stmtUser->fetchColumn();

            $currPass = $_POST['current_password'] ?? '';
            $newPass = $_POST['new_password'] ?? '';
            $confPass = $_POST['confirm_password'] ?? '';

            if (!password_verify($currPass, $currentHash)) {
                setFlashMessage('danger', 'Current password is incorrect.');
            } elseif (strlen($newPass) < 6) {
                setFlashMessage('danger', 'New password must be at least 6 characters.');
            } elseif ($newPass !== $confPass) {
                setFlashMessage('danger', 'New passwords do not match.');
            } else {
                $hash = password_hash($newPass, PASSWORD_BCRYPT);
                $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$hash, $userId]);
                logActivity($pdo, $userId, 'Password Changed', 'Organization changed password');
                setFlashMessage('success', 'Password updated successfully.');
                header("Location: " . $baseUrl . "organization/dashboard.php");
                exit;
            }
        }
    }
}

$pageTitle = 'Edit Organization Profile — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="mb-4">
            <a href="<?= $baseUrl ?>organization/dashboard.php" class="text-muted text-decoration-none small fw-semibold hover-gold d-inline-flex align-items-center gap-1">
                <i class="bi bi-arrow-left"></i> Back to Dashboard
            </a>
        </div>

        <div class="row g-4 justify-content-center">
            <!-- Org Info Form -->
            <div class="col-lg-8">
                <div class="custom-card p-4 p-md-5">
                    <div class="mb-4">
                        <div class="eyebrow mb-1"><span class="gold-rule"></span> ORGANIZATION PROFILE</div>
                        <h1 class="display-6 fw-semibold mb-1">Edit Organization Profile</h1>
                    </div>

                    <?php displayAlerts(); ?>

                    <form method="POST" action="<?= $baseUrl ?>organization/edit-profile.php" enctype="multipart/form-data">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update_org">

                        <div class="mb-4 text-center">
                            <img src="<?= getAvatarUrl($userRow['avatar'] ?? null) ?>" alt="Organization Logo" class="rounded-circle border mb-2 object-fit-cover shadow-sm" width="84" height="84">
                            <div class="small text-muted">Organization Logo / Avatar</div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-8">
                                <label class="form-label small fw-semibold text-muted">Organization Official Name *</label>
                                <input type="text" name="org_name" class="form-control form-control-custom" value="<?= e($org['org_name']) ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-muted">Established Year</label>
                                <input type="number" name="since_year" class="form-control form-control-custom" value="<?= e($org['since_year']) ?>" min="1950" max="<?= date('Y') ?>">
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Registration Number (Official)</label>
                                <input type="text" class="form-control form-control-custom" value="<?= e($org['registration_number']) ?>" readonly disabled>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Primary Causes / Focus *</label>
                                <input type="text" name="causes" class="form-control form-control-custom" value="<?= e($org['causes']) ?>" required>
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Contact Person Name</label>
                                <input type="text" name="contact_person" class="form-control form-control-custom" value="<?= e($org['contact_person']) ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Official Phone</label>
                                <input type="text" name="phone" class="form-control form-control-custom" value="<?= e($org['phone']) ?>">
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">City / Governorate *</label>
                                <input type="text" name="city" class="form-control form-control-custom" value="<?= e($org['city']) ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Website URL</label>
                                <input type="url" name="website" class="form-control form-control-custom" value="<?= e($org['website']) ?>" placeholder="https://...">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Headquarters Physical Address</label>
                            <input type="text" name="address" class="form-control form-control-custom" value="<?= e($org['address']) ?>">
                        </div>

                        <div class="mb-4">
                            <label class="form-label small fw-semibold text-muted">Mission & Beneficiary Description</label>
                            <textarea name="description" class="form-control form-control-custom" rows="4"><?= e($org['description']) ?></textarea>
                        </div>

                        <div class="mb-4">
                            <label class="form-label small fw-semibold text-muted">Update Logo / Avatar Photo</label>
                            <div class="small text-muted mb-2">JPG, PNG, or WEBP (Max 5MB). Displays in navbar and organization profile.</div>
                            <input type="file" name="avatar" class="form-control form-control-custom" accept="image/jpeg,image/png,image/webp">
                        </div>

                        <button type="submit" class="btn btn-gold px-4 py-2">
                            Save Organization Profile
                        </button>
                    </form>
                </div>
            </div>

            <!-- Change Password -->
            <div class="col-lg-4">
                <div class="custom-card p-4">
                    <h4 class="h5 fw-semibold mb-3">Security & Password</h4>
                    <form method="POST" action="<?= $baseUrl ?>organization/edit-profile.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="change_password">

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Current Password</label>
                            <input type="password" name="current_password" class="form-control form-control-custom" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">New Password</label>
                            <input type="password" name="new_password" class="form-control form-control-custom" required>
                        </div>
                        <div class="mb-4">
                            <label class="form-label small fw-semibold text-muted">Confirm New Password</label>
                            <input type="password" name="confirm_password" class="form-control form-control-custom" required>
                        </div>

                        <button type="submit" class="btn btn-navy w-100 py-2">
                            Change Password
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
