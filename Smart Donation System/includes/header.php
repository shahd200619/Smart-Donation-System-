<?php
/**
 * Global Header Component
 * Smart Donation System
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';

$pageTitle = $pageTitle ?? 'SmartDonation — Give What You Have, Find Who Needs It';
$baseUrl = getBaseUrl();
$user = currentUser();

// Fetch unread notification count if logged in
$unreadCount = 0;
if ($user) {
    try {
        $stmtNotif = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
        $stmtNotif->execute([$user['id']]);
        $unreadCount = (int)$stmtNotif->fetchColumn();
    } catch (Exception $e) {
        $unreadCount = 0;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?></title>
    <meta name="description" content="SmartDonation connects generous individual donors with verified charitable organizations.">
    
    <!-- Google Fonts: Cormorant Garamond & Fira Sans -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,500;0,600;0,700;1,500;1,600;1,700&family=Fira+Sans:ital,wght@0,300;0,400;0,500;0,600;0,700;1,400&display=swap" rel="stylesheet">
    
    <!-- Bootstrap 5.3 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    
    <!-- Custom Master Stylesheet (Lovable Design System) with Dynamic Cache Buster -->
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
    
    <!-- Favicon -->
    <link rel="icon" type="image/svg+xml" href="<?= $baseUrl ?>assets/images/default/avatar.svg">
</head>
<body class="d-flex flex-column min-vh-100 bg-background">
<?php require_once __DIR__ . '/navbar.php'; ?>
