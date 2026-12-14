<?php
/**
 * Smart Donation - Edit Donation (Donor)
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireDonor();

$user = currentUser();
$donorId = $user['id'];
$baseUrl = getBaseUrl();
$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT * FROM donations WHERE id = ? AND donor_id = ?");
$stmt->execute([$id, $donorId]);
$donation = $stmt->fetch();

if (!$donation) {
    setFlashMessage('danger', 'Donation not found or access denied.');
    header("Location: " . $baseUrl . "donor/my-donations.php");
    exit;
}

$categories = $pdo->query("SELECT * FROM categories WHERE is_active = 1 ORDER BY name ASC")->fetchAll();

// Fetch existing images
$stmtImg = $pdo->prepare("SELECT * FROM donation_images WHERE donation_id = ?");
$stmtImg->execute([$id]);
$images = $stmtImg->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed.');
    } else {
        $title = sanitize($_POST['title'] ?? '');
        $categoryId = (int)($_POST['category_id'] ?? 0);
        $condition = sanitize($_POST['condition_state'] ?? 'Good');
        $quantity = max(1, (int)($_POST['quantity'] ?? 1));
        $city = sanitize($_POST['city'] ?? 'Cairo');
        $location = sanitize($_POST['location'] ?? $city);
        $description = sanitize($_POST['description'] ?? '');
        $status = sanitize($_POST['status'] ?? 'available');

        if (empty($title) || $categoryId <= 0 || empty($description)) {
            setFlashMessage('danger', 'Please complete all required fields.');
        } else {
            try {
                $pdo->beginTransaction();

                $stmtUp = $pdo->prepare("
                    UPDATE donations 
                    SET title = ?, category_id = ?, condition_state = ?, quantity = ?, location = ?, city = ?, description = ?, status = ?, updated_at = NOW()
                    WHERE id = ? AND donor_id = ?
                ");
                $stmtUp->execute([$title, $categoryId, $condition, $quantity, $location, $city, $description, $status, $id, $donorId]);

                // Upload additional images if provided
                if (!empty($_FILES['images']['name'][0])) {
                    $fileCount = count($_FILES['images']['name']);
                    for ($i = 0; $i < $fileCount; $i++) {
                        if ($_FILES['images']['error'][$i] === UPLOAD_ERR_OK) {
                            $singleFile = [
                                'name'     => $_FILES['images']['name'][$i],
                                'type'     => $_FILES['images']['type'][$i],
                                'tmp_name' => $_FILES['images']['tmp_name'][$i],
                                'error'    => $_FILES['images']['error'][$i],
                                'size'     => $_FILES['images']['size'][$i],
                            ];
                            $uploadResult = uploadFile($singleFile, 'donations', ['jpg', 'jpeg', 'png', 'webp']);
                            if ($uploadResult['success']) {
                                $pdo->prepare("INSERT INTO donation_images (donation_id, image_path, is_primary) VALUES (?, ?, 0)")
                                    ->execute([$id, $uploadResult['path']]);
                            }
                        }
                    }
                }

                logActivity($pdo, $donorId, 'Donation Updated', "Updated donation #{$id}: {$title}");
                $pdo->commit();

                setFlashMessage('success', 'Donation listing updated successfully.');
                header("Location: " . $baseUrl . "donor/my-donations.php");
                exit;
            } catch (Exception $e) {
                $pdo->rollBack();
                setFlashMessage('danger', 'Update failed: ' . $e->getMessage());
            }
        }
    }
}

$pageTitle = 'Edit Donation — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="mb-4">
            <a href="<?= $baseUrl ?>donor/my-donations.php" class="text-muted text-decoration-none small fw-semibold hover-gold d-inline-flex align-items-center gap-1">
                <i class="bi bi-arrow-left"></i> Back to My Donations
            </a>
        </div>

        <div class="row justify-content-center">
            <div class="col-lg-8">
                <div class="custom-card p-4 p-md-5">
                    <div class="mb-4">
                        <div class="eyebrow mb-1"><span class="gold-rule"></span> EDIT LISTING</div>
                        <h1 class="display-6 fw-semibold mb-1"><?= e($donation['title']) ?></h1>
                    </div>

                    <?php displayAlerts(); ?>

                    <form method="POST" action="<?= $baseUrl ?>donor/edit-donation.php?id=<?= $id ?>" enctype="multipart/form-data">
                        <?= csrfField() ?>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Item Title *</label>
                            <input type="text" name="title" class="form-control form-control-custom" value="<?= e($donation['title']) ?>" required>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Category *</label>
                                <select name="category_id" class="form-select form-select-custom" required>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?= $cat['id'] ?>" <?= $donation['category_id'] == $cat['id'] ? 'selected' : '' ?>>
                                            <?= e($cat['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Condition *</label>
                                <select name="condition_state" class="form-select form-select-custom" required>
                                    <option value="New" <?= $donation['condition_state'] === 'New' ? 'selected' : '' ?>>New</option>
                                    <option value="Like New" <?= $donation['condition_state'] === 'Like New' ? 'selected' : '' ?>>Like New</option>
                                    <option value="Good" <?= $donation['condition_state'] === 'Good' ? 'selected' : '' ?>>Good</option>
                                    <option value="Used — Fair" <?= $donation['condition_state'] === 'Used — Fair' ? 'selected' : '' ?>>Used — Fair</option>
                                </select>
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-muted">Available Quantity *</label>
                                <input type="number" name="quantity" class="form-control form-control-custom" min="1" value="<?= e($donation['quantity']) ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-muted">Status</label>
                                <select name="status" class="form-select form-select-custom">
                                    <option value="available" <?= $donation['status'] === 'available' ? 'selected' : '' ?>>Available</option>
                                    <option value="reserved" <?= $donation['status'] === 'reserved' ? 'selected' : '' ?>>Reserved</option>
                                    <option value="matched" <?= $donation['status'] === 'matched' ? 'selected' : '' ?>>Matched</option>
                                    <option value="completed" <?= $donation['status'] === 'completed' ? 'selected' : '' ?>>Completed</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-muted">City *</label>
                                <input type="text" name="city" class="form-control form-control-custom" value="<?= e($donation['city']) ?>" required>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Pickup Location *</label>
                            <input type="text" name="location" class="form-control form-control-custom" value="<?= e($donation['location']) ?>" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Detailed Description *</label>
                            <textarea name="description" class="form-control form-control-custom" rows="4" required><?= e($donation['description']) ?></textarea>
                        </div>

                        <!-- Current Photos -->
                        <?php if (!empty($images)): ?>
                            <div class="mb-3">
                                <label class="form-label small fw-semibold text-muted d-block">Current Photos</label>
                                <div class="d-flex flex-wrap gap-2">
                                    <?php foreach ($images as $im): ?>
                                        <div class="position-relative">
                                            <img src="<?= $baseUrl . $im['image_path'] ?>" class="rounded border" style="width: 70px; height: 70px; object-fit: cover;">
                                            <?php if ($im['is_primary']): ?>
                                                <span class="badge bg-gold text-navy-deep position-absolute top-0 start-0 m-1" style="font-size: 0.6rem;">Primary</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- Upload additional photos -->
                        <div class="mb-4">
                            <label class="form-label small fw-semibold text-muted">Add More Photos</label>
                            <input type="file" name="images[]" class="form-control form-control-custom" accept="image/*" multiple>
                        </div>

                        <div class="d-flex justify-content-between align-items-center pt-3 border-top">
                            <a href="<?= $baseUrl ?>donor/my-donations.php" class="btn btn-outline-custom">Cancel</a>
                            <button type="submit" class="btn btn-gold px-4 py-2">
                                Save Changes
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
