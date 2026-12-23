<?php
declare(strict_types=1);
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="description" content="JUDICIAL TRACK — Physical Case File and Document Tracking System for Salem District Judiciary. Authorised personnel only.">
    <title>JUDICIAL TRACK — Salem District Judiciary</title>
    <link rel="icon" type="image/svg+xml" href="assets/icons/brand-mark.svg">
    <link rel="stylesheet" href="assets/css/homepage.css">
</head>
<body class="jt-home-body">
    <a class="jt-skip-link" href="#main-content">Skip to main content</a>

    <!-- 1. Professional Compact Header -->
    <header class="jt-header">
        <div class="jt-container jt-header-inner">
            <a class="jt-brand" href="index.php" aria-label="JUDICIAL TRACK — Salem District Judiciary">
                <img
                    class="jt-brand-mark"
                    src="assets/icons/brand-mark.svg"
                    alt=""
                    width="40"
                    height="40"
                >
                <span class="jt-brand-text">
                    <span class="jt-brand-name">JUDICIAL TRACK</span>
                    <span class="jt-brand-sub">Salem District Judiciary</span>
                </span>
            </a>

            <a class="jt-btn jt-btn-header" href="login.php">
                <span>Staff Login</span>
                <svg class="jt-btn-arrow" viewBox="0 0 20 20" width="16" height="16" fill="none" aria-hidden="true">
                    <path d="M4.5 10H15.5M11 5.5L15.5 10L11 14.5" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </a>
        </div>
    </header>

    <main id="main-content" class="jt-main">
        <!-- 2. Main Hero Section -->
        <section class="jt-hero" aria-labelledby="hero-heading">
            <div class="jt-container jt-hero-grid">
                <div class="jt-hero-content">
                    <p class="jt-eyebrow">
                        <span class="jt-eyebrow-rule" aria-hidden="true"></span>
                        SALEM DISTRICT JUDICIARY
                    </p>

                    <h1 class="jt-hero-title" id="hero-heading">
                        Judicial File<br>Tracking System
                    </h1>

                    <p class="jt-hero-subtitle">
                        Secure QR-based tracking of physical case files, documents and their movement across court sections.
                    </p>

                    <div class="jt-hero-action">
                        <a class="jt-btn jt-btn-primary" href="login.php">
                            <span>Staff Login</span>
                            <svg class="jt-btn-arrow" viewBox="0 0 20 20" width="18" height="18" fill="none" aria-hidden="true">
                                <path d="M4 10H16M11.2 5L16.2 10L11.2 15" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </a>
                    </div>
                </div>

                <div class="jt-hero-visual">
                    <img
                        class="jt-hero-svg"
                        src="assets/images/hero-judicial-portal.svg"
                        alt="Classical courthouse architecture, balanced scales of justice, and organised physical case files with subtle QR-inspired geometric markings."
                        width="600"
                        height="460"
                        decoding="async"
                    >
                </div>
            </div>
        </section>

        <!-- 3. Compact Feature Highlights -->
        <section class="jt-features" aria-label="System highlights">
            <div class="jt-container">
                <div class="jt-features-strip">
                    <article class="jt-feature-item">
                        <div class="jt-feature-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none">
                                <rect x="3.5" y="3.5" width="6.5" height="6.5" rx="1.2" stroke="currentColor" stroke-width="1.75"/>
                                <rect x="14" y="3.5" width="6.5" height="6.5" rx="1.2" stroke="currentColor" stroke-width="1.75"/>
                                <rect x="3.5" y="14" width="6.5" height="6.5" rx="1.2" stroke="currentColor" stroke-width="1.75"/>
                                <path d="M14 14H17V17H14V14ZM20.5 14V17.5M14 20.5H20.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </div>
                        <div class="jt-feature-copy">
                            <h2 class="jt-feature-title">QR-Based Tracking</h2>
                            <p class="jt-feature-desc">Identify case bundles and individual documents using unique QR codes.</p>
                        </div>
                    </article>

                    <article class="jt-feature-item">
                        <div class="jt-feature-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none">
                                <path d="M4 8.5H17.5M14 5L17.5 8.5L14 12" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                                <path d="M20 15.5H6.5M10 12L6.5 15.5L10 19" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </div>
                        <div class="jt-feature-copy">
                            <h2 class="jt-feature-title">File Movement</h2>
                            <p class="jt-feature-desc">Track physical dispatch and receipt across authorised court sections.</p>
                        </div>
                    </article>

                    <article class="jt-feature-item">
                        <div class="jt-feature-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none">
                                <path d="M12 7.5V12L15 14" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                                <circle cx="12" cy="12" r="8" stroke="currentColor" stroke-width="1.75"/>
                                <path d="M4.5 5.5L4 8.8L7.3 9" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </div>
                        <div class="jt-feature-copy">
                            <h2 class="jt-feature-title">Custody History</h2>
                            <p class="jt-feature-desc">View recorded file locations and movement history.</p>
                        </div>
                    </article>
                </div>
            </div>
        </section>
    </main>

    <!-- 4. Minimal Footer -->
    <footer class="jt-footer">
        <div class="jt-container jt-footer-inner">
            <div class="jt-footer-brand">
                <p class="jt-footer-title">JUDICIAL TRACK</p>
                <p class="jt-footer-sub">Physical Case File and Document Tracking</p>
            </div>
            <div class="jt-footer-meta">
                <p class="jt-footer-copy">&copy; <?= date('Y') ?> Salem District Judiciary</p>
                <p class="jt-footer-notice">Authorised Personnel Only</p>
            </div>
        </div>
    </footer>

    <script src="assets/js/homepage.js" defer></script>
</body>
</html>
