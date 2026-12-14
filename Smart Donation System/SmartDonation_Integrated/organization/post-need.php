<?php
/**
 * Smart Donation - Post a New Need (Organization)
 */

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

// Prevent unverified organizations or non-organizations from posting needs
$org = requireVerifiedOrganization($pdo);
$user = currentUser();
$userId = (int)$user['id'];
$baseUrl = getBaseUrl();
$orgId = (int)$org['id'];

// Strict check: Block rejected organizations from accessing or submitting
if (($org['verification_status'] ?? '') === 'rejected') {
    setFlashMessage('danger', 'Your organization verification was rejected. Organizations with rejected status cannot publish needs.');
    header("Location: " . $baseUrl . "organization/verification-status.php");
    exit;
}
if (($org['verification_status'] ?? '') !== 'approved') {
    setFlashMessage('warning', 'Your organization is pending verification review. You cannot publish needs until your organization is verified.');
    header("Location: " . $baseUrl . "organization/verification-status.php");
    exit;
}

$categories = $pdo->query("SELECT * FROM categories WHERE is_active = 1 ORDER BY name ASC")->fetchAll();

// Default values for form fields (sticky)
$title = '';
$categoryId = 0;
$urgency = 'High';
$quantityNeeded = 10;
$city = $org['city'] ?? 'Cairo';
$location = '';
$deadline = '';
$description = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed (CSRF). Please try again.');
    } else {
        $title = sanitize($_POST['title'] ?? '');
        $categoryId = (int)($_POST['category_id'] ?? 0);
        $urgency = sanitize($_POST['urgency'] ?? 'High');
        if (!in_array($urgency, ['Critical', 'High', 'Moderate'])) {
            $urgency = 'High';
        }
        $quantityNeeded = max(1, (int)($_POST['quantity_needed'] ?? 1));
        $city = sanitize($_POST['city'] ?? $org['city'] ?? 'Cairo');
        $location = sanitize($_POST['location'] ?? $city);
        $deadlineInput = !empty($_POST['deadline']) ? sanitize($_POST['deadline']) : null;
        $description = sanitize($_POST['description'] ?? '');

        // Validation checks
        $errors = [];
        if (empty($title)) {
            $errors[] = 'Please provide a clear title for your need.';
        }
        if ($categoryId <= 0) {
            $errors[] = 'Please select a relevant category.';
        }
        if ($quantityNeeded < 1) {
            $errors[] = 'Quantity needed must be at least 1.';
        }
        if (empty($location)) {
            $errors[] = 'Please specify a target facility or location.';
        }
        if (empty($description)) {
            $errors[] = 'Please provide a detailed description explaining how this need serves the community.';
        }

        $validDeadline = null;
        if (!empty($deadlineInput)) {
            $deadlineTs = strtotime($deadlineInput);
            if (!$deadlineTs || $deadlineTs < strtotime(date('Y-m-d'))) {
                $errors[] = 'The deadline date cannot be in the past.';
            } else {
                $validDeadline = date('Y-m-d', $deadlineTs);
                $deadline = $validDeadline;
            }
        }

        if (!empty($errors)) {
            setFlashMessage('danger', implode(' ', $errors));
        } else {
            // Re-validate verification status immediately before database insert
            $stmtRecheck = $pdo->prepare("SELECT verification_status FROM organizations WHERE id = ?");
            $stmtRecheck->execute([$orgId]);
            $currentVerStatus = $stmtRecheck->fetchColumn();

            if ($currentVerStatus === 'rejected') {
                setFlashMessage('danger', 'Your organization verification was rejected. Organizations with rejected status cannot publish needs.');
                header("Location: " . $baseUrl . "organization/verification-status.php");
                exit;
            }
            if ($currentVerStatus !== 'approved') {
                setFlashMessage('warning', 'Your organization is not approved to publish needs.');
                header("Location: " . $baseUrl . "organization/verification-status.php");
                exit;
            }

            try {
                $stmt = $pdo->prepare("
                    INSERT INTO organization_needs (org_id, category_id, title, description, urgency, quantity_needed, quantity_fulfilled, location, city, deadline, status, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 'active', NOW())
                ");
                $stmt->execute([$orgId, $categoryId, $title, $description, $urgency, $quantityNeeded, $location, $city, $validDeadline]);
                $needId = (int)$pdo->lastInsertId();

                logActivity($pdo, $userId, 'Need Created', "Posted organizational need #{$needId}: {$title}");

                setFlashMessage('success', 'Your need has been published to the Needs Board successfully!');
                header("Location: " . $baseUrl . "organization/manage-needs.php?matched_need_id=" . $needId);
                exit;
            } catch (Exception $e) {
                setFlashMessage('danger', 'Error publishing need: ' . $e->getMessage());
            }
        }
    }
}

$pageTitle = 'Post a New Need — SmartDonation';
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
                        <div class="eyebrow mb-1"><span class="gold-rule"></span> COMMUNITY SUPPORT</div>
                        <h1 class="display-6 fw-semibold mb-1">Post a New Organizational Need</h1>
                        <p class="text-muted small">Let donors know what items the families and community members you serve require right now.</p>
                    </div>

                    <?php displayAlerts(); ?>

                    <form method="POST" action="<?= $baseUrl ?>organization/post-need.php">
                        <?= csrfField() ?>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Need Title *</label>
                            <input type="text" name="title" class="form-control form-control-custom" placeholder="e.g. Winter blankets for 200 displaced families" value="<?= e($title) ?>" required>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Category *</label>
                                <select name="category_id" class="form-select form-select-custom" required>
                                    <option value="">Select Category</option>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?= $cat['id'] ?>" <?= $categoryId === (int)$cat['id'] ? 'selected' : '' ?>><?= e($cat['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold text-muted">Urgency Level *</label>
                                <select name="urgency" class="form-select form-select-custom" required>
                                    <option value="Critical" <?= $urgency === 'Critical' ? 'selected' : '' ?>>Critical (Immediate Relief / Emergency)</option>
                                    <option value="High" <?= $urgency === 'High' ? 'selected' : '' ?>>High (Needed Within 2-3 Weeks)</option>
                                    <option value="Moderate" <?= $urgency === 'Moderate' ? 'selected' : '' ?>>Moderate (Standard Ongoing Drive)</option>
                                </select>
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-muted">Quantity Needed *</label>
                                <input type="number" name="quantity_needed" class="form-control form-control-custom" min="1" value="<?= (int)$quantityNeeded ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-muted">City / Governorate *</label>
                                <input type="text" name="city" class="form-control form-control-custom" value="<?= e($city) ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold text-muted">Target Location / Facility *</label>
                                <input type="text" name="location" class="form-control form-control-custom" placeholder="e.g. Old Cairo Distribution Center" value="<?= e($location) ?>" required>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Deadline Date (Optional)</label>
                            <input type="date" name="deadline" class="form-control form-control-custom" min="<?= date('Y-m-d') ?>" value="<?= e($deadline) ?>">
                        </div>

                        <div class="mb-4">
                            <label class="form-label small fw-semibold text-muted">Detailed Description of Need *</label>
                            <textarea name="description" class="form-control form-control-custom" rows="4" placeholder="Explain the beneficiaries, purpose, item specifications, and how the community can contribute..." required><?= e($description) ?></textarea>
                        </div>

                        <div class="d-flex justify-content-between align-items-center pt-3 border-top">
                            <a href="<?= $baseUrl ?>organization/dashboard.php" class="btn btn-outline-custom">Cancel</a>
                            <button type="submit" class="btn btn-gold px-4 py-2">
                                Publish to Needs Board <i class="bi bi-arrow-right ms-1"></i>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
