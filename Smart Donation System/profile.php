<?php
/**
 * Smart Donation - Root Profile Router
 * Redirects authenticated users to their role-specific profile page
 */

require_once __DIR__ . '/config/Database.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

$baseUrl = getBaseUrl();

if (!isLoggedIn()) {
    header("Location: " . $baseUrl . "login.php?redirect=" . urlencode("profile.php"));
    exit;
}

$role = userRole();
if ($role === 'admin') {
    header("Location: " . $baseUrl . "admin/profile.php");
    exit;
} elseif ($role === 'organization') {
    header("Location: " . $baseUrl . "organization/edit-profile.php");
    exit;
} else {
    header("Location: " . $baseUrl . "donor/profile.php");
    exit;
}
