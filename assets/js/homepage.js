/**
 * JUDICIAL TRACK — Phase 01 Homepage Behaviour
 * Handles responsive mobile navigation, smooth section scrolling,
 * and active navigation indicator updates.
 */
(function () {
    'use strict';

    var navToggle = document.getElementById('nav-toggle');
    var primaryNav = document.getElementById('primary-navigation');
    var siteHeader = document.querySelector('.site-header');
    var navLinks = document.querySelectorAll('.primary-nav .nav-link[href^="#"]');
    var mobileMediaQuery = window.matchMedia('(max-width: 768px)');
    var prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

    function setMenuOpen(isOpen) {
        if (!navToggle || !primaryNav) {
            return;
        }
        navToggle.setAttribute('aria-expanded', String(isOpen));
        primaryNav.classList.toggle('is-open', isOpen);
    }

    function isMenuOpen() {
        return Boolean(navToggle && navToggle.getAttribute('aria-expanded') === 'true');
    }

    if (navToggle && primaryNav) {
        navToggle.addEventListener('click', function () {
            setMenuOpen(!isMenuOpen());
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && isMenuOpen()) {
                setMenuOpen(false);
                navToggle.focus();
            }
        });

        document.addEventListener('click', function (event) {
            if (!isMenuOpen()) {
                return;
            }
            var target = event.target;
            if (siteHeader && !siteHeader.contains(target)) {
                setMenuOpen(false);
            }
        });

        mobileMediaQuery.addEventListener('change', function (event) {
            if (!event.matches && isMenuOpen()) {
                setMenuOpen(false);
            }
        });
    }

    // Smooth scrolling with sticky header offset
    document.querySelectorAll('a[href^="#"]').forEach(function (anchor) {
        anchor.addEventListener('click', function (event) {
            var targetId = anchor.getAttribute('href');
            if (!targetId || targetId === '#') {
                return;
            }

            var targetElement = document.querySelector(targetId);
            if (!targetElement) {
                return;
            }

            event.preventDefault();

            if (isMenuOpen()) {
                setMenuOpen(false);
            }

            var headerHeight = siteHeader ? siteHeader.offsetHeight : 0;
            var elementTop = targetElement.getBoundingClientRect().top + window.scrollY;
            var offsetTop = Math.max(0, elementTop - headerHeight - 12);

            window.scrollTo({
                top: offsetTop,
                behavior: prefersReducedMotion.matches ? 'auto' : 'smooth'
            });

            if (history.replaceState) {
                history.replaceState(null, '', targetId);
            }
        });
    });

    // Subtle active section state for primary nav anchor links
    if ('IntersectionObserver' in window && navLinks.length > 0) {
        var linkBySectionId = {};
        var observedSections = [];

        navLinks.forEach(function (link) {
            var href = link.getAttribute('href');
            if (href && href.length > 1) {
                var id = href.slice(1);
                var section = document.getElementById(id);
                if (section) {
                    linkBySectionId[id] = link;
                    observedSections.push(section);
                }
            }
        });

        var setActiveLink = function (activeId) {
            navLinks.forEach(function (link) {
                var href = link.getAttribute('href');
                var isMatch = href === '#' + activeId;
                link.classList.toggle('is-active', isMatch);
            });
        };

        var observer = new IntersectionObserver(
            function (entries) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting) {
                        setActiveLink(entry.target.id);
                    }
                });
            },
            {
                rootMargin: '-30% 0px -55% 0px',
                threshold: 0
            }
        );

        observedSections.forEach(function (section) {
            observer.observe(section);
        });

        setActiveLink('home');
    }
})();
