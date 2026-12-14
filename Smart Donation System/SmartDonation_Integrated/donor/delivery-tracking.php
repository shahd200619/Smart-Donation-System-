<?php
/**
 * Smart Donation - Donor Delivery Tracking Router & Legacy Handler
 * Safely redirects users to the unified My Requests & Delivery Tracking page
 * while preserving full backward-compatibility for existing URLs, bookmarks, and test suites.
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireDonor();

$user = currentUser();
$donorId = (int)$user['id'];
$baseUrl = getBaseUrl();

// Automatically sync any fulfilled needs
syncFulfilledNeeds($pdo);

// Handle POST actions for backward compatibility (e.g. legacy forms and test suites)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed (CSRF). Action aborted.');
        header("Location: " . $baseUrl . "donor/my-requests.php?section=in_transit");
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
        setFlashMessage('danger', 'Unauthorized: Delivery request not found or access denied.');
        header("Location: " . $baseUrl . "donor/my-requests.php?section=in_transit");
        exit;
    }

    $reqTitle = $targetReq['need_title'] ?: ($targetReq['donation_title'] ?: 'Donation');

    if ($action === 'mark_shipped') {
        if ($targetReq['status'] === 'completed' || $targetReq['status'] === 'delivered') {
            setFlashMessage('warning', 'Action not allowed: This delivery has already been confirmed as completed.');
            header("Location: " . $baseUrl . "donor/my-requests.php?section=completed");
            exit;
        }

        if ($targetReq['status'] !== 'accepted') {
            setFlashMessage('warning', 'Only accepted fulfillment requests can be marked as shipped.');
            header("Location: " . $baseUrl . "donor/my-requests.php?section=ready_to_ship");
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
                "Donor {$user['name']} has started delivering {$targetReq['requested_quantity']} item(s) for: \"{$reqTitle}\".",
                'organization/my-requests.php?tab=fulfillment',
                'status_change'
            );
            logActivity($pdo, $donorId, 'Fulfillment Shipped', "Marked request #{$requestId} for {$reqTitle} as in transit");
            $pdo->commit();
            setFlashMessage('success', 'Delivery marked as shipped! Status updated to In Transit.');
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log("Error marking shipped in delivery tracking: " . $e->getMessage());
            setFlashMessage('danger', 'Could not update delivery status. Please try again.');
        }
        header("Location: " . $baseUrl . "donor/my-requests.php?section=in_transit");
        exit;

    } elseif ($action === 'report_delivery_problem') {
        if ($targetReq['status'] === 'completed' || $targetReq['status'] === 'delivered') {
            setFlashMessage('warning', 'Action not allowed: Delivery problems cannot be reported on completed deliveries.');
            header("Location: " . $baseUrl . "donor/my-requests.php?section=completed");
            exit;
        }

        if (!in_array($targetReq['status'], ['accepted', 'in_transit'])) {
            setFlashMessage('warning', 'Action not allowed: Delivery issues can only be reported for accepted or in-transit deliveries.');
            header("Location: " . $baseUrl . "donor/my-requests.php?section=in_transit");
            exit;
        }

        $problemDesc = sanitize($_POST['description'] ?? '');
        if (empty($problemDesc)) {
            setFlashMessage('danger', 'Please provide a detailed description of the delivery issue.');
            header("Location: " . $baseUrl . "donor/my-requests.php?section=in_transit");
            exit;
        }

        try {
            $pdo->beginTransaction();
            $issueId = createDeliveryIssue($pdo, $requestId, $donorId, 'donor', 'delivery_problem', $problemDesc);
            createNotification(
                $pdo,
                (int)$targetReq['org_user_id'],
                'Delivery Problem Reported',
                "Donor {$user['name']} reported a delivery problem for request #{$requestId} (\"{$reqTitle}\"): " . mb_substr($problemDesc, 0, 70),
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

    } elseif ($action === 'reply_delivery_issue') {
        if (!in_array($targetReq['status'], ['accepted', 'in_transit'])) {
            setFlashMessage('warning', 'Action not allowed: Replies are only permitted for accepted or in-transit deliveries.');
            header("Location: " . $baseUrl . "donor/my-requests.php?section=in_transit");
            exit;
        }
        $issueId = (int)($_POST['issue_id'] ?? 0);
        $stmtIss = $pdo->prepare("SELECT id, status FROM delivery_issues WHERE id = ? AND request_id = ?");
        $stmtIss->execute([$issueId, $requestId]);
        $issueRow = $stmtIss->fetch(PDO::FETCH_ASSOC);
        if (!$issueRow || $issueRow['status'] !== 'open') {
            setFlashMessage('warning', 'Action not allowed: Delivery issue not found or already resolved.');
            header("Location: " . $baseUrl . "donor/my-requests.php?section=in_transit");
            exit;
        }
        $replyMsg = sanitize($_POST['message'] ?? '');
        if (!empty($replyMsg)) {
            addDeliveryIssueReply($pdo, $issueId, $donorId, 'donor', $replyMsg);
            createNotification($pdo, (int)$targetReq['org_user_id'], 'Delivery Issue Update', "Donor {$user['name']} replied on delivery issue for request #{$requestId}.", 'organization/my-requests.php?tab=fulfillment', 'status_change');
            setFlashMessage('success', 'Reply posted successfully.');
        }
        header("Location: " . $baseUrl . "donor/my-requests.php?section=in_transit");
        exit;

    } elseif ($action === 'resolve_delivery_issue') {
        if (!in_array($targetReq['status'], ['accepted', 'in_transit'])) {
            setFlashMessage('warning', 'Action not allowed: Issues can only be resolved on accepted or in-transit deliveries.');
            header("Location: " . $baseUrl . "donor/my-requests.php?section=in_transit");
            exit;
        }
        $issueId = (int)($_POST['issue_id'] ?? 0);
        $stmtIss = $pdo->prepare("SELECT id, status FROM delivery_issues WHERE id = ? AND request_id = ?");
        $stmtIss->execute([$issueId, $requestId]);
        $issueRow = $stmtIss->fetch(PDO::FETCH_ASSOC);
        if (!$issueRow || $issueRow['status'] !== 'open') {
            setFlashMessage('warning', 'Action not allowed: Delivery issue not found or already resolved.');
            header("Location: " . $baseUrl . "donor/my-requests.php?section=in_transit");
            exit;
        }
        $resNotes = sanitize($_POST['resolution_notes'] ?? '');
        resolveDeliveryIssue($pdo, $issueId, $resNotes ?: 'Resolved by donor');
        createNotification($pdo, (int)$targetReq['org_user_id'], 'Delivery Issue Resolved', "Donor {$user['name']} marked the delivery problem for request #{$requestId} as resolved.", 'organization/my-requests.php?tab=fulfillment', 'status_change');
        setFlashMessage('success', 'Delivery issue marked as resolved!');
        header("Location: " . $baseUrl . "donor/my-requests.php?section=in_transit");
        exit;
    }
}

// ── GET Request: Safely redirect to the unified My Requests & Delivery Tracking page ──
$query = $_GET;
if (!isset($query['section']) && !isset($query['status'])) {
    $query['section'] = 'in_transit';
}
$queryString = http_build_query($query);
header("Location: " . $baseUrl . "donor/my-requests.php" . ($queryString ? "?" . $queryString : ""));
exit;
