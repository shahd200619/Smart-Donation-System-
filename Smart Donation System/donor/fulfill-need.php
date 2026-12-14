<?php
/**
 * Smart Donation - Fulfill Need Handler (Donor)
 *
 * Handles submission of a donor's fulfillment request for an organization's need.
 * Saves the request with 'pending' status in the database and notifies the Organization.
 * The Organization that owns the need is responsible for accepting or rejecting.
 */

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

// Detect AJAX request
$isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
       || (isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false)
       || (isset($_POST['ajax']) && $_POST['ajax'] === '1');

// Only authenticated donors may submit fulfillment requests
if (!isLoggedIn()) {
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Please log in as a donor to fulfill needs.']);
        exit;
    }
    setFlashMessage('warning', 'Please log in as a donor to fulfill needs.');
    header("Location: " . getBaseUrl() . "login.php?redirect=" . urlencode('needs.php'));
    exit;
}

$user = currentUser();
if ($user['role'] !== 'donor') {
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Only individual donors may submit fulfillment requests.']);
        exit;
    }
    setFlashMessage('danger', 'Only individual donors may submit fulfillment requests.');
    header("Location: " . getBaseUrl() . "needs.php");
    exit;
}

$donorId = (int)$user['id'];
$baseUrl = getBaseUrl();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: " . $baseUrl . "needs.php");
    exit;
}

// CSRF validation
if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Security validation failed (CSRF token invalid). Please refresh the page and try again.']);
        exit;
    }
    setFlashMessage('danger', 'Security validation failed (CSRF). Please try again.');
    header("Location: " . $baseUrl . "needs.php");
    exit;
}

// Retrieve and sanitize inputs
$needId = (int)($_POST['need_id'] ?? 0);
$offeredQty = (int)($_POST['offered_quantity'] ?? 0);
$deliveryAddress = sanitize($_POST['delivery_address'] ?? '');
$contactPhone = sanitize($_POST['contact_phone'] ?? '');
$deliveryNotes = sanitize($_POST['delivery_notes'] ?? '');
$scheduledDeliveryDateRaw = trim($_POST['scheduled_delivery_date'] ?? '');
$message = sanitize($_POST['message'] ?? '');

// Validate required delivery information (Requirement 1.A)
if (empty($deliveryAddress)) {
    $errMsg = 'Please provide a valid delivery location or address.';
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $errMsg]);
        exit;
    }
    setFlashMessage('danger', $errMsg);
    header("Location: " . $baseUrl . "needs.php");
    exit;
}

if (empty($contactPhone) || !preg_match('/^[0-9+\-\s()]{7,25}$/', $contactPhone)) {
    $errMsg = 'Please provide a valid contact phone number (at least 7 digits).';
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $errMsg]);
        exit;
    }
    setFlashMessage('danger', $errMsg);
    header("Location: " . $baseUrl . "needs.php");
    exit;
}

if (empty($deliveryNotes)) {
    $errMsg = 'Please provide delivery details or instructions.';
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $errMsg]);
        exit;
    }
    setFlashMessage('danger', $errMsg);
    header("Location: " . $baseUrl . "needs.php");
    exit;
}

// Validate required delivery date and time (Requirement 3)
if (empty($scheduledDeliveryDateRaw)) {
    $errMsg = 'Please provide an expected delivery date and time.';
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $errMsg]);
        exit;
    }
    setFlashMessage('danger', $errMsg);
    header("Location: " . $baseUrl . "needs.php");
    exit;
}

$deliveryTs = strtotime($scheduledDeliveryDateRaw);
if ($deliveryTs === false) {
    $errMsg = 'Please provide a valid delivery date and time format.';
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $errMsg]);
        exit;
    }
    setFlashMessage('danger', $errMsg);
    header("Location: " . $baseUrl . "needs.php");
    exit;
}

if ($deliveryTs < (time() - 60)) {
    $errMsg = 'Delivery date and time cannot be in the past. Please select a future date and time.';
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $errMsg]);
        exit;
    }
    setFlashMessage('danger', $errMsg);
    header("Location: " . $baseUrl . "needs.php");
    exit;
}
$scheduledDeliveryDate = date('Y-m-d H:i:s', $deliveryTs);

// 1. Validate Need exists
$stmtNeed = $pdo->prepare("
    SELECT n.*, o.id AS org_table_id, o.org_name, o.user_id AS org_user_id, o.verification_status, c.name AS category_name, c.image AS category_image
    FROM organization_needs n
    JOIN organizations o ON n.org_id = o.id
    JOIN categories c ON n.category_id = c.id
    WHERE n.id = ?
");
$stmtNeed->execute([$needId]);
$need = $stmtNeed->fetch();

if (!$need) {
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'The requested organization need could not be found.']);
        exit;
    }
    setFlashMessage('danger', 'The requested organization need could not be found.');
    header("Location: " . $baseUrl . "needs.php");
    exit;
}

