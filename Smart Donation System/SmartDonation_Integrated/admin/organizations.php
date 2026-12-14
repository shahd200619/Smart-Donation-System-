<?php
/**
 * Smart Donation - Admin Manage Organizations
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

if ($statusFilter !== 'all' && in_array($statusFilter, ['pending', 'approved', 'rejected'])) {
    $where[] = "o.verification_status = ?";
    $params[] = $statusFilter;
}

$whereClause = implode(' AND ', $where);

$stmt = $pdo->prepare("
    SELECT o.*, u.email, u.status AS user_status,
           (SELECT COUNT(*) FROM organization_needs WHERE org_id = o.id) AS total_needs,
           (SELECT COUNT(*) FROM donation_requests WHERE org_id = o.id) AS total_requests,
           (SELECT COUNT(*) FROM organization_documents WHERE org_id = o.id) AS doc_count
    FROM organizations o
    JOIN users u ON o.user_id = u.id
    WHERE {$whereClause}
    ORDER BY o.created_at DESC
");
$stmt->execute($params);
$organizations = $stmt->fetchAll();

$pageTitle = 'Manage Organizations — Admin Console — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
            <div>
                <div class="eyebrow mb-1"><span class="gold-rule"></span> CHARITIES DIRECTORY</div>
                <h1 class="display-6 fw-semibold mb-0">Manage Charitable Organizations</h1>
            </div>
            <div>
                <a href="<?= $baseUrl ?>admin/verification.php" class="btn btn-gold btn-sm">
                    <i class="bi bi-patch-check me-1"></i> Verification Queue
                </a>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <!-- Filter Tabs -->
        <div class="d-flex flex-wrap gap-2 mb-4">
            <a href="<?= $baseUrl ?>admin/organizations.php?status=all" class="btn btn-sm <?= $statusFilter === 'all' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">All</a>
            <a href="<?= $baseUrl ?>admin/organizations.php?status=approved" class="btn btn-sm <?= $statusFilter === 'approved' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Approved / Verified</a>
            <a href="<?= $baseUrl ?>admin/organizations.php?status=pending" class="btn btn-sm <?= $statusFilter === 'pending' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Pending Review</a>
            <a href="<?= $baseUrl ?>admin/organizations.php?status=rejected" class="btn btn-sm <?= $statusFilter === 'rejected' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Rejected</a>
        </div>

        <div class="custom-card overflow-hidden">
            <div class="table-responsive">
                <table class="table custom-table mb-0">
                    <thead>
                        <tr>
                            <th>Organization</th>
                            <th>Reg. Number</th>
                            <th>Causes</th>
                            <th>Location</th>
                            <th>Needs</th>
                            <th>Requests</th>
                            <th>Verification</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($organizations as $org): ?>
                            <?php 
                                $verBadge = 'badge-warning';
                                if ($org['verification_status'] === 'approved') $verBadge = 'badge-success';
                                elseif ($org['verification_status'] === 'rejected') $verBadge = 'badge-urgent';
                            ?>
                            <tr>
                                <td>
                                    <div class="fw-semibold text-dark">
                                        <a href="<?= $baseUrl ?>organization-details.php?id=<?= $org['id'] ?>" class="text-dark text-decoration-none hover-gold">
                                            <?= e($org['org_name']) ?>
                                        </a>
                                    </div>
                                    <div class="small text-muted"><?= e($org['contact_person'] ?: $org['email']) ?></div>
                                </td>
                                <td class="small font-monospace"><?= e($org['registration_number']) ?></td>
                                <td><span class="badge-custom badge-neutral" style="font-size:0.7rem;"><?= e($org['causes']) ?></span></td>
                                <td><?= e($org['city']) ?></td>
                                <td><strong><?= e($org['total_needs']) ?></strong></td>
                                <td><strong><?= e($org['total_requests']) ?></strong></td>
                                <td>
                                    <span class="badge-custom <?= $verBadge ?>"><?= ucfirst(e($org['verification_status'])) ?></span>
                                </td>
                                <td class="text-end">
                                    <div class="btn-group btn-group-sm">
                                        <a href="<?= $baseUrl ?>organization-details.php?id=<?= $org['id'] ?>" class="btn btn-outline-custom" title="View Public Profile">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        <a href="<?= $baseUrl ?>admin/verification.php?org_id=<?= $org['id'] ?>" class="btn btn-outline-custom text-navy" title="Review Verification Documents">
                                            <i class="bi bi-file-earmark-check text-gold me-1"></i> Review Docs
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
