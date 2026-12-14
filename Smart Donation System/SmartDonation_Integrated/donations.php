<?php
/**
 * Smart Donation - Browse Donations
 * Search, filter, category, condition, pagination
 */

require_once __DIR__ . '/config/Database.php';
$database = new Database();
$pdo = $database->getConnection();

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

// Prevent browser caching so newly listed donor items appear immediately
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");

// Server-side permission check: Donors cannot access Browse Donations
$user = currentUser();
if ($user && $user['role'] === 'donor') {
    setFlashMessage('warning', 'Access restricted. Donors are not permitted to access Browse Donations.');
    header("Location: " . getBaseUrl() . "donor/dashboard.php");
    exit;
}

$pageTitle = 'Browse Donations — SmartDonation';
require_once __DIR__ . '/includes/header.php';

// Filter parameters
$search = sanitize($_GET['q'] ?? '');
$categorySlug = sanitize($_GET['category'] ?? '');
$condition = sanitize($_GET['condition'] ?? '');
$city = sanitize($_GET['city'] ?? '');
$sort = sanitize($_GET['sort'] ?? 'newest');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 9;
$offset = ($page - 1) * $perPage;

// Base query: strictly donation products uploaded by Donor accounts only.
// Excludes:
//   - shadow donation records created for fulfillment requests (need_id IS NOT NULL in donation_requests)
//   - fulfillment-offer shadow records identified by their system-generated title prefix
//   - any donation whose owner is not an active Donor-role user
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
    $where[] = "(d.title LIKE ? OR d.description LIKE ? OR d.location LIKE ?)";
    $term = "%{$search}%";
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

if (!empty($categorySlug)) {
    $where[] = "c.slug = ?";
    $params[] = $categorySlug;
}

if (!empty($condition)) {
    $where[] = "d.condition_state = ?";
    $params[] = $condition;
}

if (!empty($city)) {
    $where[] = "d.city = ?";
    $params[] = $city;
}

$whereClause = implode(' AND ', $where);

// Sorting
$orderBy = "d.created_at DESC";
if ($sort === 'oldest') $orderBy = "d.created_at ASC";
elseif ($sort === 'qty_desc') $orderBy = "d.quantity DESC";

// Count total matching items
$countSql = "SELECT COUNT(*) FROM donations d JOIN categories c ON d.category_id = c.id JOIN users u ON d.donor_id = u.id WHERE {$whereClause}";
$stmtCount = $pdo->prepare($countSql);
$stmtCount->execute($params);
$totalItems = (int)$stmtCount->fetchColumn();
$totalPages = max(1, ceil($totalItems / $perPage));

// Fetch items
$sql = "
    SELECT d.*, c.name AS category_name, c.slug AS category_slug, di.image_path AS primary_image, u.name AS donor_name
    FROM donations d
    JOIN categories c ON d.category_id = c.id
    LEFT JOIN donation_images di ON d.id = di.donation_id AND di.is_primary = 1
    JOIN users u ON d.donor_id = u.id
    WHERE {$whereClause}
    ORDER BY {$orderBy}
    LIMIT {$perPage} OFFSET {$offset}
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$donations = $stmt->fetchAll();

// Fetch all categories for filter
$allCategories = $pdo->query("SELECT * FROM categories WHERE is_active = 1 ORDER BY name ASC")->fetchAll();

