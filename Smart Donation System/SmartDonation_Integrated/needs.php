<?php
/**
 * Smart Donation - Needs Board
 * Matching Lovable Design Reference Exactly (WhatsApp Image 2026-11-15 at 6.59.28 PM.jpeg)
 */

require_once __DIR__ . '/config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

// Prevent browser caching so reopened needs and fulfilled changes appear immediately
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");

// Automatically sync and hide fulfilled needs
syncFulfilledNeeds($pdo);

$user = currentUser();

// Server-side authorization: Organizations are prohibited from accessing the public Needs Board
if ($user && $user['role'] === 'organization') {
    setFlashMessage('info', 'Organizations manage their own needs via the Organization Portal. The Needs Board is reserved for individual donors and the public.');
    header("Location: " . getBaseUrl() . "organization/manage-needs.php");
    exit;
}

$pageTitle = 'Needs Board — SmartDonation';
require_once __DIR__ . '/includes/header.php';

// Filter parameters
$urgencyFilter = sanitize($_GET['urgency'] ?? 'all');
$categorySlug = sanitize($_GET['category'] ?? '');

$where = [
    "n.status = 'active'",
    "n.quantity_fulfilled < n.quantity_needed",
    "o.verification_status = 'approved'"
];
$params = [];

if ($urgencyFilter !== 'all' && in_array($urgencyFilter, ['Critical', 'High', 'Moderate'])) {
    $where[] = "n.urgency = ?";
    $params[] = $urgencyFilter;
}

if (!empty($categorySlug)) {
    $where[] = "c.slug = ?";
    $params[] = $categorySlug;
}

$whereClause = implode(' AND ', $where);

// Query needs
$sql = "
    SELECT n.*, c.name AS category_name, c.slug AS category_slug, 
           o.id AS org_id, o.org_name, o.city AS org_city, o.verification_status,
           (SELECT COUNT(*) FROM donation_requests WHERE need_id = n.id) AS donors_responded
    FROM organization_needs n
    JOIN categories c ON n.category_id = c.id
    JOIN organizations o ON n.org_id = o.id
    WHERE {$whereClause}
    ORDER BY 
        CASE n.urgency 
            WHEN 'Critical' THEN 1 
            WHEN 'High' THEN 2 
            WHEN 'Moderate' THEN 3 
            ELSE 4 
        END,
        COALESCE(n.updated_at, n.created_at) DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$needs = $stmt->fetchAll();

// If user is a donor, fetch their available donations to allow pledging toward a need
$donorDonations = [];
if ($user && $user['role'] === 'donor') {
    $stmtDon = $pdo->prepare("SELECT id, title, quantity, category_id FROM donations WHERE donor_id = ? AND status = 'available'");
    $stmtDon->execute([$user['id']]);
    $donorDonations = $stmtDon->fetchAll();
}
?>

