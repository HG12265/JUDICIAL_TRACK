/**
 * JUDICIAL TRACK — Phase 06 QR Management & Print Sheet Interactions
 * Strictly Vanilla JS, CSP script-src 'self' compliant.
 */
(function () {
    'use strict';

    var printTrigger = document.getElementById('trigger-window-print');
    if (printTrigger) {
        printTrigger.addEventListener('click', function () {
            window.print();
        });
    }

    var selectAllBox = document.querySelector('[data-doc-select-all]');
    var docCheckboxes = document.querySelectorAll('[data-doc-qr-checkbox]');
    var printSelectedBtn = document.getElementById('print-selected-docs-btn');

    function syncSelectedButton() {
        if (!printSelectedBtn) {
            return;
        }
        var anyChecked = false;
        docCheckboxes.forEach(function (cb) {
            if (cb.checked) {
                anyChecked = true;
            }
        });
        printSelectedBtn.disabled = !anyChecked;
    }

    if (selectAllBox && docCheckboxes.length > 0) {
        selectAllBox.addEventListener('change', function () {
            docCheckboxes.forEach(function (cb) {
                cb.checked = selectAllBox.checked;
            });
            syncSelectedButton();
        });
    }

    docCheckboxes.forEach(function (cb) {
        cb.addEventListener('change', syncSelectedButton);
    });

    syncSelectedButton();
})();
