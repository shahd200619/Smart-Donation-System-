<?php
/**
 * Smart Donation - Cancel Donation Action (Donor)
 * Allows donors to safely cancel their own donation listings with strict ownership checks,
 * CSRF protection, and safeguarding of active requests.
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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    setFlashMessage('danger', 'Invalid request method.');
    header("Location: " . $baseUrl . "donor/my-donations.php");
    exit;
}

$token = $_POST['csrf_token'] ?? '';
if (!verifyCSRFToken($token)) {
    setFlashMessage('danger', 'Security validation failed (CSRF token missing or invalid). Action aborted.');
    header("Location: " . $baseUrl . "donor/my-donations.php");
    exit;
}

$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    setFlashMessage('danger', 'Invalid donation ID specified.');
    header("Location: " . $baseUrl . "donor/my-donations.php");
    exit;
}

try {
    $pdo->beginTransaction();

    // Lock and inspect donation with strict donor ownership check
    $stmt = $pdo->prepare("SELECT * FROM donations WHERE id = ? AND donor_id = ? FOR UPDATE");
    $stmt->execute([$id, $donorId]);
    $donation = $stmt->fetch();

    if (!$donation) {
        $pdo->rollBack();
        setFlashMessage('danger', 'Donation listing not found or you are not authorized to cancel it.');
        header("Location: " . $baseUrl . "donor/my-donations.php");
        exit;
    }

    $itemTitle = $donation['title'];

    if ($donation['status'] === 'cancelled') {
        $pdo->rollBack();
        setFlashMessage('warning', "\"{$itemTitle}\" is already cancelled.");
        header("Location: " . $baseUrl . "donor/my-donations.php");
        exit;
    }

    if ($donation['status'] === 'completed') {
        $pdo->rollBack();
        setFlashMessage('warning', "Completed donations cannot be cancelled because they have already been delivered.");
        header("Location: " . $baseUrl . "donor/my-donations.php");
        exit;
    }

    // Safety Check: Check for active accepted or in-transit delivery commitments
    $stmtActive = $pdo->prepare("
        SELECT COUNT(*) FROM donation_requests 
        WHERE donation_id = ? AND status IN ('accepted', 'in_transit')
    ");
    $stmtActive->execute([$id]);
    $activeCount = (int)$stmtActive->fetchColumn();

    $curQuantity = (int)$donation['quantity'];

    if ($activeCount > 0) {
        // If there is unreserved remaining quantity, allow cancelling the unreserved portion
        if ($curQuantity > 0) {
            $pdo->prepare("UPDATE donations SET quantity = 0, status = 'reserved', updated_at = NOW() WHERE id = ? AND donor_id = ?")->execute([$id, $donorId]);
            logActivity($pdo, $donorId, 'Remaining Quantity Cancelled', "Donor cancelled remaining {$curQuantity} unreserved unit(s) of {$itemTitle} (ID #{$id}) while preserving {$activeCount} active commitment(s)");
            $pdo->commit();
            setFlashMessage('success', "Remaining {$curQuantity} available unit(s) of \"{$itemTitle}\" have been cancelled and removed from Browse Donations. Your {$activeCount} active delivery commitment(s) remain safely preserved.");
            header("Location: " . $baseUrl . "donor/my-donations.php");
            exit;
        } else {
            // All units are committed to active deliveries
            $pdo->rollBack();
            setFlashMessage('warning', "Cannot cancel \"{$itemTitle}\" because all units are currently in active accepted or in-transit delivery commitments with the organization. Please coordinate with the organization in Delivery Tracking.");
            header("Location: " . $baseUrl . "donor/my-donations.php");
            exit;
        }
    }

    // Safely cancel any pending requests attached to this donation and notify organizations
    $stmtPending = $pdo->prepare("
        SELECT r.id, r.org_id, o.user_id AS org_user_id, o.org_name 
        FROM donation_requests r
        JOIN organizations o ON r.org_id = o.id
        WHERE r.donation_id = ? AND r.status = 'pending'
    ");
    $stmtPending->execute([$id]);
    $pendingReqs = $stmtPending->fetchAll();

    if (!empty($pendingReqs)) {
        $pdo->prepare("
            UPDATE donation_requests 
            SET status = 'cancelled', donor_notes = 'Donation listing cancelled by donor', updated_at = NOW() 
            WHERE donation_id = ? AND status = 'pending'
        ")->execute([$id]);

        foreach ($pendingReqs as $pReq) {
            if (!empty($pReq['org_user_id'])) {
                createNotification(
                    $pdo,
                    (int)$pReq['org_user_id'],
                    'Donation Request Cancelled',
                    "The donor cancelled listing \"{$itemTitle}\". Your pending request has been cancelled.",
                    'organization/my-requests.php',
                    'status_change'
                );
            }
        }
    }

    // Update donation status to 'cancelled' and set quantity to 0
    $pdo->prepare("UPDATE donations SET quantity = 0, status = 'cancelled', updated_at = NOW() WHERE id = ? AND donor_id = ?")->execute([$id, $donorId]);

    logActivity($pdo, $donorId, 'Donation Cancelled', "Donor cancelled donation listing: {$itemTitle} (ID #{$id})");
    $pdo->commit();

    setFlashMessage('success', "Donation listing \"{$itemTitle}\" has been cancelled successfully.");
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    setFlashMessage('danger', 'Error cancelling donation: ' . $e->getMessage());
}

header("Location: " . $baseUrl . "donor/my-donations.php");
exit;
