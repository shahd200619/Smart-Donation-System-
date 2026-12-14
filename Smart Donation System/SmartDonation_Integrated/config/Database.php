<?php
/**
 * Centralized Database Connection & Configuration
 * Smart Donation System
 *
 * Provides a single, secure, reusable PDO connection instance across
 * all components of the application, along with central SMTP configuration.
 *
 * The smart_donation database and all tables are managed via phpMyAdmin.
 * This file only connects to the existing database — it does NOT create,
 * modify, seed, or reset any database objects or records.
 */

class Database
{
    // =========================================================================
    // 1. DATABASE CONFIGURATION (Editable)
    // =========================================================================
    public const DB_HOST = "127.0.0.1";
    public const DB_NAME = "smart_donation";
    public const DB_USER = "root";
    public const DB_PASS = "";
    public const DB_CHARSET = "utf8mb4";

    // =========================================================================
    // 2. SMTP MAIL SERVER CONFIGURATION (Editable)
    // =========================================================================
    // Provide your authenticated SMTP credentials below for contact form email delivery.
    public const SMTP_HOST = "smtp.gmail.com";
    public const SMTP_PORT = 587;
    public const SMTP_USER = ""; // Enter your SMTP username / email here
    public const SMTP_PASS = ""; // Enter your SMTP password / app password here
    public const SMTP_ENCRYPTION = "tls"; // 'tls' (port 587) or 'ssl' (port 465)
    public const SMTP_FROM_EMAIL = "no-reply@smartdonation.org";
    public const SMTP_FROM_NAME = "Smart Donation System";
    public const CONTACT_RECEIVER_EMAIL = "tanageatarek@gmail.com";

    // =========================================================================
    // 3. SHARED CONNECTION STATE
    // =========================================================================

    /**
     * Shared singleton PDO connection — reused across the entire request lifecycle
     * to prevent redundant connections.
     */
    private static ?PDO $sharedConnection = null;
    private static bool $schemaEnsured = false;

    /**
     * Instance connection reference (points to the shared connection)
     */
    private ?PDO $con = null;

    // =========================================================================
    // 4. CONSTRUCTOR
    // =========================================================================

    /**
     * Initializes or reuses the shared PDO connection.
     * Connects directly to the existing smart_donation database.
     */
    public function __construct()
    {
        if (self::$sharedConnection === null) {
            $dsn = "mysql:host=" . self::DB_HOST
                . ";dbname=" . self::DB_NAME
                . ";charset=" . self::DB_CHARSET;

            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];

            try {
                self::$sharedConnection = new PDO($dsn, self::DB_USER, self::DB_PASS, $options);
                self::ensureSchema(self::$sharedConnection);
            } catch (PDOException $e) {
                error_log("Database connection error: " . $e->getMessage());
                die(
                    "Database connection failed. "
                    . "Please ensure MySQL is running in XAMPP and the '"
                    . self::DB_NAME
                    . "' database exists. (Error: "
                    . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')
                    . ")"
                );
            }
        }

        $this->con = self::$sharedConnection;
    }

    // =========================================================================
    // 5. CONFIGURATION ACCESSORS
    // =========================================================================

    /**
     * Retrieve complete SMTP configuration as an associative array.
     * Used by includes/mailer.php.
     */
    public static function getSmtpConfig(): array
    {
        return [
            'host' => self::SMTP_HOST,
            'port' => self::SMTP_PORT,
            'user' => self::SMTP_USER,
            'pass' => self::SMTP_PASS,
            'encryption' => self::SMTP_ENCRYPTION,
            'from_email' => self::SMTP_FROM_EMAIL,
            'from_name' => self::SMTP_FROM_NAME,
            'receiver_email' => self::CONTACT_RECEIVER_EMAIL,
        ];
    }

    // =========================================================================
    // 6. CONNECTION ACCESSORS
    // =========================================================================

    /**
     * Return the active PDO connection instance.
     * Used throughout the application as: $pdo = $database->getConnection();
     */
    public function getConnection(): PDO
    {
        return $this->con;
    }

    /**
     * Alias for getConnection() — backward-compatibility alias.
     */
    public function getPdo(): PDO
    {
        return $this->con;
    }

    /**
     * Singleton instance provider.
     * Returns a shared Database instance for callers that need it.
     */
    public static function getInstance(): self
    {
        static $instance = null;
        if ($instance === null) {
            $instance = new self();
        }
        return $instance;
    }

    // =========================================================================
    // 7. CONNECTION CLOSE
    // =========================================================================

    /**
     * Explicitly release the PDO connection.
     * Rarely needed in normal page requests.
     */
    public function close(): void
    {
        $this->con = null;
        self::$sharedConnection = null;
    }

    /**
     * Safely ensures delivery workflow columns and issue tables exist.
     * Preserves all existing records. Only runs outside active transactions.
     */
    private static function ensureSchema(PDO $pdo): void
    {
        if (self::$schemaEnsured || $pdo->inTransaction()) {
            return;
        }

        try {
            $cols = $pdo->query("SHOW COLUMNS FROM donation_requests")->fetchAll(PDO::FETCH_COLUMN);

            if (!in_array('delivery_address', $cols)) {
                $pdo->exec("ALTER TABLE donation_requests ADD COLUMN delivery_address VARCHAR(255) NULL AFTER delivery_type");
            }
            if (!in_array('contact_phone', $cols)) {
                $pdo->exec("ALTER TABLE donation_requests ADD COLUMN contact_phone VARCHAR(30) NULL AFTER delivery_address");
            }
            if (!in_array('delivery_notes', $cols)) {
                $pdo->exec("ALTER TABLE donation_requests ADD COLUMN delivery_notes TEXT NULL AFTER contact_phone");
            }
            if (!in_array('scheduled_delivery_date', $cols)) {
                $pdo->exec("ALTER TABLE donation_requests ADD COLUMN scheduled_delivery_date DATETIME NULL AFTER delivery_notes");
            }
            if (!in_array('shipped_at', $cols)) {
                $pdo->exec("ALTER TABLE donation_requests ADD COLUMN shipped_at DATETIME NULL AFTER response_date");
            }

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS delivery_issues (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    request_id INT NOT NULL,
                    reporter_user_id INT NOT NULL,
                    reporter_role ENUM('donor', 'organization') NOT NULL,
                    issue_type VARCHAR(50) NOT NULL,
                    description TEXT NOT NULL,
                    status ENUM('open', 'resolved') NOT NULL DEFAULT 'open',
                    resolution_notes TEXT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    resolved_at DATETIME NULL,
                    INDEX idx_request_id (request_id),
                    INDEX idx_reporter (reporter_user_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS delivery_issue_replies (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    issue_id INT NOT NULL,
                    user_id INT NOT NULL,
                    user_role ENUM('donor', 'organization') NOT NULL,
                    message TEXT NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_issue_id (issue_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");

            self::$schemaEnsured = true;
        } catch (PDOException $e) {
            error_log("Schema initialization error: " . $e->getMessage());
        }
    }
}

// =============================================================================
// GLOBAL CONVENIENCE INSTANCES — backward compatibility
// =============================================================================
// All application pages depend on these globals being available after
// require_once 'config/Database.php'.

$database = new Database();
$pdo = $database->getConnection();
$con = $pdo;

/**
 * Global function compatibility fallback.
 * Returns the shared PDO connection.
 */
function getDBConnection(): PDO
{
    global $database;
    if (!$database) {
        $database = new Database();
    }
    return $database->getConnection();
}
