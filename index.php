<?php
declare(strict_types=1);
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="description" content="JUDICIAL TRACK — Physical Case File and Document Tracking System for Salem District Judiciary. Authorised personnel only.">
    <title>JUDICIAL TRACK — Salem District Judiciary</title>
    <link rel="icon" type="image/png" href="assets/icons/salem-emblem.png">
    <link rel="stylesheet" href="assets/css/homepage.css?v=3.4">
</head>
<body class="jt-v3-body">
    <a class="jt-skip-link" href="#main-content">Skip to main content</a>

    <!-- 1. Clean Official White Header -->
    <header class="jt-header">
        <div class="jt-container jt-header-inner">
            <a class="jt-brand" href="index.php" aria-label="JUDICIAL TRACK — Salem District Judiciary">
                <img
                    class="jt-brand-mark"
                    src="assets/icons/salem-emblem.png"
                    alt="Salem District Judiciary Emblem"
                    width="48"
                    height="48"
                >
                <span class="jt-brand-text">
                    <span class="jt-brand-name">JUDICIAL TRACK</span>
                    <span class="jt-brand-sub">Salem District Judiciary</span>
                </span>
            </a>

            <a class="jt-btn jt-btn-header" href="login.php">
                <span>Staff Login</span>
                <svg class="jt-btn-arrow" viewBox="0 0 20 20" width="16" height="16" fill="none" aria-hidden="true">
                    <path d="M4 10H16M11 5L16 10L11 15" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </a>
        </div>
    </header>

    <main id="main-content" class="jt-main">
        <!-- 2. Airy Bright Official Hero Card with Circular Arch Visual -->
        <section class="jt-hero-section" aria-labelledby="hero-heading">
            <div class="jt-container">
                <div class="jt-hero-surface">
                    <div class="jt-hero-copy">
                        <p class="jt-eyebrow">Salem District Judiciary</p>

                        <h1 class="jt-hero-title" id="hero-heading">
                            <span class="jt-title-primary">JUDICIAL TRACK</span>
                            <span class="jt-title-secondary">Judicial File Tracking System</span>
                        </h1>

                        <p class="jt-hero-desc">
                            Secure QR-based tracking of physical case files, documents and their movement across court sections.
                        </p>

                        <div class="jt-hero-cta">
                            <a class="jt-btn jt-btn-primary" href="login.php">
                                <span>Staff Login</span>
                                <svg class="jt-btn-arrow" viewBox="0 0 20 20" width="18" height="18" fill="none" aria-hidden="true">
                                    <path d="M4 10H16M11 5L16 10L11 15" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                            </a>
                        </div>
                    </div>

                    <div class="jt-hero-media">
                        <div class="jt-arch-circle-ring">
                            <div class="jt-arch-circle">
                                <img
                                    src="assets/images/salem-court-arch.jpg"
                                    alt="Integrated Court Complex, Salem entrance arch."
                                    width="1408"
                                    height="928"
                                    decoding="async"
                                >
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- 3. Clean Minimal Feature Highlights -->
        <section class="jt-features" aria-label="Core capabilities">
            <div class="jt-container">
                <div class="jt-cards-grid">
                    <article class="jt-card">
                        <div class="jt-card-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none">
                                <rect x="3.5" y="3.5" width="6.5" height="6.5" rx="1.2" stroke="currentColor" stroke-width="1.75"/>
                                <rect x="14" y="3.5" width="6.5" height="6.5" rx="1.2" stroke="currentColor" stroke-width="1.75"/>
                                <rect x="3.5" y="14" width="6.5" height="6.5" rx="1.2" stroke="currentColor" stroke-width="1.75"/>
                                <path d="M14 14H17V17H14V14ZM20.5 14V17.5M14 20.5H20.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </div>
                        <div class="jt-card-body">
                            <h2 class="jt-card-title">QR-Based Tracking</h2>
                            <p class="jt-card-desc">Identify case bundles and individual documents using unique QR codes.</p>
                        </div>
                    </article>

                    <article class="jt-card">
                        <div class="jt-card-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none">
                                <path d="M4 8.5H17.5M14 5L17.5 8.5L14 12" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                                <path d="M20 15.5H6.5M10 12L6.5 15.5L10 19" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </div>
                        <div class="jt-card-body">
                            <h2 class="jt-card-title">File Movement</h2>
                            <p class="jt-card-desc">Track physical dispatch and receipt across authorised court sections.</p>
                        </div>
                    </article>

                    <article class="jt-card">
                        <div class="jt-card-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none">
                                <path d="M12 7.5V12L15 14" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                                <circle cx="12" cy="12" r="8" stroke="currentColor" stroke-width="1.75"/>
                                <path d="M4.5 5.5L4 8.8L7.3 9" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </div>
                        <div class="jt-card-body">
                            <h2 class="jt-card-title">Custody History</h2>
                            <p class="jt-card-desc">View recorded file locations and movement history.</p>
                        </div>
                    </article>
                </div>
            </div>
        </section>
    </main>

    <!-- 4. Minimal Institutional Footer -->
    <footer class="jt-footer">
        <div class="jt-container jt-footer-inner">
            <p class="jt-footer-title">JUDICIAL TRACK &middot; <span class="jt-footer-sub">Physical Case File and Document Tracking</span></p>
            <p class="jt-footer-copy">&copy; <?= date('Y') ?> Salem District Judiciary &middot; Authorised Personnel Only</p>
        </div>
    </footer>

    <script src="assets/js/homepage.js?v=3.0" defer></script>
</body>
</html>
