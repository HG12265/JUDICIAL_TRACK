/**
 * JUDICIAL TRACK — Lightweight Preview Entrance Reveal
 * Strictly Vanilla JS; respects prefers-reduced-motion.
 */
(function () {
    'use strict';
    if (document.body && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        document.body.classList.add('jt-anim-ready');
    }
})();
