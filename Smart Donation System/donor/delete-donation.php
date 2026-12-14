<?php
/**
 * Smart Donation - Delete Donation Action (Donor)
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
$id = (int)($_REQUEST['id'] ?? 0);
$token = $_REQUEST['csrf_token'] ?? '';

if (!verifyCSRFToken($token)) {
    setFlashMessage('danger', 'Security validation failed (CSRF token missing or invalid). Action aborted.');
    header("Location: " . getBaseUrl() . "donor/my-donations.php");
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM donations WHERE id = ? AND donor_id = ?");
$stmt->execute([$id, $donorId]);
$donation = $stmt->fetch();

if ($donation) {
    // Preserve the actual item name before deleting the record
    $itemTitle = $donation['title'];

    // Check if there is request history attached to this donation
    $stmtReqs = $pdo->prepare("SELECT COUNT(*) FROM donation_requests WHERE donation_id = ?");
    $stmtReqs->execute([$id]);
    $reqCount = (int)$stmtReqs->fetchColumn();

    if ($reqCount > 0) {
        setFlashMessage('warning', "Cannot delete \"{$itemTitle}\" because it has linked request history. Please use \"Cancel Donation\" instead to preserve the request and audit history.");
        header("Location: " . getBaseUrl() . "donor/my-donations.php");
        exit;
    }

    try {
        $pdo->beginTransaction();
        
        // Remove uploaded files if not default assets
        $stmtImg = $pdo->prepare("SELECT image_path FROM donation_images WHERE donation_id = ?");
        $stmtImg->execute([$id]);
        $imgs = $stmtImg->fetchAll(PDO::FETCH_COLUMN);

        foreach ($imgs as $imgPath) {
            if (strpos($imgPath, 'uploads/') === 0 && file_exists(__DIR__ . '/../' . $imgPath)) {
                @unlink(__DIR__ . '/../' . $imgPath);
            }
        }

        // Delete the donation record (foreign keys cascade)
        $pdo->prepare("DELETE FROM donations WHERE id = ? AND donor_id = ?")->execute([$id, $donorId]);
        logActivity($pdo, $donorId, 'Donation Deleted', "Deleted donation listing: {$itemTitle} (ID #{$id})");
        $pdo->commit();

        setFlashMessage('success', "\"{$itemTitle}\" has been deleted successfully.");
    } catch (Exception $e) {
        $pdo->rollBack();
        setFlashMessage('danger', 'Error deleting "' . $itemTitle . '": ' . $e->getMessage());
    }
} else {
    setFlashMessage('danger', 'Listing not found or access denied.');
}

header("Location: " . getBaseUrl() . "donor/my-donations.php");
exit;
