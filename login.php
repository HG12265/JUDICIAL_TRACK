<?php
declare(strict_types=1);
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Staff Login Portal Notice — JUDICIAL TRACK, Salem District Judiciary.">
    <title>Staff Login — JUDICIAL TRACK</title>
    <link rel="icon" type="image/svg+xml" href="assets/icons/brand-mark.svg">
    <link rel="stylesheet" href="assets/css/homepage.css">
</head>
<body class="page-login-notice">
    <a class="skip-link" href="#main-content">Skip to main content</a>

    <header class="site-header">
        <div class="container header-inner">
            <a class="brand-lockup" href="index.php" aria-label="JUDICIAL TRACK — Return to Homepage">
                <img class="brand-icon" src="assets/icons/brand-mark.svg" alt="" width="40" height="40">
                <span class="brand-text">
                    <span class="brand-name">JUDICIAL TRACK</span>
                    <span class="brand-subtitle">Salem District Judiciary</span>
                </span>
            </a>

            <nav class="primary-nav primary-nav-static" aria-label="Secondary navigation">
                <ul class="nav-list">
                    <li class="nav-item">
                        <a class="nav-link" href="index.php#home">Home</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="index.php#system-overview">System Overview</a>
                    </li>
                </ul>
            </nav>
        </div>
    </header>

    <main id="main-content" class="login-notice-main">
        <div class="container">
            <section class="login-notice-card" aria-labelledby="login-notice-heading">
                <div class="login-notice-badge">PHASE 01 &mdash; HOMEPAGE FOUNDATION</div>
                <h1 class="login-notice-heading" id="login-notice-heading">Staff Portal Access</h1>
                <p class="login-notice-lead">
                    Authentication is not implemented in Phase 01.
                </p>
                <p class="login-notice-body">
                    This route serves as the designated entry point for authorised judicial personnel.
                    Server-side staff credential verification and scoped hierarchical access control
                    will be introduced in subsequent implementation phases.
                </p>

                <div class="login-notice-scope">
                    <h2 class="login-scope-title">Planned Access Scope</h2>
                    <p class="login-scope-text">
                        Future authentication will enforce individual staff credentials and server-side
                        permissions across district-wide administration, court-level administration,
                        section staff, physical work table staff, and the district-level Common Filing Section.
                    </p>
                </div>

                <div class="login-notice-actions">
                    <a class="btn btn-primary" href="index.php">
                        <span class="btn-arrow-left" aria-hidden="true">&larr;</span> Return to Homepage
                    </a>
                </div>
            </section>
        </div>
    </main>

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
</body>
</html>
