<?php
/**
 * Smart Donation - Organization Donation Details
 */

require_once __DIR__ . '/../includes/functions.php';

$id = (int) ($_GET['id'] ?? 0);
if ($id > 0) {
    header("Location: " . getBaseUrl() . "donation-details.php?id=" . $id);
    exit;
} else {
    header("Location: " . getBaseUrl() . "organization/browse-donations.php");
    exit;
}
