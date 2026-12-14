<?php
/**
 * ============================================================================
 * Smart Donation System - Core Helper Functions
 * ============================================================================
 * 
 * This file contains shared helper functions used throughout the application.
 * All functions are written to be simple, readable, and beginner-friendly.
 * 
 * Organization:
 *  1. Session & Output Buffering Setup
 *  2. Security & Output Escaping (XSS & CSRF)
 *  3. Dynamic URL & Routing Helpers
 *  4. User Interface Helpers (Avatars & Flash Alerts)
 *  5. Date & Time Formatting
 *  6. Notifications & Activity Logging
 *  7. Secure File Upload Handling
 *  8. Request Status History & Audit Trail
 *  9. Needs Goal Synchronization
 * 10. Delivery Problem & Issue Management
 * 11. Visual Delivery Tracking Timeline Component
 * ============================================================================
 */

// ----------------------------------------------------------------------------
// 1. Session & Output Buffering Setup
// ----------------------------------------------------------------------------

// Ensure output buffering is active so headers and redirects can be sent cleanly
if (!ob_get_level()) {
    ob_start();
}

// Start PHP session if not already started
if (session_status() === PHP_SESSION_NONE) {
    // Session save path fallback if server default is not writable
    $savePath = session_save_path();
    if (!empty($savePath) && !@is_writable($savePath)) {
        $sysTemp = sys_get_temp_dir();
        if (@is_writable($sysTemp)) {
            session_save_path($sysTemp);
        }
    }
    @session_start();
}


// ============================================================================
// 2. Security & Output Escaping (XSS & CSRF)
// ============================================================================

/**
 * Escape output for XSS (Cross-Site Scripting) prevention.
 * Use this whenever printing user data into HTML: <?= e($variable) ?>
 *
 * @param string|null $string Raw text from user or database
 * @return string Safe HTML-encoded string
 */
function e(?string $string): string
{
    return htmlspecialchars((string) $string, ENT_QUOTES, 'UTF-8');
}

/**
 * Sanitize plain string input by stripping tags and trimming whitespace.
 *
 * @param string|null $data Raw form input
 * @return string Cleaned string
 */
function sanitize(?string $data): string
{
    return trim(strip_tags((string) $data));
}

/**
 * Generate or retrieve the current user's CSRF token from the session.
 *
 * @return string 64-character random hex token
 */
function generateCSRFToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Render a hidden HTML input field containing the CSRF token.
 * Place inside every POST form: <?= csrfField() ?>
 *
 * @return string HTML input element
 */
function csrfField(): string
{
    $token = generateCSRFToken();
    return '<input type="hidden" name="csrf_token" value="' . e($token) . '">';
}

/**
 * Verify that the submitted CSRF token matches the session token.
 *
 * @param string|null $token Token submitted via POST
 * @return bool True if valid, false otherwise
 */
function verifyCSRFToken(?string $token): bool
{
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}


// ============================================================================
// 3. Dynamic URL & Routing Helpers
// ============================================================================

/**
 * Detect the site's base URL dynamically.
 * Works seamlessly across root domain hosting, localhost subfolders,
 * and standard XAMPP paths (e.g. http://localhost/Smart%20Donation%20System/).
 *
 * @return string Absolute base URL with trailing slash
 */
function getBaseUrl(): string
{
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);
    $protocol = $isHttps ? "https://" : "http://";
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';

    // Determine project directory relative to Apache document root
    $projectDir = str_replace('\\', '/', realpath(__DIR__ . '/..'));
    $docRoot = str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT'] ?? ''));

    if (!empty($docRoot) && strpos($projectDir, $docRoot) === 0) {
        $subPath = trim(substr($projectDir, strlen($docRoot)), '/');
        $base = $subPath ? '/' . $subPath . '/' : '/';
    } else {
        // Fallback: detect base folder from current script path
        $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        $parts = explode('/', trim($scriptName, '/'));

        if (count($parts) > 1 && in_array(end($parts), ['index.php', 'donations.php', 'needs.php', 'login.php', 'register.php', 'about.php', 'contact.php'])) {
            array_pop($parts);
            $base = '/' . implode('/', $parts) . '/';
        } elseif (count($parts) > 2 && in_array($parts[count($parts) - 2], ['donor', 'organization', 'admin'])) {
            array_pop($parts); // remove script filename
            array_pop($parts); // remove subdirectory name
            $base = empty($parts) ? '/' : '/' . implode('/', $parts) . '/';
        } else {
            $base = '/';
        }
    }

    return rtrim($protocol . $host . $base, '/') . '/';
}


// ============================================================================
// 4. User Interface Helpers (Avatars & Flash Alerts)
// ============================================================================

/**
 * Resolve an avatar filename or path into a valid, reachable web URL.
 * Automatically verifies physical file existence and falls back to default avatar.
 *
 * @param string|null $avatar Stored avatar string from user record
 * @return string Full URL to image
 */
