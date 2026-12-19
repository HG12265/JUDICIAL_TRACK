/**
 * JUDICIAL TRACK — Phase 11 Court Hall Proceeding Form Interactions
 * Strictly Vanilla JS, CSP script-src 'self' compliant.
 */
(function () {
    'use strict';

    var form = document.getElementById('jt-hearing-form');
    if (!form) {
        return;
    }

    var outcomeSel = document.getElementById('outcome_code');
    var nextSection = document.getElementById('jt-next-date-section');
    var nextDateInput = document.getElementById('next_hearing_date');
    var pendingCheckbox = document.getElementById('next_date_pending');
    var disposalBox = document.getElementById('jt-disposal-confirm-box');
    var disposalCheckbox = document.getElementById('confirm_final_disposal');
    var disposalDateInput = document.getElementById('confirmed_disposal_date');
    var orderRefInput = document.getElementById('order_reference');
    var submitBtn = document.getElementById('jt-hearing-submit-btn');

    function syncOutcomeUi() {
        if (!outcomeSel) {
            return;
        }
        var opt = outcomeSel.options[outcomeSel.selectedIndex];
        var allowsNext = opt && opt.getAttribute('data-allows-next') === '1';
        var requiresDisposal = opt && opt.getAttribute('data-requires-disposal') === '1';

        if (nextSection) {
            nextSection.hidden = !allowsNext;
        }
        if (!allowsNext) {
            if (nextDateInput) {
                nextDateInput.value = '';
            }
            if (pendingCheckbox) {
                pendingCheckbox.checked = false;
            }
        }

        if (disposalBox) {
            disposalBox.hidden = !requiresDisposal;
        }
        if (orderRefInput) {
            orderRefInput.required = Boolean(requiresDisposal);
        }
        if (!requiresDisposal && disposalCheckbox) {
            disposalCheckbox.checked = false;
        }
        if (requiresDisposal && disposalDateInput && !disposalDateInput.value) {
            var actDate = document.getElementById('actual_hearing_date');
            if (actDate && actDate.value) {
                disposalDateInput.value = actDate.value;
            }
        }
    }

    if (outcomeSel) {
        outcomeSel.addEventListener('change', syncOutcomeUi);
    }

    if (pendingCheckbox && nextDateInput) {
        pendingCheckbox.addEventListener('change', function () {
            if (pendingCheckbox.checked) {
                nextDateInput.value = '';
            }
        });
        nextDateInput.addEventListener('input', function () {
            if (nextDateInput.value) {
                pendingCheckbox.checked = false;
            }
        });
    }

    form.addEventListener('submit', function () {
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Saving Outcome...';
        }
    });

    syncOutcomeUi();
})();
