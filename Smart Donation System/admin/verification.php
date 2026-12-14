<?php
/**
 * Smart Donation - Organization Identity Verification Portal (Admin)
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

// Check if reviewing a specific organization via URL parameter
$selectedOrgId = isset($_GET['org_id']) ? (int)$_GET['org_id'] : 0;
$singleOrgMode = false;
$singleOrg = null;

if ($selectedOrgId > 0) {
    // Validate organization ID using prepared statements
    $stmtSingle = $pdo->prepare("
        SELECT o.*, u.email, u.name AS user_name, u.phone AS user_phone, u.city AS user_city
        FROM organizations o
        JOIN users u ON o.user_id = u.id
        WHERE o.id = ?
    ");
    $stmtSingle->execute([$selectedOrgId]);
    $singleOrg = $stmtSingle->fetch();

    if ($singleOrg) {
        $singleOrgMode = true;
        $orgs = [$singleOrg];
    } else {
        setFlashMessage('warning', 'Organization with ID #' . $selectedOrgId . ' was not found. Showing general verification queue.');
    }
}

// Handle Verification Decisions (POST only, with CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed (CSRF).');
    } else {
        $orgId = (int)($_POST['org_id'] ?? 0);
        $action = $_POST['action'];
        $notes = sanitize($_POST['verification_notes'] ?? '');

        $stmtOrg = $pdo->prepare("SELECT * FROM organizations WHERE id = ?");
        $stmtOrg->execute([$orgId]);
        $targetOrg = $stmtOrg->fetch();

        if ($targetOrg) {
            try {
                $pdo->beginTransaction();

                if ($action === 'approve') {
                    $pdo->prepare("UPDATE organizations SET verification_status = 'approved', verified_at = NOW(), verification_notes = ? WHERE id = ?")
                        ->execute([$notes ?: 'Verified by Platform Administrator after document review.', $orgId]);

                    createNotification($pdo, $targetOrg['user_id'], 'Identity Verification Approved!', 'Your organization has been officially verified! You can now request items from donors.', 'organization/dashboard.php', 'verification');
                    logActivity($pdo, $adminId, 'Org Verified', "Approved verification for {$targetOrg['org_name']} (ID #{$orgId})");
                    setFlashMessage('success', "{$targetOrg['org_name']} has been approved and verified!");
                } elseif ($action === 'reject') {
                    $pdo->prepare("UPDATE organizations SET verification_status = 'rejected', verification_notes = ? WHERE id = ?")
                        ->execute([$notes ?: 'Submitted documents did not meet standard compliance requirements.', $orgId]);

                    createNotification($pdo, $targetOrg['user_id'], 'Verification Request Rejected', "Verification declined: {$notes}. You may re-upload documents in your dashboard.", 'organization/verification-status.php', 'verification');
                    logActivity($pdo, $adminId, 'Org Verification Rejected', "Rejected verification for {$targetOrg['org_name']} (ID #{$orgId})");
                    setFlashMessage('info', "{$targetOrg['org_name']} has been marked as rejected.");
                }

                $pdo->commit();
            } catch (Exception $e) {
                $pdo->rollBack();
                setFlashMessage('danger', 'Error updating verification: ' . $e->getMessage());
            }
        }

        $redirectUrl = $baseUrl . "admin/verification.php" . ($singleOrgMode ? "?org_id=" . $orgId : "");
        header("Location: " . $redirectUrl);
        exit;
    }
}

if (!$singleOrgMode) {
    // Normal verification queue
    $filterTab = sanitize($_GET['tab'] ?? 'pending');
    $whereStatus = 'pending';
    if ($filterTab === 'approved') $whereStatus = 'approved';
    elseif ($filterTab === 'rejected') $whereStatus = 'rejected';

    $stmt = $pdo->prepare("
        SELECT o.*, u.email, u.name AS user_name, u.phone AS user_phone, u.city AS user_city
        FROM organizations o
        JOIN users u ON o.user_id = u.id
        WHERE o.verification_status = ?
        ORDER BY o.created_at ASC
    ");
    $stmt->execute([$whereStatus]);
    $orgs = $stmt->fetchAll();
}

$pageTitle = $singleOrgMode 
    ? 'Review Documents: ' . e($singleOrg['org_name']) . ' — Admin Console' 
    : 'Organization Verification Queue — Admin Console — SmartDonation';

require_once __DIR__ . '/../includes/header.php';

// Calculate summary metrics for queue
$countPendingQueue = (int)$pdo->query("SELECT COUNT(*) FROM organizations WHERE verification_status = 'pending'")->fetchColumn();
$countApprovedQueue = (int)$pdo->query("SELECT COUNT(*) FROM organizations WHERE verification_status = 'approved'")->fetchColumn();
$countRejectedQueue = (int)$pdo->query("SELECT COUNT(*) FROM organizations WHERE verification_status = 'rejected'")->fetchColumn();
$countTotalOrgs = $countPendingQueue + $countApprovedQueue + $countRejectedQueue;
?>

<main class="flex-grow-1 py-5 bg-light-subtle">
    <div class="container-xl">
        <!-- Page Title & Header Actions -->
        <div class="mb-4">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                <div>
                    <?php if ($singleOrgMode): ?>
                        <div class="eyebrow mb-1"><span class="gold-rule"></span> DIRECT DOCUMENT AUDIT</div>
                        <h1 class="display-6 fw-bold mb-1 text-dark">Review Credentials: <?= e($singleOrg['org_name']) ?></h1>
                        <p class="text-muted small mb-0">Inspecting submitted verification credentials, compliance records, and official registration for organization #<?= $singleOrg['id'] ?>.</p>
                    <?php else: ?>
                        <div class="eyebrow mb-1"><span class="gold-rule"></span> VETTING & REGULATORY COMPLIANCE</div>
                        <h1 class="display-6 fw-bold mb-1 text-dark">Organization Verification Queue</h1>
                        <p class="text-muted small mb-0">Review submitted legal documentation, registration certificates, and approve non-profit organizations to participate on the platform.</p>
                    <?php endif; ?>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <a href="<?= $baseUrl ?>admin/organizations.php" class="btn btn-outline-custom btn-sm px-3 shadow-xs">
                        <i class="bi bi-arrow-left me-1"></i> Back to Organizations
                    </a>
                    <?php if ($singleOrgMode): ?>
                        <a href="<?= $baseUrl ?>admin/verification.php" class="btn btn-navy btn-sm px-3 shadow-xs">
                            <i class="bi bi-list-check me-1"></i> Full Verification Queue
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <?php if (!$singleOrgMode): ?>
            <!-- Verification KPI Summary Cards: Modern Equal-Height Cards -->
            <div class="row g-3 g-xl-4 mb-4">
                <div class="col-sm-6 col-lg-4">
                    <a href="<?= $baseUrl ?>admin/verification.php?tab=pending" class="text-decoration-none">
                        <div class="stat-kpi-card p-3.5 p-xl-4 rounded-4 bg-white border <?= ($filterTab === 'pending') ? 'active-filter-card' : '' ?> h-100 d-flex flex-column justify-content-between shadow-xs">
                            <div class="d-flex align-items-start justify-content-between mb-3">
                                <span class="stat-kpi-label text-uppercase fw-bold text-warning-emphasis" style="font-size:0.72rem; letter-spacing:0.06em;">Pending Verification</span>
                                <div class="stat-kpi-icon rounded-3 bg-warning-subtle text-warning-emphasis d-flex align-items-center justify-content-center" style="width:40px; height:40px;">
                                    <i class="bi bi-hourglass-split fs-5"></i>
                                </div>
                            </div>
                            <div>
                                <div class="display-6 fw-bold text-dark font-monospace mb-1"><?= $countPendingQueue ?></div>
                                <div class="text-muted small d-flex align-items-center gap-1" style="font-size:0.78rem;">
                                    <i class="bi bi-clock-history text-warning"></i> Awaiting administrative review
                                </div>
                            </div>
                        </div>
                    </a>
                </div>
                <div class="col-sm-6 col-lg-4">
                    <a href="<?= $baseUrl ?>admin/verification.php?tab=approved" class="text-decoration-none">
                        <div class="stat-kpi-card p-3.5 p-xl-4 rounded-4 bg-white border <?= ($filterTab === 'approved') ? 'active-filter-card' : '' ?> h-100 d-flex flex-column justify-content-between shadow-xs">
                            <div class="d-flex align-items-start justify-content-between mb-3">
                                <span class="stat-kpi-label text-uppercase fw-bold text-success" style="font-size:0.72rem; letter-spacing:0.06em;">Approved Non-Profits</span>
                                <div class="stat-kpi-icon rounded-3 bg-success-subtle text-success d-flex align-items-center justify-content-center" style="width:40px; height:40px;">
                                    <i class="bi bi-patch-check-fill fs-5"></i>
                                </div>
                            </div>
                            <div>
                                <div class="display-6 fw-bold text-success font-monospace mb-1"><?= $countApprovedQueue ?></div>
                                <div class="text-muted small d-flex align-items-center gap-1" style="font-size:0.78rem;">
                                    <i class="bi bi-check-circle-fill text-success"></i> Active verified charities
                                </div>
                            </div>
                        </div>
                    </a>
                </div>
                <div class="col-sm-6 col-lg-4">
                    <a href="<?= $baseUrl ?>admin/verification.php?tab=rejected" class="text-decoration-none">
                        <div class="stat-kpi-card p-3.5 p-xl-4 rounded-4 bg-white border <?= ($filterTab === 'rejected') ? 'active-filter-card' : '' ?> h-100 d-flex flex-column justify-content-between shadow-xs">
                            <div class="d-flex align-items-start justify-content-between mb-3">
                                <span class="stat-kpi-label text-uppercase fw-bold text-danger" style="font-size:0.72rem; letter-spacing:0.06em;">Declined Submissions</span>
                                <div class="stat-kpi-icon rounded-3 bg-danger-subtle text-danger d-flex align-items-center justify-content-center" style="width:40px; height:40px;">
                                    <i class="bi bi-x-circle-fill fs-5"></i>
                                </div>
                            </div>
                            <div>
                                <div class="display-6 fw-bold text-danger font-monospace mb-1"><?= $countRejectedQueue ?></div>
                                <div class="text-muted small d-flex align-items-center gap-1" style="font-size:0.78rem;">
                                    <i class="bi bi-shield-x text-danger"></i> Declined compliance records
                                </div>
                            </div>
                        </div>
                    </a>
                </div>
            </div>

            <!-- Queue Tabs Filter Bar -->
            <div class="d-flex flex-wrap gap-2 mb-4 align-items-center justify-content-between">
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <span class="small text-muted fw-semibold me-1"><i class="bi bi-funnel me-1"></i>Filter Queue:</span>
                    <a href="<?= $baseUrl ?>admin/verification.php?tab=pending" class="btn btn-sm <?= $filterTab === 'pending' ? 'btn-navy shadow-sm' : 'btn-outline-custom' ?> rounded-pill px-3">
                        <i class="bi bi-hourglass-split me-1 text-warning"></i>Pending Review (<?= $countPendingQueue ?>)
                    </a>
                    <a href="<?= $baseUrl ?>admin/verification.php?tab=approved" class="btn btn-sm <?= $filterTab === 'approved' ? 'btn-navy shadow-sm' : 'btn-outline-custom' ?> rounded-pill px-3">
                        <i class="bi bi-check-circle-fill me-1 text-success"></i>Approved (<?= $countApprovedQueue ?>)
                    </a>
                    <a href="<?= $baseUrl ?>admin/verification.php?tab=rejected" class="btn btn-sm <?= $filterTab === 'rejected' ? 'btn-navy shadow-sm' : 'btn-outline-custom' ?> rounded-pill px-3">
                        <i class="bi bi-x-circle me-1 text-danger"></i>Rejected (<?= $countRejectedQueue ?>)
                    </a>
                </div>
                <div class="small text-muted">
                    Showing <strong class="text-dark"><?= count($orgs) ?></strong> organization(s)
                </div>
            </div>
        <?php else: ?>
            <!-- Single Organization Banner -->
            <div class="alert alert-light border shadow-sm rounded-4 p-3.5 mb-4 d-flex flex-column flex-sm-row align-items-start align-items-sm-center justify-content-between gap-3">
                <div class="d-flex align-items-center gap-3">
                    <div class="p-2 rounded-circle bg-parchment text-gold">
                        <i class="bi bi-info-circle fs-5"></i>
                    </div>
                    <div>
                        <div class="fw-semibold text-dark">Focused Document Review Mode</div>
                        <span class="text-muted small">Displaying verification details for <strong><?= e($singleOrg['org_name']) ?></strong> (Registration No: <span class="font-monospace text-dark"><?= e($singleOrg['registration_number']) ?></span>).</span>
                    </div>
                </div>
                <a href="<?= $baseUrl ?>organization-details.php?id=<?= $singleOrg['id'] ?>" target="_blank" class="btn btn-outline-custom btn-sm text-nowrap">
                    <i class="bi bi-box-arrow-up-right me-1"></i> Public Profile
                </a>
            </div>
        <?php endif; ?>

        <!-- Verification Cards List -->
        <div class="d-flex flex-column gap-4">
            <?php if (empty($orgs)): ?>
                <div class="custom-card p-5 text-center text-muted shadow-sm border rounded-4 bg-white">
                    <div class="d-inline-flex p-3 rounded-circle bg-parchment text-gold mb-3">
                        <i class="bi bi-patch-check fs-1"></i>
                    </div>
                    <h5 class="fw-semibold text-dark">No organizations in this queue</h5>
                    <p class="small text-muted mb-0">All submitted applications under the "<strong><?= e(ucfirst($filterTab ?? 'pending')) ?></strong>" status have been reviewed.</p>
                </div>
            <?php else: ?>
                <?php foreach ($orgs as $item): ?>
                    <?php 
                        // Fetch documents strictly belonging to this organization's ID
                        $stmtDocs = $pdo->prepare("SELECT * FROM organization_documents WHERE org_id = ? ORDER BY uploaded_at DESC");
                        $stmtDocs->execute([$item['id']]);
                        $docs = $stmtDocs->fetchAll();
                    ?>
                    <div class="custom-card p-4 p-md-4.5 shadow-sm border rounded-4 bg-white">
                        <!-- Top Organization Header Row -->
                        <div class="d-flex flex-column flex-md-row justify-content-between align-items-start gap-3 mb-3.5">
                            <div class="d-flex align-items-start gap-3">
                                <div class="stat-icon-box bg-parchment text-gold rounded-3 p-2.5 flex-shrink-0 d-none d-sm-flex align-items-center justify-content-center" style="width:48px; height:48px;">
                                    <i class="bi bi-building fs-4"></i>
                                </div>
                                <div>
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                        <h3 class="h4 fw-bold text-dark mb-0 font-display"><?= e($item['org_name']) ?></h3>
                                        <?php if ($item['verification_status'] === 'approved'): ?>
                                            <span class="badge bg-success-subtle text-success border border-success border-opacity-25 px-2.5 py-1 rounded-pill fw-semibold" style="font-size:0.75rem;">
                                                <i class="bi bi-patch-check-fill me-1"></i>Approved & Verified
                                            </span>
                                        <?php elseif ($item['verification_status'] === 'rejected'): ?>
                                            <span class="badge bg-danger-subtle text-danger border border-danger border-opacity-25 px-2.5 py-1 rounded-pill fw-semibold" style="font-size:0.75rem;">
                                                <i class="bi bi-x-circle-fill me-1"></i>Rejected
                                            </span>
                                        <?php else: ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25 px-2.5 py-1 rounded-pill fw-semibold" style="font-size:0.75rem;">
                                                <i class="bi bi-hourglass-split me-1"></i>Pending Review
                                            </span>
                                        <?php endif; ?>
                                        <span class="badge bg-light text-dark border px-2 py-0.5 rounded-pill" style="font-size:0.7rem;">
                                            ID #<?= (int)$item['id'] ?>
                                        </span>
                                    </div>
                                    <div class="small text-muted d-flex flex-wrap align-items-center gap-2">
                                        <span><strong>Reg No:</strong> <span class="font-monospace text-dark fw-semibold"><?= e($item['registration_number']) ?></span></span>
                                        <span>·</span>
                                        <span><i class="bi bi-tag text-gold me-0.5"></i><?= e($item['causes']) ?></span>
                                        <span>·</span>
                                        <span><i class="bi bi-geo-alt me-0.5"></i><?= e($item['city']) ?></span>
                                        <span>·</span>
                                        <span><i class="bi bi-clock me-0.5"></i>Submitted <?= timeAgo($item['created_at']) ?></span>
                                    </div>
                                </div>
                            </div>

                            <!-- Decision Action Buttons -->
                            <div class="d-flex align-items-center gap-2 flex-shrink-0 ms-md-auto">
                                <a href="<?= $baseUrl ?>organization-details.php?id=<?= $item['id'] ?>" target="_blank" class="btn btn-outline-custom btn-sm py-1.5 px-2.5" title="View Public Profile">
                                    <i class="bi bi-eye text-gold"></i>
                                </a>
                                <?php if ($item['verification_status'] !== 'approved'): ?>
                                    <form method="POST" action="<?= $baseUrl ?>admin/verification.php<?= $singleOrgMode ? '?org_id=' . $item['id'] : '' ?>" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="org_id" value="<?= $item['id'] ?>">
                                        <input type="hidden" name="action" value="approve">
                                        <button type="submit" class="btn btn-gold btn-sm px-3 py-1.5 fw-semibold shadow-xs" onclick="return confirm('Approve verification for <?= htmlspecialchars($item['org_name'], ENT_QUOTES) ?>?');">
                                            <i class="bi bi-check-lg me-1"></i> Approve
                                        </button>
                                    </form>
                                <?php endif; ?>

                                <?php if ($item['verification_status'] !== 'rejected'): ?>
                                    <button type="button" class="btn btn-outline-danger btn-sm px-3 py-1.5" data-bs-toggle="modal" data-bs-target="#rejectModal<?= $item['id'] ?>">
                                        <i class="bi bi-x-circle me-1"></i> Reject
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Organization Information Grid -->
                        <div class="row g-2.5 p-3 bg-light rounded-3 border small mb-3.5">
                            <div class="col-sm-6 col-md-3">
                                <span class="text-muted d-block" style="font-size:0.75rem;">Contact Person:</span>
                                <strong class="text-dark"><?= e($item['contact_person'] ?: $item['user_name']) ?></strong>
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <span class="text-muted d-block" style="font-size:0.75rem;">Official Email:</span>
                                <a href="mailto:<?= e($item['email']) ?>" class="text-dark font-monospace text-decoration-none"><?= e($item['email']) ?></a>
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <span class="text-muted d-block" style="font-size:0.75rem;">Phone / Hotline:</span>
                                <strong class="text-dark"><?= e($item['phone'] ?: $item['user_phone'] ?: 'N/A') ?></strong>
                            </div>
                            <div class="col-sm-6 col-md-3">
                                <span class="text-muted d-block" style="font-size:0.75rem;">Website:</span>
                                <?php if (!empty($item['website'])): ?>
                                    <a href="<?= e($item['website']) ?>" target="_blank" class="text-primary text-decoration-none text-truncate d-block">
                                        <i class="bi bi-globe me-0.5"></i> <?= e($item['website']) ?>
                                    </a>
                                <?php else: ?>
                                    <span class="text-muted">Not specified</span>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($item['address'])): ?>
                                <div class="col-12 mt-1 pt-1.5 border-top">
                                    <span class="text-muted me-1">Office Address:</span> 
                                    <span class="text-dark fw-medium"><?= e($item['address']) ?></span>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if (!empty($item['description'])): ?>
                            <div class="small text-muted mb-3.5 p-3 rounded-3 bg-white border">
                                <strong class="text-dark d-block mb-1"><i class="bi bi-card-text text-gold me-1"></i> Organization Mission & Profile:</strong>
                                <?= nl2br(e($item['description'])) ?>
                            </div>
                        <?php endif; ?>

                        <!-- Uploaded Legal & Compliance Documents -->
                        <div class="p-3.5 rounded-3 bg-light border">
                            <div class="d-flex justify-content-between align-items-center mb-2.5">
                                <div class="fw-semibold small text-navy">
                                    <i class="bi bi-paperclip me-1 text-gold"></i> Verification Documents & Proof of Non-Profit Status (<?= count($docs) ?>)
                                </div>
                                <span class="text-muted small" style="font-size:0.75rem;">Click inspect to view in new tab</span>
                            </div>

                            <?php if (empty($docs)): ?>
                                <div class="p-3 bg-white rounded-3 border text-center text-muted small">
                                    <i class="bi bi-file-earmark-x fs-3 d-block mb-1 text-muted"></i>
                                    No official documents uploaded yet for this organization.
                                </div>
                            <?php else: ?>
                                <div class="row g-2.5">
                                    <?php foreach ($docs as $d): ?>
                                        <?php
                                            $isPdf = stripos($d['file_type'] ?? '', 'pdf') !== false || stripos($d['file_path'], '.pdf') !== false;
                                            $iconClass = $isPdf ? 'bi-file-earmark-pdf-fill text-danger' : 'bi-file-earmark-image-fill text-primary';
                                            $fileSizeKb = round(($d['file_size'] ?? 0) / 1024, 1);
                                        ?>
                                        <div class="col-md-6 col-lg-4">
                                            <div class="p-2.5 bg-white border rounded-3 d-flex align-items-center justify-content-between shadow-2xs">
                                                <div class="d-flex align-items-center gap-2 overflow-hidden me-2">
                                                    <i class="bi <?= $iconClass ?> fs-4 flex-shrink-0"></i>
                                                    <div class="text-truncate">
                                                        <div class="fw-semibold text-dark small text-truncate" title="<?= e($d['document_name']) ?>">
                                                            <?= e($d['document_name']) ?>
                                                        </div>
                                                        <div class="text-muted" style="font-size:0.7rem;">
                                                            <?= $fileSizeKb > 0 ? "{$fileSizeKb} KB · " : '' ?><?= date('M j, Y', strtotime($d['uploaded_at'])) ?>
                                                        </div>
                                                    </div>
                                                </div>
                                                <a href="<?= $baseUrl . e($d['file_path']) ?>" target="_blank" class="btn btn-sm btn-outline-custom flex-shrink-0 py-1 px-2.5 text-nowrap" title="Open and Inspect Document">
                                                    <i class="bi bi-box-arrow-up-right me-1"></i> Inspect
                                                </a>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if (!empty($item['verification_notes'])): ?>
                            <div class="small text-muted mt-3 p-3 rounded-3 bg-white border border-warning border-opacity-50">
                                <strong class="text-dark"><i class="bi bi-sticky-fill text-warning me-1"></i> Administrator Verification Notes:</strong> 
                                <?= e($item['verification_notes']) ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Reject Modal -->
                    <div class="modal fade" id="rejectModal<?= $item['id'] ?>" tabindex="-1">
                        <div class="modal-dialog modal-dialog-centered">
                            <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
                                <div class="modal-header border-bottom bg-parchment py-3 px-4">
                                    <div class="d-flex align-items-center gap-2">
                                        <i class="bi bi-x-octagon-fill text-danger fs-5"></i>
                                        <h5 class="modal-title font-display fw-bold text-danger mb-0">Reject Organization Application</h5>
                                    </div>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                </div>
                                <form method="POST" action="<?= $baseUrl ?>admin/verification.php<?= $singleOrgMode ? '?org_id=' . $item['id'] : '' ?>">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="org_id" value="<?= $item['id'] ?>">
                                    <input type="hidden" name="action" value="reject">
                                    <div class="modal-body p-4 text-start">
                                        <p class="small text-muted mb-3">
                                            Please provide detailed feedback explaining why <strong><?= e($item['org_name']) ?></strong> cannot be approved at this time. This explanation will be displayed to the organization on their dashboard.
                                        </p>
                                        <label class="form-label small fw-semibold text-muted">Feedback / Rejection Reason <span class="text-danger">*</span></label>
                                        <textarea name="verification_notes" class="form-control form-control-custom" rows="3" placeholder="Explain missing licenses, illegible certificates, or non-compliance..." required></textarea>
                                    </div>
                                    <div class="modal-footer border-top p-3 bg-light d-flex justify-content-between">
                                        <button type="button" class="btn btn-outline-custom btn-sm px-3" data-bs-dismiss="modal">Cancel</button>
                                        <button type="submit" class="btn btn-danger btn-sm px-4">Confirm Rejection</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
