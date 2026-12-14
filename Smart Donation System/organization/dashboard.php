<?php
/**
 * Smart Donation - Organization Dashboard
 * Faithfully reproducing screenshot WhatsApp Image 2026-11-15 at 6.59.29 PM.jpeg
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
$org = requireVerifiedOrganization($pdo);

$user = currentUser();
$userId = $user['id'];
$baseUrl = getBaseUrl();
$orgId = (int)$org['id'];
$isVerified = ($org['verification_status'] === 'approved');

// Handle Organization Fulfillment Decisions (Accept / Reject)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed (CSRF). Action aborted.');
        header("Location: " . $baseUrl . "organization/dashboard.php");
        exit;
    }

    $requestId = (int)($_POST['request_id'] ?? 0);
    $action = $_POST['action'];
    $notes = sanitize($_POST['notes'] ?? '');

    // Strict validation: Only the Organization that owns the Need can manage its fulfillment requests
    $stmtCheck = $pdo->prepare("
        SELECT r.*, n.title AS need_title, n.quantity_needed, n.quantity_fulfilled, o.org_name
        FROM donation_requests r
        JOIN organization_needs n ON r.need_id = n.id
        JOIN organizations o ON r.org_id = o.id
        WHERE r.id = ? AND r.org_id = ? AND r.need_id IS NOT NULL
    ");
    $stmtCheck->execute([$requestId, $orgId]);
    $req = $stmtCheck->fetch();

    if (!$req) {
        setFlashMessage('danger', 'Unauthorized or invalid request. You can only manage fulfillment requests for your own organization.');
        header("Location: " . $baseUrl . "organization/dashboard.php");
        exit;
    }

    if ($req['status'] !== 'pending') {
        setFlashMessage('warning', 'This fulfillment request has already been processed.');
        header("Location: " . $baseUrl . "organization/dashboard.php");
        exit;
    }

    try {
        $pdo->beginTransaction();

        if ($action === 'accept') {
            // Lock need row FOR UPDATE to prevent race conditions and over-fulfillment
            $stmtLockNeed = $pdo->prepare("SELECT id, quantity_needed, quantity_fulfilled, status FROM organization_needs WHERE id = ? FOR UPDATE");
            $stmtLockNeed->execute([$req['need_id']]);
            $lockedNeed = $stmtLockNeed->fetch();

            $currentFulfilled = (int)($lockedNeed['quantity_fulfilled'] ?? $req['quantity_fulfilled']);
            $quantityNeeded   = (int)($lockedNeed['quantity_needed'] ?? $req['quantity_needed']);
            $newFulfilled     = $currentFulfilled + (int)$req['requested_quantity'];
            $newStatus        = ($newFulfilled >= $quantityNeeded) ? 'fulfilled' : 'active';

            $stmtUpNeed = $pdo->prepare("UPDATE organization_needs SET quantity_fulfilled = ?, status = ?, updated_at = NOW() WHERE id = ?");
            $stmtUpNeed->execute([$newFulfilled, $newStatus, $req['need_id']]);

            // Update donation_requests status to accepted
            $stmtUpReq = $pdo->prepare("UPDATE donation_requests SET status = 'accepted', response_date = NOW(), donor_notes = ?, updated_at = NOW() WHERE id = ?");
            $acceptNote = $notes ?: 'Fulfillment offer accepted by organization.';
            $stmtUpReq->execute([$acceptNote, $requestId]);

            // Record acceptance in status history so the Donor's tracking page reflects it immediately
            recordRequestStatusHistory($pdo, $requestId, 'pending', 'accepted', $userId, $acceptNote);

            // Keep linked shadow donation reserved until receipt is confirmed
            if (!empty($req['donation_id'])) {
                $pdo->prepare("UPDATE donations SET status = 'reserved', updated_at = NOW() WHERE id = ?")->execute([$req['donation_id']]);
            }

            // Notify the Donor about the final acceptance decision
            createNotification(
                $pdo,
                (int)$req['donor_id'],
                'Fulfillment Request Accepted!',
                "{$req['org_name']} has accepted your fulfillment request for {$req['requested_quantity']} item(s) for need: \"{$req['need_title']}\".",
                'donor/my-requests.php',
                'status_change'
            );

            logActivity($pdo, $userId, 'Fulfillment Request Accepted', "Accepted request #{$requestId} ({$req['requested_quantity']} items) for need #{$req['need_id']}");
            $pdo->commit();
            setFlashMessage('success', "Fulfillment request #{$requestId} accepted! Need fulfilled quantity has been updated.");

        } elseif ($action === 'reject') {
            // Update donation_requests status to rejected
            $stmtUpReq = $pdo->prepare("UPDATE donation_requests SET status = 'rejected', response_date = NOW(), donor_notes = ?, updated_at = NOW() WHERE id = ?");
            $rejectNote = $notes ?: 'Declined by organization.';
            $stmtUpReq->execute([$rejectNote, $requestId]);

            // Record rejection in status history so the Donor's tracking page reflects it immediately
            recordRequestStatusHistory($pdo, $requestId, 'pending', 'rejected', $userId, $rejectNote);

            // Cancel linked donation record if present
            if (!empty($req['donation_id'])) {
                $pdo->prepare("UPDATE donations SET status = 'cancelled', updated_at = NOW() WHERE id = ?")->execute([$req['donation_id']]);
            }

            // Notify the Donor about the rejection decision
            createNotification(
                $pdo,
                (int)$req['donor_id'],
                'Fulfillment Request Declined',
                "{$req['org_name']} was unable to accept your fulfillment request for need: \"{$req['need_title']}\".",
                'donor/my-requests.php',
                'status_change'
            );

            logActivity($pdo, $userId, 'Fulfillment Request Declined', "Declined request #{$requestId} for need #{$req['need_id']}");
            $pdo->commit();
            setFlashMessage('info', "Fulfillment request #{$requestId} has been declined.");
        }

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        setFlashMessage('danger', 'Error updating request: ' . $e->getMessage());
    }

    header("Location: " . $baseUrl . "organization/dashboard.php");
    exit;
}

// Fetch incoming fulfillment requests from donors for this organization's needs
$stmtFulfill = $pdo->prepare("
    SELECT r.*, n.title AS need_title, n.quantity_needed, n.quantity_fulfilled,
           u.name AS donor_name, u.email AS donor_email, u.phone AS donor_phone, u.city AS donor_city, u.avatar AS donor_avatar
    FROM donation_requests r
    JOIN organization_needs n ON r.need_id = n.id
    JOIN users u ON r.donor_id = u.id
    WHERE r.org_id = ? AND r.need_id IS NOT NULL AND r.status = 'pending'
    ORDER BY r.created_at DESC
");
$stmtFulfill->execute([$orgId]);
$pendingFulfillmentRequests = $stmtFulfill->fetchAll();

// Fetch Metrics with strict organization data isolation
$stmtOpen = $pdo->prepare("SELECT COUNT(*) FROM organization_needs WHERE org_id = ? AND status = 'active'");
$stmtOpen->execute([$orgId]);
$openNeedsCount = (int)$stmtOpen->fetchColumn();

$stmtTransit = $pdo->prepare("SELECT COUNT(*) FROM donation_requests WHERE org_id = ? AND status = 'in_transit'");
$stmtTransit->execute([$orgId]);
$inTransitCount = (int)$stmtTransit->fetchColumn();

$stmtDelivered = $pdo->prepare("
    SELECT COUNT(*) 
    FROM donation_requests 
    WHERE org_id = ? 
      AND status IN ('delivered', 'completed') 
      AND (YEAR(COALESCE(delivered_at, updated_at, created_at)) = YEAR(CURRENT_DATE()))
");
$stmtDelivered->execute([$orgId]);
$deliveredCount = (int)$stmtDelivered->fetchColumn();

// Fetch Published Needs
$stmtNeeds = $pdo->prepare("
    SELECT n.*, c.name AS category_name
    FROM organization_needs n
    JOIN categories c ON n.category_id = c.id
    WHERE n.org_id = ? AND n.status = 'active'
    ORDER BY n.created_at DESC
    LIMIT 6
");
$stmtNeeds->execute([$orgId]);
$publishedNeeds = $stmtNeeds->fetchAll();

// Fetch submitted requests to show recent requests tracking on right column
$stmtReqs = $pdo->prepare("
    SELECT r.*, d.title AS item_title, u.name AS donor_name
    FROM donation_requests r
    JOIN donations d ON r.donation_id = d.id
    JOIN users u ON d.donor_id = u.id
    WHERE r.org_id = ?
    ORDER BY r.created_at DESC
    LIMIT 5
");
$stmtReqs->execute([$orgId]);
$recentRequests = $stmtReqs->fetchAll();

$pageTitle = 'Organization Dashboard — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <!-- Verification Banner if not approved -->
        <?php if (!$isVerified): ?>
            <div class="alert alert-warning border-0 shadow-sm p-4 rounded-3 mb-4 d-flex align-items-center justify-content-between flex-wrap gap-3">
                <div class="d-flex align-items-center gap-3">
                    <i class="bi bi-clock-history fs-2 text-warning"></i>
                    <div>
                        <h5 class="fw-semibold mb-1">Identity Verification Pending</h5>
                        <p class="mb-0 small text-muted">Your organization documents are currently under review by our team. You can publish organizational needs now, but you cannot request donation items until approved.</p>
                    </div>
                </div>
                <a href="<?= $baseUrl ?>organization/verification-status.php" class="btn btn-navy btn-sm">
                    View Verification Status
                </a>
            </div>
        <?php endif; ?>

        <!-- Dashboard Top Header (Exact screenshot) -->
        <div class="mb-4">
            <div class="eyebrow mb-2">
                <span class="gold-rule"></span> ORGANIZATION DASHBOARD
            </div>
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <h1 class="display-5 fw-semibold mb-0"><?= e($org['org_name']) ?></h1>
                        <?php if ($isVerified): ?>
                            <i class="bi bi-patch-check-fill text-gold fs-4" title="Verified Organization"></i>
                        <?php endif; ?>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <?php if ($isVerified): ?>
                            <span class="badge-custom badge-success">Verified</span>
                        <?php else: ?>
                            <span class="badge-custom badge-warning">Pending</span>
                        <?php endif; ?>
                        <span class="text-muted small">
                            <?= e($org['causes']) ?> · <?= e($org['city']) ?> · Since <?= e($org['since_year'] ?: '2016') ?>
                        </span>
                    </div>
                </div>
                <div>
                    <a href="<?= $baseUrl ?>organization/post-need.php" class="btn btn-gold px-4 py-2">
                        + Post a new need
                    </a>
                </div>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <!-- Metric Stat Cards -->
        <div class="row g-3 g-lg-4 mb-5">
            <div class="col-12 col-sm-4">
                <div class="metric-card">
                    <div class="metric-icon"><i class="bi bi-box-seam"></i></div>
                    <div>
                        <div class="metric-value"><?= $openNeedsCount ?></div>
                        <div class="metric-label">Open needs</div>
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-4">
                <div class="metric-card">
                    <div class="metric-icon"><i class="bi bi-truck"></i></div>
                    <div>
                        <div class="metric-value"><?= $inTransitCount ?></div>
                        <div class="metric-label">In transit</div>
                    </div>
                </div>
            </div>

            <div class="col-12 col-sm-4">
                <div class="metric-card">
                    <div class="metric-icon"><i class="bi bi-clock-history"></i></div>
                    <div>
                        <div class="metric-value"><?= $deliveredCount ?></div>
                        <div class="metric-label">Delivered this year</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Section: Incoming Need Fulfillment Requests (Step 4: Appears in Dashboard of Owning Org) -->
        <div class="mb-5">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <div class="d-flex align-items-center gap-2">
                    <h2 class="h4 fw-semibold mb-0">Need Fulfillment Requests</h2>
                    <?php if (count($pendingFulfillmentRequests) > 0): ?>
                        <span class="badge bg-danger rounded-pill"><?= count($pendingFulfillmentRequests) ?> Pending Review</span>
                    <?php endif; ?>
                </div>
                <a href="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment" class="small text-muted text-decoration-none hover-gold">
                    View all fulfillment requests →
                </a>
            </div>

            <?php if (empty($pendingFulfillmentRequests)): ?>
                <div class="custom-card p-4 text-center text-muted small">
                    <i class="bi bi-inbox fs-2 d-block mb-2 text-gold"></i>
                    No pending fulfillment requests for your organization's needs at this time.
                </div>
            <?php else: ?>
                <div class="d-flex flex-column gap-3">
                    <?php foreach ($pendingFulfillmentRequests as $fr): ?>
                        <div class="custom-card p-3 p-md-4">
                            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                                <div class="d-flex align-items-start gap-3">
                                    <img src="<?= getAvatarUrl($fr['donor_avatar'] ?? null) ?>" alt="<?= e($fr['donor_name']) ?>" class="rounded-circle border object-fit-cover mt-1 flex-shrink-0" width="44" height="44">
                                    <div>
                                        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                            <h3 class="h6 fw-bold mb-0 text-dark"><?= e($fr['donor_name']) ?></h3>
                                            <span class="badge bg-gold text-dark" style="font-size:0.75rem;">Offered <?= e($fr['requested_quantity']) ?> item(s)</span>
                                            <span class="badge-custom badge-warning" style="font-size:0.7rem;">Pending Review</span>
                                        </div>

                                        <div class="small mb-1 text-muted">
                                            Need: <strong class="text-dark">"<?= e($fr['need_title']) ?>"</strong>
                                            (<?= (int)$fr['quantity_fulfilled'] ?> / <?= (int)$fr['quantity_needed'] ?> fulfilled · <span class="fw-semibold text-navy"><?= max(0, (int)$fr['quantity_needed'] - (int)$fr['quantity_fulfilled']) ?> remaining</span>)
                                        </div>

                                        <?php if (!empty($fr['message'])): ?>
                                            <div class="small p-2 bg-light rounded-2 border text-muted mb-2">
                                                <i class="bi bi-chat-quote me-1"></i>"<?= nl2br(e($fr['message'])) ?>"
                                            </div>
                                        <?php endif; ?>

                                        <div class="small text-muted d-flex flex-wrap gap-2.5">
                                            <?php if (!empty($fr['scheduled_delivery_date'])): ?>
                                                <span class="text-primary fw-semibold"><i class="bi bi-calendar-event me-1"></i>Expected: <?= date('M j, Y · g:i A', strtotime($fr['scheduled_delivery_date'])) ?></span>
                                            <?php endif; ?>
                                            <span><i class="bi bi-envelope me-1"></i><?= e($fr['donor_email']) ?></span>
                                            <?php if (!empty($fr['donor_phone'])): ?>
                                                <span><i class="bi bi-telephone me-1"></i><?= e($fr['donor_phone']) ?></span>
                                            <?php endif; ?>
                                            <?php if (!empty($fr['donor_city'])): ?>
                                                <span><i class="bi bi-geo-alt me-1"></i><?= e($fr['donor_city']) ?></span>
                                            <?php endif; ?>
                                            <span><i class="bi bi-clock me-1"></i>Submitted <?= timeAgo($fr['created_at']) ?></span>
                                        </div>
                                    </div>
                                </div>

                                <div class="d-flex align-items-center gap-2 flex-shrink-0">
                                    <button type="button" class="btn btn-gold btn-sm px-3" data-bs-toggle="modal" data-bs-target="#acceptModal<?= $fr['id'] ?>">
                                        <i class="bi bi-check-lg me-1"></i> Accept Request
                                    </button>
                                    <button type="button" class="btn btn-outline-custom btn-sm px-3 text-danger" data-bs-toggle="modal" data-bs-target="#rejectModal<?= $fr['id'] ?>">
                                        <i class="bi bi-x-circle me-1"></i> Reject
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Accept Modal -->
                        <div class="modal fade" id="acceptModal<?= $fr['id'] ?>" tabindex="-1">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content border-0 shadow-lg rounded-4 text-start">
                                    <div class="modal-header border-bottom bg-parchment">
                                        <h5 class="modal-title font-display fw-semibold">Accept Fulfillment Offer</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <form method="POST" action="<?= $baseUrl ?>organization/dashboard.php">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="accept">
                                        <input type="hidden" name="request_id" value="<?= $fr['id'] ?>">
                                        <div class="modal-body p-4">
                                            <p class="small text-muted mb-3">
                                                Accepting this fulfillment offer will add <strong><?= e($fr['requested_quantity']) ?></strong> items toward need <strong>"<?= e($fr['need_title']) ?>"</strong>. The donor will receive an acceptance notification.
                                            </p>
                                            <?php if (!empty($fr['scheduled_delivery_date'])): ?>
                                                <div class="p-2.5 bg-light rounded-2 border mb-3 small">
                                                    <div><i class="bi bi-calendar-event text-primary me-1"></i><strong>Expected Delivery:</strong> <?= date('M j, Y · g:i A', strtotime($fr['scheduled_delivery_date'])) ?></div>
                                                </div>
                                            <?php endif; ?>
                                            <label class="form-label small fw-semibold text-muted">Instructions or Note for Donor (Optional)</label>
                                            <textarea name="notes" class="form-control form-control-custom" rows="3" placeholder="Provide drop-off address, operating hours, or special handling notes..."></textarea>
                                        </div>
                                        <div class="modal-footer border-top p-3 bg-light">
                                            <button type="button" class="btn btn-outline-custom btn-sm" data-bs-dismiss="modal">Cancel</button>
                                            <button type="submit" class="btn btn-gold btn-sm px-4">Confirm Acceptance</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>

                        <!-- Reject Modal -->
                        <div class="modal fade" id="rejectModal<?= $fr['id'] ?>" tabindex="-1">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content border-0 shadow-lg rounded-4 text-start">
                                    <div class="modal-header border-bottom bg-parchment">
                                        <h5 class="modal-title font-display fw-semibold text-danger">Reject Fulfillment Offer</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <form method="POST" action="<?= $baseUrl ?>organization/dashboard.php">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="reject">
                                        <input type="hidden" name="request_id" value="<?= $fr['id'] ?>">
                                        <div class="modal-body p-4">
                                            <p class="small text-muted mb-3">
                                                Are you sure you want to decline this fulfillment offer from <strong><?= e($fr['donor_name']) ?></strong> for need <strong>"<?= e($fr['need_title']) ?>"</strong>? The donor will receive a rejection notification.
                                            </p>
                                            <label class="form-label small fw-semibold text-muted">Reason for Declining (Optional)</label>
                                            <textarea name="notes" class="form-control form-control-custom" rows="3" placeholder="Explain why the offer cannot be accepted at this time..."></textarea>
                                        </div>
                                        <div class="modal-footer border-top p-3 bg-light">
                                            <button type="button" class="btn btn-outline-custom btn-sm" data-bs-dismiss="modal">Cancel</button>
                                            <button type="submit" class="btn btn-danger btn-sm px-4">Confirm Rejection</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Two Columns Layout (Exact screenshot) -->
        <div class="row g-4 g-lg-5">
            <!-- Left Column: My published needs -->
            <div class="col-lg-7">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h4 fw-semibold mb-0">My published needs</h2>
                    <a href="<?= $baseUrl ?>organization/manage-needs.php" class="small text-muted text-decoration-none hover-gold">
                        Manage all →
                    </a>
                </div>

                <div class="custom-card overflow-hidden">
                    <?php if (empty($publishedNeeds)): ?>
                        <div class="p-5 text-center text-muted small">
                            <i class="bi bi-card-checklist fs-1 d-block mb-2 text-gold"></i>
                            You haven't posted any organizational needs yet.
                            <div class="mt-3">
                                <a href="<?= $baseUrl ?>organization/post-need.php" class="btn btn-gold btn-sm">+ Post a Need</a>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($publishedNeeds as $need): ?>
                                <?php 
                                    $urgencyBadge = 'badge-warning';
                                    if ($need['urgency'] === 'Critical') $urgencyBadge = 'badge-urgent';
                                    elseif ($need['urgency'] === 'Moderate') $urgencyBadge = 'badge-neutral';
                                    
                                    $deadlineStr = !empty($need['deadline']) ? 'by ' . date('M j', strtotime($need['deadline'])) : 'Open';
                                ?>
                                <div class="list-group-item p-3 d-flex align-items-center justify-content-between gap-3">
                                    <div>
                                        <div class="fw-semibold text-dark mb-1">
                                            <a href="<?= $baseUrl ?>organization/manage-needs.php" class="text-dark text-decoration-none hover-gold">
                                                <?= e($need['title']) ?>
                                            </a>
                                        </div>
                                        <div class="small text-muted d-flex flex-wrap gap-2" style="font-size:0.75rem;">
                                            <span><i class="bi bi-box-seam me-1"></i> <?= e($need['quantity_needed']) ?> needed</span>
                                            <span><i class="bi bi-calendar3 me-1"></i> <?= $deadlineStr ?></span>
                                            <span><i class="bi bi-geo-alt me-1"></i> <?= e($need['location']) ?></span>
                                        </div>
                                    </div>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="badge-custom <?= $urgencyBadge ?>" style="font-size:0.68rem;"><?= e($need['urgency']) ?></span>
                                        <span class="badge-custom badge-neutral" style="font-size:0.68rem;"><?= e($need['category_name']) ?></span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="text-end mt-2">
                    <a href="<?= $baseUrl ?>organization/manage-needs.php" class="small text-navy fw-semibold text-decoration-none hover-gold">
                        Manage all needs (<?= $openNeedsCount ?>) →
                    </a>
                </div>
            </div>

            <!-- Right Column: Recent Item Requests -->
            <div class="col-lg-5">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h4 fw-semibold mb-0">Recent Item Requests</h2>
                    <a href="<?= $baseUrl ?>organization/my-requests.php" class="small text-muted text-decoration-none hover-gold">
                        View all →
                    </a>
                </div>
                <?php if (empty($recentRequests)): ?>
                    <div class="custom-card p-4 text-center text-muted small">
                        <i class="bi bi-inbox fs-2 d-block mb-2 text-gold"></i>
                        No item requests submitted yet.
                        <div class="mt-3">
                            <a href="<?= $baseUrl ?>organization/browse-donations.php" class="btn btn-outline-custom btn-sm">Browse Available Donations</a>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($recentRequests as $rq): ?>
                            <?php 
                                $statusClass = 'badge-warning';
                                if ($rq['status'] === 'accepted') $statusClass = 'badge-navy';
                                elseif ($rq['status'] === 'in_transit') $statusClass = 'badge-navy';
                                elseif ($rq['status'] === 'delivered' || $rq['status'] === 'completed') $statusClass = 'badge-success';
                            ?>
                            <div class="custom-card p-3">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                                    <div class="fw-semibold text-dark small"><?= e($rq['item_title']) ?></div>
                                    <a href="<?= $baseUrl ?>organization/donation-details.php?id=<?= $rq['donation_id'] ?>" class="small text-navy fw-semibold text-decoration-none hover-gold">
                                        View item →
                                    </a>
                                </div>
                                <div class="small text-muted mb-2" style="font-size:0.75rem;">
                                    Donor: <?= e($rq['donor_name']) ?> · <?= timeAgo($rq['created_at']) ?>
                                </div>
                                <div class="d-flex align-items-center justify-content-between">
                                    <span class="badge-custom <?= $statusClass ?>" style="font-size:0.68rem;">
                                        <?= ucfirst(str_replace('_', ' ', e($rq['status']))) ?>
                                    </span>
                                    <span class="small text-muted" style="font-size:0.75rem;">Qty: <?= e($rq['requested_quantity']) ?></span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
