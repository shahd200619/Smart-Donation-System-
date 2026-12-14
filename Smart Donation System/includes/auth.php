<?php
/**
 * ============================================================================
 * Smart Donation System - Authentication & Role Authorization
 * ============================================================================
 *
 * This file handles user sessions, authentication status checks, role-based
 * access control, and organization verification enforcement.
 *
 * Roles supported:
 *  - 'donor': Individual donors who list items and fulfill organization needs.
 *  - 'organization': Charitable entities that post needs and request donations.
 *  - 'admin': System administrators who manage users, listings, and verifications.
 * ============================================================================
 */

require_once __DIR__ . '/functions.php';

// ============================================================================
// 1. Session & Authentication State Helpers
// ============================================================================

/**
 * Check whether a user is currently signed in.
 *
 * @return bool True if logged in, false if guest
 */
function isLoggedIn(): bool {
    return !empty($_SESSION['user_id']);
}

/**
 * Retrieve the current authenticated user's session profile as an associative array.
 *
 * @return array|null Array with user details (id, name, email, role, city, avatar), or null if guest
 */
function currentUser(): ?array {
    if (!isLoggedIn()) {
        return null;
    }
    return [
        'id'     => (int)$_SESSION['user_id'],
        'name'   => $_SESSION['user_name'] ?? '',
        'email'  => $_SESSION['user_email'] ?? '',
        'role'   => $_SESSION['user_role'] ?? 'donor',
        'city'   => $_SESSION['user_city'] ?? '',
        'avatar' => !empty($_SESSION['user_avatar']) ? $_SESSION['user_avatar'] : 'avatar.svg',
    ];
}

/**
 * Get the role string of the currently logged-in user.
 *
 * @return string|null 'donor', 'organization', 'admin', or null if not logged in
 */
function userRole(): ?string {
    return $_SESSION['user_role'] ?? null;
}

/**
 * Check whether the current user holds a specific role.
 *
 * @param string $role Role to check ('donor', 'organization', 'admin')
 * @return bool True if user is logged in and has the requested role
 */
function hasRole(string $role): bool {
    return isLoggedIn() && userRole() === $role;
}

/**
 * Shorthand: Check if current user is an administrator.
 */
function isAdmin(): bool {
    return hasRole('admin');
}

/**
 * Shorthand: Check if current user is an individual donor.
 */
function isDonor(): bool {
    return hasRole('donor');
}

/**
 * Shorthand: Check if current user is an organization representative.
 */
function isOrganization(): bool {
    return hasRole('organization');
}


// ============================================================================
// 2. Route Protection & Access Guards
// ============================================================================

/**
 * Enforce authentication. Redirects unauthenticated guests to login.php.
 *
 * @param string|null $redirectAfter Optional relative page path to return to after login
 */
function requireLogin(?string $redirectAfter = null): void {
    if (!isLoggedIn()) {
        setFlashMessage('warning', 'Please sign in to access that page.');
        $target = $redirectAfter ? '?redirect=' . urlencode($redirectAfter) : '';
        header("Location: " . getBaseUrl() . "login.php" . $target);
        exit;
    }
}

/**
 * Enforce a specific user role. Denies access and redirects if role mismatch.
 *
 * @param string $requiredRole Required role ('donor', 'organization', or 'admin')
 */
function requireRole(string $requiredRole): void {
    requireLogin();
    if (userRole() !== $requiredRole) {
        setFlashMessage('danger', 'Access denied. You do not have permission to view that page.');
        header("Location: " . getBaseUrl() . "index.php");
        exit;
    }
}

/**
 * Shorthand guard: Require the logged-in user to be a Donor.
 */
function requireDonor(): void {
    requireRole('donor');
}

/**
 * Shorthand guard: Require the logged-in user to be an Organization.
 */
function requireOrganization(): void {
    requireRole('organization');
}

