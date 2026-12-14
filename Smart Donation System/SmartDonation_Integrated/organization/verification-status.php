<?php
/**
 * Smart Donation - Organization Verification Status & Document Management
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
$org = getOrganizationRecord($userId, $pdo);
$orgId = $org['id'];

// Handle document upload
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['document'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed.');
    } else {
        $docName = sanitize($_POST['document_name'] ?? 'Verification Document');
        $upload = uploadFile($_FILES['document'], 'documents', ['pdf', 'png', 'jpg', 'jpeg']);

        if ($upload['success']) {
            $stmt = $pdo->prepare("
                INSERT INTO organization_documents (org_id, document_name, file_path, file_type, file_size, uploaded_at)
                VALUES (?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([$orgId, $docName, $upload['path'], $upload['type'], $upload['size']]);

            // If org was rejected, revert to pending upon new document submission
            if ($org['verification_status'] === 'rejected') {
                $pdo->prepare("UPDATE organizations SET verification_status = 'pending' WHERE id = ?")->execute([$orgId]);
            }

            // Notify admin
            $adminId = $pdo->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1")->fetchColumn();
            if ($adminId) {
                createNotification($pdo, (int)$adminId, 'New Verification Document Uploaded', "{$org['org_name']} uploaded \"{$docName}\" for review.", 'admin/verification.php', 'verification');
            }

            logActivity($pdo, $userId, 'Document Uploaded', "Uploaded verification document: {$docName}");
            setFlashMessage('success', 'Document uploaded successfully! Our administrative team will review it.');
            header("Location: " . $baseUrl . "organization/verification-status.php");
            exit;
        } else {
            setFlashMessage('danger', $upload['error']);
        }
    }
}

// Fetch uploaded documents
$stmtDocs = $pdo->prepare("SELECT * FROM organization_documents WHERE org_id = ? ORDER BY uploaded_at DESC");
$stmtDocs->execute([$orgId]);
$documents = $stmtDocs->fetchAll();

$pageTitle = 'Verification Status — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="mb-4">
            <div class="eyebrow mb-1"><span class="gold-rule"></span> TRUST & COMPLIANCE</div>
            <h1 class="display-6 fw-semibold mb-1">Organization Verification Status</h1>
            <p class="text-muted small">Every charity on SmartDonation must be officially verified to request donations and build donor trust.</p>
        </div>

        <?php displayAlerts(); ?>

        <div class="row g-4">
            <!-- Left: Current Status Banner & Criteria -->
            <div class="col-lg-7">
                <!-- Status Card -->
                <div class="custom-card p-4 p-md-5 mb-4">
                    <h3 class="h4 fw-semibold mb-3">Current Verification Status</h3>

                    <?php if ($org['verification_status'] === 'approved'): ?>
                        <div class="p-4 rounded-3 bg-success bg-opacity-10 border border-success border-opacity-25 mb-4">
                            <div class="d-flex align-items-center gap-3">
                                <i class="bi bi-patch-check-fill text-success fs-1"></i>
                                <div>
                                    <h4 class="h5 fw-bold text-success mb-1">Verified & Approved Organization</h4>
                                    <p class="small text-muted mb-0">
                                        Your organization is fully verified. You can publish needs, browse donations, and request any available items from donors.
                                    </p>
                                    <?php if (!empty($org['verified_at'])): ?>
                                        <div class="small text-muted mt-2">
                                            <strong>Verified on:</strong> <?= date('F j, Y', strtotime($org['verified_at'])) ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php elseif ($org['verification_status'] === 'pending'): ?>
                        <div class="p-4 rounded-3 bg-warning bg-opacity-10 border border-warning border-opacity-25 mb-4">
                            <div class="d-flex align-items-center gap-3">
                                <i class="bi bi-clock-history text-warning fs-1"></i>
                                <div>
                                    <h4 class="h5 fw-bold text-dark mb-1">Application Under Review</h4>
                                    <p class="small text-muted mb-0">
                                        Our administrative staff is currently examining your official registration documents. Verification typically takes 24–48 business hours.
                                    </p>
                                </div>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="p-4 rounded-3 bg-danger bg-opacity-10 border border-danger border-opacity-25 mb-4">
                            <div class="d-flex align-items-center gap-3">
                                <i class="bi bi-x-circle-fill text-danger fs-1"></i>
                                <div>
                                    <h4 class="h5 fw-bold text-danger mb-1">Verification Rejected</h4>
                                    <p class="small text-muted mb-0">
                                        <?= nl2br(e($org['verification_notes'] ?: 'Your submitted documentation did not satisfy official verification requirements. Please upload updated registration documents below.')) ?>
                                    </p>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <h5 class="fw-semibold mb-3">Verification Checklist</h5>
                    <ul class="list-unstyled d-flex flex-column gap-2.5 small text-muted">
                        <li class="d-flex align-items-center gap-2">
                            <i class="bi bi-check-circle-fill text-success"></i> Government NGO Registration Certificate
                        </li>
                        <li class="d-flex align-items-center gap-2">
                            <i class="bi bi-check-circle-fill text-success"></i> Ministry of Social Solidarity License or Equivalent
                        </li>
                        <li class="d-flex align-items-center gap-2">
                            <i class="bi bi-check-circle-fill text-success"></i> Official Board of Trustees Authorization
                        </li>
                        <li class="d-flex align-items-center gap-2">
                            <i class="bi bi-check-circle-fill text-success"></i> Operational Physical Address & Landline
                        </li>
                    </ul>
                </div>

                <!-- Upload Additional Document Card -->
                <div class="custom-card p-4 p-md-5">
                    <h4 class="h5 fw-semibold mb-3">Upload Supporting Document</h4>
                    <form method="POST" action="<?= $baseUrl ?>organization/verification-status.php" enctype="multipart/form-data">
                        <?= csrfField() ?>
                        <div class="mb-3">
                            <label class="form-label small fw-semibold text-muted">Document Description / Name *</label>
                            <input type="text" name="document_name" class="form-control form-control-custom" placeholder="e.g. 2026 Ministry Renewal Certificate" required>
                        </div>
                        <div class="mb-4">
                            <label class="form-label small fw-semibold text-muted">Select File (PDF, PNG, JPG - Max 5MB) *</label>
                            <input type="file" name="document" class="form-control form-control-custom" accept=".pdf,.png,.jpg,.jpeg" required>
                        </div>
                        <button type="submit" class="btn btn-navy px-4 py-2">
                            <i class="bi bi-upload me-1"></i> Upload Document
                        </button>
                    </form>
                </div>
            </div>

            <!-- Right: Uploaded Documents List -->
            <div class="col-lg-5">
                <div class="custom-card p-4 p-md-5">
                    <h4 class="h5 fw-semibold mb-3">Uploaded Documents (<?= count($documents) ?>)</h4>
                    <?php if (empty($documents)): ?>
                        <div class="text-center py-4 text-muted small">
                            <i class="bi bi-file-earmark-arrow-up fs-2 d-block mb-2 text-gold"></i>
                            No documents uploaded yet.
                        </div>
                    <?php else: ?>
                        <div class="d-flex flex-column gap-3">
                            <?php foreach ($documents as $doc): ?>
                                <div class="p-3 rounded-3 border bg-light d-flex align-items-center justify-content-between gap-3">
                                    <div class="d-flex align-items-center gap-2.5">
                                        <i class="bi bi-file-earmark-pdf fs-3 text-danger"></i>
                                        <div>
                                            <div class="fw-semibold text-dark small"><?= e($doc['document_name']) ?></div>
                                            <div class="text-muted small" style="font-size:0.75rem;">
                                                <?= round($doc['file_size'] / 1024) ?> KB · <?= timeAgo($doc['uploaded_at']) ?>
                                            </div>
                                        </div>
                                    </div>
                                    <a href="<?= $baseUrl . e($doc['file_path']) ?>" target="_blank" class="btn btn-sm btn-outline-custom">
                                        <i class="bi bi-eye"></i> View
                                    </a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
