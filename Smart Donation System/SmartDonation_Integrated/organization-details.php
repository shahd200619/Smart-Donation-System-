<?php
/**
 * Smart Donation - Organization Details & Public Profile
 */

require_once __DIR__ . '/config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

require_once __DIR__ . '/includes/header.php';

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    header("Location: " . $baseUrl . "index.php");
    exit;
}

// Fetch organization details
$stmt = $pdo->prepare("
    SELECT o.*, u.email, u.avatar
    FROM organizations o
    JOIN users u ON o.user_id = u.id
    WHERE o.id = ?
");
$stmt->execute([$id]);
$org = $stmt->fetch();

if (!$org) {
    setFlashMessage('danger', 'Organization not found.');
    header("Location: " . $baseUrl . "index.php");
    exit;
}

// Fetch active needs of this organization (only if organization is not rejected)
$needs = [];
if ($org['verification_status'] !== 'rejected') {
    $stmtNeeds = $pdo->prepare("
        SELECT n.*, c.name AS category_name,
               (SELECT COUNT(*) FROM donation_requests WHERE need_id = n.id) AS donors_responded
        FROM organization_needs n
        JOIN categories c ON n.category_id = c.id
        WHERE n.org_id = ? AND n.status = 'active'
        ORDER BY n.created_at DESC
    ");
    $stmtNeeds->execute([$id]);
    $needs = $stmtNeeds->fetchAll();
}

// Count completed deliveries for this org
$stmtFulfilled = $pdo->prepare("SELECT COUNT(*) FROM donation_requests WHERE org_id = ? AND status = 'delivered'");
$stmtFulfilled->execute([$id]);
$fulfilledCount = (int)$stmtFulfilled->fetchColumn();

$pageTitle = e($org['org_name']) . ' — Organization Details — SmartDonation';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="mb-4">
            <?php if ($user && $user['role'] === 'organization'): ?>
                <a href="<?= $baseUrl ?>organization/dashboard.php" class="text-muted text-decoration-none small fw-semibold hover-gold d-inline-flex align-items-center gap-1">
                    <i class="bi bi-arrow-left"></i> Back to Organization Dashboard
                </a>
            <?php else: ?>
                <a href="<?= $baseUrl ?>needs.php" class="text-muted text-decoration-none small fw-semibold hover-gold d-inline-flex align-items-center gap-1">
                    <i class="bi bi-arrow-left"></i> Back to Needs Board
                </a>
            <?php endif; ?>
        </div>

        <?php displayAlerts(); ?>

        <!-- Organization Header Card -->
        <div class="custom-card p-4 p-md-5 mb-5 bg-white position-relative overflow-hidden">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-start gap-4">
                <div class="d-flex align-items-start gap-3">
                    <div class="logo-icon-box rounded-3 text-navy bg-parchment" style="width:64px; height:64px; font-size:2rem;">
                        <i class="bi bi-building"></i>
                    </div>
                    <div>
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <h1 class="display-6 fw-semibold mb-0"><?= e($org['org_name']) ?></h1>
                            <?php if ($org['verification_status'] === 'approved'): ?>
                                <i class="bi bi-patch-check-fill text-gold fs-4" title="Verified Organization"></i>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                            <?php if ($org['verification_status'] === 'approved'): ?>
                                <span class="badge-custom badge-success">Verified</span>
                            <?php elseif ($org['verification_status'] === 'pending'): ?>
                                <span class="badge-custom badge-warning">Verification Pending</span>
                            <?php else: ?>
                                <span class="badge-custom badge-urgent">Rejected</span>
                            <?php endif; ?>
                            <span class="text-muted small">
                                <?= e($org['causes']) ?> · <?= e($org['city']) ?> · Established <?= e($org['since_year']) ?>
                            </span>
                        </div>
                        <div class="small text-muted">
                            <strong>Registration No:</strong> <?= e($org['registration_number']) ?>
                        </div>
                    </div>
                </div>

                <div class="text-md-end">
                    <?php if ($user && $user['role'] === 'donor' && $org['verification_status'] === 'approved'): ?>
                        <a href="<?= $baseUrl ?>donor/add-donation.php" class="btn btn-gold">
                            <i class="bi bi-heart me-1"></i> Donate an Item
                        </a>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($org['verification_status'] === 'rejected'): ?>
                <div class="alert alert-danger d-flex align-items-center gap-2 mt-3 mb-0 p-3 rounded-3">
                    <i class="bi bi-x-octagon-fill fs-5 flex-shrink-0"></i>
                    <div>
                        <strong>Verification Rejected:</strong> This organization's verification was rejected. Organizations with rejected status cannot publish active community needs or receive fulfillment requests.
                    </div>
                </div>
            <?php endif; ?>

            <hr class="my-4 border-light">

            <div class="row g-4">
                <div class="col-lg-8">
                    <h4 class="h5 fw-semibold mb-2">About the Organization</h4>
                    <p class="text-muted leading-relaxed mb-4">
                        <?= nl2br(e($org['description'] ?: 'This organization is dedicated to providing vital community support and humanitarian assistance.')) ?>
                    </p>

                    <h4 class="h5 fw-semibold mb-3">Published Needs (<?= count($needs) ?>)</h4>
                    <?php if (empty($needs)): ?>
                        <p class="text-muted small">This organization currently has no active needs published.</p>
                    <?php else: ?>
                        <div class="d-flex flex-column gap-3">
                            <?php foreach ($needs as $need): ?>
                                <?php 
                                    $urgencyBadge = 'badge-warning';
                                    if ($need['urgency'] === 'Critical') $urgencyBadge = 'badge-urgent';
                                    elseif ($need['urgency'] === 'Moderate') $urgencyBadge = 'badge-neutral';
                                ?>
                                <div class="border rounded-3 p-3 bg-light">
                                    <div class="d-flex justify-content-between align-items-start gap-3">
                                        <div>
                                            <div class="d-flex gap-2 mb-1">
                                                <span class="badge-custom <?= $urgencyBadge ?>"><?= e($need['urgency']) ?> urgency</span>
                                                <span class="badge-custom badge-neutral"><?= e($need['category_name']) ?></span>
                                            </div>
                                            <h5 class="fw-semibold mb-1"><?= e($need['title']) ?></h5>
                                            <p class="text-muted small mb-2"><?= e($need['description']) ?></p>
                                            
                                            <?php 
                                                $needTotal = (int)$need['quantity_needed'];
                                                $needFulfilled = (int)$need['quantity_fulfilled'];
                                                $needRemaining = max(0, $needTotal - $needFulfilled);
                                                $needPct = $needTotal > 0 ? min(100, round(($needFulfilled / $needTotal) * 100)) : 0;
                                            ?>
                                            <div class="mb-2" style="max-width: 360px;">
                                                <div class="d-flex justify-content-between align-items-center small mb-1">
                                                    <span class="fw-semibold text-dark"><?= $needFulfilled ?> / <?= $needTotal ?> items fulfilled</span>
                                                    <span class="text-muted"><?= $needRemaining ?> remaining</span>
                                                </div>
                                                <div class="progress" style="height: 6px;">
                                                    <div class="progress-bar bg-gold" role="progressbar" style="width: <?= $needPct ?>%;" aria-valuenow="<?= $needPct ?>" aria-valuemin="0" aria-valuemax="100"></div>
                                                </div>
                                            </div>

                                            <div class="d-flex gap-3 small text-muted">
                                                <span><i class="bi bi-geo-alt me-1"></i> <?= e($need['location']) ?></span>
                                                <?php if (!empty($need['deadline'])): ?>
                                                    <span><i class="bi bi-calendar3 me-1"></i> By <?= date('M j, Y', strtotime($need['deadline'])) ?></span>
                                                <?php endif; ?>
                                                <span><i class="bi bi-people me-1"></i> <?= (int)$need['donors_responded'] ?> responded</span>
                                            </div>
                                        </div>
                                        <div class="flex-shrink-0 text-end">
                                            <?php if ($needRemaining <= 0): ?>
                                                <button class="btn btn-outline-custom btn-sm" disabled>
                                                    <i class="bi bi-check-circle me-1"></i> Fulfilled
                                                </button>
                                            <?php elseif (!$user): ?>
                                                <a href="<?= $baseUrl ?>login.php?redirect=<?= urlencode('organization-details.php?id=' . $id) ?>" class="btn btn-navy btn-sm">
                                                    <i class="bi bi-heart me-1"></i> Fulfill Need
                                                </a>
                                            <?php elseif ($user['role'] === 'donor'): ?>
                                                <button type="button" class="btn btn-navy btn-sm btn-open-fulfill-modal"
                                                        data-need-id="<?= $need['id'] ?>"
                                                        data-org-name="<?= htmlspecialchars($org['org_name'], ENT_QUOTES, 'UTF-8') ?>"
                                                        data-need-title="<?= htmlspecialchars($need['title'], ENT_QUOTES, 'UTF-8') ?>"
                                                        data-required-qty="<?= $needTotal ?>"
                                                        data-fulfilled-qty="<?= $needFulfilled ?>"
                                                        data-remaining-qty="<?= $needRemaining ?>"
                                                        data-donor-phone="<?= htmlspecialchars($user['phone'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                                        data-donor-address="<?= htmlspecialchars($user['address'] ?? ($user['city'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                                    <i class="bi bi-heart me-1"></i> Fulfill Need
                                                </button>
                                            <?php else: ?>
                                                <span class="badge bg-light text-muted border small">Donor Action</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="col-lg-4">
                    <div class="custom-card p-3 p-md-4 bg-parchment">
                        <h5 class="fw-semibold mb-3">Contact Information</h5>
                        <ul class="list-unstyled small mb-0 d-flex flex-column gap-2.5">
                            <li><i class="bi bi-person me-2 text-gold"></i> <strong>Contact Person:</strong> <?= e($org['contact_person'] ?: 'Director of Relief') ?></li>
                            <li><i class="bi bi-telephone me-2 text-gold"></i> <strong>Phone:</strong> <?= e($org['phone'] ?: 'N/A') ?></li>
                            <li><i class="bi bi-geo-alt me-2 text-gold"></i> <strong>Address:</strong> <?= e($org['address'] ?: $org['city']) ?></li>
                            <?php if (!empty($org['website'])): ?>
                                <li><i class="bi bi-globe me-2 text-gold"></i> <strong>Website:</strong> <a href="<?= e($org['website']) ?>" target="_blank" class="text-dark hover-gold"><?= e($org['website']) ?></a></li>
                            <?php endif; ?>
                            <li><i class="bi bi-check-circle-fill me-2 text-success"></i> <strong>Items Received:</strong> <?= $fulfilledCount ?> deliveries</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>

<?php 
if ($user && $user['role'] === 'donor') {
    require_once __DIR__ . '/includes/fulfill-modal.php';
}
require_once __DIR__ . '/includes/footer.php'; 
?>