/**
 * Shorthand guard: Require the logged-in user to be an Administrator.
 */
function requireAdmin(): void {
    if (!isLoggedIn() || userRole() !== 'admin') {
        setFlashMessage('danger', 'Administrator privileges required.');
        header("Location: " . getBaseUrl() . "login.php");
        exit;
    }
}


// ============================================================================
// 3. Organization Verification Enforcement
// ============================================================================

/**
 * Require a logged-in organization to be verified and approved by an administrator.
 * Redirects pending or rejected organizations to their verification status dashboard.
 *
 * @param PDO $pdo Active database connection
 * @return array|null Organization database record
 */
function requireVerifiedOrganization(PDO $pdo): ?array {
    requireOrganization();
    $currUser = currentUser();
    $org = getOrganizationRecord((int)$currUser['id'], $pdo);
    
    if (!$org) {
        setFlashMessage('danger', 'Organization record not found.');
        header("Location: " . getBaseUrl() . "login.php");
        exit;
    }

    if ($org['verification_status'] === 'rejected') {
        setFlashMessage('danger', 'Your organization verification was rejected. Organizations with rejected verification status cannot perform protected organization actions. Please submit updated documents or contact an administrator.');
        header("Location: " . getBaseUrl() . "organization/verification-status.php");
        exit;
    }

    if ($org['verification_status'] !== 'approved') {
        setFlashMessage('warning', 'Your organization account is currently pending administrator verification. Please wait for Admin approval before accessing protected organization operations.');
        header("Location: " . getBaseUrl() . "organization/verification-status.php");
        exit;
    }

    return $org;
}

/**
 * Check if an organization user account is approved by admin.
 *
 * @param int $userId Users table ID
 * @param PDO $pdo Active database connection
 * @return bool True if verification_status is 'approved'
 */
function isOrganizationVerified(int $userId, PDO $pdo): bool {
    $stmt = $pdo->prepare("SELECT verification_status FROM organizations WHERE user_id = ?");
    $stmt->execute([$userId]);
    $res = $stmt->fetch();
    return $res && ($res['verification_status'] === 'approved');
}

/**
 * Check if an organization user account has been rejected by admin.
 *
 * @param int $userId Users table ID
 * @param PDO $pdo Active database connection
 * @return bool True if verification_status is 'rejected'
 */
function isOrganizationRejected(int $userId, PDO $pdo): bool {
    $stmt = $pdo->prepare("SELECT verification_status FROM organizations WHERE user_id = ?");
    $stmt->execute([$userId]);
    $res = $stmt->fetch();
    return $res && ($res['verification_status'] === 'rejected');
}

/**
 * Fetch the organization record from the organizations table for a specific user ID.
 *
 * @param int $userId Users table ID
 * @param PDO $pdo Active database connection
 * @return array|null Organization associative record or null
 */
function getOrganizationRecord(int $userId, PDO $pdo): ?array {
    $stmt = $pdo->prepare("SELECT * FROM organizations WHERE user_id = ?");
    $stmt->execute([$userId]);
    $org = $stmt->fetch();
    return $org ?: null;
}


// ============================================================================
// 4. Session Login & Logout Management
// ============================================================================

/**
 * Populate session variables upon successful user authentication.
 * Automatically regenerates session ID to prevent session fixation.
 *
 * @param array $user User database record from users table
 */
function loginUser(array $user): void {
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['user_city'] = $user['city'] ?? '';
    $_SESSION['user_avatar'] = !empty($user['avatar']) ? $user['avatar'] : 'avatar.svg';
    
    // Regenerate session ID for security
    session_regenerate_id(true);
}

/**
 * Log out the current user, clear all session data, and invalidate the session cookie.
 */
function logoutUser(): void {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(), 
            '', 
            time() - 42000,
            $params["path"], 
            $params["domain"],
            $params["secure"], 
            $params["httponly"]
        );
    }
    session_destroy();
}