function getAvatarUrl(?string $avatar): string
{
    $baseUrl = getBaseUrl();
    $defaultAvatar = $baseUrl . 'assets/images/default/avatar.svg';

    if (empty($avatar)) {
        return $defaultAvatar;
    }

    $avatarTrimmed = trim((string) $avatar);
    if (
        $avatarTrimmed === '' ||
        $avatarTrimmed === 'avatar.svg' ||
        $avatarTrimmed === 'default/avatar.svg' ||
        $avatarTrimmed === 'assets/images/default/avatar.svg'
    ) {
        return $defaultAvatar;
    }

    // External URL handling (http:// or https://)
    if (preg_match('#^https?://#i', $avatarTrimmed)) {
        return $avatarTrimmed;
    }

    $projectRoot = realpath(__DIR__ . '/..');
    if (!$projectRoot) {
        $projectRoot = dirname(__DIR__);
    }
    $projectRoot = str_replace('\\', '/', $projectRoot);

    // Normalize path separators and remove leading slashes
    $cleanPath = ltrim(str_replace(['\\', '//'], '/', $avatarTrimmed), '/');
    $basename = basename($cleanPath);

    if ($basename === 'avatar.svg') {
        return $defaultAvatar;
    }

    // Check potential filesystem locations in order of specificity
    $candidates = [];

    // 1. Explicit relative path (e.g. uploads/avatars/file_123.jpg)
    if (strpos($cleanPath, 'uploads/') === 0 || strpos($cleanPath, 'assets/') === 0) {
        $candidates[] = [
            'fs' => $projectRoot . '/' . $cleanPath,
            'web' => $baseUrl . $cleanPath
        ];
    }

    // 2. Basename check in uploads/avatars/ and legacy uploads/avatar/
    if (!empty($basename)) {
        $candidates[] = [
            'fs' => $projectRoot . '/uploads/avatars/' . $basename,
            'web' => $baseUrl . 'uploads/avatars/' . $basename
        ];
        $candidates[] = [
            'fs' => $projectRoot . '/uploads/avatar/' . $basename,
            'web' => $baseUrl . 'uploads/avatar/' . $basename
        ];
        $candidates[] = [
            'fs' => $projectRoot . '/assets/images/default/' . $basename,
            'web' => $baseUrl . 'assets/images/default/' . $basename
        ];
    }

    // Return the first candidate that physically exists on disk
    foreach ($candidates as $cand) {
        if (file_exists($cand['fs']) && is_file($cand['fs'])) {
            return $cand['web'];
        }
    }

    // Fall back to default avatar if file is missing
    return $defaultAvatar;
}

/**
 * Queue a flash message to be displayed on the next page load.
 *
 * @param string $type Message severity: 'success', 'danger', 'error', 'warning', or 'info'
 * @param string $message User-friendly message text
 */
function setFlashMessage(string $type, string $message): void
{
    if (!isset($_SESSION['flash_messages'])) {
        $_SESSION['flash_messages'] = [];
    }
    $_SESSION['flash_messages'][] = [
        'type' => $type,
        'message' => $message
    ];
}

/**
 * Render all queued flash alerts and clear them from the session.
 */
function displayAlerts(): void
{
    if (empty($_SESSION['flash_messages'])) {
        return;
    }

    foreach ($_SESSION['flash_messages'] as $msg) {
        $alertClass = 'alert-info';
        if ($msg['type'] === 'success') {
            $alertClass = 'alert-success';
        } elseif ($msg['type'] === 'error' || $msg['type'] === 'danger') {
            $alertClass = 'alert-danger';
        } elseif ($msg['type'] === 'warning') {
            $alertClass = 'alert-warning';
        }

        echo '<div class="alert ' . $alertClass . ' alert-dismissible fade show" role="alert">';
        echo e($msg['message']);
        echo '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>';
        echo '</div>';
    }

    unset($_SESSION['flash_messages']);
}


// ============================================================================
// 5. Date & Time Formatting
// ============================================================================

/**
 * Format a datetime string into a human-friendly relative label (e.g. "Just now", "2 hours ago").
 *
 * @param string $datetime Valid datetime string
 * @return string Relative human-readable interval
 */
function timeAgo(string $datetime): string
{
    $timestamp = strtotime($datetime);
    if (!$timestamp) {
        return $datetime;
    }

    $diff = time() - $timestamp;

    if ($diff < 60) {
        return 'Just now';
    } elseif ($diff < 3600) {
        $mins = round($diff / 60);
        return $mins . ' min' . ($mins > 1 ? 's' : '') . ' ago';
    } elseif ($diff < 86400) {
        $hours = round($diff / 3600);
        return $hours . ' hour' . ($hours > 1 ? 's' : '') . ' ago';
    } elseif ($diff < 172800) {
        return 'Yesterday';
    } elseif ($diff < 604800) {
        $days = round($diff / 86400);
        return $days . ' days ago';
    } elseif ($diff < 2592000) {
        $weeks = round($diff / 604800);
        return $weeks . ' week' . ($weeks > 1 ? 's' : '') . ' ago';
    } else {
        return date('M d, Y', $timestamp);
    }
}

/**
 * Format a database date into standard readable format: "Jan 15, 2026"
 *
 * @param string|null $date Date or datetime string
 * @return string Formatted date string
 */
function formatDate(?string $date): string
{
    if (empty($date)) {
        return 'N/A';
    }
    $timestamp = strtotime($date);
    return $timestamp ? date('M d, Y', $timestamp) : 'N/A';
}


// ============================================================================
// 6. Notifications & Activity Logging
// ============================================================================

