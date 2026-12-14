<?php
/**
 * Smart Donation - Admin Manage Categories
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

// Handle Add / Edit Category
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        setFlashMessage('danger', 'Security validation failed.');
    } else {
        $name = sanitize($_POST['name'] ?? '');
        $description = sanitize($_POST['description'] ?? '');
        $icon = sanitize($_POST['icon'] ?? 'bi-box-seam');
        $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $name)));

        if (empty($name)) {
            setFlashMessage('danger', 'Category name is required.');
        } else {
            try {
                $imagePath = 'clothing.jpg';
                if (!empty($_FILES['image']['name'])) {
                    $up = uploadFile($_FILES['image'], '../assets/images/categories', ['jpg', 'jpeg', 'png', 'webp']);
                    if ($up['success']) {
                        $imagePath = basename($up['path']);
                    }
                }

                if ($_POST['action'] === 'add') {
                    $stmt = $pdo->prepare("INSERT INTO categories (name, slug, description, image, icon, is_active) VALUES (?, ?, ?, ?, ?, 1)");
                    $stmt->execute([$name, $slug, $description, $imagePath, $icon]);
                    logActivity($pdo, $adminId, 'Category Added', "Added category {$name}");
                    setFlashMessage('success', "Category '{$name}' created successfully.");
                } elseif ($_POST['action'] === 'edit') {
                    $catId = (int)$_POST['category_id'];
                    $currentImage = $pdo->query("SELECT image FROM categories WHERE id = {$catId}")->fetchColumn();
                    $finalImage = !empty($_FILES['image']['name']) ? $imagePath : $currentImage;

                    $stmt = $pdo->prepare("UPDATE categories SET name = ?, slug = ?, description = ?, image = ?, icon = ? WHERE id = ?");
                    $stmt->execute([$name, $slug, $description, $finalImage, $icon, $catId]);
                    logActivity($pdo, $adminId, 'Category Updated', "Updated category #{$catId}");
                    setFlashMessage('success', "Category '{$name}' updated.");
                }
            } catch (Exception $e) {
                setFlashMessage('danger', 'Database error: ' . $e->getMessage());
            }
        }
        header("Location: " . $baseUrl . "admin/categories.php");
        exit;
    }
}

// Handle Toggle Active
if (isset($_GET['toggle_id'])) {
    $toggleId = (int)$_GET['toggle_id'];
    $pdo->prepare("UPDATE categories SET is_active = IF(is_active=1, 0, 1) WHERE id = ?")->execute([$toggleId]);
    header("Location: " . $baseUrl . "admin/categories.php");
    exit;
}

$categories = $pdo->query("
    SELECT c.*,
           (SELECT COUNT(*) FROM donations WHERE category_id = c.id) AS donations_count,
           (SELECT COUNT(*) FROM organization_needs WHERE category_id = c.id) AS needs_count
    FROM categories c
    ORDER BY c.name ASC
")->fetchAll();

$pageTitle = 'Manage Categories — Admin Console — SmartDonation';
require_once __DIR__ . '/../includes/header.php';
?>

<main class="flex-grow-1 py-5">
    <div class="container-xl">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
            <div>
                <div class="eyebrow mb-1"><span class="gold-rule"></span> TAXONOMY</div>
                <h1 class="display-6 fw-semibold mb-0">Donation Categories</h1>
            </div>
            <div>
                <button type="button" class="btn btn-gold btn-sm" data-bs-toggle="modal" data-bs-target="#addCategoryModal">
                    <i class="bi bi-plus-circle me-1"></i> Add Category
                </button>
            </div>
        </div>

        <?php displayAlerts(); ?>

        <div class="custom-card overflow-hidden">
            <div class="table-responsive">
                <table class="table custom-table mb-0">
                    <thead>
                        <tr>
                            <th>Category</th>
                            <th>Slug</th>
                            <th>Icon</th>
                            <th>Donations</th>
                            <th>Needs</th>
                            <th>Status</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($categories as $cat): ?>
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-3">
                                        <img src="<?= $baseUrl ?>assets/images/categories/<?= e($cat['image']) ?>" alt="<?= e($cat['name']) ?>" class="rounded-2 object-fit-cover" width="44" height="44">
                                        <div>
                                            <div class="fw-semibold text-dark"><?= e($cat['name']) ?></div>
                                            <div class="small text-muted"><?= e($cat['description']) ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td class="font-monospace small"><?= e($cat['slug']) ?></td>
                                <td><i class="bi <?= e($cat['icon']) ?> fs-5 text-gold"></i></td>
                                <td><strong><?= e($cat['donations_count']) ?></strong></td>
                                <td><strong><?= e($cat['needs_count']) ?></strong></td>
                                <td>
                                    <?php if ($cat['is_active']): ?>
                                        <span class="badge-custom badge-success">Active</span>
                                    <?php else: ?>
                                        <span class="badge-custom badge-neutral">Inactive</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <div class="btn-group btn-group-sm">
                                        <a href="<?= $baseUrl ?>admin/categories.php?toggle_id=<?= $cat['id'] ?>" class="btn btn-outline-custom" title="Toggle Active">
                                            <i class="bi bi-toggle-<?= $cat['is_active'] ? 'on text-success' : 'off text-muted' ?>"></i>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>

<!-- Add Category Modal -->
<div class="modal fade" id="addCategoryModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header border-bottom bg-parchment">
                <h5 class="modal-title font-display fw-semibold">Add New Category</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="<?= $baseUrl ?>admin/categories.php" enctype="multipart/form-data">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="add">
                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted">Category Name *</label>
                        <input type="text" name="name" class="form-control form-control-custom" placeholder="e.g. Kitchen Supplies" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted">Bootstrap Icon Class</label>
                        <input type="text" name="icon" class="form-control form-control-custom" value="bi-box-seam">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted">Category Image Photo</label>
                        <input type="file" name="image" class="form-control form-control-custom" accept="image/*">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted">Short Description</label>
                        <textarea name="description" class="form-control form-control-custom" rows="2"></textarea>
                    </div>
                </div>
                <div class="modal-footer border-top p-3 bg-light">
                    <button type="button" class="btn btn-outline-custom btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-gold btn-sm px-4">Create Category</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
