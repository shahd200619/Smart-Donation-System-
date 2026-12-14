<?php
/**
 * Smart Donation - Global Delivery Tracking Router
 * Redirects users to the unified Requests & Delivery Tracking page based on their authenticated role.
 */

require_once __DIR__ . '/config/Database.php';
require_once __DIR__ . '/includes/auth.php';

$baseUrl = getBaseUrl();

if (!isLoggedIn()) {
    header("Location: " . $baseUrl . "login.php?redirect=" . urlencode('delivery-tracking.php'));
    exit;
}

$user = currentUser();
if ($user['role'] === 'donor') {
    $queryString = $_SERVER['QUERY_STRING'] ?? '';
    header("Location: " . $baseUrl . "donor/my-requests.php" . ($queryString ? "?" . $queryString : "?section=in_transit"));
    exit;
} elseif ($user['role'] === 'organization') {
    header("Location: " . $baseUrl . "organization/my-requests.php?tab=fulfillment");
    exit;
} elseif ($user['role'] === 'admin') {
    header("Location: " . $baseUrl . "admin/requests.php");
    exit;
} else {
    header("Location: " . $baseUrl . "index.php");
    exit;
}
