<?php
/**
 * Smart Donation - Donor Donation History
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

// Fetch completed requests and donations
$stmt = $pdo->prepare("
    SELECT r.*, d.title AS item_title, c.name AS category_name, di.image_path AS primary_image,
           o.org_name, o.city AS org_city, o.causes
    FROM donation_requests r
    JOIN donations d ON r.donation_id = d.id
    JOIN categories c ON d.category_id = c.id
    LEFT JOIN donation_images di ON d.id = di.donation_id AND di.is_primary = 1
    JOIN organizations o ON r.org_id = o.id
    WHERE r.donor_id = ? AND r.status = 'delivered'
    ORDER BY r.delivered_at DESC, r.updated_at DESC
");
$stmt->execute([$donorId]);
$completedDonations = $stmt->fetchAll();

// Calculate total units delivered
$totalUnits = 0;
foreach ($completedDonations as $c) {
    $totalUnits += (int)$c['requested_quantity'];
}

$pageTitle = 'Donation History — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="mb-4">
            <div class="eyebrow mb-1"><span class="gold-rule"></span> IMPACT RECORD</div>
            <h1 class="display-6 fw-semibold mb-1">Your Donation History</h1>
            <p class="text-muted small">Every item delivered creates lasting impact for vulnerable families and community projects.</p>
        </div>

        <?php displayAlerts(); ?>

        <!-- Impact Summary Bar -->
        <div class="row g-3 mb-5">
            <div class="col-md-4">
                <div class="custom-card p-4 text-center">
                    <div class="stat-val"><?= count($completedDonations) ?></div>
                    <div class="eyebrow mt-1">Delivered Donations</div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="custom-card p-4 text-center">
                    <div class="stat-val"><?= $totalUnits ?></div>
                    <div class="eyebrow mt-1">Total Items Contributed</div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="custom-card p-4 text-center">
                    <div class="stat-val"><?= count(array_unique(array_column($completedDonations, 'org_name'))) ?></div>
                    <div class="eyebrow mt-1">Charities Supported</div>
                </div>
            </div>
        </div>

        <!-- History Timeline -->
        <div class="custom-card p-4 p-md-5">
            <h3 class="h4 fw-semibold mb-4">Completed Deliveries</h3>
            <?php if (empty($completedDonations)): ?>
                <div class="text-center py-5 text-muted">
                    <i class="bi bi-clock-history fs-1 d-block mb-2 text-gold"></i>
                    <p class="mb-2">No completed deliveries recorded yet.</p>
                    <a href="<?= $baseUrl ?>donor/requests.php" class="btn btn-outline-custom btn-sm">Review Active Requests</a>
                </div>
            <?php else: ?>
                <div class="d-flex flex-column gap-4">
                    <?php foreach ($completedDonations as $item): ?>
                        <?php 
                            $imgSrc = !empty($item['primary_image']) ? $baseUrl . $item['primary_image'] : $baseUrl . 'assets/images/categories/clothing.jpg';
                            $delDate = !empty($item['delivered_at']) ? date('M j, Y', strtotime($item['delivered_at'])) : date('M j, Y', strtotime($item['updated_at']));
                        ?>
                        <div class="d-flex flex-column flex-sm-row align-items-start gap-3 p-3 rounded-3 border bg-light">
                            <img src="<?= $imgSrc ?>" alt="<?= e($item['item_title']) ?>" class="rounded-2 object-fit-cover" width="70" height="70">
                            <div class="flex-grow-1">
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
                                    <h4 class="h5 fw-semibold mb-0"><?= e($item['item_title']) ?></h4>
                                    <span class="badge-custom badge-success"><i class="bi bi-check2-circle"></i> Delivered</span>
                                </div>
                                <div class="small text-muted mb-2">
                                    Donated to <strong><?= e($item['org_name']) ?></strong> (<?= e($item['org_city']) ?>) · Quantity: <?= e($item['requested_quantity']) ?>
                                </div>
                                <div class="small text-muted">
                                    <i class="bi bi-calendar3 me-1"></i> Completed on <?= $delDate ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
