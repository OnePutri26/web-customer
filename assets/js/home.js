/*
 * YESNET – HOMEPAGE (index.php)
 * 1. Menu ponsel (buka/tutup, tutup dengan Esc / klik tautan).
 * 2. "Bantu pilih": menyorot paket rekomendasi di wilayah terpilih.
 * 3. Simulasi promo: menghitung ulang total untuk paket yang dipilih
 *    (rumus sama dengan subscriptionPromoDetails() di config/app.php)
 *    dan memperbarui tautan lanjut ke biodata.php.
 * Halaman tetap berfungsi tanpa JavaScript: semua tautan & harga awal
 * sudah dirender oleh PHP.
 */
(function () {
    'use strict';

    function rupiah(n) {
        return 'Rp ' + Math.round(n).toLocaleString('id-ID');
    }

    /* ---------- 1. Menu ponsel ---------- */
    function initMenu() {
        var btn = document.querySelector('.hm-menu-btn');
        var nav = document.getElementById('hm-nav');
        if (!btn || !nav) { return; }

        function setOpen(open) {
            nav.classList.toggle('is-open', open);
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            btn.setAttribute('aria-label', open ? 'Tutup menu' : 'Buka menu');
        }

        btn.addEventListener('click', function () {
            setOpen(btn.getAttribute('aria-expanded') !== 'true');
        });
        nav.addEventListener('click', function (ev) {
            if (ev.target.closest('a')) { setOpen(false); }
        });
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && nav.classList.contains('is-open')) {
                setOpen(false);
                btn.focus();
            }
        });
        window.addEventListener('resize', function () {
            if (window.innerWidth >= 1024) { setOpen(false); }
        });
    }

    /* ---------- 2. Bantu pilih paket ---------- */
    function initNeeds() {
        var chips = document.querySelectorAll('.hm-chip[data-pick]');
        var result = document.getElementById('hm-needs-result');
        if (!chips.length) { return; }

        chips.forEach(function (chip) {
            chip.addEventListener('click', function () {
                var id = chip.getAttribute('data-pick');
                var card = document.querySelector('.hm-plan[data-plan-id="' + id + '"]');

                chips.forEach(function (c) { c.setAttribute('aria-pressed', 'false'); });
                document.querySelectorAll('.hm-plan.is-highlight').forEach(function (c) {
                    c.classList.remove('is-highlight');
                });
                if (!card) {
                    if (result) { result.textContent = 'Belum ada paket yang cocok di wilayah ini.'; }
                    return;
                }

                chip.setAttribute('aria-pressed', 'true');
                card.classList.add('is-highlight');
                var name = card.querySelector('.hm-plan__name');
                if (result && name) {
                    result.textContent = 'Rekomendasi untuk ' + chip.textContent.trim() + ': ' + name.textContent.trim();
                }
                card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            });
        });
    }

    /* ---------- 3. Simulasi promo ---------- */
    function initPromo() {
        var box = document.getElementById('hm-promo');
        var select = document.getElementById('hm-promo-paket');
        if (!box || !select) { return; }

        var baseUrl = box.getAttribute('data-biodata-url') || 'biodata.php';
        var region = box.getAttribute('data-region') || '';

        function update() {
            var opt = select.options[select.selectedIndex];
            var monthly = parseFloat(opt.getAttribute('data-monthly') || '0');
            var paketId = opt.value;

            box.querySelectorAll('.hm-promo__plan').forEach(function (plan) {
                var pay = parseInt(plan.getAttribute('data-pay'), 10) || 0;
                var total = parseInt(plan.getAttribute('data-total'), 10) || 0;
                var normal = monthly * total;
                var bayar = monthly * pay;

                plan.querySelector('[data-normal]').textContent = rupiah(normal);
                plan.querySelector('[data-hemat]').textContent = rupiah(normal - bayar);
                plan.querySelector('[data-bayar]').textContent = rupiah(bayar);

                var link = plan.querySelector('[data-promo-link]');
                var params = new URLSearchParams({
                    paket: paketId,
                    wilayah: region,
                    promo: plan.getAttribute('data-plan') || ''
                });
                link.href = baseUrl + '?' + params.toString();
            });
        }

        select.addEventListener('change', update);
    }

    function init() {
        initMenu();
        initNeeds();
        initPromo();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
