/**
 * JUDICIAL TRACK — Phase 03 Authentication Page Behaviour
 * Handles accessible show/hide password controls only. Never stores secrets in browser storage.
 */
(function () {
    'use strict';

    document.querySelectorAll('[data-password-toggle]').forEach(function (button) {
        button.addEventListener('click', function () {
            var targetId = button.getAttribute('data-password-toggle');
            var input = targetId ? document.getElementById(targetId) : null;
            if (!input) {
                return;
            }

            var isHidden = input.getAttribute('type') === 'password';
            input.setAttribute('type', isHidden ? 'text' : 'password');
            button.textContent = isHidden ? 'Hide' : 'Show';
            button.setAttribute('aria-pressed', String(isHidden));
            button.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');
        });
    });
})();