// 1.B. Validate Organization verification status (Block rejected organizations)
if (($need['verification_status'] ?? '') === 'rejected') {
    $errMsg = 'Fulfillment requests cannot be submitted because this organization\'s verification was rejected.';
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $errMsg]);
        exit;
    }
    setFlashMessage('danger', $errMsg);
    header("Location: " . $baseUrl . "needs.php");
    exit;
}

if (($need['verification_status'] ?? '') !== 'approved') {
    $errMsg = 'Fulfillment requests cannot be submitted because this organization is not verified.';
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $errMsg]);
        exit;
    }
    setFlashMessage('warning', $errMsg);
    header("Location: " . $baseUrl . "needs.php");
    exit;
}

// 2. Validate Need is active and not closed
if ($need['status'] === 'closed') {
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'This organization need is closed and is no longer accepting fulfillment requests.']);
        exit;
    }
    setFlashMessage('warning', 'This organization need is closed and is no longer accepting fulfillment requests.');
    header("Location: " . $baseUrl . "needs.php");
    exit;
}

// 3. Validate Need is not already 100% fulfilled
$remainingQty = max(0, (int)$need['quantity_needed'] - (int)$need['quantity_fulfilled']);
if ($remainingQty <= 0 || $need['status'] === 'fulfilled') {
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'This organization need has already been completely fulfilled. Thank you!']);
        exit;
    }
    setFlashMessage('info', 'This organization need has already been completely fulfilled. Thank you!');
    header("Location: " . $baseUrl . "needs.php");
    exit;
}

// 4. Validate offered quantity
if ($offeredQty < 1) {
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Please enter a valid offered quantity of at least 1.']);
        exit;
    }
    setFlashMessage('danger', 'Please enter a valid offered quantity of at least 1.');
    header("Location: " . $baseUrl . "needs.php");
    exit;
}

if ($offeredQty > $remainingQty) {
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => "The offered quantity ({$offeredQty}) cannot exceed the remaining needed quantity ({$remainingQty})."]);
        exit;
    }
    setFlashMessage('danger', "The offered quantity ({$offeredQty}) cannot exceed the remaining needed quantity ({$remainingQty}).");
    header("Location: " . $baseUrl . "needs.php");
    exit;
}

// 5. Prevent duplicate pending requests by the same donor for this need
$stmtCheckDup = $pdo->prepare("
    SELECT id FROM donation_requests 
    WHERE need_id = ? AND donor_id = ? AND status = 'pending'
    LIMIT 1
");
$stmtCheckDup->execute([$needId, $donorId]);
if ($stmtCheckDup->fetch()) {
    $dupMsg = 'You already have a pending fulfillment request for this need. Please wait for the organization to review your existing request.';
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $dupMsg]);
        exit;
    }
    setFlashMessage('warning', $dupMsg);
    header("Location: " . $baseUrl . "needs.php");
    exit;
}

