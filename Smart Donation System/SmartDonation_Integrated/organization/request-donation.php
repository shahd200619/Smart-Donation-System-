<?php
/**
 * Smart Donation - Organization: Request a Donor's Item
 *
 * Workflow:
 *  1. Donor lists a donation item.
 *  2. Organization browses available donation items.
 *  3. Organization clicks "Request Donation" on a specific Donor item.
 *  4. This page handles the submission, creating a donation_requests record
 *     linked to: org, donor, donation, date, status.
 *  5. The Donor receives a notification that an organization requested their item.
 *
 * Security:
 *  - Only authenticated, logged-in Organizations may access this page.
 *  - CSRF token verified on every POST.
 *  - Prepared statements used throughout.
 *  - Duplicate active requests are prevented.
 *  - Donation availability is verified.
 *  - Only the Donor who owns the item is notified.
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

// Only verified and approved organizations may access or submit donation requests
$org = requireVerifiedOrganization($pdo);

$user    = currentUser();
$userId  = (int)$user['id'];
$baseUrl = getBaseUrl();
$orgId   = (int)$org['id'];

// ── Handle POST submission ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed (CSRF). Please try again.');
        header("Location: " . $baseUrl . "organization/browse-donations.php");
        exit;
    }

    $donationId   = (int)($_POST['donation_id'] ?? 0);
    $rawQty       = (int)($_POST['quantity'] ?? 0);
    $deliveryType = in_array($_POST['delivery_type'] ?? '', ['pickup', 'delivery', 'flexible'])
                    ? $_POST['delivery_type'] : 'flexible';
    $message      = sanitize($_POST['message'] ?? '');

    if ($donationId <= 0) {
        setFlashMessage('danger', 'Invalid donation item specified.');
        header("Location: " . $baseUrl . "organization/browse-donations.php");
        exit;
    }

    // Fetch and verify the donation exists and is available
    $stmtDon = $pdo->prepare("
        SELECT d.*, u.id AS donor_user_id, u.name AS donor_name
        FROM donations d
        JOIN users u ON d.donor_id = u.id
        WHERE d.id = ? AND d.status = 'available' AND d.quantity > 0
    ");
    $stmtDon->execute([$donationId]);
    $donation = $stmtDon->fetch();

    if (!$donation) {
        setFlashMessage('warning', 'This donation item is no longer available for requests.');
        header("Location: " . $baseUrl . "organization/browse-donations.php");
        exit;
    }

    // Server-side quantity validation: must be a valid positive integer and not exceed available quantity
    if ($rawQty <= 0) {
        setFlashMessage('danger', 'Requested quantity must be at least 1.');
        header("Location: " . $baseUrl . "organization/request-donation.php?id=" . $donationId);
        exit;
    }

    $availableQty = (int)$donation['quantity'];
    if ($rawQty > $availableQty) {
        setFlashMessage('danger', "Requested quantity cannot exceed currently available quantity ({$availableQty}).");
        header("Location: " . $baseUrl . "organization/request-donation.php?id=" . $donationId);
        exit;
    }
    $reqQty = $rawQty;

    $donorUserId = (int)$donation['donor_user_id'];
    $donorId     = (int)$donation['donor_id'];

    // Prevent duplicate active requests from the same organization for the same item
    $stmtDup = $pdo->prepare("
        SELECT id FROM donation_requests
        WHERE donation_id = ? AND org_id = ? AND status IN ('pending', 'accepted', 'in_transit')
    ");
    $stmtDup->execute([$donationId, $orgId]);
    if ($stmtDup->fetch()) {
        setFlashMessage('warning', 'Your organization already has an active request for this donation item.');
        header("Location: " . $baseUrl . "organization/browse-donations.php");
        exit;
    }

    $finalMessage = !empty($message)
        ? $message
        : "Organization \"{$org['org_name']}\" is requesting {$reqQty} item(s) of \"{$donation['title']}\".";

    try {
        $pdo->beginTransaction();

        // Insert request — org_id = requesting org, donor_id = donor who owns the item
        $stmtReq = $pdo->prepare("
            INSERT INTO donation_requests
                (donation_id, need_id, org_id, donor_id, requested_quantity, delivery_type, message, status, created_at)
            VALUES (?, NULL, ?, ?, ?, ?, ?, 'pending', NOW())
        ");
        $stmtReq->execute([
            $donationId,
            $orgId,
            $donorId,
            $reqQty,
            $deliveryType,
            $finalMessage,
        ]);

        // Notify the Donor that an Organization has requested their item
        createNotification(
            $pdo,
            $donorUserId,
            'New Donation Request Received',
            "\"{$org['org_name']}\" has requested {$reqQty} item(s) of your donation \"{$donation['title']}\". Visit Incoming Requests to view and manage it.",
            'donor/requests.php',
            'request'
        );

        logActivity($pdo, $userId, 'Donation Requested', "Org {$org['org_name']} requested {$reqQty}x donation #{$donationId}: {$donation['title']}");

        $pdo->commit();
        setFlashMessage('success', "Your request for \"{$donation['title']}\" has been submitted successfully! The donor has been notified and will review your request.");
    } catch (Exception $e) {
        $pdo->rollBack();
        setFlashMessage('danger', 'Failed to submit donation request: ' . $e->getMessage());
    }

    header("Location: " . $baseUrl . "organization/my-requests.php");
    exit;
}

// ── GET: Show the request form for a specific donation ───────────────────────
$donationId = (int)($_GET['id'] ?? 0);
if ($donationId <= 0) {
    setFlashMessage('danger', 'No donation item specified.');
    header("Location: " . $baseUrl . "organization/browse-donations.php");
    exit;
}

$stmtDon = $pdo->prepare("
    SELECT d.*, c.name AS category_name,
           u.id AS donor_user_id, u.name AS donor_name, u.avatar AS donor_avatar,
           di.image_path AS primary_image
    FROM donations d
    JOIN categories c ON d.category_id = c.id
    JOIN users u ON d.donor_id = u.id
    LEFT JOIN donation_images di ON d.id = di.donation_id AND di.is_primary = 1
    WHERE d.id = ? AND d.status = 'available' AND d.quantity > 0
");
$stmtDon->execute([$donationId]);
$donation = $stmtDon->fetch();

if (!$donation) {
    setFlashMessage('warning', 'This donation item is no longer available.');
    header("Location: " . $baseUrl . "organization/browse-donations.php");
    exit;
}

// Check if org already has an active request
$stmtDup = $pdo->prepare("
    SELECT id, status FROM donation_requests
    WHERE donation_id = ? AND org_id = ? AND status IN ('pending', 'accepted', 'in_transit')
");
$stmtDup->execute([$donationId, $orgId]);
$existingRequest = $stmtDup->fetch();

$imgSrc = !empty($donation['primary_image'])
    ? $baseUrl . $donation['primary_image']
    : $baseUrl . 'assets/images/categories/' . strtolower(str_replace(' ', '', $donation['category_name'])) . '.jpg';

$pageTitle = 'Request Donation — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="mb-4">
            <a href="<?= $baseUrl ?>organization/browse-donations.php" class="text-muted text-decoration-none small fw-semibold hover-gold d-inline-flex align-items-center gap-1">
                <i class="bi bi-arrow-left"></i> Back to Browse Donations
            </a>
        </div>

        <?php displayAlerts(); ?>

        <div class="row justify-content-center">
            <div class="col-lg-7">
                <div class="custom-card p-4 p-md-5">
                    <div class="mb-4">
                        <div class="eyebrow mb-1"><span class="gold-rule"></span> REQUEST DONATION ITEM</div>
                        <h1 class="display-6 fw-semibold mb-1">Request This Donation</h1>
                        <p class="text-muted small">Submit a request to the Donor for this item. The Donor will be notified and can view your request.</p>
                    </div>

                    <!-- Donation Summary Card -->
                    <div class="d-flex align-items-center gap-3 p-3 bg-parchment rounded-3 mb-4">
                        <img src="<?= $imgSrc ?>" alt="<?= e($donation['title']) ?>" class="rounded-3 object-fit-cover flex-shrink-0" width="70" height="70">
                        <div>
                            <div class="fw-semibold text-dark"><?= e($donation['title']) ?></div>
                            <div class="small text-muted">
                                <?= e($donation['category_name']) ?> &middot;
                                <?= e($donation['condition_state']) ?> &middot;
                                Qty <?= (int)$donation['quantity'] ?> available
                            </div>
                            <div class="small text-muted">
                                <i class="bi bi-geo-alt text-gold"></i> <?= e($donation['location']) ?>, <?= e($donation['city']) ?>
                            </div>
                            <div class="small text-muted mt-1">
                                <i class="bi bi-person text-gold"></i> Donor: <strong><?= e($donation['donor_name']) ?></strong>
                            </div>
                        </div>
                    </div>

                    <?php if ($existingRequest): ?>
                        <div class="alert alert-warning d-flex align-items-center gap-2 mb-4">
                            <i class="bi bi-exclamation-triangle-fill"></i>
                            <div>
                                Your organization already has an active request for this item
                                (Status: <strong><?= ucfirst(str_replace('_', ' ', e($existingRequest['status']))) ?></strong>).
                                <a href="<?= $baseUrl ?>organization/my-requests.php" class="alert-link ms-1">View your requests →</a>
                            </div>
                        </div>
                    <?php else: ?>
                        <form method="POST" action="<?= $baseUrl ?>organization/request-donation.php">
                            <?= csrfField() ?>
                            <input type="hidden" name="donation_id" value="<?= $donationId ?>">

                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold text-muted">Quantity Needed * (Max <?= (int)$donation['quantity'] ?>)</label>
                                    <input type="number" name="quantity" class="form-control form-control-custom"
                                           min="1" max="<?= (int)$donation['quantity'] ?>" value="1" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold text-muted">Pickup / Delivery Preference</label>
                                    <select name="delivery_type" class="form-select form-select-custom">
                                        <option value="pickup">We will pick it up</option>
                                        <option value="delivery">Please deliver to our address</option>
                                        <option value="flexible" selected>Flexible / Coordinate with donor</option>
                                    </select>
                                </div>
                            </div>

                            <div class="mb-4">
                                <label class="form-label small fw-semibold text-muted">Message to Donor (Optional)</label>
                                <textarea name="message" class="form-control form-control-custom" rows="4"
                                          placeholder="Describe your organization's need, the beneficiaries who will receive this item, pickup availability, or any special arrangements..."></textarea>
                            </div>

                            <div class="d-flex justify-content-between align-items-center pt-3 border-top">
                                <a href="<?= $baseUrl ?>organization/browse-donations.php" class="btn btn-outline-custom">Cancel</a>
                                <button type="submit" class="btn btn-gold px-4 py-2 fw-semibold">
                                    <i class="bi bi-send me-1"></i> Submit Request to Donor
                                </button>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
