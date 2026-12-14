<?php
/**
 * Smart Donation - Central Notification Center
 * Accessible by all authenticated roles (Donor, Organization, Admin)
 */

require_once __DIR__ . '/config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';
requireLogin();

$user = currentUser();
$userId = (int)$user['id'];
$baseUrl = getBaseUrl();

// 1. Handle Mark All as Read
if (isset($_GET['mark_all']) && $_GET['mark_all'] === 'read') {
    $stmtMarkAll = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?");
    $stmtMarkAll->execute([$userId]);
    setFlashMessage('success', 'All notifications marked as read.');
    header("Location: " . $baseUrl . "notifications.php");
    exit;
}

// 2. Handle Mark Single Notification as Read (Strict IDOR protection: user_id check)
if (isset($_GET['read_id'])) {
    $readId = (int)$_GET['read_id'];
    $stmtSingle = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
    $stmtSingle->execute([$readId, $userId]);
    if ($stmtSingle->rowCount() > 0) {
        setFlashMessage('success', 'Notification marked as read.');
    }
    header("Location: " . $baseUrl . "notifications.php");
    exit;
}

// 3. Fetch notifications for current user
$stmt = $pdo->prepare("SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC");
$stmt->execute([$userId]);
$notifications = $stmt->fetchAll();

$unreadCount = 0;
foreach ($notifications as $n) {
    if (!$n['is_read']) $unreadCount++;
}

$pageTitle = 'Notification Center — SmartDonation';
require_once __DIR__ . '/includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
            <div>
                <div class="eyebrow mb-1"><span class="gold-rule"></span> INBOX & UPDATES</div>
                <h1 class="display-6 fw-semibold mb-0">Notifications</h1>
                <p class="text-muted small mb-0">Stay informed about requests and delivery status changes.</p>
            </div>
            <div>
                <?php if ($unreadCount > 0): ?>
                    <a href="<?= $baseUrl ?>notifications.php?mark_all=read" class="btn btn-outline-custom btn-sm">
                        <i class="bi bi-check2-all me-1"></i> Mark All as Read (<?= $unreadCount ?>)
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <div class="custom-card overflow-hidden">
            <?php if (empty($notifications)): ?>
                <div class="p-5 text-center text-muted">
                    <i class="bi bi-bell-slash fs-1 d-block mb-3 text-gold"></i>
                    <h5 class="fw-semibold">No notifications yet</h5>
                    <p class="small mb-0">You're completely caught up! New requests and status updates will appear here.</p>
                </div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($notifications as $n): ?>
                        <?php 
                            $icon = 'bi-bell';
                            $iconColor = 'text-gold';
                            if ($n['type'] === 'request') { $icon = 'bi-inbox'; $iconColor = 'text-primary'; }
                            elseif ($n['type'] === 'status_change') { $icon = 'bi-truck'; $iconColor = 'text-success'; }
                            elseif ($n['type'] === 'verification') { $icon = 'bi-patch-check'; $iconColor = 'text-info'; }
                        ?>
                        <div class="list-group-item p-3 p-md-4 d-flex align-items-start justify-content-between gap-3 <?= $n['is_read'] ? '' : 'bg-parchment' ?>">
                            <div class="d-flex align-items-start gap-3 flex-grow-1">
                                <div class="logo-icon-box bg-white <?= $iconColor ?> shadow-sm rounded-circle flex-shrink-0" style="width:42px; height:42px;">
                                    <i class="bi <?= $icon ?> fs-5"></i>
                                </div>
                                <div class="flex-grow-1">
                                    <div class="d-flex align-items-center gap-2 mb-1 flex-wrap">
                                        <h5 class="h6 fw-semibold mb-0 text-dark"><?= e($n['title']) ?></h5>
                                        <?php if (!$n['is_read']): ?>
                                            <span class="badge rounded-pill bg-danger" style="font-size:0.6rem;">New</span>
                                        <?php else: ?>
                                            <span class="badge rounded-pill bg-light text-muted border" style="font-size:0.6rem;">Read</span>
                                        <?php endif; ?>
                                    </div>
                                    <p class="text-muted small mb-2 leading-relaxed"><?= e($n['message']) ?></p>
                                    <div class="d-flex gap-3 small text-muted align-items-center flex-wrap">
                                        <span><i class="bi bi-clock me-1"></i> <?= timeAgo($n['created_at']) ?></span>
                                        <?php if (!empty($n['link'])): ?>
                                            <a href="<?= $baseUrl . ltrim($n['link'], '/') ?>" class="text-navy fw-semibold text-decoration-none hover-gold">
                                                View details <i class="bi bi-arrow-right"></i>
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            <div class="flex-shrink-0">
                                <?php if (!$n['is_read']): ?>
                                    <a href="<?= $baseUrl ?>notifications.php?read_id=<?= $n['id'] ?>" class="btn btn-sm btn-outline-custom p-1 px-2 text-success" title="Mark as read" aria-label="Mark as read">
                                        <i class="bi bi-check2 fs-6"></i>
                                    </a>
                                <?php else: ?>
                                    <span class="text-muted opacity-50 px-2" title="Read"><i class="bi bi-check2-all"></i></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
