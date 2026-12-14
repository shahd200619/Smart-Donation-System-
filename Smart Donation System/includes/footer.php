<?php
/**
 * Global Footer Component
 * Smart Donation System
 */
?>
<footer class="site-footer mt-auto">
    <div class="container-xl">
        <div class="row g-4 mb-4">
            <!-- Col 1: Brand & Bio -->
            <div class="col-lg-4 col-md-6 pe-lg-4">
                <a class="site-logo mb-3 d-inline-flex" href="<?= $baseUrl ?>index.php">
                    <span class="logo-icon-box">
                        <i class="bi bi-gift-fill"></i>
                    </span>
                    <span>Smart<span class="text-gold">Donation</span></span>
                </a>
                <p class="text-cream opacity-75 small mb-3 leading-relaxed" style="max-width: 330px;">
                    Connecting individual donors with verified charitable organizations — so every item finds the hands that need it most.
                </p>
                <div class="d-flex gap-2">
                    <a href="https://facebook.com" target="_blank" class="btn btn-sm btn-on-navy-ghost rounded-circle"><i class="bi bi-facebook text-gold"></i></a>
                    <a href="https://instagram.com" target="_blank" class="btn btn-sm btn-on-navy-ghost rounded-circle"><i class="bi bi-instagram text-gold"></i></a>
                    <a href="https://linkedin.com" target="_blank" class="btn btn-sm btn-on-navy-ghost rounded-circle"><i class="bi bi-linkedin text-gold"></i></a>
                </div>
            </div>

            <!-- Col 2: Platform Links -->
            <div class="col-lg-2 col-md-6 col-6">
                <h6 class="footer-heading">Platform</h6>
                <ul class="list-unstyled mb-0">
                    <?php if (!$user || $user['role'] !== 'donor'): ?>
                        <li><a class="footer-link" href="<?= $baseUrl ?>donations.php">Browse Donations</a></li>
                    <?php endif; ?>
                    <?php if (!$user || $user['role'] !== 'organization'): ?>
                        <li><a class="footer-link" href="<?= $baseUrl ?>needs.php">Needs Board</a></li>
                    <?php endif; ?>
                    <li><a class="footer-link" href="<?= $baseUrl ?>about.php">About Us</a></li>
                </ul>
            </div>

            <!-- Col 3: Get Started / Role Links -->
            <div class="col-lg-3 col-md-6 col-6">
                <h6 class="footer-heading"><?= $user ? 'My Account' : 'Get Started' ?></h6>
                <ul class="list-unstyled mb-0">
                    <?php if (!$user): ?>
                        <li><a class="footer-link" href="<?= $baseUrl ?>register.php">Create an Account</a></li>
                        <li><a class="footer-link" href="<?= $baseUrl ?>login.php">Sign In</a></li>
                        <li><a class="footer-link" href="<?= $baseUrl ?>register.php">List an Item</a></li>
                        <li><a class="footer-link" href="<?= $baseUrl ?>register.php?role=organization">Join as Charity</a></li>
                    <?php elseif ($user['role'] === 'donor'): ?>
                        <li><a class="footer-link" href="<?= $baseUrl ?>donor/dashboard.php">Donor Dashboard</a></li>
                        <li><a class="footer-link" href="<?= $baseUrl ?>donor/my-donations.php">My Donations</a></li>
                        <li><a class="footer-link" href="<?= $baseUrl ?>needs.php">Needs Board</a></li>
                        <li><a class="footer-link text-danger hover-gold" href="<?= $baseUrl ?>logout.php"><i class="bi bi-box-arrow-right me-1"></i>Sign Out</a></li>
                    <?php elseif ($user['role'] === 'organization'): ?>
                        <li><a class="footer-link" href="<?= $baseUrl ?>organization/dashboard.php">Organization Dashboard</a></li>
                        <li><a class="footer-link" href="<?= $baseUrl ?>organization/browse-donations.php">Browse Available Donations</a></li>
                        <li><a class="footer-link" href="<?= $baseUrl ?>organization/post-need.php">Post a Need</a></li>
                        <li><a class="footer-link" href="<?= $baseUrl ?>organization/manage-needs.php">Manage Needs</a></li>
                        <li><a class="footer-link text-danger hover-gold" href="<?= $baseUrl ?>logout.php"><i class="bi bi-box-arrow-right me-1"></i>Sign Out</a></li>
                    <?php elseif ($user['role'] === 'admin'): ?>
                        <li><a class="footer-link" href="<?= $baseUrl ?>admin/dashboard.php">Admin Console</a></li>
                        <li><a class="footer-link" href="<?= $baseUrl ?>admin/verification.php">Verification Queue</a></li>
                        <li><a class="footer-link" href="<?= $baseUrl ?>admin/users.php">Manage Users</a></li>
                        <li><a class="footer-link text-danger hover-gold" href="<?= $baseUrl ?>logout.php"><i class="bi bi-box-arrow-right me-1"></i>Sign Out</a></li>
                    <?php endif; ?>
                </ul>
            </div>

            <!-- Col 4: Contact Info -->
            <div class="col-lg-3 col-md-6">
                <h6 class="footer-heading">Contact</h6>
                <ul class="list-unstyled mb-0 small text-cream opacity-75">
                    <li class="d-flex align-items-center gap-2 mb-2.5">
                        <i class="bi bi-geo-alt text-gold"></i>
                        <span>12 Tahrir Square, Cairo</span>
                    </li>
                    <li class="d-flex align-items-center gap-2 mb-2.5">
                        <i class="bi bi-envelope text-gold"></i>
                        <a href="mailto:hello@smartdonation.org" class="text-cream text-decoration-none">hello@smartdonation.org</a>
                    </li>
                    <li class="d-flex align-items-center gap-2 mb-2.5">
                        <i class="bi bi-telephone text-gold"></i>
                        <span>+20 100 000 0000</span>
                    </li>
                    <li class="d-flex align-items-center gap-2">
                        <i class="bi bi-shield-check text-gold"></i>
                        <span>Identity-Verified Charities</span>
                    </li>
                </ul>
            </div>
        </div>

        <!-- Footer Bottom Bar -->
        <div class="footer-bottom d-flex flex-column flex-sm-row justify-content-between align-items-center gap-2">
            <div>
                © <?= date('Y') ?> SmartDonation. Promoting charity and sustainability.
            </div>
            <div class="text-cream opacity-50 fst-italic">
                Every item deserves a second home.
            </div>
        </div>
    </div>
</footer>

<!-- Bootstrap 5.3 Bundle JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<!-- Custom Main JS -->
<script src="<?= $baseUrl ?>assets/js/main.js"></script>
</body>
</html>
