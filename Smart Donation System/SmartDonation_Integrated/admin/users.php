<?php
/**
 * Smart Donation - Admin Manage Users
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireAdmin();

$user = currentUser();
$adminId = (int)$user['id'];
$baseUrl = getBaseUrl();

// Handle User Actions (POST only, with CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed (CSRF). Action aborted.');
        header("Location: " . $baseUrl . "admin/users.php");
        exit;
    }
    $targetId = (int)($_POST['id'] ?? 0);
    $action = $_POST['action'];

    // Prevent modifying self
    if ($targetId === $adminId) {
        setFlashMessage('danger', 'Security rule: You cannot modify your own administrative account.');
        header("Location: " . $baseUrl . "admin/users.php");
        exit;
    }

    $stmtTarget = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmtTarget->execute([$targetId]);
    $targetUser = $stmtTarget->fetch();

    if (!$targetUser) {
        setFlashMessage('danger', 'User account not found.');
        header("Location: " . $baseUrl . "admin/users.php");
        exit;
    }

    if ($action === 'suspend' || $action === 'activate') {
        $newStatus = ($action === 'suspend') ? 'suspended' : 'active';
        $pdo->prepare("UPDATE users SET status = ?, updated_at = NOW() WHERE id = ?")->execute([$newStatus, $targetId]);
        logActivity($pdo, $adminId, 'User Status Changed', "Set status of user #{$targetId} ({$targetUser['name']}) to {$newStatus}");
        setFlashMessage('success', "User #{$targetId} ({$targetUser['name']}) has been marked as {$newStatus}.");
    } elseif ($action === 'change_role') {
        // Prevent modifying another admin's role
        if ($targetUser['role'] === 'admin') {
            setFlashMessage('danger', 'Security violation: Administrator roles cannot be changed.');
            header("Location: " . $baseUrl . "admin/users.php");
            exit;
        }

        $newRole = sanitize($_POST['new_role'] ?? '');
        if (!in_array($newRole, ['donor', 'organization'])) {
            setFlashMessage('danger', 'Invalid role selected. Allowed target roles are Donor and Organization.');
        } elseif ($newRole === $targetUser['role']) {
            setFlashMessage('info', "User {$targetUser['name']} already has the {$newRole} role.");
        } else {
            try {
                $pdo->beginTransaction();

                $oldRole = $targetUser['role'];

                // Update users table role
                $stmtUpUser = $pdo->prepare("UPDATE users SET role = ?, updated_at = NOW() WHERE id = ?");
                $stmtUpUser->execute([$newRole, $targetId]);

                if ($newRole === 'organization') {
                    // Check if organization profile already exists for this user
                    $stmtCheckOrg = $pdo->prepare("SELECT id FROM organizations WHERE user_id = ?");
                    $stmtCheckOrg->execute([$targetId]);
                    $existingOrg = $stmtCheckOrg->fetch();

                    $orgName = sanitize($_POST['org_name'] ?? ($targetUser['name'] . ' Organization'));
                    $regNumber = sanitize($_POST['registration_number'] ?? ('NGO-' . date('Y') . '-' . rand(1000, 9999)));
                    $causes = sanitize($_POST['causes'] ?? 'Community Welfare');
                    $city = sanitize($_POST['city'] ?? ($targetUser['city'] ?: 'Cairo'));
                    $phone = sanitize($_POST['phone'] ?? ($targetUser['phone'] ?: ''));

                    if ($existingOrg) {
                        // Existing organization record: reset verification status to pending and preserve history
                        $stmtUpOrg = $pdo->prepare("
                            UPDATE organizations 
                            SET verification_status = 'pending', updated_at = NOW()
                            WHERE id = ?
                        ");
                        $stmtUpOrg->execute([$existingOrg['id']]);
                    } else {
                        // Create new organization profile with pending verification
                        $stmtInsOrg = $pdo->prepare("
                            INSERT INTO organizations (user_id, org_name, registration_number, causes, city, contact_person, phone, verification_status, created_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', NOW())
                        ");
                        $stmtInsOrg->execute([$targetId, $orgName, $regNumber, $causes, $city, $targetUser['name'], $phone]);
                    }

                    createNotification(
                        $pdo,
                        $targetId,
                        'Account Role Changed to Organization',
                        'Your account role was changed to Organization by an administrator. Your profile is pending verification before you can request items.',
                        'organization/verification-status.php',
                        'system'
                    );
                } else {
                    // Changing from Organization to Donor:
                    // Safely update user role and preserve existing organization records, documents, needs, and requests
                    createNotification(
                        $pdo,
                        $targetId,
                        'Account Role Changed to Donor',
                        'Your account role has been updated to Individual Donor. Your previous organization history has been preserved.',
                        'donor/dashboard.php',
                        'system'
                    );
                }

                // Record role change in activity logs (Requirement 6, item 8)
                logActivity(
                    $pdo,
                    $adminId,
                    'User Role Changed',
                    "Changed role for user #{$targetId} ({$targetUser['name']}) from {$oldRole} to {$newRole}"
                );

                $pdo->commit();
                setFlashMessage('success', "Role for {$targetUser['name']} successfully changed from " . ucfirst($oldRole) . " to " . ucfirst($newRole) . ".");
            } catch (Exception $e) {
                $pdo->rollBack();
                setFlashMessage('danger', 'Error updating user role: ' . $e->getMessage());
            }
        }
    }

    header("Location: " . $baseUrl . "admin/users.php");
    exit;
}

// Total users in database
$totalUsersCount = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

// Filters
$search = sanitize($_GET['q'] ?? '');
$roleFilter = sanitize($_GET['role'] ?? '');
$statusFilter = sanitize($_GET['status'] ?? '');

$where = ["1=1"];
$params = [];

if (!empty($search)) {
    $where[] = "(name LIKE ? OR email LIKE ? OR city LIKE ? OR phone LIKE ?)";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
}

if (!empty($roleFilter) && in_array($roleFilter, ['donor', 'organization', 'admin'])) {
    $where[] = "role = ?";
    $params[] = $roleFilter;
}

if (!empty($statusFilter) && in_array($statusFilter, ['active', 'suspended'])) {
    $where[] = "status = ?";
    $params[] = $statusFilter;
}

$whereClause = implode(' AND ', $where);

// Count filtered records for pagination
$stmtCount = $pdo->prepare("SELECT COUNT(*) FROM users WHERE {$whereClause}");
$stmtCount->execute($params);
$totalFiltered = (int)$stmtCount->fetchColumn();

// Pagination
$perPage = 10;
$page = max(1, (int)($_GET['page'] ?? 1));
$totalPages = max(1, (int)ceil($totalFiltered / $perPage));
if ($page > $totalPages && $totalFiltered > 0) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$stmt = $pdo->prepare("SELECT * FROM users WHERE {$whereClause} ORDER BY created_at DESC LIMIT {$perPage} OFFSET {$offset}");
$stmt->execute($params);
$usersList = $stmt->fetchAll();

$pageTitle = 'Manage Users — Admin Console — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
            <div>
                <div class="eyebrow mb-1"><span class="gold-rule"></span> PLATFORM MEMBERS</div>
                <h1 class="display-6 fw-semibold mb-0">
                    Manage All Users
                    <span class="badge bg-light text-navy border ms-2 fs-6 fw-normal"><?= number_format($totalUsersCount) ?> Total</span>
                </h1>
                <p class="text-muted small mb-0 mt-1">Showing <?= count($usersList) ?> of <?= number_format($totalFiltered) ?> matching users (<?= number_format($totalUsersCount) ?> total in database)</p>
            </div>
            <div class="d-flex gap-2">
                <a href="<?= $baseUrl ?>admin/donors.php" class="btn btn-outline-custom btn-sm">Donors Only</a>
                <a href="<?= $baseUrl ?>admin/organizations.php" class="btn btn-outline-custom btn-sm">Organizations Only</a>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <!-- Search & Filter Bar -->
        <div class="custom-card p-3 mb-4">
            <form method="GET" action="<?= $baseUrl ?>admin/users.php" class="row g-2 align-items-center">
                <div class="col-md-5">
                    <div class="input-icon-group">
                        <i class="bi bi-search input-icon"></i>
                        <input type="text" name="q" class="form-control form-control-custom w-100" placeholder="Search by name, email or city..." value="<?= e($search) ?>">
                    </div>
                </div>
                <div class="col-md-3">
                    <select name="role" class="form-select form-select-custom">
                        <option value="">All Roles</option>
                        <option value="donor" <?= $roleFilter === 'donor' ? 'selected' : '' ?>>Donor</option>
                        <option value="organization" <?= $roleFilter === 'organization' ? 'selected' : '' ?>>Organization</option>
                        <option value="admin" <?= $roleFilter === 'admin' ? 'selected' : '' ?>>Administrator</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <select name="status" class="form-select form-select-custom">
                        <option value="">All Statuses</option>
                        <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="suspended" <?= $statusFilter === 'suspended' ? 'selected' : '' ?>>Suspended</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-navy w-100">Filter</button>
                </div>
            </form>
        </div>

        <!-- Users Table -->
        <div class="custom-card overflow-hidden">
            <div class="table-responsive">
                <table class="table custom-table mb-0">
                    <thead>
                        <tr>
                            <th>User</th>
                            <th>Role</th>
                            <th>City</th>
                            <th>Status</th>
                            <th>Joined</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($usersList)): ?>
                            <tr>
                                <td colspan="6" class="text-center py-5 text-muted">No users matched your query.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($usersList as $u): ?>
                                <tr>
                                    <td>
                                        <div class="d-flex align-items-center gap-2.5">
                                            <img src="<?= getAvatarUrl($u['avatar'] ?? null) ?>" alt="<?= e($u['name']) ?>" class="rounded-circle border object-fit-cover" width="36" height="36">
                                            <div>
                                                <div class="fw-semibold text-dark"><?= e($u['name']) ?></div>
                                                <div class="small text-muted"><?= e($u['email']) ?></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if ($u['role'] === 'admin'): ?>
                                            <span class="badge-custom badge-navy">Admin</span>
                                        <?php elseif ($u['role'] === 'organization'): ?>
                                            <span class="badge-custom badge-gold">Organization</span>
                                        <?php else: ?>
                                            <span class="badge-custom badge-neutral">Donor</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e($u['city'] ?: 'N/A') ?></td>
                                    <td>
                                        <?php if ($u['status'] === 'active'): ?>
                                            <span class="badge-custom badge-success">Active</span>
                                        <?php else: ?>
                                            <span class="badge-custom badge-urgent">Suspended</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="small text-muted"><?= date('M j, Y', strtotime($u['created_at'])) ?></td>
                                    <td class="text-end">
                                        <?php if ((int)$u['id'] !== $adminId): ?>
                                            <div class="btn-group btn-group-sm">
                                                <?php if ($u['role'] !== 'admin'): ?>
                                                    <!-- Change Role Button -->
                                                    <button type="button" class="btn btn-outline-custom text-navy" data-bs-toggle="modal" data-bs-target="#changeRoleModal<?= $u['id'] ?>" title="Change Role">
                                                        <i class="bi bi-arrow-left-right me-1"></i> Role
                                                    </button>
                                                <?php endif; ?>

                                                <?php if ($u['status'] === 'active'): ?>
                                                    <form method="POST" class="d-inline" onsubmit="return confirm('Suspend user <?= htmlspecialchars($u['name'], ENT_QUOTES) ?>?');">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="action" value="suspend">
                                                        <input type="hidden" name="id" value="<?= $u['id'] ?>">
                                                        <button type="submit" class="btn btn-outline-custom text-danger" title="Suspend User">
                                                            <i class="bi bi-slash-circle me-1"></i> Suspend
                                                        </button>
                                                    </form>
                                                <?php else: ?>
                                                    <form method="POST" class="d-inline">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="action" value="activate">
                                                        <input type="hidden" name="id" value="<?= $u['id'] ?>">
                                                        <button type="submit" class="btn btn-outline-custom text-success" title="Activate User">
                                                            <i class="bi bi-check-circle me-1"></i> Activate
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>

                                            <?php if ($u['role'] !== 'admin'): ?>
                                                <!-- Change Role Modal for User <?= $u['id'] ?> -->
                                                <div class="modal fade text-start" id="changeRoleModal<?= $u['id'] ?>" tabindex="-1" aria-labelledby="changeRoleModalLabel<?= $u['id'] ?>" aria-hidden="true">
                                                    <div class="modal-dialog modal-dialog-centered">
                                                        <div class="modal-content border-0 shadow-lg rounded-4">
                                                            <div class="modal-header border-bottom bg-parchment">
                                                                <h5 class="modal-title font-display fw-semibold text-navy" id="changeRoleModalLabel<?= $u['id'] ?>">
                                                                    <i class="bi bi-person-gear text-gold me-1"></i> Change Role: <?= e($u['name']) ?>
                                                                </h5>
                                                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                            </div>
                                                            <form method="POST" action="<?= $baseUrl ?>admin/users.php">
                                                                <?= csrfField() ?>
                                                                <input type="hidden" name="action" value="change_role">
                                                                <input type="hidden" name="id" value="<?= $u['id'] ?>">

                                                                <div class="modal-body p-4">
                                                                    <!-- 1. Display Current User Info -->
                                                                    <div class="bg-light p-3 rounded-3 border mb-3">
                                                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                                                            <span class="text-muted small">User:</span>
                                                                            <span class="fw-bold text-dark"><?= e($u['name']) ?></span>
                                                                        </div>
                                                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                                                            <span class="text-muted small">Email:</span>
                                                                            <span class="text-muted small font-monospace"><?= e($u['email']) ?></span>
                                                                        </div>
                                                                        <div class="d-flex justify-content-between align-items-center">
                                                                            <span class="text-muted small">Current Role:</span>
                                                                            <span class="badge-custom <?= $u['role'] === 'organization' ? 'badge-gold' : 'badge-neutral' ?>">
                                                                                <?= ucfirst(e($u['role'])) ?>
                                                                            </span>
                                                                        </div>
                                                                    </div>

                                                                    <!-- 2. Target Role Selector -->
                                                                    <div class="mb-3">
                                                                        <label class="form-label small fw-semibold text-muted">New Role *</label>
                                                                        <select name="new_role" id="role_select_<?= $u['id'] ?>" class="form-select form-select-custom role-toggle-select" data-user="<?= $u['id'] ?>" required>
                                                                            <?php if ($u['role'] === 'donor'): ?>
                                                                                <option value="organization" selected>Organization</option>
                                                                            <?php else: ?>
                                                                                <option value="donor" selected>Donor</option>
                                                                            <?php endif; ?>
                                                                        </select>
                                                                    </div>

                                                                    <!-- 3. Organization Profile Details (Shown when switching Donor -> Organization) -->
                                                                    <div id="org_fields_<?= $u['id'] ?>" class="<?= $u['role'] === 'donor' ? '' : 'd-none' ?>">
                                                                        <div class="alert alert-info py-2 small mb-3">
                                                                            <i class="bi bi-info-circle me-1"></i>
                                                                            Switching to <strong>Organization</strong> requires an organization profile. The status will start as <strong>Pending</strong> verification.
                                                                        </div>

                                                                        <div class="mb-3">
                                                                            <label class="form-label small fw-semibold text-muted">Organization Name *</label>
                                                                            <input type="text" name="org_name" class="form-control form-control-custom" value="<?= e($u['name']) ?> Foundation" placeholder="Official organization name">
                                                                        </div>

                                                                        <div class="row g-2 mb-3">
                                                                            <div class="col-6">
                                                                                <label class="form-label small fw-semibold text-muted">NGO Reg. Number *</label>
                                                                                <input type="text" name="registration_number" class="form-control form-control-custom font-monospace" value="NGO-<?= date('Y') ?>-<?= rand(1000, 9999) ?>">
                                                                            </div>
                                                                            <div class="col-6">
                                                                                <label class="form-label small fw-semibold text-muted">Causes *</label>
                                                                                <input type="text" name="causes" class="form-control form-control-custom" value="Community Welfare">
                                                                            </div>
                                                                        </div>

                                                                        <div class="row g-2 mb-3">
                                                                            <div class="col-6">
                                                                                <label class="form-label small fw-semibold text-muted">City</label>
                                                                                <input type="text" name="city" class="form-control form-control-custom" value="<?= e($u['city'] ?: 'Cairo') ?>">
                                                                            </div>
                                                                            <div class="col-6">
                                                                                <label class="form-label small fw-semibold text-muted">Contact Phone</label>
                                                                                <input type="text" name="phone" class="form-control form-control-custom" value="<?= e($u['phone'] ?: '') ?>" placeholder="+20 100 ...">
                                                                            </div>
                                                                        </div>
                                                                    </div>

                                                                    <!-- 4. Explicit Confirmation Checkbox -->
                                                                    <div class="border rounded-3 p-3 bg-parchment">
                                                                        <div class="form-check">
                                                                            <input class="form-check-input" type="checkbox" id="confirm_box_<?= $u['id'] ?>" required>
                                                                            <label class="form-check-label small fw-semibold text-dark" for="confirm_box_<?= $u['id'] ?>">
                                                                                I confirm changing role for <strong><?= e($u['name']) ?></strong> from <strong><?= ucfirst(e($u['role'])) ?></strong> to <strong><?= $u['role'] === 'donor' ? 'Organization' : 'Donor' ?></strong>.
                                                                            </label>
                                                                        </div>
                                                                    </div>
                                                                </div>

                                                                <div class="modal-footer border-top p-3 bg-light">
                                                                    <button type="button" class="btn btn-outline-custom btn-sm" data-bs-dismiss="modal">Cancel</button>
                                                                    <button type="submit" class="btn btn-gold btn-sm px-4">Save & Confirm Role Change</button>
                                                                </div>
                                                            </form>
                                                        </div>
                                                    </div>
                                                </div>
                                            <?php endif; ?>

                                        <?php else: ?>
                                            <span class="small text-muted fst-italic">Current Administrator</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Pagination Controls -->
        <?php if ($totalPages > 1): ?>
            <nav class="d-flex justify-content-between align-items-center mt-4 flex-wrap gap-2" aria-label="Users pagination">
                <div class="small text-muted">
                    Page <?= $page ?> of <?= $totalPages ?> (<?= number_format($totalFiltered) ?> users)
                </div>
                <ul class="pagination pagination-sm mb-0">
                    <?php
                        $queryParams = [];
                        if (!empty($search)) $queryParams['q'] = $search;
                        if (!empty($roleFilter)) $queryParams['role'] = $roleFilter;
                        if (!empty($statusFilter)) $queryParams['status'] = $statusFilter;
                    ?>
                    <!-- Previous -->
                    <li class="page-item <?= ($page <= 1) ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= $baseUrl ?>admin/users.php?<?= http_build_query(array_merge($queryParams, ['page' => $page - 1])) ?>" aria-label="Previous">
                            &laquo; Prev
                        </a>
                    </li>

                    <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                        <li class="page-item <?= ($p === $page) ? 'active' : '' ?>">
                            <a class="page-link <?= ($p === $page) ? 'bg-navy border-navy text-white' : '' ?>" href="<?= $baseUrl ?>admin/users.php?<?= http_build_query(array_merge($queryParams, ['page' => $p])) ?>">
                                <?= $p ?>
                            </a>
                        </li>
                    <?php endfor; ?>

                    <!-- Next -->
                    <li class="page-item <?= ($page >= $totalPages) ? 'disabled' : '' ?>">
                        <a class="page-link" href="<?= $baseUrl ?>admin/users.php?<?= http_build_query(array_merge($queryParams, ['page' => $page + 1])) ?>" aria-label="Next">
                            Next &raquo;
                        </a>
                    </li>
                </ul>
            </nav>
        <?php endif; ?>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
