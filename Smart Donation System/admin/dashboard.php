<?php
/**
 * Smart Donation - Admin Console / Platform Oversight
 * Faithfully reproducing screenshot WhatsApp Image 2026-11-15 at 6.59.32 PM.jpeg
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

// Handle Quick Verification Queue Actions (Approve / Reject)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed.');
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
                        ->execute([$notes ?: 'Approved by Platform Administrator.', $orgId]);

                    createNotification($pdo, $targetOrg['user_id'], 'Account Verified & Approved!', 'Congratulations! Your organization has been verified. You can now request items from donors.', 'organization/dashboard.php', 'verification');
                    logActivity($pdo, $adminId, 'Org Approved', "Approved organization verification for {$targetOrg['org_name']}");
                    setFlashMessage('success', "{$targetOrg['org_name']} has been approved and verified!");
                } elseif ($action === 'reject') {
                    $pdo->prepare("UPDATE organizations SET verification_status = 'rejected', verification_notes = ? WHERE id = ?")
                        ->execute([$notes ?: 'Document validation incomplete. Please re-upload verified license.', $orgId]);

                    createNotification($pdo, $targetOrg['user_id'], 'Verification Update', 'Your verification request could not be approved. Please review administrator notes in your dashboard.', 'organization/verification-status.php', 'verification');
                    logActivity($pdo, $adminId, 'Org Rejected', "Rejected organization verification for {$targetOrg['org_name']}");
                    setFlashMessage('info', "{$targetOrg['org_name']} verification request was rejected.");
                }

                $pdo->commit();
            } catch (Exception $e) {
                $pdo->rollBack();
                setFlashMessage('danger', 'Error updating verification: ' . $e->getMessage());
            }
        }
        header("Location: " . $baseUrl . "admin/dashboard.php");
        exit;
    }
}

// Fetch Metrics for stat cards - dynamically calculated from actual database records
$pendingVerificationsCount = (int)$pdo->query("SELECT COUNT(*) FROM organizations WHERE verification_status = 'pending'")->fetchColumn();
$verifiedOrgsCount = (int)$pdo->query("SELECT COUNT(*) FROM organizations WHERE verification_status = 'approved'")->fetchColumn();
$totalUsersCount = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

// Fetch Verification Queue
$stmtQueue = $pdo->query("
    SELECT o.*, 
           (SELECT COUNT(*) FROM organization_documents WHERE org_id = o.id) AS documents_count
    FROM organizations o
    WHERE o.verification_status = 'pending'
    ORDER BY o.created_at ASC
");
$verificationQueue = $stmtQueue->fetchAll();

// Fetch Recent Users Table - retrieve users from database with correct role, status, and no duplicates
$recentUsers = $pdo->query("
    SELECT u.*,
           CASE 
               WHEN u.role = 'donor' THEN (SELECT COUNT(*) FROM donations WHERE donor_id = u.id)
               WHEN u.role = 'organization' THEN (SELECT COUNT(*) FROM organization_needs WHERE org_id = (SELECT id FROM organizations WHERE user_id = u.id))
               ELSE 0
           END AS activity_count,
           o.verification_status AS org_verified
    FROM users u
    LEFT JOIN organizations o ON u.id = o.user_id
    GROUP BY u.id
    ORDER BY u.created_at DESC
    LIMIT 6
")->fetchAll();

$pageTitle = 'Platform Oversight — Admin Console — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <!-- Dashboard Top Header (Exact screenshot WhatsApp Image 2026-11-15 at 6.59.32 PM.jpeg) -->
        <div class="mb-4">
            <div class="eyebrow mb-2">
                <span class="gold-rule"></span> ADMIN CONSOLE
            </div>
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <h1 class="display-5 fw-semibold mb-0">Platform oversight</h1>
                        <i class="bi bi-shield-check text-gold fs-4" title="Administrator Console"></i>
                    </div>
                    <p class="text-muted small mb-0">Verify organizations before they can request donations from the community.</p>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a href="<?= $baseUrl ?>admin/verification.php" class="btn btn-navy px-3 py-2 small">
                        <i class="bi bi-patch-check me-1"></i> Verification Queue
                    </a>
                    <a href="<?= $baseUrl ?>admin/reports.php" class="btn btn-outline-custom px-3 py-2 small">
                        <i class="bi bi-graph-up me-1"></i> Analytics
                    </a>
                </div>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <!-- Metric Stat Cards -->
        <div class="row g-3 g-lg-4 mb-5">
            <div class="col-12 col-sm-4">
                <a href="<?= $baseUrl ?>admin/verification.php?tab=pending" class="text-decoration-none">
                    <div class="metric-card hover-lift">
                        <div class="metric-icon"><i class="bi bi-file-earmark-text"></i></div>
                        <div>
                            <div class="metric-value"><?= number_format($pendingVerificationsCount) ?></div>
                            <div class="metric-label">Pending verifications</div>
                        </div>
                    </div>
                </a>
            </div>

            <div class="col-12 col-sm-4">
                <a href="<?= $baseUrl ?>admin/organizations.php?status=approved" class="text-decoration-none">
                    <div class="metric-card hover-lift">
                        <div class="metric-icon"><i class="bi bi-building"></i></div>
                        <div>
                            <div class="metric-value"><?= number_format($verifiedOrgsCount) ?></div>
                            <div class="metric-label">Verified organizations</div>
                        </div>
                    </div>
                </a>
            </div>

            <div class="col-12 col-sm-4">
                <a href="<?= $baseUrl ?>admin/users.php" class="text-decoration-none">
                    <div class="metric-card hover-lift">
                        <div class="metric-icon"><i class="bi bi-people"></i></div>
                        <div>
                            <div class="metric-value"><?= number_format($totalUsersCount) ?></div>
                            <div class="metric-label">Total users</div>
                        </div>
                    </div>
                </a>
            </div>
        </div>

        <!-- Section 1: Verification Queue (Exact screenshot) -->
        <div class="mb-5">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h4 fw-semibold mb-0">Verification queue</h2>
                <a href="<?= $baseUrl ?>admin/verification.php" class="small text-muted text-decoration-none hover-gold">
                    View full queue (<?= count($verificationQueue) ?>) →
                </a>
            </div>

            <div class="d-flex flex-column gap-3">
                <?php if (empty($verificationQueue)): ?>
                    <div class="custom-card p-4 text-center text-muted small">
                        <i class="bi bi-patch-check fs-2 d-block mb-2 text-gold"></i>
                        No organizations currently pending review.
                    </div>
                <?php else: ?>
                    <?php foreach ($verificationQueue as $q): ?>
                        <div class="custom-card p-3 p-md-4">
                            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                                <div>
                                    <h3 class="h5 fw-semibold mb-1"><?= e($q['org_name']) ?></h3>
                                    <div class="small text-muted">
                                        <?= e($q['registration_number']) ?> · <?= e($q['causes']) ?> · <?= e($q['city']) ?> · Submitted <?= timeAgo($q['created_at']) ?> · <?= e($q['documents_count']) ?> document<?= $q['documents_count'] > 1 ? 's' : '' ?>
                                    </div>
                                </div>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="badge-custom badge-warning me-2" style="font-size:0.75rem;">Under review</span>
                                    <form method="POST" action="<?= $baseUrl ?>admin/dashboard.php" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="org_id" value="<?= $q['id'] ?>">
                                        <input type="hidden" name="action" value="approve">
                                        <button type="submit" class="btn btn-gold btn-sm px-3 py-1.5" style="font-size:0.8rem;">
                                            <i class="bi bi-check2 me-1"></i> Approve
                                        </button>
                                    </form>
                                    <button type="button" class="btn btn-outline-custom btn-sm px-3 py-1.5 text-danger" style="font-size:0.8rem;" data-bs-toggle="modal" data-bs-target="#rejectModal<?= $q['id'] ?>">
                                        <i class="bi bi-x-circle me-1"></i> Reject
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Reject Modal for Note Input -->
                        <div class="modal fade" id="rejectModal<?= $q['id'] ?>" tabindex="-1">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content border-0 shadow-lg rounded-4">
                                    <div class="modal-header border-bottom bg-parchment">
                                        <h5 class="modal-title font-display fw-semibold">Reject Organization Verification</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <form method="POST" action="<?= $baseUrl ?>admin/dashboard.php">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="org_id" value="<?= $q['id'] ?>">
                                        <input type="hidden" name="action" value="reject">
                                        <div class="modal-body p-4">
                                            <p class="small text-muted mb-3">Provide feedback to <strong><?= e($q['org_name']) ?></strong> explaining what documentation was missing or rejected:</p>
                                            <textarea name="verification_notes" class="form-control form-control-custom" rows="3" placeholder="e.g. Tax exemption document unreadable or expired. Please upload official certificate." required></textarea>
                                        </div>
                                        <div class="modal-footer border-top p-3 bg-light">
                                            <button type="button" class="btn btn-outline-custom btn-sm" data-bs-dismiss="modal">Cancel</button>
                                            <button type="submit" class="btn btn-danger btn-sm px-3">Confirm Rejection</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Section 2: Recent users (Exact screenshot) -->
        <div>
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h4 fw-semibold mb-0">Recent Users <span class="badge bg-light text-navy border ms-2 fs-6 fw-normal"><?= number_format($totalUsersCount) ?> Total</span></h2>
                <a href="<?= $baseUrl ?>admin/users.php" class="small text-muted text-decoration-none hover-gold">
                    Manage all users (<?= number_format($totalUsersCount) ?>) →
                </a>
            </div>

            <div class="custom-card overflow-hidden">
                <div class="table-responsive">
                    <table class="table custom-table mb-0">
                        <thead>
                            <tr>
                                <th>USER</th>
                                <th>ROLE</th>
                                <th>LISTINGS / NEEDS</th>
                                <th>JOINED</th>
                                <th>ACCOUNT STATUS</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($recentUsers)): ?>
                                <tr>
                                    <td colspan="5" class="text-center py-4 text-muted">No users found in database.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($recentUsers as $usr): ?>
                                    <tr>
                                        <td>
                                            <div class="fw-semibold text-dark"><?= e($usr['name']) ?></div>
                                            <div class="small text-muted"><?= e($usr['email']) ?></div>
                                        </td>
                                        <td>
                                            <?php if ($usr['role'] === 'admin'): ?>
                                                <span class="badge-custom badge-navy"><i class="bi bi-shield-check me-1"></i>Admin</span>
                                            <?php elseif ($usr['role'] === 'organization'): ?>
                                                <span class="badge-custom badge-gold"><i class="bi bi-building me-1"></i>Organization</span>
                                            <?php else: ?>
                                                <span class="badge-custom badge-neutral"><i class="bi bi-person me-1"></i>Donor</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($usr['role'] === 'admin'): ?>
                                                <span class="text-muted">—</span>
                                            <?php else: ?>
                                                <?= e($usr['activity_count']) ?>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?= date('M j, Y', strtotime($usr['created_at'])) ?>
                                        </td>
                                        <td>
                                            <?php if ($usr['status'] === 'suspended'): ?>
                                                <span class="badge-custom badge-urgent"><i class="bi bi-slash-circle me-1"></i>Suspended</span>
                                            <?php else: ?>
                                                <span class="badge-custom badge-success"><i class="bi bi-check-circle me-1"></i>Active</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
