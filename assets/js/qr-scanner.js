/**
 * JUDICIAL TRACK — Phase 07 Local QR Camera & Image-Upload Decoder
 * Uses locally hosted /assets/vendor/qr-decoder/jsQR.js. Zero external calls.
 * Strictly Vanilla JS, CSP script-src 'self' compliant.
 */
(function () {
    'use strict';

    var root = document.getElementById('jt-qr-scanner');
    if (!root) {
        return;
    }

    var mode = root.getAttribute('data-scan-mode') || 'dispatch';
    var resolveUrl = root.getAttribute('data-resolve-url') || '/movement/scan_resolve.php';
    var csrfInput = root.querySelector('input[name="csrf_token"]');
    var csrfToken = csrfInput ? csrfInput.value : '';

    var video = document.getElementById('qr-video');
    var canvas = document.getElementById('qr-canvas');
    var cameraSelect = document.getElementById('qr-camera-select');
    var statusEl = document.getElementById('qr-scan-status');
    var startBtn = document.getElementById('qr-start-btn');
    var stopBtn = document.getElementById('qr-stop-btn');
    var rescanBtn = document.getElementById('qr-rescan-btn');
    var fileInput = document.getElementById('qr-file-input');
    var manualTokenInput = document.getElementById('qr-manual-token');
    var manualLookupBtn = document.getElementById('qr-manual-lookup-btn');

    var activeStream = null;
    var rafId = null;
    var scanningPaused = false;
    var resolving = false;
    var lastDetectedAt = 0;

    function setStatus(msg, level) {
        if (!statusEl) {
            return;
        }
        statusEl.textContent = msg;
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
                var noneOpt = document.createElement('option');
                noneOpt.value = '';
                noneOpt.textContent = 'No camera device detected';
                cameraSelect.appendChild(noneOpt);
                cameraSelect.disabled = true;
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
        }).catch(function () {
            // Non-fatal camera enumeration fallback
        });
    }

    function submitResolvedToken(token) {
        var normalized = String(token || '').trim().toUpperCase();
        if (!normalized || resolving) {
            return;
        }
        if (!/^JT1-[0-9A-F]{40}$/.test(normalized)) {
            setStatus('Invalid QR format detected. Scan an official JUDICIAL TRACK QR label.', 'err');
            scanningPaused = false;
            if (activeStream) {
                rafId = requestAnimationFrame(scanFrame);
            }
            return;
        }

        resolving = true;
        stopCamera();
        setStatus('QR detected. Validating identity with server...', 'warn');

        var body = new URLSearchParams();
        body.set('csrf_token', csrfToken);
        body.set('qr_token', normalized);
        body.set('mode', mode);

        fetch(resolveUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: body.toString()
        }).then(function (resp) {
            return resp.json().then(function (data) {
                return { status: resp.status, data: data };
            });
        }).then(function (res) {
            resolving = false;
            if (!res.data || !res.data.ok) {
                var errMsg = (res.data && res.data.error) ? res.data.error : 'QR verification failed.';
                setStatus(errMsg, 'err');
                if (rescanBtn) {
                    rescanBtn.hidden = false;
                }
                if (window.JtMovementUI && typeof window.JtMovementUI.showResolveError === 'function') {
                    window.JtMovementUI.showResolveError(errMsg);
                }
                return;
            }
            setStatus('Verified ' + (res.data.payload.entity_kind === 'CASE_BUNDLE' ? 'Case Bundle' : 'Individual Document') + ' QR identity.', 'ok');
            if (rescanBtn) {
                rescanBtn.hidden = false;
            }
            if (window.JtMovementUI && typeof window.JtMovementUI.onQrResolved === 'function') {
                window.JtMovementUI.onQrResolved(res.data.payload);
            }
        }).catch(function () {
            resolving = false;
            setStatus('Unable to reach server for QR verification. Check local connection and try again.', 'err');
            if (rescanBtn) {
                rescanBtn.hidden = false;
            }
        });
    }

    function scanFrame() {
        if (scanningPaused || !video || !canvas || video.readyState < 2) {
            if (!scanningPaused && activeStream) {
                rafId = requestAnimationFrame(scanFrame);
            }
            return;
        }
        var now = Date.now();
        if (now - lastDetectedAt < 140) {
            rafId = requestAnimationFrame(scanFrame);
            return;
        }
        lastDetectedAt = now;

        var w = video.videoWidth;
        var h = video.videoHeight;
        if (w > 0 && h > 0 && typeof window.jsQR === 'function') {
            canvas.width = w;
            canvas.height = h;
            var ctx = canvas.getContext('2d', { willReadFrequently: true });
            if (ctx) {
                ctx.drawImage(video, 0, 0, w, h);
                var img = ctx.getImageData(0, 0, w, h);
                var code = window.jsQR(img.data, w, h, { inversionAttempts: 'attemptBoth' });
                if (code && code.data) {
                    submitResolvedToken(code.data);
                    return;
                }
            }
        }
        rafId = requestAnimationFrame(scanFrame);
    }

    function startCamera(deviceId) {
        if (window.isSecureContext === false) {
            setStatus('Camera blocked: mobile/LAN access requires HTTPS (localhost works over HTTP). Use HTTPS or upload a QR image below.', 'warn');
            return;
        }
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            setStatus('Browser camera API unavailable on this device. Use the local QR image upload fallback below.', 'warn');
            return;
        }

        stopCamera();
        setStatus('Requesting camera permission...', 'warn');

        var videoConstraints = deviceId
            ? { deviceId: { exact: deviceId }, width: { ideal: 1280 }, height: { ideal: 720 } }
            : { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } };

        navigator.mediaDevices.getUserMedia({ video: videoConstraints, audio: false })
            .then(function (stream) {
                activeStream = stream;
                scanningPaused = false;
                if (video) {
                    video.srcObject = stream;
                    video.setAttribute('playsinline', 'true');
                    video.play().catch(function () {});
                }
                if (stopBtn) {
                    stopBtn.disabled = false;
                }
                if (startBtn) {
                    startBtn.disabled = true;
                }
                if (rescanBtn) {
                    rescanBtn.hidden = true;
                }
                var tracks = stream.getVideoTracks();
                var activeDeviceId = tracks.length > 0 && tracks[0].getSettings ? tracks[0].getSettings().deviceId : '';
                populateCameras(activeDeviceId);
                setStatus('Camera active. Align the physical QR label inside the gold frame.', 'ok');
                rafId = requestAnimationFrame(scanFrame);
            })
            .catch(function (err) {
                var name = err && err.name ? err.name : '';
                if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
                    setStatus('Camera permission denied. Allow browser camera access or upload a QR image below.', 'err');
                } else if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
                    setStatus('No working camera found on this device. Upload a local QR image or use a connected USB QR reader below.', 'warn');
                } else if (name === 'NotReadableError' || name === 'TrackStartError') {
                    setStatus('Camera is currently busy in another application. Close other camera apps and retry.', 'err');
                } else {
                    setStatus('Unable to start camera (' + (name || 'unknown error') + '). Upload a local QR image below.', 'err');
                }
                populateCameras('');
            });
    }

    if (fileInput) {
        fileInput.addEventListener('change', function () {
            var file = fileInput.files && fileInput.files[0];
            if (!file) {
                return;
            }
            if (typeof window.jsQR !== 'function') {
                setStatus('Local QR decoder library not loaded.', 'err');
                return;
            }
            var reader = new FileReader();
            reader.onload = function (ev) {
                var img = new Image();
                img.onload = function () {
                    if (!canvas) {
                        return;
                    }
                    canvas.width = img.naturalWidth || img.width;
                    canvas.height = img.naturalHeight || img.height;
                    var ctx = canvas.getContext('2d', { willReadFrequently: true });
                    if (!ctx) {
                        return;
                    }
                    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
                    var data = ctx.getImageData(0, 0, canvas.width, canvas.height);
                    var decoded = window.jsQR(data.data, canvas.width, canvas.height, { inversionAttempts: 'attemptBoth' });
                    if (decoded && decoded.data) {
                        submitResolvedToken(decoded.data);
                    } else {
                        setStatus('No readable QR code found in the selected image.', 'err');
                    }
                    fileInput.value = '';
                };
                img.onerror = function () {
                    setStatus('Selected file is not a valid image.', 'err');
                };
                img.src = String(ev.target && ev.target.result ? ev.target.result : '');
            };
            reader.readAsDataURL(file);
        });
    }

    if (manualLookupBtn && manualTokenInput) {
        manualLookupBtn.addEventListener('click', function () {
            submitResolvedToken(manualTokenInput.value);
        });
        manualTokenInput.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') {
                ev.preventDefault();
                submitResolvedToken(manualTokenInput.value);
            }
        });
    }

    if (startBtn) {
        startBtn.addEventListener('click', function () {
            var chosen = cameraSelect && cameraSelect.value ? cameraSelect.value : '';
            startCamera(chosen);
        });
    }
    if (stopBtn) {
        stopBtn.addEventListener('click', function () {
            stopCamera();
            setStatus('Camera paused. Click Start Camera or Rescan to resume.', 'warn');
        });
    }
    if (cameraSelect) {
        cameraSelect.addEventListener('change', function () {
            if (cameraSelect.value) {
                startCamera(cameraSelect.value);
            }
        });
    }
    if (rescanBtn) {
        rescanBtn.addEventListener('click', function () {
            if (window.JtMovementUI && typeof window.JtMovementUI.resetPanel === 'function') {
                window.JtMovementUI.resetPanel();
            }
            var chosen = cameraSelect && cameraSelect.value ? cameraSelect.value : '';
            startCamera(chosen);
        });
    }

    window.addEventListener('pagehide', stopCamera);
    window.addEventListener('beforeunload', stopCamera);

    // Open scanner camera immediately when landing on Dispatch / Receive (unless already showing a POST result card)
    if (root.getAttribute('data-auto-start') === '1') {
        startCamera('');
    }
})();
