/**
 * JUDICIAL TRACK — Phase 05 Common Filing Case & Document Registration Behaviour
 * Strictly Vanilla JavaScript (CSP script-src 'self' compliant, no inline execution).
 * Handles Destination Court -> Sealing Section validation, dynamic document rows,
 * pre-submission review summary rendering, and accidental double-submit protection.
 */
(function () {
    'use strict';

    var form = document.querySelector('[data-filing-form]');
    if (!form) {
        return;
    }

    var courtSelect = document.getElementById('court_id');
    var sealingSelect = document.getElementById('intended_sealing_section_id');
    var sealingAlert = document.getElementById('sealing-status-alert');
    var sealingHelp = document.getElementById('sealing-help-text');

    var docTbody = document.getElementById('documents-tbody');
    var addDocBtn = document.getElementById('add-document-btn');
    var docTemplate = document.getElementById('document-row-template');

    var reviewBtn = document.getElementById('review-draft-btn');
    var reviewBox = document.getElementById('review-summary-box');
    var confirmCheckbox = document.getElementById('confirm_registration_accuracy');
    var submitBtn = document.getElementById('final-submit-btn');

    var hasValidSealing = false;
    var submitting = false;

    function updateSubmitReadiness() {
        if (!submitBtn) {
            return;
        }
        var confirmed = !confirmCheckbox || confirmCheckbox.checked;
        submitBtn.disabled = !hasValidSealing || !confirmed || submitting;
    }

    function syncDestinationSealing(preserveInitialId) {
        if (!courtSelect || !sealingSelect) {
            hasValidSealing = true;
            updateSubmitReadiness();
            return;
        }

        var currentVal = preserveInitialId || sealingSelect.value;
        var selectedOpt = courtSelect.selectedIndex >= 0 ? courtSelect.options[courtSelect.selectedIndex] : null;
        var rawJson = selectedOpt ? (selectedOpt.getAttribute('data-sealing-sections') || '[]') : '[]';
        var sealingList = [];
        try {
            sealingList = JSON.parse(rawJson);
        } catch (err) {
            sealingList = [];
        }

        while (sealingSelect.firstChild) {
            sealingSelect.removeChild(sealingSelect.firstChild);
        }

        if (!courtSelect.value) {
            var optNone = document.createElement('option');
            optNone.value = '';
            optNone.textContent = 'Select a destination court first';
            sealingSelect.appendChild(optNone);
            sealingSelect.disabled = true;
            hasValidSealing = false;
            if (sealingAlert) {
                sealingAlert.hidden = true;
                sealingAlert.textContent = '';
            }
            if (sealingHelp) {
                sealingHelp.textContent = 'The selected court\'s active Sealing Section is allocated as the intended initial destination.';
            }
            updateSubmitReadiness();
            return;
        }

        if (!Array.isArray(sealingList) || sealingList.length === 0) {
            var optMissing = document.createElement('option');
            optMissing.value = '';
            optMissing.textContent = 'No Active Sealing Section Configured';
            sealingSelect.appendChild(optMissing);
            sealingSelect.disabled = true;
            hasValidSealing = false;
            if (sealingAlert) {
                sealingAlert.textContent = 'Configuration error: The selected court has no active Sealing Section. Ask Super Administration to configure a Sealing Section or select a different active court.';
                sealingAlert.hidden = false;
            }
            if (sealingHelp) {
                sealingHelp.textContent = 'Final registration is blocked until a court with an active Sealing Section is chosen.';
            }
            updateSubmitReadiness();
            return;
        }

        if (sealingAlert) {
            sealingAlert.hidden = true;
            sealingAlert.textContent = '';
        }
        sealingSelect.disabled = false;
        hasValidSealing = true;

        if (sealingList.length === 1) {
            var single = sealingList[0];
            var singleOpt = document.createElement('option');
            singleOpt.value = String(single.section_id);
            singleOpt.textContent = single.section_name + ' (' + single.section_code + ')';
            singleOpt.selected = true;
            sealingSelect.appendChild(singleOpt);
            if (sealingHelp) {
                sealingHelp.textContent = 'Resolved active Sealing Section: ' + single.section_name + ' (' + single.section_code + '). Physical custody remains in Common Filing until dispatch.';
            }
        } else {
            var promptOpt = document.createElement('option');
            promptOpt.value = '';
            promptOpt.textContent = 'Select Authorised Sealing Section (' + sealingList.length + ' available)';
            sealingSelect.appendChild(promptOpt);

            sealingList.forEach(function (sec) {
                var o = document.createElement('option');
                o.value = String(sec.section_id);
                o.textContent = sec.section_name + ' (' + sec.section_code + ')';
                if (currentVal && String(sec.section_id) === String(currentVal)) {
                    o.selected = true;
                }
                sealingSelect.appendChild(o);
            });
            if (sealingHelp) {
                sealingHelp.textContent = 'Multiple active Sealing Sections exist for this court. Explicit staff selection is required.';
            }
        }

        updateSubmitReadiness();
    }

    function reindexDocumentRows() {
        if (!docTbody) {
            return;
        }
        var rows = docTbody.querySelectorAll('tr[data-doc-row]');
        rows.forEach(function (row, idx) {
            var serialCell = row.querySelector('[data-doc-serial]');
            if (serialCell) {
                serialCell.textContent = String(idx + 1);
            }
            row.querySelectorAll('[data-field]').forEach(function (el) {
                var field = el.getAttribute('data-field');
                if (field) {
                    el.setAttribute('name', 'documents[' + idx + '][' + field + ']');
                }
            });
            var removeBtn = row.querySelector('[data-remove-doc]');
            if (removeBtn) {
                var isExisting = row.getAttribute('data-existing-doc') === '1';
                removeBtn.disabled = isExisting || rows.length <= 1;
            }
        });
    }

    function attachRowEvents(row) {
        var removeBtn = row.querySelector('[data-remove-doc]');
        if (removeBtn) {
            removeBtn.addEventListener('click', function () {
                if (row.getAttribute('data-existing-doc') === '1') {
                    return;
                }
                var rows = docTbody.querySelectorAll('tr[data-doc-row]');
                if (rows.length <= 1) {
                    return;
                }
                row.parentNode.removeChild(row);
                reindexDocumentRows();
            });
        }
    }

    if (docTbody) {
        docTbody.querySelectorAll('tr[data-doc-row]').forEach(attachRowEvents);
        reindexDocumentRows();
    }

    if (addDocBtn && docTbody && docTemplate) {
        addDocBtn.addEventListener('click', function () {
            var fragment = docTemplate.content.cloneNode(true);
            var newRow = fragment.querySelector('tr[data-doc-row]');
            if (!newRow) {
                return;
            }
            var currentCount = docTbody.querySelectorAll('tr[data-doc-row]').length;
            var orderInput = newRow.querySelector('[data-field="bundle_order_index"]');
            if (orderInput) {
                orderInput.value = String(currentCount + 1);
            }
            attachRowEvents(newRow);
            docTbody.appendChild(newRow);
            reindexDocumentRows();
            var titleInput = newRow.querySelector('[data-field="document_title"]');
            if (titleInput) {
                titleInput.focus();
            }
        });
    }

    function setSummaryText(id, val) {
        var el = document.getElementById(id);
        if (el) {
            el.textContent = val || '—';
        }
    }

    function renderReviewSummary() {
        if (!reviewBox) {
            return;
        }
        var tempEl = document.getElementById('temporary_case_number');
        var typeEl = document.getElementById('case_type');
        var dateEl = document.getElementById('filing_date');
        var titleEl = document.getElementById('case_title');
        var partyEl = document.getElementById('party_summary');
        var bundleRefEl = document.getElementById('bundle_reference_number');
        var bundleDescEl = document.getElementById('bundle_description');

        setSummaryText('rev-temp-no', tempEl ? tempEl.value.trim().toUpperCase() : '');
        setSummaryText('rev-case-type', typeEl && typeEl.selectedIndex >= 0 ? typeEl.options[typeEl.selectedIndex].text : '');
        setSummaryText('rev-filing-date', dateEl ? dateEl.value : '');
        setSummaryText('rev-case-title', titleEl ? titleEl.value.trim() : '');
        setSummaryText('rev-party', partyEl && partyEl.value.trim() ? partyEl.value.trim() : 'Not Specified');
        setSummaryText('rev-court', courtSelect && courtSelect.selectedIndex >= 0 && courtSelect.value ? courtSelect.options[courtSelect.selectedIndex].text : 'Not Selected');
        setSummaryText('rev-sealing', sealingSelect && sealingSelect.selectedIndex >= 0 && sealingSelect.value ? sealingSelect.options[sealingSelect.selectedIndex].text : 'Not Selected');
        setSummaryText('rev-bundle-ref', bundleRefEl ? bundleRefEl.value.trim().toUpperCase() : '');
        setSummaryText('rev-bundle-desc', bundleDescEl && bundleDescEl.value.trim() ? bundleDescEl.value.trim() : '—');

        var revDocBody = document.getElementById('rev-docs-tbody');
        if (revDocBody && docTbody) {
            while (revDocBody.firstChild) {
                revDocBody.removeChild(revDocBody.firstChild);
            }
            var docRows = docTbody.querySelectorAll('tr[data-doc-row]');
            docRows.forEach(function (row, idx) {
                var typeSel = row.querySelector('[data-field="document_type_id"]');
                var titleInp = row.querySelector('[data-field="document_title"]');
                var pagesInp = row.querySelector('[data-field="page_count"]');
                var orderInp = row.querySelector('[data-field="bundle_order_index"]');

                var tr = document.createElement('tr');
                var cells = [
                    String(idx + 1),
                    orderInp ? orderInp.value : String(idx + 1),
                    typeSel && typeSel.selectedIndex >= 0 ? typeSel.options[typeSel.selectedIndex].text : '—',
                    titleInp ? titleInp.value.trim() : '—',
                    pagesInp && pagesInp.value ? pagesInp.value : 'N/A',
                    'Pending (Phase 06)'
                ];
                cells.forEach(function (text) {
                    var td = document.createElement('td');
                    td.textContent = text;
                    tr.appendChild(td);
                });
                revDocBody.appendChild(tr);
            });
        }

        reviewBox.hidden = false;
        reviewBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    if (reviewBtn) {
        reviewBtn.addEventListener('click', function () {
            if (!form.reportValidity()) {
                return;
            }
            renderReviewSummary();
        });
    }

    if (courtSelect) {
        courtSelect.addEventListener('change', function () {
            syncDestinationSealing('');
        });
        var initialSealing = sealingSelect ? (sealingSelect.getAttribute('data-initial-sealing') || '') : '';
        syncDestinationSealing(initialSealing);
    } else {
        hasValidSealing = true;
        updateSubmitReadiness();
    }

    if (confirmCheckbox) {
        confirmCheckbox.addEventListener('change', updateSubmitReadiness);
    }

    form.addEventListener('submit', function (event) {
        if (!hasValidSealing) {
            event.preventDefault();
            return;
        }
        if (confirmCheckbox && !confirmCheckbox.checked) {
            event.preventDefault();
            renderReviewSummary();
            confirmCheckbox.focus();
            return;
        }
        if (submitting) {
            event.preventDefault();
            return;
        }
        submitting = true;
        if (submitBtn) {
            submitBtn.disabled = true;
        }
    });
})();
