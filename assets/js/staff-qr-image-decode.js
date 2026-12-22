/**
 * JUDICIAL TRACK — Browser-Local Staff QR Code Image Decoder
 * Uses locally hosted /assets/vendor/qr-decoder/jsQR.js and HTML Canvas.
 *
 * Security invariants:
 * - Decodes images strictly inside the browser (never uploaded to server).
 * - Uses FileReader.readAsDataURL() (compatible with strict img-src 'self' data: CSP).
 * - Enforces PNG/JPG/JPEG/WEBP, 5 MB max file size, and safe dimension limits.
 * - Rejects JT1-... case bundle/document QR codes and non-staff QR formats.
 * - Never writes decoded QR tokens to DOM text, URL, console logs, or browser storage.
 */
(function (window) {
    'use strict';

    var MAX_FILE_BYTES = 5 * 1024 * 1024; // 5 MB
    var MAX_DIMENSION = 4096;
    var MAX_PIXELS = 16777216; // 4096 x 4096
    var MAX_DECODE_SIDE = 1600;
    var ALLOWED_MIMES = ['image/png', 'image/jpeg', 'image/webp'];
    var ALLOWED_EXT_RE = /\.(png|jpe?g|webp)$/i;
    var STAFF_QR_RE = /^JT-STAFF-[0-9a-f]{64}$/i;
    var BUNDLE_DOC_QR_RE = /^JT1-[0-9A-Fa-f]{40}$/;

    function decodeImageElement(img) {
        if (typeof window.jsQR !== 'function') {
            return { ok: false, error: 'Local QR decoder library is unavailable. Please refresh the page.' };
        }

        var w = img.naturalWidth || img.width || 0;
        var h = img.naturalHeight || img.height || 0;

        if (w <= 0 || h <= 0) {
            return { ok: false, error: 'Invalid image. Unable to read image dimensions.' };
        }
        if (w > MAX_DIMENSION || h > MAX_DIMENSION || (w * h) > MAX_PIXELS) {
            return {
                ok: false,
                error: 'Image dimensions exceed safe limits (maximum 4096 × 4096 pixels). Please choose a smaller image.'
            };
        }

        var canvas = document.createElement('canvas');
        var ctx = canvas.getContext('2d', { willReadFrequently: true });
        if (!ctx) {
            return { ok: false, error: 'Unable to process image in this browser.' };
        }

        var attempts = [1];
        var longest = Math.max(w, h);
        if (longest > MAX_DECODE_SIDE) {
            attempts = [MAX_DECODE_SIDE / longest];
        } else if (longest < 600) {
            attempts = [1, 2];
        }

        // Add white quiet-zone padding so tightly cropped screenshots decode reliably
        var pad = 32;
        var decoded = null;
        for (var i = 0; i < attempts.length; i++) {
            var scale = attempts[i];
            var dw = Math.max(1, Math.round(w * scale));
            var dh = Math.max(1, Math.round(h * scale));
            var cw = dw + (pad * 2);
            var ch = dh + (pad * 2);
            canvas.width = cw;
            canvas.height = ch;
            ctx.fillStyle = '#FFFFFF';
            ctx.fillRect(0, 0, cw, ch);
            ctx.drawImage(img, pad, pad, dw, dh);

            try {
                var imageData = ctx.getImageData(0, 0, cw, ch);
                var result = window.jsQR(imageData.data, cw, ch, { inversionAttempts: 'attemptBoth' });
                if (result && typeof result.data === 'string' && result.data.trim() !== '') {
                    decoded = result.data.trim();
                    break;
                }
            } catch (err) {
                return { ok: false, error: 'Unreadable QR code image. Please use a clear, uncorrupted image.' };
            }
        }

        // Clear canvas buffer promptly
        canvas.width = 0;
        canvas.height = 0;

        if (!decoded) {
            return {
                ok: false,
                error: 'No readable QR code found in the selected image. Ensure the QR code is clear and unobstructed.'
            };
        }

        if (BUNDLE_DOC_QR_RE.test(decoded)) {
            return {
                ok: false,
                error: 'Incorrect QR category. Case bundle and individual document QR codes cannot be used for staff authentication.'
            };
        }

        if (!STAFF_QR_RE.test(decoded)) {
            return {
                ok: false,
                error: 'Incorrect QR category. Please select an official Staff QR card image.'
            };
        }

        return { ok: true, token: decoded };
    }

    function bindStaffQrImageUpload(cfg) {
        var fileInput = document.getElementById(cfg.fileInputId);
        if (!fileInput) {
            return;
        }

        var chooseBtn = document.getElementById(cfg.chooseBtnId);
        var removeBtn = document.getElementById(cfg.removeBtnId);
        var fileNameEl = document.getElementById(cfg.fileNameId);
        var actionsWrap = document.getElementById(cfg.actionsWrapId);

        function reportError(msg) {
            if (typeof cfg.onError === 'function') {
                cfg.onError(msg);
            }
        }

        function resetSelection(notifyClear) {
            fileInput.value = '';
            if (fileNameEl) {
                fileNameEl.textContent = '';
                fileNameEl.hidden = true;
            }
            if (actionsWrap) {
                actionsWrap.hidden = true;
            }
            if (notifyClear && typeof cfg.onClear === 'function') {
                cfg.onClear();
            }
        }

        if (chooseBtn) {
            chooseBtn.addEventListener('click', function () {
                fileInput.value = '';
                fileInput.click();
            });
        }

        if (removeBtn) {
            removeBtn.addEventListener('click', function () {
                resetSelection(true);
            });
        }

        fileInput.addEventListener('change', function () {
            var file = fileInput.files && fileInput.files[0] ? fileInput.files[0] : null;
            if (!file) {
                return;
            }

            if (fileNameEl) {
                fileNameEl.textContent = 'Selected: ' + file.name;
                fileNameEl.hidden = false;
            }
            if (actionsWrap) {
                actionsWrap.hidden = false;
            }

            var mimeOk = file.type && ALLOWED_MIMES.indexOf(file.type.toLowerCase()) !== -1;
            var extOk = ALLOWED_EXT_RE.test(file.name || '');
            if (!mimeOk && !extOk) {
                reportError('Unsupported image format. Please choose a PNG, JPG, JPEG, or WEBP image.');
                return;
            }
            if (file.type && !mimeOk) {
                reportError('Unsupported image format. Please choose a PNG, JPG, JPEG, or WEBP image.');
                return;
            }

            if (file.size <= 0) {
                reportError('Invalid image. The selected file is empty.');
                return;
            }

            if (file.size > MAX_FILE_BYTES) {
                reportError('Image file is too large. Maximum allowed size is 5 MB.');
                return;
            }

            if (typeof cfg.onProcessing === 'function') {
                cfg.onProcessing('Decoding QR code locally in your browser...');
            }

            var reader = new FileReader();
            reader.onload = function () {
                var img = new Image();
                var handled = false;
                img.onload = function () {
                    if (handled) {
                        return;
                    }
                    handled = true;
                    img.onload = null;
                    img.onerror = null;
                    var res = decodeImageElement(img);
                    img.removeAttribute('src');
                    if (res.ok) {
                        if (typeof cfg.onSuccess === 'function') {
                            cfg.onSuccess(res.token);
                        }
                    } else {
                        reportError(res.error);
                    }
                };
                img.onerror = function () {
                    if (handled) {
                        return;
                    }
                    handled = true;
                    img.onload = null;
                    img.onerror = null;
                    reportError('Invalid image. The selected file could not be loaded as a valid image.');
                };
                img.src = typeof reader.result === 'string' ? reader.result : '';
            };
            reader.onerror = function () {
                reportError('Invalid image. Unable to read the selected file.');
            };
            reader.readAsDataURL(file);
        });
    }

    window.JtStaffQrImageDecode = {
        bind: bindStaffQrImageUpload
    };
})(window);
