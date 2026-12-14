<?php
/**
 * Smart Donation - Manage Organization Needs
 * Allows organizations to track published needs, view fulfillment progress,
 * cancel active needs, reopen closed needs, and view completed needs.
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/matching_client.php';
$org = requireVerifiedOrganization($pdo);

// Prevent caching so status changes and updates are always fresh
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");

// Automatically sync fulfilled status for needs that reached needed quantity
syncFulfilledNeeds($pdo);

$user = currentUser();
$userId = (int)$user['id'];
$baseUrl = getBaseUrl();
$orgId = (int)$org['id'];

// ── Handle Need Actions (POST only, with CSRF) ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed. Action aborted.');
        header("Location: " . $baseUrl . "organization/manage-needs.php");
        exit;
    }
    $needId = (int)($_POST['id'] ?? 0);
    $action = $_POST['action'];

    // Fetch target need with strict ownership check
    $stmtNeed = $pdo->prepare("SELECT id, title, quantity_needed, quantity_fulfilled, status FROM organization_needs WHERE id = ? AND org_id = ?");
    $stmtNeed->execute([$needId, $orgId]);
    $targetNeed = $stmtNeed->fetch();

    if (!$targetNeed) {
        setFlashMessage('danger', 'Unauthorized: Need not found or not owned by your organization.');
        header("Location: " . $baseUrl . "organization/manage-needs.php");
        exit;
    }

    $isTargetCompleted = ($targetNeed['status'] === 'fulfilled' || ((int)$targetNeed['quantity_fulfilled'] >= (int)$targetNeed['quantity_needed'] && (int)$targetNeed['quantity_needed'] > 0));

    // 1. Cancel / Close Need (Requirement 4)
    if ($action === 'cancel' || $action === 'close') {
        if ($isTargetCompleted) {
            setFlashMessage('warning', 'Completed needs cannot be cancelled.');
        } else {
            $pdo->prepare("UPDATE organization_needs SET status = 'closed', updated_at = NOW() WHERE id = ? AND org_id = ?")->execute([$needId, $orgId]);
            setFlashMessage('info', "Need \"{$targetNeed['title']}\" has been cancelled and removed from the public Needs Board.");
        }

    // 2. Reopen Need
    } elseif ($action === 'reopen') {
        $remaining = (int)$targetNeed['quantity_needed'] - (int)$targetNeed['quantity_fulfilled'];
        if ($remaining <= 0 || $targetNeed['status'] === 'fulfilled') {
            $pdo->prepare("UPDATE organization_needs SET status = 'fulfilled', updated_at = NOW() WHERE id = ? AND org_id = ?")->execute([$needId, $orgId]);
            setFlashMessage('warning', 'This need is already fully fulfilled (' . (int)$targetNeed['quantity_fulfilled'] . '/' . (int)$targetNeed['quantity_needed'] . '). To reopen it, please post a new need or increase needed quantity.');
        } else {
            $pdo->prepare("UPDATE organization_needs SET status = 'active', updated_at = NOW() WHERE id = ? AND org_id = ?")->execute([$needId, $orgId]);
            setFlashMessage('success', "Need \"{$targetNeed['title']}\" reopened successfully! It is now active and visible on the Needs Board.");
        }

    // 3. Delete Need (Prevent deletion of completed needs - Requirement 5)
    } elseif ($action === 'delete') {
        if ($isTargetCompleted) {
            setFlashMessage('warning', 'Completed needs cannot be deleted. They are preserved for reference and audit history.');
        } else {
            $stmtReqCount = $pdo->prepare("SELECT COUNT(*) FROM donation_requests WHERE need_id = ?");
            $stmtReqCount->execute([$needId]);
            $reqCount = (int)$stmtReqCount->fetchColumn();
            if ($reqCount > 0) {
                $pdo->prepare("UPDATE organization_needs SET status = 'closed', updated_at = NOW() WHERE id = ? AND org_id = ?")->execute([$needId, $orgId]);
                setFlashMessage('warning', 'Need has linked fulfillment history, so it was safely cancelled instead of permanently deleted.');
            } else {
                $pdo->prepare("DELETE FROM organization_needs WHERE id = ? AND org_id = ?")->execute([$needId, $orgId]);
                setFlashMessage('success', "Need \"{$targetNeed['title']}\" deleted successfully.");
            }
        }
    }

    header("Location: " . $baseUrl . "organization/manage-needs.php");
    exit;
}

// ── Status Filter ────────────────────────────────────────────────────────────
$rawFilter = sanitize($_GET['status'] ?? 'all');
$statusFilter = 'all';
if (in_array($rawFilter, ['all', 'active', 'completed', 'fulfilled', 'closed', 'cancelled'])) {
    if ($rawFilter === 'fulfilled') $statusFilter = 'completed';
    elseif ($rawFilter === 'closed') $statusFilter = 'cancelled';
    else $statusFilter = $rawFilter;
}

// Counts for filter pills
$countAll = (int)$pdo->query("SELECT COUNT(*) FROM organization_needs WHERE org_id = {$orgId}")->fetchColumn();
$countActive = (int)$pdo->query("SELECT COUNT(*) FROM organization_needs WHERE org_id = {$orgId} AND status = 'active' AND (quantity_fulfilled < quantity_needed OR quantity_needed = 0)")->fetchColumn();
$countCompleted = (int)$pdo->query("SELECT COUNT(*) FROM organization_needs WHERE org_id = {$orgId} AND (status = 'fulfilled' OR (quantity_fulfilled >= quantity_needed AND quantity_needed > 0))")->fetchColumn();
$countCancelled = (int)$pdo->query("SELECT COUNT(*) FROM organization_needs WHERE org_id = {$orgId} AND status = 'closed'")->fetchColumn();

$whereNeed = ["n.org_id = ?"];
$paramsNeed = [$orgId];

if ($statusFilter === 'active') {
    $whereNeed[] = "(n.status = 'active' AND (n.quantity_fulfilled < n.quantity_needed OR n.quantity_needed = 0))";
} elseif ($statusFilter === 'completed') {
    $whereNeed[] = "(n.status = 'fulfilled' OR (n.quantity_fulfilled >= n.quantity_needed AND n.quantity_needed > 0))";
} elseif ($statusFilter === 'cancelled') {
    $whereNeed[] = "n.status = 'closed'";
}

$whereNeedClause = implode(' AND ', $whereNeed);

// Fetch all needs of this organization with category and responses count
$stmt = $pdo->prepare("
    SELECT n.*, c.name AS category_name,
           (SELECT COUNT(*) FROM donation_requests WHERE need_id = n.id) AS responses_count
    FROM organization_needs n
    JOIN categories c ON n.category_id = c.id
    WHERE {$whereNeedClause}
    ORDER BY 
        CASE 
            WHEN n.status = 'active' AND (n.quantity_fulfilled < n.quantity_needed OR n.quantity_needed = 0) THEN 1
            WHEN n.status = 'fulfilled' OR (n.quantity_fulfilled >= n.quantity_needed AND n.quantity_needed > 0) THEN 2
            ELSE 3
        END,
        COALESCE(n.updated_at, n.created_at) DESC
");
$stmt->execute($paramsNeed);
$myNeeds = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch semantic donation matches if a specific active need is requested (e.g., right after post-need.php)
$matchedNeedId = (int)($_GET['matched_need_id'] ?? 0);
$matchedNeedRecord = null;
$needMatchesResult = null;
if ($matchedNeedId > 0) {
    $stmtMatchedNeed = $pdo->prepare("
        SELECT n.*, c.name AS category_name
        FROM organization_needs n
        JOIN categories c ON n.category_id = c.id
        WHERE n.id = ? AND n.org_id = ?
        LIMIT 1
    ");
    $stmtMatchedNeed->execute([$matchedNeedId, $orgId]);
    $matchedNeedRecord = $stmtMatchedNeed->fetch(PDO::FETCH_ASSOC);
    if ($matchedNeedRecord && $matchedNeedRecord['status'] === 'active' && ((int)$matchedNeedRecord['quantity_fulfilled'] < (int)$matchedNeedRecord['quantity_needed'])) {
        $needMatchesResult = fetchNeedMatches($matchedNeedId, 6);
    }
}

$pageTitle = 'Manage Organizational Needs — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-4 py-lg-5 bg-light-subtle">
    <div class="container-xl">
        <!-- Dashboard Header Banner -->
        <div class="dashboard-header bg-white border rounded-4 p-4 p-lg-4.5 mb-4 shadow-sm">
            <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-3">
                <div>
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                        <span class="badge bg-gold text-dark fw-bold px-2.5 py-1 rounded-pill" style="font-size:0.75rem;">
                            <i class="bi bi-shield-check me-1"></i> VERIFIED CHARITY
                        </span>
                        <span class="badge bg-light text-muted border px-2.5 py-1 rounded-pill" style="font-size:0.75rem;">
                            ORGANIZATION PORTAL · ID #<?= $orgId ?>
                        </span>
                    </div>
                    <h1 class="h2 fw-bold text-dark mb-1 font-display" style="letter-spacing: -0.02em;">Community Needs & Campaigns</h1>
                    <p class="text-muted small mb-0" style="max-width: 680px;">Publish and track your organization's urgent item requests, monitor donor fulfillment pledges in real time, and manage completed campaigns.</p>
                </div>
                <div class="d-flex align-items-center gap-2 flex-shrink-0">
                    <?php if (($org['verification_status'] ?? '') === 'approved'): ?>
                        <a href="<?= $baseUrl ?>organization/post-need.php" class="btn btn-gold px-4 py-2.5 rounded-3 fw-bold shadow-sm d-inline-flex align-items-center gap-2 text-nowrap">
                            <i class="bi bi-plus-circle-fill fs-5"></i>
                            <span>Post a New Need</span>
                        </a>
                    <?php elseif (($org['verification_status'] ?? '') === 'rejected'): ?>
                        <button class="btn btn-secondary px-4 py-2.5 rounded-3 shadow-sm" disabled title="Verification rejected - Cannot post needs">
                            <i class="bi bi-x-circle me-1.5"></i> Need Creation Blocked
                        </button>
                    <?php else: ?>
                        <a href="<?= $baseUrl ?>organization/verification-status.php" class="btn btn-outline-warning px-4 py-2.5 rounded-3 shadow-sm">
                            <i class="bi bi-hourglass-split me-1.5"></i> Verification Pending
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if (($org['verification_status'] ?? '') === 'rejected'): ?>
            <div class="alert alert-danger d-flex align-items-center gap-2 mb-4 p-3.5 rounded-4 shadow-sm border border-danger border-opacity-25">
                <i class="bi bi-x-octagon-fill fs-4 flex-shrink-0 text-danger"></i>
                <div class="small">
                    <strong>Verification Rejected:</strong> Your organization identity verification has been rejected. Organizations with rejected status cannot publish new community needs or receive fulfillment requests.
                </div>
            </div>
        <?php endif; ?>

        <?php displayAlerts(); ?>

        <?php if ($matchedNeedRecord): ?>
            <div class="card border rounded-4 p-4 mb-4 shadow-sm bg-white" id="semantic-need-matches-panel">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 pb-2 border-bottom">
                    <div>
                        <div class="eyebrow mb-1"><span class="gold-rule"></span> SEMANTIC MATCHING RESULTS</div>
                        <h2 class="h5 fw-bold text-dark mb-0">
                            Compatible Donations for "<?= e($matchedNeedRecord['title']) ?>"
                        </h2>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <?php if (!empty($needMatchesResult['available']) && !empty($needMatchesResult['data']['swrl_rule_executed'])): ?>
                            <span class="badge bg-parchment text-navy border px-2.5 py-1 rounded-pill" style="font-size:0.72rem;">
                                <i class="bi bi-diagram-3 text-gold me-1"></i>OWL/SWRL Reasoner Active
                            </span>
                        <?php endif; ?>
                        <a href="<?= $baseUrl ?>organization/manage-needs.php" class="btn btn-outline-custom btn-sm rounded-pill px-3">
                            Dismiss
                        </a>
                    </div>
                </div>

                <?php if (empty($needMatchesResult) || !$needMatchesResult['available']): ?>
                    <div class="p-3 bg-light rounded-3 text-muted small">
                        <i class="bi bi-info-circle me-1 text-gold"></i>
                        Semantic matching service is currently unavailable. Your need is published and donors can still view and fulfill it normally.
                    </div>
                <?php elseif (empty($needMatchesResult['data']['matches'])): ?>
                    <div class="p-3 bg-light rounded-3 text-muted small">
                        <i class="bi bi-box-seam me-1 text-gold"></i>
                        No available donations currently match this need's category and eligibility criteria.
                    </div>
                <?php else: ?>
                    <div class="row g-3">
                        <?php foreach ($needMatchesResult['data']['matches'] as $m): ?>
                            <?php
                                $qtyCompat  = $m['quantity_compatibility'] ?? [];
                                $cityMatch  = $m['city_match'] ?? [];
                                $catMatch   = $m['category_match'] ?? [];
                                $condCompat = $m['condition_compatibility'] ?? [];
                            ?>
                            <div class="col-md-6">
                                <div class="p-3 rounded-3 border bg-light-subtle h-100 d-flex flex-column justify-content-between">
                                    <div>
                                        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                            <div>
                                                <a href="<?= $baseUrl ?>organization/donation-details.php?id=<?= (int)$m['donation_id'] ?>" class="fw-bold text-dark text-decoration-none hover-gold">
                                                    <?= e($m['donation_title']) ?>
                                                </a>
                                                <div class="small text-muted">
                                                    Donor: <?= e($m['donor_name'] ?? 'Donor') ?>
                                                    <?php if (!empty($m['donation_location']) || !empty($cityMatch['donation_city'])): ?>
                                                        · <i class="bi bi-geo-alt text-gold"></i> <?= e($m['donation_location'] ?: $cityMatch['donation_city']) ?>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <div class="d-flex flex-wrap gap-1 flex-shrink-0">
                                                <?php if (!empty($m['swrl_inferred'])): ?>
                                                    <span class="badge bg-success-subtle text-success border border-success border-opacity-25 rounded-pill px-2 py-1" style="font-size:0.68rem;">
                                                        <i class="bi bi-check-circle-fill me-1"></i>SWRL
                                                    </span>
                                                <?php else: ?>
                                                    <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 rounded-pill px-2 py-1" style="font-size:0.68rem;">
                                                        Semantic
                                                    </span>
                                                <?php endif; ?>
                                                <span class="badge bg-gold text-dark rounded-pill px-2 py-1 fw-semibold" style="font-size:0.68rem;">
                                                    <?= number_format((float)($m['match_score'] ?? 0), 0) ?>%
                                                </span>
                                            </div>
                                        </div>

                                        <div class="d-flex flex-wrap gap-1.5 mb-2">
                                            <span class="badge bg-white text-dark border" style="font-size:0.7rem;">
                                                <?= e($catMatch['donation_category_name'] ?? '') ?>
                                            </span>
                                            <span class="badge bg-white text-dark border" style="font-size:0.7rem;">
                                                Qty <?= (int)($qtyCompat['donation_quantity'] ?? 0) ?> (<?= e(ucfirst($qtyCompat['fulfillment_mode'] ?? 'partial')) ?>)
                                            </span>
                                            <span class="badge bg-white text-dark border" style="font-size:0.7rem;">
                                                Condition: <?= e($condCompat['ontology_condition_label'] ?? ($condCompat['raw_condition'] ?? 'N/A')) ?>
                                            </span>
                                            <span class="badge bg-white text-dark border" style="font-size:0.7rem;">
                                                <?= $cityMatch['match_type'] === 'exact_city' ? 'Same City' : ($cityMatch['match_type'] === 'missing_location' ? 'Missing City' : 'Different City') ?>
                                            </span>
                                        </div>

                                        <p class="small text-muted mb-2"><?= e($m['explanation'] ?? '') ?></p>

                                        <?php if (!empty($m['score_breakdown']) && is_array($m['score_breakdown'])): ?>
                                            <?php $sb = $m['score_breakdown']; ?>
                                            <div class="d-flex flex-wrap gap-1 mb-3" style="font-size:0.68rem;">
                                                <span class="badge bg-white text-secondary border">Cat <?= (float)$sb['category_score'] ?>/<?= (float)$sb['category_max'] ?></span>
                                                <span class="badge bg-white text-secondary border">Title <?= (float)$sb['title_similarity_score'] ?>/<?= (float)$sb['title_similarity_max'] ?></span>
                                                <span class="badge bg-white text-secondary border">Desc <?= (float)$sb['description_similarity_score'] ?>/<?= (float)$sb['description_similarity_max'] ?></span>
                                                <span class="badge bg-white text-secondary border">City <?= (float)$sb['location_score'] ?>/<?= (float)$sb['location_max'] ?></span>
                                                <span class="badge bg-white text-secondary border">Qty <?= (float)$sb['quantity_score'] ?>/<?= (float)$sb['quantity_max'] ?></span>
                                                <span class="badge bg-white text-secondary border">Cond <?= (float)$sb['condition_score'] ?>/<?= (float)$sb['condition_max'] ?></span>
                                                <span class="badge bg-white text-secondary border">Urg <?= (float)$sb['urgency_score'] ?>/<?= (float)$sb['urgency_max'] ?></span>
                                            </div>
                                        <?php endif; ?>
                                    </div>

                                    <div class="d-flex justify-content-between align-items-center pt-2 border-top">
                                        <a href="<?= $baseUrl ?>organization/donation-details.php?id=<?= (int)$m['donation_id'] ?>" class="small text-muted text-decoration-none hover-gold">
                                            View Item →
                                        </a>
                                        <a href="<?= $baseUrl ?>organization/request-donation.php?id=<?= (int)$m['donation_id'] ?>" class="btn btn-navy btn-sm rounded-pill px-3">
                                            Request Donation
                                        </a>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- Stat KPI Metrics Grid: 4 Equal-Height Executive Dashboard Cards -->
        <div class="row g-3 g-xl-4 mb-4">
            <!-- 1. All Campaigns -->
            <div class="col-6 col-lg-3">
                <a href="<?= $baseUrl ?>organization/manage-needs.php?status=all" class="text-decoration-none">
                    <div class="stat-kpi-card p-3 p-md-4 rounded-4 bg-white border <?= ($statusFilter === 'all') ? 'active-filter-card' : '' ?> h-100 d-flex flex-column justify-content-between shadow-xs">
                        <div class="d-flex align-items-start justify-content-between mb-3">
                            <span class="stat-kpi-label text-uppercase fw-bold text-muted" style="font-size:0.72rem; letter-spacing:0.06em;">All Campaigns</span>
                            <div class="stat-kpi-icon rounded-3 bg-navy-light text-navy d-flex align-items-center justify-content-center" style="width:40px; height:40px;">
                                <i class="bi bi-collection-fill fs-5"></i>
                            </div>
                        </div>
                        <div>
                            <div class="display-6 fw-bold text-dark font-monospace mb-1"><?= $countAll ?></div>
                            <div class="text-muted small d-flex align-items-center gap-1" style="font-size:0.78rem;">
                                <i class="bi bi-check2-all text-gold"></i> Total published needs
                            </div>
                        </div>
                    </div>
                </a>
            </div>

            <!-- 2. Active Needs -->
            <div class="col-6 col-lg-3">
                <a href="<?= $baseUrl ?>organization/manage-needs.php?status=active" class="text-decoration-none">
                    <div class="stat-kpi-card p-3 p-md-4 rounded-4 bg-white border <?= ($statusFilter === 'active') ? 'active-filter-card' : '' ?> h-100 d-flex flex-column justify-content-between shadow-xs">
                        <div class="d-flex align-items-start justify-content-between mb-3">
                            <span class="stat-kpi-label text-uppercase fw-bold text-primary" style="font-size:0.72rem; letter-spacing:0.06em;">Active Needs</span>
                            <div class="stat-kpi-icon rounded-3 bg-primary-subtle text-primary d-flex align-items-center justify-content-center" style="width:40px; height:40px;">
                                <i class="bi bi-broadcast-pin fs-5"></i>
                            </div>
                        </div>
                        <div>
                            <div class="display-6 fw-bold text-primary font-monospace mb-1"><?= $countActive ?></div>
                            <div class="text-muted small d-flex align-items-center gap-1.5" style="font-size:0.78rem;">
                                <span class="badge bg-success-subtle text-success rounded-pill px-1.5 py-0.5" style="font-size:0.68rem;">LIVE</span>
                                <span>Open for pledges</span>
                            </div>
                        </div>
                    </div>
                </a>
            </div>

            <!-- 3. 100% Fulfilled -->
            <div class="col-6 col-lg-3">
                <a href="<?= $baseUrl ?>organization/manage-needs.php?status=completed" class="text-decoration-none">
                    <div class="stat-kpi-card p-3 p-md-4 rounded-4 bg-white border <?= ($statusFilter === 'completed') ? 'active-filter-card' : '' ?> h-100 d-flex flex-column justify-content-between shadow-xs">
                        <div class="d-flex align-items-start justify-content-between mb-3">
                            <span class="stat-kpi-label text-uppercase fw-bold text-success" style="font-size:0.72rem; letter-spacing:0.06em;">100% Fulfilled</span>
                            <div class="stat-kpi-icon rounded-3 bg-success-subtle text-success d-flex align-items-center justify-content-center" style="width:40px; height:40px;">
                                <i class="bi bi-trophy-fill fs-5"></i>
                            </div>
                        </div>
                        <div>
                            <div class="display-6 fw-bold text-success font-monospace mb-1"><?= $countCompleted ?></div>
                            <div class="text-muted small d-flex align-items-center gap-1" style="font-size:0.78rem;">
                                <i class="bi bi-check-circle-fill text-success"></i> Fully met community goals
                            </div>
                        </div>
                    </div>
                </a>
            </div>

            <!-- 4. Cancelled -->
            <div class="col-6 col-lg-3">
                <a href="<?= $baseUrl ?>organization/manage-needs.php?status=cancelled" class="text-decoration-none">
                    <div class="stat-kpi-card p-3 p-md-4 rounded-4 bg-white border <?= ($statusFilter === 'cancelled') ? 'active-filter-card' : '' ?> h-100 d-flex flex-column justify-content-between shadow-xs">
                        <div class="d-flex align-items-start justify-content-between mb-3">
                            <span class="stat-kpi-label text-uppercase fw-bold text-secondary" style="font-size:0.72rem; letter-spacing:0.06em;">Cancelled</span>
                            <div class="stat-kpi-icon rounded-3 bg-secondary-subtle text-secondary d-flex align-items-center justify-content-center" style="width:40px; height:40px;">
                                <i class="bi bi-archive-fill fs-5"></i>
                            </div>
                        </div>
                        <div>
                            <div class="display-6 fw-bold text-secondary font-monospace mb-1"><?= $countCancelled ?></div>
                            <div class="text-muted small d-flex align-items-center gap-1" style="font-size:0.78rem;">
                                <i class="bi bi-dash-circle text-secondary"></i> Closed / inactive
                            </div>
                        </div>
                    </div>
                </a>
            </div>
        </div>

        <!-- Filter Navigation Toolbar -->
        <div class="bg-white border rounded-4 p-2.5 p-md-3 mb-4 shadow-xs d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2.5">
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <span class="small fw-bold text-muted text-uppercase me-1 d-none d-sm-inline" style="font-size:0.7rem; letter-spacing:0.05em;">
                    <i class="bi bi-funnel me-1"></i>Filter:
                </span>
                <a href="<?= $baseUrl ?>organization/manage-needs.php?status=all" class="btn btn-sm <?= ($statusFilter === 'all') ? 'btn-navy shadow-sm' : 'btn-outline-custom' ?> rounded-pill px-3 py-1.5 fw-semibold" style="font-size:0.82rem;">
                    All <span class="badge <?= ($statusFilter === 'all') ? 'bg-white text-navy' : 'bg-light text-dark' ?> ms-1 rounded-pill" style="font-size:0.7rem;"><?= $countAll ?></span>
                </a>
                <a href="<?= $baseUrl ?>organization/manage-needs.php?status=active" class="btn btn-sm <?= ($statusFilter === 'active') ? 'btn-navy shadow-sm' : 'btn-outline-custom' ?> rounded-pill px-3 py-1.5 fw-semibold" style="font-size:0.82rem;">
                    <i class="bi bi-broadcast me-1 text-primary"></i>Active <span class="badge <?= ($statusFilter === 'active') ? 'bg-white text-navy' : 'bg-light text-dark' ?> ms-1 rounded-pill" style="font-size:0.7rem;"><?= $countActive ?></span>
                </a>
                <a href="<?= $baseUrl ?>organization/manage-needs.php?status=completed" class="btn btn-sm <?= ($statusFilter === 'completed') ? 'btn-navy shadow-sm' : 'btn-outline-custom' ?> rounded-pill px-3 py-1.5 fw-semibold" style="font-size:0.82rem;">
                    <i class="bi bi-check-circle-fill me-1 text-success"></i>Fulfilled <span class="badge <?= ($statusFilter === 'completed') ? 'bg-white text-navy' : 'bg-light text-dark' ?> ms-1 rounded-pill" style="font-size:0.7rem;"><?= $countCompleted ?></span>
                </a>
                <a href="<?= $baseUrl ?>organization/manage-needs.php?status=cancelled" class="btn btn-sm <?= ($statusFilter === 'cancelled') ? 'btn-navy shadow-sm' : 'btn-outline-custom' ?> rounded-pill px-3 py-1.5 fw-semibold" style="font-size:0.82rem;">
                    <i class="bi bi-x-circle me-1 text-danger"></i>Cancelled <span class="badge <?= ($statusFilter === 'cancelled') ? 'bg-white text-navy' : 'bg-light text-dark' ?> ms-1 rounded-pill" style="font-size:0.7rem;"><?= $countCancelled ?></span>
                </a>
            </div>
            <div class="small text-muted d-flex align-items-center gap-1.5">
                <span>Showing <strong class="text-dark"><?= count($myNeeds) ?></strong> of <?= $countAll ?> campaign(s)</span>
            </div>
        </div>

        <!-- Needs List Table Card -->
        <div class="card border rounded-4 overflow-hidden shadow-sm bg-white">
            <?php if (empty($myNeeds)): ?>
                <!-- Professional Empty State -->
                <div class="p-5 text-center my-4">
                    <div class="rounded-circle bg-parchment text-gold d-inline-flex align-items-center justify-content-center mb-3 shadow-xs" style="width:72px; height:72px;">
                        <i class="bi bi-card-checklist fs-2"></i>
                    </div>
                    <h4 class="h5 fw-bold text-dark mb-2">No Organization Needs Found</h4>
                    <p class="text-muted small mb-4 mx-auto" style="max-width: 440px;">
                        You currently do not have any campaigns under the "<strong><?= e(ucfirst($statusFilter)) ?></strong>" filter. Post a new need to invite donations from community members.
                    </p>
                    <?php if (($org['verification_status'] ?? '') === 'approved'): ?>
                        <a href="<?= $baseUrl ?>organization/post-need.php" class="btn btn-gold px-4 py-2.5 rounded-3 fw-bold shadow-sm d-inline-flex align-items-center gap-2">
                            <i class="bi bi-plus-circle-fill"></i> Post a New Need
                        </a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table custom-table mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th style="min-width: 280px; width: 34%;">Campaign & Details</th>
                                <th style="width: 14%;">Category</th>
                                <th style="width: 12%;">Urgency</th>
                                <th style="min-width: 220px; width: 24%;">Fulfillment Progress</th>
                                <th style="width: 10%;">Responses</th>
                                <th class="text-end text-nowrap" style="min-width: 170px; width: 16%;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($myNeeds as $nd): ?>
                                <?php 
                                    $urgBadge = 'badge-warning';
                                    if ($nd['urgency'] === 'Critical') $urgBadge = 'badge-urgent';
                                    elseif ($nd['urgency'] === 'Moderate') $urgBadge = 'badge-neutral';
                                    
                                    $totalNeeded = (int)$nd['quantity_needed'];
                                    $totalFulfilled = (int)$nd['quantity_fulfilled'];
                                    
                                    // Accurate completion check
                                    $isCompletedNeed = ($nd['status'] === 'fulfilled' || ($totalNeeded > 0 && $totalFulfilled >= $totalNeeded));
                                    
                                    if ($isCompletedNeed) {
                                        $progPct = 100;
                                        $remaining = 0;
                                    } else {
                                        $remaining = max(0, $totalNeeded - $totalFulfilled);
                                        $progPct = $totalNeeded > 0 ? min(100, round(($totalFulfilled / $totalNeeded) * 100)) : 0;
                                    }
                                ?>
                                <tr class="<?= $isCompletedNeed ? 'bg-light-subtle' : '' ?>">
                                    <!-- 1. Need Title & Metadata -->
                                    <td>
                                        <div class="fw-bold text-dark fs-6 mb-1"><?= e($nd['title']) ?></div>
                                        <div class="small text-muted d-flex flex-wrap align-items-center gap-2">
                                            <span class="d-inline-flex align-items-center"><i class="bi bi-geo-alt text-gold me-1"></i><?= e($nd['location'] ?: $nd['city']) ?></span>
                                            <span class="text-secondary">·</span>
                                            <span class="d-inline-flex align-items-center"><i class="bi bi-clock me-1"></i><?= timeAgo($nd['created_at']) ?></span>
                                            <span class="text-secondary">·</span>
                                            <span class="badge bg-light text-muted border px-1.5 py-0.5" style="font-size:0.68rem;">#<?= (int)$nd['id'] ?></span>
                                        </div>
                                    </td>

                                    <!-- 2. Category -->
                                    <td>
                                        <span class="badge bg-light-subtle text-dark border px-2.5 py-1.5 rounded-pill fw-semibold" style="font-size:0.75rem;">
                                            <?= e($nd['category_name']) ?>
                                        </span>
                                    </td>

                                    <!-- 3. Urgency -->
                                    <td>
                                        <span class="badge-custom <?= $urgBadge ?> px-2.5 py-1 rounded-pill" style="font-size:0.72rem;">
                                            <i class="bi bi-circle-fill me-1" style="font-size:0.5rem;"></i><?= e($nd['urgency']) ?>
                                        </span>
                                    </td>

                                    <!-- 4. Progress (Fulfilled / Needed) -->
                                    <td>
                                        <div class="d-flex justify-content-between align-items-center small mb-1" style="max-width: 220px;">
                                            <span class="fw-bold text-dark font-monospace fs-6"><?= $totalFulfilled ?> <span class="text-muted fw-normal" style="font-size:0.75rem;">/ <?= $totalNeeded ?> fulfilled</span></span>
                                            <span class="badge <?= $isCompletedNeed ? 'bg-success text-white' : 'bg-light text-dark border' ?> rounded-pill fw-bold" style="font-size:0.7rem;"><?= $progPct ?>%</span>
                                        </div>
                                        <div class="progress mb-1 rounded-pill bg-light border" style="height: 8px; max-width: 220px;">
                                            <div class="progress-bar <?= $isCompletedNeed ? 'bg-success' : 'bg-gold' ?>" role="progressbar" style="width: <?= $progPct ?>%;" aria-valuenow="<?= $progPct ?>" aria-valuemin="0" aria-valuemax="100"></div>
                                        </div>
                                        <div class="small" style="font-size:0.72rem;">
                                            <?php if ($isCompletedNeed): ?>
                                                <span class="text-success fw-semibold"><i class="bi bi-check-circle-fill me-0.5"></i> 100% Goal Completed</span>
                                            <?php else: ?>
                                                <span class="text-muted"><strong class="text-primary"><?= $remaining ?></strong> remaining needed</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>

                                    <!-- 5. Responses Count -->
                                    <td>
                                        <div class="d-inline-flex align-items-center gap-1.5 px-2.5 py-1 rounded-pill bg-light border">
                                            <i class="bi bi-people-fill text-gold"></i>
                                            <span class="fw-bold text-dark small"><?= (int)$nd['responses_count'] ?></span>
                                            <span class="text-muted" style="font-size:0.68rem;">offers</span>
                                        </div>
                                    </td>

                                    <!-- 6. Actions -->
                                    <td class="text-end text-nowrap">
                                        <div class="d-flex align-items-center justify-content-end gap-1.5 flex-nowrap">
                                            <?php if ($nd['status'] === 'active' && !$isCompletedNeed): ?>
                                                <a href="<?= $baseUrl ?>organization/manage-needs.php?matched_need_id=<?= (int)$nd['id'] ?>" class="btn btn-outline-primary btn-sm py-1 px-2.5 rounded-3 fw-medium" title="Find Semantic Matches">
                                                    <i class="bi bi-stars me-1"></i> Matches
                                                </a>
                                            <?php endif; ?>
                                            <!-- Cancel Button -->
                                            <?php if ($nd['status'] === 'active' && !$isCompletedNeed): ?>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure you want to cancel this need? It will be removed from the public Needs Board.');">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="cancel">
                                                    <input type="hidden" name="id" value="<?= $nd['id'] ?>">
                                                    <button type="submit" class="btn btn-outline-danger btn-sm py-1 px-2.5 rounded-3 fw-medium" title="Cancel this Need">
                                                        <i class="bi bi-x-circle me-1"></i> Cancel
                                                    </button>
                                                </form>
                                            <!-- Reopen Button -->
                                            <?php elseif ($nd['status'] === 'closed' && !$isCompletedNeed): ?>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Reopen this need on the public Needs Board?');">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="reopen">
                                                    <input type="hidden" name="id" value="<?= $nd['id'] ?>">
                                                    <button type="submit" class="btn btn-outline-success btn-sm py-1 px-2.5 rounded-3 fw-medium" title="Reopen Need">
                                                        <i class="bi bi-arrow-counterclockwise me-1"></i> Reopen
                                                    </button>
                                                </form>
                                            <!-- Fulfilled badge -->
                                            <?php elseif ($isCompletedNeed): ?>
                                                <span class="badge bg-success-subtle text-success border border-success border-opacity-25 px-2.5 py-1.5 rounded-pill" title="100% Fulfilled">
                                                    <i class="bi bi-check-circle-fill me-1"></i> Fulfilled
                                                </span>
                                            <?php endif; ?>

                                            <!-- Delete Button -->
                                            <?php if (!$isCompletedNeed): ?>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure you want to delete this need?');">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="id" value="<?= $nd['id'] ?>">
                                                    <button type="submit" class="btn btn-outline-custom btn-sm text-muted hover-danger py-1 px-2 rounded-3" title="Delete">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
