<?php
/**
 * Smart Donation - Organization Notifications
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireOrganization();

$user = currentUser();
$userId = $user['id'];
$baseUrl = getBaseUrl();

// Handle Mark All Read
if (isset($_GET['mark_all']) && $_GET['mark_all'] === 'read') {
    $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?")->execute([$userId]);
    setFlashMessage('success', 'All notifications marked as read.');
    header("Location: " . $baseUrl . "organization/notifications.php");
    exit;
}

// Handle Mark Single Read
if (isset($_GET['read_id'])) {
    $readId = (int)$_GET['read_id'];
    $stmtSingle = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
    $stmtSingle->execute([$readId, $userId]);
    if ($stmtSingle->rowCount() > 0) {
        setFlashMessage('success', 'Notification marked as read.');
    }
    header("Location: " . $baseUrl . "organization/notifications.php");
    exit;
}

// Fetch all notifications
$stmt = $pdo->prepare("SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC");
$stmt->execute([$userId]);
$notifications = $stmt->fetchAll();

$pageTitle = 'Notifications — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
            <div>
                <div class="eyebrow mb-1"><span class="gold-rule"></span> INBOX</div>
                <h1 class="display-6 fw-semibold mb-0">Organization Notifications</h1>
            </div>
            <div>
                <?php if (!empty($notifications)): ?>
                    <a href="<?= $baseUrl ?>organization/notifications.php?mark_all=read" class="btn btn-outline-custom btn-sm">
                        <i class="bi bi-check2-all me-1"></i> Mark All as Read
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <div class="custom-card overflow-hidden">
            <?php if (empty($notifications)): ?>
                <div class="p-5 text-center text-muted">
                    <i class="bi bi-bell-slash fs-1 d-block mb-3 text-gold"></i>
                    <h5 class="fw-semibold">No notifications</h5>
                    <p class="small mb-0">Your notification center is clear.</p>
                </div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($notifications as $n): ?>
                        <?php 
                            $icon = 'bi-bell';
                            $iconColor = 'text-gold';
                            if ($n['type'] === 'verification') { $icon = 'bi-patch-check'; $iconColor = 'text-success'; }
                            elseif ($n['type'] === 'status_change') { $icon = 'bi-truck'; $iconColor = 'text-primary'; }
                        ?>
                        <div class="list-group-item p-4 d-flex align-items-start justify-content-between gap-3 <?= $n['is_read'] ? '' : 'bg-parchment' ?>">
                            <div class="d-flex align-items-start gap-3">
                                <div class="logo-icon-box bg-white <?= $iconColor ?> shadow-sm rounded-circle" style="width:40px; height:40px;">
                                    <i class="bi <?= $icon ?> fs-5"></i>
                                </div>
                                <div>
                                    <div class="d-flex align-items-center gap-2 mb-1">
                                        <h5 class="h6 fw-semibold mb-0"><?= e($n['title']) ?></h5>
                                        <?php if (!$n['is_read']): ?>
                                            <span class="badge rounded-pill bg-danger" style="font-size:0.6rem;">New</span>
                                        <?php endif; ?>
                                    </div>
                                    <p class="text-muted small mb-2"><?= e($n['message']) ?></p>
                                    <div class="d-flex gap-3 small text-muted">
                                        <span><i class="bi bi-clock me-1"></i> <?= timeAgo($n['created_at']) ?></span>
                                        <?php if (!empty($n['link'])): ?>
                                            <a href="<?= $baseUrl . ltrim($n['link'], '/') ?>" class="text-navy fw-semibold text-decoration-none hover-gold">
                                                View details →
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            <?php if (!$n['is_read']): ?>
                                <a href="<?= $baseUrl ?>organization/notifications.php?read_id=<?= $n['id'] ?>" class="btn btn-sm btn-outline-custom p-1 px-2 text-success" title="Mark as read" aria-label="Mark as read">
                                    <i class="bi bi-check2 fs-6"></i>
                                </a>
                            <?php else: ?>
                                <span class="text-muted opacity-50 px-2" title="Read"><i class="bi bi-check2-all"></i></span>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
