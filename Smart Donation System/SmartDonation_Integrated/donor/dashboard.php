<?php
/**
 * Smart Donation - Donor Dashboard
 * Modernized, Professional Donor Portal
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireDonor();

$user    = currentUser();
$donorId = (int)$user['id'];
$baseUrl = getBaseUrl();

// Fetch Real Donor Statistics
$stmtActive = $pdo->prepare("SELECT COUNT(*) FROM donations WHERE donor_id = ? AND status IN ('available', 'reserved', 'matched')");
$stmtActive->execute([$donorId]);
$activeListings = (int)$stmtActive->fetchColumn();

$stmtPend = $pdo->prepare("SELECT COUNT(*) FROM donation_requests WHERE donor_id = ? AND status = 'pending'");
$stmtPend->execute([$donorId]);
$pendingRequests = (int)$stmtPend->fetchColumn();

$stmtDeliv = $pdo->prepare("SELECT COUNT(*) FROM donation_requests WHERE donor_id = ? AND status = 'delivered'");
$stmtDeliv->execute([$donorId]);
$deliveredCount = (int)$stmtDeliv->fetchColumn();

$stmtRating = $pdo->prepare("SELECT rating FROM users WHERE id = ?");
$stmtRating->execute([$donorId]);
$rating = (float)($stmtRating->fetchColumn() ?: 5.0);

// Fetch Total Listings Count for Badge
$stmtTotalCount = $pdo->prepare("SELECT COUNT(*) FROM donations WHERE donor_id = ? AND status != 'cancelled'");
$stmtTotalCount->execute([$donorId]);
$totalListingsCount = (int)$stmtTotalCount->fetchColumn();

// Fetch Donor's Recent Listings (up to 6)
$stmtListings = $pdo->prepare("
    SELECT d.*, c.name AS category_name, di.image_path AS primary_image,
           (SELECT COUNT(*) FROM donation_requests WHERE donation_id = d.id AND status = 'pending') AS has_pending_requests
    FROM donations d
    JOIN categories c ON d.category_id = c.id
    LEFT JOIN donation_images di ON d.id = di.donation_id AND di.is_primary = 1
    WHERE d.donor_id = ? AND d.status != 'cancelled'
    ORDER BY d.created_at DESC
    LIMIT 6
");
$stmtListings->execute([$donorId]);
$myListings = $stmtListings->fetchAll();

// Fetch Donor's Incoming Requests from Organizations (up to 5)
$stmtReqs = $pdo->prepare("
    SELECT r.*, d.title AS item_title, o.org_name, o.verification_status AS org_verified
    FROM donation_requests r
    JOIN donations d ON r.donation_id = d.id
    JOIN organizations o ON r.org_id = o.id
    WHERE r.donor_id = ?
    ORDER BY 
        CASE r.status 
            WHEN 'pending' THEN 1 
            WHEN 'accepted' THEN 2 
            WHEN 'in_transit' THEN 3 
            ELSE 4 
        END,
        r.created_at DESC
    LIMIT 5
");
$stmtReqs->execute([$donorId]);
$requestsReceived = $stmtReqs->fetchAll();

$pageTitle = 'Donor Dashboard — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-4 py-md-5">
    <div class="container-xl">

        <!-- Top Welcome Header -->
        <div class="custom-card p-4 p-md-4 mb-4 border-0 shadow-sm" style="background: linear-gradient(135deg, #ffffff 0%, var(--parchment) 100%);">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                <div class="d-flex align-items-center gap-3">
                    <img src="<?= getAvatarUrl($user['avatar'] ?? null) ?>" alt="Avatar" class="rounded-circle border border-2 border-warning object-fit-cover shadow-sm flex-shrink-0" width="56" height="56">
                    <div>
                        <div class="eyebrow mb-1">
                            <span class="gold-rule"></span> DONOR PORTAL
                        </div>
                        <h1 class="h3 fw-semibold mb-0 text-dark">Welcome back, <?= e($user['name']) ?></h1>
                        <div class="text-muted small mt-1">
                            <i class="bi bi-geo-alt text-gold me-1"></i><?= e($user['city'] ?: 'Egypt') ?>
                            <span class="mx-1">·</span>
                            <span class="text-success fw-semibold"><i class="bi bi-patch-check-fill me-1"></i>Verified Donor</span>
                        </div>
                    </div>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <a href="<?= $baseUrl ?>donor/add-donation.php" class="btn btn-gold d-inline-flex align-items-center gap-2 px-4 py-2.5 shadow-sm fw-semibold">
                        <i class="bi bi-plus-circle-fill"></i>
                        <span>List an Item to Donate</span>
                    </a>
                </div>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <!-- Metric Stat Cards (4 columns) -->
        <div class="row g-3 g-lg-4 mb-5">
            <div class="col-6 col-lg-3">
                <div class="metric-card p-4 h-100">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <span class="metric-label text-muted small fw-semibold text-uppercase" style="letter-spacing: 0.05em;">Active Listings</span>
                        <div class="logo-icon-box bg-parchment text-gold rounded-3" style="width:38px; height:38px;">
                            <i class="bi bi-box-seam fs-5"></i>
                        </div>
                    </div>
                    <div class="metric-value my-1"><?= $activeListings ?></div>
                    <div class="small text-muted">Items available or reserved</div>
                </div>
            </div>

            <div class="col-6 col-lg-3">
                <div class="metric-card p-4 h-100">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <span class="metric-label text-muted small fw-semibold text-uppercase" style="letter-spacing: 0.05em;">Pending Requests</span>
                        <div class="logo-icon-box bg-parchment text-gold rounded-3" style="width:38px; height:38px;">
                            <i class="bi bi-hourglass-split fs-5"></i>
                        </div>
                    </div>
                    <div class="metric-value my-1"><?= $pendingRequests ?></div>
                    <div class="small text-muted">Awaiting your response</div>
                </div>
            </div>

            <div class="col-6 col-lg-3">
                <div class="metric-card p-4 h-100">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <span class="metric-label text-muted small fw-semibold text-uppercase" style="letter-spacing: 0.05em;">Items Delivered</span>
                        <div class="logo-icon-box bg-parchment text-gold rounded-3" style="width:38px; height:38px;">
                            <i class="bi bi-check2-circle fs-5"></i>
                        </div>
                    </div>
                    <div class="metric-value my-1"><?= $deliveredCount ?></div>
                    <div class="small text-muted">Successfully handed over</div>
                </div>
            </div>

            <div class="col-6 col-lg-3">
                <div class="metric-card p-4 h-100">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <span class="metric-label text-muted small fw-semibold text-uppercase" style="letter-spacing: 0.05em;">Donor Rating</span>
                        <div class="logo-icon-box bg-parchment text-gold rounded-3" style="width:38px; height:38px;">
                            <i class="bi bi-star-fill fs-5 text-gold"></i>
                        </div>
                    </div>
                    <div class="metric-value my-1"><?= number_format($rating, 1) ?> <span class="fs-6 text-muted fw-normal">/ 5.0</span></div>
                    <div class="small text-muted">Community trust score</div>
                </div>
            </div>
        </div>

        <!-- Main Dashboard Content Grid -->
        <div class="row g-4 g-lg-5">

            <!-- Left Column: My Listings -->
            <div class="col-lg-7">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <div class="d-flex align-items-center gap-2">
                        <h2 class="h4 fw-semibold mb-0">My Listings</h2>
                        <span class="badge rounded-pill bg-light text-dark border px-2.5 py-1" style="font-size:0.75rem;">
                            <?= $totalListingsCount ?> total
                        </span>
                    </div>
                    <a href="<?= $baseUrl ?>donor/my-donations.php" class="small fw-semibold text-decoration-none hover-gold d-inline-flex align-items-center gap-1">
                        Manage all <i class="bi bi-arrow-right"></i>
                    </a>
                </div>

                <div class="d-flex flex-column gap-3">
                    <?php if (empty($myListings)): ?>
                        <div class="custom-card p-5 text-center text-muted">
                            <i class="bi bi-box-seam fs-1 d-block mb-3 text-gold"></i>
                            <h5 class="fw-semibold text-dark">No donation items listed yet</h5>
                            <p class="small mb-4 text-muted">Share items you no longer need with verified charitable organizations in your community.</p>
                            <a href="<?= $baseUrl ?>donor/add-donation.php" class="btn btn-gold btn-sm px-4 py-2">
                                <i class="bi bi-plus-circle me-1"></i> List an Item to Donate
                            </a>
                        </div>
                    <?php else: ?>
                        <?php foreach ($myListings as $item): ?>
                            <?php 
                                $statusBadge = 'badge-success';
                                if ($item['status'] === 'reserved') $statusBadge = 'badge-gold';
                                elseif ($item['status'] === 'matched') $statusBadge = 'badge-navy';
                                elseif ($item['status'] === 'completed') $statusBadge = 'badge-neutral';
                                
                                $img = !empty($item['primary_image']) ? $baseUrl . $item['primary_image'] : $baseUrl . 'assets/images/categories/clothing.jpg';
                            ?>
                            <div class="custom-card p-3 shadow-sm hover-shadow transition">
                                <div class="d-flex align-items-center justify-content-between gap-3">
                                    <div class="d-flex align-items-center gap-3 min-w-0">
                                        <img src="<?= $img ?>" alt="<?= e($item['title']) ?>" class="rounded-3 object-fit-cover flex-shrink-0" width="68" height="68">
                                        <div class="min-w-0">
                                            <h3 class="h6 fw-semibold mb-1 text-truncate">
                                                <a href="<?= $baseUrl ?>donation-details.php?id=<?= $item['id'] ?>" class="text-dark text-decoration-none hover-gold">
                                                    <?= e($item['title']) ?>
                                                </a>
                                            </h3>
                                            <div class="text-muted small d-flex flex-wrap align-items-center gap-2">
                                                <span><i class="bi bi-box-seam me-1"></i>Qty <?= (int)$item['quantity'] ?></span>
                                                <span>·</span>
                                                <span><?= e($item['category_name']) ?></span>
                                                <span>·</span>
                                                <span><i class="bi bi-geo-alt me-1"></i><?= e($item['location']) ?></span>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="text-end flex-shrink-0">
                                        <span class="badge-custom <?= $statusBadge ?> mb-1 d-inline-block">
                                            <?= ucfirst($item['status']) ?>
                                        </span>
                                        <?php if ($item['has_pending_requests'] > 0): ?>
                                            <div>
                                                <a href="<?= $baseUrl ?>donor/requests.php" class="badge rounded-pill bg-warning text-dark text-decoration-none" style="font-size:0.68rem;">
                                                    <i class="bi bi-bell-fill me-1"></i><?= $item['has_pending_requests'] ?> request(s)
                                                </a>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>

                    <a href="<?= $baseUrl ?>donor/my-donations.php" class="btn btn-outline-custom w-100 py-2.5 text-center mt-1 fw-semibold">
                        View All Listings (<?= $totalListingsCount ?>) <i class="bi bi-arrow-right ms-1"></i>
                    </a>
                </div>
            </div>

            <!-- Right Column: Incoming Requests from Organizations -->
            <div class="col-lg-5">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <div class="d-flex align-items-center gap-2">
                        <h2 class="h4 fw-semibold mb-0">Incoming Requests</h2>
                        <?php if ($pendingRequests > 0): ?>
                            <span class="badge rounded-pill bg-warning text-dark px-2 py-1" style="font-size:0.72rem;">
                                <?= $pendingRequests ?> pending
                            </span>
                        <?php endif; ?>
                    </div>
                    <a href="<?= $baseUrl ?>donor/requests.php" class="small fw-semibold text-decoration-none hover-gold d-inline-flex align-items-center gap-1">
                        View all <i class="bi bi-arrow-right"></i>
                    </a>
                </div>

                <div class="d-flex flex-column gap-3">
                    <?php if (empty($requestsReceived)): ?>
                        <div class="custom-card p-4 text-center text-muted small">
                            <i class="bi bi-inbox fs-2 d-block mb-2 text-gold"></i>
                            <div class="fw-semibold text-dark mb-1">No incoming requests yet</div>
                            <p class="text-muted mb-0">When charitable organizations request items you have listed, their requests will appear here for your review.</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($requestsReceived as $req): ?>
                            <?php 
                                $reqStatusClass = 'badge-warning';
                                if ($req['status'] === 'accepted') $reqStatusClass = 'badge-navy';
                                elseif ($req['status'] === 'in_transit') $reqStatusClass = 'badge-navy';
                                elseif ($req['status'] === 'delivered') $reqStatusClass = 'badge-success';
                                elseif ($req['status'] === 'rejected') $reqStatusClass = 'badge-neutral';
                            ?>
                            <div class="custom-card p-3 shadow-sm hover-shadow transition">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                                    <div class="fw-semibold text-dark small text-truncate">
                                        <?= e($req['item_title']) ?>
                                    </div>
                                    <span class="badge-custom <?= $reqStatusClass ?> flex-shrink-0" style="font-size:0.68rem;">
                                        <?= ucfirst(str_replace('_', ' ', e($req['status']))) ?>
                                    </span>
                                </div>
                                <div class="small text-muted mb-2" style="font-size:0.75rem;">
                                    <i class="bi bi-building me-1 text-gold"></i><?= e($req['org_name']) ?>
                                    <?php if ($req['org_verified'] === 'approved'): ?>
                                        <i class="bi bi-patch-check-fill text-success" title="Verified Charity"></i>
                                    <?php endif; ?>
                                    <span class="mx-1">·</span>
                                    <span>Qty <?= (int)$req['requested_quantity'] ?></span>
                                    <span class="mx-1">·</span>
                                    <span><?= timeAgo($req['created_at']) ?></span>
                                </div>

                                <div class="d-flex justify-content-between align-items-center mt-2 pt-2 border-top border-light">
                                    <span class="small text-muted" style="font-size:0.75rem;">
                                        Status: <strong><?= ucfirst(str_replace('_', ' ', e($req['status']))) ?></strong>
                                    </span>
                                    <?php if (!empty($req['need_id'])): ?>
                                        <a href="<?= $baseUrl ?>donor/requests.php?tab=fulfillment" class="small text-decoration-none text-dark hover-gold fw-semibold" style="font-size:0.75rem;">
                                            View Fulfillment →
                                        </a>
                                    <?php else: ?>
                                        <a href="<?= $baseUrl ?>donor/requests.php?tab=items" class="small text-decoration-none text-dark hover-gold fw-semibold" style="font-size:0.75rem;">
                                            Manage Request →
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>

                    <div class="p-3 rounded-3 bg-parchment small text-muted d-flex align-items-start gap-2">
                        <i class="bi bi-shield-check text-gold fs-5 flex-shrink-0"></i>
                        <div>
                            <strong>Organization Requests:</strong> Verified charities browse and request your listed items. You can accept or decline requests under <a href="<?= $baseUrl ?>donor/requests.php" class="text-dark fw-semibold text-decoration-underline">Incoming Requests</a>.
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
