<?php
/**
 * Smart Donation - Unified Donor Requests & Delivery Tracking
 * Combines submitted fulfillment requests management and live delivery tracking into one seamless, modern portal.
 *
 * Supported Sections:
 * - Active Requests (Actionable: Pending Review + Ready to Ship)
 * - Ready to Ship (Accepted by Organization, awaiting donor shipment)
 * - In Transit (Shipped & En Route to Organization)
 * - Completed (Handover confirmed & completed)
 * - Under Review (Submitted offers awaiting Organization review)
 * - Declined (Declined by Organization or Cancelled)
 * - All Requests (Complete history)
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireDonor();

// Prevent caching for real-time status updates
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");

$user = currentUser();
$donorId = (int)$user['id'];
$baseUrl = getBaseUrl();

// Automatically sync any fulfilled needs
syncFulfilledNeeds($pdo);

// ── Handle Donor Actions (POST only, CSRF verified) ──────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed (CSRF). Action aborted.');
        header("Location: " . $baseUrl . "donor/my-requests.php");
        exit;
    }

    $action = $_POST['action'];
    $requestId = (int)($_POST['request_id'] ?? 0);

    // Verify request ownership
    $stmtCheck = $pdo->prepare("
        SELECT r.*, n.title AS need_title, d.title AS donation_title, o.user_id AS org_user_id, o.org_name
        FROM donation_requests r
        LEFT JOIN organization_needs n ON r.need_id = n.id
        LEFT JOIN donations d ON r.donation_id = d.id
        JOIN organizations o ON r.org_id = o.id
        WHERE r.id = ? AND r.donor_id = ?
    ");
    $stmtCheck->execute([$requestId, $donorId]);
    $targetReq = $stmtCheck->fetch(PDO::FETCH_ASSOC);

    if (!$targetReq) {
        setFlashMessage('danger', 'Unauthorized: Request not found or access denied.');
        header("Location: " . $baseUrl . "donor/my-requests.php");
        exit;
    }

    $targetTitle = !empty($targetReq['need_title']) ? $targetReq['need_title'] : (!empty($targetReq['donation_title']) ? $targetReq['donation_title'] : 'Items');

    // 1. Mark as Shipped / Start Delivery
    if ($action === 'mark_shipped') {
        if ($targetReq['status'] === 'completed' || $targetReq['status'] === 'delivered') {
            setFlashMessage('warning', 'Action not allowed: This fulfillment request has already been completed.');
            header("Location: " . $baseUrl . "donor/my-requests.php?section=completed");
            exit;
        }

        if ($targetReq['status'] !== 'accepted') {
            setFlashMessage('warning', 'Only accepted fulfillment requests can be marked as shipped.');
            header("Location: " . $baseUrl . "donor/my-requests.php");
            exit;
        }

        try {
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE donation_requests SET status = 'in_transit', shipped_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$requestId]);
            recordRequestStatusHistory($pdo, $requestId, 'accepted', 'in_transit', $donorId, 'Donor marked fulfillment items as shipped / started delivery');
            createNotification(
                $pdo,
                (int)$targetReq['org_user_id'],
                'Fulfillment Delivery Started',
                "Donor {$user['name']} has started delivering {$targetReq['requested_quantity']} item(s) for: \"{$targetTitle}\".",
                'organization/my-requests.php?tab=fulfillment',
                'status_change'
            );
            logActivity($pdo, $donorId, 'Fulfillment Shipped', "Marked request #{$requestId} for {$targetTitle} as in transit");
            $pdo->commit();
            setFlashMessage('success', 'Items marked as shipped! The organization has been notified that delivery is in transit. This request has moved to the In Transit section.');
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log("Error marking shipped: " . $e->getMessage());
            setFlashMessage('danger', 'Could not update delivery status. Please try again.');
        }
        header("Location: " . $baseUrl . "donor/my-requests.php?section=in_transit");
        exit;

    // 2. Report Delivery Problem
    } elseif ($action === 'report_delivery_problem') {
        if ($targetReq['status'] === 'completed' || $targetReq['status'] === 'delivered') {
            setFlashMessage('warning', 'Action not allowed: Delivery problems cannot be reported on completed fulfillment requests.');
            header("Location: " . $baseUrl . "donor/my-requests.php?section=completed");
            exit;
        }

        if (!in_array($targetReq['status'], ['accepted', 'in_transit'])) {
            setFlashMessage('warning', 'Action not allowed: Delivery issues can only be reported for accepted or in-transit requests.');
            header("Location: " . $baseUrl . "donor/my-requests.php");
            exit;
        }

        $problemDesc = sanitize($_POST['description'] ?? '');
        if (empty($problemDesc)) {
            setFlashMessage('danger', 'Please provide a detailed description of the delivery problem.');
            header("Location: " . $baseUrl . "donor/my-requests.php");
            exit;
        }

        try {
            $pdo->beginTransaction();
            $issueId = createDeliveryIssue($pdo, $requestId, $donorId, 'donor', 'delivery_problem', $problemDesc);
            createNotification(
                $pdo,
                (int)$targetReq['org_user_id'],
                'Delivery Problem Reported',
                "Donor {$user['name']} reported a delivery problem for request #{$requestId} (\"{$targetTitle}\"): " . mb_substr($problemDesc, 0, 70),
                'organization/my-requests.php?tab=fulfillment',
                'request'
            );
            logActivity($pdo, $donorId, 'Delivery Problem Reported', "Reported delivery problem on request #{$requestId}");
            $pdo->commit();
            setFlashMessage('warning', 'Delivery problem reported. The organization has been notified.');
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log("Error reporting delivery problem: " . $e->getMessage());
            setFlashMessage('danger', 'Could not report problem. Please try again.');
        }
        header("Location: " . $baseUrl . "donor/my-requests.php?section=in_transit");
        exit;

    // 3. Reply to Delivery Issue
    } elseif ($action === 'reply_delivery_issue') {
        if (!in_array($targetReq['status'], ['accepted', 'in_transit'])) {
            setFlashMessage('warning', 'Action not allowed: Cannot reply to delivery issues unless the request is accepted or in transit.');
            header("Location: " . $baseUrl . "donor/my-requests.php");
            exit;
        }

        $issueId = (int)($_POST['issue_id'] ?? 0);
        $stmtIss = $pdo->prepare("SELECT id, status FROM delivery_issues WHERE id = ? AND request_id = ?");
        $stmtIss->execute([$issueId, $requestId]);
        $issueRow = $stmtIss->fetch(PDO::FETCH_ASSOC);

        if (!$issueRow || $issueRow['status'] !== 'open') {
            setFlashMessage('warning', 'Action not allowed: Delivery issue not found or is already resolved.');
            header("Location: " . $baseUrl . "donor/my-requests.php");
            exit;
        }

        $replyMsg = sanitize($_POST['message'] ?? '');
        if (empty($replyMsg)) {
            setFlashMessage('danger', 'Please enter a message to reply.');
            header("Location: " . $baseUrl . "donor/my-requests.php");
            exit;
        }

        addDeliveryIssueReply($pdo, $issueId, $donorId, 'donor', $replyMsg);
        createNotification(
            $pdo,
            (int)$targetReq['org_user_id'],
            'Delivery Issue Update',
            "Donor {$user['name']} replied on delivery issue for request #{$requestId}.",
            'organization/my-requests.php?tab=fulfillment',
            'status_change'
        );
        setFlashMessage('success', 'Reply posted successfully.');
        header("Location: " . $baseUrl . "donor/my-requests.php");
        exit;

    // 4. Resolve Delivery Issue
    } elseif ($action === 'resolve_delivery_issue') {
        if (!in_array($targetReq['status'], ['accepted', 'in_transit'])) {
            setFlashMessage('warning', 'Action not allowed: Cannot resolve delivery issues unless the request is accepted or in transit.');
            header("Location: " . $baseUrl . "donor/my-requests.php");
            exit;
        }

        $issueId = (int)($_POST['issue_id'] ?? 0);
        $stmtIss = $pdo->prepare("SELECT id, status FROM delivery_issues WHERE id = ? AND request_id = ?");
        $stmtIss->execute([$issueId, $requestId]);
        $issueRow = $stmtIss->fetch(PDO::FETCH_ASSOC);

        if (!$issueRow || $issueRow['status'] !== 'open') {
            setFlashMessage('warning', 'Action not allowed: Delivery issue not found or is already resolved.');
            header("Location: " . $baseUrl . "donor/my-requests.php");
            exit;
        }

        $resNotes = sanitize($_POST['resolution_notes'] ?? '');
        resolveDeliveryIssue($pdo, $issueId, $resNotes ?: 'Resolved by donor');
        createNotification(
            $pdo,
            (int)$targetReq['org_user_id'],
            'Delivery Issue Resolved',
            "Donor {$user['name']} marked the delivery problem for request #{$requestId} as resolved.",
            'organization/my-requests.php?tab=fulfillment',
            'status_change'
        );
        setFlashMessage('success', 'Delivery issue marked as resolved! Workflow may proceed.');
        header("Location: " . $baseUrl . "donor/my-requests.php");
        exit;
    }
}

// ── Filter & Section Parameters ──────────────────────────────────────────────
$rawFilter = sanitize($_GET['section'] ?? $_GET['status'] ?? 'active');
$search = sanitize($_GET['q'] ?? '');

// Normalize section
$section = 'active';
if (in_array($rawFilter, ['active', 'ready_to_ship', 'accepted', 'in_transit', 'completed', 'delivered', 'under_review', 'pending', 'declined', 'rejected', 'all'])) {
    if ($rawFilter === 'accepted') $section = 'ready_to_ship';
    elseif ($rawFilter === 'pending') $section = 'under_review';
    elseif ($rawFilter === 'delivered') $section = 'completed';
    elseif ($rawFilter === 'rejected') $section = 'declined';
    else $section = $rawFilter;
}

// Compute accurate counts directly from DB
$countPending = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE donor_id = {$donorId} AND status = 'pending'")->fetchColumn();
$countAccepted = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE donor_id = {$donorId} AND status = 'accepted'")->fetchColumn();
$countActive = $countPending + $countAccepted;
$countInTransit = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE donor_id = {$donorId} AND status = 'in_transit'")->fetchColumn();
$countCompleted = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE donor_id = {$donorId} AND status IN ('completed', 'delivered')")->fetchColumn();
$countDeclined = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE donor_id = {$donorId} AND status IN ('rejected', 'cancelled')")->fetchColumn();
$countAll = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE donor_id = {$donorId}")->fetchColumn();

// Build WHERE query
$where = ["r.donor_id = ?"];
$params = [$donorId];

switch ($section) {
    case 'ready_to_ship':
        $where[] = "r.status = 'accepted'";
        break;
    case 'in_transit':
        $where[] = "r.status = 'in_transit'";
        break;
    case 'completed':
        $where[] = "r.status IN ('completed', 'delivered')";
        break;
    case 'under_review':
        $where[] = "r.status = 'pending'";
        break;
    case 'declined':
        $where[] = "r.status IN ('rejected', 'cancelled')";
        break;
    case 'all':
        // No status constraint
        break;
    case 'active':
    default:
        $section = 'active';
        // Active requests awaiting donor/org action: pending review or accepted ready to ship.
        // Once marked as shipped, the request leaves this pending-action list and moves to In Transit!
        $where[] = "r.status IN ('pending', 'accepted')";
        break;
}

if (!empty($search)) {
    $where[] = "(n.title LIKE ? OR d.title LIKE ? OR o.org_name LIKE ? OR r.message LIKE ? OR r.delivery_address LIKE ? OR r.contact_phone LIKE ?)";
    $like = "%{$search}%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

$whereClause = implode(' AND ', $where);

// Fetch requests with complete relationships across donation_requests, organization_needs, donations, organizations, and categories
$sql = "
    SELECT r.*, 
           n.title AS need_title, n.quantity_needed, n.quantity_fulfilled, n.status AS need_status, n.urgency AS need_urgency,
           n.location AS need_location, n.city AS need_city,
           d.title AS donation_title, d.quantity AS donation_quantity, d.condition_state AS donation_condition,
           o.id AS org_record_id, o.org_name, o.city AS org_city, o.address AS org_address, o.phone AS org_phone, o.verification_status AS org_verification,
           o.user_id AS org_user_id,
           COALESCE(c_need.name, c_don.name, 'General') AS category_name,
           COALESCE(c_need.icon, c_don.icon, 'bi-box-seam') AS category_icon,
           u_org.email AS org_email
    FROM donation_requests r
    LEFT JOIN organization_needs n ON r.need_id = n.id
    LEFT JOIN donations d ON r.donation_id = d.id
    LEFT JOIN organizations o ON r.org_id = o.id
    LEFT JOIN categories c_need ON n.category_id = c_need.id
    LEFT JOIN categories c_don ON d.category_id = c_don.id
    LEFT JOIN users u_org ON o.user_id = u_org.id
    WHERE {$whereClause}
    ORDER BY 
        CASE r.status 
            WHEN 'accepted' THEN 1 
            WHEN 'in_transit' THEN 2 
            WHEN 'pending' THEN 3 
            WHEN 'delivered' THEN 4 
            WHEN 'completed' THEN 5 
            ELSE 6 
        END,
        r.created_at DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Preload history and issues keyed strictly by request ID
$requestHistories = [];
$requestIssues = [];
foreach ($requests as $rq) {
    $rId = (int)$rq['id'];
    $requestHistories[$rId] = getRequestStatusHistory($pdo, $rId);
    $requestIssues[$rId] = getDeliveryIssuesForRequest($pdo, $rId);
}

$pageTitle = 'My Requests & Delivery Tracking — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">

        <!-- Top Header & Hero -->
        <div class="mb-4">
            <div class="eyebrow mb-1"><span class="gold-rule"></span> DONOR PORTAL · FULFILLMENT & TRACKING</div>
            <div>
                <h1 class="display-6 fw-bold mb-1 text-dark">My Requests & Delivery Tracking</h1>
                <p class="text-muted small mb-0">Track and manage your submitted fulfillment offers, handover arrangements, and delivery progress in one place.</p>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <!-- Statistics Cards Grid (6 Clean Cards) -->
        <div class="row g-3 mb-4">
            <!-- 1. Active Requests -->
            <div class="col-6 col-md-4 col-xl-2">
                <a href="<?= $baseUrl ?>donor/my-requests.php?section=active" class="text-decoration-none">
                    <div class="custom-card p-3 h-100 shadow-sm border <?= $section === 'active' ? 'shadow' : '' ?>" style="border-left: 3px solid var(--gold, #D99A20) !important; background:#fff; transition:box-shadow .18s;">
                        <div class="d-flex align-items-center justify-content-between">
                            <div class="min-w-0">
                                <span class="text-muted text-uppercase fw-semibold d-block text-truncate" style="font-size:0.68rem; letter-spacing:0.04em;">Active</span>
                                <h3 class="fw-bold mb-0 mt-1" style="color:#172337;"><?= $countActive ?></h3>
                                <span class="text-muted d-block text-truncate" style="font-size:0.68rem;"><?= $countAccepted ?> ready · <?= $countPending ?> review</span>
                            </div>
                            <div class="rounded-circle p-2 flex-shrink-0" style="background:rgba(217,154,32,0.12);">
                                <i class="bi bi-hourglass-split" style="color:#D99A20; font-size:1.1rem;"></i>
                            </div>
                        </div>
                    </div>
                </a>
            </div>

            <!-- 2. Ready to Ship -->
            <div class="col-6 col-md-4 col-xl-2">
                <a href="<?= $baseUrl ?>donor/my-requests.php?section=ready_to_ship" class="text-decoration-none">
                    <div class="custom-card p-3 h-100 shadow-sm border <?= $section === 'ready_to_ship' ? 'shadow' : '' ?>" style="border-left: 3px solid #172337 !important; background:#fff; transition:box-shadow .18s;">
                        <div class="d-flex align-items-center justify-content-between">
                            <div class="min-w-0">
                                <span class="text-muted text-uppercase fw-semibold d-block text-truncate" style="font-size:0.68rem; letter-spacing:0.04em;">Ready to Ship</span>
                                <h3 class="fw-bold mb-0 mt-1" style="color:#172337;"><?= $countAccepted ?></h3>
                                <span class="text-muted d-block text-truncate" style="font-size:0.68rem;">Awaiting dispatch</span>
                            </div>
                            <div class="rounded-circle p-2 flex-shrink-0" style="background:rgba(23,35,55,0.09);">
                                <i class="bi bi-box-seam" style="color:#172337; font-size:1.1rem;"></i>
                            </div>
                        </div>
                    </div>
                </a>
            </div>

            <!-- 3. In Transit -->
            <div class="col-6 col-md-4 col-xl-2">
                <a href="<?= $baseUrl ?>donor/my-requests.php?section=in_transit" class="text-decoration-none">
                    <div class="custom-card p-3 h-100 shadow-sm border <?= $section === 'in_transit' ? 'shadow' : '' ?>" style="border-left: 3px solid #5b8db8 !important; background:#fff; transition:box-shadow .18s;">
                        <div class="d-flex align-items-center justify-content-between">
                            <div class="min-w-0">
                                <span class="text-muted text-uppercase fw-semibold d-block text-truncate" style="font-size:0.68rem; letter-spacing:0.04em;">In Transit</span>
                                <h3 class="fw-bold mb-0 mt-1" style="color:#172337;"><?= $countInTransit ?></h3>
                                <span class="text-muted d-block text-truncate" style="font-size:0.68rem;">Shipped &amp; en route</span>
                            </div>
                            <div class="rounded-circle p-2 flex-shrink-0" style="background:rgba(91,141,184,0.12);">
                                <i class="bi bi-truck" style="color:#5b8db8; font-size:1.1rem;"></i>
                            </div>
                        </div>
                    </div>
                </a>
            </div>

            <!-- 4. Completed -->
            <div class="col-6 col-md-4 col-xl-2">
                <a href="<?= $baseUrl ?>donor/my-requests.php?section=completed" class="text-decoration-none">
                    <div class="custom-card p-3 h-100 shadow-sm border <?= $section === 'completed' ? 'shadow' : '' ?>" style="border-left: 3px solid #4a8c6a !important; background:#fff; transition:box-shadow .18s;">
                        <div class="d-flex align-items-center justify-content-between">
                            <div class="min-w-0">
                                <span class="text-muted text-uppercase fw-semibold d-block text-truncate" style="font-size:0.68rem; letter-spacing:0.04em;">Completed</span>
                                <h3 class="fw-bold mb-0 mt-1" style="color:#172337;"><?= $countCompleted ?></h3>
                                <span class="text-muted d-block text-truncate" style="font-size:0.68rem;">Receipt confirmed</span>
                            </div>
                            <div class="rounded-circle p-2 flex-shrink-0" style="background:rgba(74,140,106,0.12);">
                                <i class="bi bi-check-circle-fill" style="color:#4a8c6a; font-size:1.1rem;"></i>
                            </div>
                        </div>
                    </div>
                </a>
            </div>

            <!-- 5. Under Review -->
            <div class="col-6 col-md-4 col-xl-2">
                <a href="<?= $baseUrl ?>donor/my-requests.php?section=under_review" class="text-decoration-none">
                    <div class="custom-card p-3 h-100 shadow-sm border <?= $section === 'under_review' ? 'shadow' : '' ?>" style="border-left: 3px solid #9b8ea0 !important; background:#fff; transition:box-shadow .18s;">
                        <div class="d-flex align-items-center justify-content-between">
                            <div class="min-w-0">
                                <span class="text-muted text-uppercase fw-semibold d-block text-truncate" style="font-size:0.68rem; letter-spacing:0.04em;">Under Review</span>
                                <h3 class="fw-bold mb-0 mt-1" style="color:#172337;"><?= $countPending ?></h3>
                                <span class="text-muted d-block text-truncate" style="font-size:0.68rem;">Awaiting org check</span>
                            </div>
                            <div class="rounded-circle p-2 flex-shrink-0" style="background:rgba(155,142,160,0.12);">
                                <i class="bi bi-clock-history" style="color:#9b8ea0; font-size:1.1rem;"></i>
                            </div>
                        </div>
                    </div>
                </a>
            </div>

            <!-- 6. Declined -->
            <div class="col-6 col-md-4 col-xl-2">
                <a href="<?= $baseUrl ?>donor/my-requests.php?section=declined" class="text-decoration-none">
                    <div class="custom-card p-3 h-100 shadow-sm border <?= $section === 'declined' ? 'shadow' : '' ?>" style="border-left: 3px solid #b05b5b !important; background:#fff; transition:box-shadow .18s;">
                        <div class="d-flex align-items-center justify-content-between">
                            <div class="min-w-0">
                                <span class="text-muted text-uppercase fw-semibold d-block text-truncate" style="font-size:0.68rem; letter-spacing:0.04em;">Declined</span>
                                <h3 class="fw-bold mb-0 mt-1" style="color:#172337;"><?= $countDeclined ?></h3>
                                <span class="text-muted d-block text-truncate" style="font-size:0.68rem;">Cancelled/unresolved</span>
                            </div>
                            <div class="rounded-circle p-2 flex-shrink-0" style="background:rgba(176,91,91,0.12);">
                                <i class="bi bi-x-circle-fill" style="color:#b05b5b; font-size:1.1rem;"></i>
                            </div>
                        </div>
                    </div>
                </a>
            </div>
        </div>

        <!-- Filter Tabs & Search Controls -->
        <div class="custom-card p-3 p-md-4 mb-4 shadow-sm border rounded-4">
            <div class="d-flex flex-column flex-lg-row justify-content-between align-items-stretch align-items-lg-center gap-3">
                <!-- Section Filter Pills -->
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <span class="small text-muted fw-semibold me-1"><i class="bi bi-funnel me-1"></i>Section:</span>
                    
                    <a href="<?= $baseUrl ?>donor/my-requests.php?section=active<?= !empty($search) ? '&q=' . urlencode($search) : '' ?>" 
                       class="btn btn-sm <?= $section === 'active' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">
                        <i class="bi bi-lightning-charge-fill me-1"></i>Active (<?= $countActive ?>)
                    </a>

                    <a href="<?= $baseUrl ?>donor/my-requests.php?section=ready_to_ship<?= !empty($search) ? '&q=' . urlencode($search) : '' ?>" 
                       class="btn btn-sm <?= $section === 'ready_to_ship' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">
                        <i class="bi bi-box-seam me-1"></i>Ready to Ship (<?= $countAccepted ?>)
                    </a>

                    <a href="<?= $baseUrl ?>donor/my-requests.php?section=in_transit<?= !empty($search) ? '&q=' . urlencode($search) : '' ?>" 
                       class="btn btn-sm <?= $section === 'in_transit' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">
                        <i class="bi bi-truck me-1"></i>In Transit (<?= $countInTransit ?>)
                    </a>

                    <a href="<?= $baseUrl ?>donor/my-requests.php?section=completed<?= !empty($search) ? '&q=' . urlencode($search) : '' ?>" 
                       class="btn btn-sm <?= $section === 'completed' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">
                        <i class="bi bi-check2-all me-1"></i>Completed (<?= $countCompleted ?>)
                    </a>

                    <a href="<?= $baseUrl ?>donor/my-requests.php?section=under_review<?= !empty($search) ? '&q=' . urlencode($search) : '' ?>" 
                       class="btn btn-sm <?= $section === 'under_review' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">
                        <i class="bi bi-hourglass-split me-1"></i>Under Review (<?= $countPending ?>)
                    </a>

                    <a href="<?= $baseUrl ?>donor/my-requests.php?section=declined<?= !empty($search) ? '&q=' . urlencode($search) : '' ?>" 
                       class="btn btn-sm <?= $section === 'declined' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">
                        <i class="bi bi-x-circle me-1"></i>Declined (<?= $countDeclined ?>)
                    </a>

                    <a href="<?= $baseUrl ?>donor/my-requests.php?section=all<?= !empty($search) ? '&q=' . urlencode($search) : '' ?>" 
                       class="btn btn-sm <?= $section === 'all' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">
                        All (<?= $countAll ?>)
                    </a>
                </div>

                <!-- Search Input Form -->
                <form method="GET" action="<?= $baseUrl ?>donor/my-requests.php" class="d-flex gap-2 flex-grow-1 flex-lg-grow-0" style="min-width: 0;">
                    <?php if ($section !== 'active'): ?>
                        <input type="hidden" name="section" value="<?= e($section) ?>">
                    <?php endif; ?>
                    <div class="input-group input-group-sm flex-nowrap" style="min-width: 220px; max-width: 320px;">
                        <span class="input-group-text bg-white border-end-0 text-muted"><i class="bi bi-search"></i></span>
                        <input type="text" name="q" value="<?= e($search) ?>" class="form-control form-control-custom border-start-0" placeholder="Search need, org, address...">
                        <button class="btn btn-navy px-3" type="submit">Search</button>
                    </div>
                    <?php if (!empty($search)): ?>
                        <a href="<?= $baseUrl ?>donor/my-requests.php?section=<?= e($section) ?>" class="btn btn-outline-secondary btn-sm d-flex align-items-center" title="Clear search">
                            <i class="bi bi-x-lg"></i>
                        </a>
                    <?php endif; ?>
                </form>
            </div>
        </div>

        <!-- Requests List Container -->
        <div class="d-flex flex-column gap-4">
            <?php if (empty($requests)): ?>
                <div class="custom-card p-5 text-center text-muted shadow-sm border rounded-4">
                    <i class="bi bi-inbox fs-1 d-block mb-3 text-gold"></i>
                    <h5 class="fw-semibold text-dark mb-1">No requests found</h5>
                    <?php if ($section === 'active'): ?>
                        <p class="small text-muted mb-3">You have no active fulfillment requests requiring action. Dispatched deliveries can be viewed in the <a href="<?= $baseUrl ?>donor/my-requests.php?section=in_transit" class="text-primary fw-semibold">In Transit</a> section.</p>
                    <?php else: ?>
                        <p class="small text-muted mb-3">No fulfillment requests match the selected section "<?= e(ucwords(str_replace('_', ' ', $section))) ?>"<?= !empty($search) ? ' and search query' : '' ?>.</p>
                    <?php endif; ?>
                    <div class="d-flex justify-content-center gap-2">
                        <a href="<?= $baseUrl ?>needs.php" class="btn btn-gold btn-sm px-3"><i class="bi bi-heart me-1"></i> Browse Needs Board</a>
                        <a href="<?= $baseUrl ?>donor/my-requests.php?section=all" class="btn btn-outline-custom btn-sm px-3">View All Requests</a>
                    </div>
                </div>
            <?php else: ?>
                <?php foreach ($requests as $req): ?>
                    <?php
                        $hist = $requestHistories[$req['id']] ?? [];
                        $issues = $requestIssues[$req['id']] ?? [];
                        $status = $req['status'];
                        $isCompleted = ($status === 'completed' || $status === 'delivered');
                        $isInTransit = ($status === 'in_transit');
                        $isAccepted = ($status === 'accepted');
                        $isPending = ($status === 'pending');
                        $isRejected = ($status === 'rejected' || $status === 'cancelled');

                        $badgeClass = 'badge-muted-warning';
                        $statusLabel = 'Under Review';
                        $statusIcon = 'bi-hourglass-split';

                        if ($isAccepted) {
                            $badgeClass = 'badge-muted-navy';
                            $statusLabel = 'Ready to Ship (Accepted)';
                            $statusIcon = 'bi-box-seam';
                        } elseif ($isInTransit) {
                            $badgeClass = 'badge-muted-blue';
                            $statusLabel = 'In Transit';
                            $statusIcon = 'bi-truck';
                        } elseif ($isCompleted) {
                            $badgeClass = 'badge-muted-green';
                            $statusLabel = 'Completed';
                            $statusIcon = 'bi-check-circle-fill';
                        } elseif ($isRejected) {
                            $badgeClass = 'badge-muted-danger';
                            $statusLabel = 'Declined';
                            $statusIcon = 'bi-x-circle-fill';
                        }
                    ?>

                    <!-- Unified Request Card -->
                    <div class="custom-card p-4 shadow-sm border rounded-4" style="background:#fff; border-color:#E8E6E0 !important; transition:box-shadow .18s;">
                        <div class="row g-4 align-items-start">

                            <!-- Left: Detailed Request & Tracking Information -->
                            <div class="col-12 col-lg-8 col-xl-9">
                                <?php
                                    $reqId = (int)$req['id'];
                                    $isNeedFulfillment = !empty($req['need_title']);
                                    $cardTitle = $isNeedFulfillment ? $req['need_title'] : (!empty($req['donation_title']) ? $req['donation_title'] : 'Request #' . $reqId);
                                    $orgLoc = trim(($req['org_city'] ?? '') . (!empty($req['org_address']) ? ' · ' . $req['org_address'] : ''));
                                ?>
                                <!-- Top Badges & Meta Row -->
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                    <span class="badge <?= $badgeClass ?> px-2 py-1 rounded-pill fw-semibold" style="font-size:0.75rem;">
                                        <i class="bi <?= $statusIcon ?> me-1"></i><?= e($statusLabel) ?>
                                    </span>
                                    <span class="badge bg-light text-dark border px-2 py-1 rounded-pill" style="font-size:0.72rem;">
                                        <i class="bi <?= e($req['category_icon']) ?> me-1 text-muted"></i><?= e($req['category_name']) ?>
                                    </span>
                                    <span class="small text-muted fw-semibold">Request #<?= $reqId ?></span>
                                    <span class="small text-muted">· Submitted <?= date('M j, Y · g:i A', strtotime($req['created_at'])) ?></span>
                                </div>

                                <!-- Request Title & Associated Info -->
                                <h3 class="h5 fw-bold text-dark mb-1 text-break">
                                    <?php if ($isNeedFulfillment): ?>
                                        Fulfillment Offer for: "<?= e($req['need_title']) ?>"
                                    <?php else: ?>
                                        Donation Request for: "<?= e($req['donation_title'] ?: 'Item') ?>"
                                    <?php endif; ?>
                                </h3>
                                <?php if ($isNeedFulfillment && !empty($req['donation_title']) && $req['donation_title'] !== $req['need_title']): ?>
                                    <div class="small text-muted mb-2">
                                        <i class="bi bi-box-seam me-1 text-gold"></i>Pledged Item: <span class="text-dark fw-medium"><?= e($req['donation_title']) ?></span>
                                    </div>
                                <?php endif; ?>

                                <!-- Organization Information Link & Location -->
                                <div class="small mb-3 d-flex flex-wrap align-items-center gap-2 text-muted">
                                    <span>Target Organization:</span>
                                    <a href="<?= $baseUrl ?>organization-details.php?id=<?= (int)$req['org_record_id'] ?>" class="text-dark fw-semibold text-decoration-none hover-gold" style="transition:color .15s;">
                                        <i class="bi bi-building me-1 text-gold"></i><?= e($req['org_name'] ?: 'Organization') ?>
                                    </a>
                                    <?php if (!empty($orgLoc)): ?>
                                        <span><i class="bi bi-geo-alt me-0.5"></i>(<?= e($orgLoc) ?>)</span>
                                    <?php endif; ?>
                                    <?php if (!empty($req['need_location']) && $req['need_location'] !== ($req['org_city'] ?? '')): ?>
                                        <span class="text-secondary small">· Facility: <?= e($req['need_location']) ?><?= !empty($req['need_city']) ? ' (' . e($req['need_city']) . ')' : '' ?></span>
                                    <?php endif; ?>
                                    <?php if (($req['org_verification'] ?? '') === 'approved'): ?>
                                        <span class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25 py-0.5 px-2 ms-1" style="font-size:0.68rem;">
                                            <i class="bi bi-patch-check-fill me-1"></i> Verified
                                        </span>
                                    <?php endif; ?>
                                </div>

                                <!-- Contextual Status Alert Callout -->
                                <?php if ($isAccepted): ?>
                                    <div class="alert py-2 px-3 small d-flex align-items-center gap-2 mb-3 rounded-3 border-0" style="background:rgba(23,35,55,0.07); color:#172337;">
                                        <i class="bi bi-bell-fill fs-6 flex-shrink-0" style="color:#D99A20;"></i>
                                        <div class="flex-grow-1">
                                            <strong>Ready to Ship:</strong> The organization accepted your offer! When ready, dispatch the items and click <strong>Mark as Shipped</strong>.
                                        </div>
                                    </div>
                                <?php elseif ($isInTransit): ?>
                                    <div class="alert py-2 px-3 small d-flex align-items-center gap-2 mb-3 rounded-3 border-0" style="background:rgba(91,141,184,0.1); color:#2c5f8a;">
                                        <i class="bi bi-truck fs-6 flex-shrink-0"></i>
                                        <div class="flex-grow-1">
                                            <strong>In Transit:</strong> Delivery was marked as shipped on <?= !empty($req['shipped_at']) ? date('M j, Y · g:i A', strtotime($req['shipped_at'])) : 'today' ?>. The organization is expecting delivery.
                                        </div>
                                    </div>
                                <?php elseif ($isCompleted): ?>
                                    <div class="alert py-2 px-3 small d-flex align-items-center gap-2 mb-3 rounded-3 border-0" style="background:rgba(74,140,106,0.1); color:#2d6b4a;">
                                        <i class="bi bi-check-circle-fill fs-6 flex-shrink-0"></i>
                                        <div class="flex-grow-1">
                                            <strong>Delivery Completed:</strong> Delivery was confirmed and completed on <?= !empty($req['delivered_at']) ? date('M j, Y · g:i A', strtotime($req['delivered_at'])) : (!empty($req['updated_at']) ? date('M j, Y · g:i A', strtotime($req['updated_at'])) : 'recent date') ?>. Thank you for your support!
                                        </div>
                                    </div>
                                <?php elseif ($isRejected): ?>
                                    <div class="alert py-2 px-3 small d-flex align-items-center gap-2 mb-3 rounded-3 border-0" style="background:rgba(176,91,91,0.1); color:#8b3a3a;">
                                        <i class="bi bi-x-circle-fill fs-6 flex-shrink-0"></i>
                                        <div class="flex-grow-1">
                                            <strong>Request Declined:</strong> <?= !empty($req['donor_notes']) ? e($req['donor_notes']) : 'The organization was unable to accept this request or an unresolved delivery issue occurred.' ?>
                                        </div>
                                    </div>
                                <?php endif; ?>

                                <!-- Info Chips Grid -->
                                <div class="row g-2 mb-3">
                                    <div class="col-sm-6 col-md-3">
                                        <div class="p-3 rounded-3 border small h-100" style="background:#F7F6F2;">
                                            <span class="text-muted d-block" style="font-size:0.7rem;"><i class="bi bi-box-seam me-1" style="color:#D99A20;"></i>Quantity</span>
                                            <strong class="text-dark fs-6"><?= (int)$req['requested_quantity'] ?> item(s)</strong>
                                        </div>
                                    </div>
                                    <?php if (!empty($req['scheduled_delivery_date'])): ?>
                                        <div class="col-sm-6 col-md-3">
                                            <div class="p-3 rounded-3 border small h-100" style="background:#F7F6F2;">
                                                <span class="text-muted d-block" style="font-size:0.7rem;"><i class="bi bi-calendar-event me-1" style="color:#172337;"></i>Expected Delivery</span>
                                                <strong class="text-dark"><?= date('M j, Y · g:i A', strtotime($req['scheduled_delivery_date'])) ?></strong>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($req['shipped_at'])): ?>
                                        <div class="col-sm-6 col-md-3">
                                            <div class="p-3 rounded-3 border small h-100" style="background:#F7F6F2;">
                                                <span class="text-muted d-block" style="font-size:0.7rem;"><i class="bi bi-truck me-1" style="color:#5b8db8;"></i>Dispatched At</span>
                                                <strong class="text-dark"><?= date('M j, Y · g:i A', strtotime($req['shipped_at'])) ?></strong>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    <?php
                                        $completionDate = $req['delivered_at'] ?? null;
                                        if (empty($completionDate) && in_array($req['status'], ['completed', 'delivered'])) {
                                            foreach ($hist as $h) {
                                                if (in_array($h['new_status'], ['completed', 'delivered'])) {
                                                    $completionDate = $h['created_at'];
                                                    break;
                                                }
                                            }
                                            if (empty($completionDate)) {
                                                $completionDate = $req['updated_at'] ?? null;
                                            }
                                        }
                                    ?>
                                    <?php if (!empty($completionDate) && in_array($req['status'], ['completed', 'delivered'])): ?>
                                        <div class="col-sm-6 col-md-3">
                                            <div class="p-3 rounded-3 border small h-100" style="background:#F7F6F2;">
                                                <span class="text-muted d-block" style="font-size:0.7rem;"><i class="bi bi-check-circle-fill me-1" style="color:#4a8c6a;"></i>Completed Date</span>
                                                <strong class="text-dark"><?= date('M j, Y · g:i A', strtotime($completionDate)) ?></strong>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($isNeedFulfillment && !empty($req['quantity_needed'])): ?>
                                        <div class="col-sm-6 col-md-3">
                                            <div class="p-3 rounded-3 border small h-100" style="background:#F7F6F2;">
                                                <span class="text-muted d-block" style="font-size:0.7rem;"><i class="bi bi-pie-chart-fill me-1" style="color:#172337;"></i>Need Progress</span>
                                                <strong class="text-dark"><?= (int)$req['quantity_fulfilled'] ?> / <?= (int)$req['quantity_needed'] ?> fulfilled</strong>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <!-- Delivery Arrangements Box -->
                                <?php if (!empty($req['delivery_address']) || !empty($req['contact_phone']) || !empty($req['delivery_notes'])): ?>
                                    <div class="p-3 bg-white rounded-3 border mb-3">
                                        <div class="small fw-bold text-dark mb-2 d-flex align-items-center gap-2" style="color:#172337;">
                                            <i class="bi bi-geo-alt-fill" style="color:#D99A20;"></i> Delivery Arrangements
                                        </div>
                                        <div class="row g-2 small text-muted">
                                            <?php if (!empty($req['contact_phone'])): ?>
                                                <div class="col-sm-6">
                                                    <span class="text-secondary fw-semibold">Your Contact Phone:</span>
                                                    <div class="text-dark fw-medium mt-1">
                                                        <a href="tel:<?= e($req['contact_phone']) ?>" class="text-dark text-decoration-none hover-gold">
                                                            <i class="bi bi-telephone me-1"></i><?= e($req['contact_phone']) ?>
                                                        </a>
                                                    </div>
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($req['delivery_address'])): ?>
                                                <div class="col-sm-6">
                                                    <span class="text-secondary fw-semibold">Drop-off Address:</span>
                                                    <div class="text-dark fw-medium mt-0.5 text-break"><?= e($req['delivery_address']) ?></div>
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($req['delivery_notes'])): ?>
                                                <div class="col-12 pt-2 border-top">
                                                    <span class="text-secondary fw-semibold">Delivery Instructions:</span>
                                                    <div class="text-dark mt-0.5 text-break"><?= nl2br(e($req['delivery_notes'])) ?></div>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endif; ?>

                                <!-- Messages & Notes -->
                                <?php if (!empty($req['message'])): ?>
                                    <div class="small p-3 rounded-3 border text-muted mb-2 text-break" style="background:#F7F6F2;">
                                        <strong class="text-dark"><i class="bi bi-chat-left-text me-1 text-gold"></i> Your Offer Message:</strong>
                                        "<?= nl2br(e($req['message'])) ?>"
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($req['donor_notes']) && !$isRejected): ?>
                                    <div class="small p-3 rounded-3 border text-dark mb-2 text-break" style="background:#F7F6F2;">
                                        <strong><i class="bi bi-chat-quote-fill me-1 text-gold"></i> Organization Note:</strong><br>
                                        <?= nl2br(e($req['donor_notes'])) ?>
                                    </div>
                                <?php endif; ?>

                                <!-- Reported Delivery Issues Section -->
                                <?php if (!empty($issues)): ?>
                                    <div class="mt-3 p-3 bg-light rounded-3 border border-warning">
                                        <div class="d-flex align-items-center justify-content-between mb-2">
                                            <span class="small fw-bold text-dark"><i class="bi bi-exclamation-octagon-fill text-warning me-1"></i> Reported Issues & Problem Resolution (<?= count($issues) ?>)</span>
                                        </div>
                                        <?php foreach ($issues as $iss): ?>
                                            <div class="p-2.5 bg-white rounded-3 border mb-2 small">
                                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                                                    <span class="fw-bold <?= $iss['reporter_role'] === 'donor' ? 'text-primary' : 'text-danger' ?>">
                                                        <i class="bi <?= $iss['reporter_role'] === 'donor' ? 'bi-person-fill' : 'bi-building' ?> me-1"></i>
                                                        <?= e($iss['reporter_name']) ?> (<?= ucfirst($iss['reporter_role']) ?>)
                                                    </span>
                                                    <div>
                                                        <?php if ($iss['status'] === 'open'): ?>
                                                            <span class="badge bg-warning text-dark">Open Issue</span>
                                                        <?php else: ?>
                                                            <span class="badge bg-success">Resolved</span>
                                                        <?php endif; ?>
                                                        <span class="text-muted ms-1" style="font-size:0.75rem;"><?= date('M j, Y · g:i A', strtotime($iss['created_at'])) ?></span>
                                                    </div>
                                                </div>
                                                <div class="text-dark mb-2 text-break"><?= nl2br(e($iss['description'])) ?></div>

                                                <?php if (!empty($iss['resolution_notes'])): ?>
                                                    <div class="alert alert-secondary py-1.5 px-2.5 small mb-2 text-break">
                                                        <strong><i class="bi bi-info-circle me-1"></i> Resolution Note:</strong>
                                                        <?= nl2br(e($iss['resolution_notes'])) ?>
                                                    </div>
                                                <?php endif; ?>

                                                <!-- Discussion Replies -->
                                                <?php if (!empty($iss['replies'])): ?>
                                                    <div class="ms-3 ps-2 border-start border-2 border-secondary mb-2">
                                                        <?php foreach ($iss['replies'] as $rep): ?>
                                                             <div class="py-1">
                                                                <strong class="text-dark" style="font-size:0.75rem;"><?= e($rep['user_name']) ?> (<?= ucfirst($rep['user_role']) ?>):</strong>
                                                                <span class="text-muted text-break" style="font-size:0.75rem;"><?= e($rep['message']) ?></span>
                                                                <span class="text-muted" style="font-size:0.68rem;">· <?= timeAgo($rep['created_at']) ?></span>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php endif; ?>

                                                <!-- Reply / Resolve Form (Allowed only on open issues during accepted or in-transit deliveries) -->
                                                <?php if (in_array($status, ['accepted', 'in_transit']) && $iss['status'] === 'open'): ?>
                                                    <div class="d-flex flex-wrap gap-2 pt-2 border-top align-items-center">
                                                        <form method="POST" action="<?= $baseUrl ?>donor/my-requests.php" class="d-flex gap-1 flex-grow-1" style="min-width: 0;">
                                                            <?= csrfField() ?>
                                                            <input type="hidden" name="action" value="reply_delivery_issue">
                                                            <input type="hidden" name="request_id" value="<?= $req['id'] ?>">
                                                            <input type="hidden" name="issue_id" value="<?= $iss['id'] ?>">
                                                            <input type="text" name="message" class="form-control form-control-sm form-control-custom" placeholder="Reply or post an update..." required>
                                                            <button type="submit" class="btn btn-navy btn-sm px-2" title="Send Reply"><i class="bi bi-reply-fill"></i></button>
                                                        </form>

                                                        <form method="POST" action="<?= $baseUrl ?>donor/my-requests.php" class="d-inline">
                                                            <?= csrfField() ?>
                                                            <input type="hidden" name="action" value="resolve_delivery_issue">
                                                            <input type="hidden" name="request_id" value="<?= $req['id'] ?>">
                                                            <input type="hidden" name="issue_id" value="<?= $iss['id'] ?>">
                                                            <button type="submit" class="btn btn-outline-success btn-sm py-1 px-2 text-nowrap" style="font-size:0.75rem;">
                                                                <i class="bi bi-check-lg me-1"></i> Mark Resolved
                                                            </button>
                                                        </form>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <!-- Right: Actions & Tracking Control Panel -->
                            <div class="col-12 col-lg-4 col-xl-3">
                                <div class="p-3.5 bg-light rounded-3 border shadow-xs">
                                    <span class="text-muted text-uppercase fw-semibold d-block mb-2.5" style="font-size:0.68rem; letter-spacing:0.05em;">Request Actions</span>
                                    <div class="d-flex flex-column gap-2">
                                            <!-- Mark as Shipped: Visible ONLY for accepted requests, NEVER for completed -->
                                            <?php if ($isAccepted): ?>
                                                <button type="button" class="btn btn-primary btn-sm w-100 py-2 d-inline-flex align-items-center justify-content-center gap-1.5 shadow-xs"
                                                        data-bs-toggle="modal" data-bs-target="#markShippedModal<?= $req['id'] ?>">
                                                    <i class="bi bi-truck me-1"></i>
                                                    <span>Mark as Shipped</span>
                                                </button>
                                            <?php endif; ?>

                                            <!-- Report Issue: Visible ONLY for accepted/in_transit, NEVER for completed -->
                                            <?php if (!$isCompleted && in_array($status, ['accepted', 'in_transit'])): ?>
                                                <button type="button" class="btn btn-outline-danger btn-sm w-100 py-2 d-inline-flex align-items-center justify-content-center gap-1.5"
                                                        data-bs-toggle="modal" data-bs-target="#reportProblemModal<?= $req['id'] ?>">
                                                    <i class="bi bi-exclamation-triangle me-1"></i>
                                                    <span>Report Delivery Issue</span>
                                                </button>
                                            <?php endif; ?>

                                            <!-- Detailed Timeline & Status Audit Log -->
                                            <button type="button" class="btn btn-navy btn-sm w-100 py-2 d-inline-flex align-items-center justify-content-center gap-1.5 shadow-xs"
                                                    data-bs-toggle="modal" data-bs-target="#trackingModal<?= $req['id'] ?>">
                                                <i class="bi bi-clock-history text-gold"></i>
                                                <span>Tracking & Audit Log</span>
                                            </button>

                                            <!-- View Organization Profile -->
                                            <a href="<?= $baseUrl ?>organization-details.php?id=<?= $req['org_record_id'] ?>" class="btn btn-outline-custom btn-sm w-100 py-2 d-inline-flex align-items-center justify-content-center gap-1.5">
                                                <i class="bi bi-building"></i>
                                                <span>View Organization</span>
                                            </a>
                                        </div>
                                    </div>
                                </div>
                            </div>

                        </div>
                    </div>

                    <!-- Modal 1: Mark as Shipped Confirmation -->
                    <?php if ($isAccepted): ?>
                        <div class="modal fade" id="markShippedModal<?= $req['id'] ?>" tabindex="-1" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content border-0 shadow-lg rounded-4">
                                    <div class="modal-header border-bottom bg-parchment py-3">
                                        <div class="d-flex align-items-center gap-2">
                                            <i class="bi bi-truck text-primary fs-5"></i>
                                            <h5 class="modal-title font-display fw-bold mb-0 text-dark">Confirm Shipment / Start Delivery</h5>
                                        </div>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <form method="POST" action="<?= $baseUrl ?>donor/my-requests.php">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="mark_shipped">
                                        <input type="hidden" name="request_id" value="<?= $req['id'] ?>">
                                        <div class="modal-body p-4 text-start">
                                            <p class="small text-muted mb-3">
                                                Are you ready to dispatch <strong><?= (int)$req['requested_quantity'] ?> item(s)</strong> for <strong>"<?= e($cardTitle) ?>"</strong> to <strong><?= e($req['org_name']) ?></strong>?
                                            </p>
                                            <div class="p-3 bg-light rounded-3 border small mb-3">
                                                <div><strong>Drop-off Location:</strong> <?= e($req['delivery_address'] ?: 'As arranged') ?></div>
                                                <?php if (!empty($req['scheduled_delivery_date'])): ?>
                                                    <div><strong>Scheduled Handover:</strong> <?= date('M j, Y · g:i A', strtotime($req['scheduled_delivery_date'])) ?></div>
                                                <?php endif; ?>
                                                <div><strong>Target Organization:</strong> <?= e($req['org_name']) ?></div>
                                            </div>
                                            <div class="alert alert-info p-2.5 small mb-0">
                                                <i class="bi bi-info-circle me-1"></i> Once marked as shipped, this request moves to the <strong>In Transit</strong> section and the organization will be notified.
                                            </div>
                                        </div>
                                        <div class="modal-footer border-top p-3 bg-light d-flex justify-content-between">
                                            <button type="button" class="btn btn-outline-custom btn-sm px-3" data-bs-dismiss="modal">Cancel</button>
                                            <button type="submit" class="btn btn-primary btn-sm px-4">
                                                <i class="bi bi-truck me-1"></i> Confirm & Mark Shipped
                                            </button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Modal 2: Report Delivery Problem -->
                    <?php if (!$isCompleted && in_array($status, ['accepted', 'in_transit'])): ?>
                        <div class="modal fade" id="reportProblemModal<?= $req['id'] ?>" tabindex="-1" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content border-0 shadow-lg rounded-4">
                                    <div class="modal-header border-bottom bg-parchment py-3">
                                        <div class="d-flex align-items-center gap-2">
                                            <i class="bi bi-exclamation-triangle-fill text-danger fs-5"></i>
                                            <h5 class="modal-title font-display fw-bold mb-0 text-dark">Report Delivery Problem</h5>
                                        </div>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <form method="POST" action="<?= $baseUrl ?>donor/my-requests.php">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="report_delivery_problem">
                                        <input type="hidden" name="request_id" value="<?= $req['id'] ?>">
                                        <div class="modal-body p-4 text-start">
                                            <p class="small text-muted mb-3">
                                                Encountered an obstacle or delay delivering to <strong><?= e($req['org_name']) ?></strong>? Describe what happened so the organization can coordinate with you.
                                            </p>
                                            <div class="mb-3">
                                                <label class="form-label small fw-semibold text-dark">Problem Description <span class="text-danger">*</span></label>
                                                <textarea name="description" class="form-control form-control-custom" rows="3" placeholder="e.g. Cannot reach location, gate closed, contact phone unreachable, transport delay..." required></textarea>
                                            </div>
                                            <div class="alert alert-warning p-2.5 small mb-0">
                                                <i class="bi bi-info-circle me-1"></i> Submitting this report alerts the organization without cancelling your request.
                                            </div>
                                        </div>
                                        <div class="modal-footer border-top p-3 bg-light d-flex justify-content-between">
                                            <button type="button" class="btn btn-outline-custom btn-sm px-3" data-bs-dismiss="modal">Cancel</button>
                                            <button type="submit" class="btn btn-danger btn-sm px-4">
                                                <i class="bi bi-send me-1"></i> Submit Problem Report
                                            </button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Modal 3: Tracking & Lifecycle Timeline -->
                    <div class="modal fade" id="trackingModal<?= $req['id'] ?>" tabindex="-1" aria-labelledby="trackLabel<?= $req['id'] ?>" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered modal-lg">
                            <div class="modal-content border-0 shadow-lg rounded-4">
                                <div class="modal-header border-bottom bg-parchment py-3">
                                    <div>
                                        <div class="eyebrow eyebrow-gold mb-0" style="font-size:0.65rem;">LIFECYCLE TIMELINE & AUDIT LOG</div>
                                        <h5 class="modal-title font-display fw-bold mb-0 text-dark" id="trackLabel<?= $reqId ?>">
                                            Request Tracking — #<?= $reqId ?>
                                        </h5>
                                    </div>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body p-4 text-start">
                                    <div class="mb-3 small">
                                        <div class="row g-2 mb-2">
                                            <?php if ($isNeedFulfillment): ?>
                                                <div class="col-sm-6">
                                                    <span class="text-muted">Target Need:</span>
                                                    <div class="fw-bold text-dark"><?= e($req['need_title']) ?></div>
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($req['donation_title'])): ?>
                                                <div class="col-sm-6">
                                                    <span class="text-muted"><?= $isNeedFulfillment ? 'Pledged Donation Item:' : 'Donated Item:' ?></span>
                                                    <div class="fw-bold text-dark"><?= e($req['donation_title']) ?></div>
                                                </div>
                                            <?php endif; ?>
                                            <div class="col-sm-6">
                                                <span class="text-muted">Target Organization:</span>
                                                <div class="fw-bold text-dark"><?= e($req['org_name']) ?><?= !empty($orgLoc) ? ' (' . e($orgLoc) . ')' : '' ?></div>
                                            </div>
                                            <div class="col-sm-6">
                                                <span class="text-muted">Category:</span>
                                                <div class="fw-bold text-dark"><?= e($req['category_name']) ?></div>
                                            </div>
                                            <div class="col-sm-6">
                                                <span class="text-muted">Offered / Requested Quantity:</span>
                                                <div class="fw-bold text-dark"><?= (int)$req['requested_quantity'] ?> items</div>
                                            </div>
                                            <?php if ($isNeedFulfillment && !empty($req['quantity_needed'])): ?>
                                                <div class="col-sm-6">
                                                    <span class="text-muted">Need Progress:</span>
                                                    <div class="fw-bold text-dark"><?= (int)$req['quantity_fulfilled'] ?> / <?= (int)$req['quantity_needed'] ?> items fulfilled</div>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                    <?= renderRequestTimelineHtml($req, $hist) ?>
                                </div>
                                <div class="modal-footer border-top p-3 bg-light">
                                    <button type="button" class="btn btn-outline-custom btn-sm px-4" data-bs-dismiss="modal">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
