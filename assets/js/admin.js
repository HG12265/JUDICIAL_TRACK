/**
 * JUDICIAL TRACK — Super Admin Console Interactive Behaviour
 * Handles sidebar collapse/drawer, accessible confirmation dialogs,
 * and dependent Role -> Court -> Section -> Physical Work Table selections.
 */
(function () {
    'use strict';

    var shell = document.getElementById('admin-shell');
    var toggleBtn = document.getElementById('sidebar-toggle');
    var closeBtn = document.getElementById('sidebar-close');
    var backdrop = document.getElementById('sidebar-backdrop');
    var mobileQuery = window.matchMedia('(max-width: 960px)');

    function closeMobileDrawer(restoreFocus) {
        if (!shell) {
            return;
        }
        shell.classList.remove('is-mobile-open');
        document.body.style.overflow = '';
        if (toggleBtn) {
            toggleBtn.setAttribute('aria-expanded', 'false');
            if (restoreFocus) {
                toggleBtn.focus();
            }
        }
    }

    if (shell && toggleBtn) {
        try {
            if (!mobileQuery.matches && window.localStorage.getItem('jt_sidebar_collapsed') === '1') {
                shell.classList.add('is-sidebar-collapsed');
                toggleBtn.setAttribute('aria-expanded', 'false');
            }
        } catch (err) {
            // Ignore storage restrictions
        }

        toggleBtn.addEventListener('click', function () {
            if (mobileQuery.matches) {
                var open = shell.classList.toggle('is-mobile-open');
                toggleBtn.setAttribute('aria-expanded', String(open));
                document.body.style.overflow = open ? 'hidden' : '';
                if (open && closeBtn) {
                    closeBtn.focus();
                }
            } else {
                var collapsed = shell.classList.toggle('is-sidebar-collapsed');
                toggleBtn.setAttribute('aria-expanded', String(!collapsed));
                try {
                    window.localStorage.setItem('jt_sidebar_collapsed', collapsed ? '1' : '0');
                } catch (err) {
                    // Ignore storage restrictions
                }
            }
        });

        if (closeBtn) {
            closeBtn.addEventListener('click', function () {
                closeMobileDrawer(true);
            });
        }

        if (backdrop) {
            backdrop.addEventListener('click', function () {
                closeMobileDrawer(true);
            });
        }

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && mobileQuery.matches && shell.classList.contains('is-mobile-open')) {
                closeMobileDrawer(true);
            }
        });

        mobileQuery.addEventListener('change', function (ev) {
            if (!ev.matches && shell.classList.contains('is-mobile-open')) {
                closeMobileDrawer(false);
            }
        });
    }

    // Accessible confirmation modal for forms carrying data-confirm
    var modal = document.getElementById('confirm-modal');
    var modalMessage = document.getElementById('confirm-modal-message');
    var modalCancel = document.getElementById('confirm-modal-cancel');
    var modalAccept = document.getElementById('confirm-modal-accept');
    var pendingForm = null;

    function closeModal() {
        if (!modal) {
            return;
        }
        modal.classList.remove('is-open');
        modal.setAttribute('hidden', 'hidden');
        pendingForm = null;
    }

    if (modal && modalMessage && modalCancel && modalAccept) {
        document.querySelectorAll('form[data-confirm]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (form.getAttribute('data-confirmed') === '1') {
                    return;
                }
                event.preventDefault();
                pendingForm = form;
                modalMessage.textContent = form.getAttribute('data-confirm') || 'Proceed with this action?';
                modal.removeAttribute('hidden');
                modal.classList.add('is-open');
                modalCancel.focus();
            });
        });

        modalCancel.addEventListener('click', closeModal);
        modal.addEventListener('click', function (event) {
            if (event.target === modal) {
                closeModal();
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && modal.classList.contains('is-open')) {
                closeModal();
            }
        });

        modalAccept.addEventListener('click', function () {
            if (pendingForm) {
                var target = pendingForm;
                target.setAttribute('data-confirmed', '1');
                closeModal();
                target.submit();
            }
        });
    }

    // Dependent Court -> Section -> Work Table + Role Scope visibility
    function filterSelectOptions(selectEl, predicate, preserveCurrent) {
        if (!selectEl) {
            return;
        }
        var currentVal = selectEl.value;
        var hasValidCurrent = false;

        Array.prototype.forEach.call(selectEl.options, function (opt) {
            if (!opt.value) {
                opt.hidden = false;
                return;
            }
            var allowed = predicate(opt);
            opt.hidden = !allowed;
            opt.disabled = !allowed;
            if (allowed && opt.value === currentVal) {
                hasValidCurrent = true;
            }
        });

        if (!preserveCurrent || !hasValidCurrent) {
            selectEl.value = '';
        }
    }

    document.querySelectorAll('[data-dependent-hierarchy]').forEach(function (container) {
        var roleSelect = container.querySelector('[data-role-select]');
        var courtSelect = container.querySelector('[data-court-select]');
        var sectionSelect = container.querySelector('[data-section-select]');
        var tableSelect = container.querySelector('[data-table-select]');

        var courtWrap = container.querySelector('[data-scope-wrap="court"]');
        var sectionWrap = container.querySelector('[data-scope-wrap="section"]');
        var tableWrap = container.querySelector('[data-scope-wrap="table"]');
        var commonFilingNotice = container.querySelector('[data-scope-wrap="common-filing-note"]');

        function syncHierarchy() {
            var scopeType = '';
            if (roleSelect && roleSelect.selectedIndex >= 0) {
                var selectedOpt = roleSelect.options[roleSelect.selectedIndex];
                scopeType = selectedOpt ? (selectedOpt.getAttribute('data-scope-type') || '') : '';
            }

            if (roleSelect) {
                if (courtWrap) {
                    courtWrap.hidden = !['COURT', 'SECTION', 'TABLE'].includes(scopeType);
                }
                if (sectionWrap) {
                    sectionWrap.hidden = !['SECTION', 'TABLE'].includes(scopeType);
                }
                if (tableWrap) {
                    tableWrap.hidden = !['TABLE', 'COMMON_FILING'].includes(scopeType);
                }
                if (commonFilingNotice) {
                    commonFilingNotice.hidden = scopeType !== 'COMMON_FILING';
                }
            }

            var selectedCourtId = courtSelect ? courtSelect.value : '';

            if (sectionSelect) {
                filterSelectOptions(sectionSelect, function (opt) {
                    var optCourtId = opt.getAttribute('data-court-id') || '';
                    if (!selectedCourtId) {
                        return scopeType === 'COMMON_FILING' ? optCourtId === '' : false;
                    }
                    return optCourtId === selectedCourtId;
                }, true);
            }

            var selectedSectionId = sectionSelect ? sectionSelect.value : '';

            if (tableSelect) {
                filterSelectOptions(tableSelect, function (opt) {
                    var optSectionId = opt.getAttribute('data-section-id') || '';
                    var optCourtId = opt.getAttribute('data-court-id') || '';
                    if (scopeType === 'COMMON_FILING') {
                        return optCourtId === '';
                    }
                    if (!selectedSectionId) {
                        return false;
                    }
                    return optSectionId === selectedSectionId;
                }, true);
            }
        }

        if (roleSelect) {
            roleSelect.addEventListener('change', syncHierarchy);
        }
        if (courtSelect) {
            courtSelect.addEventListener('change', syncHierarchy);
        }
        if (sectionSelect) {
            sectionSelect.addEventListener('change', syncHierarchy);
        }

        syncHierarchy();
    });

    // Show/hide password toggle inside admin forms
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
        });
    });
})();
