<?php
/**
 * Smart Donation - Browse Available Donations (Organization View)
 * Browse available donation items published by donors
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireOrganization();

// Prevent browser caching so newly listed donor items appear immediately
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");

$user = currentUser();
$userId = $user['id'];
$baseUrl = getBaseUrl();
$org = getOrganizationRecord($userId, $pdo);
$isVerified = ($org && $org['verification_status'] === 'approved');

// Filter parameters
$search = sanitize($_GET['q'] ?? '');
$categorySlug = sanitize($_GET['category'] ?? '');

// Base query: strictly donation products uploaded by Donor accounts only
$where = [
    "d.status = 'available'",
    "d.quantity > 0",
    "u.role = 'donor'",
    "u.status = 'active'",
    "NOT EXISTS (SELECT 1 FROM donation_requests dr WHERE dr.donation_id = d.id AND dr.need_id IS NOT NULL)",
    "d.title NOT LIKE 'Fulfillment:%'",
    "d.title NOT LIKE 'Shadow:%'",
    "d.title NOT LIKE 'Shadow %'"
];
$params = [];

if (!empty($search)) {
    $where[] = "(d.title LIKE ? OR d.description LIKE ?)";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
}

if (!empty($categorySlug)) {
    $where[] = "c.slug = ?";
    $params[] = $categorySlug;
}

$whereClause = implode(' AND ', $where);

$sql = "
    SELECT d.*, c.name AS category_name, c.slug AS category_slug, di.image_path AS primary_image, u.name AS donor_name
    FROM donations d
    JOIN categories c ON d.category_id = c.id
    LEFT JOIN donation_images di ON d.id = di.donation_id AND di.is_primary = 1
    JOIN users u ON d.donor_id = u.id
    WHERE {$whereClause}
    ORDER BY d.created_at DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$donations = $stmt->fetchAll();

$categories = $pdo->query("SELECT * FROM categories WHERE is_active = 1 ORDER BY name ASC")->fetchAll();

$pageTitle = 'Browse Available Donations — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="mb-4">
            <div class="eyebrow mb-1"><span class="gold-rule"></span> AVAILABLE DONATIONS</div>
            <h1 class="display-6 fw-semibold mb-1">Browse Available Donations</h1>
            <p class="text-muted small">Discover items donated by community members ready to support your organization.</p>
        </div>

        <?php displayAlerts(); ?>

        <?php if (!$isVerified): ?>
            <div class="alert alert-warning py-2 mb-4 small">
                <i class="bi bi-exclamation-triangle-fill me-1"></i> Your organization is pending verification. You can browse donations, but request actions will be unlocked upon administrator approval.
            </div>
        <?php endif; ?>

        <!-- Search & Filter -->
        <div class="custom-card p-3 mb-4">
            <form method="GET" action="<?= $baseUrl ?>organization/browse-donations.php" class="row g-2 align-items-center">
                <div class="col-md-6">
                    <div class="input-icon-group">
                        <i class="bi bi-search input-icon"></i>
                        <input type="text" name="q" class="form-control form-control-custom w-100 <?= !empty($search) ? 'pe-5' : '' ?>" placeholder="Search by item name or keyword..." value="<?= e($search) ?>">
                        <?php if (!empty($search)): ?>
                            <a href="<?= $baseUrl ?>organization/browse-donations.php?<?= http_build_query(array_merge($_GET, ['q' => ''])) ?>" class="search-clear-btn" title="Remove search filter" aria-label="Clear search">
                                <i class="bi bi-x"></i>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="col-md-4">
                    <select name="category" class="form-select form-select-custom">
                        <option value="">All Categories</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= e($cat['slug']) ?>" <?= $categorySlug === $cat['slug'] ? 'selected' : '' ?>><?= e($cat['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-navy w-100">Filter</button>
                </div>
            </form>
        </div>

        <!-- Grid of Donations -->
        <div class="row g-4">
            <?php if (empty($donations)): ?>
                <div class="col-12 py-5 text-center text-muted">
                    <i class="bi bi-box-seam fs-1 d-block mb-3 text-gold"></i>
                    <h5 class="fw-semibold">No available donations found</h5>
                    <p class="small">Check back soon or post a new organizational need.</p>
                </div>
            <?php else: ?>
                <?php foreach ($donations as $item): ?>
                    <?php 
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
                                    <span class="badge-custom badge-success">Available</span>
                                </div>
                            </div>
                            <div class="donation-body">
                                <h3 class="donation-title">
                                    <a href="<?= $baseUrl ?>organization/donation-details.php?id=<?= $item['id'] ?>" class="text-dark text-decoration-none hover-gold">
                                        <?= e($item['title']) ?>
                                    </a>
                                </h3>
                                <div class="donation-meta">
                                    <i class="bi bi-geo-alt"></i> <?= e($item['location']) ?> · Donor: <?= e($item['donor_name']) ?>
                                </div>
                                <p class="text-muted small mb-3 text-truncate-2" style="display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden;">
                                    <?= e($item['description']) ?>
                                </p>
                                <div class="donation-footer">
                                    <span>Qty <?= e($item['quantity']) ?> · <?= e($item['condition_state']) ?></span>
                                    <?php if ($isVerified): ?>
                                        <a href="<?= $baseUrl ?>organization/request-donation.php?id=<?= $item['id'] ?>" class="btn btn-navy btn-sm py-1 px-3">
                                            Request Donation
                                        </a>
                                    <?php else: ?>
                                        <a href="<?= $baseUrl ?>organization/verification-status.php" class="btn btn-outline-secondary btn-sm py-1 px-3" title="Requires Administrator approval">
                                            <i class="bi bi-lock me-1"></i> Awaiting Approval
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
