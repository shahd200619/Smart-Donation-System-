<?php
/**
 * Smart Donation - Contact Redirect
 * The Contact page has been removed from the public experience.
 * Direct visits are automatically redirected to the homepage.
 */

require_once __DIR__ . '/includes/functions.php';

$baseUrl = getBaseUrl();
header("Location: " . $baseUrl . "index.php", true, 301);
exit;
