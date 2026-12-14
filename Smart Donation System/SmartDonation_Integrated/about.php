<?php
/**
 * Smart Donation - About Us Page
 */

$pageTitle = 'About Us — SmartDonation';
require_once __DIR__ . '/includes/header.php';
?>

<main class="flex-grow-1">
    <!-- Hero Header -->
    <section class="bg-navy-deep text-cream py-5">
        <div class="container-xl py-4 text-center">
            <div class="eyebrow eyebrow-gold justify-content-center mb-2">
                <span class="gold-rule"></span> OUR MISSION <span class="gold-rule"></span>
            </div>
            <h1 class="display-4 fw-semibold text-cream mb-3">Connecting Generosity With Real Need</h1>
            <p class="text-cream opacity-75 fs-5 mx-auto mb-0" style="max-width: 680px;">
                SmartDonation was founded on a simple principle: every item in good condition deserves a second life in the hands of someone who truly needs it.
            </p>
        </div>
    </section>

    <!-- Mission & Vision -->
    <section class="py-5">
        <div class="container-xl py-4">
            <div class="row g-5 align-items-center">
                <div class="col-lg-6">
                    <div class="eyebrow mb-2">
                        <span class="gold-rule"></span> How it started
                    </div>
                    <h2 class="display-5 fw-semibold mb-3">Bridging the Gap in Charitable Giving</h2>
                    <p class="text-muted leading-relaxed mb-3">
                        Generous individuals often have clothes, furniture, or laptops they no longer need, while verified shelters and grassroots charities have urgent requirements for those specific items.
                    </p>
                    <p class="text-muted leading-relaxed mb-4">
                        SmartDonation bridges this gap by giving donors a clear way to list available goods or fulfill published needs, while verified charities browse listings and coordinate deliveries.
                    </p>
                    <div class="row g-3">
                        <div class="col-6">
                            <div class="border-start border-3 border-warning ps-3">
                                <div class="font-display fs-2 fw-bold text-dark">100%</div>
                                <div class="small text-muted">Identity-verified charities</div>
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="border-start border-3 border-warning ps-3">
                                <div class="font-display fs-2 fw-bold text-dark">Zero</div>
                                <div class="small text-muted">Platform transaction fees</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="custom-card p-4 bg-parchment border-0 shadow-sm">
                        <h3 class="h4 fw-semibold mb-3">Our Core Principles</h3>
                        <div class="d-flex flex-column gap-3">
                            <div class="d-flex align-items-start gap-3">
                                <div class="logo-icon-box bg-navy text-gold flex-shrink-0" style="width:36px; height:36px;">
                                    <i class="bi bi-shield-check"></i>
                                </div>
                                <div>
                                    <h5 class="h6 fw-semibold mb-1">Strict Verification</h5>
                                    <p class="small text-muted mb-0">Every charitable organization must submit government registration documents and pass administrative review before requesting goods.</p>
                                </div>
                            </div>
                            <div class="d-flex align-items-start gap-3">
                                <div class="logo-icon-box bg-navy text-gold flex-shrink-0" style="width:36px; height:36px;">
                                    <i class="bi bi-truck"></i>
                                </div>
                                <div>
                                    <h5 class="h6 fw-semibold mb-1">Transparent Delivery Tracking</h5>
                                    <p class="small text-muted mb-0">Every donation request is tracked step-by-step from submission to acceptance, transit, and confirmed delivery.</p>
                                </div>
                            </div>
                            <div class="d-flex align-items-start gap-3">
                                <div class="logo-icon-box bg-navy text-gold flex-shrink-0" style="width:36px; height:36px;">
                                    <i class="bi bi-arrow-repeat"></i>
                                </div>
                                <div>
                                    <h5 class="h6 fw-semibold mb-1">Environmental Sustainability</h5>
                                    <p class="small text-muted mb-0">Rehoming clothes, electronics, and furniture prevents thousands of reusable items from ending up in landfills.</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Verification Process Section -->
    <section class="bg-parchment py-5">
        <div class="container-xl py-4">
            <div class="text-center max-w-xl mx-auto mb-5">
                <div class="eyebrow justify-content-center mb-2">
                    <span class="gold-rule"></span> Trust & Integrity <span class="gold-rule"></span>
                </div>
                <h2 class="display-5 fw-semibold">How We Protect Our Donors</h2>
                <p class="text-muted small">Our administrative team enforces a rigorous 3-tier vetting process for every non-profit.</p>
            </div>

            <div class="row g-4">
                <div class="col-md-4">
                    <div class="custom-card p-4 h-100 text-center">
                        <div class="logo-icon-box mx-auto mb-3 bg-navy text-gold" style="width:48px; height:48px;">
                            <i class="bi bi-file-earmark-text fs-4"></i>
                        </div>
                        <h4 class="h5 fw-semibold mb-2">1. Official Documentation</h4>
                        <p class="small text-muted mb-0">Organizations must submit Ministry of Social Solidarity registration, tax exemption certificates, and board member identification.</p>
                    </div>
                </div>

                <div class="col-md-4">
                    <div class="custom-card p-4 h-100 text-center">
                        <div class="logo-icon-box mx-auto mb-3 bg-navy text-gold" style="width:48px; height:48px;">
                            <i class="bi bi-person-check fs-4"></i>
                        </div>
                        <h4 class="h5 fw-semibold mb-2">2. Manual Admin Review</h4>
                        <p class="small text-muted mb-0">Our platform administrators inspect all uploaded papers, confirm registration validity with authorities, and approve or reject applications.</p>
                    </div>
                </div>

                <div class="col-md-4">
                    <div class="custom-card p-4 h-100 text-center">
                        <div class="logo-icon-box mx-auto mb-3 bg-navy text-gold" style="width:48px; height:48px;">
                            <i class="bi bi-truck fs-4"></i>
                        </div>
                        <h4 class="h5 fw-semibold mb-2">3. End-to-End Tracking</h4>
                        <p class="small text-muted mb-0">All requests are tracked from initial offer through transit to final verified delivery, ensuring complete transparency.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>
</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
