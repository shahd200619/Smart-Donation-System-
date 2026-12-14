<?php
/**
 * Smart Donation - Organization Incoming & Managed Requests
 * Organizations review, accept, and decline incoming fulfillment requests for their needs,
 * as well as track item requests submitted to donors.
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
$orgId = (int)$org['id'];

// Handle Organization Decision on Need Fulfillment Requests (Accept / Reject / Confirm / Issues)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed (CSRF). Action aborted.');
        header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
        exit;
    }

    $action = $_POST['action'];
    $requestId = (int)($_POST['request_id'] ?? 0);
    $notes = sanitize($_POST['notes'] ?? '');

    if ($action === 'accept_fulfillment' || $action === 'reject_fulfillment') {
        // Strict ownership check: request must belong to this organization's need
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
            setFlashMessage('danger', 'Unauthorized: You can only manage fulfillment requests for your own organization\'s needs.');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        if ($req['status'] !== 'pending') {
            setFlashMessage('warning', 'This fulfillment request has already been processed.');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        try {
            $pdo->beginTransaction();

            if ($action === 'accept_fulfillment') {
                // Lock need row FOR UPDATE to prevent race conditions and over-fulfillment
                $stmtLockNeed = $pdo->prepare("SELECT id, quantity_needed, quantity_fulfilled, status FROM organization_needs WHERE id = ? FOR UPDATE");
                $stmtLockNeed->execute([$req['need_id']]);
                $lockedNeed = $stmtLockNeed->fetch();

                $currentFulfilled = (int)($lockedNeed['quantity_fulfilled'] ?? $req['quantity_fulfilled']);
                $quantityNeeded   = (int)($lockedNeed['quantity_needed'] ?? $req['quantity_needed']);
                $newFulfilled     = $currentFulfilled + (int)$req['requested_quantity'];
                $newStatus        = ($newFulfilled >= $quantityNeeded) ? 'fulfilled' : 'active';

                // 2. Update organization_needs table
                $stmtUpNeed = $pdo->prepare("UPDATE organization_needs SET quantity_fulfilled = ?, status = ?, updated_at = NOW() WHERE id = ?");
                $stmtUpNeed->execute([$newFulfilled, $newStatus, $req['need_id']]);

                // 3. Update donation_requests status to accepted
                $stmtUpReq = $pdo->prepare("UPDATE donation_requests SET status = 'accepted', response_date = NOW(), donor_notes = ?, updated_at = NOW() WHERE id = ?");
                $acceptNote = $notes ?: 'Fulfillment request accepted by organization.';
                $stmtUpReq->execute([$acceptNote, $requestId]);

                // 4. Record acceptance in status history so the Donor's tracking page reflects it immediately
                recordRequestStatusHistory($pdo, $requestId, 'pending', 'accepted', $userId, $acceptNote);

                // 5. Keep linked shadow donation reserved until receipt is confirmed
                if (!empty($req['donation_id'])) {
                    $pdo->prepare("UPDATE donations SET status = 'reserved', updated_at = NOW() WHERE id = ?")->execute([$req['donation_id']]);
                }

                // 6. Send notification to the Donor about final acceptance decision
                createNotification(
                    $pdo,
                    (int)$req['donor_id'],
                    'Fulfillment Request Accepted!',
                    "{$req['org_name']} has accepted your fulfillment request for {$req['requested_quantity']} item(s) for need: \"{$req['need_title']}\".",
                    'donor/my-requests.php',
                    'status_change'
                );

                logActivity($pdo, $userId, 'Fulfillment Accepted', "Accepted fulfillment request #{$requestId} ({$req['requested_quantity']} items) for need #{$req['need_id']}");
                $pdo->commit();
                setFlashMessage('success', "Fulfillment request #{$requestId} accepted! Need fulfilled quantity has been updated.");

            } elseif ($action === 'reject_fulfillment') {
                // 1. Update donation_requests status to rejected
                $stmtUpReq = $pdo->prepare("UPDATE donation_requests SET status = 'rejected', response_date = NOW(), donor_notes = ?, updated_at = NOW() WHERE id = ?");
                $rejectNote = $notes ?: 'Declined by organization.';
                $stmtUpReq->execute([$rejectNote, $requestId]);

                // 2. Record rejection in status history so the Donor's tracking page reflects it immediately
                recordRequestStatusHistory($pdo, $requestId, 'pending', 'rejected', $userId, $rejectNote);

                // 3. Cancel linked donation status if present
                if (!empty($req['donation_id'])) {
                    $pdo->prepare("UPDATE donations SET status = 'cancelled', updated_at = NOW() WHERE id = ?")->execute([$req['donation_id']]);
                }

                // 4. Send notification to the Donor about final rejection decision
                createNotification(
                    $pdo,
                    (int)$req['donor_id'],
                    'Fulfillment Request Declined',
                    "{$req['org_name']} was unable to accept your fulfillment request for need: \"{$req['need_title']}\".",
                    'donor/my-requests.php',
                    'status_change'
                );

                logActivity($pdo, $userId, 'Fulfillment Declined', "Declined fulfillment request #{$requestId} for need #{$req['need_id']}");
                $pdo->commit();
                setFlashMessage('info', "Fulfillment request #{$requestId} has been declined.");
            }

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setFlashMessage('danger', 'Error updating request: ' . $e->getMessage());
        }

        header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
        exit;

    } elseif ($action === 'decline_unresolved_request') {
        // Requirement 1: Organization declines unresolved request with reason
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
            setFlashMessage('danger', 'Unauthorized: You can only manage fulfillment requests for your own organization\'s needs.');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        if (!in_array($req['status'], ['accepted', 'in_transit'])) {
            setFlashMessage('warning', 'Action not allowed: Only accepted or in-transit fulfillment requests with an unresolved issue can be declined here.');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        // Verify an open/unresolved delivery issue exists on this request before allowing decline
        $stmtOpenIssue = $pdo->prepare("SELECT COUNT(*) FROM delivery_issues WHERE request_id = ? AND status = 'open'");
        $stmtOpenIssue->execute([$requestId]);
        if ((int)$stmtOpenIssue->fetchColumn() === 0) {
            setFlashMessage('warning', 'Action not allowed: A request in progress can only be declined when an unresolved delivery issue exists.');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        $declineReason = trim($_POST['decline_reason'] ?? $_POST['notes'] ?? '');
        if (empty($declineReason) || mb_strlen($declineReason) < 3) {
            setFlashMessage('danger', 'Please provide a clear reason explaining why the request is being declined.');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        try {
            $pdo->beginTransaction();

            $prevStatus = $req['status'];

            // 1. Revert fulfillment progress on organization need if request was previously accepted or in transit
            if (in_array($prevStatus, ['accepted', 'in_transit'])) {
                $deductQty = (int)$req['requested_quantity'];
                $stmtRevertNeed = $pdo->prepare("
                    UPDATE organization_needs 
                    SET quantity_fulfilled = GREATEST(0, quantity_fulfilled - ?),
                        status = CASE WHEN status = 'fulfilled' THEN 'active' ELSE status END,
                        updated_at = NOW() 
                    WHERE id = ?
                ");
                $stmtRevertNeed->execute([$deductQty, $req['need_id']]);
            }

            // 2. Update donation_requests status to rejected
            $stmtUpReq = $pdo->prepare("
                UPDATE donation_requests 
                SET status = 'rejected', response_date = NOW(), donor_notes = ?, updated_at = NOW() 
                WHERE id = ?
            ");
            $stmtUpReq->execute([$declineReason, $requestId]);

            // 3. Record status history with who declined, when, previous status, and the reason
            $historyNote = "Declined by organization ({$req['org_name']}): " . $declineReason;
            recordRequestStatusHistory($pdo, $requestId, $prevStatus, 'rejected', $userId, $historyNote);

            // 4. Cancel linked shadow donation if present
            if (!empty($req['donation_id'])) {
                $pdo->prepare("UPDATE donations SET status = 'cancelled', updated_at = NOW() WHERE id = ?")->execute([$req['donation_id']]);
            }

            // 5. Mark open delivery issues on this request as resolved with the decline note, preserving original reports
            $pdo->prepare("
                UPDATE delivery_issues 
                SET resolution_notes = CASE 
                        WHEN resolution_notes IS NULL OR resolution_notes = '' THEN ? 
                        ELSE CONCAT(resolution_notes, '\n', ?) 
                    END,
                    status = 'resolved',
                    resolved_at = NOW()
                WHERE request_id = ? AND status = 'open'
            ")->execute(["Request declined by organization: " . $declineReason, "Request declined by organization: " . $declineReason, $requestId]);

            // 6. Notify Donor
            createNotification(
                $pdo,
                (int)$req['donor_id'],
                'Fulfillment Request Declined',
                "{$req['org_name']} has declined request #{$requestId} (Need: \"{$req['need_title']}\"). Reason: {$declineReason}",
                'donor/my-requests.php?status=rejected',
                'status_change'
            );

            logActivity($pdo, $userId, 'Fulfillment Declined (Unresolved Issue)', "Organization declined request #{$requestId} (was {$prevStatus}) for need #{$req['need_id']}. Reason: {$declineReason}");

            $pdo->commit();
            setFlashMessage('info', "Fulfillment request #{$requestId} has been declined. The donor has been notified and the reason recorded.");
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("Error declining unresolved request: " . $e->getMessage());
            setFlashMessage('danger', 'Error declining request: ' . $e->getMessage());
        }

        header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
        exit;

    } elseif ($action === 'confirm_receipt') {
        // Requirement 1.D: Organization Confirms Receipt
        $stmtCheck = $pdo->prepare("
            SELECT r.*, n.title AS need_title, o.org_name
            FROM donation_requests r
            JOIN organization_needs n ON r.need_id = n.id
            JOIN organizations o ON r.org_id = o.id
            WHERE r.id = ? AND r.org_id = ? AND r.need_id IS NOT NULL
        ");
        $stmtCheck->execute([$requestId, $orgId]);
        $req = $stmtCheck->fetch();

        if (!$req) {
            setFlashMessage('danger', 'Unauthorized: You can only confirm receipt for fulfillment requests belonging to your organization.');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        if (!in_array($req['status'], ['in_transit', 'accepted', 'delivered'])) {
            setFlashMessage('warning', 'Receipt cannot be confirmed in the current request status (' . e($req['status']) . ').');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        try {
            $pdo->beginTransaction();

            $confirmNote = $notes ?: 'Items received and confirmed by organization.';
            $stmtUp = $pdo->prepare("UPDATE donation_requests SET status = 'completed', delivered_at = NOW(), updated_at = NOW() WHERE id = ?");
            $stmtUp->execute([$requestId]);

            // Complete linked donation record only if remaining quantity reached zero
            if (!empty($req['donation_id'])) {
                $stmtDonLock = $pdo->prepare("SELECT quantity FROM donations WHERE id = ? FOR UPDATE");
                $stmtDonLock->execute([$req['donation_id']]);
                $remQty = (int)$stmtDonLock->fetchColumn();
                if ($remQty <= 0) {
                    $pdo->prepare("UPDATE donations SET status = 'completed', updated_at = NOW() WHERE id = ?")->execute([$req['donation_id']]);
                } else {
                    $pdo->prepare("UPDATE donations SET status = 'available', updated_at = NOW() WHERE id = ?")->execute([$req['donation_id']]);
                }
            }

            // Record status change in history
            recordRequestStatusHistory($pdo, $requestId, $req['status'], 'completed', $userId, $confirmNote);

            // Notify Donor that receipt has been confirmed
            createNotification(
                $pdo,
                (int)$req['donor_id'],
                'Receipt Confirmed!',
                "{$req['org_name']} has confirmed receipt of the items for need: \"{$req['need_title']}\". Thank you for your support!",
                'donor/my-requests.php',
                'status_change'
            );

            logActivity($pdo, $userId, 'Receipt Confirmed', "Confirmed receipt for fulfillment request #{$requestId} (Need: {$req['need_title']})");

            $pdo->commit();
            setFlashMessage('success', "Receipt confirmed! Fulfillment request #{$requestId} is now completed. Thank you!");
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setFlashMessage('danger', 'Error confirming receipt: ' . $e->getMessage());
        }

        header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
        exit;

    } elseif ($action === 'report_missing_delivery' || $action === 'report_delivery_problem') {
        // Requirement 1 & 2.B: Organization Reports Delivery Problem or Missing Delivery
        $stmtCheck = $pdo->prepare("
            SELECT r.*, n.title AS need_title, o.org_name
            FROM donation_requests r
            JOIN organization_needs n ON r.need_id = n.id
            JOIN organizations o ON r.org_id = o.id
            WHERE r.id = ? AND r.org_id = ? AND r.need_id IS NOT NULL
        ");
        $stmtCheck->execute([$requestId, $orgId]);
        $req = $stmtCheck->fetch();

        if (!$req) {
            setFlashMessage('danger', 'Unauthorized: Request not found or not owned by your organization.');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        if (!in_array($req['status'], ['accepted', 'in_transit'])) {
            setFlashMessage('warning', 'Action not allowed: Delivery issues can only be reported for accepted or in-transit fulfillment requests.');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        if ($action === 'report_missing_delivery' && $req['status'] !== 'in_transit') {
            setFlashMessage('warning', 'Missing delivery can only be reported after the donor marks the items as shipped (in transit).');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        $description = trim($_POST['description'] ?? '');
        if (empty($description) || mb_strlen($description) < 5) {
            setFlashMessage('danger', 'Please provide a clear description of the delivery issue (at least 5 characters).');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        $issueType = ($action === 'report_delivery_problem') ? 'delivery_problem' : 'missing_delivery';
        $issueId = createDeliveryIssue($pdo, $requestId, $userId, 'organization', $issueType, $description);
        if ($issueId) {
            $notifTitle = ($issueType === 'delivery_problem') ? 'Delivery Problem Reported' : 'Missing Delivery Reported';
            $notifBody = ($issueType === 'delivery_problem')
                ? "{$req['org_name']} reported a delivery issue for need \"{$req['need_title']}\": " . mb_substr($description, 0, 70)
                : "{$req['org_name']} reported that the items for need \"{$req['need_title']}\" were not received. Please review the details.";

            createNotification(
                $pdo,
                (int)$req['donor_id'],
                $notifTitle,
                $notifBody,
                'donor/my-requests.php',
                'status_change'
            );

            logActivity($pdo, $userId, 'Delivery Issue Reported', "Reported {$issueType} on request #{$requestId}");
            setFlashMessage('warning', 'Delivery problem reported. The donor has been notified to investigate.');
        } else {
            setFlashMessage('danger', 'Failed to save delivery issue report. Please try again.');
        }

        header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
        exit;

    } elseif ($action === 'reply_delivery_issue') {
        // Requirement 1 & 2.C: Organization Reply to Delivery Issue
        $issueId = (int)($_POST['issue_id'] ?? 0);
        $message = trim($_POST['message'] ?? '');

        $stmtCheck = $pdo->prepare("
            SELECT i.*, r.donor_id, r.org_id, r.status AS req_status
            FROM delivery_issues i
            JOIN donation_requests r ON i.request_id = r.id
            WHERE i.id = ? AND r.org_id = ?
        ");
        $stmtCheck->execute([$issueId, $orgId]);
        $issue = $stmtCheck->fetch();

        if (!$issue) {
            setFlashMessage('danger', 'Unauthorized or issue not found.');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        if (!in_array($issue['req_status'], ['accepted', 'in_transit']) || $issue['status'] !== 'open') {
            setFlashMessage('warning', 'Action not allowed: Replies can only be posted on open issues for active deliveries.');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        if (empty($message)) {
            setFlashMessage('danger', 'Reply message cannot be empty.');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        addDeliveryIssueReply($pdo, $issueId, $userId, 'organization', $message);
        createNotification(
            $pdo,
            (int)$issue['donor_id'],
            'New Reply on Delivery Issue',
            "{$org['org_name']} replied to a delivery issue for request #{$issue['request_id']}.",
            'donor/my-requests.php',
            'status_change'
        );

        setFlashMessage('success', 'Reply posted successfully.');
        header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
        exit;

    } elseif ($action === 'resolve_delivery_issue') {
        // Requirement 1 & 2.C: Resolve Delivery Issue
        $issueId = (int)($_POST['issue_id'] ?? 0);
        $resolutionNotes = trim($_POST['resolution_notes'] ?? '');

        $stmtCheck = $pdo->prepare("
            SELECT i.*, r.donor_id, r.org_id, r.status AS req_status
            FROM delivery_issues i
            JOIN donation_requests r ON i.request_id = r.id
            WHERE i.id = ? AND r.org_id = ?
        ");
        $stmtCheck->execute([$issueId, $orgId]);
        $issue = $stmtCheck->fetch();

        if (!$issue) {
            setFlashMessage('danger', 'Unauthorized or issue not found.');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        if (!in_array($issue['req_status'], ['accepted', 'in_transit']) || $issue['status'] !== 'open') {
            setFlashMessage('warning', 'Action not allowed: Only open issues on accepted or in-transit requests can be resolved.');
            header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
            exit;
        }

        resolveDeliveryIssue($pdo, $issueId, $resolutionNotes ?: 'Marked as resolved by organization.');
        createNotification(
            $pdo,
            (int)$issue['donor_id'],
            'Delivery Issue Resolved',
            "{$org['org_name']} marked the delivery issue for request #{$issue['request_id']} as resolved.",
            'donor/my-requests.php',
            'status_change'
        );

        setFlashMessage('success', 'Issue marked as resolved.');
        header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
        exit;
    } else {
        setFlashMessage('warning', 'Request status changes on item requests are managed by the Donor who owns the item.');
        header("Location: " . $baseUrl . "organization/my-requests.php?tab=items");
        exit;
    }
}

// Active Tab
$activeTab = sanitize($_GET['tab'] ?? 'fulfillment');
if (!in_array($activeTab, ['fulfillment', 'items'])) {
    $activeTab = 'fulfillment';
}
$statusFilter = sanitize($_GET['status'] ?? 'all');

// Count summary
$countPendingFulfill = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE org_id = {$orgId} AND need_id IS NOT NULL AND status = 'pending'")->fetchColumn();
$countAcceptedFulfill = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE org_id = {$orgId} AND need_id IS NOT NULL AND status = 'accepted'")->fetchColumn();
$countInTransitFulfill = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE org_id = {$orgId} AND need_id IS NOT NULL AND status = 'in_transit'")->fetchColumn();
$countCompletedFulfill = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE org_id = {$orgId} AND need_id IS NOT NULL AND status IN ('completed', 'delivered')")->fetchColumn();
$countRejectedFulfill = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE org_id = {$orgId} AND need_id IS NOT NULL AND status = 'rejected'")->fetchColumn();
$countTotalFulfill = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE org_id = {$orgId} AND need_id IS NOT NULL")->fetchColumn();
$countTotalItemReqs = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE org_id = {$orgId} AND need_id IS NULL")->fetchColumn();

// TAB 1: Fetch Incoming Fulfillment Requests for this Organization's Needs
$whereFulfill = ["r.org_id = ?", "r.need_id IS NOT NULL"];
$paramsFulfill = [$orgId];
if ($statusFilter !== 'all' && in_array($statusFilter, ['pending', 'accepted', 'in_transit', 'completed', 'rejected'])) {
    if ($statusFilter === 'completed') {
        $whereFulfill[] = "r.status IN ('completed', 'delivered')";
    } else {
        $whereFulfill[] = "r.status = ?";
        $paramsFulfill[] = $statusFilter;
    }
}
$whereFulfillClause = implode(' AND ', $whereFulfill);

$stmtFulfill = $pdo->prepare("
    SELECT r.*, n.title AS need_title, n.quantity_needed, n.quantity_fulfilled, n.status AS need_status,
           u.name AS donor_name, u.phone AS donor_phone, u.email AS donor_email, u.city AS donor_city, u.avatar AS donor_avatar
    FROM donation_requests r
    JOIN organization_needs n ON r.need_id = n.id
    JOIN users u ON r.donor_id = u.id
    WHERE {$whereFulfillClause}
    ORDER BY 
        CASE r.status 
            WHEN 'pending' THEN 1 
            WHEN 'in_transit' THEN 2 
            WHEN 'accepted' THEN 3 
            WHEN 'completed' THEN 4 
            WHEN 'delivered' THEN 4 
            ELSE 5 
        END,
        r.created_at DESC
");
$stmtFulfill->execute($paramsFulfill);
$fulfillmentRequests = $stmtFulfill->fetchAll();

// Pre-fetch delivery issues and status histories for each fulfillment request
$fulfillIssues = [];
$fulfillHistories = [];
foreach ($fulfillmentRequests as $fr) {
    $fulfillIssues[$fr['id']] = getDeliveryIssuesForRequest($pdo, (int)$fr['id']);
    $fulfillHistories[$fr['id']] = getRequestStatusHistory($pdo, (int)$fr['id']);
}

// TAB 2: Fetch Outgoing Item Requests submitted to Donors
$whereItems = ["r.org_id = ?", "r.need_id IS NULL"];
$paramsItems = [$orgId];
if ($statusFilter !== 'all' && in_array($statusFilter, ['pending', 'accepted', 'in_transit', 'delivered', 'rejected'])) {
    $whereItems[] = "r.status = ?";
    $paramsItems[] = $statusFilter;
}
$whereItemsClause = implode(' AND ', $whereItems);

$stmtItems = $pdo->prepare("
    SELECT r.*, d.title AS item_title, d.location AS item_location, di.image_path AS primary_image,
           u.name AS donor_name, u.phone AS donor_phone, u.email AS donor_email
    FROM donation_requests r
    JOIN donations d ON r.donation_id = d.id
    LEFT JOIN donation_images di ON d.id = di.donation_id AND di.is_primary = 1
    JOIN users u ON d.donor_id = u.id
    WHERE {$whereItemsClause}
    ORDER BY 
        CASE r.status 
            WHEN 'pending' THEN 1 
            WHEN 'accepted' THEN 2 
            WHEN 'in_transit' THEN 3 
            ELSE 4 
        END,
        r.created_at DESC
");
$stmtItems->execute($paramsItems);
$itemRequests = $stmtItems->fetchAll();

$pageTitle = 'Manage Requests — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="mb-4">
            <div class="eyebrow mb-1"><span class="gold-rule"></span> ORGANIZATION PORTAL</div>
            <h1 class="display-6 fw-semibold mb-1">Organization Requests Manager</h1>
            <p class="text-muted small">Manage fulfillment offers submitted by Donors for your organizational needs, and track outgoing item requests.</p>
        </div>

        <?php displayAlerts(); ?>

        <!-- Main Category Tabs -->
        <ul class="nav nav-tabs mb-4 border-bottom">
            <li class="nav-item">
                <a class="nav-link <?= ($activeTab === 'fulfillment') ? 'active fw-semibold text-navy' : 'text-muted' ?>" href="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment">
                    <i class="bi bi-inbox-fill me-1.5 text-gold"></i> Need Fulfillment Requests
                    <?php if ($countPendingFulfill > 0): ?>
                        <span class="badge bg-danger rounded-pill ms-1"><?= $countPendingFulfill ?></span>
                    <?php else: ?>
                        <span class="badge bg-light text-dark border ms-1"><?= $countTotalFulfill ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= ($activeTab === 'items') ? 'active fw-semibold text-navy' : 'text-muted' ?>" href="<?= $baseUrl ?>organization/my-requests.php?tab=items">
                    <i class="bi bi-send me-1.5 text-gold"></i> Outgoing Item Requests
                    <span class="badge bg-light text-dark border ms-1"><?= $countTotalItemReqs ?></span>
                </a>
            </li>
        </ul>

        <?php if ($activeTab === 'fulfillment'): ?>
            <!-- TAB 1: INCOMING FULFILLMENT REQUESTS (Donors offering to fulfill our needs) -->
            <div class="d-flex flex-wrap gap-2 mb-4 align-items-center">
                <span class="small text-muted me-1"><i class="bi bi-funnel me-1"></i>Filter Status:</span>
                <a href="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment&status=all" class="btn btn-sm <?= ($statusFilter === 'all') ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">All (<?= $countTotalFulfill ?>)</a>
                <a href="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment&status=pending" class="btn btn-sm <?= ($statusFilter === 'pending') ? 'btn-danger' : 'btn-outline-custom' ?> rounded-pill px-3">
                    Pending Review (<?= $countPendingFulfill ?>)
                </a>
                <a href="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment&status=accepted" class="btn btn-sm <?= ($statusFilter === 'accepted') ? 'btn-primary' : 'btn-outline-custom' ?> rounded-pill px-3">Accepted (<?= $countAcceptedFulfill ?>)</a>
                <a href="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment&status=in_transit" class="btn btn-sm <?= ($statusFilter === 'in_transit') ? 'btn-info text-dark' : 'btn-outline-custom' ?> rounded-pill px-3">In Transit (<?= $countInTransitFulfill ?>)</a>
                <a href="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment&status=completed" class="btn btn-sm <?= ($statusFilter === 'completed') ? 'btn-success' : 'btn-outline-custom' ?> rounded-pill px-3">Completed (<?= $countCompletedFulfill ?>)</a>
                <a href="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment&status=rejected" class="btn btn-sm <?= ($statusFilter === 'rejected') ? 'btn-secondary text-white' : 'btn-outline-custom' ?> rounded-pill px-3">Declined (<?= $countRejectedFulfill ?>)</a>
            </div>

            <div class="d-flex flex-column gap-3">
                <?php if (empty($fulfillmentRequests)): ?>
                    <div class="custom-card p-5 text-center text-muted">
                        <i class="bi bi-inbox fs-1 d-block mb-3 text-gold"></i>
                        <h5 class="fw-semibold">No fulfillment requests found</h5>
                        <p class="small mb-3">You do not have any donor fulfillment requests matching this filter.</p>
                        <a href="<?= $baseUrl ?>organization/post-need.php" class="btn btn-gold btn-sm">+ Post a New Need</a>
                    </div>
                <?php else: ?>
                    <?php foreach ($fulfillmentRequests as $fr): ?>
                        <?php
                            $hist = $fulfillHistories[$fr['id']] ?? [];
                            $issues = $fulfillIssues[$fr['id']] ?? [];
                            $status = $fr['status'];
                            $hasOpenIssue = false;
                            foreach ($issues as $issCheck) {
                                if ($issCheck['status'] === 'open') {
                                    $hasOpenIssue = true;
                                    break;
                                }
                            }

                            $statusBadgeClass = 'badge-warning';
                            $statusText = 'Pending Review';
                            if ($status === 'accepted') {
                                $statusBadgeClass = 'badge-navy';
                                $statusText = 'Accepted · Awaiting Shipment';
                            } elseif ($status === 'in_transit') {
                                $statusBadgeClass = 'bg-info text-dark';
                                $statusText = 'In Transit · Shipped by Donor';
                            } elseif ($status === 'completed' || $status === 'delivered') {
                                $statusBadgeClass = 'badge-success';
                                $statusText = 'Completed · Receipt Confirmed';
                            } elseif ($status === 'rejected') {
                                $statusBadgeClass = 'badge-neutral';
                                $statusText = 'Declined';
                            }
                        ?>
                        <div class="custom-card p-4">
                            <div class="d-flex flex-column flex-md-row justify-content-between align-items-start gap-4">
                                <div class="d-flex align-items-start gap-3 flex-grow-1 w-100">
                                    <img src="<?= getAvatarUrl($fr['donor_avatar'] ?? null) ?>" alt="<?= e($fr['donor_name']) ?>" class="rounded-circle border object-fit-cover d-none d-sm-block mt-1 flex-shrink-0" width="60" height="60">
                                    <div class="flex-grow-1">
                                        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                            <h3 class="h5 fw-semibold mb-0 text-dark"><?= e($fr['donor_name']) ?></h3>
                                            <span class="badge bg-gold text-dark" style="font-size:0.75rem;">
                                                Offered <?= e($fr['requested_quantity']) ?> item(s)
                                            </span>
                                            <span class="badge-custom <?= $statusBadgeClass ?>">
                                                <?= e($statusText) ?>
                                            </span>
                                            <span class="small text-muted ms-auto">Request #<?= (int)$fr['id'] ?></span>
                                        </div>

                                        <div class="small mb-2">
                                            <span class="text-muted">Target Need:</span>
                                            <strong class="text-dark">"<?= e($fr['need_title']) ?>"</strong>
                                            <span class="text-muted ms-1">(<?= (int)$fr['quantity_fulfilled'] ?> / <?= (int)$fr['quantity_needed'] ?> fulfilled)</span>
                                        </div>

                                        <!-- Offer timestamps pill row -->
                                        <div class="d-flex flex-wrap gap-3 small text-muted my-2 p-2.5 bg-light rounded-2 border">
                                            <span><i class="bi bi-clock me-1"></i> Submitted: <strong><?= date('M j, Y · g:i A', strtotime($fr['created_at'])) ?></strong></span>
                                            <?php if (!empty($fr['scheduled_delivery_date'])): ?>
                                                <span><i class="bi bi-calendar-event text-primary me-1"></i> Expected Delivery: <strong class="text-dark"><?= date('M j, Y · g:i A', strtotime($fr['scheduled_delivery_date'])) ?></strong></span>
                                            <?php endif; ?>
                                            <?php if (!empty($fr['shipped_at'])): ?>
                                                <span><i class="bi bi-truck text-info me-1"></i> Shipped: <strong><?= date('M j, Y · g:i A', strtotime($fr['shipped_at'])) ?></strong></span>
                                            <?php endif; ?>
                                            <?php if (!empty($fr['delivered_at'])): ?>
                                                <span><i class="bi bi-check-circle-fill text-success me-1"></i> Delivered: <strong><?= date('M j, Y · g:i A', strtotime($fr['delivered_at'])) ?></strong></span>
                                            <?php endif; ?>
                                            <?php if (!empty($fr['response_date'])): ?>
                                                <span><i class="bi bi-calendar-check me-1"></i> Response: <strong><?= date('M j, Y', strtotime($fr['response_date'])) ?></strong></span>
                                            <?php endif; ?>
                                        </div>

                                        <!-- Delivery Information Box (Requirement 1.A, 1.B & 2) -->
                                        <?php if (!empty($fr['delivery_address']) || !empty($fr['contact_phone']) || !empty($fr['delivery_notes']) || !empty($fr['scheduled_delivery_date'])): ?>
                                            <div class="p-3 bg-white rounded-3 border my-2.5 shadow-xs">
                                                <div class="small fw-bold text-dark mb-2 d-flex align-items-center gap-1.5">
                                                    <i class="bi bi-geo-alt-fill text-gold"></i> Donor's Delivery Information
                                                </div>
                                                <div class="row g-2 small text-muted">
                                                    <?php if (!empty($fr['scheduled_delivery_date'])): ?>
                                                        <div class="col-md-6">
                                                            <span class="text-secondary fw-semibold">Expected Delivery Date & Time:</span>
                                                            <div class="text-dark fw-medium mt-0.5">
                                                                <i class="bi bi-calendar-event text-primary me-1"></i>
                                                                <?= date('M j, Y · g:i A', strtotime($fr['scheduled_delivery_date'])) ?>
                                                            </div>
                                                        </div>
                                                    <?php endif; ?>
                                                    <?php if (!empty($fr['contact_phone'])): ?>
                                                        <div class="col-md-6">
                                                            <span class="text-secondary fw-semibold">Donor Contact Phone:</span>
                                                            <div class="text-dark fw-medium mt-0.5"><?= e($fr['contact_phone']) ?></div>
                                                        </div>
                                                    <?php endif; ?>
                                                    <?php if (!empty($fr['delivery_address'])): ?>
                                                        <div class="col-md-12">
                                                            <span class="text-secondary fw-semibold">Delivery Location / Drop-off:</span>
                                                            <div class="text-dark fw-medium mt-0.5"><?= e($fr['delivery_address']) ?></div>
                                                        </div>
                                                    <?php endif; ?>
                                                    <?php if (!empty($fr['delivery_notes'])): ?>
                                                        <div class="col-12 mt-2 pt-2 border-top">
                                                            <span class="text-secondary fw-semibold">Delivery Details / Notes:</span>
                                                            <div class="text-dark mt-0.5"><?= nl2br(e($fr['delivery_notes'])) ?></div>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        <?php endif; ?>

                                        <?php if (!empty($fr['message'])): ?>
                                            <div class="p-3 bg-light rounded-3 mb-2 small text-muted border">
                                                <strong>Donor's Note:</strong><br>
                                                "<?= nl2br(e($fr['message'])) ?>"
                                            </div>
                                        <?php endif; ?>

                                        <?php if (!empty($fr['donor_notes'])): ?>
                                            <div class="p-3 bg-parchment rounded-3 mb-2 small text-dark border">
                                                <strong><i class="bi bi-chat-left-quote me-1 text-gold"></i> Your Response Note:</strong><br>
                                                <?= nl2br(e($fr['donor_notes'])) ?>
                                            </div>
                                        <?php endif; ?>

                                        <!-- Delivery Problem / Missing Delivery Reports Display (Requirement 2) -->
                                        <?php if (!empty($issues)): ?>
                                            <div class="mt-3 p-3 bg-light rounded-3 border border-warning">
                                                <div class="d-flex align-items-center justify-content-between mb-2">
                                                    <span class="small fw-bold text-dark"><i class="bi bi-exclamation-octagon-fill text-warning me-1"></i> Delivery Issue Reports (<?= count($issues) ?>)</span>
                                                </div>
                                                <?php foreach ($issues as $iss): ?>
                                                    <div class="p-3 bg-white rounded-2 border mb-2 small">
                                                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                                                            <span class="fw-bold <?= $iss['reporter_role'] === 'donor' ? 'text-primary' : 'text-danger' ?>">
                                                                <i class="bi <?= $iss['reporter_role'] === 'donor' ? 'bi-person-fill' : 'bi-building' ?> me-1"></i>
                                                                <?= e($iss['reporter_name']) ?> (<?= ucfirst($iss['reporter_role']) ?>)
                                                                <?php if ($iss['issue_type'] === 'missing_delivery'): ?>
                                                                    <span class="badge bg-danger-subtle text-danger border border-danger-subtle ms-1">Missing Delivery</span>
                                                                <?php else: ?>
                                                                    <span class="badge bg-warning-subtle text-dark border border-warning-subtle ms-1">Delivery Problem</span>
                                                                <?php endif; ?>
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
                                                        <div class="text-dark mb-2"><?= nl2br(e($iss['description'])) ?></div>

                                                        <?php if (!empty($iss['resolution_notes'])): ?>
                                                            <div class="alert alert-secondary py-2 px-2 small mb-2 text-break">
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
                                                                        <span class="text-muted" style="font-size:0.75rem;"><?= e($rep['message']) ?></span>
                                                                        <span class="text-muted" style="font-size:0.68rem;">· <?= timeAgo($rep['created_at']) ?></span>
                                                                    </div>
                                                                <?php endforeach; ?>
                                                            </div>
                                                        <?php endif; ?>

                                                        <!-- Actions: Reply or Resolve (Allowed only on open issues during accepted/in-transit) -->
                                                        <?php if (in_array($status, ['accepted', 'in_transit']) && $iss['status'] === 'open'): ?>
                                                            <div class="d-flex flex-wrap gap-2 pt-2 border-top align-items-center">
                                                                <form method="POST" action="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment" class="d-flex gap-1 flex-grow-1">
                                                                    <?= csrfField() ?>
                                                                    <input type="hidden" name="action" value="reply_delivery_issue">
                                                                    <input type="hidden" name="issue_id" value="<?= $iss['id'] ?>">
                                                                    <input type="text" name="message" class="form-control form-control-sm form-control-custom" placeholder="Reply or add an update..." required>
                                                                    <button type="submit" class="btn btn-navy btn-sm px-2" title="Send Reply"><i class="bi bi-reply-fill"></i></button>
                                                                </form>

                                                                <form method="POST" action="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment" class="d-inline">
                                                                    <?= csrfField() ?>
                                                                    <input type="hidden" name="action" value="resolve_delivery_issue">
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

                                        <!-- Compact 6-Stage Stepper -->
                                        <?php
                                            $isRejectedInline   = ($status === 'rejected');
                                            $isAcceptedInline   = in_array($status, ['accepted', 'in_transit', 'delivered', 'completed']);
                                            $isInTransitInline  = in_array($status, ['in_transit', 'delivered', 'completed']);
                                            $isDeliveredInline  = in_array($status, ['delivered', 'completed']);
                                            $isCompletedInline  = ($status === 'completed');
                                            $isPendingInline    = ($status === 'pending');

                                            if ($isRejectedInline) {
                                                $stages = [
                                                    ['num' => 1, 'label' => 'Submitted',    'done' => true,  'active' => false, 'danger' => false],
                                                    ['num' => 2, 'label' => 'Under Review', 'done' => true,  'active' => false, 'danger' => false],
                                                    ['num' => 3, 'label' => 'Declined',     'done' => false, 'active' => true,  'danger' => true],
                                                ];
                                            } else {
                                                $stages = [
                                                    ['num' => 1, 'label' => 'Submitted',    'done' => true,                 'active' => false, 'danger' => false],
                                                    ['num' => 2, 'label' => 'Under Review', 'done' => $isAcceptedInline,    'active' => $isPendingInline, 'danger' => false],
                                                    ['num' => 3, 'label' => 'Accepted',     'done' => $isInTransitInline,   'active' => $status === 'accepted', 'danger' => false],
                                                    ['num' => 4, 'label' => 'In Transit',   'done' => $isDeliveredInline,   'active' => $status === 'in_transit', 'danger' => false],
                                                    ['num' => 5, 'label' => 'Delivered',    'done' => $isCompletedInline,   'active' => $status === 'delivered', 'danger' => false],
                                                    ['num' => 6, 'label' => 'Completed',    'done' => $isCompletedInline,   'active' => false, 'danger' => false],
                                                ];
                                            }
                                        ?>
                                        <div class="mt-3 pt-2 border-top">
                                            <div class="d-flex justify-content-between position-relative px-2 py-1">
                                                <div class="position-absolute top-50 start-0 translate-middle-y w-100 bg-secondary-subtle" style="height:2px; z-index:0;"></div>
                                                <?php foreach ($stages as $stg): ?>
                                                    <?php
                                                        $circleClass = 'bg-white text-muted border';
                                                        if (!empty($stg['danger'])) {
                                                            $circleClass = 'bg-danger text-white border-danger';
                                                        } elseif (!empty($stg['done'])) {
                                                            $circleClass = 'bg-success text-white border-success';
                                                        } elseif (!empty($stg['active'])) {
                                                            $circleClass = 'bg-primary text-white border-primary shadow-sm';
                                                        }
                                                    ?>
                                                    <div class="text-center position-relative" style="z-index:1;">
                                                        <div class="rounded-circle d-flex align-items-center justify-content-center mx-auto <?= $circleClass ?>" style="width:26px; height:26px; font-size:0.75rem; font-weight:600;">
                                                            <?php if (!empty($stg['danger'])): ?>
                                                                <i class="bi bi-x"></i>
                                                            <?php elseif (!empty($stg['done'])): ?>
                                                                <i class="bi bi-check"></i>
                                                            <?php else: ?>
                                                                <?= $stg['num'] ?>
                                                            <?php endif; ?>
                                                        </div>
                                                        <span class="d-none d-sm-block text-muted mt-1" style="font-size:0.68rem;"><?= $stg['label'] ?></span>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>

                                        <div class="small text-muted d-flex flex-wrap gap-3 mt-3">
                                            <?php if (!empty($fr['donor_email'])): ?>
                                                <span><i class="bi bi-envelope me-1"></i> <?= e($fr['donor_email']) ?></span>
                                            <?php endif; ?>
                                            <?php if (!empty($fr['donor_phone'])): ?>
                                                <span><i class="bi bi-telephone me-1"></i> <?= e($fr['donor_phone']) ?></span>
                                            <?php endif; ?>
                                            <?php if (!empty($fr['donor_city'])): ?>
                                                <span><i class="bi bi-geo-alt me-1"></i> <?= e($fr['donor_city']) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>

                                <!-- Right Column: Organization Decision Controls -->
                                <div class="flex-shrink-0 text-md-end">
                                    <?php if ($status === 'pending'): ?>
                                        <div class="d-flex flex-column gap-2">
                                            <button type="button" class="btn btn-gold btn-sm px-4" data-bs-toggle="modal" data-bs-target="#acceptFulfillModal<?= $fr['id'] ?>">
                                                <i class="bi bi-check-lg me-1"></i> Accept Request
                                            </button>
                                            <button type="button" class="btn btn-outline-custom btn-sm px-4 text-danger" data-bs-toggle="modal" data-bs-target="#rejectFulfillModal<?= $fr['id'] ?>">
                                                <i class="bi bi-x-circle me-1"></i> Reject
                                            </button>
                                            <button type="button" class="btn btn-outline-custom btn-sm px-3" data-bs-toggle="modal" data-bs-target="#timelineModal<?= $fr['id'] ?>">
                                                <i class="bi bi-clock-history me-1"></i> Detailed Timeline
                                            </button>
                                        </div>
                                    <?php elseif ($status === 'accepted'): ?>
                                        <div class="d-flex flex-column gap-2">
                                            <span class="badge bg-primary text-white px-3 py-2">
                                                <i class="bi bi-hourglass-split me-1"></i> Accepted · Awaiting Shipment
                                            </span>
                                            <button type="button" class="btn btn-outline-warning text-dark btn-sm px-3" data-bs-toggle="modal" data-bs-target="#reportOrgIssueModal<?= $fr['id'] ?>">
                                                <i class="bi bi-exclamation-triangle me-1"></i> Report Delivery Issue
                                            </button>
                                            <?php if ($hasOpenIssue): ?>
                                                <button type="button" class="btn btn-outline-danger btn-sm px-3" data-bs-toggle="modal" data-bs-target="#declineUnresolvedModal<?= $fr['id'] ?>">
                                                    <i class="bi bi-x-circle me-1"></i> Decline Request
                                                </button>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-outline-custom btn-sm px-3" data-bs-toggle="modal" data-bs-target="#timelineModal<?= $fr['id'] ?>">
                                                <i class="bi bi-clock-history me-1"></i> Detailed Timeline
                                            </button>
                                        </div>
                                    <?php elseif ($status === 'in_transit'): ?>
                                        <div class="d-flex flex-column gap-2">
                                            <button type="button" class="btn btn-success btn-sm px-4 shadow-sm" data-bs-toggle="modal" data-bs-target="#confirmReceiptModal<?= $fr['id'] ?>">
                                                <i class="bi bi-check2-all me-1"></i> Confirm Receipt
                                            </button>
                                            <button type="button" class="btn btn-outline-warning text-dark btn-sm px-3" data-bs-toggle="modal" data-bs-target="#reportOrgIssueModal<?= $fr['id'] ?>">
                                                <i class="bi bi-exclamation-circle me-1"></i> Report Delivery Issue
                                            </button>
                                            <button type="button" class="btn btn-outline-danger btn-sm px-3" data-bs-toggle="modal" data-bs-target="#reportMissingModal<?= $fr['id'] ?>">
                                                <i class="bi bi-exclamation-triangle me-1"></i> Report Missing Delivery
                                            </button>
                                            <?php if ($hasOpenIssue): ?>
                                                <button type="button" class="btn btn-outline-danger btn-sm px-3" data-bs-toggle="modal" data-bs-target="#declineUnresolvedModal<?= $fr['id'] ?>">
                                                    <i class="bi bi-x-circle me-1"></i> Decline Request
                                                </button>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-outline-custom btn-sm px-3" data-bs-toggle="modal" data-bs-target="#timelineModal<?= $fr['id'] ?>">
                                                <i class="bi bi-clock-history me-1"></i> Detailed Timeline
                                            </button>
                                        </div>
                                    <?php elseif ($status === 'completed' || $status === 'delivered'): ?>
                                        <div class="d-flex flex-column gap-2">
                                            <span class="badge bg-success text-white px-3 py-2">
                                                <i class="bi bi-check-all fs-6 me-1"></i> Completed · Receipt Confirmed
                                            </span>
                                            <button type="button" class="btn btn-outline-custom btn-sm px-3" data-bs-toggle="modal" data-bs-target="#timelineModal<?= $fr['id'] ?>">
                                                <i class="bi bi-clock-history me-1"></i> Detailed Timeline
                                            </button>
                                        </div>
                                    <?php elseif ($status === 'rejected'): ?>
                                        <div class="d-flex flex-column gap-2">
                                            <span class="badge bg-secondary text-white px-3 py-2">
                                                <i class="bi bi-x-circle me-1"></i> Declined
                                            </span>
                                            <button type="button" class="btn btn-outline-custom btn-sm px-3" data-bs-toggle="modal" data-bs-target="#timelineModal<?= $fr['id'] ?>">
                                                <i class="bi bi-clock-history me-1"></i> Detailed Timeline
                                            </button>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Accept Modal -->
                        <div class="modal fade text-start" id="acceptFulfillModal<?= $fr['id'] ?>" tabindex="-1">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content border-0 shadow-lg rounded-4">
                                    <div class="modal-header border-bottom bg-parchment">
                                        <h5 class="modal-title font-display fw-semibold">Accept Fulfillment Offer</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <form method="POST" action="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="accept_fulfillment">
                                        <input type="hidden" name="request_id" value="<?= $fr['id'] ?>">
                                        <div class="modal-body p-4">
                                            <p class="small text-muted mb-3">
                                                Accepting this offer will add <strong><?= e($fr['requested_quantity']) ?></strong> items toward need <strong>"<?= e($fr['need_title']) ?>"</strong>. The donor will receive an acceptance notification.
                                            </p>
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
                        <div class="modal fade text-start" id="rejectFulfillModal<?= $fr['id'] ?>" tabindex="-1">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content border-0 shadow-lg rounded-4">
                                    <div class="modal-header border-bottom bg-parchment">
                                        <h5 class="modal-title font-display fw-semibold text-danger">Reject Fulfillment Offer</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <form method="POST" action="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="reject_fulfillment">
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

                        <!-- Confirm Receipt Modal (Requirement 1.D) -->
                        <div class="modal fade text-start" id="confirmReceiptModal<?= $fr['id'] ?>" tabindex="-1">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content border-0 shadow-lg rounded-4">
                                    <div class="modal-header border-bottom bg-parchment">
                                        <h5 class="modal-title font-display fw-semibold text-dark"><i class="bi bi-check2-circle text-success me-1"></i> Confirm Receipt of Items</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <form method="POST" action="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="confirm_receipt">
                                        <input type="hidden" name="request_id" value="<?= $fr['id'] ?>">
                                        <div class="modal-body p-4">
                                            <p class="small text-muted mb-3">
                                                Please confirm that you have physically received the <strong><?= (int)$fr['requested_quantity'] ?></strong> item(s) from donor <strong><?= e($fr['donor_name']) ?></strong> for need <strong>"<?= e($fr['need_title']) ?>"</strong>.
                                            </p>
                                            <div class="p-2.5 bg-light rounded-2 border mb-3 small">
                                                <?php if (!empty($fr['scheduled_delivery_date'])): ?>
                                                    <div><strong>Expected Handover:</strong> <?= date('M j, Y · g:i A', strtotime($fr['scheduled_delivery_date'])) ?></div>
                                                <?php endif; ?>
                                                <?php if (!empty($fr['contact_phone'])): ?>
                                                    <div><strong>Donor Phone:</strong> <?= e($fr['contact_phone']) ?></div>
                                                <?php endif; ?>
                                                <?php if (!empty($fr['delivery_address'])): ?>
                                                    <div><strong>Drop-off Location:</strong> <?= e($fr['delivery_address']) ?></div>
                                                <?php endif; ?>
                                            </div>
                                            <label class="form-label small fw-semibold text-muted">Receipt Confirmation Note or Feedback (Optional)</label>
                                            <textarea name="notes" class="form-control form-control-custom" rows="3" placeholder="Thank the donor or provide receipt acknowledgment..."></textarea>
                                        </div>
                                        <div class="modal-footer border-top p-3 bg-light">
                                            <button type="button" class="btn btn-outline-custom btn-sm" data-bs-dismiss="modal">Cancel</button>
                                            <button type="submit" class="btn btn-success btn-sm px-4">Confirm Receipt</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>

                        <!-- Report Delivery Issue Modal (Organization - Accepted or In Transit) -->
                        <?php if (in_array($status, ['accepted', 'in_transit'])): ?>
                        <div class="modal fade text-start" id="reportOrgIssueModal<?= $fr['id'] ?>" tabindex="-1">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content border-0 shadow-lg rounded-4">
                                    <div class="modal-header border-bottom bg-warning text-dark">
                                        <h5 class="modal-title font-display fw-semibold"><i class="bi bi-exclamation-circle-fill me-1"></i> Report Delivery Issue</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <form method="POST" action="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="report_delivery_problem">
                                        <input type="hidden" name="request_id" value="<?= $fr['id'] ?>">
                                        <div class="modal-body p-4">
                                            <div class="alert alert-info small mb-3">
                                                <i class="bi bi-info-circle me-1"></i> Describe the scheduling, contact, or delivery problem so you and the donor can resolve it before taking further action.
                                            </div>
                                            <label class="form-label small fw-semibold text-dark">Issue Description <span class="text-danger">*</span></label>
                                            <textarea name="description" class="form-control form-control-custom" rows="3" required minlength="5" placeholder="e.g. Donor unreachable to coordinate drop-off time, damaged items, or address mismatch..."></textarea>
                                        </div>
                                        <div class="modal-footer border-top p-3 bg-light">
                                            <button type="button" class="btn btn-outline-custom btn-sm" data-bs-dismiss="modal">Cancel</button>
                                            <button type="submit" class="btn btn-warning text-dark fw-semibold btn-sm px-4">Submit Issue Report</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <!-- Report Missing Delivery Modal (Requirement 2.B - In Transit only) -->
                        <?php if ($status === 'in_transit'): ?>
                        <div class="modal fade text-start" id="reportMissingModal<?= $fr['id'] ?>" tabindex="-1">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content border-0 shadow-lg rounded-4">
                                    <div class="modal-header border-bottom bg-danger text-white">
                                        <h5 class="modal-title font-display fw-semibold"><i class="bi bi-exclamation-triangle-fill me-1"></i> Report Missing Delivery</h5>
                                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                    </div>
                                    <form method="POST" action="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="report_missing_delivery">
                                        <input type="hidden" name="request_id" value="<?= $fr['id'] ?>">
                                        <div class="modal-body p-4">
                                            <div class="alert alert-warning small mb-3">
                                                <i class="bi bi-info-circle me-1"></i> The donor marked this delivery as shipped, but your organization has not received it. Reporting this will immediately notify the donor and record the issue.
                                            </div>
                                            <label class="form-label small fw-semibold text-dark">Problem Description <span class="text-danger">*</span></label>
                                            <textarea name="description" class="form-control form-control-custom" rows="3" required placeholder="Explain why the delivery is missing or any attempts made to contact the donor..."></textarea>
                                        </div>
                                        <div class="modal-footer border-top p-3 bg-light">
                                            <button type="button" class="btn btn-outline-custom btn-sm" data-bs-dismiss="modal">Cancel</button>
                                            <button type="submit" class="btn btn-danger btn-sm px-4">Submit Missing Report</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <!-- Decline Unresolved Request Modal (Requirement 1 - Only when an unresolved issue exists) -->
                        <?php if (in_array($status, ['accepted', 'in_transit']) && $hasOpenIssue): ?>
                        <div class="modal fade text-start" id="declineUnresolvedModal<?= $fr['id'] ?>" tabindex="-1">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content border-0 shadow-lg rounded-4">
                                    <div class="modal-header border-bottom bg-danger text-white">
                                        <h5 class="modal-title font-display fw-semibold"><i class="bi bi-x-circle-fill me-1"></i> Decline Fulfillment Request</h5>
                                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                    </div>
                                    <form method="POST" action="<?= $baseUrl ?>organization/my-requests.php?tab=fulfillment">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="decline_unresolved_request">
                                        <input type="hidden" name="request_id" value="<?= $fr['id'] ?>">
                                        <div class="modal-body p-4">
                                            <div class="alert alert-warning small mb-3">
                                                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                                                If delivery problems cannot be resolved with the donor, declining this request will update its status to <strong>Declined</strong> and notify the donor. Any pledged quantity will be restored to your need.
                                            </div>
                                            <label class="form-label small fw-semibold text-dark">Reason for Declining <span class="text-danger">*</span></label>
                                            <textarea name="decline_reason" class="form-control form-control-custom" rows="3" placeholder="Explain why the request is being declined..." required minlength="3"></textarea>
                                            <div class="form-text small text-muted">This reason will be recorded in the request history and sent to the donor.</div>
                                        </div>
                                        <div class="modal-footer border-top p-3 bg-light">
                                            <button type="button" class="btn btn-outline-custom btn-sm" data-bs-dismiss="modal">Cancel</button>
                                            <button type="submit" class="btn btn-danger btn-sm px-4">Confirm Decline</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <!-- Detailed Timeline Modal (Requirement 1.E) -->
                        <div class="modal fade text-start" id="timelineModal<?= $fr['id'] ?>" tabindex="-1">
                            <div class="modal-dialog modal-dialog-centered modal-lg">
                                <div class="modal-content border-0 shadow-lg rounded-4">
                                    <div class="modal-header border-bottom bg-parchment">
                                        <div>
                                            <h5 class="modal-title font-display fw-semibold mb-0">Delivery & Status Timeline</h5>
                                            <span class="small text-muted">Request #<?= $fr['id'] ?> · Need: <?= e($fr['need_title']) ?></span>
                                        </div>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <div class="modal-body p-4">
                                        <?= renderRequestTimelineHtml($fr, $hist) ?>
                                    </div>
                                    <div class="modal-footer border-top p-3 bg-light">
                                        <button type="button" class="btn btn-outline-custom btn-sm" data-bs-dismiss="modal">Close</button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

        <?php else: ?>
            <!-- TAB 2: OUTGOING ITEM REQUESTS (Requests organization sent to Donors for listed items) -->
            <div class="d-flex flex-wrap gap-2 mb-4">
                <a href="<?= $baseUrl ?>organization/my-requests.php?tab=items&status=all" class="btn btn-sm <?= ($statusFilter === 'all') ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">All (<?= $countTotalItemReqs ?>)</a>
                <a href="<?= $baseUrl ?>organization/my-requests.php?tab=items&status=pending" class="btn btn-sm <?= ($statusFilter === 'pending') ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Pending</a>
                <a href="<?= $baseUrl ?>organization/my-requests.php?tab=items&status=accepted" class="btn btn-sm <?= ($statusFilter === 'accepted') ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Accepted</a>
                <a href="<?= $baseUrl ?>organization/my-requests.php?tab=items&status=in_transit" class="btn btn-sm <?= ($statusFilter === 'in_transit') ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">In Transit</a>
                <a href="<?= $baseUrl ?>organization/my-requests.php?tab=items&status=delivered" class="btn btn-sm <?= ($statusFilter === 'delivered') ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Delivered</a>
                <a href="<?= $baseUrl ?>organization/my-requests.php?tab=items&status=rejected" class="btn btn-sm <?= ($statusFilter === 'rejected') ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Declined</a>
            </div>

            <div class="d-flex flex-column gap-3">
                <?php if (empty($itemRequests)): ?>
                    <div class="custom-card p-5 text-center text-muted">
                        <i class="bi bi-inbox fs-1 d-block mb-3 text-gold"></i>
                        <h5 class="fw-semibold">No requests found</h5>
                        <p class="small mb-3">Your organization has not submitted any item requests matching this filter.</p>
                        <a href="<?= $baseUrl ?>organization/browse-donations.php" class="btn btn-gold btn-sm">Browse Donations</a>
                    </div>
                <?php else: ?>
                    <?php foreach ($itemRequests as $req): ?>
                        <?php 
                            $statusClass = 'badge-warning';
                            if ($req['status'] === 'accepted') $statusClass = 'badge-navy';
                            elseif ($req['status'] === 'in_transit') $statusClass = 'badge-navy';
                            elseif ($req['status'] === 'delivered') $statusClass = 'badge-success';
                            elseif ($req['status'] === 'rejected') $statusClass = 'badge-neutral';
                            
                            $imgSrc = !empty($req['primary_image']) ? $baseUrl . $req['primary_image'] : $baseUrl . 'assets/images/categories/clothing.jpg';
                        ?>
                        <div class="custom-card p-4">
                            <div class="d-flex flex-column flex-md-row justify-content-between align-items-start gap-4">
                                <div class="d-flex align-items-start gap-3 flex-grow-1">
                                    <img src="<?= $imgSrc ?>" alt="<?= e($req['item_title']) ?>" class="rounded-3 object-fit-cover d-none d-sm-block" width="70" height="70">
                                    <div>
                                        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                            <h3 class="h5 fw-semibold mb-0">
                                                <a href="<?= $baseUrl ?>donation-details.php?id=<?= $req['donation_id'] ?>" class="text-dark text-decoration-none hover-gold">
                                                    <?= e($req['item_title']) ?>
                                                </a>
                                            </h3>
                                            <span class="badge-custom <?= $statusClass ?>"><?= ucfirst(str_replace('_', ' ', e($req['status']))) ?></span>
                                        </div>

                                        <div class="small text-muted mb-2">
                                            Owner Donor: <strong><?= e($req['donor_name']) ?></strong> · Qty: <strong><?= e($req['requested_quantity']) ?></strong> · Delivery: <strong><?= ucfirst(e($req['delivery_type'])) ?></strong>
                                        </div>

                                        <div class="p-3 bg-light rounded-3 mb-2 small text-muted">
                                            <strong>Your Request Message:</strong><br>
                                            "<?= nl2br(e($req['message'])) ?>"
                                        </div>

                                        <?php if (!empty($req['donor_notes'])): ?>
                                            <div class="p-3 bg-parchment rounded-3 mb-2 small text-dark">
                                                <strong><i class="bi bi-chat-left-quote me-1 text-gold"></i> Donor Response:</strong><br>
                                                <?= nl2br(e($req['donor_notes'])) ?>
                                            </div>
                                        <?php endif; ?>

                                        <div class="small text-muted">
                                            <i class="bi bi-clock me-1"></i> Submitted <?= timeAgo($req['created_at']) ?>
                                            <?php if (!empty($req['donor_phone'])): ?>
                                                · <i class="bi bi-telephone ms-2 me-1"></i> <?= e($req['donor_phone']) ?>
                                            <?php endif; ?>
                                            <?php if (!empty($req['donor_email'])): ?>
                                                · <i class="bi bi-envelope ms-2 me-1"></i> <?= e($req['donor_email']) ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>

                                <div class="flex-shrink-0 text-md-end">
                                    <?php if ($req['status'] === 'pending'): ?>
                                        <span class="badge badge-gold px-3 py-2 text-dark">
                                            <i class="bi bi-hourglass-split me-1"></i> Awaiting Donor Review
                                        </span>
                                    <?php elseif ($req['status'] === 'accepted'): ?>
                                        <span class="badge bg-success text-white px-3 py-2">
                                            <i class="bi bi-check-circle me-1"></i> Accepted by Donor
                                        </span>
                                    <?php elseif ($req['status'] === 'in_transit'): ?>
                                        <span class="badge bg-primary text-white px-3 py-2">
                                            <i class="bi bi-truck me-1"></i> In Transit
                                        </span>
                                    <?php elseif ($req['status'] === 'delivered'): ?>
                                        <span class="text-success small fw-semibold"><i class="bi bi-check-all fs-5 me-1"></i> Completed</span>
                                    <?php elseif ($req['status'] === 'rejected'): ?>
                                        <span class="text-muted small fw-semibold"><i class="bi bi-x-circle me-1"></i> Declined by Donor</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>

    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
