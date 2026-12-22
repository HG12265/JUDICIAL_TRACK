/**
 * JUDICIAL TRACK — CSP-safe print button handler for Staff QR ID Card
 */
(function () {
    'use strict';
    var btn = document.getElementById('btn-print-qr-card');
    if (btn) {
        btn.addEventListener('click', function () {
            window.print();
        });
    }
})();
