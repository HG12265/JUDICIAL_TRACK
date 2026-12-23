/**
 * JUDICIAL TRACK — Phase UI 01 Homepage Progressive Enhancement
 * Strictly lightweight Vanilla JS; primary login action works without JS.
 */
(function () {
    'use strict';

    if (document.body && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        document.body.classList.add('jt-is-enhanced');
    }
})();