// 6. Execute Database Transaction
try {
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
    }

    // Lock need row FOR UPDATE to prevent race conditions & over-fulfillment
    $stmtLockNeed = $pdo->prepare("SELECT id, quantity_needed, quantity_fulfilled, status FROM organization_needs WHERE id = ? FOR UPDATE");
    $stmtLockNeed->execute([$needId]);
    $lockedNeed = $stmtLockNeed->fetch();

    if (!$lockedNeed || $lockedNeed['status'] === 'closed') {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errMsg = 'This organization need is closed and is no longer accepting fulfillment requests.';
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $errMsg]);
            exit;
        }
        setFlashMessage('warning', $errMsg);
        header("Location: " . $baseUrl . "needs.php");
        exit;
    }

    // Verify Organization verification status inside transaction immediately before insert
    $stmtLockOrg = $pdo->prepare("SELECT verification_status FROM organizations WHERE id = ? FOR UPDATE");
    $stmtLockOrg->execute([$need['org_table_id']]);
    $currentOrgVer = $stmtLockOrg->fetchColumn();

    if ($currentOrgVer === 'rejected') {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errMsg = 'Fulfillment requests cannot be submitted because this organization\'s verification was rejected.';
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $errMsg]);
            exit;
        }
        setFlashMessage('danger', $errMsg);
        header("Location: " . $baseUrl . "needs.php");
        exit;
    }

    if ($currentOrgVer !== 'approved') {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errMsg = 'Fulfillment requests cannot be submitted because this organization is not verified.';
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $errMsg]);
            exit;
        }
        setFlashMessage('warning', $errMsg);
        header("Location: " . $baseUrl . "needs.php");
        exit;
    }

    $currentRemaining = max(0, (int)$lockedNeed['quantity_needed'] - (int)$lockedNeed['quantity_fulfilled']);
    if ($currentRemaining <= 0 || $lockedNeed['status'] === 'fulfilled') {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errMsg = 'This organization need has already been completely fulfilled. Thank you!';
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $errMsg]);
            exit;
        }
        setFlashMessage('info', $errMsg);
        header("Location: " . $baseUrl . "needs.php");
        exit;
    }

    if ($offeredQty > $currentRemaining) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errMsg = "The offered quantity ({$offeredQty}) cannot exceed the remaining needed quantity ({$currentRemaining}).";
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $errMsg]);
            exit;
        }
        setFlashMessage('danger', $errMsg);
        header("Location: " . $baseUrl . "needs.php");
        exit;
    }

    // Create a matching donation record to satisfy foreign key relationships and historical tracking
    $donationTitle = "Fulfillment: " . $need['title'];
    $donationDesc = !empty($deliveryNotes) ? $deliveryNotes : (!empty($message) ? $message : ("Donor fulfillment offer for: " . $need['title']));
    $donorCity = !empty($user['city']) ? $user['city'] : 'Cairo';
    $donorLocation = !empty($deliveryAddress) ? $deliveryAddress : (!empty($user['address']) ? $user['address'] : $donorCity);

    $stmtDon = $pdo->prepare("
        INSERT INTO donations (donor_id, category_id, org_id, title, description, condition_state, quantity, location, city, status, created_at)
        VALUES (?, ?, ?, ?, ?, 'Good', ?, ?, ?, 'matched', NOW())
    ");
    $stmtDon->execute([
        $donorId,
        $need['category_id'],
        $need['org_table_id'],
        $donationTitle,
        $donationDesc,
        $offeredQty,
        $donorLocation,
        $donorCity
    ]);
    $donationId = (int)$pdo->lastInsertId();

    // Assign category default image for primary donation image
    $catImage = !empty($need['category_image']) ? $need['category_image'] : 'clothing.jpg';
    $stmtImg = $pdo->prepare("
        INSERT INTO donation_images (donation_id, image_path, is_primary, created_at)
        VALUES (?, ?, 1, NOW())
    ");
    $stmtImg->execute([$donationId, 'assets/images/categories/' . $catImage]);

    // Create the fulfillment request in donation_requests with initial status 'pending' and delivery info
    $requestMessage = !empty($message) 
        ? $message 
        : "Fulfillment offer of {$offeredQty} item(s) for organization need: {$need['title']}";

    $stmtReq = $pdo->prepare("
        INSERT INTO donation_requests (donation_id, need_id, org_id, donor_id, requested_quantity, delivery_type, delivery_address, contact_phone, delivery_notes, scheduled_delivery_date, message, status, created_at)
        VALUES (?, ?, ?, ?, ?, 'delivery', ?, ?, ?, ?, ?, 'pending', NOW())
    ");
    $stmtReq->execute([
        $donationId,
        $needId,
        $need['org_table_id'],
        $donorId,
        $offeredQty,
        $deliveryAddress,
        $contactPhone,
        $deliveryNotes,
        $scheduledDeliveryDate,
        $requestMessage
    ]);
    $requestId = (int)$pdo->lastInsertId();

    // Record initial status in request_status_history
    $historyRecorded = recordRequestStatusHistory(
        $pdo,
        $requestId,
        null,
        'pending',
        $donorId,
        $requestMessage
    );
    if (!$historyRecorded) {
        throw new Exception("Failed to record request status history.");
    }

    // Send notification to the Organization that owns this Need (NOT to the Donor for approval!)
    $notifTitle = "New Fulfillment Request for: " . $need['title'];
    $notifMsg   = "Donor {$user['name']} submitted a fulfillment request for {$offeredQty} item(s) for your need \"{$need['title']}\". Please review and accept or decline.";
    createNotification(
        $pdo,
        (int)$need['org_user_id'],
        $notifTitle,
        $notifMsg,
        'organization/my-requests.php',
        'request'
    );

    // Send submission confirmation notification to the Donor (confirmation ONLY, not approval or rejection)
    createNotification(
        $pdo,
        $donorId,
        'Fulfillment Request Submitted',
        "Your fulfillment request for {$offeredQty} item(s) for need \"{$need['title']}\" has been submitted to {$need['org_name']}. You will be notified once they review it.",
        'donor/my-requests.php',
        'system'
    );

    // Record in activity log
    logActivity(
        $pdo,
        $donorId,
        'Fulfillment Request Submitted',
        "Submitted fulfillment request #{$requestId} for {$offeredQty} items for need #{$needId} ({$need['title']}) to org #{$need['org_table_id']} ({$need['org_name']})"
    );

    // NOTE: organization_needs.quantity_fulfilled is NOT incremented yet!
    // It will ONLY be updated when the Organization officially accepts the request!

    if ($pdo->inTransaction()) {
        $pdo->commit();
    } else {
        throw new Exception("Transaction was not active when attempting to commit.");
    }

    $successMessage = "Your fulfillment request has been submitted successfully! The organization will review your request.";

    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'message' => $successMessage,
            'request_id' => $requestId,
            'offered_quantity' => $offeredQty
        ]);
        exit;
    }

    setFlashMessage('success', $successMessage);
    header("Location: " . $baseUrl . "needs.php?fulfillment_submitted=1");
    exit;

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log("Fulfillment submission error: " . $e->getMessage());

    $errorMsg = 'Could not submit fulfillment request due to a server error. Please try again.';
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $errorMsg]);
        exit;
    }

    setFlashMessage('danger', $errorMsg);
    header("Location: " . $baseUrl . "needs.php");
    exit;
}
