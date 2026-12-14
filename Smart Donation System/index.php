<?php
/**
 * Smart Donation - Home Page
 * Matching Lovable Design Reference Exactly
 */

require_once __DIR__ . '/config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

$pageTitle = 'SmartDonation — Give What You Have, Find Who Needs It';
require_once __DIR__ . '/includes/header.php';

// Fetch live statistics from MySQL (100% database-calculated, no hardcoded fallbacks)
try {
    // A. Donations Count: Actual valid and publicly available donation products uploaded by Donors
    $donationsCount = (int)$pdo->query("
        SELECT COUNT(*) 
        FROM donations d 
        JOIN users u ON d.donor_id = u.id 
        WHERE u.role = 'donor' 
          AND u.status = 'active' 
          AND d.status = 'available' 
          AND d.quantity > 0 
          AND NOT EXISTS (SELECT 1 FROM donation_requests dr WHERE dr.donation_id = d.id AND dr.need_id IS NOT NULL)
          AND d.title NOT LIKE 'Fulfillment:%'
    ")->fetchColumn();

    // B. Verified Organizations: Only approved / verified organizations
    $orgsCount = (int)$pdo->query("
        SELECT COUNT(*) 
        FROM organizations 
        WHERE verification_status = 'approved'
    ")->fetchColumn();

    // C. Total Requests: Calculated using actual existing request records in donation_requests
    $requestsTotal = (int)$pdo->query("
        SELECT COUNT(*) 
        FROM donation_requests
    ")->fetchColumn();

    // D. Fulfillment Rate: (Successfully Fulfilled Quantity / Total Requested Quantity) * 100
    $qtyRow = $pdo->query("
        SELECT 
            COALESCE(SUM(requested_quantity), 0) AS total_qty,
            COALESCE(SUM(CASE WHEN status IN ('delivered', 'completed') THEN requested_quantity ELSE 0 END), 0) AS fulfilled_qty
        FROM donation_requests
    ")->fetch(PDO::FETCH_ASSOC);
    $totalReqQty = (int)($qtyRow['total_qty'] ?? 0);
    $fulfilledReqQty = (int)($qtyRow['fulfilled_qty'] ?? 0);
    $fulfillmentRate = ($totalReqQty > 0) ? (int)round(($fulfilledReqQty / $totalReqQty) * 100) : 0;

    // Fetch active categories (up to 6 for the grid)
    $categories = $pdo->query("SELECT * FROM categories WHERE is_active = 1 LIMIT 6")->fetchAll();

    // Fetch latest available donations uploaded strictly by Donors (up to 6)
    $latestDonations = $pdo->query("
        SELECT d.*, c.name AS category_name, di.image_path AS primary_image, u.name AS donor_name
        FROM donations d
        JOIN categories c ON d.category_id = c.id
        LEFT JOIN donation_images di ON d.id = di.donation_id AND di.is_primary = 1
        JOIN users u ON d.donor_id = u.id
        WHERE u.role = 'donor'
          AND u.status = 'active'
          AND d.status = 'available'
          AND d.quantity > 0
          AND NOT EXISTS (SELECT 1 FROM donation_requests dr WHERE dr.donation_id = d.id AND dr.need_id IS NOT NULL)
          AND d.title NOT LIKE 'Fulfillment:%'
        ORDER BY d.created_at DESC
        LIMIT 6
    ")->fetchAll();

    // Fetch verified organizations
    $verifiedOrgs = $pdo->query("
        SELECT * FROM organizations 
        WHERE verification_status = 'approved' 
        ORDER BY since_year ASC, id ASC 
        LIMIT 4
    ")->fetchAll();
} catch (Exception $e) {
    $donationsCount = 0;
    $orgsCount = 0;
    $requestsTotal = 0;
    $fulfillmentRate = 0;
    $categories = [];
    $latestDonations = [];
    $verifiedOrgs = [];
}
?>

<main class="flex-grow-1">
    <?php if (!empty($_SESSION['flash_messages'])): ?>
        <!-- Flash Alerts (Rendered only when active to eliminate hero gap) -->
        <div class="container-xl pt-3">
            <?php displayAlerts(); ?>
        </div>
    <?php endif; ?>

    <!-- 1. Hero Section -->
    <section class="hero-wrapper">
        <img src="<?= $baseUrl ?>assets/images/hero.jpg" alt="Volunteers sorting donations" class="hero-bg-img" loading="eager" fetchpriority="high">
        <div class="hero-overlay"></div>
        <div class="container-xl hero-content">
            <div class="row">
                <div class="col-lg-8 col-md-10">
                    <div class="eyebrow eyebrow-gold mb-3">
                        <span class="gold-rule"></span> Charity, organized
                    </div>
                    <h1 class="hero-title mb-4">
                        Give what you have.<br>
                        <span class="text-gradient-gold">Find who needs it.</span>
                    </h1>
                    <p class="text-cream opacity-75 fs-5 mb-4 leading-relaxed" style="max-width: 580px;">
                        SmartDonation connects individual donors with verified charitable organizations. List the clothes, books, and furniture you no longer use — and connect directly with the organizations that need them.
                    </p>
                    <div class="d-flex flex-wrap gap-3 mb-4">
                        <?php if (!$user): ?>
                            <!-- Guest Actions -->
                            <a href="<?= $baseUrl ?>donations.php" class="btn btn-gold btn-lg px-4 fs-6">
                                Browse Donations <i class="bi bi-arrow-right ms-1"></i>
                            </a>
                            <a href="<?= $baseUrl ?>register.php" class="btn btn-hero-outline btn-lg px-4 fs-6">
                                List an Item to Donate
                            </a>
                        <?php elseif ($user['role'] === 'organization'): ?>
                            <!-- Organization Actions -->
                            <a href="<?= $baseUrl ?>organization/browse-donations.php" class="btn btn-gold btn-lg px-4 fs-6">
                                Browse Available Items <i class="bi bi-arrow-right ms-1"></i>
                            </a>
                            <a href="<?= $baseUrl ?>organization/post-need.php" class="btn btn-hero-outline btn-lg px-4 fs-6">
                                <i class="bi bi-card-checklist me-1"></i> Post a Need
                            </a>
                        <?php elseif ($user['role'] === 'admin'): ?>
                            <!-- Admin Actions -->
                            <a href="<?= $baseUrl ?>admin/dashboard.php" class="btn btn-gold btn-lg px-4 fs-6">
                                <i class="bi bi-shield-check me-1"></i> Admin Console
                            </a>
                            <a href="<?= $baseUrl ?>donations.php" class="btn btn-hero-outline btn-lg px-4 fs-6">
                                Browse Donations
                            </a>
                        <?php else: ?>
                            <!-- Donor Actions (Browse Donations and List Item removed) -->
                            <a href="<?= $baseUrl ?>needs.php" class="btn btn-gold btn-lg px-4 fs-6">
                                View Needs Board <i class="bi bi-arrow-right ms-1"></i>
                            </a>
                            <a href="<?= $baseUrl ?>donor/dashboard.php" class="btn btn-hero-outline btn-lg px-4 fs-6">
                                Donor Dashboard
                            </a>
                        <?php endif; ?>
                    </div>
                    <div class="d-flex align-items-center gap-2 text-cream opacity-60 small">
                        <i class="bi bi-patch-check-fill text-gold fs-5"></i>
                        <span>Every organization on SmartDonation is identity-verified before it can request a single item.</span>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- 2. Statistics Bar (Real MySQL Statistics) -->
    <section class="hero-stat-bar">
        <div class="container-xl">
            <div class="row g-4 text-center">
                <div class="col-6 col-md-3">
                    <div class="stat-val"><?= number_format($donationsCount) ?></div>
                    <div class="eyebrow mt-1 text-cream opacity-60">DONOR PRODUCTS</div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="stat-val"><?= number_format($orgsCount) ?></div>
                    <div class="eyebrow mt-1 text-cream opacity-60">VERIFIED ORGANIZATIONS</div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="stat-val"><?= number_format($requestsTotal) ?></div>
                    <div class="eyebrow mt-1 text-cream opacity-60">TOTAL REQUESTS</div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="stat-val"><?= $fulfillmentRate ?>%</div>
                    <div class="eyebrow mt-1 text-cream opacity-60">FULFILLMENT RATE</div>
                </div>
            </div>
        </div>
    </section>

    <!-- 3. Categories Grid -->
    <section class="py-5">
        <div class="container-xl py-4">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
                <div>
                    <div class="eyebrow mb-2">
                        <span class="gold-rule"></span> What you can give
                    </div>
                    <h2 class="display-5 fw-semibold mb-0">Every item finds its place</h2>
                </div>
                <?php if (!$user || $user['role'] !== 'donor'): ?>
                <a href="<?= $baseUrl ?>donations.php" class="text-navy fw-semibold text-decoration-none d-inline-flex align-items-center gap-1 hover-gold">
                    See all listings <i class="bi bi-arrow-right"></i>
                </a>
                <?php endif; ?>
            </div>

            <div class="row g-3 g-lg-4">
                <?php foreach ($categories as $cat): ?>
                    <?php 
                        $catHref = ($user && $user['role'] === 'donor') ? ($baseUrl . 'needs.php?category=' . urlencode($cat['slug'])) : ($baseUrl . 'donations.php?category=' . urlencode($cat['slug']));
                    ?>
                    <div class="col-6 col-md-4 col-lg-2">
                        <a href="<?= $catHref ?>" class="category-card">
                            <div class="ratio ratio-1x1 overflow-hidden">
                                <img src="<?= $baseUrl ?>assets/images/categories/<?= e($cat['image']) ?>" alt="<?= e($cat['name']) ?>" class="category-thumb" loading="lazy">
                            </div>
                            <span class="category-title"><?= e($cat['name']) ?></span>
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- 4. How SmartDonation Works -->
    <section class="bg-parchment py-5">
        <div class="container-xl py-4">
            <div class="text-center max-w-xl mx-auto mb-5">
                <div class="eyebrow justify-content-center mb-2">
                    <span class="gold-rule"></span> Simple by design <span class="gold-rule"></span>
                </div>
                <h2 class="display-5 fw-semibold">How SmartDonation works</h2>
            </div>

            <div class="row g-4">
                <!-- Step 1 -->
                <div class="col-md-4">
                    <div class="custom-card p-4 h-100 position-relative">
                        <span class="font-display position-absolute top-0 end-0 me-4 mt-2 fs-1 fw-bold opacity-20 text-gold">01</span>
                        <div class="logo-icon-box rounded-3 mb-4" style="width:48px; height:48px; background-color:var(--navy); color:var(--gold);">
                            <i class="bi bi-card-checklist fs-4"></i>
                        </div>
                        <h3 class="h4 fw-semibold mb-2">List or request</h3>
                        <p class="text-muted small leading-relaxed mb-0">
                            Donors publish items they want to give away. Verified organizations publish exactly what the people they serve need right now.
                        </p>
                    </div>
                </div>

                <!-- Step 2 -->
                <div class="col-md-4">
                    <div class="custom-card p-4 h-100 position-relative">
                        <span class="font-display position-absolute top-0 end-0 me-4 mt-2 fs-1 fw-bold opacity-20 text-gold">02</span>
                        <div class="logo-icon-box rounded-3 mb-4" style="width:48px; height:48px; background-color:var(--navy); color:var(--gold);">
                            <i class="bi bi-heart-pulse-fill fs-4"></i>
                        </div>
                        <h3 class="h4 fw-semibold mb-2">Connect &amp; review</h3>
                        <p class="text-muted small leading-relaxed mb-0">
                            Verified organizations browse and request listed items, while donors can respond directly to urgent needs on the Needs Board.
                        </p>
                    </div>
                </div>

                <!-- Step 3 -->
                <div class="col-md-4">
                    <div class="custom-card p-4 h-100 position-relative">
                        <span class="font-display position-absolute top-0 end-0 me-4 mt-2 fs-1 fw-bold opacity-20 text-gold">03</span>
                        <div class="logo-icon-box rounded-3 mb-4" style="width:48px; height:48px; background-color:var(--navy); color:var(--gold);">
                            <i class="bi bi-truck fs-4"></i>
                        </div>
                        <h3 class="h4 fw-semibold mb-2">Track to delivery</h3>
                        <p class="text-muted small leading-relaxed mb-0">
                            Every request is tracked from offer to accepted to delivered, so both sides see exactly where their kindness stands.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- 5. Latest Donations Section -->
    <section class="py-5">
        <div class="container-xl py-4">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-3 mb-4">
                <div>
                    <div class="eyebrow mb-2">
                        <span class="gold-rule"></span> Fresh on the platform
                    </div>
                    <h2 class="display-5 fw-semibold mb-0">Latest donations</h2>
                </div>
                <?php if (!$user || $user['role'] !== 'donor'): ?>
                <a href="<?= $baseUrl ?>donations.php" class="btn btn-outline-custom btn-sm">
                    <i class="bi bi-search me-1"></i> Browse all
                </a>
                <?php endif; ?>
            </div>

            <div class="row g-4">
                <?php if (empty($latestDonations)): ?>
                    <div class="col-12 text-center py-5">
                        <p class="text-muted">No donations listed yet.</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($latestDonations as $item): ?>
                        <?php 
                            $statusBadge = 'badge-success';
                            if ($item['status'] === 'reserved') $statusBadge = 'badge-warning';
                            elseif ($item['status'] === 'matched') $statusBadge = 'badge-gold';
                            
                            $imgSrc = !empty($item['primary_image']) ? $baseUrl . $item['primary_image'] : $baseUrl . 'assets/images/categories/' . strtolower(str_replace(' ', '', $item['category_name'])) . '.jpg';
                        ?>
                        <div class="col-md-6 col-lg-4">
                            <div class="donation-card">
                                <div class="donation-img-wrap">
                                    <img src="<?= $imgSrc ?>" alt="<?= e($item['title']) ?>" loading="lazy">
                                    <div class="donation-badges-left">
                                        <span class="badge-custom badge-navy"><?= e($item['category_name']) ?></span>
                                    </div>
                                    <div class="donation-badges-right">
                                        <span class="badge-custom <?= $statusBadge ?>"><?= ucfirst(e($item['status'])) ?></span>
                                    </div>
                                </div>
                                <div class="donation-body">
                                    <h3 class="donation-title">
                                        <a href="<?= $baseUrl ?>donation-details.php?id=<?= $item['id'] ?>" class="text-decoration-none text-dark hover-gold">
                                            <?= e($item['title']) ?>
                                        </a>
                                    </h3>
                                    <div class="donation-meta">
                                        <i class="bi bi-geo-alt"></i> <?= e($item['location']) ?> · <?= timeAgo($item['created_at']) ?>
                                    </div>
                                    <div class="donation-footer">
                                        <span>
                                            <i class="bi bi-box-seam me-1"></i> Qty <?= e($item['quantity']) ?> · <?= e($item['condition_state']) ?>
                                        </span>
                                        <a href="<?= $baseUrl ?>donation-details.php?id=<?= $item['id'] ?>" class="view-link text-decoration-none">
                                            View details →
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- 6. Verified Organizations Section -->
    <section class="bg-navy-deep py-5 text-cream">
        <div class="container-xl py-4">
            <div class="text-center max-w-xl mx-auto mb-5">
                <div class="eyebrow eyebrow-gold justify-content-center mb-2">
                    <span class="gold-rule"></span> Trusted partners <span class="gold-rule"></span>
                </div>
                <h2 class="display-5 fw-semibold text-cream">Verified organizations</h2>
                <p class="text-cream opacity-70 small mx-auto mt-2" style="max-width: 550px;">
                    Each organization is reviewed and verified by our team before it can request donations from the community.
                </p>
            </div>

            <div class="row g-4">
                <?php foreach ($verifiedOrgs as $org): ?>
                    <div class="col-sm-6 col-lg-3">
                        <div class="p-4 rounded-3 h-100 border border-white border-opacity-10 bg-white bg-opacity-10 transition-hover">
                            <i class="bi bi-patch-check-fill text-gold fs-4"></i>
                            <h3 class="h5 fw-semibold text-cream mt-3 mb-1"><?= e($org['org_name']) ?></h3>
                            <p class="text-cream opacity-60 small mb-0">
                                <?= e($org['city']) ?> · <?= e($org['causes']) ?> · Since <?= e($org['since_year']) ?>
                            </p>
                            <a href="<?= $baseUrl ?>organization-details.php?id=<?= $org['id'] ?>" class="btn btn-link text-gold p-0 mt-3 text-decoration-none small">
                                View profile & needs →
                            </a>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- 7. CTA Organization / Role-Aware Banner -->
    <section class="py-5">
        <div class="container-xl py-4">
            <div class="bg-parchment border border-warning border-opacity-25 rounded-4 p-5 text-center shadow-sm">
                <div class="d-inline-flex align-items-center justify-content-center p-3 rounded-circle bg-white shadow-sm mb-3 text-gold fs-1">
                    <i class="bi bi-heart-handshake"></i>
                </div>
                <?php if ($user && $user['role'] === 'organization'): ?>
                    <h2 class="display-5 fw-semibold mb-3">Organization Portal</h2>
                    <p class="text-muted mx-auto mb-4" style="max-width: 580px;">
                        Publish your urgent needs, browse available donor items, and track donation deliveries.
                    </p>
                    <div class="d-flex flex-wrap justify-content-center gap-3">
                        <a href="<?= $baseUrl ?>organization/browse-donations.php" class="btn btn-navy btn-lg px-4 fs-6">
                            Browse Available Items <i class="bi bi-arrow-right ms-1"></i>
                        </a>
                        <a href="<?= $baseUrl ?>organization/post-need.php" class="btn btn-outline-custom btn-lg px-4 fs-6">
                            Post a New Need <i class="bi bi-card-checklist ms-1"></i>
                        </a>
                        <a href="<?= $baseUrl ?>organization/dashboard.php" class="btn btn-outline-custom btn-lg px-4 fs-6">
                            Organization Dashboard
                        </a>
                    </div>
                <?php elseif ($user && $user['role'] === 'admin'): ?>
                    <h2 class="display-5 fw-semibold mb-3">Platform Administration</h2>
                    <p class="text-muted mx-auto mb-4" style="max-width: 580px;">
                        Review pending organization credentials, manage community listings, and monitor platform requests.
                    </p>
                    <div class="d-flex flex-wrap justify-content-center gap-3">
                        <a href="<?= $baseUrl ?>admin/dashboard.php" class="btn btn-navy btn-lg px-4 fs-6">
                            Admin Console <i class="bi bi-shield-check ms-1"></i>
                        </a>
                        <a href="<?= $baseUrl ?>admin/verification.php" class="btn btn-outline-custom btn-lg px-4 fs-6">
                            Verification Queue
                        </a>
                    </div>
                <?php elseif ($user && $user['role'] === 'donor'): ?>
                    <h2 class="display-5 fw-semibold mb-3">Support Verified Charities</h2>
                    <p class="text-muted mx-auto mb-4" style="max-width: 580px;">
                        Review urgent charity requests from verified organizations on the Live Needs Board.
                    </p>
                    <div class="d-flex flex-wrap justify-content-center gap-3">
                        <a href="<?= $baseUrl ?>needs.php" class="btn btn-navy btn-lg px-4 fs-6">
                            View Needs Board <i class="bi bi-arrow-right ms-1"></i>
                        </a>
                        <a href="<?= $baseUrl ?>donor/dashboard.php" class="btn btn-outline-custom btn-lg px-4 fs-6">
                            Donor Dashboard
                        </a>
                    </div>
                <?php else: ?>
                    <h2 class="display-5 fw-semibold mb-3">Are you a charitable organization?</h2>
                    <p class="text-muted mx-auto mb-4" style="max-width: 580px;">
                        Register your organization, get verified, and start publishing your real needs — the community will respond.
                    </p>
                    <div class="d-flex flex-wrap justify-content-center gap-3">
                        <a href="<?= $baseUrl ?>register.php?role=organization" class="btn btn-navy btn-lg px-4 fs-6">
                            Register your organization <i class="bi bi-arrow-right ms-1"></i>
                        </a>
                        <a href="<?= $baseUrl ?>needs.php" class="btn btn-outline-custom btn-lg px-4 fs-6">
                            See what's needed
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </section>
</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
