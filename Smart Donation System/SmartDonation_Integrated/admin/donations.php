<?php
/**
 * Smart Donation - Admin Manage Donations
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireAdmin();

$user = currentUser();
$adminId = $user['id'];
$baseUrl = getBaseUrl();

// Handle status change or deletion (POST only, with CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed. Action aborted.');
        header("Location: " . $baseUrl . "admin/donations.php");
        exit;
    }
    $donId = (int)($_POST['id'] ?? 0);
    $action = $_POST['action'];

    if ($action === 'delete') {
        $stmtTitle = $pdo->prepare("SELECT title FROM donations WHERE id = ?");
        $stmtTitle->execute([$donId]);
        $itemTitle = $stmtTitle->fetchColumn() ?: "Donation #{$donId}";

        $pdo->prepare("DELETE FROM donations WHERE id = ?")->execute([$donId]);
        logActivity($pdo, $adminId, 'Donation Removed', "Removed donation: {$itemTitle} (ID #{$donId})");
        setFlashMessage('success', "\"{$itemTitle}\" has been deleted successfully.");
    } elseif (in_array($action, ['available', 'reserved', 'completed', 'cancelled'])) {
        $pdo->prepare("UPDATE donations SET status = ? WHERE id = ?")->execute([$action, $donId]);
        logActivity($pdo, $adminId, 'Donation Status Changed', "Set status of donation #{$donId} to {$action}");
        setFlashMessage('success', "Donation #{$donId} status set to {$action}.");
    }
    header("Location: " . $baseUrl . "admin/donations.php");
    exit;
}

// Filters
$search = sanitize($_GET['q'] ?? '');
$statusFilter = sanitize($_GET['status'] ?? 'all');
$where = ["1=1"];
$params = [];

if (!empty($search)) {
    $where[] = "(d.title LIKE ? OR u.name LIKE ?)";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
}

if ($statusFilter !== 'all' && in_array($statusFilter, ['available', 'reserved', 'matched', 'completed', 'cancelled'])) {
    $where[] = "d.status = ?";
    $params[] = $statusFilter;
}

$whereClause = implode(' AND ', $where);

$stmt = $pdo->prepare("
    SELECT d.*, c.name AS category_name, u.name AS donor_name, u.email AS donor_email,
           (SELECT COUNT(*) FROM donation_requests WHERE donation_id = d.id) AS requests_count
    FROM donations d
    JOIN categories c ON d.category_id = c.id
    JOIN users u ON d.donor_id = u.id
    WHERE {$whereClause}
    ORDER BY d.created_at DESC
");
$stmt->execute($params);
$donations = $stmt->fetchAll();

$pageTitle = 'Manage Donations — Admin Console — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
            <div>
                <div class="eyebrow mb-1"><span class="gold-rule"></span> LISTINGS OVERSIGHT</div>
                <h1 class="display-6 fw-semibold mb-0">Manage All Platform Donations</h1>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <!-- Filter Tabs -->
        <div class="d-flex flex-wrap gap-2 mb-4">
            <a href="<?= $baseUrl ?>admin/donations.php?status=all" class="btn btn-sm <?= $statusFilter === 'all' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">All (<?= count($donations) ?>)</a>
            <a href="<?= $baseUrl ?>admin/donations.php?status=available" class="btn btn-sm <?= $statusFilter === 'available' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Available</a>
            <a href="<?= $baseUrl ?>admin/donations.php?status=reserved" class="btn btn-sm <?= $statusFilter === 'reserved' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Reserved</a>
            <a href="<?= $baseUrl ?>admin/donations.php?status=matched" class="btn btn-sm <?= $statusFilter === 'matched' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Matched</a>
            <a href="<?= $baseUrl ?>admin/donations.php?status=completed" class="btn btn-sm <?= $statusFilter === 'completed' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">Completed</a>
        </div>

        <div class="custom-card overflow-hidden">
            <div class="table-responsive">
                <table class="table custom-table mb-0">
                    <thead>
                        <tr>
                            <th>Item Title</th>
                            <th>Donor</th>
                            <th>Category</th>
                            <th>Qty</th>
                            <th>Status</th>
                            <th>Requests</th>
                            <th>Views</th>
                            <th>Date</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($donations as $don): ?>
                            <?php 
                                $statusBadge = 'badge-success';
                                if ($don['status'] === 'reserved') $statusBadge = 'badge-warning';
                                elseif ($don['status'] === 'matched') $statusBadge = 'badge-gold';
                                elseif ($don['status'] === 'completed') $statusBadge = 'badge-neutral';
                            ?>
                            <tr>
                                <td>
                                    <div class="fw-semibold text-dark">
                                        <a href="<?= $baseUrl ?>donation-details.php?id=<?= $don['id'] ?>" class="text-dark text-decoration-none hover-gold">
                                            <?= e($don['title']) ?>
                                        </a>
                                    </div>
                                    <div class="small text-muted"><?= e($don['location']) ?> · <?= e($don['condition_state']) ?></div>
                                </td>
                                <td>
                                    <div class="small fw-semibold"><?= e($don['donor_name']) ?></div>
                                    <div class="small text-muted"><?= e($don['donor_email']) ?></div>
                                </td>
                                <td><span class="badge-custom badge-neutral" style="font-size:0.7rem;"><?= e($don['category_name']) ?></span></td>
                                <td><strong><?= e($don['quantity']) ?></strong></td>
                                <td><span class="badge-custom <?= $statusBadge ?>"><?= ucfirst(e($don['status'])) ?></span></td>
                                <td><?= e($don['requests_count']) ?></td>
                                <td><?= e($don['views_count']) ?></td>
                                <td class="small text-muted"><?= date('M j, Y', strtotime($don['created_at'])) ?></td>
                                <td class="text-end">
                                    <div class="btn-group btn-group-sm">
                                        <a href="<?= $baseUrl ?>donation-details.php?id=<?= $don['id'] ?>" class="btn btn-outline-custom" title="View Public Page">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Remove this listing from the platform?');">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= $don['id'] ?>">
                                            <button type="submit" class="btn btn-outline-custom text-danger" title="Remove Listing">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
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
