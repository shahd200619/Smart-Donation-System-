<?php
/**
 * Smart Donation - Donor Incoming Requests
 * Donors view and manage incoming requests from Organizations for their listed donation items.
 * Donors can accept or decline requests from organizations.
 * Bug Fix Note: Workflow direction changed — Organizations now request Donor items,
 *   so Donors are the appropriate party to accept/decline. This is a necessary fix
 *   to match the implemented Request Donation workflow.
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireDonor();

$user    = currentUser();
$donorId = (int)$user['id'];
$baseUrl = getBaseUrl();

// Handle Donor's accept/decline actions on incoming org requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed (CSRF). Please try again.');
        header("Location: " . $baseUrl . "donor/requests.php");
        exit;
    }

    $requestId = (int)($_POST['request_id'] ?? 0);
    $action    = sanitize($_POST['action']);
    $donorNote = sanitize($_POST['donor_note'] ?? '');

    // Ownership check: request must belong to this donor's item
    $stmtCheck = $pdo->prepare("
        SELECT r.*, d.title AS item_title
        FROM donation_requests r
        JOIN donations d ON r.donation_id = d.id
        WHERE r.id = ? AND r.donor_id = ?
    ");
    $stmtCheck->execute([$requestId, $donorId]);
    $req = $stmtCheck->fetch();

    if (!$req) {
        setFlashMessage('danger', 'Unauthorized or invalid request. You can only manage requests for your own donation items.');
        header("Location: " . $baseUrl . "donor/requests.php");
        exit;
    }

    // Security guard: If this request is a fulfillment offer for an organization need,
    // the Organization that owns the need is responsible for accepting or rejecting.
    if (!empty($req['need_id'])) {
        setFlashMessage('warning', 'Fulfillment requests for organization needs are reviewed and decided by the organization that owns the need.');
        header("Location: " . $baseUrl . "donor/requests.php?tab=fulfillment");
        exit;
    }

    // Fetch the requesting organization's user_id for notification
    $stmtOrg = $pdo->prepare("SELECT user_id, org_name FROM organizations WHERE id = ?");
    $stmtOrg->execute([$req['org_id']]);
    $orgRecord = $stmtOrg->fetch();
    $orgUserId = $orgRecord ? (int)$orgRecord['user_id'] : 0;
    $orgName   = $orgRecord ? $orgRecord['org_name'] : 'Organization';

    try {
        $pdo->beginTransaction();

        if ($action === 'accept') {
            // Lock and fetch request row FOR UPDATE to verify it is still pending
            $stmtReqLock = $pdo->prepare("
                SELECT id, donation_id, requested_quantity, status 
                FROM donation_requests 
                WHERE id = ? FOR UPDATE
            ");
            $stmtReqLock->execute([$requestId]);
            $lockedReq = $stmtReqLock->fetch();

            if (!$lockedReq || $lockedReq['status'] !== 'pending') {
                $pdo->rollBack();
                setFlashMessage('warning', 'This request has already been processed or is no longer pending.');
                header("Location: " . $baseUrl . "donor/requests.php");
                exit;
            }

            // Lock and fetch the donation record FOR UPDATE to inspect current available quantity
            $stmtDonLock = $pdo->prepare("
                SELECT id, title, quantity, status 
                FROM donations 
                WHERE id = ? AND donor_id = ? FOR UPDATE
            ");
            $stmtDonLock->execute([$lockedReq['donation_id'], $donorId]);
            $lockedDon = $stmtDonLock->fetch();

            if (!$lockedDon) {
                $pdo->rollBack();
                setFlashMessage('danger', 'Donation item not found or you are not authorized.');
                header("Location: " . $baseUrl . "donor/requests.php");
                exit;
            }

            $currentQty = (int)$lockedDon['quantity'];
            $reqQty     = (int)$lockedReq['requested_quantity'];

            // Verify that enough quantity is still available
            if ($currentQty < $reqQty) {
                $pdo->rollBack();
                setFlashMessage('danger', "Insufficient available quantity. Currently available: {$currentQty}, but {$reqQty} was requested.");
                header("Location: " . $baseUrl . "donor/requests.php");
                exit;
            }

            // Calculate new quantity
            $newQty = max(0, $currentQty - $reqQty);

            // Update request status to accepted
            $pdo->prepare("
                UPDATE donation_requests
                SET status = 'accepted', donor_notes = ?, response_date = NOW()
                WHERE id = ?
            ")->execute([$donorNote, $requestId]);

            // When available quantity reaches zero:
            // Mark donation as completed so it is removed from Browse Donations
            // Otherwise, update quantity and keep it available for further requests
            if ($newQty === 0) {
                $pdo->prepare("UPDATE donations SET quantity = 0, status = 'completed' WHERE id = ?")
                    ->execute([$lockedDon['id']]);

                // Notify Donor that the item has been fully allocated
                createNotification(
                    $pdo, $donorId,
                    'Donation Fully Allocated',
                    "Your donation item \"{$lockedDon['title']}\" has been fully allocated (0 remaining units) and is no longer available on Browse Donations.",
                    'donor/my-donations.php',
                    'status_change'
                );
            } else {
                $pdo->prepare("UPDATE donations SET quantity = ?, status = 'available' WHERE id = ?")
                    ->execute([$newQty, $lockedDon['id']]);
            }

            // Notify Organization that their request was accepted
            if ($orgUserId) {
                createNotification(
                    $pdo, $orgUserId,
                    'Donation Request Accepted!',
                    "Your request for {$reqQty} unit(s) of \"{$req['item_title']}\" has been accepted by the donor!" . (!empty($donorNote) ? " Note: {$donorNote}" : ""),
                    'organization/my-requests.php',
                    'status_change'
                );
            }

            logActivity($pdo, $donorId, 'Request Accepted', "Donor accepted request #{$requestId} ({$reqQty} units) from {$orgName} for {$req['item_title']}. Remaining quantity: {$newQty}");
            setFlashMessage('success', "Request #{$requestId} from {$orgName} has been accepted. Remaining available quantity: {$newQty}.");

        } elseif ($action === 'decline') {
            // Lock and verify request is still pending
            $stmtReqLock = $pdo->prepare("SELECT id, status FROM donation_requests WHERE id = ? FOR UPDATE");
            $stmtReqLock->execute([$requestId]);
            $lockedReq = $stmtReqLock->fetch();

            if (!$lockedReq || $lockedReq['status'] !== 'pending') {
                $pdo->rollBack();
                setFlashMessage('warning', 'This request has already been processed or is no longer pending.');
                header("Location: " . $baseUrl . "donor/requests.php");
                exit;
            }

            // Update status to 'rejected' (declined) without changing donation quantity
            $pdo->prepare("
                UPDATE donation_requests
                SET status = 'rejected', donor_notes = ?, response_date = NOW()
                WHERE id = ?
            ")->execute([$donorNote, $requestId]);

            // Notify Organization
            if ($orgUserId) {
                createNotification(
                    $pdo, $orgUserId,
                    'Donation Request Declined',
                    "Your request for \"{$req['item_title']}\" was declined by the donor." . (!empty($donorNote) ? " Reason: {$donorNote}" : ""),
                    'organization/my-requests.php',
                    'status_change'
                );
            }

            logActivity($pdo, $donorId, 'Request Declined', "Donor declined request #{$requestId} from {$orgName} for {$req['item_title']}");
            setFlashMessage('info', "Request #{$requestId} has been declined. Donation quantity remains unchanged.");

        } elseif ($action === 'mark_in_transit' && $req['status'] === 'accepted') {
            $pdo->prepare("UPDATE donation_requests SET status = 'in_transit' WHERE id = ?")->execute([$requestId]);

            if ($orgUserId) {
                createNotification(
                    $pdo, $orgUserId,
                    'Donation In Transit',
                    "Your requested item \"{$req['item_title']}\" is now in transit / ready for pickup.",
                    'organization/my-requests.php',
                    'status_change'
                );
            }

            logActivity($pdo, $donorId, 'Marked In Transit', "Donor marked request #{$requestId} in transit");
            setFlashMessage('info', 'Item marked as in transit.');

        } elseif ($action === 'confirm_delivered' && in_array($req['status'], ['accepted', 'in_transit'])) {
            $pdo->prepare("UPDATE donation_requests SET status = 'delivered', delivered_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$requestId]);
            
            // Check remaining donation quantity: only mark donation completed if quantity is 0
            $stmtDonLock = $pdo->prepare("SELECT id, quantity, status FROM donations WHERE id = ? FOR UPDATE");
            $stmtDonLock->execute([$req['donation_id']]);
            $curDon = $stmtDonLock->fetch();
            $remQty = (int)($curDon['quantity'] ?? 0);

            if ($remQty <= 0) {
                $pdo->prepare("UPDATE donations SET status = 'completed', updated_at = NOW() WHERE id = ?")->execute([$req['donation_id']]);
            } else {
                $pdo->prepare("UPDATE donations SET status = 'available', updated_at = NOW() WHERE id = ?")->execute([$req['donation_id']]);
            }

            if ($orgUserId) {
                createNotification(
                    $pdo, $orgUserId,
                    'Donation Delivered',
                    "The donor confirmed handover of \"{$req['item_title']}\"." . ($remQty > 0 ? " ({$remQty} units remain available)" : " (Listing completed)"),
                    'organization/my-requests.php',
                    'status_change'
                );
            }

            logActivity($pdo, $donorId, 'Delivery Confirmed', "Donor confirmed delivery for request #{$requestId} (Donation #{$req['donation_id']} remaining quantity: {$remQty})");
            setFlashMessage('success', ($remQty <= 0) ? 'Delivery confirmed! All units have been fulfilled and this donation is completed.' : "Delivery confirmed for {$req['requested_quantity']} unit(s)! Remaining available quantity: {$remQty}.");

        } else {
            setFlashMessage('warning', 'Invalid action or request is not in a valid state for this action.');
        }

        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        setFlashMessage('danger', 'Error processing action: ' . $e->getMessage());
    }

    header("Location: " . $baseUrl . "donor/requests.php");
    exit;
}

$tab = sanitize($_GET['tab'] ?? 'items');
if (!in_array($tab, ['items', 'fulfillment'])) {
    $tab = 'items';
}
$statusFilter = sanitize($_GET['status'] ?? 'all');

// Counts for tabs
$countItemPending   = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE donor_id = {$donorId} AND need_id IS NULL AND status = 'pending'")->fetchColumn();
$countItemTotal     = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE donor_id = {$donorId} AND need_id IS NULL")->fetchColumn();
$countFulfillPending = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE donor_id = {$donorId} AND need_id IS NOT NULL AND status = 'pending'")->fetchColumn();
$countFulfillTotal   = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE donor_id = {$donorId} AND need_id IS NOT NULL")->fetchColumn();

// Fetch requests based on active tab
$where  = ["r.donor_id = ?"];
$params = [$donorId];

if ($tab === 'fulfillment') {
    $where[] = "r.need_id IS NOT NULL";
} else {
    $where[] = "r.need_id IS NULL";
}

if ($statusFilter !== 'all' && in_array($statusFilter, ['pending', 'accepted', 'in_transit', 'delivered', 'rejected'])) {
    $where[]  = "r.status = ?";
    $params[] = $statusFilter;
}

$whereClause = implode(' AND ', $where);

$stmt = $pdo->prepare("
    SELECT r.*, d.title AS item_title, d.quantity AS total_available, di.image_path AS primary_image,
           n.title AS need_title, n.quantity_needed, n.quantity_fulfilled,
           o.id AS org_record_id, o.org_name, o.city AS org_city, o.phone AS org_phone, o.causes, o.verification_status,
           u.email AS org_email
    FROM donation_requests r
    JOIN donations d ON r.donation_id = d.id
    LEFT JOIN organization_needs n ON r.need_id = n.id
    LEFT JOIN donation_images di ON d.id = di.donation_id AND di.is_primary = 1
    JOIN organizations o ON r.org_id = o.id
    JOIN users u ON o.user_id = u.id
    WHERE {$whereClause}
    ORDER BY
        CASE r.status
            WHEN 'pending' THEN 1
            WHEN 'accepted' THEN 2
            WHEN 'in_transit' THEN 3
            ELSE 4
        END,
        r.created_at DESC
");
$stmt->execute($params);
$requests = $stmt->fetchAll();

$pageTitle = 'Donation Requests — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="mb-4">
            <div class="eyebrow mb-1"><span class="gold-rule"></span> DONOR PORTAL</div>
            <h1 class="display-6 fw-semibold mb-1">Manage Requests</h1>
            <p class="text-muted small">Manage incoming organization requests for your listed items, and track fulfillment pledges you submitted for organization needs.</p>
        </div>

        <?php displayAlerts(); ?>

        <!-- Category Tabs -->
        <ul class="nav nav-tabs mb-4 border-bottom">
            <li class="nav-item">
                <a class="nav-link <?= ($tab === 'items') ? 'active fw-semibold text-navy' : 'text-muted' ?>" href="<?= $baseUrl ?>donor/requests.php?tab=items">
                    <i class="bi bi-inbox-fill me-1.5 text-gold"></i> Requests for My Donations
                    <?php if ($countItemPending > 0): ?>
                        <span class="badge bg-danger rounded-pill ms-1"><?= $countItemPending ?></span>
                    <?php else: ?>
                        <span class="badge bg-light text-dark border ms-1"><?= $countItemTotal ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= ($tab === 'fulfillment') ? 'active fw-semibold text-navy' : 'text-muted' ?>" href="<?= $baseUrl ?>donor/requests.php?tab=fulfillment">
                    <i class="bi bi-heart-fill me-1.5 text-danger"></i> My Need Fulfillment Requests
                    <?php if ($countFulfillPending > 0): ?>
                        <span class="badge bg-gold text-dark rounded-pill ms-1"><?= $countFulfillPending ?> Pending Review</span>
                    <?php else: ?>
                        <span class="badge bg-light text-dark border ms-1"><?= $countFulfillTotal ?></span>
                    <?php endif; ?>
                </a>
            </li>
        </ul>

        <!-- Filter Pills -->
        <div class="d-flex flex-wrap gap-2 mb-4 align-items-center">
            <span class="small text-muted me-1"><i class="bi bi-funnel me-1"></i>Status:</span>
            <a href="<?= $baseUrl ?>donor/requests.php?tab=<?= $tab ?>&status=all" class="btn btn-sm <?= $statusFilter === 'all' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">All</a>
            <a href="<?= $baseUrl ?>donor/requests.php?tab=<?= $tab ?>&status=pending" class="btn btn-sm <?= $statusFilter === 'pending' ? 'btn-danger' : 'btn-outline-custom' ?> rounded-pill px-3">Pending</a>
            <a href="<?= $baseUrl ?>donor/requests.php?tab=<?= $tab ?>&status=accepted" class="btn btn-sm <?= $statusFilter === 'accepted' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Accepted</a>
            <?php if ($tab === 'items'): ?>
                <a href="<?= $baseUrl ?>donor/requests.php?tab=<?= $tab ?>&status=in_transit" class="btn btn-sm <?= $statusFilter === 'in_transit' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">In Transit</a>
                <a href="<?= $baseUrl ?>donor/requests.php?tab=<?= $tab ?>&status=delivered" class="btn btn-sm <?= $statusFilter === 'delivered' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Delivered</a>
            <?php endif; ?>
            <a href="<?= $baseUrl ?>donor/requests.php?tab=<?= $tab ?>&status=rejected" class="btn btn-sm <?= $statusFilter === 'rejected' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Declined</a>
        </div>

        <!-- Requests List -->
        <div class="d-flex flex-column gap-3">
            <?php if (empty($requests)): ?>
                <div class="custom-card p-5 text-center text-muted">
                    <i class="bi bi-inbox fs-1 d-block mb-3 text-gold"></i>
                    <h5 class="fw-semibold">No requests found</h5>
                    <?php if ($tab === 'fulfillment'): ?>
                        <p class="small mb-3">You have not submitted any fulfillment requests matching this filter.</p>
                        <a href="<?= $baseUrl ?>needs.php" class="btn btn-gold btn-sm"><i class="bi bi-heart me-1"></i> Browse Needs Board</a>
                    <?php else: ?>
                        <p class="small mb-3">Organizations have not yet submitted requests for your donation items matching this filter.</p>
                        <a href="<?= $baseUrl ?>donor/add-donation.php" class="btn btn-gold btn-sm">List an Item to Donate</a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <?php foreach ($requests as $req): ?>
                    <?php
                        $badgeClass = 'badge-warning';
                        $statusText = 'Pending Review';
                        if ($req['status'] === 'accepted') {
                            $badgeClass = 'badge-success';
                            $statusText = 'Accepted';
                        } elseif ($req['status'] === 'in_transit') {
                            $badgeClass = 'badge-navy';
                            $statusText = 'In Transit';
                        } elseif ($req['status'] === 'delivered') {
                            $badgeClass = 'badge-success';
                            $statusText = 'Delivered';
                        } elseif ($req['status'] === 'rejected') {
                            $badgeClass = 'badge-neutral';
                            $statusText = 'Declined';
                        }

                        $imgSrc = !empty($req['primary_image'])
                            ? $baseUrl . $req['primary_image']
                            : $baseUrl . 'assets/images/categories/clothing.jpg';

                        $displayTitle = !empty($req['need_title']) ? $req['need_title'] : $req['item_title'];
                    ?>
                    <div class="custom-card p-4">
                        <div class="d-flex flex-column flex-md-row justify-content-between align-items-start gap-4">
                            <!-- Left: Details -->
                            <div class="d-flex align-items-start gap-3 flex-grow-1">
                                <img src="<?= $imgSrc ?>" alt="<?= e($displayTitle) ?>" class="rounded-3 object-fit-cover d-none d-sm-block" width="70" height="70">
                                <div>
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                        <h3 class="h5 fw-semibold mb-0">
                                            <?php if (!empty($req['need_id'])): ?>
                                                <span class="text-dark">Fulfillment for: "<?= e($displayTitle) ?>"</span>
                                            <?php else: ?>
                                                <a href="<?= $baseUrl ?>donation-details.php?id=<?= $req['donation_id'] ?>" class="text-dark text-decoration-none hover-gold">
                                                    <?= e($displayTitle) ?>
                                                </a>
                                            <?php endif; ?>
                                        </h3>
                                        <span class="badge-custom <?= $badgeClass ?>"><?= e($statusText) ?></span>
                                    </div>

                                    <div class="small mb-2">
                                        <strong class="text-dark">Organization:</strong>
                                        <a href="<?= $baseUrl ?>organization-details.php?id=<?= $req['org_record_id'] ?>" class="text-dark fw-semibold text-decoration-none hover-gold">
                                            <?= e($req['org_name']) ?>
                                        </a>
                                        <span class="text-muted ms-1">(<?= e($req['org_city']) ?>)</span>
                                        <?php if ($req['verification_status'] === 'approved'): ?>
                                            <span class="badge bg-success text-white ms-1" style="font-size:0.65rem;">Verified</span>
                                        <?php endif; ?>
                                    </div>

                                    <div class="p-3 bg-light rounded-3 mb-2 small text-muted">
                                        <strong><?= ($tab === 'fulfillment') ? 'Your Fulfillment Offer Message:' : "Organization's Message:" ?></strong><br>
                                        "<?= nl2br(e($req['message'])) ?>"
                                    </div>

                                    <div class="d-flex flex-wrap gap-3 small text-muted">
                                        <span><i class="bi bi-box-seam me-1"></i> Qty: <strong><?= e($req['requested_quantity']) ?></strong></span>
                                        <?php if (!empty($req['delivery_type'])): ?>
                                            <span><i class="bi bi-truck me-1"></i> Delivery: <strong><?= ucfirst(e($req['delivery_type'])) ?></strong></span>
                                        <?php endif; ?>
                                        <span><i class="bi bi-clock me-1"></i> Submitted: <?= timeAgo($req['created_at']) ?></span>
                                        <?php if (!empty($req['org_phone'])): ?>
                                            <span><i class="bi bi-telephone me-1"></i> <?= e($req['org_phone']) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($req['org_email'])): ?>
                                            <span><i class="bi bi-envelope me-1"></i> <?= e($req['org_email']) ?></span>
                                        <?php endif; ?>
                                    </div>

                                    <?php if (!empty($req['donor_notes'])): ?>
                                        <div class="p-3 bg-parchment rounded-3 mb-2 small text-dark mt-2">
                                            <strong><i class="bi bi-chat-left-quote me-1 text-gold"></i> <?= ($tab === 'fulfillment') ? "Organization's Response:" : "Your Response:" ?></strong><br>
                                            <?= nl2br(e($req['donor_notes'])) ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <!-- Right: Actions or Status View -->
                            <div class="flex-shrink-0 text-md-end">
                                <?php if ($tab === 'fulfillment'): ?>
                                    <!-- TAB 2: Fulfillment Status for Donor (Organization decides; Donor cannot accept/reject) -->
                                    <?php if ($req['status'] === 'pending'): ?>
                                        <div class="text-center text-md-end">
                                            <span class="badge badge-warning px-3 py-2 text-dark">
                                                <i class="bi bi-hourglass-split me-1"></i> Pending Organization Review
                                            </span>
                                            <div class="small text-muted mt-2" style="font-size:0.75rem;">
                                                The organization is reviewing your request.
                                            </div>
                                        </div>
                                    <?php elseif ($req['status'] === 'accepted'): ?>
                                        <div class="text-center text-md-end">
                                            <span class="badge bg-success text-white px-3 py-2">
                                                <i class="bi bi-check-circle me-1"></i> Accepted by Organization
                                            </span>
                                            <?php if (!empty($req['response_date'])): ?>
                                                <div class="small text-muted mt-1" style="font-size:0.72rem;">
                                                    Accepted <?= timeAgo($req['response_date']) ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif ($req['status'] === 'rejected'): ?>
                                        <div class="text-center text-md-end">
                                            <span class="badge bg-secondary text-white px-3 py-2">
                                                <i class="bi bi-x-circle me-1"></i> Declined by Organization
                                            </span>
                                        </div>
                                    <?php endif; ?>

                                <?php else: ?>
                                    <!-- TAB 1: Item Request Actions (Donor manages accept/decline) -->
                                    <?php if ($req['status'] === 'pending'): ?>
                                        <div class="d-flex flex-column gap-2">
                                            <button type="button" class="btn btn-gold btn-sm px-3"
                                                    data-bs-toggle="modal" data-bs-target="#acceptModal<?= $req['id'] ?>">
                                                <i class="bi bi-check-lg me-1"></i> Accept Request
                                            </button>
                                            <button type="button" class="btn btn-outline-custom btn-sm px-3 text-danger"
                                                    data-bs-toggle="modal" data-bs-target="#declineModal<?= $req['id'] ?>">
                                                <i class="bi bi-x-lg me-1"></i> Decline
                                            </button>
                                        </div>

                                        <!-- Accept Modal -->
                                        <div class="modal fade" id="acceptModal<?= $req['id'] ?>" tabindex="-1" aria-hidden="true">
                                            <div class="modal-dialog modal-dialog-centered">
                                                <div class="modal-content border-0 shadow-lg rounded-4 text-start">
                                                    <div class="modal-header border-bottom bg-parchment">
                                                        <h5 class="modal-title font-display fw-semibold">Accept Request #<?= $req['id'] ?></h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                    </div>
                                                    <form method="POST" action="<?= $baseUrl ?>donor/requests.php?tab=items">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="request_id" value="<?= $req['id'] ?>">
                                                        <input type="hidden" name="action" value="accept">
                                                        <div class="modal-body p-4">
                                                            <p class="small text-muted mb-3">Accepting request for <strong><?= e($req['item_title']) ?></strong> from <strong><?= e($req['org_name']) ?></strong>.</p>
                                                            <div class="mb-3">
                                                                <label class="form-label small fw-semibold text-muted">Note / Instructions for Organization (Optional)</label>
                                                                <textarea name="donor_note" class="form-control form-control-custom" rows="3" placeholder="Provide pickup hours, contact info, or any special instructions..."></textarea>
                                                            </div>
                                                        </div>
                                                        <div class="modal-footer border-top p-3 bg-light">
                                                            <button type="button" class="btn btn-outline-custom btn-sm" data-bs-dismiss="modal">Cancel</button>
                                                            <button type="submit" class="btn btn-gold btn-sm px-4">Confirm Acceptance</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Decline Modal -->
                                        <div class="modal fade" id="declineModal<?= $req['id'] ?>" tabindex="-1" aria-hidden="true">
                                            <div class="modal-dialog modal-dialog-centered">
                                                <div class="modal-content border-0 shadow-lg rounded-4 text-start">
                                                    <div class="modal-header border-bottom bg-parchment">
                                                        <h5 class="modal-title font-display fw-semibold text-danger">Decline Request #<?= $req['id'] ?></h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                    </div>
                                                    <form method="POST" action="<?= $baseUrl ?>donor/requests.php?tab=items">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="request_id" value="<?= $req['id'] ?>">
                                                        <input type="hidden" name="action" value="decline">
                                                        <div class="modal-body p-4">
                                                            <p class="small text-muted mb-3">Declining request for <strong><?= e($req['item_title']) ?></strong> from <strong><?= e($req['org_name']) ?></strong>.</p>
                                                            <div class="mb-3">
                                                                <label class="form-label small fw-semibold text-muted">Reason for Declining (Optional)</label>
                                                                <textarea name="donor_note" class="form-control form-control-custom" rows="3" placeholder="Explain why the request cannot be fulfilled..."></textarea>
                                                            </div>
                                                        </div>
                                                        <div class="modal-footer border-top p-3 bg-light">
                                                            <button type="button" class="btn btn-outline-custom btn-sm" data-bs-dismiss="modal">Cancel</button>
                                                            <button type="submit" class="btn btn-danger btn-sm px-4">Decline Request</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>

                                    <?php elseif ($req['status'] === 'accepted'): ?>
                                        <div class="d-flex flex-column gap-2">
                                            <form method="POST" action="<?= $baseUrl ?>donor/requests.php?tab=items">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="request_id" value="<?= $req['id'] ?>">
                                                <input type="hidden" name="action" value="mark_in_transit">
                                                <button type="submit" class="btn btn-navy btn-sm px-3 w-100">
                                                    <i class="bi bi-truck me-1"></i> Mark In Transit
                                                </button>
                                            </form>
                                            <form method="POST" action="<?= $baseUrl ?>donor/requests.php?tab=items">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="request_id" value="<?= $req['id'] ?>">
                                                <input type="hidden" name="action" value="confirm_delivered">
                                                <button type="submit" class="btn btn-gold btn-sm px-3 w-100" onclick="return confirm('Confirm that this donation has been handed over to the organization?');">
                                                    <i class="bi bi-check2-circle me-1"></i> Confirm Delivered
                                                </button>
                                            </form>
                                        </div>
                                    <?php elseif ($req['status'] === 'in_transit'): ?>
                                        <form method="POST" action="<?= $baseUrl ?>donor/requests.php?tab=items">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="request_id" value="<?= $req['id'] ?>">
                                            <input type="hidden" name="action" value="confirm_delivered">
                                            <button type="submit" class="btn btn-gold btn-sm px-3" onclick="return confirm('Confirm delivery to the organization?');">
                                                <i class="bi bi-check2-circle me-1"></i> Confirm Delivered
                                            </button>
                                        </form>
                                    <?php elseif ($req['status'] === 'delivered'): ?>
                                        <span class="text-success small fw-semibold"><i class="bi bi-check-all fs-5 me-1"></i> Completed</span>
                                    <?php elseif ($req['status'] === 'rejected'): ?>
                                        <span class="text-muted small fw-semibold"><i class="bi bi-x-circle me-1"></i> Declined</span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
