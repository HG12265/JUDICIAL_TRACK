/**
 * JUDICIAL TRACK — CSP-safe Camera QR Scanner & Numeric PIN helper for Account Settings
 */
(function () {
    'use strict';

    document.querySelectorAll('[data-pin-field]').forEach(function (input) {
        input.addEventListener('input', function () {
            this.value = this.value.replace(/[^0-9]/g, '').slice(0, 6);
        });
    });

    var startBtn = document.getElementById('acct-qr-start-btn');
    var stopBtn = document.getElementById('acct-qr-stop-btn');
    var videoWrap = document.getElementById('acct-qr-video-wrap');
    var video = document.getElementById('acct-qr-video');
    var canvas = document.getElementById('acct-qr-canvas');
    var statusEl = document.getElementById('acct-qr-status');
    var tokenInput = document.getElementById('setup_staff_qr_token');

    if (!startBtn || !video || !canvas || !tokenInput) {
        return;
    }

    var activeStream = null;
    var rafId = null;

    function showStatus(msg, level) {
        if (!statusEl) {
            return;
        }
        statusEl.hidden = false;
        statusEl.textContent = msg;
        statusEl.classList.remove('is-ok', 'is-warn', 'is-err');
        if (level) {
            statusEl.classList.add('is-' + level);
        }
    }

    function stopCamera() {
        if (rafId !== null) {
            cancelAnimationFrame(rafId);
            rafId = null;
        }
        if (activeStream) {
            activeStream.getTracks().forEach(function (t) { t.stop(); });
            activeStream = null;
        }
        video.srcObject = null;
        if (videoWrap) {
            videoWrap.hidden = true;
        }
        startBtn.disabled = false;
        if (stopBtn) {
            stopBtn.disabled = true;
        }
    }

    function tick() {
        if (!activeStream) {
            return;
        }
        if (video.readyState === video.HAVE_ENOUGH_DATA && typeof window.jsQR === 'function') {
            canvas.width = video.videoWidth;
            canvas.height = video.videoHeight;
            var ctx = canvas.getContext('2d', { willReadFrequently: true });
            ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
            var img = ctx.getImageData(0, 0, canvas.width, canvas.height);
            var code = window.jsQR(img.data, canvas.width, canvas.height, { inversionAttempts: 'dontInvert' });
            if (code && code.data) {
                tokenInput.value = code.data.trim();
                stopCamera();
                showStatus('Staff QR captured. Enter your new 6-digit PIN below.', 'ok');
                return;
            }
        }
        rafId = requestAnimationFrame(tick);
    }

    startBtn.addEventListener('click', function () {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            showStatus('Camera unavailable. Focus the QR input and scan with a USB scanner.', 'err');
            return;
        }
        showStatus('Requesting camera permission...', 'warn');
        navigator.mediaDevices.getUserMedia({ audio: false, video: { facingMode: 'environment' } })
            .then(function (stream) {
                activeStream = stream;
                video.srcObject = stream;
                video.play();
                if (videoWrap) {
                    videoWrap.hidden = false;
                }
                startBtn.disabled = true;
                if (stopBtn) {
                    stopBtn.disabled = false;
                }
                showStatus('Point your issued Staff QR card at the camera.', 'ok');
                rafId = requestAnimationFrame(tick);
            })
            .catch(function () {
                showStatus('Camera access denied or unavailable. Use a USB QR scanner instead.', 'err');
            });
    });

    if (stopBtn) {
        stopBtn.addEventListener('click', function () {
            stopCamera();
            showStatus('Camera stopped.', 'warn');
        });
    }

    if (window.JtStaffQrImageDecode && document.getElementById('acct-qr-image-input')) {
        var chooseBtn = document.getElementById('acct-qr-choose-image-btn');
        window.JtStaffQrImageDecode.bind({
            fileInputId: 'acct-qr-image-input',
            chooseBtnId: 'acct-qr-choose-image-btn',
            removeBtnId: 'acct-qr-remove-image-btn',
            fileNameId: 'acct-qr-image-filename',
            actionsWrapId: 'acct-qr-image-actions',
            onProcessing: function (msg) {
                stopCamera();
                showStatus(msg, 'warn');
            },
            onSuccess: function (token) {
                tokenInput.value = token;
                if (chooseBtn) {
                    chooseBtn.textContent = 'Choose Another Image';
                }
                showStatus('QR code detected. Please enter your secret PIN.', 'ok');
            },
            onError: function (msg) {
                tokenInput.value = '';
                showStatus(msg, 'err');
            },
            onClear: function () {
                tokenInput.value = '';
                if (chooseBtn) {
                    chooseBtn.textContent = 'Upload QR Code Image';
                }
                if (statusEl) {
                    statusEl.hidden = true;
                }
            }
        });
    }

    window.addEventListener('beforeunload', stopCamera);
})();
