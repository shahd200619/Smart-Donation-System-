<?php
/**
 * Smart Donation - Donation Details Page
 * Matching Lovable Design Reference Exactly
 */

require_once __DIR__ . '/config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/matching_client.php';

$baseUrl = getBaseUrl();
$user = currentUser();

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    header("Location: " . $baseUrl . "donations.php");
    exit;
}

// Fetch donation details along with owning organization and donor info
$stmt = $pdo->prepare("
    SELECT d.*, c.name AS category_name, c.slug AS category_slug, 
           u.id AS donor_user_id, u.name AS donor_name, u.avatar AS donor_avatar, u.rating AS donor_rating, u.city AS donor_city, u.phone AS donor_phone, u.address AS donor_address,
           o.id AS org_id, o.org_name, o.city AS org_city, o.user_id AS org_user_id,
           (SELECT COUNT(*) FROM donations WHERE donor_id = u.id AND status != 'cancelled') AS donor_total_donations,
           (SELECT COUNT(*) FROM donation_requests WHERE donation_id = d.id AND status IN ('accepted', 'in_transit')) AS active_commitments
    FROM donations d
    JOIN categories c ON d.category_id = c.id
    JOIN users u ON d.donor_id = u.id
    LEFT JOIN organizations o ON d.org_id = o.id
    WHERE d.id = ?
");
$stmt->execute([$id]);
$donation = $stmt->fetch();

if (!$donation) {
    setFlashMessage('danger', 'Donation not found or no longer available.');
    header("Location: " . $baseUrl . "donations.php");
    exit;
}

// Increment view count
$pdo->prepare("UPDATE donations SET views_count = views_count + 1 WHERE id = ?")->execute([$id]);

// Fetch all images for this donation
$stmtImg = $pdo->prepare("SELECT * FROM donation_images WHERE donation_id = ? ORDER BY is_primary DESC, id ASC");
$stmtImg->execute([$id]);
$images = $stmtImg->fetchAll();

$primaryImg = !empty($images) ? $baseUrl . $images[0]['image_path'] : $baseUrl . 'assets/images/categories/' . strtolower(str_replace(' ', '', $donation['category_name'])) . '.jpg';

// Check if currently authenticated user is the donor who owns this donation
$isOwnerDonor = ($user && $user['role'] === 'donor' && (int)$donation['donor_id'] === (int)$user['id']);

// Fetch semantic matches from Python API for the owning donor when donation is available
$semanticMatchesResult = null;
if ($isOwnerDonor && $donation['status'] === 'available' && (int)$donation['quantity'] > 0) {
    $semanticMatchesResult = fetchDonationMatches($id, 6);
}

// Check if currently authenticated donor has already submitted a request for this donation
$donorHasRequested = false;
$existingDonorRequest = null;
if ($user && $user['role'] === 'donor' && !$isOwnerDonor) {
    $stmtCheckReq = $pdo->prepare("
        SELECT id, status, requested_quantity, delivery_type, created_at 
        FROM donation_requests 
        WHERE donation_id = ? AND donor_id = ?
        ORDER BY id DESC LIMIT 1
    ");
    $stmtCheckReq->execute([$id, $user['id']]);
    $existingDonorRequest = $stmtCheckReq->fetch();
    if ($existingDonorRequest && in_array($existingDonorRequest['status'], ['pending', 'accepted', 'in_transit', 'delivered'])) {
        $donorHasRequested = true;
    }
}

// Handle Donation Request Submission - BEFORE ANY HTML OUTPUT
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'request_donation') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed (CSRF). Please try again.');
        header("Location: " . $baseUrl . "donation-details.php?id=" . $id);
        exit;
    }

    if (!$user) {
        setFlashMessage('warning', 'Please sign in to request this donation.');
        header("Location: " . $baseUrl . "login.php?redirect=" . urlencode('donation-details.php?id=' . $id));
        exit;
    }

    if ($user['role'] !== 'donor') {
        setFlashMessage('danger', 'Only registered individual donors can request items.');
        header("Location: " . $baseUrl . "donation-details.php?id=" . $id);
        exit;
    }

    if ((int)$donation['donor_id'] === (int)$user['id']) {
        setFlashMessage('danger', 'You cannot request your own donation item.');
        header("Location: " . $baseUrl . "donation-details.php?id=" . $id);
        exit;
    }

    if ($donation['status'] !== 'available') {
        setFlashMessage('warning', 'This donation is currently not available for new requests.');
        header("Location: " . $baseUrl . "donation-details.php?id=" . $id);
        exit;
    }

    // Check duplicate active request
    $stmtDup = $pdo->prepare("
        SELECT id, status FROM donation_requests 
        WHERE donation_id = ? AND donor_id = ? AND status IN ('pending', 'accepted', 'in_transit')
    ");
    $stmtDup->execute([$id, $user['id']]);
    $existingActive = $stmtDup->fetch();
    if ($existingActive) {
        setFlashMessage('warning', 'You have already submitted an active request for this donation (Status: ' . ucfirst(e($existingActive['status'])) . ').');
        header("Location: " . $baseUrl . "donation-details.php?id=" . $id);
        exit;
    }

    $reqQuantity = max(1, min((int)$donation['quantity'], (int)($_POST['quantity'] ?? 1)));
    $deliveryType = in_array($_POST['delivery_type'] ?? '', ['pickup', 'delivery', 'flexible']) ? $_POST['delivery_type'] : 'flexible';
    $notes = sanitize($_POST['notes'] ?? '');

    // Resolve owning organization
    $targetOrgId = !empty($donation['org_id']) ? (int)$donation['org_id'] : 1;
    $orgUserId = !empty($donation['org_user_id']) ? (int)$donation['org_user_id'] : (int)$pdo->query("SELECT user_id FROM organizations WHERE id = {$targetOrgId}")->fetchColumn();

    try {
        $pdo->beginTransaction();

        $message = !empty($notes) ? $notes : "Donation request submitted by {$user['name']}.";

        $stmtReq = $pdo->prepare("
            INSERT INTO donation_requests (donation_id, need_id, org_id, donor_id, requested_quantity, delivery_type, message, status, created_at)
            VALUES (?, NULL, ?, ?, ?, ?, ?, 'pending', NOW())
        ");
        $stmtReq->execute([$id, $targetOrgId, $user['id'], $reqQuantity, $deliveryType, $message]);
        $requestId = $pdo->lastInsertId();

        // Notify the organization that owns the donation
        $orgName = $donation['org_name'] ?? 'Organization';
        createNotification(
            $pdo, 
            $orgUserId, 
            "New Donation Request", 
            "{$user['name']} submitted a request for {$reqQuantity} item(s) of \"{$donation['title']}\".", 
            'organization/my-requests.php', 
            'request'
        );

        logActivity($pdo, $user['id'], 'Donation Request', "Requested {$reqQuantity} items of donation #{$id}");

        $pdo->commit();
        setFlashMessage('success', 'Your donation request has been submitted successfully! The organization (' . e($orgName) . ') will review your request.');
        header("Location: " . $baseUrl . "donation-details.php?id=" . $id);
        exit;
    } catch (Exception $e) {
        $pdo->rollBack();
        setFlashMessage('danger', 'Failed to submit donation request: ' . $e->getMessage());
        header("Location: " . $baseUrl . "donation-details.php?id=" . $id);
        exit;
    }
}

$pageTitle = e($donation['title']) . ' — SmartDonation';
require_once __DIR__ . '/includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <!-- Breadcrumb / Back Link -->
        <div class="mb-4">
            <?php if ($user && $user['role'] === 'organization'): ?>
                <a href="<?= $baseUrl ?>organization/browse-donations.php" class="text-muted text-decoration-none small fw-semibold hover-gold d-inline-flex align-items-center gap-1">
                    <i class="bi bi-arrow-left"></i> Back to Browse Donations
                </a>
            <?php elseif ($user && $user['role'] === 'donor'): ?>
                <a href="<?= $baseUrl ?>donor/dashboard.php" class="text-muted text-decoration-none small fw-semibold hover-gold d-inline-flex align-items-center gap-1">
                    <i class="bi bi-arrow-left"></i> Back to Dashboard
                </a>
            <?php else: ?>
                <a href="<?= $baseUrl ?>donations.php" class="text-muted text-decoration-none small fw-semibold hover-gold d-inline-flex align-items-center gap-1">
                    <i class="bi bi-arrow-left"></i> Back to all donations
                </a>
            <?php endif; ?>
        </div>

        <?php displayAlerts(); ?>

        <div class="row g-4 g-lg-5">
            <!-- Left Column: Image Gallery, Title & Details -->
            <div class="col-lg-8">
                <!-- Main Image Preview with Rounded Radius -->
                <div class="position-relative overflow-hidden rounded-4 shadow-sm mb-4 bg-light" style="max-height: 480px;">
                    <img id="mainGalleryImg" src="<?= $primaryImg ?>" alt="<?= e($donation['title']) ?>" class="w-100 object-fit-cover" style="height: 440px;">
                    <div class="position-absolute top-0 start-0 p-3 d-flex gap-2">
                        <span class="badge-custom badge-navy"><?= e($donation['category_name']) ?></span>
                        <span class="badge-custom <?= $donation['status'] === 'available' ? 'badge-success' : 'badge-gold' ?>">
                            <?= ucfirst(e($donation['status'])) ?>
                        </span>
                    </div>
                </div>

                <!-- Thumbnails Gallery if multiple images -->
                <?php if (count($images) > 1): ?>
                    <div class="d-flex gap-2 mb-4 overflow-auto pb-2">
                        <?php foreach ($images as $idx => $img): ?>
                            <img src="<?= $baseUrl . $img['image_path'] ?>" 
                                 class="rounded-3 border border-2 <?= $idx === 0 ? 'border-warning' : 'border-light' ?> object-fit-cover cursor-pointer" 
                                 style="width: 80px; height: 80px;" 
                                 onclick="document.getElementById('mainGalleryImg').src = this.src; document.querySelectorAll('.cursor-pointer').forEach(el => el.classList.replace('border-warning', 'border-light')); this.classList.replace('border-light', 'border-warning');">
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <!-- Item Header & Metadata -->
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
                    <div>
                        <h1 class="display-6 fw-semibold mb-1"><?= e($donation['title']) ?></h1>
                        <div class="text-muted small d-flex align-items-center gap-2">
                            <span><i class="bi bi-geo-alt text-gold"></i> <?= e($donation['location']) ?>, <?= e($donation['city']) ?></span>
                            <span>•</span>
                            <span><i class="bi bi-eye"></i> <?= $donation['views_count'] ?> views</span>
                        </div>
                    </div>
                    <div>
                        <span class="badge-custom badge-gold fs-6 px-3 py-2">
                            <?= e($donation['quantity']) ?> available
                        </span>
                    </div>
                </div>

                <!-- Item Description -->
                <div class="mb-5">
                    <h3 class="h5 fw-semibold mb-2">About this donation</h3>
                    <p class="text-muted leading-relaxed" style="white-space: pre-line;">
                        <?= e($donation['description']) ?>
                    </p>
                </div>

                <!-- Specification Grid (4 cards exactly like design reference) -->
                <div class="row g-3 mb-5">
                    <div class="col-sm-6">
                        <div class="custom-card p-3 d-flex align-items-center gap-3">
                            <div class="logo-icon-box bg-parchment text-gold" style="width:40px; height:40px;">
                                <i class="bi bi-tag"></i>
                            </div>
                            <div>
                                <div class="text-muted small" style="font-size:0.75rem;">Category</div>
                                <div class="fw-semibold text-dark"><?= e($donation['category_name']) ?></div>
                            </div>
                        </div>
                    </div>
                    <div class="col-sm-6">
                        <div class="custom-card p-3 d-flex align-items-center gap-3">
                            <div class="logo-icon-box bg-parchment text-gold" style="width:40px; height:40px;">
                                <i class="bi bi-patch-check"></i>
                            </div>
                            <div>
                                <div class="text-muted small" style="font-size:0.75rem;">Condition</div>
                                <div class="fw-semibold text-dark"><?= e($donation['condition_state']) ?></div>
                            </div>
                        </div>
                    </div>
                    <div class="col-sm-6">
                        <div class="custom-card p-3 d-flex align-items-center gap-3">
                            <div class="logo-icon-box bg-parchment text-gold" style="width:40px; height:40px;">
                                <i class="bi bi-geo-alt"></i>
                            </div>
                            <div>
                                <div class="text-muted small" style="font-size:0.75rem;">Pickup location</div>
                                <div class="fw-semibold text-dark"><?= e($donation['location']) ?></div>
                            </div>
                        </div>
                    </div>
                    <div class="col-sm-6">
                        <div class="custom-card p-3 d-flex align-items-center gap-3">
                            <div class="logo-icon-box bg-parchment text-gold" style="width:40px; height:40px;">
                                <i class="bi bi-calendar3"></i>
                            </div>
                            <div>
                                <div class="text-muted small" style="font-size:0.75rem;">Listed</div>
                                <div class="fw-semibold text-dark"><?= timeAgo($donation['created_at']) ?></div>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if ($isOwnerDonor && $donation['status'] === 'available' && (int)$donation['quantity'] > 0): ?>
                    <div class="custom-card p-4 mb-5 border-0 shadow-sm" id="semantic-matches-section">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 pb-2 border-bottom">
                            <div>
                                <div class="eyebrow mb-1"><span class="gold-rule"></span> SEMANTIC MATCHING</div>
                                <h3 class="h5 fw-semibold mb-0">Recommended Organizational Needs</h3>
                            </div>
                            <?php if (!empty($semanticMatchesResult['available']) && !empty($semanticMatchesResult['data']['swrl_rule_executed'])): ?>
                                <span class="badge bg-parchment text-navy border px-2.5 py-1 rounded-pill" style="font-size:0.72rem;">
                                    <i class="bi bi-diagram-3 text-gold me-1"></i>OWL/SWRL Reasoner Active
                                </span>
                            <?php endif; ?>
                        </div>

                        <?php if (isset($_GET['new']) && $_GET['new'] === '1'): ?>
                            <div class="alert alert-success border-0 rounded-3 py-2 px-3 small mb-3">
                                <i class="bi bi-stars me-1"></i> Your donation is live! Below are compatible active needs identified using the SmartDonation ontology.
                            </div>
                        <?php endif; ?>

                        <?php if (empty($semanticMatchesResult) || !$semanticMatchesResult['available']): ?>
                            <div class="p-3 bg-light rounded-3 text-muted small">
                                <i class="bi bi-info-circle me-1 text-gold"></i>
                                Semantic matching suggestions are currently unavailable. Your donation listing is saved and verified organizations can still browse and request it normally.
                            </div>
                        <?php elseif (empty($semanticMatchesResult['data']['matches'])): ?>
                            <div class="p-3 bg-light rounded-3 text-muted small">
                                <i class="bi bi-search me-1 text-gold"></i>
                                No active organizational needs currently match this item's category and availability.
                            </div>
                        <?php else: ?>
                            <div class="d-flex flex-column gap-3">
                                <?php foreach ($semanticMatchesResult['data']['matches'] as $m): ?>
                                    <?php
                                        $qtyCompat = $m['quantity_compatibility'] ?? [];
                                        $cityMatch = $m['city_match'] ?? [];
                                        $catMatch  = $m['category_match'] ?? [];
                                        $urgInfo   = $m['urgency'] ?? [];
                                        $urgLabel  = $urgInfo['ontology_urgency_label'] ?? ($urgInfo['raw_urgency'] ?? 'Moderate');
                                        $urgBadge  = 'badge-warning';
                                        if ($urgLabel === 'Critical') $urgBadge = 'badge-urgent';
                                        elseif ($urgLabel === 'Moderate') $urgBadge = 'badge-neutral';
                                    ?>
                                    <div class="p-3 rounded-3 border bg-white shadow-xs">
                                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                                            <div>
                                                <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                                    <a href="<?= $baseUrl ?>organization-details.php?id=<?= (int)$m['org_id'] ?>" class="fw-bold text-dark text-decoration-none hover-gold">
                                                        <?= e($m['need_title']) ?>
                                                    </a>
                                                    <span class="badge-custom <?= $urgBadge ?>" style="font-size:0.68rem;">
                                                        <?= e($urgLabel) ?> urgency
                                                    </span>
                                                </div>
                                                <div class="small text-muted">
                                                    <i class="bi bi-building text-gold me-1"></i><?= e($m['org_name'] ?? 'Verified Organization') ?>
                                                    <?php if (!empty($m['need_location']) || !empty($cityMatch['need_city'])): ?>
                                                        · <i class="bi bi-geo-alt me-1"></i><?= e($m['need_location'] ?: $cityMatch['need_city']) ?>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <div class="d-flex flex-wrap align-items-center gap-1.5">
                                                <?php if (!empty($m['swrl_inferred'])): ?>
                                                    <span class="badge bg-success-subtle text-success border border-success border-opacity-25 rounded-pill px-2 py-1" style="font-size:0.7rem;" title="Inferred by original SWRL rule DonationNeedMatchingRule">
                                                        <i class="bi bi-check-circle-fill me-1"></i>SWRL Matched
                                                    </span>
                                                <?php else: ?>
                                                    <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 rounded-pill px-2 py-1" style="font-size:0.7rem;">
                                                        <i class="bi bi-diagram-2 me-1"></i>Semantic Match
                                                    </span>
                                                <?php endif; ?>
                                                <span class="badge bg-gold text-dark rounded-pill px-2 py-1 fw-semibold" style="font-size:0.7rem;">
                                                    Score <?= number_format((float)($m['match_score'] ?? 0), 0) ?>%
                                                </span>
                                            </div>
                                        </div>

                                        <div class="d-flex flex-wrap gap-2 small mb-2">
                                            <span class="badge bg-light text-dark border" style="font-size:0.7rem;">
                                                Category: <?= e($catMatch['need_category_name'] ?? $donation['category_name']) ?>
                                            </span>
                                            <span class="badge bg-light text-dark border" style="font-size:0.7rem;">
                                                City: <?= $cityMatch['match_type'] === 'exact_city' ? 'Exact Match' : ($cityMatch['match_type'] === 'missing_location' ? 'Missing Location' : 'Different City') ?>
                                            </span>
                                            <span class="badge bg-light text-dark border" style="font-size:0.7rem;">
                                                Remaining: <?= (int)($qtyCompat['remaining_need'] ?? 0) ?> / <?= (int)($qtyCompat['need_quantity_needed'] ?? 0) ?> (<?= e(ucfirst($qtyCompat['fulfillment_mode'] ?? 'partial')) ?>)
                                            </span>
                                        </div>

                                        <p class="small text-muted mb-2"><?= e($m['explanation'] ?? '') ?></p>

                                        <?php if (!empty($m['score_breakdown']) && is_array($m['score_breakdown'])): ?>
                                            <?php $sb = $m['score_breakdown']; ?>
                                            <div class="d-flex flex-wrap gap-1.5 small text-muted mb-2.5" style="font-size:0.7rem;">
                                                <span class="badge bg-light text-secondary border">Cat <?= (float)$sb['category_score'] ?>/<?= (float)$sb['category_max'] ?></span>
                                                <span class="badge bg-light text-secondary border">Title <?= (float)$sb['title_similarity_score'] ?>/<?= (float)$sb['title_similarity_max'] ?></span>
                                                <span class="badge bg-light text-secondary border">Desc <?= (float)$sb['description_similarity_score'] ?>/<?= (float)$sb['description_similarity_max'] ?></span>
                                                <span class="badge bg-light text-secondary border">City <?= (float)$sb['location_score'] ?>/<?= (float)$sb['location_max'] ?></span>
                                                <span class="badge bg-light text-secondary border">Qty <?= (float)$sb['quantity_score'] ?>/<?= (float)$sb['quantity_max'] ?></span>
                                                <span class="badge bg-light text-secondary border">Cond <?= (float)$sb['condition_score'] ?>/<?= (float)$sb['condition_max'] ?></span>
                                                <span class="badge bg-light text-secondary border">Urg <?= (float)$sb['urgency_score'] ?>/<?= (float)$sb['urgency_max'] ?></span>
                                            </div>
                                        <?php endif; ?>

                                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-2 border-top border-light">
                                            <a href="<?= $baseUrl ?>organization-details.php?id=<?= (int)$m['org_id'] ?>" class="small text-muted text-decoration-none hover-gold">
                                                View Organization Profile →
                                            </a>
                                            <button type="button"
                                                    class="btn btn-navy btn-sm rounded-pill px-3 btn-open-fulfill-modal"
                                                    data-need-id="<?= (int)$m['need_id'] ?>"
                                                    data-org-name="<?= htmlspecialchars($m['org_name'] ?? 'Organization', ENT_QUOTES, 'UTF-8') ?>"
                                                    data-need-title="<?= htmlspecialchars($m['need_title'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                                    data-required-qty="<?= (int)($qtyCompat['need_quantity_needed'] ?? 1) ?>"
                                                    data-fulfilled-qty="<?= (int)($qtyCompat['need_quantity_fulfilled'] ?? 0) ?>"
                                                    data-remaining-qty="<?= (int)($qtyCompat['remaining_need'] ?? 1) ?>"
                                                    data-donor-phone="<?= htmlspecialchars($donation['donor_phone'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                                    data-donor-address="<?= htmlspecialchars($donation['donor_address'] ?? ($donation['city'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="bi bi-heart-fill text-gold me-1"></i> Fulfill Need
                                            </button>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Right Column: Request Action & Donor Card -->
            <div class="col-lg-4">
                <div class="position-sticky" style="top: 5rem;">
                    <?php if ($isOwnerDonor): ?>
                        <!-- Donor's Own Donation Listing Management Card (No Request Donation button) -->
                        <div class="bg-navy-deep text-cream rounded-4 p-4 shadow-lg mb-4">
                            <div class="d-flex align-items-center gap-2 mb-2">
                                <span class="badge badge-gold text-dark fw-bold px-2.5 py-1">Your Listing</span>
                                <span class="badge-custom <?= $donation['status'] === 'available' ? 'badge-success' : ($donation['status'] === 'cancelled' ? 'badge-danger' : 'badge-navy') ?>">
                                    <?= ucfirst(e($donation['status'])) ?>
                                </span>
                            </div>
                            <h3 class="h4 fw-semibold text-cream mb-2">Manage Your Donation</h3>
                            <p class="text-cream opacity-75 small mb-3">
                                You are the owner of this donation listing. Verified organizations can discover and submit requests for this item.
                            </p>

                            <div class="p-3 bg-white bg-opacity-10 rounded-3 mb-4 small text-cream">
                                <div class="d-flex justify-content-between mb-1">
                                    <span class="opacity-75">Available Quantity:</span>
                                    <span class="fw-bold"><?= (int)$donation['quantity'] ?> units</span>
                                </div>
                                <div class="d-flex justify-content-between mb-1">
                                    <span class="opacity-75">Listing Status:</span>
                                    <span class="fw-bold"><?= ucfirst(e($donation['status'])) ?></span>
                                </div>
                                <div class="d-flex justify-content-between">
                                    <span class="opacity-75">Listing Views:</span>
                                    <span class="fw-bold"><?= (int)$donation['views_count'] ?> views</span>
                                </div>
                            </div>

                            <div class="d-flex flex-column gap-2">
                                <?php 
                                    $activeCommits = (int)($donation['active_commitments'] ?? 0);
                                    $availQty = (int)$donation['quantity'];
                                ?>
                                <?php if ($donation['status'] === 'cancelled'): ?>
                                    <div class="alert alert-danger py-2 px-3 small mb-0 text-center">
                                        <i class="bi bi-x-circle me-1"></i> This listing has been cancelled.
                                    </div>
                                <?php elseif ($donation['status'] === 'completed'): ?>
                                    <div class="alert alert-secondary py-2 px-3 small mb-0 text-center text-dark">
                                        <i class="bi bi-check-circle me-1"></i> This listing has been completed.
                                    </div>
                                <?php elseif ($activeCommits > 0 && $availQty <= 0): ?>
                                    <a href="<?= $baseUrl ?>donor/edit-donation.php?id=<?= $id ?>" class="btn btn-gold w-100 py-2.5 fw-semibold mb-1">
                                        <i class="bi bi-pencil-square me-1"></i> Edit Donation
                                    </a>
                                    <div class="alert alert-warning py-2 px-3 small mb-1 text-center text-dark border-warning">
                                        <i class="bi bi-truck me-1"></i> Active delivery commitment in progress
                                    </div>
                                    <a href="<?= $baseUrl ?>donor/my-requests.php" class="btn btn-outline-warning w-100 py-2 text-center text-white border-warning">
                                        <i class="bi bi-truck me-1"></i> Manage in Delivery Tracking
                                    </a>
                                <?php elseif ($activeCommits > 0 && $availQty > 0): ?>
                                    <a href="<?= $baseUrl ?>donor/edit-donation.php?id=<?= $id ?>" class="btn btn-gold w-100 py-2.5 fw-semibold mb-1">
                                        <i class="bi bi-pencil-square me-1"></i> Edit Donation
                                    </a>
                                    <form method="POST" action="<?= $baseUrl ?>donor/cancel-donation.php" onsubmit="return confirm('Cancel the <?= $availQty ?> remaining unreserved item(s)? Your active delivery commitments will remain safely in progress.');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="id" value="<?= $id ?>">
                                        <button type="submit" class="btn btn-outline-warning w-100 py-2 text-center text-white border-warning">
                                            <i class="bi bi-x-circle me-1"></i> Cancel Remaining (<?= $availQty ?>)
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <a href="<?= $baseUrl ?>donor/edit-donation.php?id=<?= $id ?>" class="btn btn-gold w-100 py-2.5 fw-semibold">
                                        <i class="bi bi-pencil-square me-1"></i> Edit Donation
                                    </a>
                                    <form method="POST" action="<?= $baseUrl ?>donor/cancel-donation.php" onsubmit="return confirm('Are you sure you want to cancel this donation listing?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="id" value="<?= $id ?>">
                                        <button type="submit" class="btn btn-outline-danger w-100 py-2 text-center text-white border-danger">
                                            <i class="bi bi-x-circle me-1"></i> Cancel Listing
                                        </button>
                                    </form>
                                <?php endif; ?>
                                <a href="<?= $baseUrl ?>donor/requests.php" class="btn btn-outline-custom text-white border-white border-opacity-25 w-100 py-2 text-center">
                                    <i class="bi bi-inbox me-1"></i> View Incoming Requests
                                </a>
                                <a href="<?= $baseUrl ?>donor/dashboard.php" class="btn btn-link text-cream opacity-75 text-decoration-none small text-center mt-1">
                                    Back to Donor Dashboard
                                </a>
                            </div>
                        </div>
                    <?php else: ?>
                        <!-- Navy Action Card for Organizations / Non-owner Viewers -->
                        <div class="bg-navy-deep text-cream rounded-4 p-4 shadow-lg mb-4">
                            <h3 class="h4 fw-semibold text-cream mb-2">Request this donation</h3>
                            <p class="text-cream opacity-75 small mb-4">
                                Organizations can request this item directly. The donor reviews incoming requests before confirming handover.
                            </p>

                            <?php if ($donation['status'] !== 'available' && $donation['status'] !== 'reserved'): ?>
                                <div class="alert alert-warning py-2 small mb-3">
                                    This donation is currently <strong><?= e($donation['status']) ?></strong> and cannot accept new requests.
                                </div>
                            <?php elseif (!$user): ?>
                                <a href="<?= $baseUrl ?>login.php?redirect=<?= urlencode('donation-details.php?id=' . $id) ?>" class="btn btn-gold w-100 py-2.5 mb-2">
                                    Sign in to request
                                </a>
                                <p class="text-center text-cream opacity-60 small mb-4">
                                    Are you an organization? <a href="<?= $baseUrl ?>register-organization.php" class="text-gold text-decoration-none">Register organization</a>
                                </p>
                            <?php elseif ($user['role'] === 'organization'): ?>
                                <div class="alert alert-secondary py-2 small mb-3 text-dark">
                                    <i class="bi bi-info-circle me-1"></i>
                                    You are signed in as an organization. Submit a donation request for this item.
                                </div>
                                <a href="<?= $baseUrl ?>organization/request-donation.php?id=<?= $id ?>" class="btn btn-gold w-100 py-2.5 mb-4 fw-semibold">
                                    <i class="bi bi-send me-1"></i> Request Donation
                                </a>
                            <?php elseif ($user['role'] === 'admin'): ?>
                                <a href="<?= $baseUrl ?>admin/donations.php" class="btn btn-gold w-100 py-2 mb-4">
                                    Manage in Admin Panel
                                </a>
                            <?php endif; ?>

                            <!-- 3 Step Flow -->
                            <div class="d-flex flex-column gap-3 pt-3 border-top border-white border-opacity-10 text-cream opacity-80 small">
                                <div class="d-flex align-items-start gap-2.5">
                                    <span class="badge rounded-circle bg-white text-navy-deep fw-bold d-inline-flex align-items-center justify-content-center" style="width:22px; height:22px; font-size:0.75rem;">1</span>
                                    <span>Organization submits request to donor</span>
                                </div>
                                <div class="d-flex align-items-start gap-2.5">
                                    <span class="badge rounded-circle bg-white text-navy-deep fw-bold d-inline-flex align-items-center justify-content-center" style="width:22px; height:22px; font-size:0.75rem;">2</span>
                                    <span>Donor reviews and accepts or declines</span>
                                </div>
                                <div class="d-flex align-items-start gap-2.5">
                                    <span class="badge rounded-circle bg-white text-navy-deep fw-bold d-inline-flex align-items-center justify-content-center" style="width:22px; height:22px; font-size:0.75rem;">3</span>
                                    <span>Quantity automatically updates upon acceptance</span>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Donor Profile Card (Exact reference) -->
                    <div class="custom-card p-3 d-flex align-items-center gap-3">
                        <img src="<?= getAvatarUrl($donation['donor_avatar'] ?? null) ?>" alt="Donor avatar" class="rounded-circle border object-fit-cover" width="46" height="46">
                        <div>
                            <div class="fw-semibold text-dark"><?= e($donation['donor_name']) ?></div>
                            <div class="small text-muted d-flex align-items-center gap-1">
                                <i class="bi bi-patch-check-fill text-gold"></i>
                                <span>Verified donor · <?= e($donation['donor_total_donations']) ?> donations</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>

<!-- Request Modal for Donors (Requirement 5 & 6) -->
<?php if ($user && $user['role'] === 'donor' && !$isOwnerDonor && !$donorHasRequested): ?>
<div class="modal fade" id="requestDonationModal" tabindex="-1" aria-labelledby="requestModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header border-bottom bg-parchment">
                <h5 class="modal-title font-display fw-semibold" id="requestModalLabel">Request Donation</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="<?= $baseUrl ?>donation-details.php?id=<?= $id ?>">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="request_donation">
                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted">Item Requested</label>
                        <input type="text" class="form-control form-control-custom" value="<?= e($donation['title']) ?>" readonly>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted">Managing Organization</label>
                        <input type="text" class="form-control form-control-custom" value="<?= e($donation['org_name'] ?? 'Barakat Foundation') ?>" readonly>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-6">
                            <label class="form-label small fw-semibold text-muted">Quantity Needed (Max <?= $donation['quantity'] ?>) *</label>
                            <input type="number" name="quantity" class="form-control form-control-custom" min="1" max="<?= $donation['quantity'] ?>" value="1" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold text-muted">Delivery Preference</label>
                            <select name="delivery_type" class="form-select form-select-custom">
                                <option value="pickup">I will pick it up</option>
                                <option value="delivery">Deliver to my address</option>
                                <option value="flexible" selected>Flexible / Coordinate</option>
                            </select>
                        </div>
                    </div>

                    <div class="mb-2">
                        <label class="form-label small fw-semibold text-muted">Notes / Message for Organization (Optional)</label>
                        <textarea name="notes" class="form-control form-control-custom" rows="3" placeholder="Tell the organization any specific details or availability..."></textarea>
                    </div>
                </div>
                <div class="modal-footer border-top p-3 bg-light">
                    <button type="button" class="btn btn-outline-custom btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-gold btn-sm px-4">Submit Request</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php
if ($isOwnerDonor) {
    require_once __DIR__ . '/includes/fulfill-modal.php';
}
require_once __DIR__ . '/includes/footer.php';
?>
