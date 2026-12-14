<?php
declare(strict_types=1);
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="JUDICIAL TRACK — Judicial Case Bundle &amp; Document Tracking System for Salem District Judiciary. Authorised personnel only.">
    <title>JUDICIAL TRACK — Salem District Judiciary</title>
    <link rel="icon" type="image/svg+xml" href="assets/icons/brand-mark.svg">
    <link rel="stylesheet" href="assets/css/homepage.css">
</head>
<body>
    <a class="skip-link" href="#main-content">Skip to main content</a>

    <!-- Section A — Navigation Header -->
    <header class="site-header" id="top">
        <div class="container header-inner">
            <a class="brand-lockup" href="#home" aria-label="JUDICIAL TRACK — Salem District Judiciary Home">
                <img class="brand-icon" src="assets/icons/brand-mark.svg" alt="" width="40" height="40">
                <span class="brand-text">
                    <span class="brand-name">JUDICIAL TRACK</span>
                    <span class="brand-subtitle">Salem District Judiciary</span>
                </span>
            </a>

            <button
                type="button"
                class="nav-toggle"
                id="nav-toggle"
                aria-expanded="false"
                aria-controls="primary-navigation"
                aria-label="Toggle navigation menu"
            >
                <span class="nav-toggle-bar" aria-hidden="true"></span>
                <span class="nav-toggle-bar" aria-hidden="true"></span>
                <span class="nav-toggle-bar" aria-hidden="true"></span>
            </button>

            <nav class="primary-nav" id="primary-navigation" aria-label="Primary navigation">
                <ul class="nav-list">
                    <li class="nav-item">
                        <a class="nav-link" href="#home">Home</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="#system-overview">System Overview</a>
                    </li>
                    <li class="nav-item nav-item-cta">
                        <a class="btn btn-nav-login" href="login.php">Staff Login</a>
                    </li>
                </ul>
            </nav>
        </div>
    </header>

    <main id="main-content">
        <!-- Section B — Hero Section -->
        <section class="hero-section" id="home" aria-labelledby="hero-heading">
            <div class="container hero-grid">
                <div class="hero-content">
                    <p class="eyebrow">
                        <span class="eyebrow-accent" aria-hidden="true"></span>
                        JUDICIAL CASE MANAGEMENT &amp; TRACKING
                    </p>
                    <h1 class="hero-heading" id="hero-heading">
                        Judicial Case Bundle &amp; Document Tracking System
                    </h1>
                    <p class="hero-description">
                        A unified digital platform designed to streamline physical case file movements,
                        document tracking, custody management and administrative workflows across
                        Salem District Judiciary.
                    </p>
                    <p class="hero-tagline">
                        <span>Secure.</span>
                        <span class="tagline-sep" aria-hidden="true">&middot;</span>
                        <span>Traceable.</span>
                        <span class="tagline-sep" aria-hidden="true">&middot;</span>
                        <span>Accountable.</span>
                    </p>
                    <div class="hero-actions">
                        <a class="btn btn-primary" href="login.php">
                            Access Portal <span class="btn-arrow" aria-hidden="true">&rarr;</span>
                        </a>
                    </div>
                </div>

                <div class="hero-visual">
                    <div class="hero-illustration-frame">
                        <img
                            class="hero-illustration"
                            src="assets/images/hero-bundle-tracking.svg"
                            alt="Schematic illustration of a physical judicial case bundle with a bundle QR code, individual tracked documents with unique QR badges, and a dispatch and receipt custody trail."
                            width="560"
                            height="420"
                        >
                    </div>
                </div>
            </div>
        </section>

        <!-- Section C — System Overview -->
        <section class="overview-section" id="system-overview" aria-label="System Overview">
            <div class="container">
                <div class="overview-strip">
                    <div class="overview-item">
                        <div class="overview-icon-wrap" aria-hidden="true">
                            <img src="assets/icons/scope-courts.svg" alt="" width="28" height="28">
                        </div>
                        <div class="overview-text">
                            <h2 class="overview-title">33 Courts</h2>
                            <p class="overview-caption">Unified district-wide court and filing registry scope</p>
                        </div>
                    </div>

                    <div class="overview-divider" aria-hidden="true"></div>

                    <div class="overview-item">
                        <div class="overview-icon-wrap" aria-hidden="true">
                            <img src="assets/icons/scope-modules.svg" alt="" width="28" height="28">
                        </div>
                        <div class="overview-text">
                            <h2 class="overview-title">9 Core Modules</h2>
                            <p class="overview-caption">Structured judicial administration and custody workflows</p>
                        </div>
                    </div>

                    <div class="overview-divider" aria-hidden="true"></div>

                    <div class="overview-item">
                        <div class="overview-icon-wrap" aria-hidden="true">
                            <img src="assets/icons/scope-qr.svg" alt="" width="28" height="28">
                        </div>
                        <div class="overview-text">
                            <h2 class="overview-title">Bundle &amp; Document QR Tracking</h2>
                            <p class="overview-caption">Distinct QR identities for physical bundles and records</p>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Section D — Core System Capabilities -->
        <section class="capabilities-section section-spacing" id="capabilities" aria-labelledby="capabilities-heading">
            <div class="container">
                <div class="section-header">
                    <h2 class="section-title" id="capabilities-heading">System Capabilities</h2>
                    <p class="section-subtitle">
                        A unified platform for structured judicial file and document management.
                    </p>
                </div>

                <div class="capabilities-grid">
                    <article class="capability-card">
                        <div class="card-icon-box" aria-hidden="true">
                            <img src="assets/icons/cap-bundle.svg" alt="" width="24" height="24">
                        </div>
                        <h3 class="card-title">Case Bundle Tracking</h3>
                        <p class="card-description">
                            Track the recorded location and movement history of physical judicial case bundles.
                        </p>
                    </article>

                    <article class="capability-card">
                        <div class="card-icon-box" aria-hidden="true">
                            <img src="assets/icons/cap-document.svg" alt="" width="24" height="24">
                        </div>
                        <h3 class="card-title">Individual Document Tracking</h3>
                        <p class="card-description">
                            Identify and monitor individual documents through unique QR-based identities.
                        </p>
                    </article>

                    <article class="capability-card">
                        <div class="card-icon-box" aria-hidden="true">
                            <img src="assets/icons/cap-access.svg" alt="" width="24" height="24">
                        </div>
                        <h3 class="card-title">Hierarchical Access Control</h3>
                        <p class="card-description">
                            Provide secure access based on assigned courts, sections and physical work tables.
                        </p>
                    </article>

                    <article class="capability-card">
                        <div class="card-icon-box" aria-hidden="true">
                            <img src="assets/icons/cap-custody.svg" alt="" width="24" height="24">
                        </div>
                        <h3 class="card-title">File Movement &amp; Custody</h3>
                        <p class="card-description">
                            Maintain dispatch, receipt acknowledgement, custody and return history.
                        </p>
                    </article>

                    <article class="capability-card">
                        <div class="card-icon-box" aria-hidden="true">
                            <img src="assets/icons/cap-records.svg" alt="" width="24" height="24">
                        </div>
                        <h3 class="card-title">Record Management</h3>
                        <p class="card-description">
                            Organise physical records through structured room, rack and storage management.
                        </p>
                    </article>

                    <article class="capability-card">
                        <div class="card-icon-box" aria-hidden="true">
                            <img src="assets/icons/cap-audit.svg" alt="" width="24" height="24">
                        </div>
                        <h3 class="card-title">Reports &amp; Audit</h3>
                        <p class="card-description">
                            Support administrative monitoring, movement history and accountable audit records.
                        </p>
                    </article>
                </div>
            </div>
        </section>

        <!-- Section E — How It Works -->
        <section class="workflow-section section-spacing" id="how-it-works" aria-labelledby="workflow-heading">
            <div class="container">
                <div class="section-header">
                    <h2 class="section-title" id="workflow-heading">How Judicial Track Works</h2>
                    <p class="section-subtitle">
                        A structured five-stage lifecycle from case registration to verified custody accountability.
                    </p>
                </div>

                <ol class="workflow-track">
                    <li class="workflow-step">
                        <div class="step-badge" aria-hidden="true">01</div>
                        <div class="step-icon-box" aria-hidden="true">
                            <img src="assets/icons/step-register.svg" alt="" width="28" height="28">
                        </div>
                        <h3 class="step-title">Register Case</h3>
                        <p class="step-note">Record bundle and filing details within the assigned court section.</p>
                    </li>

                    <li class="workflow-connector" aria-hidden="true">
                        <svg class="connector-arrow-h" viewBox="0 0 32 16" width="32" height="16" fill="none">
                            <path d="M2 8H28M23 3L28.5 8L23 13" stroke="#B89B5E" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        <svg class="connector-arrow-v" viewBox="0 0 16 28" width="16" height="28" fill="none">
                            <path d="M8 2V24M3 19L8 24.5L13 19" stroke="#B89B5E" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </li>

                    <li class="workflow-step">
                        <div class="step-badge" aria-hidden="true">02</div>
                        <div class="step-icon-box" aria-hidden="true">
                            <img src="assets/icons/step-qr.svg" alt="" width="28" height="28">
                        </div>
                        <h3 class="step-title">Generate QR</h3>
                        <p class="step-note">Assign unique QR identities for the case bundle and individual documents.</p>
                    </li>

                    <li class="workflow-connector" aria-hidden="true">
                        <svg class="connector-arrow-h" viewBox="0 0 32 16" width="32" height="16" fill="none">
                            <path d="M2 8H28M23 3L28.5 8L23 13" stroke="#B89B5E" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        <svg class="connector-arrow-v" viewBox="0 0 16 28" width="16" height="28" fill="none">
                            <path d="M8 2V24M3 19L8 24.5L13 19" stroke="#B89B5E" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </li>

                    <li class="workflow-step workflow-step-dispatch">
                        <div class="step-badge" aria-hidden="true">03</div>
                        <div class="step-icon-box" aria-hidden="true">
                            <img src="assets/icons/step-dispatch.svg" alt="" width="28" height="28">
                        </div>
                        <h3 class="step-title">Scan &amp; Dispatch</h3>
                        <p class="step-note">Log outgoing transfer from the sending custodian to the target destination.</p>
                    </li>

                    <li class="workflow-connector" aria-hidden="true">
                        <svg class="connector-arrow-h" viewBox="0 0 32 16" width="32" height="16" fill="none">
                            <path d="M2 8H28M23 3L28.5 8L23 13" stroke="#B89B5E" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        <svg class="connector-arrow-v" viewBox="0 0 16 28" width="16" height="28" fill="none">
                            <path d="M8 2V24M3 19L8 24.5L13 19" stroke="#B89B5E" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </li>

                    <li class="workflow-step workflow-step-receive">
                        <div class="step-badge" aria-hidden="true">04</div>
                        <div class="step-icon-box" aria-hidden="true">
                            <img src="assets/icons/step-receive.svg" alt="" width="28" height="28">
                        </div>
                        <h3 class="step-title">Scan &amp; Receive</h3>
                        <p class="step-note">Record formal receipt acknowledgement by the authorised receiving desk.</p>
                    </li>

                    <li class="workflow-connector" aria-hidden="true">
                        <svg class="connector-arrow-h" viewBox="0 0 32 16" width="32" height="16" fill="none">
                            <path d="M2 8H28M23 3L28.5 8L23 13" stroke="#B89B5E" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        <svg class="connector-arrow-v" viewBox="0 0 16 28" width="16" height="28" fill="none">
                            <path d="M8 2V24M3 19L8 24.5L13 19" stroke="#B89B5E" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </li>

                    <li class="workflow-step">
                        <div class="step-badge" aria-hidden="true">05</div>
                        <div class="step-icon-box" aria-hidden="true">
                            <img src="assets/icons/step-custody.svg" alt="" width="28" height="28">
                        </div>
                        <h3 class="step-title">Track Custody</h3>
                        <p class="step-note">Preserve the last verified location and complete chain-of-custody history.</p>
                    </li>
                </ol>
            </div>
        </section>

        <!-- Section F — Secure Access Banner -->
        <section class="access-banner-section" aria-labelledby="access-banner-heading">
            <div class="container">
                <div class="access-banner">
                    <div class="access-banner-content">
                        <h2 class="access-banner-heading" id="access-banner-heading">Authorised Access Only</h2>
                        <p class="access-banner-description">
                            Access judicial file tracking and administrative workspaces through your assigned staff credentials.
                        </p>
                    </div>
                    <div class="access-banner-action">
                        <a class="btn btn-gold-accent" href="login.php">
                            Staff Login <span class="btn-arrow" aria-hidden="true">&rarr;</span>
                        </a>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <!-- Section G — Footer -->
    <footer class="site-footer">
        <div class="container footer-inner">
            <div class="footer-brand">
                <p class="footer-title">JUDICIAL TRACK</p>
                <p class="footer-subtitle">Judicial Case Bundle &amp; Document Tracking System</p>
            </div>
            <div class="footer-meta">
                <p class="footer-jurisdiction">Salem District Judiciary</p>
                <p class="footer-notice">Authorised Personnel Only</p>
            </div>
        </div>
    </footer>

    <script src="assets/js/homepage.js" defer></script>
</body>
</html>
