<?php
/**
 * Smart Donation - Global My Requests Router
 * Redirects users to the appropriate My Requests page based on their authenticated role.
 */

require_once __DIR__ . '/config/Database.php';
require_once __DIR__ . '/includes/auth.php';

$baseUrl = getBaseUrl();

if (!isLoggedIn()) {
    header("Location: " . $baseUrl . "login.php?redirect=" . urlencode('my-requests.php'));
    exit;
}

$user = currentUser();
if ($user['role'] === 'donor') {
    header("Location: " . $baseUrl . "donor/my-requests.php");
    exit;
} elseif ($user['role'] === 'organization') {
    header("Location: " . $baseUrl . "organization/my-requests.php");
    exit;
} elseif ($user['role'] === 'admin') {
    header("Location: " . $baseUrl . "admin/requests.php");
    exit;
} else {
    header("Location: " . $baseUrl . "index.php");
    exit;
}
