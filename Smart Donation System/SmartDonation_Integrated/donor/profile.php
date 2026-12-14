<?php
/**
 * Smart Donation - Donor Profile Page
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireDonor();

$user = currentUser();
$donorId = (int)$user['id'];
$baseUrl = getBaseUrl();

// Always fetch fresh, authenticated donor record
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$donorId]);
$donor = $stmt->fetch();

if (!$donor) {
    setFlashMessage('danger', 'User account not found.');
    header("Location: " . $baseUrl . "login.php");
    exit;
}

$stmtDon = $pdo->prepare("SELECT COUNT(*) FROM donations WHERE donor_id = ? AND status != 'cancelled'");
$stmtDon->execute([$donorId]);
$totalDonated = (int)$stmtDon->fetchColumn();

$stmtDel = $pdo->prepare("SELECT COUNT(*) FROM donation_requests WHERE donor_id = ? AND status = 'delivered'");
$stmtDel->execute([$donorId]);
$deliveredCount = (int)$stmtDel->fetchColumn();

$pageTitle = 'Donor Profile — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="mb-4">
            <div class="eyebrow mb-1"><span class="gold-rule"></span> USER PROFILE</div>
            <h1 class="display-6 fw-semibold mb-0">Donor Profile</h1>
        </div>

        <?php displayAlerts(); ?>

        <div class="row g-4">
            <div class="col-lg-4">
                <div class="custom-card p-4 text-center">
                    <img src="<?= getAvatarUrl($donor['avatar'] ?? null) ?>" alt="Donor avatar" class="rounded-circle border mb-3 object-fit-cover" width="100" height="100">
                    <h3 class="h4 fw-semibold mb-1"><?= e($donor['name']) ?></h3>
                    <div class="badge-custom badge-gold mb-3"><?= ucfirst(e($donor['role'])) ?></div>
                    
                    <div class="d-flex justify-content-center align-items-center gap-1 text-gold mb-3">
                        <i class="bi bi-star-fill"></i>
                        <span class="fw-bold text-dark fs-5"><?= number_format($donor['rating'] ?? 5.0, 1) ?></span>
                        <span class="text-muted small">/ 5.0 Rating</span>
                    </div>

                    <a href="<?= $baseUrl ?>donor/edit-profile.php" class="btn btn-outline-custom btn-sm w-100">
                        <i class="bi bi-pencil me-1"></i> Edit Profile
                    </a>
                </div>
            </div>

            <div class="col-lg-8">
                <div class="custom-card p-4 p-md-5">
                    <h4 class="h5 fw-semibold mb-4">Account Information</h4>
                    <div class="row g-4 mb-4">
                        <div class="col-sm-6">
                            <label class="text-muted small">Full Name</label>
                            <div class="fw-semibold"><?= e($donor['name']) ?></div>
                        </div>
                        <div class="col-sm-6">
                            <label class="text-muted small">Email Address</label>
                            <div class="fw-semibold"><?= e($donor['email']) ?></div>
                        </div>
                        <div class="col-sm-6">
                            <label class="text-muted small">Account Role</label>
                            <div class="fw-semibold"><?= ucfirst(e($donor['role'])) ?></div>
                        </div>
                        <div class="col-sm-6">
                            <label class="text-muted small">Member Since</label>
                            <div class="fw-semibold"><?= formatDate($donor['created_at']) ?></div>
                        </div>
                        <div class="col-sm-6">
                            <label class="text-muted small">Phone Number</label>
                            <div class="fw-semibold"><?= e($donor['phone'] ?: 'Not provided') ?></div>
                        </div>
                        <div class="col-sm-6">
                            <label class="text-muted small">City / Location</label>
                            <div class="fw-semibold"><?= e($donor['city'] ?: 'Not provided') ?></div>
                        </div>
                        <div class="col-sm-12">
                            <label class="text-muted small">Pickup Address</label>
                            <div class="fw-semibold"><?= e($donor['address'] ?: 'Not provided') ?></div>
                        </div>
                    </div>

                    <hr class="my-4 border-light">

                    <h4 class="h5 fw-semibold mb-3">Impact & Badges</h4>
                    <div class="row g-3">
                        <div class="col-sm-6">
                            <div class="p-3 rounded-3 bg-parchment d-flex align-items-center gap-3">
                                <i class="bi bi-box-seam fs-2 text-gold"></i>
                                <div>
                                    <div class="fs-4 fw-bold font-display"><?= $totalDonated ?></div>
                                    <div class="small text-muted">Total Items Listed</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-sm-6">
                            <div class="p-3 rounded-3 bg-parchment d-flex align-items-center gap-3">
                                <i class="bi bi-heart fs-2 text-gold"></i>
                                <div>
                                    <div class="fs-4 fw-bold font-display"><?= $deliveredCount ?></div>
                                    <div class="small text-muted">Items Delivered</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
