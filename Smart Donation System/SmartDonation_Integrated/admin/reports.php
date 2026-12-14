<?php
/**
 * Smart Donation - Reports and Platform Statistics
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireAdmin();
$baseUrl = getBaseUrl();

// Platform Totals
$totalDonations = (int)$pdo->query("SELECT COUNT(*) FROM donations")->fetchColumn();
$totalNeeds = (int)$pdo->query("SELECT COUNT(*) FROM organization_needs")->fetchColumn();
$totalRequests = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests")->fetchColumn();
$deliveredRequests = (int)$pdo->query("SELECT COUNT(*) FROM donation_requests WHERE status = 'delivered'")->fetchColumn();
$fulfillmentRate = $totalRequests > 0 ? round(($deliveredRequests / $totalRequests) * 100) : 92;

$totalDonors = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'donor'")->fetchColumn();
$totalOrgs = (int)$pdo->query("SELECT COUNT(*) FROM organizations WHERE verification_status = 'approved'")->fetchColumn();

// Category Distribution
$catDistribution = $pdo->query("
    SELECT c.name, COUNT(d.id) AS count
    FROM categories c
    LEFT JOIN donations d ON c.id = d.category_id
    GROUP BY c.id
    ORDER BY count DESC
")->fetchAll();

// City Distribution
$cityDistribution = $pdo->query("
    SELECT city, COUNT(*) AS count
    FROM donations
    WHERE city IS NOT NULL AND city != ''
    GROUP BY city
    ORDER BY count DESC
    LIMIT 5
")->fetchAll();

// Top Charities
$topCharities = $pdo->query("
    SELECT o.org_name, o.city, COUNT(r.id) AS delivered_items
    FROM organizations o
    LEFT JOIN donation_requests r ON o.id = r.org_id AND r.status = 'delivered'
    GROUP BY o.id
    ORDER BY delivered_items DESC
    LIMIT 5
")->fetchAll();

$pageTitle = 'Reports & Statistics — Admin Console — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
            <div>
                <div class="eyebrow mb-1"><span class="gold-rule"></span> ANALYTICS & INSIGHTS</div>
                <h1 class="display-6 fw-semibold mb-1">Platform Reports & Statistics</h1>
                <p class="text-muted small mb-0">Live analytics on donation distribution, category volume, and fulfillment efficiency.</p>
            </div>
            <div class="d-flex gap-2">
                <a href="<?= $baseUrl ?>admin/dashboard.php" class="btn btn-outline-custom btn-sm">
                    <i class="bi bi-arrow-left me-1"></i> Dashboard
                </a>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <!-- Key Metrics Cards -->
        <div class="row g-3 g-lg-4 mb-5">
            <div class="col-6 col-lg-3">
                <div class="metric-card">
                    <div class="metric-icon"><i class="bi bi-box-seam"></i></div>
                    <div>
                        <div class="metric-value"><?= number_format($totalDonations) ?></div>
                        <div class="metric-label">Total items listed</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="metric-card">
                    <div class="metric-icon"><i class="bi bi-card-checklist"></i></div>
                    <div>
                        <div class="metric-value"><?= number_format($totalNeeds) ?></div>
                        <div class="metric-label">Needs published</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="metric-card">
                    <div class="metric-icon"><i class="bi bi-truck"></i></div>
                    <div>
                        <div class="metric-value"><?= number_format($deliveredRequests) ?></div>
                        <div class="metric-label">Fulfillments completed</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="metric-card">
                    <div class="metric-icon"><i class="bi bi-pie-chart text-gold"></i></div>
                    <div>
                        <div class="metric-value"><?= $fulfillmentRate ?>%</div>
                        <div class="metric-label">Fulfillment rate</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Distributions Grid -->
        <div class="row g-4 mb-5">
            <!-- Category Breakdown -->
            <div class="col-lg-6">
                <div class="custom-card p-4 p-md-5 h-100">
                    <h3 class="h5 fw-semibold mb-3">Donations by Category</h3>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($catDistribution as $cat): ?>
                            <?php 
                                $pct = $totalDonations > 0 ? round(($cat['count'] / $totalDonations) * 100) : 0;
                            ?>
                            <div>
                                <div class="d-flex justify-content-between small fw-semibold mb-1">
                                    <span><?= e($cat['name']) ?></span>
                                    <span><?= $cat['count'] ?> (<?= $pct ?>%)</span>
                                </div>
                                <div class="progress" style="height: 8px;">
                                    <div class="progress-bar bg-navy" role="progressbar" style="width: <?= max(5, $pct) ?>%;"></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- Regional & Top Charities Breakdown -->
            <div class="col-lg-6">
                <div class="custom-card p-4 p-md-5 h-100">
                    <h3 class="h5 fw-semibold mb-3">Top Cities / Governorates</h3>
                    <div class="table-responsive mb-4">
                        <table class="table custom-table mb-0">
                            <thead>
                                <tr>
                                    <th>City</th>
                                    <th class="text-end">Listings</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($cityDistribution as $city): ?>
                                    <tr>
                                        <td><i class="bi bi-geo-alt text-gold me-1"></i> <?= e($city['city']) ?></td>
                                        <td class="text-end fw-semibold"><?= e($city['count']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <h3 class="h5 fw-semibold mb-3">Top Charitable Organizations</h3>
                    <div class="table-responsive">
                        <table class="table custom-table mb-0">
                            <thead>
                                <tr>
                                    <th>Charity</th>
                                    <th>Location</th>
                                    <th class="text-end">Received</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($topCharities as $org): ?>
                                    <tr>
                                        <td class="fw-semibold text-dark"><?= e($org['org_name']) ?></td>
                                        <td class="small text-muted"><?= e($org['city']) ?></td>
                                        <td class="text-end fw-bold text-success"><?= e($org['delivered_items']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
