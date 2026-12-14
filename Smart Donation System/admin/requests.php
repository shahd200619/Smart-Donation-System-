<?php
/**
 * Smart Donation - Admin Monitor Donation Requests
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireAdmin();
$baseUrl = getBaseUrl();

$statusFilter = sanitize($_GET['status'] ?? 'all');
$where = ["1=1"];
$params = [];

if ($statusFilter !== 'all' && in_array($statusFilter, ['pending', 'accepted', 'in_transit', 'delivered', 'rejected'])) {
    $where[] = "r.status = ?";
    $params[] = $statusFilter;
}

$whereClause = implode(' AND ', $where);

$stmt = $pdo->prepare("
    SELECT r.*, d.title AS item_title, di.image_path AS primary_image,
           o.org_name, o.city AS org_city,
           u.name AS donor_name, u.city AS donor_city
    FROM donation_requests r
    JOIN donations d ON r.donation_id = d.id
    LEFT JOIN donation_images di ON d.id = di.donation_id AND di.is_primary = 1
    JOIN organizations o ON r.org_id = o.id
    JOIN users u ON d.donor_id = u.id
    WHERE {$whereClause}
    ORDER BY r.created_at DESC
");
$stmt->execute($params);
$requests = $stmt->fetchAll();

$pageTitle = 'Monitor Requests — Admin Console — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
            <div>
                <div class="eyebrow mb-1"><span class="gold-rule"></span> TRANSACTION MONITORING</div>
                <h1 class="display-6 fw-semibold mb-0">Platform Donation Requests</h1>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <!-- Filter Tabs -->
        <div class="d-flex flex-wrap gap-2 mb-4">
            <a href="<?= $baseUrl ?>admin/requests.php?status=all" class="btn btn-sm <?= $statusFilter === 'all' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">All (<?= count($requests) ?>)</a>
            <a href="<?= $baseUrl ?>admin/requests.php?status=pending" class="btn btn-sm <?= $statusFilter === 'pending' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Pending</a>
            <a href="<?= $baseUrl ?>admin/requests.php?status=accepted" class="btn btn-sm <?= $statusFilter === 'accepted' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Accepted</a>
            <a href="<?= $baseUrl ?>admin/requests.php?status=in_transit" class="btn btn-sm <?= $statusFilter === 'in_transit' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">In Transit</a>
            <a href="<?= $baseUrl ?>admin/requests.php?status=delivered" class="btn btn-sm <?= $statusFilter === 'delivered' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Delivered</a>
            <a href="<?= $baseUrl ?>admin/requests.php?status=rejected" class="btn btn-sm <?= $statusFilter === 'rejected' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Declined</a>
        </div>

        <div class="custom-card overflow-hidden">
            <div class="table-responsive">
                <table class="table custom-table mb-0">
                    <thead>
                        <tr>
                            <th>Item Requested</th>
                            <th>Requesting Charity</th>
                            <th>Donor</th>
                            <th>Qty</th>
                            <th>Delivery</th>
                            <th>Status</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($requests as $req): ?>
                            <?php 
                                $statusClass = 'badge-warning';
                                if ($req['status'] === 'accepted') $statusClass = 'badge-navy';
                                elseif ($req['status'] === 'in_transit') $statusClass = 'badge-navy';
                                elseif ($req['status'] === 'delivered') $statusClass = 'badge-success';
                                elseif ($req['status'] === 'rejected') $statusClass = 'badge-neutral';
                            ?>
                            <tr>
                                <td>
                                    <div class="fw-semibold text-dark">
                                        <a href="<?= $baseUrl ?>donation-details.php?id=<?= $req['donation_id'] ?>" class="text-dark text-decoration-none hover-gold">
                                            <?= e($req['item_title']) ?>
                                        </a>
                                    </div>
                                    <div class="small text-muted">ID: #<?= $req['id'] ?></div>
                                </td>
                                <td>
                                    <div class="small fw-semibold"><?= e($req['org_name']) ?></div>
                                    <div class="small text-muted"><?= e($req['org_city']) ?></div>
                                </td>
                                <td>
                                    <div class="small fw-semibold"><?= e($req['donor_name']) ?></div>
                                    <div class="small text-muted"><?= e($req['donor_city']) ?></div>
                                </td>
                                <td><strong><?= e($req['requested_quantity']) ?></strong></td>
                                <td><span class="badge-custom badge-neutral" style="font-size:0.7rem;"><?= ucfirst(e($req['delivery_type'])) ?></span></td>
                                <td><span class="badge-custom <?= $statusClass ?>" style="font-size:0.7rem;"><?= ucfirst(str_replace('_', ' ', e($req['status']))) ?></span></td>
                                <td class="small text-muted"><?= timeAgo($req['created_at']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
