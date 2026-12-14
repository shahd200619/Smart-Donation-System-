<?php
/**
 * Smart Donation - Logout Action
 */

require_once __DIR__ . '/config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

if (isLoggedIn()) {
    logActivity($pdo, currentUser()['id'] ?? null, 'User Logout', 'Signed out of session');
    logoutUser();
}

setFlashMessage('info', 'You have been signed out successfully.');
header("Location: " . getBaseUrl() . "index.php");
exit;
