<?php
/**
 * Smart Donation - Admin Manage Donors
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

// Handle Suspend/Activate (POST only, with CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed. Action aborted.');
        header("Location: " . $baseUrl . "admin/donors.php");
        exit;
    }
    $targetId = (int)($_POST['id'] ?? 0);
    $newStatus = ($_POST['action'] === 'suspend') ? 'suspended' : 'active';
    $pdo->prepare("UPDATE users SET status = ? WHERE id = ? AND role = 'donor'")->execute([$newStatus, $targetId]);
    logActivity($pdo, $adminId, 'Donor Status Updated', "Set donor #{$targetId} status to {$newStatus}");
    setFlashMessage('success', "Donor status updated to {$newStatus}.");
    header("Location: " . $baseUrl . "admin/donors.php");
    exit;
}

$stmt = $pdo->query("
    SELECT u.*,
           (SELECT COUNT(*) FROM donations WHERE donor_id = u.id) AS total_donations,
           (SELECT COUNT(*) FROM donation_requests WHERE donor_id = u.id AND status = 'delivered') AS delivered_donations
    FROM users u
    WHERE u.role = 'donor'
    ORDER BY u.created_at DESC
");
$donors = $stmt->fetchAll();

$pageTitle = 'Manage Donors — Admin Console — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
            <div>
                <div class="eyebrow mb-1"><span class="gold-rule"></span> DONORS DIRECTORY</div>
                <h1 class="display-6 fw-semibold mb-0">Manage Community Donors</h1>
            </div>
            <div>
                <a href="<?= $baseUrl ?>admin/users.php" class="btn btn-outline-custom btn-sm">All Users</a>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <div class="custom-card overflow-hidden">
            <div class="table-responsive">
                <table class="table custom-table mb-0">
                    <thead>
                        <tr>
                            <th>Donor Name</th>
                            <th>Email</th>
                            <th>City</th>
                            <th>Rating</th>
                            <th>Listings</th>
                            <th>Delivered</th>
                            <th>Status</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($donors as $d): ?>
                            <tr>
                                <td>
                                    <div class="fw-semibold text-dark"><?= e($d['name']) ?></div>
                                    <div class="small text-muted"><?= e($d['phone'] ?: 'No phone') ?></div>
                                </td>
                                <td><?= e($d['email']) ?></td>
                                <td><?= e($d['city'] ?: 'N/A') ?></td>
                                <td><span class="text-gold fw-bold"><i class="bi bi-star-fill me-1"></i><?= number_format($d['rating'], 1) ?></span></td>
                                <td><strong><?= e($d['total_donations']) ?></strong></td>
                                <td><span class="badge-custom badge-success"><?= e($d['delivered_donations']) ?></span></td>
                                <td>
                                    <?php if ($d['status'] === 'active'): ?>
                                        <span class="badge-custom badge-success">Active</span>
                                    <?php else: ?>
                                        <span class="badge-custom badge-urgent">Suspended</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <?php if ($d['status'] === 'active'): ?>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Suspend this donor?');">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="suspend">
                                            <input type="hidden" name="id" value="<?= $d['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-custom text-danger">
                                                Suspend
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <form method="POST" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="activate">
                                            <input type="hidden" name="id" value="<?= $d['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-custom text-success">
                                                Activate
                                            </button>
                                        </form>
                                    <?php endif; ?>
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
