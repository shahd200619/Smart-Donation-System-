<?php
/**
 * Smart Donation - Admin Login Shortcut
 */
require_once __DIR__ . '/../includes/functions.php';
header("Location: " . getBaseUrl() . "login.php?redirect=admin/dashboard.php");
exit;
