/* ==========================================================================
   YESNET — Portal Teknisi
   File : teknisi/assets/js/teknisi.js
   Isi  : tema terang/gelap, konfirmasi aksi, loading tombol, pencarian
          daftar, penutup notifikasi, penghitung karakter.
   ========================================================================== */
(function () {
    'use strict';

    var THEME_KEY = 'yesnet-teknisi-theme';
    var root = document.documentElement;

    /* ---------- TEMA ---------- */
    var toggle = document.getElementById('tkThemeToggle');
    var icon = document.getElementById('tkThemeIcon');
    var meta = document.getElementById('tkThemeColor');
    var switches = document.querySelectorAll('[data-theme-switch]');

    function applyTheme(theme) {
        var dark = theme === 'dark';
        root.setAttribute('data-theme', dark ? 'dark' : 'light');
        if (toggle) {
            toggle.setAttribute('aria-pressed', dark ? 'true' : 'false');
            toggle.setAttribute('aria-label', dark ? 'Aktifkan tema terang' : 'Aktifkan tema gelap');
        }
        if (icon) { icon.className = dark ? 'bi bi-sun' : 'bi bi-moon-stars'; }
        if (meta) { meta.setAttribute('content', dark ? '#0b1220' : '#103b73'); }
        switches.forEach(function (s) { s.setAttribute('aria-checked', dark ? 'true' : 'false'); });
    }

    function setTheme(theme) {
        applyTheme(theme);
        try { localStorage.setItem(THEME_KEY, theme); } catch (e) {}
    }

    function flipTheme() {
        setTheme(root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark');
    }

    applyTheme(root.getAttribute('data-theme'));
    if (toggle) { toggle.addEventListener('click', flipTheme); }
    switches.forEach(function (s) { s.addEventListener('click', flipTheme); });

    window.addEventListener('storage', function (e) {
        if (e.key === THEME_KEY && (e.newValue === 'dark' || e.newValue === 'light')) {
            applyTheme(e.newValue);
        }
    });

    /* transisi warna baru aktif setelah halaman tampil (tidak berkedip) */
    requestAnimationFrame(function () {
        requestAnimationFrame(function () { document.body.classList.add('tk-ready'); });
    });

    /* ---------- TOMBOL LOADING ---------- */
    function setLoading(btn) {
        if (!btn || btn.classList.contains('is-loading')) { return; }
        btn.classList.add('is-loading');
        btn.setAttribute('aria-busy', 'true');
        var label = btn.textContent.trim();
        btn.innerHTML = '<span class="tk-spin" aria-hidden="true"></span><span>' +
            (label.length > 18 ? 'Menyimpan...' : label + '...') + '</span>';
    }

    /* Kirim form beserta nilai tombol yang diklik (name/value). */
    function submitWith(form, btn) {
        form.dataset.confirmed = '1';
        if (btn && btn.name) {
            var hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = btn.name;
            hidden.value = btn.value;
            form.appendChild(hidden);
        }
        setLoading(btn || form.querySelector('[type="submit"]'));
        HTMLFormElement.prototype.submit.call(form);
    }

    /* ---------- DIALOG KONFIRMASI ---------- */
    var modal = document.getElementById('tkConfirm');
    var modalTitle = document.getElementById('tkConfirmTitle');
    var modalText = document.getElementById('tkConfirmText');
    var modalIcon = document.getElementById('tkConfirmIcon');
    var modalOk = document.getElementById('tkConfirmOk');
    var pending = null;
    var lastFocus = null;

    function openConfirm(opts) {
        if (!modal) {
            if (window.confirm(opts.text)) { opts.onOk(); }
            return;
        }
        pending = opts.onOk;
        lastFocus = document.activeElement;
        modalTitle.textContent = opts.title || 'Konfirmasi';
        modalText.textContent = opts.text || '';
        var tone = opts.tone || 'primary';
        modalIcon.className = 'tk-modal__icon' + (tone === 'ok' ? ' is-ok' : tone === 'bad' ? ' is-bad' : '');
        modalIcon.innerHTML = '<i class="bi ' + (tone === 'ok' ? 'bi-check2-circle' : tone === 'bad' ? 'bi-x-octagon' : 'bi-play-circle') + '"></i>';
        modalOk.className = 'tk-btn ' + (tone === 'ok' ? 'tk-btn--ok' : tone === 'bad' ? 'tk-btn--bad' : 'tk-btn--primary');
        modal.hidden = false;
        document.body.style.overflow = 'hidden';
        setTimeout(function () { modalOk.focus(); }, 30);
    }

    function closeConfirm() {
        if (!modal) { return; }
        modal.hidden = true;
        document.body.style.overflow = '';
        pending = null;
        if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
    }

    if (modal) {
        modal.addEventListener('click', function (e) {
            if (e.target.closest('[data-close]')) { closeConfirm(); }
        });
        modalOk.addEventListener('click', function () {
            var fn = pending;
            modal.hidden = true;
            document.body.style.overflow = '';
            pending = null;
            if (fn) { fn(); }
        });
        document.addEventListener('keydown', function (e) {
            if (!modal.hidden && e.key === 'Escape') { closeConfirm(); }
        });
    }

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!(form instanceof HTMLFormElement) || form.dataset.confirmed === '1') { return; }

        var btn = e.submitter || form.querySelector('[type="submit"]');
        var source = (btn && btn.dataset.confirm) ? btn : (form.dataset.confirm ? form : null);

        if (!form.checkValidity()) { return; }

        e.preventDefault();

        if (!source) {
            submitWith(form, btn);
            return;
        }

        openConfirm({
            title: source.dataset.confirmTitle,
            text: source.dataset.confirm,
            tone: source.dataset.confirmTone,
            onOk: function () { submitWith(form, btn); }
        });
    });

    /* Kembali via tombol back browser: pulihkan tombol */
    window.addEventListener('pageshow', function (e) {
        if (e.persisted) { window.location.reload(); }
    });

    /* ---------- PENCARIAN DAFTAR ---------- */
    document.querySelectorAll('[data-filter]').forEach(function (input) {
        var list = document.querySelector(input.getAttribute('data-filter'));
        if (!list) { return; }
        var empty = list.parentElement.querySelector('.tk-filter-empty');
        input.addEventListener('input', function () {
            var q = input.value.trim().toLowerCase();
            var shown = 0;
            list.querySelectorAll('[data-search]').forEach(function (item) {
                var hit = q === '' || item.getAttribute('data-search').indexOf(q) !== -1;
                item.hidden = !hit;
                if (hit) { shown++; }
            });
            if (empty) { empty.hidden = shown !== 0; }
        });
    });

    /* ---------- NOTIFIKASI ---------- */
    document.querySelectorAll('.tk-alert').forEach(function (alert) {
        var close = alert.querySelector('[data-dismiss]');
        function hide() {
            alert.classList.add('is-hiding');
            setTimeout(function () { alert.remove(); }, 320);
        }
        if (close) { close.addEventListener('click', hide); }
        if (alert.hasAttribute('data-autohide') && alert.classList.contains('tk-alert--ok')) {
            setTimeout(hide, 6000);
        }
    });

    /* ---------- PENGHITUNG KARAKTER ---------- */
    document.querySelectorAll('textarea[data-count]').forEach(function (ta) {
        var out = document.getElementById(ta.getAttribute('data-count'));
        if (!out) { return; }
        var update = function () { out.textContent = String(ta.value.length); };
        ta.addEventListener('input', update);
        update();
    });
})();
