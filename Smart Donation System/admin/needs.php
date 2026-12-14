<?php
/**
 * Smart Donation - Admin Manage Needs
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

$statusFilter = sanitize($_GET['status'] ?? 'all');
if (!in_array($statusFilter, ['all', 'active', 'fulfilled', 'closed'])) {
    $statusFilter = 'all';
}

// Handle Status Changes or Delete (POST only, with CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed. Action aborted.');
        header("Location: " . $baseUrl . "admin/needs.php" . ($statusFilter !== 'all' ? "?status=" . urlencode($statusFilter) : ''));
        exit;
    }
    $needId = (int)($_POST['id'] ?? 0);
    $action = $_POST['action'];

    // Retrieve target need first to ensure it exists
    $stmtTarget = $pdo->prepare("SELECT n.*, o.org_name FROM organization_needs n JOIN organizations o ON n.org_id = o.id WHERE n.id = ?");
    $stmtTarget->execute([$needId]);
    $targetNeed = $stmtTarget->fetch();

    if (!$targetNeed) {
        setFlashMessage('danger', 'The specified need was not found.');
    } else {
        if ($action === 'delete') {
            $pdo->prepare("DELETE FROM organization_needs WHERE id = ?")->execute([$needId]);
            logActivity($pdo, $adminId, 'Need Deleted', "Deleted need #{$needId} ({$targetNeed['title']})");
            setFlashMessage('success', "Need #{$needId} ({$targetNeed['title']}) was deleted successfully.");
        } elseif ($action === 'close') {
            $pdo->prepare("UPDATE organization_needs SET status = 'closed', updated_at = NOW() WHERE id = ?")->execute([$needId]);
            logActivity($pdo, $adminId, 'Need Closed', "Closed need #{$needId} ({$targetNeed['title']})");
            setFlashMessage('info', "Need #{$needId} has been closed. It is now hidden from the public Needs Board.");
        } elseif ($action === 'reopen') {
            $pdo->prepare("UPDATE organization_needs SET status = 'active', updated_at = NOW() WHERE id = ?")->execute([$needId]);
            logActivity($pdo, $adminId, 'Need Reopened', "Reopened need #{$needId} ({$targetNeed['title']})");
            setFlashMessage('success', "Need #{$needId} has been reopened successfully and is once again visible on the public Needs Board.");
        }
    }
    header("Location: " . $baseUrl . "admin/needs.php" . ($statusFilter !== 'all' ? "?status=" . urlencode($statusFilter) : ''));
    exit;
}

// Aggregate counts for filter tabs
$countAll = (int)$pdo->query("SELECT COUNT(*) FROM organization_needs")->fetchColumn();
$countActive = (int)$pdo->query("SELECT COUNT(*) FROM organization_needs WHERE status = 'active'")->fetchColumn();
$countFulfilled = (int)$pdo->query("SELECT COUNT(*) FROM organization_needs WHERE status = 'fulfilled'")->fetchColumn();
$countClosed = (int)$pdo->query("SELECT COUNT(*) FROM organization_needs WHERE status = 'closed'")->fetchColumn();

$where = ["1=1"];
$params = [];

if ($statusFilter !== 'all' && in_array($statusFilter, ['active', 'fulfilled', 'closed'])) {
    $where[] = "n.status = ?";
    $params[] = $statusFilter;
}

$whereClause = implode(' AND ', $where);

$stmt = $pdo->prepare("
    SELECT n.*, c.name AS category_name, o.org_name, o.city AS org_city,
           (SELECT COUNT(*) FROM donation_requests WHERE need_id = n.id) AS responses_count
    FROM organization_needs n
    JOIN categories c ON n.category_id = c.id
    JOIN organizations o ON n.org_id = o.id
    WHERE {$whereClause}
    ORDER BY n.created_at DESC
");
$stmt->execute($params);
$needs = $stmt->fetchAll();

$pageTitle = 'Manage Needs — Admin Console — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
            <div>
                <div class="eyebrow mb-1"><span class="gold-rule"></span> CHARITY DEMAND OVERSIGHT</div>
                <h1 class="display-6 fw-semibold mb-0">Manage Organizational Needs</h1>
            </div>
            <div>
                <a href="<?= $baseUrl ?>needs.php" target="_blank" class="btn btn-outline-custom btn-sm">
                    <i class="bi bi-box-arrow-up-right me-1"></i> View Public Needs Board
                </a>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <!-- Filter Tabs -->
        <div class="d-flex flex-wrap gap-2 mb-4">
            <a href="<?= $baseUrl ?>admin/needs.php?status=all" class="btn btn-sm <?= $statusFilter === 'all' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">
                All (<?= $countAll ?>)
            </a>
            <a href="<?= $baseUrl ?>admin/needs.php?status=active" class="btn btn-sm <?= $statusFilter === 'active' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">
                Active (<?= $countActive ?>)
            </a>
            <a href="<?= $baseUrl ?>admin/needs.php?status=fulfilled" class="btn btn-sm <?= $statusFilter === 'fulfilled' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">
                Fulfilled (<?= $countFulfilled ?>)
            </a>
            <a href="<?= $baseUrl ?>admin/needs.php?status=closed" class="btn btn-sm <?= $statusFilter === 'closed' ? 'btn-navy' : 'btn-outline-custom' ?> rounded-pill px-3">
                Closed (<?= $countClosed ?>)
            </a>
        </div>

        <div class="custom-card overflow-hidden">
            <div class="table-responsive">
                <table class="table custom-table mb-0">
                    <thead>
                        <tr>
                            <th>Need Title</th>
                            <th>Organization</th>
                            <th>Category</th>
                            <th>Urgency</th>
                            <th>Progress (Fulfilled / Needed)</th>
                            <th>Status</th>
                            <th>Responses</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($needs)): ?>
                            <tr>
                                <td colspan="8" class="text-center py-5 text-muted">
                                    <i class="bi bi-inbox fs-2 d-block mb-2 text-gold"></i>
                                    No organization needs match the selected filter.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($needs as $nd): ?>
                                <?php 
                                    $urgBadge = 'badge-warning';
                                    if ($nd['urgency'] === 'Critical') $urgBadge = 'badge-urgent';
                                    elseif ($nd['urgency'] === 'Moderate') $urgBadge = 'badge-neutral';
                                    $pct = (int)$nd['quantity_needed'] > 0 ? min(100, round(((int)$nd['quantity_fulfilled'] / (int)$nd['quantity_needed']) * 100)) : 0;
                                ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold text-dark"><?= e($nd['title']) ?></div>
                                        <div class="small text-muted"><?= e($nd['location']) ?> &middot; <?= timeAgo($nd['created_at']) ?></div>
                                    </td>
                                    <td>
                                        <div class="small fw-semibold text-dark"><?= e($nd['org_name']) ?></div>
                                        <div class="small text-muted"><?= e($nd['org_city']) ?></div>
                                    </td>
                                    <td><span class="badge-custom badge-neutral" style="font-size:0.7rem;"><?= e($nd['category_name']) ?></span></td>
                                    <td><span class="badge-custom <?= $urgBadge ?>" style="font-size:0.7rem;"><?= e($nd['urgency']) ?></span></td>
                                    <td>
                                        <div class="small fw-semibold text-dark mb-1">
                                            <?= (int)$nd['quantity_fulfilled'] ?> / <?= (int)$nd['quantity_needed'] ?> items fulfilled
                                        </div>
                                        <div class="progress" style="height: 6px; width: 130px;">
                                            <div class="progress-bar bg-gold" role="progressbar" style="width: <?= $pct ?>%;" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100"></div>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if ($nd['status'] === 'active'): ?>
                                            <span class="badge-custom badge-success" style="font-size:0.7rem;">Active</span>
                                        <?php elseif ($nd['status'] === 'fulfilled'): ?>
                                            <span class="badge-custom badge-navy" style="font-size:0.7rem;">Fulfilled</span>
                                        <?php else: ?>
                                            <span class="badge-custom badge-neutral" style="font-size:0.7rem;">Closed</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><strong><?= e($nd['responses_count']) ?></strong></td>
                                    <td class="text-end">
                                        <div class="btn-group btn-group-sm">
                                            <?php if ($nd['status'] === 'active'): ?>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure you want to close this need? It will be removed from the public Needs Board.');">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="close">
                                                    <input type="hidden" name="id" value="<?= $nd['id'] ?>">
                                                    <button type="submit" class="btn btn-outline-custom text-warning" title="Close Need">
                                                        <i class="bi bi-x-circle me-1"></i> Close Need
                                                    </button>
                                                </form>
                                            <?php elseif ($nd['status'] === 'closed'): ?>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure you want to reopen this need? It will become active and visible again on the public Needs Board.');">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="reopen">
                                                    <input type="hidden" name="id" value="<?= $nd['id'] ?>">
                                                    <button type="submit" class="btn btn-outline-custom text-success" title="Reopen Need">
                                                        <i class="bi bi-arrow-counterclockwise me-1"></i> Reopen Need
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                            <form method="POST" class="d-inline" onsubmit="return confirm('Delete this need permanently? This action cannot be undone.');">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= $nd['id'] ?>">
                                                <button type="submit" class="btn btn-outline-custom text-danger" title="Delete Need">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