// Fetch distinct cities strictly for donor donations
$allCities = $pdo->query("
    SELECT DISTINCT d.city 
    FROM donations d 
    JOIN users u ON d.donor_id = u.id 
    WHERE u.role = 'donor' AND u.status = 'active' AND d.status = 'available' AND d.quantity > 0 AND d.city IS NOT NULL AND d.city != '' 
    ORDER BY d.city ASC
")->fetchAll(PDO::FETCH_COLUMN);
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <!-- Page Header -->
        <div class="mb-4">
            <div class="eyebrow mb-2">
                <span class="gold-rule"></span> Available items
            </div>
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                <div>
                    <h1 class="display-5 fw-semibold mb-1">Browse Donations</h1>
                    <p class="text-muted small mb-0">Discover items donated by community members ready to support verified charities.</p>
                </div>
                <div>
                    <?php if ($user && $user['role'] === 'organization'): ?>
                        <?php if (isOrganizationVerified((int)$user['id'], $pdo)): ?>
                            <a href="<?= $baseUrl ?>organization/post-need.php" class="btn btn-gold">
                                <i class="bi bi-plus-circle me-1"></i> Post a Need
                            </a>
                        <?php endif; ?>
                    <?php elseif ($user && $user['role'] === 'donor'): ?>
                        <a href="<?= $baseUrl ?>donor/add-donation.php" class="btn btn-gold">
                            <i class="bi bi-plus-circle me-1"></i> List an Item to Donate
                        </a>
                    <?php elseif (!$user): ?>
                        <a href="<?= $baseUrl ?>register.php" class="btn btn-gold">
                            <i class="bi bi-plus-circle me-1"></i> List an Item to Donate
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <!-- Search & Filter Bar -->
        <div class="custom-card p-3 p-md-4 mb-4">
            <form method="GET" action="<?= $baseUrl ?>donations.php" class="row g-3 align-items-end">
                <div class="col-md-4 col-12">
                    <label class="form-label small fw-semibold text-muted mb-1">Search Keywords</label>
                    <div class="input-icon-group">
                        <i class="bi bi-search input-icon"></i>
                        <input type="text" name="q" id="search-keywords-input" class="form-control form-control-custom w-100 <?= !empty($search) ? 'pe-5' : '' ?>" placeholder="Coats, laptops, blankets..." value="<?= e($search) ?>">
                        <?php if (!empty($search)): ?>
                            <a href="<?= $baseUrl ?>donations.php?<?= http_build_query(array_merge($_GET, ['q' => ''])) ?>" class="search-clear-btn" title="Remove search keyword" aria-label="Clear search">
                                <i class="bi bi-x"></i>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="col-md-3 col-sm-6">
                    <label class="form-label small fw-semibold text-muted mb-1">Category</label>
                    <select name="category" class="form-select form-select-custom">
                        <option value="">All Categories</option>
                        <?php foreach ($allCategories as $cat): ?>
                            <option value="<?= e($cat['slug']) ?>" <?= $categorySlug === $cat['slug'] ? 'selected' : '' ?>>
                                <?= e($cat['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-2 col-sm-6">
                    <label class="form-label small fw-semibold text-muted mb-1">Condition</label>
                    <select name="condition" class="form-select form-select-custom">
                        <option value="">Any Condition</option>
                        <option value="New" <?= $condition === 'New' ? 'selected' : '' ?>>New</option>
                        <option value="Like New" <?= $condition === 'Like New' ? 'selected' : '' ?>>Like New</option>
                        <option value="Good" <?= $condition === 'Good' ? 'selected' : '' ?>>Good</option>
                        <option value="Used — Fair" <?= $condition === 'Used — Fair' ? 'selected' : '' ?>>Used — Fair</option>
                    </select>
                </div>

                <div class="col-md-2 col-sm-6">
                    <label class="form-label small fw-semibold text-muted mb-1">City</label>
                    <select name="city" class="form-select form-select-custom">
                        <option value="">All Cities</option>
                        <?php foreach ($allCities as $c): ?>
                            <option value="<?= e($c) ?>" <?= $city === $c ? 'selected' : '' ?>><?= e($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-1 col-sm-6 d-flex gap-2">
                    <button type="submit" class="btn btn-navy w-100 py-2" title="Apply Filters">
                        <i class="bi bi-funnel"></i>
                    </button>
                    <?php if (!empty($search) || !empty($categorySlug) || !empty($condition) || !empty($city)): ?>
                        <a href="<?= $baseUrl ?>donations.php" class="btn btn-outline-custom py-2" title="Clear All Filters">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </a>
                    <?php endif; ?>
                </div>
            </form>

            <?php if (!empty($search) || !empty($categorySlug) || !empty($condition) || !empty($city)): ?>
                <div class="active-filters-bar d-flex flex-wrap gap-2 align-items-center mt-3 pt-3 border-top">
                    <span class="small text-muted fw-semibold me-1"><i class="bi bi-funnel-fill text-gold me-1"></i>Active filters:</span>
                    <?php if (!empty($search)): ?>
                        <span class="active-filter-pill">
                            <span>Search: "<strong><?= e($search) ?></strong>"</span>
                            <a href="<?= $baseUrl ?>donations.php?<?= http_build_query(array_merge($_GET, ['q' => ''])) ?>" class="filter-remove-x" title="Remove search filter" aria-label="Remove search filter">
                                <i class="bi bi-x"></i>
                            </a>
                        </span>
                    <?php endif; ?>
                    <?php if (!empty($categorySlug)): ?>
                        <span class="active-filter-pill">
                            <span>Category: <strong><?= e($categorySlug) ?></strong></span>
                            <a href="<?= $baseUrl ?>donations.php?<?= http_build_query(array_merge($_GET, ['category' => ''])) ?>" class="filter-remove-x" title="Remove category filter" aria-label="Remove category filter">
                                <i class="bi bi-x"></i>
                            </a>
                        </span>
                    <?php endif; ?>
                    <?php if (!empty($condition)): ?>
                        <span class="active-filter-pill">
                            <span>Condition: <strong><?= e($condition) ?></strong></span>
                            <a href="<?= $baseUrl ?>donations.php?<?= http_build_query(array_merge($_GET, ['condition' => ''])) ?>" class="filter-remove-x" title="Remove condition filter" aria-label="Remove condition filter">
                                <i class="bi bi-x"></i>
                            </a>
                        </span>
                    <?php endif; ?>
                    <?php if (!empty($city)): ?>
                        <span class="active-filter-pill">
                            <span>City: <strong><?= e($city) ?></strong></span>
                            <a href="<?= $baseUrl ?>donations.php?<?= http_build_query(array_merge($_GET, ['city' => ''])) ?>" class="filter-remove-x" title="Remove city filter" aria-label="Remove city filter">
                                <i class="bi bi-x"></i>
                            </a>
                        </span>
                    <?php endif; ?>
                    <a href="<?= $baseUrl ?>donations.php" class="btn btn-link btn-sm text-danger text-decoration-none p-0 ms-2 small">Reset all</a>
                </div>
            <?php endif; ?>
        </div>

        <!-- Filter Quick Pills -->
        <div class="d-flex flex-wrap gap-2 mb-4 align-items-center">
            <span class="small fw-semibold text-muted me-2">Quick categories:</span>
            <a href="<?= $baseUrl ?>donations.php" class="btn btn-sm <?= empty($categorySlug) ? 'btn-navy' : 'btn-outline-custom' ?> py-1 px-3 rounded-pill">All</a>
            <?php foreach (array_slice($allCategories, 0, 6) as $cat): ?>
                <a href="<?= $baseUrl ?>donations.php?category=<?= urlencode($cat['slug']) ?>" 
                   class="btn btn-sm <?= $categorySlug === $cat['slug'] ? 'btn-navy' : 'btn-outline-custom' ?> py-1 px-3 rounded-pill">
                    <?= e($cat['name']) ?>
                </a>
            <?php endforeach; ?>
        </div>

        <!-- Results Info & Sort -->
        <div class="d-flex justify-content-between align-items-center mb-3">
            <div class="small text-muted">
                Showing <strong class="text-dark"><?= count($donations) ?></strong> of <strong class="text-dark"><?= $totalItems ?></strong> items
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="small text-muted d-none d-sm-inline">Sort by:</span>
                <select class="form-select form-select-sm form-select-custom py-1" style="width: auto;" onchange="location = this.value;">
                    <option value="<?= $baseUrl ?>donations.php?<?= http_build_query(array_merge($_GET, ['sort' => 'newest'])) ?>" <?= $sort === 'newest' ? 'selected' : '' ?>>Newest first</option>
                    <option value="<?= $baseUrl ?>donations.php?<?= http_build_query(array_merge($_GET, ['sort' => 'oldest'])) ?>" <?= $sort === 'oldest' ? 'selected' : '' ?>>Oldest first</option>
                    <option value="<?= $baseUrl ?>donations.php?<?= http_build_query(array_merge($_GET, ['sort' => 'qty_desc'])) ?>" <?= $sort === 'qty_desc' ? 'selected' : '' ?>>Quantity: High to Low</option>
                </select>
            </div>
        </div>

        <!-- Items Grid -->
        <div class="row g-4">
            <?php if (empty($donations)): ?>
                <div class="col-12 py-5 text-center">
                    <div class="p-5 custom-card shadow-sm">
                        <i class="bi bi-box-seam text-gold fs-1 d-block mb-3"></i>
                        <h4 class="fw-semibold">No Donor Products Available</h4>
                        <p class="text-muted small mb-3">Currently there are no available donation products published by donors matching your selected filters.</p>
                        <a href="<?= $baseUrl ?>donations.php" class="btn btn-outline-custom btn-sm">Clear Filters</a>
                    </div>
                </div>
            <?php else: ?>
                <?php foreach ($donations as $item): ?>
                    <?php 
                        $statusBadge = 'badge-success';
                        if ($item['status'] === 'reserved') $statusBadge = 'badge-warning';
                        elseif ($item['status'] === 'matched') $statusBadge = 'badge-gold';

                        $imgSrc = !empty($item['primary_image']) ? $baseUrl . $item['primary_image'] : $baseUrl . 'assets/images/categories/' . strtolower(str_replace(' ', '', $item['category_name'])) . '.jpg';
                    ?>
                    <div class="col-md-6 col-lg-4">
                        <div class="donation-card h-100">
                            <div class="donation-img-wrap">
                                <img src="<?= $imgSrc ?>" alt="<?= e($item['title']) ?>" loading="lazy">
                                <div class="donation-badges-left">
                                    <span class="badge-custom badge-navy"><?= e($item['category_name']) ?></span>
                                </div>
                                <div class="donation-badges-right">
                                    <span class="badge-custom <?= $statusBadge ?>"><?= ucfirst(e($item['status'])) ?></span>
                                </div>
                            </div>
                            <div class="donation-body d-flex flex-column justify-content-between">
                                <div>
                                    <h3 class="donation-title">
                                        <a href="<?= $baseUrl ?>donation-details.php?id=<?= $item['id'] ?>" class="text-decoration-none text-dark hover-gold">
                                            <?= e($item['title']) ?>
                                        </a>
                                    </h3>
                                    <div class="donation-meta">
                                        <i class="bi bi-geo-alt"></i> <?= e($item['location']) ?> · <i class="bi bi-person me-1"></i>By <?= e($item['donor_name']) ?> · <?= timeAgo($item['created_at']) ?>
                                    </div>
                                    <p class="text-muted small mb-3 text-truncate-2" style="display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;">
                                        <?= e($item['description']) ?>
                                    </p>
                                </div>
                                <div class="donation-footer pt-2 border-top">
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

        <!-- Pagination -->
        <?php if ($totalPages > 1): ?>
            <nav class="mt-5 d-flex justify-content-center">
                <ul class="pagination pagination-sm gap-1">
                    <?php if ($page > 1): ?>
                        <li class="page-item">
                            <a class="page-link rounded text-navy" href="<?= $baseUrl ?>donations.php?<?= http_build_query(array_merge($_GET, ['page' => $page - 1])) ?>">Previous</a>
                        </li>
                    <?php endif; ?>

                    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                        <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                            <a class="page-link rounded <?= $i === $page ? 'bg-navy border-navy text-white' : 'text-navy' ?>" href="<?= $baseUrl ?>donations.php?<?= http_build_query(array_merge($_GET, ['page' => $i])) ?>">
                                <?= $i ?>
                            </a>
                        </li>
                    <?php endfor; ?>

                    <?php if ($page < $totalPages): ?>
                        <li class="page-item">
                            <a class="page-link rounded text-navy" href="<?= $baseUrl ?>donations.php?<?= http_build_query(array_merge($_GET, ['page' => $page + 1])) ?>">Next</a>
                        </li>
                    <?php endif; ?>
                </ul>
            </nav>
        <?php endif; ?>
    </div>
</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
