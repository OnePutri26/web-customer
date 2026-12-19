/* =========================================================================
   YESNET ADMIN - PEMASANGAN & AKTIVASI
   File : admin/assets/pemasangan.js
   - Toast pesan otomatis hilang
   - Pencarian cepat di daftar pengajuan
   - Pilihan cepat jadwal (Besok 09.00, dst.)
   - Cegah klik ganda saat menyimpan
   - Dialog konfirmasi aktivasi (dengan cadangan confirm() bawaan)
   Halaman tetap berfungsi penuh walaupun JavaScript tidak berjalan.
   ========================================================================= */

(function () {
    'use strict';

    /* ---------------- Toast ---------------- */

    function hideToast(toast) {
        if (!toast || toast.classList.contains('is-hiding')) { return; }
        toast.classList.add('is-hiding');
        window.setTimeout(function () { toast.remove(); }, 320);
    }

    document.querySelectorAll('[data-ps-toast]').forEach(function (toast) {
        var close = toast.querySelector('[data-ps-toast-close]');
        if (close) {
            close.addEventListener('click', function () { hideToast(toast); });
        }
        /* Pesan sukses hilang sendiri; pesan error tetap sampai ditutup. */
        if (toast.classList.contains('is-ok')) {
            window.setTimeout(function () { hideToast(toast); }, 6000);
        }
    });

    /* ---------------- Pencarian ---------------- */

    var search = document.querySelector('[data-ps-search]');
    var items = Array.prototype.slice.call(document.querySelectorAll('[data-ps-item]'));
    var noResult = document.querySelector('[data-ps-noresult]');

    function normalize(text) {
        return String(text || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim();
    }

    function applySearch() {
        var terms = normalize(search.value).split(/\s+/).filter(Boolean);
        var shown = 0;
        items.forEach(function (item) {
            var haystack = normalize(item.getAttribute('data-search'));
            var match = terms.every(function (term) { return haystack.indexOf(term) !== -1; });
            item.hidden = !match;
            if (match) { shown += 1; }
        });
        if (noResult) { noResult.hidden = shown !== 0; }
    }

    if (search && items.length) {
        search.addEventListener('input', applySearch);
        search.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                search.value = '';
                applySearch();
            }
        });
        /* Tekan "/" untuk langsung mencari. */
        document.addEventListener('keydown', function (event) {
            var tag = (event.target && event.target.tagName) || '';
            if (event.key === '/' && !/INPUT|TEXTAREA|SELECT/.test(tag)) {
                event.preventDefault();
                search.focus();
            }
        });
    }

    /* ---------------- Pilihan cepat jadwal ---------------- */

    function pad(n) { return (n < 10 ? '0' : '') + n; }

    function localDateTime(dayOffset, time) {
        var d = new Date();
        d.setDate(d.getDate() + dayOffset);
        var parts = String(time).split(':');
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate())
            + 'T' + pad(parseInt(parts[0], 10) || 0) + ':' + pad(parseInt(parts[1], 10) || 0);
    }

    document.querySelectorAll('[data-ps-quick]').forEach(function (group) {
        var input = document.getElementById(group.getAttribute('data-ps-quick'));
        if (!input) { return; }
        var buttons = group.querySelectorAll('button');

        buttons.forEach(function (button) {
            button.addEventListener('click', function () {
                input.value = localDateTime(parseInt(button.getAttribute('data-day'), 10) || 0, button.getAttribute('data-time'));
                input.dispatchEvent(new Event('change', { bubbles: true }));
                buttons.forEach(function (b) { b.classList.toggle('is-picked', b === button); });
            });
        });

        input.addEventListener('input', function () {
            buttons.forEach(function (b) { b.classList.remove('is-picked'); });
        });
    });

    /* ---------------- Kirim form: konfirmasi + cegah klik ganda ---------------- */

    var dialog = document.getElementById('psConfirm');
    var dialogText = dialog ? dialog.querySelector('[data-ps-confirm-text]') : null;
    var canUseDialog = !!(dialog && typeof dialog.showModal === 'function');

    function setLoading(form) {
        var button = form.querySelector('button[type="submit"]');
        if (button) {
            button.classList.add('is-loading');
            button.setAttribute('aria-busy', 'true');
        }
    }

    function askConfirm(message, onYes) {
        if (!canUseDialog) {
            if (window.confirm(message)) { onYes(); }
            return;
        }
        if (dialogText) { dialogText.textContent = message; }
        dialog.returnValue = '';
        dialog.showModal();
        var okButton = dialog.querySelector('button[value="ok"]');
        if (okButton) { okButton.focus(); }
        dialog.addEventListener('close', function handler() {
            dialog.removeEventListener('close', handler);
            if (dialog.returnValue === 'ok') { onYes(); }
        });
    }

    if (canUseDialog) {
        /* Klik di luar kotak dialog = batal. */
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) { dialog.close('cancel'); }
        });
    }

    document.querySelectorAll('[data-ps-form]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.dataset.psSubmitting === '1') {
                event.preventDefault();
                return;
            }

            var message = form.getAttribute('data-ps-confirm');
            if (message && form.dataset.psConfirmed !== '1') {
                event.preventDefault();
                askConfirm(message, function () {
                    form.dataset.psConfirmed = '1';
                    form.dataset.psSubmitting = '1';
                    setLoading(form);
                    form.submit();
                });
                return;
            }

            form.dataset.psSubmitting = '1';
            setLoading(form);
        });
    });

    /* Kembali lewat tombol Back browser: pulihkan tombol yang sempat "loading". */
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) { return; }
        document.querySelectorAll('[data-ps-form]').forEach(function (form) {
            form.dataset.psSubmitting = '';
            form.dataset.psConfirmed = '';
            var button = form.querySelector('button[type="submit"]');
            if (button) {
                button.classList.remove('is-loading');
                button.removeAttribute('aria-busy');
            }
        });
    });
}());