<?php
/**
 * Smart Donation - Organization Registration Shortcut
 */
require_once __DIR__ . '/includes/functions.php';
header("Location: " . getBaseUrl() . "register.php?role=organization");
exit;
