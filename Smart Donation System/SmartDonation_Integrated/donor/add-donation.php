<?php
/**
 * Smart Donation - Add New Donation (Donor)
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

// Server-side: Only authenticated Donors may list donation items
requireDonor();

$user = currentUser();
$donorId = (int)$user['id'];
$baseUrl = getBaseUrl();
$categories = $pdo->query("SELECT * FROM categories WHERE is_active = 1 ORDER BY name ASC")->fetchAll();

$preCategoryId = (int)($_POST['category_id'] ?? ($_GET['category_id'] ?? 0));
$preNeedId = (int)($_POST['need_id'] ?? ($_GET['need_id'] ?? 0));

$linkedNeed = null;
$remainingNeeded = 0;
if ($preNeedId > 0) {
    $stmtNeed = $pdo->prepare("
        SELECT n.*, o.org_name, o.user_id AS org_user_id, c.name AS category_name
        FROM organization_needs n
        JOIN organizations o ON n.org_id = o.id
        JOIN categories c ON n.category_id = c.id
        WHERE n.id = ? AND n.status = 'active' AND o.verification_status = 'approved'
    ");
    $stmtNeed->execute([$preNeedId]);
    $linkedNeed = $stmtNeed->fetch();
    if ($linkedNeed) {
        if ($preCategoryId <= 0) {
            $preCategoryId = (int)$linkedNeed['category_id'];
        }
        $remainingNeeded = max(0, (int)$linkedNeed['quantity_needed'] - (int)$linkedNeed['quantity_fulfilled']);
    }
}

// Sticky form field variables
$title = '';
$categoryId = $preCategoryId;
$condition = 'Good';
$quantity = 1;
$city = $user['city'] ?: 'Cairo';
$location = '';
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
        $city = sanitize($_POST['city'] ?? $user['city'] ?? 'Cairo');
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

        // Fulfillment bounds check
        if ($preNeedId > 0 && $linkedNeed) {
            if ($remainingNeeded <= 0) {
                $errors[] = 'This organization need has already been 100% fulfilled.';
            } elseif ($quantity > $remainingNeeded) {
                $errors[] = "You cannot donate more than the remaining required quantity ({$remainingNeeded} items).";
            }
        }

        if (!empty($errors)) {
            setFlashMessage('danger', implode(' ', $errors));
        } else {
            try {
                $pdo->beginTransaction();

                // If this is contributed directly toward an organization's need, mark as 'matched'
                // so it is kept separate from general Browse Donations listings.
                $initialStatus = ($preNeedId > 0 && $linkedNeed) ? 'matched' : 'available';
                $targetOrgId = ($preNeedId > 0 && $linkedNeed) ? (int)$linkedNeed['org_id'] : 1;

                $stmt = $pdo->prepare("
                    INSERT INTO donations (donor_id, category_id, org_id, title, description, condition_state, quantity, location, city, status, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ");
                $stmt->execute([$donorId, $categoryId, $targetOrgId, $title, $description, $condition, $quantity, $location, $city, $initialStatus]);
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

                // If donated toward a specific need, link via donation_requests and update need progress
                if ($preNeedId > 0 && $linkedNeed) {
                    $pledgedQty = min($quantity, max(1, (int)$linkedNeed['quantity_needed'] - (int)$linkedNeed['quantity_fulfilled']));
                    $stmtReq = $pdo->prepare("
                        INSERT INTO donation_requests (donation_id, need_id, org_id, donor_id, requested_quantity, delivery_type, message, status, created_at)
                        VALUES (?, ?, ?, ?, ?, 'flexible', ?, 'pending', NOW())
                    ");
                    $stmtReq->execute([
                        $donationId,
                        $preNeedId,
                        $linkedNeed['org_id'],
                        $donorId,
                        $pledgedQty,
                        "Donor contributed items directly toward your published need: {$linkedNeed['title']}"
                    ]);

                    // Fulfillment request created with 'pending' status;
                    // Need progress will be updated when the organization reviews and accepts the request.

                    // Notify organization
                    $notifTitle = "New Fulfillment Request for Your Need!";
                    $notifBody = "A donor listed \"{$title}\" ({$quantity} items) specifically toward your need \"{$linkedNeed['title']}\". Please review and accept or decline.";
                    createNotification($pdo, $linkedNeed['org_user_id'], $notifTitle, $notifBody, 'organization/my-requests.php', 'request');
                }

                logActivity($pdo, $donorId, 'Donation Created', "Published donation listing #{$donationId}: {$title}");
                $pdo->commit();

                $successMsg = 'Your donation has been published successfully!';
                if ($linkedNeed) {
                    $successMsg .= " Your contribution was linked to \"{$linkedNeed['title']}\" and {$linkedNeed['org_name']} has been notified.";
                }

                setFlashMessage('success', $successMsg);
                $redirectUrl = $baseUrl . "donation-details.php?id=" . $donationId;
                if (!$linkedNeed) {
                    $redirectUrl .= "&new=1";
                }
                header("Location: " . $redirectUrl);
                exit;
            } catch (Exception $e) {
                $pdo->rollBack();
                setFlashMessage('danger', 'Error publishing donation: ' . $e->getMessage());
            }
        }
    }
}

$pageTitle = 'Add New Donation — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="mb-4">
            <a href="<?= $baseUrl ?>donor/dashboard.php" class="text-muted text-decoration-none small fw-semibold hover-gold d-inline-flex align-items-center gap-1">
                <i class="bi bi-arrow-left"></i> Back to Dashboard
            </a>
        </div>

        <div class="row justify-content-center">
            <div class="col-lg-8">
                <div class="custom-card p-4 p-md-5">
                    <div class="mb-4">
                        <div class="eyebrow mb-1"><span class="gold-rule"></span> GIVE WHAT YOU HAVE</div>
                        <h1 class="display-6 fw-semibold mb-1">List a New Item to Donate</h1>
                        <p class="text-muted small">Fill in the details below to list your item for verified charitable organizations.</p>
                    </div>

                    <?php if ($linkedNeed): ?>
                        <?php 
                            $neededQty = (int)$linkedNeed['quantity_needed'];
                            $fulfilledQty = (int)$linkedNeed['quantity_fulfilled'];
                            $remQty = max(0, $neededQty - $fulfilledQty);
                            $progPct = $neededQty > 0 ? min(100, round(($fulfilledQty / $neededQty) * 100)) : 0;
                        ?>
                        <div class="alert alert-warning border-0 rounded-4 p-3.5 mb-4 shadow-sm">
                            <div class="d-flex align-items-center gap-3 mb-2">
                                <div class="logo-icon-box bg-white text-gold rounded-circle flex-shrink-0 shadow-sm" style="width:44px; height:44px;">
                                    <i class="bi bi-heart-fill fs-5"></i>
                                </div>
                                <div class="flex-grow-1">
                                    <div class="fw-semibold text-dark fs-6">Fulfilling Need: <?= e($linkedNeed['title']) ?></div>
                                    <div class="small text-muted">
                                        Organization: <strong><?= e($linkedNeed['org_name']) ?></strong> &middot; Category: <strong><?= e($linkedNeed['category_name']) ?></strong> &middot; Urgency: <span class="badge bg-gold text-navy-deep"><?= e($linkedNeed['urgency']) ?></span>
                                    </div>
                                </div>
                            </div>
                            <div class="bg-white p-3 rounded-3 border">
                                <div class="d-flex justify-content-between align-items-center small mb-1">
                                    <span class="fw-bold text-navy"><?= $fulfilledQty ?> / <?= $neededQty ?> items fulfilled</span>
                                    <span class="badge bg-light text-dark border fw-semibold"><?= $remQty ?> items remaining</span>
                                </div>
                                <div class="progress" style="height: 8px;">
                                    <div class="progress-bar bg-gold" role="progressbar" style="width: <?= $progPct ?>%;" aria-valuenow="<?= $progPct ?>" aria-valuemin="0" aria-valuemax="100"></div>
                                </div>
                                <?php if ($remQty <= 0): ?>
                                    <div class="text-danger small mt-2 fw-semibold">
                                        <i class="bi bi-check-circle-fill me-1"></i> This need has already reached its fulfillment goal.
                                    </div>
                                <?php else: ?>
                                    <div class="text-muted small mt-1.5" style="font-size:0.75rem;">
                                        You may donate up to <strong><?= $remQty ?></strong> item<?= $remQty > 1 ? 's' : '' ?> toward this need.
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php displayAlerts(); ?>

                    <form method="POST" action="<?= $baseUrl ?>donor/add-donation.php" enctype="multipart/form-data">
                        <?= csrfField() ?>
                        <input type="hidden" name="need_id" value="<?= $preNeedId ?>">

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Item Title *</label>
                            <input type="text" name="title" class="form-control form-control-custom" placeholder="e.g. Winter Coats — Men & Women (Size L/XL)" value="<?= e($title) ?>" required>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Category *</label>
                                <select name="category_id" class="form-select form-select-custom" required>
                                    <option value="">Select a Category</option>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?= $cat['id'] ?>" <?= $categoryId === (int)$cat['id'] ? 'selected' : '' ?>>
                                            <?= e($cat['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Condition *</label>
                                <select name="condition_state" class="form-select form-select-custom" required>
                                    <option value="New" <?= $condition === 'New' ? 'selected' : '' ?>>New (Unopened / Brand New)</option>
                                    <option value="Like New" <?= $condition === 'Like New' ? 'selected' : '' ?>>Like New (Barely used, pristine)</option>
                                    <option value="Good" <?= $condition === 'Good' ? 'selected' : '' ?>>Good (Working, clean, minor wear)</option>
                                    <option value="Used — Fair" <?= $condition === 'Used — Fair' ? 'selected' : '' ?>>Used — Fair (Functional)</option>
                                </select>
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-muted">Available Quantity *</label>
                                <input type="number" name="quantity" class="form-control form-control-custom" min="1" <?= ($linkedNeed && $remQty > 0) ? "max=\"{$remQty}\"" : '' ?> value="<?= (int)$quantity ?>" required>
                                <?php if ($linkedNeed && $remQty > 0): ?>
                                    <div class="form-text small" style="font-size:0.72rem;">Max <?= $remQty ?> item(s) needed</div>
                                <?php endif; ?>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-muted">City / Governorate *</label>
                                <input type="text" name="city" class="form-control form-control-custom" placeholder="Cairo, Alexandria, Giza..." value="<?= e($city) ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-muted">Pickup Location / Area *</label>
                                <input type="text" name="location" class="form-control form-control-custom" placeholder="e.g. Zamalek, Cairo" value="<?= e($location) ?>" required>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Detailed Description *</label>
                            <textarea name="description" class="form-control form-control-custom" rows="4" placeholder="Describe the item, sizes, dimensions, fabric/materials, and readiness for distribution..." required><?= e($description) ?></textarea>
                        </div>

                        <!-- Multi-image Upload -->
                        <div class="mb-4">
                            <label class="form-label small fw-semibold text-muted">Item Photos (Upload Multiple)</label>
                            <input type="file" id="donation-images-input" name="images[]" class="form-control form-control-custom" accept="image/*" multiple>
                            <div class="form-text small" style="font-size:0.75rem;">Clear photos increase request rates from verified charities. First image will be used as primary photo.</div>
                            
                            <!-- Previews Grid -->
                            <div id="image-previews-container" class="row g-2 mt-2"></div>
                        </div>

                        <div class="d-flex justify-content-between align-items-center pt-3 border-top">
                            <a href="<?= $baseUrl ?>donor/dashboard.php" class="btn btn-outline-custom">Cancel</a>
                            <button type="submit" class="btn btn-gold px-4 py-2">
                                Publish Donation Listing <i class="bi bi-arrow-right ms-1"></i>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
