/* ==========================================================================
   YESNET — Script Halaman Register
   File : assets/js/register.js
   Tanpa library. Semua fitur aktif lewat atribut data-* sehingga
   aman dipakai bersama di beberapa halaman.
   ========================================================================== */
(function () {
    'use strict';

    var doc = document;
    var body = doc.body;
    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function $(sel, ctx) { return (ctx || doc).querySelector(sel); }
    function $$(sel, ctx) { return Array.prototype.slice.call((ctx || doc).querySelectorAll(sel)); }
    function byId(id) { return id ? doc.getElementById(id) : null; }

    /* ------------------------------------------------------------------
     | 1. BACKGROUND PARALLAX (gerak perlahan mengikuti kursor)
     * ------------------------------------------------------------------ */
    (function parallax() {
        var bg = $('.page-background');
        if (!bg || reduceMotion || !window.matchMedia('(pointer: fine)').matches) return;
        var raf = null, tx = 0, ty = 0;
        window.addEventListener('mousemove', function (e) {
            tx = (e.clientX / window.innerWidth - 0.5) * 2;
            ty = (e.clientY / window.innerHeight - 0.5) * 2;
            if (raf) return;
            raf = requestAnimationFrame(function () {
                bg.style.setProperty('--px', tx.toFixed(3));
                bg.style.setProperty('--py', ty.toFixed(3));
                raf = null;
            });
        }, { passive: true });
    })();

    /* ------------------------------------------------------------------
     | 2. TRANSISI HALAMAN (link ber-atribut data-transition)
     * ------------------------------------------------------------------ */
    function leavePage(href) {
        if (reduceMotion) { window.location.href = href; return; }
        body.classList.add('is-leaving');
        setTimeout(function () { window.location.href = href; }, 320);
    }

    $$('a[data-transition]').forEach(function (a) {
        a.addEventListener('click', function (e) {
            if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
            if (a.target && a.target !== '_self') return;
            var href = a.getAttribute('href');
            if (!href || href.charAt(0) === '#') return;
            e.preventDefault();
            leavePage(a.href);
        });
    });

    // Kembali lewat tombol Back browser (bfcache): pulihkan tampilan
    window.addEventListener('pageshow', function (e) {
        if (!e.persisted) return;
        body.classList.remove('is-leaving');
        $$('.auth-btn.is-loading').forEach(resetButton);
        $$('.auth-overlay').forEach(function (o) { o.hidden = true; });
        $$('form[data-submitting]').forEach(function (f) { f.removeAttribute('data-submitting'); });
        resetStepperAfterSubmit();
    });

    /* ------------------------------------------------------------------
     | 3. TAMPILKAN / SEMBUNYIKAN PASSWORD
     * ------------------------------------------------------------------ */
    $$('.password-toggle').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = byId(btn.getAttribute('data-target'));
            if (!input) return;
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.setAttribute('aria-label', show ? 'Sembunyikan password' : 'Tampilkan password');
            btn.setAttribute('aria-pressed', show ? 'true' : 'false');
            var icon = $('i', btn);
            if (icon) icon.className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
            input.focus({ preventScroll: true });
            try { var len = input.value.length; input.setSelectionRange(len, len); } catch (err) { /* abaikan */ }
        });
    });

    /* ------------------------------------------------------------------
     | 4. PERINGATAN CAPS LOCK
     * ------------------------------------------------------------------ */
    $$('[data-caps]').forEach(function (input) {
        var warn = byId(input.getAttribute('data-caps'));
        if (!warn) return;
        function check(e) {
            if (typeof e.getModifierState !== 'function') return;
            warn.hidden = !e.getModifierState('CapsLock');
        }
        input.addEventListener('keydown', check);
        input.addEventListener('keyup', check);
        input.addEventListener('blur', function () { warn.hidden = true; });
    });

    /* ------------------------------------------------------------------
     | 5. INDIKATOR KEKUATAN PASSWORD
     * ------------------------------------------------------------------ */
    $$('[data-strength]').forEach(function (input) {
        var bars = byId(input.getAttribute('data-strength'));
        var label = byId(input.getAttribute('data-strength-label'));
        var defaultText = label ? label.textContent : '';
        var names = ['', 'Lemah', 'Cukup', 'Kuat', 'Sangat kuat'];
        var cls = ['', 'bad', 'warn', 'ok', 'ok'];

        function score(v) {
            if (!v) return 0;
            var s = 0;
            if (v.length >= 8) s++;
            if (/[a-z]/.test(v) && /[A-Z]/.test(v)) s++;
            if (/[0-9]/.test(v) && /[A-Za-z]/.test(v)) s++;
            if (/[^A-Za-z0-9]/.test(v) || v.length >= 12) s++;
            if (v.length < 8) s = Math.min(s, 1);
            return Math.max(1, s);
        }

        function update() {
            var v = input.value;
            var s = score(v);
            if (bars) bars.setAttribute('data-level', String(s));
            if (!label) return;
            label.classList.remove('ok', 'warn', 'bad');
            if (!v) { label.textContent = defaultText; return; }
            var needs = [];
            if (v.length < 8) needs.push('min. 8 karakter');
            if (!/[A-Za-z]/.test(v)) needs.push('huruf');
            if (!/[0-9]/.test(v)) needs.push('angka');
            label.textContent = 'Kekuatan: ' + names[s] + (needs.length ? ' — tambahkan ' + needs.join(', ') : '');
            label.classList.add(needs.length ? 'bad' : cls[s]);
        }
        input.addEventListener('input', update);
        update();
    });

    /* ------------------------------------------------------------------
     | 6. KONFIRMASI PASSWORD (data-match)
     * ------------------------------------------------------------------ */
    $$('[data-match]').forEach(function (input) {
        var source = byId(input.getAttribute('data-match'));
        var hint = byId(input.getAttribute('data-match-hint'));
        var defaultText = hint ? hint.textContent : '';
        if (!source) return;

        function update() {
            var mismatch = input.value !== '' && input.value !== source.value;
            input.setCustomValidity(mismatch ? 'Konfirmasi password tidak sama.' : '');
            if (!hint) return;
            hint.classList.remove('ok', 'bad');
            if (!input.value) { hint.textContent = defaultText; return; }
            if (mismatch) { hint.textContent = 'Password belum sama.'; hint.classList.add('bad'); }
            else { hint.textContent = 'Password cocok.'; hint.classList.add('ok'); }
        }
        input.addEventListener('input', update);
        source.addEventListener('input', function () { if (input.value) update(); });
        update();
    });

    /* ------------------------------------------------------------------
     | 7. INPUT KHUSUS ANGKA + PENGHITUNG (NIK)
     * ------------------------------------------------------------------ */
    $$('[data-digits]').forEach(function (input) {
        var max = parseInt(input.getAttribute('data-digits'), 10) || 0;
        var counter = byId(input.getAttribute('data-counter'));
        function update() {
            var clean = input.value.replace(/\D+/g, '');
            if (max) clean = clean.slice(0, max);
            if (clean !== input.value) input.value = clean;
            if (counter) {
                counter.textContent = clean.length + '/' + max;
                counter.classList.toggle('full', clean.length === max);
            }
        }
        input.addEventListener('input', update);
        update();
    });

    /* ------------------------------------------------------------------
     | 8. NOMOR TELEPON INDONESIA (data-phone)
     * ------------------------------------------------------------------ */
    $$('[data-phone]').forEach(function (input) {
        var hint = byId(input.getAttribute('data-phone'));
        var defaultText = hint ? hint.textContent : '';
        function normalize(v) {
            var d = v.replace(/\D+/g, '');
            if (d.indexOf('62') === 0) d = '0' + d.slice(2);
            return d;
        }
        function update() {
            // izinkan hanya angka, +, spasi, minus
            var cleaned = input.value.replace(/[^\d+\s-]/g, '');
            if (cleaned !== input.value) input.value = cleaned;
            if (!hint) return;
            hint.classList.remove('ok', 'bad');
            var n = normalize(cleaned);
            if (!cleaned.trim()) { hint.textContent = defaultText; return; }
            if (/^08[1-9]\d{6,11}$/.test(n)) {
                hint.textContent = 'Nomor valid — OTP WhatsApp/SMS dikirim ke +62 ' + n.slice(1);
                hint.classList.add('ok');
            } else {
                hint.textContent = 'Gunakan nomor seluler Indonesia, contoh 081234567890.';
                if (n.length >= 10) hint.classList.add('bad');
            }
        }
        input.addEventListener('input', update);
        update();
    });

    /* ------------------------------------------------------------------
     | 9. VALIDASI FORM (data-validate) — server tetap jadi penentu akhir
     * ------------------------------------------------------------------ */
    function messageFor(el) {
        var v = el.validity;
        var custom = el.getAttribute('data-msg');
        if (v.customError) return el.validationMessage;
        if (v.valueMissing) {
            var label = el.id ? $('label[for="' + el.id + '"]') : null;
            var name = label ? label.textContent.replace('*', '').trim() : 'Kolom ini';
            return name + ' wajib diisi.';
        }
        if (custom) return custom;
        if (v.typeMismatch && el.type === 'email') return 'Format email tidak valid.';
        if (v.tooShort) return 'Minimal ' + el.getAttribute('minlength') + ' karakter.';
        if (v.tooLong) return 'Maksimal ' + el.getAttribute('maxlength') + ' karakter.';
        if (v.patternMismatch) return 'Format belum sesuai.';
        return el.validationMessage || 'Isian tidak valid.';
    }

    function fieldGroup(el) { return el.closest('.form-group') || el.parentElement; }

    function showFieldState(el, force) {
        var group = fieldGroup(el);
        if (!group) return true;
        // Abaikan kolom kosong yang belum disentuh (kecuali saat submit)
        if (!force && !el.dataset.touched) return el.checkValidity();

        var ok = el.checkValidity();
        var err = $('.field-error', group);
        group.classList.toggle('has-error', !ok);
        group.classList.toggle('is-valid', ok && el.value.trim() !== '');
        el.setAttribute('aria-invalid', ok ? 'false' : 'true');

        if (!ok) {
            if (!err) {
                err = doc.createElement('div');
                err.className = 'field-error';
                err.id = (el.id || 'field') + 'Error';
                var wrap = $('.input-wrapper', group);
                (wrap || el).insertAdjacentElement('afterend', err);
                el.setAttribute('aria-describedby', err.id);
            }
            err.textContent = messageFor(el);
            if (force) { // ulangi animasi getar
                group.classList.remove('has-error'); void group.offsetWidth; group.classList.add('has-error');
            }
        } else if (err) {
            err.remove();
            el.removeAttribute('aria-describedby');
        }
        return ok;
    }

    function showFormError(form, text) {
        var box = byId('formError');
        if (!box) return;
        var msg = $('[data-msg]', box) || box;
        msg.textContent = text;
        box.hidden = false;
        box.classList.remove('shake'); void box.offsetWidth; box.classList.add('shake');
    }

    function hideFormError() {
        var box = byId('formError');
        if (box && box.dataset.server !== '1') box.hidden = true;
    }

    /* Stepper: bar pertama terisi sesuai kelengkapan form */
    var stepBar = $('.stepper .bar');
    function updateProgress(form) {
        if (!stepBar || !form) return;
        var fields = $$('[required]', form);
        if (!fields.length) return;
        var valid = fields.filter(function (f) { return f.value.trim() !== '' && f.checkValidity(); }).length;
        stepBar.style.setProperty('--p', (valid / fields.length * 0.5).toFixed(3));
    }

    function advanceStepper() {
        var steps = $$('.stepper .st');
        if (steps.length < 2) return;
        if (stepBar) stepBar.style.setProperty('--p', '1');
        steps[0].classList.remove('current');
        steps[0].classList.add('done');
        setTimeout(function () { steps[1].classList.add('current'); }, 350);
        var flow = $$('.flow-steps li');
        if (flow.length > 1) {
            flow[0].classList.remove('current'); flow[0].classList.add('done');
            flow[1].classList.add('current');
        }
    }

    function resetStepperAfterSubmit() {
        var steps = $$('.stepper .st');
        if (steps.length < 2 || !steps[0].classList.contains('done')) return;
        steps[0].classList.add('current'); steps[0].classList.remove('done');
        steps[1].classList.remove('current');
        var flow = $$('.flow-steps li');
        if (flow.length > 1) {
            flow[0].classList.add('current'); flow[0].classList.remove('done');
            flow[1].classList.remove('current');
        }
        updateProgress($('form[data-validate]'));
    }

    $$('form[data-validate]').forEach(function (form) {
        var fields = $$('input:not([type=hidden]), textarea, select', form);

        // Saat tombol submit ditekan, tunda validasi blur agar pesan error
        // yang muncul tidak menggeser tombol di tengah klik.
        var pressingSubmit = false;
        $$('[type=submit]', form).forEach(function (btn) {
            btn.addEventListener('pointerdown', function () {
                pressingSubmit = true;
                setTimeout(function () { pressingSubmit = false; }, 600);
            });
        });

        fields.forEach(function (el) {
            el.addEventListener('blur', function (e) {
                if (el.value !== '') el.dataset.touched = '1';
                var to = e.relatedTarget;
                if (pressingSubmit || (to && to.type === 'submit' && to.form === form)) return;
                showFieldState(el);
            });
            el.addEventListener('input', function () {
                if (el.dataset.touched) showFieldState(el);
                updateProgress(form);
            });
        });

        // Konfirmasi password ikut dicek ulang saat password diubah
        $$('[data-match]', form).forEach(function (c) {
            var src = byId(c.getAttribute('data-match'));
            if (src) src.addEventListener('input', function () { if (c.dataset.touched) showFieldState(c); });
        });

        form.addEventListener('submit', function (e) {
            if (form.hasAttribute('data-submitting')) { e.preventDefault(); return; }

            // rapikan spasi sebelum dicek
            fields.forEach(function (el) {
                if (el.type !== 'password' && typeof el.value === 'string') {
                    var t = el.value.trim();
                    if (t !== el.value) el.value = t;
                }
            });

            var firstBad = null, bad = 0;
            fields.forEach(function (el) {
                el.dataset.touched = '1';
                if (!showFieldState(el, true)) { bad++; if (!firstBad) firstBad = el; }
            });

            if (bad) {
                e.preventDefault();
                byId('formError') && (byId('formError').dataset.server = '');
                showFormError(form, bad === 1
                    ? 'Masih ada 1 kolom yang perlu diperbaiki.'
                    : 'Masih ada ' + bad + ' kolom yang perlu diperbaiki.');
                firstBad.focus({ preventScroll: true });
                firstBad.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'center' });
                return;
            }
            hideFormError();
        });

        updateProgress(form);
    });

    /* ------------------------------------------------------------------
     | 10. LOADING SAAT SUBMIT (data-loading) + OVERLAY PROSES
     * ------------------------------------------------------------------ */
    function setLoading(btn) {
        if (!btn || btn.classList.contains('is-loading')) return;
        btn.dataset.html = btn.innerHTML;
        var text = btn.getAttribute('data-loading-text') || 'Memproses...';
        btn.innerHTML = '<span class="btn-spinner" aria-hidden="true"></span><span>' + text.replace(/</g, '&lt;') + '</span>';
        btn.classList.add('is-loading');
        btn.setAttribute('aria-busy', 'true');
        // disable setelah event submit selesai agar form tetap terkirim
        setTimeout(function () { btn.disabled = true; }, 0);
    }

    function resetButton(btn) {
        if (btn.dataset.html) btn.innerHTML = btn.dataset.html;
        btn.classList.remove('is-loading');
        btn.removeAttribute('aria-busy');
        btn.disabled = false;
    }

    function runOverlay(overlay) {
        if (!overlay) return;
        overlay.hidden = false;
        var items = $$('.overlay-steps li', overlay);
        var text = $('.overlay-text', overlay);
        var i = 0;
        function step() {
            if (overlay.hidden) return;
            items.forEach(function (li, idx) {
                li.classList.toggle('done', idx < i);
                li.classList.toggle('active', idx === i);
            });
            if (text && items[i]) text.textContent = items[i].getAttribute('data-text') || '';
            if (i < items.length - 1) { i++; setTimeout(step, 900); }
        }
        step();
    }

    $$('form[data-loading]').forEach(function (form) {
        // listener ini dipasang setelah validasi, jadi berjalan sesudahnya
        form.addEventListener('submit', function (e) {
            if (e.defaultPrevented) return;
            form.setAttribute('data-submitting', '1');
            var btn = e.submitter || $('[type=submit]', form);
            setLoading(btn);
            advanceStepper();
            var overlay = byId(form.getAttribute('data-overlay'));
            if (overlay) setTimeout(function () { runOverlay(overlay); }, 250);
        });
    });

    /* ------------------------------------------------------------------
     | 11. ALERT DARI SERVER: beri efek & fokus
     * ------------------------------------------------------------------ */
    (function serverAlert() {
        var box = byId('formError');
        if (!box || box.hidden) return;
        box.dataset.server = '1';
        setTimeout(function () { box.classList.add('shake'); }, 650);
        // setelah pengguna mulai mengubah data, alert server boleh disembunyikan
        var form = box.parentElement && $('form', box.parentElement);
        if (form) form.addEventListener('input', function once() {
            box.dataset.server = '';
            form.removeEventListener('input', once);
        });
    })();

    /* ------------------------------------------------------------------
     | 12. COUNTDOWN OTP  — <div data-countdown="300"></div>
     |     atau <div data-countdown-until="UNIX_TIMESTAMP"></div>
     |     data-countdown-target="#idTombol" → aktif saat waktu habis
     |     Waktu disinkronkan dengan <body data-now="time()">.
     * ------------------------------------------------------------------ */
    var serverOffset = 0;
    (function () {
        var now = parseInt(body.getAttribute('data-now'), 10);
        if (now) serverOffset = now * 1000 - Date.now();
    })();

    function fmt(sec) {
        var m = Math.floor(sec / 60), s = sec % 60;
        return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
    }

    $$('[data-countdown], [data-countdown-until]').forEach(function (el) {
        var total, endAt;
        var until = parseInt(el.getAttribute('data-countdown-until'), 10);
        if (until) {
            endAt = until * 1000;
            total = parseInt(el.getAttribute('data-countdown-total'), 10) ||
                Math.max(1, Math.round((endAt - (Date.now() + serverOffset)) / 1000));
        } else {
            total = parseInt(el.getAttribute('data-countdown'), 10) || 0;
            endAt = Date.now() + serverOffset + total * 1000;
        }
        var label = el.getAttribute('data-countdown-label') || 'Kode berlaku';
        var expiredText = el.getAttribute('data-countdown-expired') || 'Kode kedaluwarsa';
        var target = el.getAttribute('data-countdown-target') ? $(el.getAttribute('data-countdown-target')) : null;
        var C = 2 * Math.PI * 16;

        el.classList.add('otp-countdown');
        el.setAttribute('role', 'timer');
        el.setAttribute('aria-live', 'off');
        el.innerHTML =
            '<svg viewBox="0 0 40 40" aria-hidden="true"><circle class="ring-bg" cx="20" cy="20" r="16"/>' +
            '<circle class="ring-fg" cx="20" cy="20" r="16" stroke-dasharray="' + C.toFixed(2) + '" stroke-dashoffset="0"/></svg>' +
            '<span><span class="cd-label"></span> <span class="cd-time">--:--</span></span>';
        var ring = $('.ring-fg', el), timeEl = $('.cd-time', el), labelEl = $('.cd-label', el);
        if (target) target.disabled = true;

        function tick() {
            var left = Math.max(0, Math.round((endAt - (Date.now() + serverOffset)) / 1000));
            timeEl.textContent = fmt(left);
            ring.style.strokeDashoffset = (C * (1 - left / Math.max(total, 1))).toFixed(2);
            el.classList.toggle('is-warning', left > 0 && left <= 30);
            if (left <= 0) {
                el.classList.add('is-expired');
                labelEl.textContent = expiredText;
                timeEl.textContent = '00:00';
                if (target) target.disabled = false;
                el.dispatchEvent(new CustomEvent('countdown:end', { bubbles: true }));
                return;
            }
            labelEl.textContent = label;
            setTimeout(tick, 1000 - ((Date.now() + serverOffset) % 1000) + 5);
        }
        tick();
    });

    /* ------------------------------------------------------------------
     | 13. KOTAK INPUT OTP — <div class="otp-inputs" data-otp-target="otp">
     |     berisi 6 <input>; nilai digabung ke <input type=hidden id="otp">
     * ------------------------------------------------------------------ */
    $$('.otp-inputs').forEach(function (wrap) {
        var boxes = $$('input', wrap);
        var hidden = byId(wrap.getAttribute('data-otp-target'));
        function sync() {
            var code = boxes.map(function (b) { return b.value; }).join('');
            if (hidden) hidden.value = code;
            boxes.forEach(function (b) { b.classList.toggle('filled', b.value !== ''); });
            if (code.length === boxes.length && wrap.hasAttribute('data-autosubmit')) {
                var f = wrap.closest('form');
                if (f) { if (f.requestSubmit) f.requestSubmit(); else f.submit(); }
            }
        }
        boxes.forEach(function (b, i) {
            b.setAttribute('inputmode', 'numeric');
            b.setAttribute('maxlength', '1');
            b.setAttribute('autocomplete', i === 0 ? 'one-time-code' : 'off');
            b.addEventListener('input', function () {
                var d = b.value.replace(/\D/g, '');
                if (d.length > 1) { // tempel / autofill
                    d.split('').slice(0, boxes.length - i).forEach(function (ch, k) { boxes[i + k].value = ch; });
                    var nx = boxes[Math.min(i + d.length, boxes.length - 1)];
                    nx.focus();
                } else {
                    b.value = d;
                    if (d && boxes[i + 1]) boxes[i + 1].focus();
                }
                sync();
            });
            b.addEventListener('keydown', function (e) {
                if (e.key === 'Backspace' && !b.value && boxes[i - 1]) { boxes[i - 1].focus(); boxes[i - 1].value = ''; sync(); e.preventDefault(); }
                if (e.key === 'ArrowLeft' && boxes[i - 1]) boxes[i - 1].focus();
                if (e.key === 'ArrowRight' && boxes[i + 1]) boxes[i + 1].focus();
            });
            b.addEventListener('focus', function () { b.select(); });
        });
    });
})();