/**
 * Insert a notification record for a specific user.
 *
 * @param PDO $pdo Active database connection
 * @param int $userId Target user ID
 * @param string $title Notification headline
 * @param string $message Detailed notification text
 * @param string|null $link Optional redirect URL
 * @param string $type Notification category (e.g. 'system', 'request', 'delivery')
 * @return bool True on success, false on error
 */
function createNotification(PDO $pdo, int $userId, string $title, string $message, ?string $link = null, string $type = 'system'): bool
{
    try {
        $stmt = $pdo->prepare("
            INSERT INTO notifications (user_id, title, message, link, type, is_read, created_at)
            VALUES (?, ?, ?, ?, ?, 0, NOW())
        ");
        return $stmt->execute([$userId, $title, $message, $link, $type]);
    } catch (PDOException $e) {
        error_log("Failed to create notification: " . $e->getMessage());
        return false;
    }
}

/**
 * Record an administrative or security audit event in activity_logs.
 *
 * @param PDO $pdo Active database connection
 * @param int|null $userId User ID performing the action (or null for guest/system)
 * @param string $action Short action identifier (e.g. 'user_role_change')
 * @param string|null $details Description or context
 * @return bool True on success, false on error
 */
function logActivity(PDO $pdo, ?int $userId, string $action, ?string $details = null): bool
{
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $stmt = $pdo->prepare("
            INSERT INTO activity_logs (user_id, action, details, ip_address, created_at)
            VALUES (?, ?, ?, ?, NOW())
        ");
        return $stmt->execute([$userId, $action, $details, $ip]);
    } catch (PDOException $e) {
        error_log("Failed to log activity: " . $e->getMessage());
        return false;
    }
}


// ============================================================================
// 7. Secure File Upload Handling
// ============================================================================

/**
 * Securely handle file uploads with MIME validation, extension whitelisting,
 * and safe file renaming.
 *
 * @param array $file $_FILES['input_name'] array
 * @param string $targetSubdir Subdirectory inside uploads/ (e.g. 'avatars', 'donations', 'documents')
 * @param array $allowedExtensions Whitelist of allowed extensions
 * @param int $maxSizeBytes Maximum allowed file size in bytes (default 5MB)
 * @return array Result array: ['success' => bool, 'path' => string, 'error' => string]
 */
function uploadFile(array $file, string $targetSubdir, array $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp', 'pdf'], int $maxSizeBytes = 5242880): array
{
    if (!isset($file['error']) || is_array($file['error'])) {
        return ['success' => false, 'error' => 'Invalid file parameters.'];
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['success' => false, 'error' => 'Upload error code: ' . $file['error']];
    }

    if ($file['size'] > $maxSizeBytes) {
        return ['success' => false, 'error' => 'File exceeds maximum limit of ' . ($maxSizeBytes / 1048576) . ' MB.'];
    }

    // Strict blacklisting of executable and script files
    $forbiddenExtensions = ['php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'phps', 'phar', 'exe', 'sh', 'bat', 'cmd', 'cgi', 'pl', 'py', 'js', 'jar', 'vbs'];
    $rawExt = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

    if (in_array($rawExt, $forbiddenExtensions) || !in_array($rawExt, $allowedExtensions)) {
        return ['success' => false, 'error' => 'File type not allowed. Allowed formats: ' . implode(', ', $allowedExtensions)];
    }

    // Server-side MIME verification using finfo
    if (function_exists('finfo_open') && !empty($file['tmp_name']) && file_exists($file['tmp_name'])) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        $allowedMimes = [
            'jpg' => ['image/jpeg', 'image/pjpeg'],
            'jpeg' => ['image/jpeg', 'image/pjpeg'],
            'png' => ['image/png'],
            'webp' => ['image/webp'],
            'pdf' => ['application/pdf'],
        ];

        $validMimeForExt = $allowedMimes[$rawExt] ?? [];
        if (!empty($validMimeForExt) && !in_array($detectedMime, $validMimeForExt)) {
            return ['success' => false, 'error' => 'File MIME verification failed. Disallowed content type.'];
        }
    }

    $baseUploadDir = __DIR__ . '/../uploads/' . trim($targetSubdir, '/') . '/';
    if (!is_dir($baseUploadDir)) {
        mkdir($baseUploadDir, 0755, true);
    }

    $newFilename = uniqid('file_', true) . '.' . $rawExt;
    $targetPath = $baseUploadDir . $newFilename;

    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        return ['success' => false, 'error' => 'Failed to save uploaded file.'];
    }

    $publicRelativePath = 'uploads/' . trim($targetSubdir, '/') . '/' . $newFilename;
    return [
        'success' => true,
        'path' => $publicRelativePath,
        'filename' => $file['name'],
        'size' => $file['size'],
        'type' => $file['type'] ?? 'application/octet-stream'
    ];
}


// ============================================================================
// 8. Request Status History & Audit Trail
// ============================================================================

/**
 * Record a donation request status transition in request_status_history.
 *
 * @param PDO $pdo Active database connection
 * @param int $requestId donation_requests ID
 * @param string|null $prevStatus Previous status (e.g. 'pending')
 * @param string $newStatus New status (e.g. 'accepted', 'in_transit', 'completed')
 * @param int|null $changedByUserId User making the change
 * @param string|null $notes Optional message or explanation
 * @return bool True on success, false on error
 */
function recordRequestStatusHistory(PDO $pdo, int $requestId, ?string $prevStatus, string $newStatus, ?int $changedByUserId, ?string $notes = null): bool
{
    try {
        $stmt = $pdo->prepare("
            INSERT INTO request_status_history (request_id, previous_status, new_status, changed_by_user_id, notes, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        return $stmt->execute([$requestId, $prevStatus, $newStatus, $changedByUserId, $notes]);
    } catch (PDOException $e) {
        // Create table automatically if missing and not inside an active transaction
        if ($e->getCode() === '42S02' && !$pdo->inTransaction()) {
            try {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS request_status_history (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        request_id INT NOT NULL,
                        previous_status VARCHAR(50) NULL,
                        new_status VARCHAR(50) NOT NULL,
                        changed_by_user_id INT NULL,
                        notes TEXT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        INDEX idx_request_id (request_id),
                        INDEX idx_created_at (created_at)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ");

                $stmt = $pdo->prepare("
                    INSERT INTO request_status_history (request_id, previous_status, new_status, changed_by_user_id, notes, created_at)
                    VALUES (?, ?, ?, ?, ?, NOW())
                ");
                return $stmt->execute([$requestId, $prevStatus, $newStatus, $changedByUserId, $notes]);
            } catch (PDOException $ex) {
                error_log("Failed to create request_status_history table: " . $ex->getMessage());
                return false;
            }
        }
        error_log("Failed to record request status history: " . $e->getMessage());
        return false;
    }
}

/**
 * Retrieve the chronological status history for a given donation request.
 *
 * @param PDO $pdo Active database connection
 * @param int $requestId donation_requests ID
 * @return array Array of status change records
 */
function getRequestStatusHistory(PDO $pdo, int $requestId): array
{
    try {
        $stmt = $pdo->prepare("
            SELECT h.*, u.name AS changed_by_name, u.role AS changed_by_role
            FROM request_status_history h
            LEFT JOIN users u ON h.changed_by_user_id = u.id
            WHERE h.request_id = ?
            ORDER BY h.created_at ASC, h.id ASC
        ");
        $stmt->execute([$requestId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Failed to fetch request status history: " . $e->getMessage());
        return [];
    }
}


// ============================================================================
// 9. Needs Goal Synchronization
// ============================================================================

/**
 * Automatically synchronize need statuses:
 * - Marks active needs with (quantity_fulfilled >= quantity_needed) as 'fulfilled'
 * - Restores fulfilled needs with (quantity_fulfilled < quantity_needed) back to 'active'
 *
 * @param PDO $pdo Active database connection
 * @return int Total number of affected rows
 */
function syncFulfilledNeeds(PDO $pdo): int
{
    try {
        $stmt1 = $pdo->prepare("
            UPDATE organization_needs 
            SET status = 'fulfilled', updated_at = NOW() 
            WHERE status = 'active' AND quantity_fulfilled >= quantity_needed AND quantity_needed > 0
        ");
        $stmt1->execute();
        $count = $stmt1->rowCount();

        $stmt2 = $pdo->prepare("
            UPDATE organization_needs 
            SET status = 'active', updated_at = NOW() 
            WHERE status = 'fulfilled' AND quantity_fulfilled < quantity_needed
        ");
        $stmt2->execute();
        $count += $stmt2->rowCount();

        return $count;
    } catch (PDOException $e) {
        error_log("Failed to sync fulfilled needs: " . $e->getMessage());
        return 0;
    }
}


// ============================================================================
// 10. Delivery Problem & Issue Management
// ============================================================================

/**
 * Retrieve all reported delivery issues and their conversation replies for a request.
 *
 * @param PDO $pdo Active database connection
 * @param int $requestId donation_requests ID
 * @return array List of delivery issues with nested 'replies'
 */
function getDeliveryIssuesForRequest(PDO $pdo, int $requestId): array
{
    try {
        $stmt = $pdo->prepare("
            SELECT i.*, u.name AS reporter_name, u.role AS reporter_user_role
            FROM delivery_issues i
            JOIN users u ON i.reporter_user_id = u.id
            WHERE i.request_id = ?
            ORDER BY i.created_at DESC
        ");
        $stmt->execute([$requestId]);
        $issues = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($issues as &$iss) {
            $stmtR = $pdo->prepare("
                SELECT r.*, u.name AS user_name
                FROM delivery_issue_replies r
                JOIN users u ON r.user_id = u.id
                WHERE r.issue_id = ?
                ORDER BY r.created_at ASC
            ");
            $stmtR->execute([$iss['id']]);
            $iss['replies'] = $stmtR->fetchAll(PDO::FETCH_ASSOC);
        }
        unset($iss);

        return $issues;
    } catch (PDOException $e) {
        error_log("Failed to fetch delivery issues: " . $e->getMessage());
        return [];
    }
}

/**
 * Report a new delivery problem or missing delivery dispute.
 *
 * @param PDO $pdo Active database connection
 * @param int $requestId donation_requests ID
 * @param int $userId Reporting user ID
 * @param string $role Reporting user role ('donor' or 'organization')
 * @param string $issueType Issue category
 * @param string $description Detailed problem description
 * @return int Inserted issue ID or 0 on failure
 */
function createDeliveryIssue(PDO $pdo, int $requestId, int $userId, string $role, string $issueType, string $description): int
{
    try {
        $stmt = $pdo->prepare("
            INSERT INTO delivery_issues (request_id, reporter_user_id, reporter_role, issue_type, description, status, created_at)
            VALUES (?, ?, ?, ?, ?, 'open', NOW())
        ");
        $stmt->execute([$requestId, $userId, $role, $issueType, $description]);
        return (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        error_log("Failed to create delivery issue: " . $e->getMessage());
        return 0;
    }
}

/**
 * Add a follow-up reply or message to an active delivery issue thread.
 *
 * @param PDO $pdo Active database connection
 * @param int $issueId delivery_issues ID
 * @param int $userId Replying user ID
 * @param string $role Replying user role ('donor' or 'organization')
 * @param string $message Reply content
 * @return bool True on success, false on error
 */
function addDeliveryIssueReply(PDO $pdo, int $issueId, int $userId, string $role, string $message): bool
{
    try {
        $stmt = $pdo->prepare("
            INSERT INTO delivery_issue_replies (issue_id, user_id, user_role, message, created_at)
            VALUES (?, ?, ?, ?, NOW())
        ");
        return $stmt->execute([$issueId, $userId, $role, $message]);
    } catch (PDOException $e) {
        error_log("Failed to add delivery issue reply: " . $e->getMessage());
        return false;
    }
}

/**
 * Mark a delivery problem as resolved.
 *
 * @param PDO $pdo Active database connection
 * @param int $issueId delivery_issues ID
 * @param string|null $resolutionNotes Optional closing notes
 * @return bool True on success, false on error
 */
function resolveDeliveryIssue(PDO $pdo, int $issueId, ?string $resolutionNotes = null): bool
{
    try {
        $stmt = $pdo->prepare("
            UPDATE delivery_issues 
            SET status = 'resolved', resolution_notes = ?, resolved_at = NOW() 
            WHERE id = ?
        ");
        return $stmt->execute([$resolutionNotes, $issueId]);
    } catch (PDOException $e) {
        error_log("Failed to resolve delivery issue: " . $e->getMessage());
        return false;
    }
}


// ============================================================================
// 11. Visual Delivery Tracking Timeline Component
// ============================================================================

/**
 * Render the visual 6-stage delivery tracking stepper, delivery information card,
 * and chronological status audit trail table for any donation request.
 *
 * @param array $req Request data array from donation_requests
 * @param array $history Chronological history from getRequestStatusHistory()
 * @return string Rendered HTML markup
 */
function renderRequestTimelineHtml(array $req, array $history): string
{
    $currentStatus = $req['status'] ?? 'pending';
    $isRejected = ($currentStatus === 'rejected');

    // Extract historical timestamps and notes
    $submittedTime = null;
    $submitterNote = $req['message'] ?? '';
    $reviewTime = null;
    $acceptedTime = null;
    $acceptedNote = null;
    $shippedTime = $req['shipped_at'] ?? null;
    $shippedNote = null;
    $deliveredTime = $req['delivered_at'] ?? null;
    $deliveredNote = null;
    $completedTime = $req['delivered_at'] ?? null;
    $rejectedTime = null;
    $rejectedNote = null;

    foreach ($history as $h) {
        if ($h['new_status'] === 'pending' && empty($submittedTime)) {
            $submittedTime = $h['created_at'];
            if (!empty($h['notes']) && empty($submitterNote)) {
                $submitterNote = $h['notes'];
            }
        }
        if ($h['new_status'] === 'accepted') {
            $acceptedTime = $h['created_at'];
            $reviewTime = $h['created_at'];
            $acceptedNote = $h['notes'] ?? $req['donor_notes'] ?? '';
        }
        if ($h['new_status'] === 'in_transit') {
            $shippedTime = $h['created_at'];
            $shippedNote = $h['notes'] ?? 'Items marked as shipped / in transit';
        }
        if ($h['new_status'] === 'delivered') {
            $deliveredTime = $h['created_at'];
            $deliveredNote = $h['notes'] ?? 'Items received & verified';
        }
        if ($h['new_status'] === 'completed') {
            $completedTime = $h['created_at'];
            if (empty($deliveredTime)) {
                $deliveredTime = $h['created_at'];
            }
            $deliveredNote = $h['notes'] ?? 'Delivery confirmed & completed';
        }
        if ($h['new_status'] === 'rejected') {
            $rejectedTime = $h['created_at'];
            $reviewTime = $h['created_at'];
            $rejectedNote = $h['notes'] ?? $req['donor_notes'] ?? '';
        }
    }

    if (empty($submittedTime)) {
        $submittedTime = $req['created_at'] ?? date('Y-m-d H:i:s');
    }
    if (in_array($currentStatus, ['accepted', 'in_transit', 'completed', 'delivered']) && empty($acceptedTime)) {
        $acceptedTime = $req['response_date'] ?? $req['updated_at'] ?? $submittedTime;
        $reviewTime = $acceptedTime;
    }
    if (in_array($currentStatus, ['in_transit', 'completed', 'delivered']) && empty($shippedTime) && !empty($req['shipped_at'])) {
        $shippedTime = $req['shipped_at'];
    }
    if (in_array($currentStatus, ['completed', 'delivered']) && empty($deliveredTime) && !empty($req['delivered_at'])) {
        $deliveredTime = $req['delivered_at'];
        $completedTime = $req['delivered_at'];
    }
    if ($currentStatus === 'rejected' && empty($rejectedTime)) {
        $rejectedTime = $req['response_date'] ?? $req['updated_at'] ?? $submittedTime;
        $reviewTime = $rejectedTime;
    }

    ob_start();
    ?>
    <div class="request-tracking-wrapper p-3 bg-light rounded-3 border">
        <!-- Header -->
        <div class="d-flex align-items-center justify-content-between mb-3 border-bottom pb-2">
            <div>
                <span class="small text-muted text-uppercase fw-semibold" style="letter-spacing:0.05em;">Delivery Tracking &
                    Lifecycle</span>
                <h6 class="mb-0 fw-bold text-dark">Request #<?= (int) $req['id'] ?></h6>
            </div>
            <div>
                <?php if ($currentStatus === 'completed'): ?>
                    <span class="badge bg-success px-3 py-1.5 rounded-pill"><i class="bi bi-check-circle-fill me-1"></i>
                        Completed</span>
                <?php elseif ($currentStatus === 'delivered'): ?>
                    <span class="badge bg-success px-3 py-1.5 rounded-pill"><i class="bi bi-box2-check-fill me-1"></i>
                        Delivered</span>
                <?php elseif ($currentStatus === 'in_transit'): ?>
                    <span class="badge bg-info text-dark px-3 py-1.5 rounded-pill"><i class="bi bi-truck me-1"></i> In
                        Transit</span>
                <?php elseif ($currentStatus === 'accepted'): ?>
                    <span class="badge bg-primary px-3 py-1.5 rounded-pill"><i class="bi bi-check2 me-1"></i> Accepted</span>
                <?php elseif ($currentStatus === 'rejected'): ?>
                    <span class="badge bg-danger px-3 py-1.5 rounded-pill"><i class="bi bi-x-circle-fill me-1"></i>
                        Declined</span>
                <?php else: ?>
                    <span class="badge bg-warning text-dark px-3 py-1.5 rounded-pill"><i class="bi bi-hourglass-split me-1"></i>
                        Pending Review</span>
                <?php endif; ?>
            </div>
        </div>

        <!-- Delivery Information Card -->
        <?php if (!empty($req['delivery_address']) || !empty($req['contact_phone']) || !empty($req['delivery_notes']) || !empty($req['scheduled_delivery_date'])): ?>
            <div class="p-3 bg-white rounded-3 border mb-3 shadow-sm">
                <div class="small fw-bold text-dark mb-2 d-flex align-items-center gap-1.5">
                    <i class="bi bi-geo-alt-fill text-gold"></i> Delivery Information Provided by Donor
                </div>
                <div class="row g-2 small text-muted">
                    <?php if (!empty($req['scheduled_delivery_date'])): ?>
                        <div class="col-md-6">
                            <span class="text-secondary fw-semibold">Expected Delivery Date & Time:</span>
                            <div class="text-dark fw-medium mt-0.5">
                                <i class="bi bi-calendar-event text-primary me-1"></i>
                                <?= date('M j, Y · g:i A', strtotime($req['scheduled_delivery_date'])) ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($req['contact_phone'])): ?>
                        <div class="col-md-6">
                            <span class="text-secondary fw-semibold">Contact Phone Number:</span>
                            <div class="text-dark fw-medium mt-0.5">
                                <a href="tel:<?= e($req['contact_phone']) ?>" class="text-dark text-decoration-none hover-gold">
                                    <i class="bi bi-telephone me-1"></i><?= e($req['contact_phone']) ?>
                                </a>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($req['delivery_address'])): ?>
                        <div class="col-md-12">
                            <span class="text-secondary fw-semibold">Delivery Location / Address:</span>
                            <div class="text-dark fw-medium mt-0.5"><?= e($req['delivery_address']) ?></div>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($req['delivery_notes'])): ?>
                        <div class="col-12 mt-2 pt-2 border-top">
                            <span class="text-secondary fw-semibold">Delivery Details / Instructions:</span>
                            <div class="text-dark mt-0.5"><?= nl2br(e($req['delivery_notes'])) ?></div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($isRejected): ?>
            <!-- Declined Workflow: Submitted -> Under Review -> Declined -->
            <div class="timeline-stepper d-flex flex-column flex-md-row justify-content-between gap-3 mb-4 position-relative">
                <div class="timeline-step flex-fill text-center p-2 rounded bg-white shadow-sm border border-success">
                    <div class="step-icon mb-1 text-success fs-4"><i class="bi bi-check-circle-fill"></i></div>
                    <div class="step-title fw-bold text-dark small">1. Request Submitted</div>
                    <div class="step-time text-muted small" style="font-size:0.75rem;">
                        <?= date('M j, Y · g:i A', strtotime($submittedTime)) ?>
                    </div>
                    <div class="step-desc text-muted mt-1" style="font-size:0.75rem;">By Donor</div>
                </div>

                <div class="timeline-step flex-fill text-center p-2 rounded bg-white shadow-sm border border-success">
                    <div class="step-icon mb-1 text-success fs-4"><i class="bi bi-check-circle-fill"></i></div>
                    <div class="step-title fw-bold text-dark small">2. Under Review</div>
                    <div class="step-time text-muted small" style="font-size:0.75rem;">
                        <?= $reviewTime ? date('M j, Y · g:i A', strtotime($reviewTime)) : 'Assessed by Org' ?>
                    </div>
                    <div class="step-desc text-muted mt-1" style="font-size:0.75rem;">By Organization</div>
                </div>

                <div class="timeline-step flex-fill text-center p-2 rounded bg-white shadow-sm border border-danger">
                    <div class="step-icon mb-1 text-danger fs-4"><i class="bi bi-x-circle-fill"></i></div>
                    <div class="step-title fw-bold text-danger small">3. Declined</div>
                    <div class="step-time text-muted small" style="font-size:0.75rem;">
                        <?= date('M j, Y · g:i A', strtotime($rejectedTime)) ?>
                    </div>
                    <div class="step-desc text-danger mt-1" style="font-size:0.75rem;">Offer not accepted</div>
                </div>
            </div>

            <?php if (!empty($rejectedNote)): ?>
                <div class="alert alert-danger mb-3 p-3 small">
                    <strong><i class="bi bi-info-circle me-1"></i> Organization Reason / Note:</strong><br>
                    <?= nl2br(e($rejectedNote)) ?>
                </div>
            <?php endif; ?>

        <?php else: ?>
            <!-- 6-Stage Delivery Tracking Workflow -->
            <?php
            $isReviewed = in_array($currentStatus, ['accepted', 'in_transit', 'delivered', 'completed']);
            $isAccepted = in_array($currentStatus, ['accepted', 'in_transit', 'delivered', 'completed']);
            $isInTransit = in_array($currentStatus, ['in_transit', 'delivered', 'completed']);
            $isDelivered = in_array($currentStatus, ['delivered', 'completed']);
            $isCompleted = ($currentStatus === 'completed');
            ?>
            <div class="timeline-stepper d-flex flex-column flex-md-row justify-content-between gap-2 mb-4 position-relative">
                <!-- Stage 1: Request Submitted -->
                <div class="timeline-step flex-fill text-center p-2 rounded bg-white shadow-sm border border-success">
                    <div class="step-icon mb-1 text-success fs-5"><i class="bi bi-check-circle-fill"></i></div>
                    <div class="step-title fw-bold text-dark small" style="font-size:0.78rem;">1. Submitted</div>
                    <div class="step-time text-muted small" style="font-size:0.72rem;">
                        <?= date('M j, Y · g:i A', strtotime($submittedTime)) ?>
                    </div>
                    <div class="step-desc text-muted mt-0.5" style="font-size:0.7rem;">By Donor</div>
                </div>

                <!-- Stage 2: Under Review -->
                <div
                    class="timeline-step flex-fill text-center p-2 rounded bg-white shadow-sm border <?= $isReviewed ? 'border-success' : 'border-warning' ?>">
                    <div class="step-icon mb-1 <?= $isReviewed ? 'text-success' : 'text-warning' ?> fs-5">
                        <i class="bi <?= $isReviewed ? 'bi-check-circle-fill' : 'bi-hourglass-split' ?>"></i>
                    </div>
                    <div class="step-title fw-bold text-dark small" style="font-size:0.78rem;">2. Under Review</div>
                    <div class="step-time text-muted small" style="font-size:0.72rem;">
                        <?= $isReviewed && $reviewTime ? date('M j, Y · g:i A', strtotime($reviewTime)) : 'In Progress' ?>
                    </div>
                    <div class="step-desc text-muted mt-0.5" style="font-size:0.7rem;">By Organization</div>
                </div>

                <!-- Stage 3: Accepted -->
                <div
                    class="timeline-step flex-fill text-center p-2 rounded bg-white shadow-sm border <?= $isAccepted ? 'border-success' : 'border-secondary' ?> <?= !$isAccepted ? 'opacity-60' : '' ?>">
                    <div class="step-icon mb-1 <?= $isAccepted ? 'text-success' : 'text-muted' ?> fs-5">
                        <i class="bi <?= $isAccepted ? 'bi-check-circle-fill' : 'bi-circle' ?>"></i>
                    </div>
                    <div class="step-title fw-bold text-dark small" style="font-size:0.78rem;">3. Accepted</div>
                    <div class="step-time text-muted small" style="font-size:0.72rem;">
                        <?= $isAccepted && $acceptedTime ? date('M j, Y · g:i A', strtotime($acceptedTime)) : 'Pending' ?>
                    </div>
                    <div class="step-desc text-muted mt-0.5" style="font-size:0.7rem;">By Organization</div>
                </div>

                <!-- Stage 4: In Transit -->
                <div
                    class="timeline-step flex-fill text-center p-2 rounded bg-white shadow-sm border <?= $isInTransit ? 'border-success' : ($currentStatus === 'accepted' ? 'border-primary' : 'border-secondary') ?> <?= !$isInTransit && $currentStatus !== 'accepted' ? 'opacity-60' : '' ?>">
                    <div
                        class="step-icon mb-1 <?= $isInTransit ? 'text-success' : ($currentStatus === 'accepted' ? 'text-primary' : 'text-muted') ?> fs-5">
                        <i class="bi <?= $isInTransit ? 'bi-truck' : 'bi-circle' ?>"></i>
                    </div>
                    <div class="step-title fw-bold text-dark small" style="font-size:0.78rem;">4. In Transit</div>
                    <div class="step-time text-muted small" style="font-size:0.72rem;">
                        <?= $isInTransit && $shippedTime ? date('M j, Y · g:i A', strtotime($shippedTime)) : 'Awaiting Shipment' ?>
                    </div>
                    <div class="step-desc text-muted mt-0.5" style="font-size:0.7rem;">By Donor</div>
                </div>

                <!-- Stage 5: Delivered -->
                <div
                    class="timeline-step flex-fill text-center p-2 rounded bg-white shadow-sm border <?= $isDelivered ? 'border-success' : ($currentStatus === 'in_transit' ? 'border-info' : 'border-secondary') ?> <?= !$isDelivered && $currentStatus !== 'in_transit' ? 'opacity-60' : '' ?>">
                    <div
                        class="step-icon mb-1 <?= $isDelivered ? 'text-success' : ($currentStatus === 'in_transit' ? 'text-info' : 'text-muted') ?> fs-5">
                        <i class="bi <?= $isDelivered ? 'bi-box2-check-fill' : 'bi-circle' ?>"></i>
                    </div>
                    <div class="step-title fw-bold text-dark small" style="font-size:0.78rem;">5. Delivered</div>
                    <div class="step-time text-muted small" style="font-size:0.72rem;">
                        <?= $isDelivered && $deliveredTime ? date('M j, Y · g:i A', strtotime($deliveredTime)) : 'Awaiting Delivery' ?>
                    </div>
                    <div class="step-desc text-muted mt-0.5" style="font-size:0.7rem;">By Organization</div>
                </div>

                <!-- Stage 6: Completed -->
                <div
                    class="timeline-step flex-fill text-center p-2 rounded bg-white shadow-sm border <?= $isCompleted ? 'border-success' : 'border-secondary' ?> <?= !$isCompleted ? 'opacity-60' : '' ?>">
                    <div class="step-icon mb-1 <?= $isCompleted ? 'text-success' : 'text-muted' ?> fs-5">
                        <i class="bi <?= $isCompleted ? 'bi-trophy-fill' : 'bi-circle' ?>"></i>
                    </div>
                    <div class="step-title fw-bold text-dark small" style="font-size:0.78rem;">6. Completed</div>
                    <div class="step-time text-muted small" style="font-size:0.72rem;">
                        <?= $isCompleted && $completedTime ? date('M j, Y · g:i A', strtotime($completedTime)) : 'Pending' ?>
                    </div>
                    <div class="step-desc text-muted mt-0.5" style="font-size:0.7rem;">Final Handover</div>
                </div>
            </div>

            <?php if (!empty($acceptedNote)): ?>
                <div class="alert alert-success mb-3 p-3 small">
                    <strong><i class="bi bi-chat-quote-fill me-1"></i> Organization Acceptance Note:</strong><br>
                    <?= nl2br(e($acceptedNote)) ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <!-- Chronological Audit Log Table -->
        <div class="history-table-wrapper mt-3 pt-2 border-top">
            <h6 class="small fw-bold text-dark mb-2"><i class="bi bi-clock-history me-1 text-gold"></i> Detailed Status
                Audit Log</h6>
            <div class="table-responsive">
                <table class="table table-sm table-bordered bg-white small mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Date & Time</th>
                            <th>Previous Status</th>
                            <th>New Status</th>
                            <th>Updated By</th>
                            <th>Notes</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($history)): ?>
                            <tr>
                                <td colspan="5" class="text-center text-muted">No historical status changes recorded yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($history as $h): ?>
                                <tr>
                                    <td class="text-nowrap"><?= date('M j, Y · g:i A', strtotime($h['created_at'])) ?></td>
                                    <td>
                                        <span
                                            class="badge bg-secondary"><?= $h['previous_status'] ? ucfirst($h['previous_status']) : 'Initial' ?></span>
                                    </td>
                                    <td>
                                        <?php
                                        $stBadge = 'bg-warning text-dark';
                                        if ($h['new_status'] === 'accepted')
                                            $stBadge = 'bg-primary';
                                        elseif ($h['new_status'] === 'in_transit')
                                            $stBadge = 'bg-info text-dark';
                                        elseif ($h['new_status'] === 'delivered')
                                            $stBadge = 'bg-success';
                                        elseif ($h['new_status'] === 'completed')
                                            $stBadge = 'bg-success';
                                        elseif ($h['new_status'] === 'rejected')
                                            $stBadge = 'bg-danger';
                                        ?>
                                        <span class="badge <?= $stBadge ?>"><?= ucfirst($h['new_status']) ?></span>
                                    </td>
                                    <td>
                                        <?= !empty($h['changed_by_name']) ? e($h['changed_by_name']) . ' (' . ucfirst($h['changed_by_role'] ?? 'user') . ')' : 'System' ?>
                                    </td>
                                    <td class="text-muted"><?= !empty($h['notes']) ? e($h['notes']) : '—' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}