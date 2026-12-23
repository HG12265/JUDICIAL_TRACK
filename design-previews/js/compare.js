/**
 * JUDICIAL TRACK — Design Preview Viewport Switcher
 */
(function () {
    'use strict';

    var buttons = document.querySelectorAll('.cmp-toggle-btn[data-viewport]');
    var wraps = document.querySelectorAll('.cmp-frame-wrap');

    buttons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            var mode = btn.getAttribute('data-viewport') || 'desktop';
            buttons.forEach(function (b) {
                var active = b === btn;
                b.classList.toggle('is-active', active);
                b.setAttribute('aria-pressed', String(active));
            });
            wraps.forEach(function (w) {
                w.classList.remove('is-tablet', 'is-mobile');
                if (mode === 'tablet') {
                    w.classList.add('is-tablet');
                } else if (mode === 'mobile') {
                    w.classList.add('is-mobile');
                }
            });
        });
    });
})();
