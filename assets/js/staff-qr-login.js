/**
 * JUDICIAL TRACK — Staff QR Code Scan + Secret PIN Login UI Controller
 * Uses locally hosted /assets/vendor/qr-decoder/jsQR.js. Zero external calls.
 * Never auto-starts camera on page load.
 * Never stores QR tokens, challenge tokens, or PINs in localStorage/sessionStorage.
 * Strictly CSP script-src 'self' compliant.
 */
(function () {
    'use strict';

    var tabPassword = document.getElementById('tab-password-login');
    var tabQrPin = document.getElementById('tab-qr-pin-login');
    var panelPassword = document.getElementById('panel-password-login');
    var panelQrPin = document.getElementById('panel-qr-pin-login');

    if (!tabPassword || !tabQrPin || !panelPassword || !panelQrPin) {
        return;
    }

    var video = document.getElementById('staff-qr-video');
    var canvas = document.getElementById('staff-qr-canvas');
    var cameraSelect = document.getElementById('staff-qr-camera-select');
    var startBtn = document.getElementById('staff-qr-start-btn');
    var stopBtn = document.getElementById('staff-qr-stop-btn');
    var switchBtn = document.getElementById('staff-qr-switch-btn');
    var statusEl = document.getElementById('staff-qr-status');
    var scannerForm = document.getElementById('staff-qr-usb-form');
    var usbInput = document.getElementById('staff-qr-usb-input');
    var usbSubmitBtn = document.getElementById('staff-qr-usb-submit');
    var pinSection = document.getElementById('staff-qr-pin-section');
    var setupSection = document.getElementById('staff-qr-setup-section');
    var setupHeading = document.getElementById('staff-qr-setup-heading');
    var setupMethod = document.getElementById('staff-qr-setup-method');
    var setupSubmitBtn = document.getElementById('staff-qr-setup-submit');
    var setupChallengeInput = document.getElementById('staff-qr-setup-challenge-token');
    var setupPasswordInput = document.getElementById('staff-setup-password');
    var setupNewPinInput = document.getElementById('staff-setup-new-pin');
    var setupConfirmPinInput = document.getElementById('staff-setup-confirm-pin');
    var forgotBtn = document.getElementById('staff-qr-forgot-btn');
    var backLoginBtn = document.getElementById('staff-qr-back-login-btn');
    var setupCancelBtn = document.getElementById('staff-qr-setup-cancel-btn');
    var setupBackBtn = document.getElementById('staff-qr-setup-back-btn');
    var challengeInput = document.getElementById('staff-qr-challenge-token');
    var pinInput = document.getElementById('staff-secret-pin');
    var cancelBtn = document.getElementById('staff-qr-cancel-btn');
    var scanContainer = document.getElementById('staff-qr-scan-container');
    var lastChallengeToken = '';

    var scanEndpoint = panelQrPin.getAttribute('data-scan-url') || '/auth/qr_scan.php';
    var csrfInput = panelQrPin.querySelector('input[name="csrf_token"]');
    var csrfToken = csrfInput ? csrfInput.value : '';

    var activeStream = null;
    var rafId = null;
    var scanCtx = null;
    var scanningPaused = false;
    var submittingScan = false;
    var lastDetectedAt = 0;
    var lastScanAt = 0;
    var SCAN_INTERVAL_MS = 200;
    var MAX_SCAN_WIDTH = 640;

    function setStatus(message, level) {
        if (!statusEl) {
            return;
        }
        statusEl.textContent = message;
        statusEl.classList.remove('is-ok', 'is-warn', 'is-err');
        if (level === 'ok') {
            statusEl.classList.add('is-ok');
        } else if (level === 'warn') {
            statusEl.classList.add('is-warn');
        } else if (level === 'err') {
            statusEl.classList.add('is-err');
        }
    }

    function stopCamera() {
        scanningPaused = true;
        if (rafId !== null) {
            cancelAnimationFrame(rafId);
            rafId = null;
        }
        if (activeStream) {
            activeStream.getTracks().forEach(function (track) {
                track.stop();
            });
            activeStream = null;
        }
        if (video) {
            video.srcObject = null;
        }
        if (stopBtn) {
            stopBtn.disabled = true;
        }
        if (startBtn) {
            startBtn.disabled = false;
        }
    }

    function switchTab(mode) {
        if (mode === 'qr') {
            tabPassword.classList.remove('is-active');
            tabPassword.setAttribute('aria-selected', 'false');
            tabQrPin.classList.add('is-active');
            tabQrPin.setAttribute('aria-selected', 'true');
            panelPassword.hidden = true;
            panelQrPin.hidden = false;
        } else {
            stopCamera();
            tabQrPin.classList.remove('is-active');
            tabQrPin.setAttribute('aria-selected', 'false');
            tabPassword.classList.add('is-active');
            tabPassword.setAttribute('aria-selected', 'true');
            panelQrPin.hidden = true;
            panelPassword.hidden = false;
        }
    }

    tabPassword.addEventListener('click', function () {
        switchTab('password');
    });

    tabQrPin.addEventListener('click', function () {
        switchTab('qr');
    });

    function populateCameras(preferredDeviceId) {
        if (!cameraSelect || !navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) {
            return Promise.resolve();
        }
        return navigator.mediaDevices.enumerateDevices().then(function (devices) {
            var cams = devices.filter(function (d) {
                return d.kind === 'videoinput';
            });
            while (cameraSelect.firstChild) {
                cameraSelect.removeChild(cameraSelect.firstChild);
            }
            if (cams.length === 0) {
                var optNone = document.createElement('option');
                optNone.value = '';
                optNone.textContent = 'No camera device detected';
                cameraSelect.appendChild(optNone);
                cameraSelect.disabled = true;
                if (switchBtn) {
                    switchBtn.disabled = true;
                }
                return;
            }
            cameraSelect.disabled = false;
            cams.forEach(function (cam, idx) {
                var opt = document.createElement('option');
                opt.value = cam.deviceId;
                opt.textContent = cam.label || ('Camera ' + (idx + 1));
                if (preferredDeviceId && cam.deviceId === preferredDeviceId) {
                    opt.selected = true;
                }
                cameraSelect.appendChild(opt);
            });
            if (switchBtn) {
                switchBtn.disabled = cams.length < 2;
            }
        }).catch(function () {
            // Silently keep fallback USB scanner available
        });
    }

    function sendScannedToken(rawToken) {
        var cleaned = (rawToken || '').trim();
        if (!cleaned || submittingScan) {
            return;
        }
        submittingScan = true;
        setStatus('Verifying QR code...', 'warn');

        if (usbInput) {
            usbInput.value = '';
        }

        var formData = new FormData();
        formData.append('csrf_token', csrfToken);
        formData.append('qr_token', cleaned);

        fetch(scanEndpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-CSRF-Token': csrfToken
            },
            body: formData
        }).then(function (resp) {
            return resp.json().then(function (data) {
                return { ok: resp.ok, data: data };
            });
        }).then(function (res) {
            submittingScan = false;
            if (res.ok && res.data && res.data.ok && res.data.challenge_token) {
                stopCamera();
                lastChallengeToken = res.data.challenge_token;
                if (scanContainer) {
                    scanContainer.hidden = true;
                }
                var flow = (res.data.flow || 'LOGIN').toUpperCase();
                if (flow === 'SETUP') {
                    showSetupForm('staff_qr_setup', 'Set Your Secret PIN', 'Set PIN & Login', res.data.message || 'QR code detected. Please set your 6-digit secret PIN to activate.');
                } else {
                    if (setupSection) {
                        setupSection.hidden = true;
                    }
                    if (challengeInput) {
                        challengeInput.value = lastChallengeToken;
                    }
                    if (pinSection) {
                        pinSection.hidden = false;
                    }
                    setStatus(res.data.message || 'QR code detected. Please enter your secret PIN.', 'ok');
                    if (pinInput) {
                        pinInput.value = '';
                        pinInput.focus();
                    }
                }
            } else {
                var errMsg = (res.data && res.data.message) ? res.data.message : 'Unable to sign in. Check your QR code and PIN.';
                setStatus(errMsg, 'err');
                scanningPaused = false;
                if (activeStream && rafId === null) {
                    rafId = requestAnimationFrame(scanFrame);
                }
            }
        }).catch(function () {
            submittingScan = false;
            setStatus('Unable to verify QR code right now. Please try again.', 'err');
            scanningPaused = false;
        });
    }

    function scanFrame(timestamp) {
        if (scanningPaused || !video || !canvas || !activeStream) {
            return;
        }
        var nowTs = typeof timestamp === 'number' ? timestamp : Date.now();
        if (nowTs - lastScanAt >= SCAN_INTERVAL_MS) {
            lastScanAt = nowTs;
            if (video.readyState === video.HAVE_ENOUGH_DATA && typeof window.jsQR === 'function') {
                var vw = video.videoWidth;
                var vh = video.videoHeight;
                if (vw > 0 && vh > 0) {
                    // Downscale to prevent high memory spikes on mobile browsers
                    var scale = vw > MAX_SCAN_WIDTH ? (MAX_SCAN_WIDTH / vw) : 1;
                    var w = Math.max(1, Math.round(vw * scale));
                    var h = Math.max(1, Math.round(vh * scale));
                    if (canvas.width !== w || canvas.height !== h) {
                        canvas.width = w;
                        canvas.height = h;
                    }
                    if (!scanCtx) {
                        scanCtx = canvas.getContext('2d', { willReadFrequently: true });
                    }
                    if (scanCtx) {
                        scanCtx.drawImage(video, 0, 0, w, h);
                        var imageData = scanCtx.getImageData(0, 0, w, h);
                        var code = window.jsQR(imageData.data, w, h, { inversionAttempts: 'dontInvert' });
                        if (code && code.data) {
                            var now = Date.now();
                            if (now - lastDetectedAt > 1200) {
                                lastDetectedAt = now;
                                scanningPaused = true;
                                sendScannedToken(code.data);
                                return;
                            }
                        }
                    }
                }
            }
        }
        rafId = requestAnimationFrame(scanFrame);
    }

    function startCamera(deviceId) {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            setStatus('Camera API unavailable in this browser. Use a USB QR scanner below.', 'err');
            return;
        }
        stopCamera();
        var videoConstraints = deviceId
            ? { deviceId: { exact: deviceId }, width: { ideal: 640 }, height: { ideal: 480 } }
            : { facingMode: 'environment', width: { ideal: 640 }, height: { ideal: 480 } };
        var constraints = {
            audio: false,
            video: videoConstraints
        };
        setStatus('Requesting camera permission...', 'warn');
        navigator.mediaDevices.getUserMedia(constraints).then(function (stream) {
            activeStream = stream;
            if (video) {
                video.srcObject = stream;
                video.setAttribute('playsinline', 'true');
                video.muted = true;
                var playPromise = video.play();
                if (playPromise && typeof playPromise.catch === 'function') {
                    playPromise.catch(function () {});
                }
            }
            scanningPaused = false;
            lastScanAt = 0;
            if (startBtn) {
                startBtn.disabled = true;
            }
            if (stopBtn) {
                stopBtn.disabled = false;
            }
            setStatus('Point your Staff QR card at the camera.', 'ok');
            var track = stream.getVideoTracks()[0];
            var actualId = track && track.getSettings ? track.getSettings().deviceId : '';
            populateCameras(actualId);
            rafId = requestAnimationFrame(scanFrame);
        }).catch(function () {
            setStatus('Camera access denied or unavailable. Use a USB QR scanner below.', 'err');
        });
    }

    if (startBtn) {
        startBtn.addEventListener('click', function () {
            var chosenId = cameraSelect && cameraSelect.value ? cameraSelect.value : '';
            startCamera(chosenId);
        });
    }

    if (stopBtn) {
        stopBtn.addEventListener('click', function () {
            stopCamera();
            setStatus('Camera stopped.', 'warn');
        });
    }

    if (switchBtn && cameraSelect) {
        switchBtn.addEventListener('click', function () {
            if (cameraSelect.options.length < 2) {
                return;
            }
            var nextIdx = (cameraSelect.selectedIndex + 1) % cameraSelect.options.length;
            cameraSelect.selectedIndex = nextIdx;
            if (activeStream) {
                startCamera(cameraSelect.value);
            }
        });
    }

    if (cameraSelect) {
        cameraSelect.addEventListener('change', function () {
            if (activeStream && cameraSelect.value) {
                startCamera(cameraSelect.value);
            }
        });
    }

    if (usbSubmitBtn && usbInput) {
        usbSubmitBtn.addEventListener('click', function () {
            sendScannedToken(usbInput.value);
        });
        usbInput.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') {
                ev.preventDefault();
                sendScannedToken(usbInput.value);
            }
        });
    }

    if (scannerForm) {
        scannerForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            if (usbInput) {
                sendScannedToken(usbInput.value);
            }
        });
    }

    function showSetupForm(methodValue, headingText, submitLabel, statusMsg) {
        if (pinSection) {
            pinSection.hidden = true;
        }
        if (setupHeading) {
            setupHeading.textContent = headingText;
        }
        if (setupMethod) {
            setupMethod.value = methodValue;
        }
        if (setupSubmitBtn) {
            setupSubmitBtn.textContent = submitLabel;
            setupSubmitBtn.disabled = false;
        }
        if (setupChallengeInput) {
            setupChallengeInput.value = lastChallengeToken;
        }
        if (setupPasswordInput) {
            setupPasswordInput.value = '';
        }
        if (setupNewPinInput) {
            setupNewPinInput.value = '';
        }
        if (setupConfirmPinInput) {
            setupConfirmPinInput.value = '';
        }
        if (setupSection) {
            setupSection.hidden = false;
        }
        setStatus(statusMsg, 'ok');
        if (setupPasswordInput) {
            setupPasswordInput.focus();
        }
    }

    function resetToScanView() {
        lastChallengeToken = '';
        if (challengeInput) {
            challengeInput.value = '';
        }
        if (setupChallengeInput) {
            setupChallengeInput.value = '';
        }
        if (pinInput) {
            pinInput.value = '';
        }
        if (setupPasswordInput) {
            setupPasswordInput.value = '';
        }
        if (setupNewPinInput) {
            setupNewPinInput.value = '';
        }
        if (setupConfirmPinInput) {
            setupConfirmPinInput.value = '';
        }
        if (pinSection) {
            pinSection.hidden = true;
        }
        if (setupSection) {
            setupSection.hidden = true;
        }
        if (scanContainer) {
            scanContainer.hidden = false;
        }
        setStatus('Scan your Staff QR card to continue.', '');
    }

    if (cancelBtn) {
        cancelBtn.addEventListener('click', resetToScanView);
    }
    if (setupCancelBtn) {
        setupCancelBtn.addEventListener('click', resetToScanView);
    }
    if (backLoginBtn) {
        backLoginBtn.addEventListener('click', function () {
            resetToScanView();
            switchTab('password');
        });
    }
    if (setupBackBtn) {
        setupBackBtn.addEventListener('click', function () {
            resetToScanView();
            switchTab('password');
        });
    }
    if (forgotBtn) {
        forgotBtn.addEventListener('click', function () {
            if (!lastChallengeToken) {
                resetToScanView();
                return;
            }
            showSetupForm('staff_qr_reset', 'Reset Forgotten Secret PIN', 'Reset PIN & Login', 'Confirm your account password and choose a new 6-digit Secret PIN.');
        });
    }

    // Loading state on form submission
    ['staff-qr-login-form', 'staff-qr-setup-form'].forEach(function (formId) {
        var f = document.getElementById(formId);
        if (!f) {
            return;
        }
        f.addEventListener('submit', function () {
            var btn = f.querySelector('button[type="submit"]');
            if (btn && !btn.disabled) {
                btn.disabled = true;
                var loadingTxt = f.getAttribute('data-loading-text') || 'Submitting...';
                btn.textContent = loadingTxt;
            }
        });
    });

    // QR input-method selector pills (show only active method, stop camera on switch)
    var methodPills = document.querySelectorAll('.lg-method-pill[data-qr-mode]');
    var modeCamera = document.getElementById('qr-mode-camera');
    var modeUsb = document.getElementById('qr-mode-usb');
    var modeUpload = document.getElementById('qr-mode-upload');

    if (methodPills.length > 0) {
        methodPills.forEach(function (pill) {
            pill.addEventListener('click', function () {
                var targetMode = pill.getAttribute('data-qr-mode') || 'camera';
                if (targetMode !== 'camera') {
                    stopCamera();
                }
                methodPills.forEach(function (p) {
                    var active = p === pill;
                    p.classList.toggle('is-active', active);
                    p.setAttribute('aria-selected', String(active));
                });
                if (modeCamera) { modeCamera.hidden = targetMode !== 'camera'; }
                if (modeUsb) { modeUsb.hidden = targetMode !== 'usb'; }
                if (modeUpload) { modeUpload.hidden = targetMode !== 'upload'; }
                if (targetMode === 'usb' && usbInput) {
                    usbInput.focus();
                }
            });
        });
    }

    // Bind browser-local Upload QR Code Image helper when enabled by environment flag
    if (window.JtStaffQrImageDecode && document.getElementById('staff-qr-image-input')) {
        var chooseBtn = document.getElementById('staff-qr-choose-image-btn');
        window.JtStaffQrImageDecode.bind({
            fileInputId: 'staff-qr-image-input',
            chooseBtnId: 'staff-qr-choose-image-btn',
            removeBtnId: 'staff-qr-remove-image-btn',
            fileNameId: 'staff-qr-image-filename',
            actionsWrapId: 'staff-qr-image-actions',
            onProcessing: function (msg) {
                stopCamera();
                setStatus(msg, 'warn');
            },
            onSuccess: function (token) {
                if (chooseBtn) {
                    chooseBtn.textContent = 'Choose Another Image';
                }
                sendScannedToken(token);
            },
            onError: function (msg) {
                setStatus(msg, 'err');
            },
            onClear: function () {
                if (chooseBtn) {
                    chooseBtn.textContent = 'Upload QR Code Image';
                }
                setStatus('Scan your official Staff QR card or upload a QR image.', '');
            }
        });
    }

    // Enforce numeric-only typing on all PIN inputs
    document.querySelectorAll('[data-pin-numeric]').forEach(function (el) {
        el.addEventListener('input', function () {
            this.value = this.value.replace(/[^0-9]/g, '').slice(0, 6);
        });
    });

    window.addEventListener('beforeunload', function () {
        stopCamera();
    });

    // If server returned page in QR tab (e.g., failed PIN attempt), keep QR tab selected
    if (panelQrPin.getAttribute('data-initial-tab') === 'qr') {
        switchTab('qr');
    }
})();
