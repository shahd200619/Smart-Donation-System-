<?php
/**
 * Smart Donation - My Donations (Donor)
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireDonor();

$user = currentUser();
$donorId = $user['id'];
$baseUrl = getBaseUrl();
$statusFilter = sanitize($_GET['status'] ?? 'all');

$where = ["d.donor_id = ?"];
$params = [$donorId];

if ($statusFilter !== 'all' && in_array($statusFilter, ['available', 'reserved', 'matched', 'completed', 'cancelled'])) {
    $where[] = "d.status = ?";
    $params[] = $statusFilter;
}

$whereClause = implode(' AND ', $where);

$stmt = $pdo->prepare("
    SELECT d.*, c.name AS category_name, di.image_path AS primary_image,
           (SELECT COUNT(*) FROM donation_requests WHERE donation_id = d.id) AS total_requests,
           (SELECT COUNT(*) FROM donation_requests WHERE donation_id = d.id AND status = 'pending') AS pending_requests,
           (SELECT COUNT(*) FROM donation_requests WHERE donation_id = d.id AND status IN ('accepted', 'in_transit')) AS active_commitments,
           (SELECT COALESCE(SUM(requested_quantity), 0) FROM donation_requests WHERE donation_id = d.id AND status IN ('accepted', 'in_transit')) AS committed_quantity
    FROM donations d
    JOIN categories c ON d.category_id = c.id
    LEFT JOIN donation_images di ON d.id = di.donation_id AND di.is_primary = 1
    WHERE {$whereClause}
    ORDER BY d.created_at DESC
");
$stmt->execute($params);
$donations = $stmt->fetchAll();

// Summary Metrics for Dashboard
$countAll = (int)$pdo->query("SELECT COUNT(*) FROM donations WHERE donor_id = {$donorId}")->fetchColumn();
$countAvailable = (int)$pdo->query("SELECT COUNT(*) FROM donations WHERE donor_id = {$donorId} AND status = 'available'")->fetchColumn();
$countMatched = (int)$pdo->query("SELECT COUNT(*) FROM donations WHERE donor_id = {$donorId} AND status = 'matched'")->fetchColumn();
$countActiveCommitments = (int)$pdo->query("SELECT COUNT(DISTINCT d.id) FROM donations d JOIN donation_requests dr ON d.id = dr.donation_id WHERE d.donor_id = {$donorId} AND dr.status IN ('accepted', 'in_transit')")->fetchColumn();
$countCompleted = (int)$pdo->query("SELECT COUNT(*) FROM donations WHERE donor_id = {$donorId} AND status = 'completed'")->fetchColumn();

$pageTitle = 'My Donation Listings — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-4 py-lg-5 bg-light-subtle">
    <div class="container-xl">
        <!-- Dashboard Header Banner -->
        <div class="dashboard-header bg-white border rounded-4 p-4 p-lg-4.5 mb-4 shadow-sm">
            <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-3">
                <div>
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                        <span class="badge bg-gold text-dark fw-bold px-2.5 py-1 rounded-pill" style="font-size:0.75rem;">
                            <i class="bi bi-person-heart me-1"></i> DONOR CONSOLE
                        </span>
                        <span class="badge bg-light text-muted border px-2.5 py-1 rounded-pill" style="font-size:0.75rem;">
                            INVENTORY & PLEDGES · DONOR #<?= $donorId ?>
                        </span>
                    </div>
                    <h1 class="h2 fw-bold text-dark mb-1 font-display" style="letter-spacing: -0.02em;">My Donation Listings</h1>
                    <p class="text-muted small mb-0" style="max-width: 680px;">Manage your listed physical items, monitor pledge requests from verified charities, and manage delivery handovers.</p>
                </div>
                <div class="d-flex align-items-center gap-2 flex-shrink-0">
                    <a href="<?= $baseUrl ?>donor/add-donation.php" class="btn btn-gold px-4 py-2.5 rounded-3 fw-bold shadow-sm d-inline-flex align-items-center gap-2 text-nowrap">
                        <i class="bi bi-plus-circle-fill fs-5"></i>
                        <span>List a New Item</span>
                    </a>
                </div>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <!-- Stat KPI Metrics Grid: 4 Equal-Height Executive Dashboard Cards -->
        <div class="row g-3 g-xl-4 mb-4">
            <!-- 1. All Listings -->
            <div class="col-6 col-lg-3">
                <a href="<?= $baseUrl ?>donor/my-donations.php?status=all" class="text-decoration-none">
                    <div class="stat-kpi-card p-3.5 p-xl-4 rounded-4 bg-white border <?= ($statusFilter === 'all') ? 'active-filter-card' : '' ?> h-100 d-flex flex-column justify-content-between shadow-xs">
                        <div class="d-flex align-items-start justify-content-between mb-3">
                            <span class="stat-kpi-label text-uppercase fw-bold text-muted" style="font-size:0.72rem; letter-spacing:0.06em;">Total Items</span>
                            <div class="stat-kpi-icon rounded-3 bg-navy-light text-navy d-flex align-items-center justify-content-center" style="width:40px; height:40px;">
                                <i class="bi bi-box-seam-fill fs-5"></i>
                            </div>
                        </div>
                        <div>
                            <div class="display-6 fw-bold text-dark font-monospace mb-1"><?= $countAll ?></div>
                            <div class="text-muted small d-flex align-items-center gap-1" style="font-size:0.78rem;">
                                <i class="bi bi-check2-all text-gold"></i> All listed donations
                            </div>
                        </div>
                    </div>
                </a>
            </div>

            <!-- 2. Available -->
            <div class="col-6 col-lg-3">
                <a href="<?= $baseUrl ?>donor/my-donations.php?status=available" class="text-decoration-none">
                    <div class="stat-kpi-card p-3.5 p-xl-4 rounded-4 bg-white border <?= ($statusFilter === 'available') ? 'active-filter-card' : '' ?> h-100 d-flex flex-column justify-content-between shadow-xs">
                        <div class="d-flex align-items-start justify-content-between mb-3">
                            <span class="stat-kpi-label text-uppercase fw-bold text-success" style="font-size:0.72rem; letter-spacing:0.06em;">Available</span>
                            <div class="stat-kpi-icon rounded-3 bg-success-subtle text-success d-flex align-items-center justify-content-center" style="width:40px; height:40px;">
                                <i class="bi bi-check-circle-fill fs-5"></i>
                            </div>
                        </div>
                        <div>
                            <div class="display-6 fw-bold text-success font-monospace mb-1"><?= $countAvailable ?></div>
                            <div class="text-muted small d-flex align-items-center gap-1.5" style="font-size:0.78rem;">
                                <span class="badge bg-success-subtle text-success rounded-pill px-1.5 py-0.5" style="font-size:0.68rem;">READY</span>
                                <span>Publicly listed</span>
                            </div>
                        </div>
                    </div>
                </a>
            </div>

            <!-- 3. Active Deliveries -->
            <div class="col-6 col-lg-3">
                <a href="<?= $baseUrl ?>donor/my-requests.php" class="text-decoration-none">
                    <div class="stat-kpi-card p-3.5 p-xl-4 rounded-4 bg-white border h-100 d-flex flex-column justify-content-between shadow-xs">
                        <div class="d-flex align-items-start justify-content-between mb-3">
                            <span class="stat-kpi-label text-uppercase fw-bold text-warning-emphasis" style="font-size:0.72rem; letter-spacing:0.06em;">In Delivery</span>
                            <div class="stat-kpi-icon rounded-3 bg-warning-subtle text-warning-emphasis d-flex align-items-center justify-content-center" style="width:40px; height:40px;">
                                <i class="bi bi-truck fs-5"></i>
                            </div>
                        </div>
                        <div>
                            <div class="display-6 fw-bold text-warning-emphasis font-monospace mb-1"><?= $countActiveCommitments ?></div>
                            <div class="text-muted small d-flex align-items-center gap-1" style="font-size:0.78rem;">
                                <i class="bi bi-clock-history text-gold"></i> Active delivery tracking
                            </div>
                        </div>
                    </div>
                </a>
            </div>

            <!-- 4. Completed -->
            <div class="col-6 col-lg-3">
                <a href="<?= $baseUrl ?>donor/my-donations.php?status=completed" class="text-decoration-none">
                    <div class="stat-kpi-card p-3.5 p-xl-4 rounded-4 bg-white border <?= ($statusFilter === 'completed') ? 'active-filter-card' : '' ?> h-100 d-flex flex-column justify-content-between shadow-xs">
                        <div class="d-flex align-items-start justify-content-between mb-3">
                            <span class="stat-kpi-label text-uppercase fw-bold text-primary" style="font-size:0.72rem; letter-spacing:0.06em;">Completed</span>
                            <div class="stat-kpi-icon rounded-3 bg-primary-subtle text-primary d-flex align-items-center justify-content-center" style="width:40px; height:40px;">
                                <i class="bi bi-patch-check-fill fs-5"></i>
                            </div>
                        </div>
                        <div>
                            <div class="display-6 fw-bold text-primary font-monospace mb-1"><?= $countCompleted ?></div>
                            <div class="text-muted small d-flex align-items-center gap-1" style="font-size:0.78rem;">
                                <i class="bi bi-hand-thumbs-up-fill text-primary"></i> Successfully received
                            </div>
                        </div>
                    </div>
                </a>
            </div>
        </div>

        <!-- Filter Navigation Toolbar -->
        <div class="bg-white border rounded-4 p-2.5 p-md-3 mb-4 shadow-xs d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2.5">
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <span class="small fw-bold text-muted text-uppercase me-1 d-none d-sm-inline" style="font-size:0.7rem; letter-spacing:0.05em;">
                    <i class="bi bi-funnel me-1"></i>Filter:
                </span>
                <a href="<?= $baseUrl ?>donor/my-donations.php?status=all" class="btn btn-sm <?= $statusFilter === 'all' ? 'btn-navy shadow-sm' : 'btn-outline-custom' ?> rounded-pill px-3 py-1.5 fw-semibold" style="font-size:0.82rem;">
                    All <span class="badge <?= $statusFilter === 'all' ? 'bg-white text-navy' : 'bg-light text-dark' ?> ms-1 rounded-pill" style="font-size:0.7rem;"><?= $countAll ?></span>
                </a>
                <a href="<?= $baseUrl ?>donor/my-donations.php?status=available" class="btn btn-sm <?= $statusFilter === 'available' ? 'btn-navy shadow-sm' : 'btn-outline-custom' ?> rounded-pill px-3 py-1.5 fw-semibold" style="font-size:0.82rem;">
                    <i class="bi bi-check-circle me-1 text-success"></i>Available <span class="badge <?= $statusFilter === 'available' ? 'bg-white text-navy' : 'bg-light text-dark' ?> ms-1 rounded-pill" style="font-size:0.7rem;"><?= $countAvailable ?></span>
                </a>
                <a href="<?= $baseUrl ?>donor/my-donations.php?status=reserved" class="btn btn-sm <?= $statusFilter === 'reserved' ? 'btn-navy shadow-sm' : 'btn-outline-custom' ?> rounded-pill px-3 py-1.5 fw-semibold" style="font-size:0.82rem;">
                    <i class="bi bi-hourglass-split me-1 text-warning"></i>Reserved
                </a>
                <a href="<?= $baseUrl ?>donor/my-donations.php?status=matched" class="btn btn-sm <?= $statusFilter === 'matched' ? 'btn-navy shadow-sm' : 'btn-outline-custom' ?> rounded-pill px-3 py-1.5 fw-semibold" style="font-size:0.82rem;">
                    <i class="bi bi-link-45deg me-1 <?= $statusFilter === 'matched' ? 'text-white' : 'text-primary' ?>"></i>Matched <span class="badge <?= $statusFilter === 'matched' ? 'bg-white text-navy' : 'bg-light text-dark' ?> ms-1 rounded-pill" style="font-size:0.7rem;"><?= $countMatched ?></span>
                </a>
                <a href="<?= $baseUrl ?>donor/my-donations.php?status=completed" class="btn btn-sm <?= $statusFilter === 'completed' ? 'btn-navy shadow-sm' : 'btn-outline-custom' ?> rounded-pill px-3 py-1.5 fw-semibold" style="font-size:0.82rem;">
                    <i class="bi bi-check2-all me-1 text-success"></i>Completed <span class="badge <?= $statusFilter === 'completed' ? 'bg-white text-navy' : 'bg-light text-dark' ?> ms-1 rounded-pill" style="font-size:0.7rem;"><?= $countCompleted ?></span>
                </a>
                <a href="<?= $baseUrl ?>donor/my-donations.php?status=cancelled" class="btn btn-sm <?= $statusFilter === 'cancelled' ? 'btn-navy shadow-sm' : 'btn-outline-custom' ?> rounded-pill px-3 py-1.5 fw-semibold" style="font-size:0.82rem;">
                    <i class="bi bi-x-circle me-1 text-danger"></i>Cancelled
                </a>
            </div>
            <div class="small text-muted d-flex align-items-center gap-1.5">
                <span>Showing <strong class="text-dark"><?= count($donations) ?></strong> donation listing(s)</span>
            </div>
        </div>

        <!-- Table / Cards of Donations -->
        <div class="card border rounded-4 overflow-hidden shadow-sm bg-white">
            <?php if (empty($donations)): ?>
                <!-- Professional Empty State -->
                <div class="p-5 text-center my-4">
                    <div class="rounded-circle bg-parchment text-gold d-inline-flex align-items-center justify-content-center mb-3 shadow-xs" style="width:72px; height:72px;">
                        <i class="bi bi-box-seam fs-2"></i>
                    </div>
                    <h4 class="h5 fw-bold text-dark mb-2">No Donations Found</h4>
                    <p class="text-muted small mb-4 mx-auto" style="max-width: 440px;">
                        You do not have any items listed under the selected filter "<strong><?= e(ucfirst($statusFilter)) ?></strong>". List an item to help non-profits in need.
                    </p>
                    <a href="<?= $baseUrl ?>donor/add-donation.php" class="btn btn-gold px-4 py-2.5 rounded-3 fw-bold shadow-sm d-inline-flex align-items-center gap-2">
                        <i class="bi bi-plus-circle-fill"></i> List a New Item
                    </a>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table custom-table mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th style="min-width: 280px; width: 34%;">Donation Item</th>
                                <th style="width: 14%;">Category</th>
                                <th style="width: 10%;">Quantity</th>
                                <th style="width: 14%;">Status</th>
                                <th style="width: 12%;">Charity Pledges</th>
                                <th style="width: 12%;">Date Listed</th>
                                <th class="text-end text-nowrap" style="min-width: 150px; width: 14%;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($donations as $item): ?>
                                <?php 
                                    $imgSrc = !empty($item['primary_image']) ? $baseUrl . $item['primary_image'] : $baseUrl . 'assets/images/categories/' . strtolower(str_replace(' ', '', $item['category_name'])) . '.jpg';
                                    
                                    $statusBadge = 'bg-success-subtle text-success border border-success border-opacity-25';
                                    if ($item['status'] === 'reserved') $statusBadge = 'bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25';
                                    elseif ($item['status'] === 'matched') $statusBadge = 'bg-primary-subtle text-primary border border-primary border-opacity-25';
                                    elseif ($item['status'] === 'completed') $statusBadge = 'bg-secondary-subtle text-secondary border border-secondary border-opacity-25';
                                    elseif ($item['status'] === 'cancelled') $statusBadge = 'bg-danger-subtle text-danger border border-danger border-opacity-25';
                                ?>
                                <tr>
                                    <td>
                                        <div class="d-flex align-items-center gap-3">
                                            <img src="<?= $imgSrc ?>" alt="<?= e($item['title']) ?>" class="rounded-3 border object-fit-cover flex-shrink-0" width="52" height="52">
                                            <div class="min-w-0">
                                                <a href="<?= $baseUrl ?>donation-details.php?id=<?= $item['id'] ?>" class="fw-bold text-dark text-decoration-none hover-gold fs-6 d-block text-truncate mb-0.5">
                                                    <?= e($item['title']) ?>
                                                </a>
                                                <div class="small text-muted d-flex flex-wrap align-items-center gap-1.5" style="font-size:0.75rem;">
                                                    <span><?= e($item['condition_state']) ?></span>
                                                    <span>·</span>
                                                    <span><i class="bi bi-geo-alt text-gold me-0.5"></i><?= e($item['location']) ?></span>
                                                    <span>·</span>
                                                    <span class="badge bg-light text-muted border px-1 py-0" style="font-size:0.65rem;">#<?= (int)$item['id'] ?></span>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="badge bg-light-subtle text-dark border px-2.5 py-1.5 rounded-pill fw-semibold" style="font-size:0.75rem;">
                                            <?= e($item['category_name']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="fw-bold text-dark font-monospace fs-6"><?= e($item['quantity']) ?></span>
                                        <span class="text-muted small" style="font-size:0.72rem;">units</span>
                                    </td>
                                    <td>
                                        <span class="badge <?= $statusBadge ?> px-2.5 py-1.5 rounded-pill fw-semibold" style="font-size:0.75rem;">
                                            <?= ucfirst(e($item['status'])) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($item['pending_requests'] > 0): ?>
                                            <a href="<?= $baseUrl ?>donor/requests.php" class="badge rounded-pill bg-danger text-white text-decoration-none px-2.5 py-1 fw-semibold" style="font-size:0.75rem;">
                                                <i class="bi bi-exclamation-circle me-1"></i><?= $item['pending_requests'] ?> pending
                                            </a>
                                        <?php else: ?>
                                            <div class="d-inline-flex align-items-center gap-1 text-muted small">
                                                <i class="bi bi-people text-gold"></i>
                                                <span><?= $item['total_requests'] ?> total</span>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="small text-muted"><?= timeAgo($item['created_at']) ?></td>
                                    <td class="text-end text-nowrap">
                                        <?php 
                                            $activeCommitments = (int)($item['active_commitments'] ?? 0);
                                            $availableQuantity = (int)$item['quantity'];
                                        ?>
                                        <?php if ($item['status'] === 'cancelled'): ?>
                                            <span class="badge bg-secondary-subtle text-secondary border border-secondary border-opacity-25 px-2.5 py-1.5 rounded-pill">Cancelled</span>
                                        <?php elseif ($item['status'] === 'completed'): ?>
                                            <span class="badge bg-success-subtle text-success border border-success border-opacity-25 px-2.5 py-1.5 rounded-pill">Completed</span>
                                        <?php elseif ($activeCommitments > 0 && $availableQuantity <= 0): ?>
                                            <div class="d-inline-flex align-items-center gap-1">
                                                <a href="<?= $baseUrl ?>donor/my-requests.php" class="btn btn-outline-warning btn-sm py-1 px-2.5 rounded-3 text-decoration-none text-nowrap fw-medium" title="Delivery commitment active with organization. Track or manage in Delivery Tracking.">
                                                    <i class="bi bi-truck text-gold me-1"></i> In Delivery
                                                </a>
                                            </div>
                                        <?php elseif ($activeCommitments > 0 && $availableQuantity > 0): ?>
                                            <div class="d-inline-flex align-items-center gap-1.5">
                                                <a href="<?= $baseUrl ?>donor/edit-donation.php?id=<?= $item['id'] ?>" class="btn btn-outline-custom btn-sm py-1 px-2 rounded-3" title="Edit Item">
                                                    <i class="bi bi-pencil"></i>
                                                </a>
                                                <form method="POST" action="<?= $baseUrl ?>donor/cancel-donation.php" class="d-inline" onsubmit="return confirm('Cancel the <?= $availableQuantity ?> remaining unreserved item(s)? Your active delivery commitments will remain safely in progress.');">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="id" value="<?= $item['id'] ?>">
                                                    <button type="submit" class="btn btn-outline-warning btn-sm py-1 px-2.5 rounded-3 text-nowrap fw-medium" title="Cancel Remaining Available Quantity">
                                                        <i class="bi bi-x-circle me-1"></i> Cancel Rem. (<?= $availableQuantity ?>)
                                                    </button>
                                                </form>
                                            </div>
                                        <?php else: ?>
                                            <div class="d-inline-flex align-items-center gap-1.5">
                                                <a href="<?= $baseUrl ?>donor/edit-donation.php?id=<?= $item['id'] ?>" class="btn btn-outline-custom btn-sm py-1 px-2 rounded-3" title="Edit Item">
                                                    <i class="bi bi-pencil"></i>
                                                </a>
                                                <form method="POST" action="<?= $baseUrl ?>donor/cancel-donation.php" class="d-inline" onsubmit="return confirm('Are you sure you want to cancel \'<?= addslashes(e($item['title'])) ?>\'? It will be removed from Browse Donations.');">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="id" value="<?= $item['id'] ?>">
                                                    <button type="submit" class="btn btn-outline-danger btn-sm py-1 px-2.5 rounded-3 fw-medium" title="Cancel Donation">
                                                        <i class="bi bi-x-circle me-1"></i> Cancel
                                                    </button>
                                                </form>
                                                <?php if ((int)$item['total_requests'] === 0): ?>
                                                    <form method="POST" action="<?= $baseUrl ?>donor/delete-donation.php" class="d-inline" onsubmit="return confirm('Are you sure you want to delete \'<?= addslashes(e($item['title'])) ?>\'?');">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="id" value="<?= $item['id'] ?>">
                                                        <button type="submit" class="btn btn-outline-custom text-muted hover-danger btn-sm py-1 px-2 rounded-3" title="Delete Item">
                                                            <i class="bi bi-trash"></i>
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
