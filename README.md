# Smart Donation — Full-Stack Web Application

Smart Donation is a university-grade web platform that connects generous individual donors with verified charitable organizations that need those items.

The system enforces identity verification for charities and provides complete lifecycle tracking from offer to delivery.

---

## 1. Project Description

Smart Donation provides:
- **For Donors:** Publish available items (clothes, books, furniture, electronics, toys, food supplies, medical and school supplies), manage listings, receive organization requests, approve or decline requests, track delivery, view impact history, and receive real-time notifications.
- **For Charitable Organizations:** Register an organization, upload official legal verification documents, publish specific organizational needs, browse available items, and submit item requests (strictly gated by administrative verification).
- **For Administrators:** Platform oversight console, identity verification queue to review official documents and approve/reject non-profits, user management (suspend/activate accounts), category taxonomy management, and comprehensive reporting and statistics.

---

## 2. Design System & Visual Identity

The frontend faithfully reproduces the design from [Kindred Goods Match](https://kindred-goods-match.lovable.app/) created in Lovable, preserving:
- **Typography:** Display headings in *Cormorant Garamond* (serif) paired with clean UI text in *Fira Sans* (sans-serif).
- **Color Palette:**
  - Deep Navy: `#0d1726` / `#15253e`
  - Warm Gold Accent: `#d99b26` / `#e5a84b`
  - Warm Cream / Background: `#faf7f2` / `#f9f7f2`
  - Parchment: `#f4efe6`
- **Component Styling:** Split-screen authentication layouts, stat metric cards, pill badges, and category cards.
- **Preserved Assets:** All original user screenshots and category images in `images/` remain untouched.

---

## 3. Technologies Used

- **Frontend:** HTML5, CSS3, JavaScript (ES6+), Bootstrap 5.3, Bootstrap Icons 1.11, Google Fonts (*Cormorant Garamond* & *Fira Sans*).
- **Backend:** Native PHP 8.2+ (PHP 8.0+ compatible), PHP Sessions, PDO (PHP Data Objects), prepared statements for SQL injection prevention, CSRF token validation, password hashing via `password_hash()` and `password_verify()` (BCrypt).
- **Database:** MySQL 5.7+ / 8.0+ (InnoDB, UTF-8 `utf8mb4_unicode_ci`), compatible with phpMyAdmin and XAMPP.

---

## 4. Project Structure

```
Smart Donation System/
├── assets/
│   ├── css/
│   │   └── style.css                 # Master Lovable design stylesheet
│   ├── js/
│   │   └── main.js                   # Client-side scripts (role switcher, filters, previews)
│   └── images/
│       ├── categories/               # Category imagery (clothing, books, furniture, etc.)
│       ├── donations/                # Donation listing photography
│       ├── default/                  # Default user avatars and SVGs
│       └── hero.jpg                  # Hero section background photo
├── config/
│   └── database.php                  # PDO database connection configuration
├── includes/
│   ├── auth.php                      # Session management & role-based access guards
│   ├── functions.php                 # Helpers, CSRF, file uploads, tracking timeline
│   ├── header.php                    # Global HTML head & navigation header
│   ├── navbar.php                    # Role-sensitive navigation bar
│   └── footer.php                    # 4-column footer matching Lovable reference
├── database/
│   └── smart_donation.sql            # Master database schema and seed data
├── uploads/
│   ├── donations/                    # Donor uploaded item photos
│   ├── documents/                    # Charity verification documents (PDF/images)
│   └── avatars/                      # User profile avatars
│
├── index.php                         # 1. Public Home Page
├── donations.php                     # 2. Browse Donations (Search, filters, pagination)
├── donation-details.php              # 3. Donation Details & Request Submission
├── needs.php                         # 4. Live Needs Board (Urgency filters)
├── organization-details.php          # 5. Public Organization Profile & Needs
├── about.php                         # 6. About Us & Trust & Verification
├── contact.php                       # 7. Contact Us Form & Office Details
├── login.php                         # 8. Split-Screen Sign In
├── register.php                      # 9. Split-Screen Registration (Donor & Org)
├── register-organization.php         # 10. Organization Registration Shortcut
├── forgot-password.php               # 11. Password Reset & Recovery
├── logout.php                        # Secure Session Logout
│
├── donor/
│   ├── dashboard.php                 # 12. Donor Dashboard (Metrics, listings, incoming requests)
│   ├── my-donations.php              # 13. My Donations Management
│   ├── add-donation.php              # 14. List New Item (Multi-image upload)
│   ├── edit-donation.php             # 15. Edit Donation Details
│   ├── delete-donation.php           # 16. Delete Donation Action
│   ├── requests.php                  # 17. Manage Requests (Accept / Decline / Status)
│   ├── history.php                   # 18. Donation Impact History
│   ├── notifications.php             # 19. Donor Notification Center
│   ├── profile.php                   # 20. Donor Profile View
│   └── edit-profile.php              # 21. Edit Profile & Password
│
├── organization/
│   ├── dashboard.php                 # 22. Organization Dashboard (Published needs, requests)
│   ├── browse-donations.php          # 23. Browse Available Donations
│   ├── donation-details.php          # 24. Donation Details & Request Flow
│   ├── my-requests.php               # 25. Track Submitted Requests (Status & Handover)
│   ├── post-need.php                 # 26. Post New Organizational Need
│   ├── manage-needs.php              # 27. Manage Needs & Find Compatible Items
│   ├── edit-profile.php              # 28. Edit Charity Profile & Causes
│   ├── verification-status.php       # 29. Verification Status & Document Uploads
│   └── notifications.php             # 30. Organization Notification Center
│
├── admin/
│   ├── dashboard.php                 # 31. Admin Console / Platform Oversight
│   ├── users.php                     # 32. Manage All Users (Suspend/Activate)
│   ├── donors.php                    # 33. Manage Donors Specifically
│   ├── organizations.php             # 34. Manage Charities Directory
│   ├── verification.php              # 35. Verification Queue (Inspect docs, Approve/Reject)
│   ├── donations.php                 # 36. Manage Platform Donations
│   ├── needs.php                     # 37. Manage Organizational Needs
│   ├── requests.php                  # 38. Monitor All Requests Across Platform
│   ├── categories.php                # 39. Categories Taxonomy CRUD
│   ├── reports.php                   # 40. Platform Reports, Distribution & Audit Trail
│   ├── profile.php                   # 41. Administrator Credentials & Security
│   └── login.php                     # Admin Login Shortcut
│
└── uploads/                           # User uploaded files (auto-created)
```

---

## 5. XAMPP Setup & Installation Guide

### Step 1: Copy Project to XAMPP
Copy the `Smart Donation System` directory into your XAMPP web root:
- Destination: `C:\xampp\htdocs\smart-donation\` (or keep in your existing folder).

### Step 2: Start Apache and MySQL
1. Open the **XAMPP Control Panel**.
2. Click **Start** next to **Apache**.
3. Click **Start** next to **MySQL**.

### Step 3: Import Database via phpMyAdmin
1. Open your browser and navigate to: `http://localhost/phpmyadmin/`.
2. Click on the **Databases** tab.
3. In the "Create database" box, type: `smart_donation` and click **Create** (Collation: `utf8mb4_unicode_ci`).
4. Click on the newly created `smart_donation` database in the left sidebar.
5. Click on the **Import** tab in the top navigation.
6. Click **Choose File** and select `smart_donation.sql` (found in the `database/` folder).
7. Scroll to the bottom and click **Import**.
8. A message will confirm: *Import has been successfully finished, 11 tables created with initial records.*

### Step 4: Verify Database Configuration
The database connection settings are stored in `config/database.php`:
```php
define('DB_HOST', '127.0.0.1');
define('DB_NAME', 'smart_donation');
define('DB_USER', 'root');
define('DB_PASS', '');       // Default XAMPP has no password
define('DB_CHARSET', 'utf8mb4');
```
If your local MySQL uses a custom password or port, edit `config/database.php` accordingly.

### Step 5: Launch the Application
Open your web browser and navigate to:
- `http://localhost/smart-donation/` (or `http://localhost/Smart%20Donation%20System/`)
- Or if using PHP CLI server: `php -S localhost:8000` -> open `http://localhost:8000/`.

---

## 6. Pre-Configured Test Accounts & Credentials

For testing and university grading, all test accounts share the same master password:

> **Universal Password for All Test Accounts:** `Password123!`

| Role | Name | Email Address | Status | Notes |
| :--- | :--- | :--- | :--- | :--- |
| **Admin** | System Administrator | `admin@smartdonation.org` | Active | Full platform oversight, verification approvals, analytics |
| **Donor** | Yasmin Ahmed | `yasmin@example.com` | Active | Has active listings (Winter Coats, Backpacks), pending requests |
| **Donor** | Omar Hassan | `omar@example.com` | Active | Has listings for Storybooks and Refurbished Laptops |
| **Organization** | Barakat Foundation | `barakat@example.com` | **Approved** | Verified charity in Old Cairo. Can request items and post needs |
| **Organization** | Al-Amal Learning Center | `alamal@example.com` | **Approved** | Verified charity in Heliopolis. Focuses on education and literacy |
| **Organization** | Future Gates School Trust | `futuregates@example.com` | **Pending** | Under review in the Admin Verification Queue with 3 documents |
| **Organization** | Nour Food Bank | `nourfood@example.com` | **Pending** | Under review in the Admin Verification Queue with 2 documents |

---

## 7. Key Features & Workflows to Test

### 1. Donor Workflow
1. Sign in as `yasmin@example.com` (`Password123!`).
2. Visit **Donor Dashboard**: observe live stat cards, active listings, and incoming requests.
3. Click **+ List a new item**: upload item details and multiple photos so verified organizations can browse and request them.
4. Go to **Incoming Requests**: click **Accept** on a pending request. The listing status updates to *Reserved* and the charity receives an acceptance notification.
5. In **My Requests**, mark accepted items as *In Transit* and *Delivered*.

### 2. Charitable Organization Workflow
1. Sign in as `barakat@example.com` (`Password123!`).
2. Visit **Organization Dashboard**: view metrics, open needs, and recent item requests.
3. Browse donations in **Browse Donations**: filter by category or keyword to find available items.
4. Click on any item to view its details and click **Request Donation**. Specify needed quantity, delivery preference, and message.
5. Visit **Post a Need**: publish a new urgent requirement (e.g., clothing, school supplies, food) to the Needs Board.

### 3. Verification Enforcement Workflow
1. Sign in as `futuregates@example.com` (`Password123!`).
2. Visit **Verification Status**: observe the *Application Under Review* banner and the uploaded registration documents.
3. Try requesting an item on `donation-details.php`: the system will disable the button and indicate that only approved charities can request donations.
4. Sign in as `admin@smartdonation.org` (`Password123!`).
5. In the **Platform Oversight** dashboard, review the pending application in the **Verification Queue**, inspect the documents, and click **Approve**.
6. Switch back to the organization account: the charity is now *Verified* and can immediately request donations!

### 4. Admin Management Console
1. View the **Admin Dashboard** (`admin/dashboard.php`).
2. Manage users in **Manage Users**: search, filter, and test the **Suspend** / **Activate** toggle.
3. Explore **Donation Categories**: add a new category with an icon and photo.
4. Visit **Reports & Statistics**: view dynamic category volume progress meters, regional breakdowns, and the audit trail.

---

## 8. Security Implementations

- **Prepared Statements (PDO):** 100% of database queries use parameterized prepared statements, preventing SQL injection.
- **Cross-Site Scripting (XSS) Prevention:** Output escaping via `htmlspecialchars()` using the `e()` helper function on all user-supplied data.
- **CSRF Protection:** Cryptographic anti-CSRF tokens generated per session and validated on all POST form submissions.
- **Session Security:** Strict session regeneration upon login via `session_regenerate_id(true)`.
- **Role-Based Access Control (RBAC):** Backend permission guards (`requireLogin()`, `requireDonor()`, `requireOrganization()`, `requireAdmin()`) run server-side on every request.
- **File Upload Protection:** Strict validation of MIME types, file extensions, and file sizes for both item photos and charity documents.

---

## 9. Academic Project Verification Checklist

- [x] Full Frontend and Backend integration (Zero static mockups or fake buttons).
- [x] Exact reproduction of Lovable design system and color palette.
- [x] Complete MySQL relational database with 11 tables, foreign keys, and indexes.
- [x] 40+ fully implemented, connected pages across Public, Donor, Organization, and Admin roles.
- [x] Organization verification document submission and admin review queue.
- [x] Notification center and system activity audit trail.
- [x] Tested and verified under native PHP and MySQL / phpMyAdmin.
