<?php
/**
 * Global Navbar Component
 * Smart Donation System
 */

$currentScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
$currentDir = basename(dirname($_SERVER['SCRIPT_NAME'] ?? ''));

$dashLink = $baseUrl . 'login.php';
$myRequestsLink = $baseUrl . 'my-requests.php';
if ($user) {
    if ($user['role'] === 'admin') {
        $dashLink = $baseUrl . 'admin/dashboard.php';
        $myRequestsLink = $baseUrl . 'admin/requests.php';
    } elseif ($user['role'] === 'organization') {
        $isOrgApproved = isOrganizationVerified((int)$user['id'], $pdo);
        if (!$isOrgApproved) {
            $dashLink = $baseUrl . 'organization/verification-status.php';
            $myRequestsLink = $baseUrl . 'organization/verification-status.php';
        } else {
            $dashLink = $baseUrl . 'organization/dashboard.php';
            $myRequestsLink = $baseUrl . 'organization/my-requests.php';
        }
    } else {
        $dashLink = $baseUrl . 'donor/dashboard.php';
        $myRequestsLink = $baseUrl . 'donor/my-requests.php';
    }
}

$notifLink = $baseUrl . 'notifications.php';
?>
<header class="site-header">
    <div class="container-xl">
        <nav class="navbar navbar-expand-lg navbar-dark py-2.5">
            <!-- Brand Logo -->
            <a class="site-logo" href="<?= $baseUrl ?>index.php">
                <span class="logo-icon-box">
                    <i class="bi bi-gift-fill"></i>
                </span>
                <span>Smart<span class="text-gold">Donation</span></span>
            </a>

            <!-- Mobile Hamburger Toggle -->
            <button class="navbar-toggler border-0 text-cream p-1" type="button" data-bs-toggle="collapse" data-bs-target="#navbarMainContent" aria-controls="navbarMainContent" aria-expanded="false" aria-label="Toggle navigation">
                <i class="bi bi-list fs-2 text-gold"></i>
            </button>

            <!-- Nav Links & Actions -->
            <div class="collapse navbar-collapse" id="navbarMainContent">
                <ul class="navbar-nav mx-auto mb-2 mb-lg-0 gap-lg-3">
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom <?= ($currentScript === 'index.php' && $currentDir !== 'admin' && $currentDir !== 'donor' && $currentDir !== 'organization') ? 'active' : '' ?>" href="<?= $baseUrl ?>index.php">Home</a>
                    </li>
                    <?php if (!$user || $user['role'] !== 'donor'): ?>
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom <?= ($currentScript === 'donations.php' || $currentScript === 'donation-details.php') ? 'active' : '' ?>" href="<?= $baseUrl ?>donations.php">Browse Donations</a>
                    </li>
                    <?php endif; ?>
                    <?php if (!$user || $user['role'] !== 'organization'): ?>
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom <?= ($currentScript === 'needs.php') ? 'active' : '' ?>" href="<?= $baseUrl ?>needs.php">Needs Board</a>
                    </li>
                    <?php endif; ?>
                    <?php if ($user && in_array($user['role'], ['donor', 'organization'])): ?>
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom <?= in_array($currentDir, ['donor', 'organization']) ? 'active' : '' ?>" href="<?= $dashLink ?>">Dashboard</a>
                    </li>
                    <?php endif; ?>
                    <?php if ($user && $user['role'] === 'admin'): ?>
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom <?= ($currentDir === 'admin') ? 'active' : '' ?>" href="<?= $baseUrl ?>admin/dashboard.php">Admin Console</a>
                    </li>
                    <?php endif; ?>
                </ul>

                <div class="d-flex align-items-center gap-2 mt-3 mt-lg-0">
                    <?php if (!$user): ?>
                        <a href="<?= $baseUrl ?>login.php" class="btn btn-on-navy-ghost text-decoration-none">Sign in</a>
                        <a href="<?= $baseUrl ?>register.php" class="btn btn-gold text-decoration-none">Join SmartDonation</a>
                    <?php else: ?>
                        <!-- Notification Bell -->
                        <div class="d-inline-block me-1">
                            <a href="<?= $notifLink ?>" id="navbarNotificationBtn" class="btn btn-on-navy-ghost position-relative px-2 py-1 text-decoration-none" title="Notifications" aria-label="Notifications">
                                <i class="bi bi-bell fs-5 text-gold"></i>
                                <?php if ($unreadCount > 0): ?>
                                    <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:0.65rem;">
                                        <?= $unreadCount ?>
                                    </span>
                                <?php endif; ?>
                            </a>
                        </div>

                        <!-- User Profile Dropdown -->
                        <div class="dropdown">
                            <button class="btn btn-on-navy-ghost dropdown-toggle d-flex align-items-center gap-2 py-1 px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                <img src="<?= getAvatarUrl($user['avatar'] ?? null) ?>" alt="User Avatar" class="rounded-circle border border-warning object-fit-cover" width="30" height="30">
                                <span class="d-none d-sm-inline text-cream fw-semibold"><?= e(explode(' ', $user['name'])[0]) ?></span>
                                <span class="badge badge-gold text-white" style="font-size:0.68rem; color: #ffffff !important; font-weight: 600;"><?= ucfirst(e($user['role'])) ?></span>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow border-0 mt-2" style="min-width: 230px;">
                                <li class="px-3 py-2 border-bottom">
                                    <div class="fw-semibold text-truncate"><?= e($user['name']) ?></div>
                                    <div class="small text-muted text-truncate"><?= e($user['email']) ?></div>
                                </li>

                                <?php if ($user['role'] === 'donor'): ?>
                                    <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>donor/dashboard.php"><i class="bi bi-speedometer2 me-2 text-gold"></i>Donor Dashboard</a></li>
                                    <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>donor/my-requests.php"><i class="bi bi-send me-2 text-gold"></i>My Requests</a></li>
                                    <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>donor/my-requests.php?section=in_transit"><i class="bi bi-truck me-2 text-gold"></i>Delivery Tracking</a></li>
                                    <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>donor/add-donation.php"><i class="bi bi-plus-circle me-2 text-gold"></i>List an Item to Donate</a></li>
                                    <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>donor/my-donations.php"><i class="bi bi-box-seam me-2 text-gold"></i>My Donations</a></li>
                                    <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>donor/requests.php"><i class="bi bi-inbox me-2 text-gold"></i>Incoming Requests</a></li>
                                    <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>donor/history.php"><i class="bi bi-clock-history me-2 text-gold"></i>Donation History</a></li>
                                    <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>donor/profile.php"><i class="bi bi-person me-2 text-gold"></i>My Profile</a></li>
                                <?php elseif ($user['role'] === 'organization'): ?>
                                    <?php if ($isOrgApproved): ?>
                                        <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>organization/dashboard.php"><i class="bi bi-speedometer2 me-2 text-gold"></i>Organization Dashboard</a></li>
                                        <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>organization/browse-donations.php"><i class="bi bi-search me-2 text-gold"></i>Browse Donations</a></li>
                                        <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>organization/my-requests.php"><i class="bi bi-send me-2 text-gold"></i>My Requests</a></li>
                                        <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>organization/post-need.php"><i class="bi bi-plus-circle me-2 text-gold"></i>Post a Need</a></li>
                                        <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>organization/manage-needs.php"><i class="bi bi-list-check me-2 text-gold"></i>Manage Needs</a></li>
                                        <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>organization/verification-status.php"><i class="bi bi-patch-check me-2 text-gold"></i>Verification Status</a></li>
                                        <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>organization/edit-profile.php"><i class="bi bi-building me-2 text-gold"></i>Organization Profile</a></li>
                                    <?php else: ?>
                                        <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>organization/verification-status.php"><i class="bi bi-patch-check me-2 text-warning"></i>Verification Status <span class="badge bg-warning text-dark ms-1" style="font-size:0.65rem;">Pending</span></a></li>
                                        <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>organization/browse-donations.php"><i class="bi bi-search me-2 text-gold"></i>Browse Donations</a></li>
                                    <?php endif; ?>
                                <?php elseif ($user['role'] === 'admin'): ?>
                                    <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>admin/dashboard.php"><i class="bi bi-shield-check me-2 text-gold"></i>Admin Console</a></li>
                                    <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>admin/verification.php"><i class="bi bi-patch-check me-2 text-gold"></i>Verification Queue</a></li>
                                    <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>admin/users.php"><i class="bi bi-people me-2 text-gold"></i>Manage Users</a></li>
                                    <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>admin/donations.php"><i class="bi bi-box-seam me-2 text-gold"></i>Manage Donations</a></li>
                                    <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>admin/needs.php"><i class="bi bi-card-checklist me-2 text-gold"></i>Manage Needs</a></li>
                                    <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>admin/reports.php"><i class="bi bi-bar-chart me-2 text-gold"></i>Reports & Stats</a></li>
                                    <li><a class="dropdown-item py-2" href="<?= $baseUrl ?>admin/profile.php"><i class="bi bi-person me-2 text-gold"></i>Admin Profile</a></li>
                                <?php endif; ?>

                                <li><hr class="dropdown-divider"></li>
                                <li><a class="dropdown-item py-2 text-danger" href="<?= $baseUrl ?>logout.php"><i class="bi bi-box-arrow-right me-2"></i>Sign Out</a></li>
                            </ul>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </nav>
    </div>
</header>