<main class="flex-grow-1">
    <!-- 1. Hero Block (Matching screenshot) -->
    <section class="bg-navy-deep text-cream py-5 position-relative overflow-hidden">
        <div class="container-xl py-2 position-relative">
            <div class="row align-items-center justify-content-between g-4">
                <div class="col-lg-8">
                    <div class="d-inline-flex align-items-center gap-2 mb-2">
                        <span class="eyebrow eyebrow-gold mb-0">LIVE NEEDS</span>
                        <span class="badge px-2.5 py-1 rounded-pill fw-bold" style="font-size:0.72rem; background-color: #f59e0b; color: #0f172a !important;">
                            <i class="bi bi-broadcast me-1"></i>Active Board
                        </span>
                    </div>
                    <h1 class="display-4 fw-semibold text-cream mb-3">Needs Board</h1>
                    <p class="text-cream opacity-75 fs-6 mb-0" style="max-width: 620px;">
                        What verified organizations need right now. Donate an item you already have — or pledge to fulfill one of these requests.
                    </p>
                </div>
                <div class="col-lg-4 text-lg-end">
                    <?php if ($user && $user['role'] === 'donor'): ?>
                        <a href="<?= $baseUrl ?>donor/add-donation.php" class="btn btn-gold btn-lg px-4 fs-6 shadow-sm">
                            <i class="bi bi-plus-circle me-1"></i> Give an Item
                        </a>
                    <?php elseif ($user && $user['role'] === 'organization'): ?>
                        <?php if (isOrganizationVerified((int)$user['id'], $pdo)): ?>
                            <a href="<?= $baseUrl ?>organization/post-need.php" class="btn btn-gold btn-lg px-4 fs-6 shadow-sm">
                                <i class="bi bi-plus-circle me-1"></i> Post a Need
                            </a>
                        <?php endif; ?>
                    <?php elseif ($user && $user['role'] === 'admin'): ?>
                        <a href="<?= $baseUrl ?>admin/needs.php" class="btn btn-gold btn-lg px-4 fs-6 shadow-sm">
                            <i class="bi bi-card-checklist me-1"></i> Manage Needs
                        </a>
                    <?php elseif (!$user): ?>
                        <a href="<?= $baseUrl ?>login.php?redirect=<?= urlencode('organization/post-need.php') ?>" class="btn btn-gold btn-lg px-4 fs-6 shadow-sm">
                            + Post a need
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>

    <!-- 2. Content & Filters (Matching screenshot) -->
    <section class="py-5">
        <div class="container-xl">
            <?php displayAlerts(); ?>

            <!-- Urgency Filters Row -->
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
                <div class="d-inline-flex flex-wrap gap-2 urgency-filter-bar">
                    <button type="button" class="btn btn-navy rounded-pill px-3 py-1.5 urgency-filter-btn" data-urgency="all">
                        <i class="bi bi-grid-fill me-1"></i> All
                    </button>
                    <button type="button" class="btn btn-outline-custom rounded-pill px-3 py-1.5 urgency-filter-btn" data-urgency="Critical">
                        <i class="bi bi-circle-fill text-danger me-1" style="font-size:0.55rem;"></i> Critical
                    </button>
                    <button type="button" class="btn btn-outline-custom rounded-pill px-3 py-1.5 urgency-filter-btn" data-urgency="High">
                        <i class="bi bi-circle-fill text-warning me-1" style="font-size:0.55rem;"></i> High
                    </button>
                    <button type="button" class="btn btn-outline-custom rounded-pill px-3 py-1.5 urgency-filter-btn" data-urgency="Moderate">
                        <i class="bi bi-circle-fill text-secondary me-1" style="font-size:0.55rem;"></i> Moderate
                    </button>
                </div>
                <div class="small text-muted d-none d-md-block">
                    Showing <strong class="text-dark"><?= count($needs) ?></strong> verified organizational requests
                </div>
            </div>

            <!-- Needs Cards List -->
            <div class="d-flex flex-column gap-4">
                <?php if (empty($needs)): ?>
                    <div class="custom-card p-5 text-center">
                        <i class="bi bi-clipboard2-check text-gold fs-1 d-block mb-3"></i>
                        <h4 class="fw-semibold">No active needs right now</h4>
                        <p class="text-muted small">All current requests have been fulfilled or closed.</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($needs as $item): ?>
                        <?php 
                            $urgencyBadge = 'badge-warning';
                            if ($item['urgency'] === 'Critical') $urgencyBadge = 'badge-urgent';
                            elseif ($item['urgency'] === 'Moderate') $urgencyBadge = 'badge-neutral';
                            
                            $deadlineText = !empty($item['deadline']) ? 'Needed by ' . date('M j', strtotime($item['deadline'])) : 'Open deadline';
                            $respondedCount = (int)$item['donors_responded'];
                        ?>
                        <div class="need-card need-item-card p-3.5 p-md-4" data-urgency="<?= e($item['urgency']) ?>">
                            <!-- Card Header: Badges & Deadline -->
                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2.5 pb-2 border-bottom border-light">
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <span class="badge-custom <?= $urgencyBadge ?> fw-semibold" style="font-size:0.75rem;">
                                        <i class="bi bi-circle-fill me-1" style="font-size:0.5rem;"></i><?= e($item['urgency']) ?> urgency
                                    </span>
                                    <span class="badge-custom badge-neutral" style="font-size:0.75rem;">
                                        <?= e($item['category_name']) ?>
                                    </span>
                                    <span class="need-meta-chip">
                                        <i class="bi bi-patch-check-fill text-gold"></i> Verified org
                                    </span>
                                </div>
                                <span class="need-meta-chip text-nowrap" style="font-size:0.75rem;">
                                    <i class="bi bi-calendar-event text-gold"></i> <?= $deadlineText ?>
                                </span>
                            </div>

                            <!-- Card Body: Balanced 2 Columns -->
                            <div class="row g-3 g-lg-4 align-items-center">
                                <!-- Left Column: Title, Org, Description & Chips -->
                                <div class="col-12 col-lg-7 col-xl-8">
                                    <h3 class="h5 font-display fw-bold mb-1">
                                        <a href="<?= $baseUrl ?>organization-details.php?id=<?= $item['org_id'] ?>" class="text-decoration-none text-dark hover-gold">
                                            <?= e($item['title']) ?>
                                        </a>
                                    </h3>

                                    <div class="small fw-semibold text-muted mb-2 d-flex align-items-center gap-1.5">
                                        <i class="bi bi-building text-gold"></i>
                                        <a href="<?= $baseUrl ?>organization-details.php?id=<?= $item['org_id'] ?>" class="text-decoration-none text-dark hover-gold">
                                            <?= e($item['org_name']) ?>
                                        </a>
                                        <?php if (!empty($item['org_city'])): ?>
                                            <span class="text-muted opacity-75">· <?= e($item['org_city']) ?></span>
                                        <?php endif; ?>
                                    </div>

                                    <p class="text-muted small mb-2.5 text-break" style="line-height: 1.5; max-width: 640px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;">
                                        <?= e($item['description']) ?>
                                    </p>

                                    <!-- Meta Chips -->
                                    <div class="d-flex flex-wrap gap-2 small">
                                        <span class="need-meta-chip"><i class="bi bi-geo-alt-fill text-gold"></i> <?= e($item['location']) ?></span>
                                        <span class="need-meta-chip"><i class="bi bi-people-fill text-gold"></i> <?= $respondedCount ?> donors responded</span>
                                    </div>
                                </div>

                                <!-- Right Column: Progress & Action Unified Box -->
                                <div class="col-12 col-lg-5 col-xl-4">
                                    <?php 
                                        $boardTotal = (int)$item['quantity_needed'];
                                        $boardFulfilled = (int)$item['quantity_fulfilled'];
                                        $boardRemaining = max(0, $boardTotal - $boardFulfilled);
                                        $boardPct = $boardTotal > 0 ? min(100, round(($boardFulfilled / $boardTotal) * 100)) : 0;
                                    ?>
                                    <div class="p-3 rounded-3 bg-light border border-light">
                                        <div class="d-flex justify-content-between align-items-center small mb-1.5">
                                            <span class="fw-semibold text-dark" style="font-size:0.8rem;">
                                                <i class="bi bi-box-seam text-gold me-1"></i><?= $boardFulfilled ?> / <?= $boardTotal ?> fulfilled
                                            </span>
                                            <span class="badge bg-white text-dark border shadow-2xs fw-semibold" style="font-size:0.75rem;">
                                                <?= $boardRemaining ?> remaining
                                            </span>
                                        </div>
                                        <div class="need-progress-wrap mb-2.5">
                                            <div class="progress-bar bg-gold h-100 rounded-pill" role="progressbar" style="width: <?= $boardPct ?>%;" aria-valuenow="<?= $boardPct ?>" aria-valuemin="0" aria-valuemax="100"></div>
                                        </div>

                                        <!-- Unified Action Button -->
                                        <div>
                                            <?php if ($user && $user['role'] === 'donor'): ?>
                                                <?php if ($boardRemaining <= 0): ?>
                                                    <button class="btn btn-outline-custom w-100 py-2 rounded-pill" disabled>
                                                        <i class="bi bi-check-circle-fill text-success me-1"></i> Fulfilled
                                                    </button>
                                                <?php else: ?>
                                                    <button type="button" class="btn btn-navy w-100 py-2 rounded-pill shadow-xs btn-open-fulfill-modal hover-gold fw-semibold"
                                                            data-need-id="<?= $item['id'] ?>"
                                                            data-org-name="<?= htmlspecialchars($item['org_name'], ENT_QUOTES, 'UTF-8') ?>"
                                                            data-need-title="<?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>"
                                                            data-required-qty="<?= $boardTotal ?>"
                                                            data-fulfilled-qty="<?= $boardFulfilled ?>"
                                                            data-remaining-qty="<?= $boardRemaining ?>"
                                                            data-donor-phone="<?= htmlspecialchars($user['phone'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                                            data-donor-address="<?= htmlspecialchars($user['address'] ?? ($user['city'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                                        <i class="bi bi-heart-fill text-gold me-1.5"></i> Fulfill Need
                                                    </button>
                                                <?php endif; ?>
                                            <?php elseif (!$user): ?>
                                                <a href="<?= $baseUrl ?>login.php?redirect=<?= urlencode('needs.php') ?>" class="btn btn-navy w-100 py-2 rounded-pill shadow-xs hover-gold fw-semibold text-center">
                                                    <i class="bi bi-heart-fill text-gold me-1.5"></i> Fulfill Need
                                                </a>
                                            <?php else: ?>
                                                <a href="<?= $baseUrl ?>organization-details.php?id=<?= $item['org_id'] ?>" class="btn btn-outline-custom w-100 py-2 rounded-pill text-center">
                                                    View Organization
                                                </a>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </section>
</main>

<?php 
if ($user && $user['role'] === 'donor') {
    require_once __DIR__ . '/includes/fulfill-modal.php';
}
require_once __DIR__ . '/includes/footer.php'; 
?>
