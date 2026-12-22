/**
 * JUDICIAL TRACK — Phase 07 Dispatch & Receive Screen Interactions
 * Strictly Vanilla JS, CSP script-src 'self' compliant.
 */
(function () {
    'use strict';

    var actionPanel = document.getElementById('jt-movement-action-panel');
    if (!actionPanel) {
        return;
    }

    var mode = actionPanel.getAttribute('data-movement-mode') || 'dispatch';
    var errAlert = document.getElementById('jt-resolve-error');
    var metaList = document.getElementById('jt-resolved-meta');
    var caseHeading = document.getElementById('jt-resolved-case-no');
    var itemBadge = document.getElementById('jt-resolved-item-badge');
    var tokenHidden = document.getElementById('jt-resolved-token');
    var submitForm = document.getElementById('jt-movement-submit-form');
    var submitBtn = document.getElementById('jt-movement-submit-btn');

    // Dispatch destination elements
    var destRadios = document.querySelectorAll('input[name="destination_type"]');
    var internalBox = document.getElementById('jt-internal-dest-box');
    var internalBlockedEl = document.getElementById('jt-internal-blocked-note');
    var otherBox = document.getElementById('jt-other-dest-box');
    var otherInput = document.getElementById('other_destination_text');
    var courtSelect = document.getElementById('destination_court_id');
    var sectionSelect = document.getElementById('destination_section_id');
    var tableSelect = document.getElementById('destination_table_id');

    var destOptionsData = null;

    function addMetaRow(label, value) {
        if (!metaList) {
            return;
        }
        var wrap = document.createElement('div');
        wrap.className = 'meta-item';
        var lbl = document.createElement('div');
        lbl.className = 'meta-label';
        lbl.textContent = label;
        var val = document.createElement('div');
        val.className = 'meta-value';
        val.textContent = value || '—';
        wrap.appendChild(lbl);
        wrap.appendChild(val);
        metaList.appendChild(wrap);
    }

    function clearSelect(sel, placeholder) {
        if (!sel) {
            return;
        }
        while (sel.firstChild) {
            sel.removeChild(sel.firstChild);
        }
        var opt = document.createElement('option');
        opt.value = '';
        opt.textContent = placeholder;
        sel.appendChild(opt);
    }

    function populateTables(sectionId, prefillTableId) {
        if (!tableSelect || !destOptionsData) {
            return;
        }
        var tables = (destOptionsData.tables || []).filter(function (t) {
            return String(t.section_id) === String(sectionId);
        });
        clearSelect(tableSelect, tables.length > 0 ? 'Section Level (Optional Work Table)' : 'No Specific Work Table Configured');
        tables.forEach(function (t) {
            var opt = document.createElement('option');
            opt.value = String(t.table_id);
            opt.textContent = t.table_name + ' (' + t.table_code + ')';
            if (prefillTableId && String(t.table_id) === String(prefillTableId)) {
                opt.selected = true;
            }
            tableSelect.appendChild(opt);
        });
        tableSelect.disabled = !sectionId || tables.length === 0;
    }

    function populateSections(courtId, prefillSectionId, prefillTableId) {
        if (!sectionSelect || !destOptionsData) {
            return;
        }
        var sections = (destOptionsData.sections || []).filter(function (s) {
            return String(s.court_id) === String(courtId);
        });
        clearSelect(sectionSelect, sections.length > 0 ? 'Select Destination Section' : 'No Authorised Section Available');
        sections.forEach(function (s) {
            var opt = document.createElement('option');
            opt.value = String(s.section_id);
            var suffix = '';
            if (s.type_code === 'SCRUTINY' && (!destOptionsData || destOptionsData.transfer_mode !== 'INTERCOURT_DISPATCH')) {
                suffix = ' — Court Transfer';
            }
            opt.textContent = s.section_name + suffix + ' (' + s.section_code + ')';
            if (prefillSectionId && String(s.section_id) === String(prefillSectionId)) {
                opt.selected = true;
            }
            sectionSelect.appendChild(opt);
        });
        sectionSelect.disabled = !courtId || sections.length === 0;
        populateTables(sectionSelect.value, prefillTableId);
    }

    function populateDestinations(options) {
        destOptionsData = options;
        if (!courtSelect || !sectionSelect || !tableSelect) {
            return;
        }
        var internalRadio = document.querySelector('input[name="destination_type"][value="INTERNAL"]');
        var otherRadio = document.querySelector('input[name="destination_type"][value="OTHER"]');

        var trReasonBox = document.getElementById('jt-transfer-reason-box');
        var trReasonEl = document.getElementById('transfer_reason');
        var isIntercourt = !!(options && options.transfer_mode === 'INTERCOURT_DISPATCH');
        if (trReasonBox && trReasonEl) {
            trReasonBox.hidden = !isIntercourt;
            trReasonEl.required = isIntercourt;
            if (!isIntercourt) {
                trReasonEl.value = '';
            }
        }
        if (otherRadio && isIntercourt) {
            otherRadio.disabled = true;
        } else if (otherRadio) {
            otherRadio.disabled = false;
        }

        if (!options || !options.internal_allowed) {
            if (internalBlockedEl) {
                internalBlockedEl.textContent = (options && options.internal_blocked_reason)
                    ? options.internal_blocked_reason
                    : 'No internal workflow route available from your section.';
                internalBlockedEl.hidden = false;
            }
            clearSelect(courtSelect, 'Internal route unavailable');
            clearSelect(sectionSelect, 'Internal route unavailable');
            clearSelect(tableSelect, 'Internal route unavailable');
            courtSelect.disabled = true;
            sectionSelect.disabled = true;
            tableSelect.disabled = true;
            if (internalRadio) {
                internalRadio.disabled = true;
            }
            if (otherRadio) {
                otherRadio.checked = true;
            }
            syncDestinationMode();
            return;
        }

        if (internalBlockedEl) {
            internalBlockedEl.hidden = true;
            internalBlockedEl.textContent = '';
        }
        if (internalRadio) {
            internalRadio.disabled = false;
            internalRadio.checked = true;
        }

        clearSelect(courtSelect, 'Select Destination Court');
        (options.courts || []).forEach(function (c) {
            var opt = document.createElement('option');
            opt.value = String(c.court_id);
            opt.textContent = c.court_name + ' (' + c.court_code + ')';
            if (options.prefill_court_id && String(c.court_id) === String(options.prefill_court_id)) {
                opt.selected = true;
            }
            courtSelect.appendChild(opt);
        });
        courtSelect.disabled = false;
        populateSections(courtSelect.value, options.prefill_section_id, options.prefill_table_id);
        syncDestinationMode();
    }

    function syncDestinationMode() {
        if (mode !== 'dispatch') {
            return;
        }
        var checked = document.querySelector('input[name="destination_type"]:checked');
        var val = checked ? checked.value : 'INTERNAL';

        if (val === 'OTHER') {
            if (internalBox) {
                internalBox.hidden = true;
            }
            if (courtSelect) {
                courtSelect.required = false;
            }
            if (sectionSelect) {
                sectionSelect.required = false;
            }
            if (otherBox) {
                otherBox.hidden = false;
            }
            if (otherInput) {
                otherInput.required = false;
                otherInput.disabled = false;
            }
        } else {
            if (internalBox) {
                internalBox.hidden = false;
            }
            if (courtSelect) {
                courtSelect.required = true;
            }
            if (sectionSelect) {
                sectionSelect.required = true;
            }
            if (otherBox) {
                otherBox.hidden = true;
            }
            if (otherInput) {
                otherInput.required = false;
                otherInput.value = '';
            }
        }
    }

    destRadios.forEach(function (r) {
        r.addEventListener('change', syncDestinationMode);
    });

    if (courtSelect) {
        courtSelect.addEventListener('change', function () {
            populateSections(courtSelect.value, '');
        });
    }
    if (sectionSelect) {
        sectionSelect.addEventListener('change', function () {
            populateTables(sectionSelect.value);
        });
    }

    if (submitForm && submitBtn) {
        submitForm.addEventListener('submit', function () {
            submitBtn.disabled = true;
        });
    }

    window.JtMovementUI = {
        resetPanel: function () {
            if (errAlert) {
                errAlert.hidden = true;
                errAlert.textContent = '';
            }
            actionPanel.hidden = true;
            if (tokenHidden) {
                tokenHidden.value = '';
            }
            if (submitBtn) {
                submitBtn.disabled = false;
            }
        },
        showResolveError: function (msg) {
            actionPanel.hidden = true;
            if (errAlert) {
                errAlert.textContent = msg;
                errAlert.hidden = false;
            }
        },
        onQrResolved: function (payload) {
            if (errAlert) {
                errAlert.hidden = true;
                errAlert.textContent = '';
            }
            var item = payload.item || {};
            var isBundle = payload.entity_kind === 'CASE_BUNDLE';

            if (caseHeading) {
                caseHeading.textContent = item.display_case_number || item.temporary_case_number || '—';
            }
            if (itemBadge) {
                itemBadge.textContent = isBundle ? 'CASE BUNDLE' : 'INDIVIDUAL DOCUMENT';
            }
            if (tokenHidden) {
                tokenHidden.value = payload.qr_token || '';
            }
            if (metaList) {
                while (metaList.firstChild) {
                    metaList.removeChild(metaList.firstChild);
                }
                addMetaRow('Item Type', isBundle ? 'Case Bundle' : 'Individual Document');
                addMetaRow('Temporary Case Number', item.temporary_case_number || '—');
                addMetaRow('Permanent Case Number', item.permanent_case_number || 'Not Assigned');
                addMetaRow('Case Type', item.case_type_label || item.case_type || '—');
                addMetaRow('Bundle Reference', item.bundle_reference_number || '—');
                if (isBundle) {
                    addMetaRow('Total Registered Documents', String(item.document_count || 0));
                    addMetaRow('Present in Bundle', String(payload.present_docs_count || 0));
                    addMetaRow('Separately Issued', String(payload.detached_docs_count || 0));
                    addMetaRow('Pending Reinsertion', String(payload.pending_reinsertion_docs_count || 0));
                    addMetaRow('Responsible Court', item.responsible_court_name || '—');
                    if (item.sealing_status_label) {
                        addMetaRow('Sealing Status', item.sealing_status_label);
                    }
                    if (item.scrutiny_status_label && item.scrutiny_status !== 'NOT_APPLICABLE') {
                        addMetaRow('Scrutiny Status', item.scrutiny_status_label + (item.scrutiny_verified_by_name ? ' by ' + item.scrutiny_verified_by_name : ''));
                    }
                    if (item.responsible_bench_label) {
                        addMetaRow('Responsible Bench Clerk', item.responsible_bench_label);
                    }
                } else {
                    addMetaRow('Document Reference', item.document_reference || '—');
                    addMetaRow('Document Type', item.document_type_name || '—');
                    addMetaRow('Document Name', item.document_title || '—');
                    addMetaRow('Page Count', item.page_count ? String(item.page_count) : 'N/A');
                    addMetaRow('Physical Presence Status', item.physical_presence_status || '—');
                }
                addMetaRow('Last Verified Physical Custody', item.custody_label || '—');
                addMetaRow('Current Movement Status', item.current_movement_status || '—');
                if (payload.active_transfer) {
                    var atr = payload.active_transfer;
                    addMetaRow('Court Transfer', (atr.transfer_reference || 'Active Transfer') + ' — ' + (atr.transfer_status_label || atr.transfer_status));
                    if (atr.transfer_reason) {
                        addMetaRow('Transfer Reason', atr.transfer_reason);
                    }
                }
                addMetaRow('Physical QR Label Verified', payload.label_affixed ? 'Confirmed Affixed' : 'Generated (Affix Pending)');

                if (mode === 'receive' && payload.active_movement) {
                    var mv = payload.active_movement;
                    addMetaRow('Movement Reference', 'MV-' + String(mv.movement_id));
                    addMetaRow('Sent From', mv.source_label || '—');
                    addMetaRow('Dispatched By', (mv.dispatching_staff_name || '') + (mv.dispatched_by_username ? ' (' + mv.dispatched_by_username + ')' : ''));
                    addMetaRow('Dispatch Time (IST)', mv.dispatched_at_ist || '—');
                    addMetaRow('Addressed Destination', mv.destination_label || '—');
                }
            }

            if (mode === 'dispatch') {
                populateDestinations(payload.destination_options || null);
            } else if (mode === 'receive') {
                var reinsBox = document.getElementById('jt-reinsertion-box');
                var reinsChk = document.getElementById('confirm_bundle_reinsertion');
                var reinsNote = document.getElementById('jt-reinsertion-note');
                var rctx = payload.reinsertion_context || null;
                if (reinsBox && reinsChk && reinsNote) {
                    reinsChk.checked = false;
                    if (rctx && rctx.is_bench_document_return) {
                        reinsBox.hidden = false;
                        if (rctx.parent_bundle_available) {
                            reinsChk.disabled = false;
                            reinsNote.textContent = 'Original bundle is available in your custody (' + (rctx.parent_bundle_location_label || 'Current Workspace') + '). Leave unchecked if reinsertion will happen later.';
                        } else {
                            reinsChk.disabled = true;
                            reinsNote.textContent = 'Original bundle is currently elsewhere (' + (rctx.parent_bundle_location_label || 'Away') + '). Document will be received as Returned — Pending Reinsertion until the bundle returns.';
                        }
                    } else {
                        reinsBox.hidden = true;
                        reinsChk.disabled = true;
                        reinsNote.textContent = '';
                    }
                }
            }

            actionPanel.hidden = false;
            actionPanel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
    };
})();
