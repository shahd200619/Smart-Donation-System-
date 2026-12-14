<?php
/**
 * Smart Donation - Organization: Add Donation (RESTRICTED)
 * Per system requirements: Only Donors may list donation items.
 * Organizations browse and request items; they do not list them.
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

// Server-side enforcement: Organizations are NOT permitted to add/list donation items.
// This restriction applies even to direct URL access or manual POST requests.
requireOrganization();
setFlashMessage('danger', 'Access denied. Organizations are not permitted to list donation items. Only registered individual Donors may list items for donation. Please browse existing donations instead.');
header("Location: " . getBaseUrl() . "organization/browse-donations.php");
exit;

$user = currentUser();
$userId = (int)$user['id'];
$baseUrl = getBaseUrl();
$org = getOrganizationRecord($userId, $pdo);
$orgId = (int)($org['id'] ?? 0);

$categories = $pdo->query("SELECT * FROM categories WHERE is_active = 1 ORDER BY name ASC")->fetchAll();

// Sticky form field variables
$title = '';
$categoryId = (int)($_POST['category_id'] ?? ($_GET['category_id'] ?? 0));
$condition = 'Good';
$quantity = 1;
$city = $org['city'] ?? $user['city'] ?? 'Cairo';
$location = $org['address'] ?? $city;
$description = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed (CSRF). Please try again.');
    } else {
        $title = sanitize($_POST['title'] ?? '');
        $categoryId = (int)($_POST['category_id'] ?? 0);
        $condition = sanitize($_POST['condition_state'] ?? 'Good');
        if (!in_array($condition, ['New', 'Like New', 'Good', 'Used — Fair'])) {
            $condition = 'Good';
        }
        $quantity = max(1, (int)($_POST['quantity'] ?? 1));
        $city = sanitize($_POST['city'] ?? $org['city'] ?? 'Cairo');
        $location = sanitize($_POST['location'] ?? $city);
        $description = sanitize($_POST['description'] ?? '');

        // Server-side validation
        $errors = [];
        if (empty($title)) {
            $errors[] = 'Please enter an item title.';
        }
        if ($categoryId <= 0) {
            $errors[] = 'Please select a donation category.';
        }
        if (empty($location)) {
            $errors[] = 'Please specify a pickup location / area.';
        }
        if (empty($description)) {
            $errors[] = 'Please provide a detailed description.';
        }

        if (!empty($errors)) {
            setFlashMessage('danger', implode(' ', $errors));
        } else {
            try {
                $pdo->beginTransaction();

                // Associate donation directly with the authenticated Organization account
                $stmt = $pdo->prepare("
                    INSERT INTO donations (donor_id, org_id, category_id, title, description, condition_state, quantity, location, city, status, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'available', NOW())
                ");
                $stmt->execute([$userId, $orgId, $categoryId, $title, $description, $condition, $quantity, $location, $city]);
                $donationId = (int)$pdo->lastInsertId();

                // Handle Multiple Image Uploads
                $hasUploadedImage = false;
                if (!empty($_FILES['images']['name'][0])) {
                    $fileCount = count($_FILES['images']['name']);
                    $isPrimary = 1;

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
                                $stmtImg = $pdo->prepare("INSERT INTO donation_images (donation_id, image_path, is_primary) VALUES (?, ?, ?)");
                                $stmtImg->execute([$donationId, $uploadResult['path'], $isPrimary]);
                                $isPrimary = 0;
                                $hasUploadedImage = true;
                            }
                        }
                    }
                }

                // If no image uploaded or upload failed, assign category default image
                if (!$hasUploadedImage) {
                    $catImage = $pdo->query("SELECT image FROM categories WHERE id = " . (int)$categoryId)->fetchColumn() ?: 'clothing.jpg';
                    $pdo->prepare("INSERT INTO donation_images (donation_id, image_path, is_primary) VALUES (?, ?, 1)")
                        ->execute([$donationId, 'assets/images/categories/' . $catImage]);
                }

                logActivity($pdo, $userId, 'Donation Created', "Organization {$org['org_name']} listed donation item #{$donationId}: {$title}");
                $pdo->commit();

                setFlashMessage('success', 'Your donation item has been listed successfully!');
                header("Location: " . $baseUrl . "donation-details.php?id=" . $donationId);
                exit;
            } catch (Exception $e) {
                $pdo->rollBack();
                setFlashMessage('danger', 'Error publishing donation: ' . $e->getMessage());
            }
        }
    }
}

$pageTitle = 'List an Item to Donate — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="mb-4">
            <a href="<?= $baseUrl ?>organization/dashboard.php" class="text-muted text-decoration-none small fw-semibold hover-gold d-inline-flex align-items-center gap-1">
                <i class="bi bi-arrow-left"></i> Back to Dashboard
            </a>
        </div>

        <div class="row justify-content-center">
            <div class="col-lg-8">
                <div class="custom-card p-4 p-md-5">
                    <div class="mb-4">
                        <div class="eyebrow mb-1"><span class="gold-rule"></span> LIST A DONATION</div>
                        <h1 class="display-6 fw-semibold mb-1">List an Item to Donate</h1>
                        <p class="text-muted small">Publish an available item from your organization to be distributed or claimed by the community.</p>
                    </div>

                    <?php displayAlerts(); ?>

                    <form method="POST" action="<?= $baseUrl ?>organization/add-donation.php" enctype="multipart/form-data" novalidate>
                        <?= csrfField() ?>

                        <!-- Title -->
                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Item Title *</label>
                            <input type="text" name="title" class="form-control form-control-custom" placeholder="e.g. 50 Winter Coats for Children, High-School Desks..." value="<?= e($title) ?>" required>
                        </div>

                        <!-- Category & Condition -->
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Category *</label>
                                <select name="category_id" class="form-select form-control-custom" required>
                                    <option value="">Select a category</option>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?= $cat['id'] ?>" <?= $categoryId == $cat['id'] ? 'selected' : '' ?>>
                                            <?= e($cat['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Condition *</label>
                                <select name="condition_state" class="form-select form-control-custom" required>
                                    <option value="New" <?= $condition === 'New' ? 'selected' : '' ?>>New / Unopened</option>
                                    <option value="Like New" <?= $condition === 'Like New' ? 'selected' : '' ?>>Like New / Mint</option>
                                    <option value="Good" <?= $condition === 'Good' ? 'selected' : '' ?>>Good Condition</option>
                                    <option value="Used — Fair" <?= $condition === 'Used — Fair' ? 'selected' : '' ?>>Used — Fair</option>
                                </select>
                            </div>
                        </div>

                        <!-- Quantity, City & Location -->
                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-muted">Quantity Available *</label>
                                <input type="number" name="quantity" class="form-control form-control-custom" min="1" max="1000" value="<?= $quantity ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-muted">City / Governorate *</label>
                                <input type="text" name="city" class="form-control form-control-custom" value="<?= e($city) ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-muted">Pickup Location / Area *</label>
                                <input type="text" name="location" class="form-control form-control-custom" value="<?= e($location) ?>" placeholder="e.g. Old Cairo, Heliopolis" required>
                            </div>
                        </div>

                        <!-- Detailed Description -->
                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Item Description *</label>
                            <textarea name="description" class="form-control form-control-custom" rows="4" placeholder="Describe the dimensions, materials, age, packaging, and any special pickup notes..." required><?= e($description) ?></textarea>
                        </div>

                        <!-- Photos Upload -->
                        <div class="mb-4">
                            <label class="form-label small fw-semibold text-muted">Item Photos (Optional, up to 5 photos)</label>
                            <input type="file" name="images[]" class="form-control form-control-custom" accept="image/jpeg,image/png,image/webp" multiple>
                            <div class="form-text small">Accepted formats: JPG, PNG, WEBP (Max 5MB each). If no image is provided, a category default illustration will be assigned.</div>
                        </div>

                        <div class="d-flex align-items-center justify-content-between pt-2">
                            <a href="<?= $baseUrl ?>organization/dashboard.php" class="btn btn-outline-custom px-4 py-2">
                                Cancel
                            </a>
                            <button type="submit" class="btn btn-gold px-5 py-2.5 fw-semibold">
                                <i class="bi bi-cloud-arrow-up me-1"></i> Publish Donation Item
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
