<?php
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/config/xendit.php';

if (!isCustomer()) {
    redirect('login.php');
}
$cust = currentCustomer($conn);
$id = (int) ($_GET['id'] ?? 0);
if (!$cust) {
    redirect('login.php');
}
$cid = (int) $cust['id'];
$st = $conn->prepare('SELECT * FROM pembayaran WHERE id = ? AND id_customer = ? LIMIT 1');
$st->bind_param('ii', $id, $cid);
$st->execute();
$by = $st->get_result()->fetch_assoc();
$st->close();
if (!$by) {
    redirect('paket.php?mode=direct');
}

if (($by['payment_provider'] ?? '') === 'xendit' && !empty($by['xendit_invoice_id'])) {
    try {
        $invoice = xenditGetInvoice((string) $by['xendit_invoice_id']);
        xenditApplyInvoiceStatus($conn, $invoice);

        $st = $conn->prepare('SELECT * FROM pembayaran WHERE id = ? AND id_customer = ? LIMIT 1');
        $st->bind_param('ii', $id, $cid);
        $st->execute();
        $by = $st->get_result()->fetch_assoc() ?: $by;
        $st->close();
    } catch (Throwable $e) {
        error_log('Gagal memperbarui status invoice Xendit: ' . $e->getMessage());
    }
}

$status = strtolower((string) ($by['status'] ?? 'pending'));
$ok = in_array($status, ['success', 'paid'], true);
$pending = $status === 'pending';
$expired = $status === 'expired';

$pageTitle = $ok ? 'Pembayaran Berhasil' : ($pending ? 'Pembayaran Menunggu' : 'Status Pembayaran');
$step = 3;
require __DIR__ . '/inc/header.php';
?>
<style>
    /* ---------- Kartu hasil + tombol tema ---------- */
    .hasil-card { position: relative; }
    .hasil-card .theme-toggle {
        position: absolute; top: 14px; right: 14px;
        display: inline-flex; align-items: center; justify-content: center;
        width: 42px; height: 42px;
        border: 1px solid #e6ebf2; border-radius: 11px;
        background: #fff; color: #526179; cursor: pointer;
        transition: color .2s, background-color .2s, border-color .2s;
    }
    .theme-toggle svg { width: 18px; height: 18px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
    .theme-toggle .ic-sun { display: none; }
    .theme-toggle:hover { color: #2563eb; border-color: #cfe0ff; background: #f7faff; }
    .theme-toggle:focus-visible { outline: 3px solid #93c5fd; outline-offset: 2px; }

    /* Ikon "menunggu" (stateIcon('wait')) sebelumnya tidak punya warna garis sehingga tidak terlihat */
    .state.wait { stroke: var(--warn, #f59e0b); }

    /* ---------- Tema gelap (palet sama dengan dashboard / portal-unified.css) ---------- */
    body[data-theme="dark"] {
        --bg: #0b1220; --card: #121f33; --line: #263750; --soft: #162741;
        --ink: #f8fafc; --navy: #f8fafc; --muted: #94a3b8;
        --blue: #3b82f6; --blue-dark: #2563eb;
        --ok: #22c55e; --err: #f87171; --warn: #fbbf24;
        --yn-bg: #0b1220; --yn-surface: #121f33; --yn-surface-muted: #0f1a2b;
        --yn-border: #263750; --yn-border-strong: #334766;
        --yn-text: #f8fafc; --yn-text-muted: #94a3b8; --yn-text-subtle: #64748b;
        --yn-primary: #3b82f6; --yn-primary-hover: #2563eb; --yn-primary-soft: #162741;
        background: #0b1220; color: #f8fafc;
    }
    body[data-theme="dark"] .navbar { background: rgba(17, 29, 48, .96); border-bottom-color: #263750; box-shadow: 0 8px 30px rgba(0, 0, 0, .25); }
    body[data-theme="dark"] .navbar .brand { color: #f8fafc; }
    body[data-theme="dark"] .navbar .brand img { background: #fff; border-radius: 8px; padding: 3px 6px; }
    body[data-theme="dark"] .navbar .nav-links a { color: #cbd5e1; }
    body[data-theme="dark"] .navbar .nav-links a:hover,
    body[data-theme="dark"] .navbar .nav-links a[aria-current="page"] { color: #93c5fd; }

    body[data-theme="dark"] .btn { background: #121f33; border-color: #3b82f6; color: #93c5fd; }
    body[data-theme="dark"] .btn:hover { background: #162741; box-shadow: 0 10px 22px rgba(0, 0, 0, .3); }
    body[data-theme="dark"] .btn-primary { background: #3b82f6; border-color: transparent; color: #fff; box-shadow: none; }
    body[data-theme="dark"] .btn-primary:hover { background: #2563eb; }

    body[data-theme="dark"] .card { background: #121f33; border-color: #263750; box-shadow: 0 8px 26px rgba(0, 0, 0, .25); }
    body[data-theme="dark"] .card h2 { color: #f8fafc; }
    body[data-theme="dark"] .muted { color: #94a3b8; }
    body[data-theme="dark"] .sum { border-bottom-color: #263750; }
    body[data-theme="dark"] .sum span { color: #94a3b8; }
    body[data-theme="dark"] .sum b { color: #f1f5f9; }

    /* Stepper (header lama: .stepper, header baru: .yn-steps) */
    body[data-theme="dark"] .stepper li { background: #263750; }
    body[data-theme="dark"] .stepper-label { color: #94a3b8; }
    body[data-theme="dark"] .stepper-label strong { color: #f1f5f9; }
    body[data-theme="dark"] .yn-steps li { color: #64748b; }
    body[data-theme="dark"] .yn-steps li::before { background: #121f33; border-color: #334766; }
    body[data-theme="dark"] .yn-steps li.is-done { color: #94a3b8; }
    body[data-theme="dark"] .yn-steps li.is-done::before { background: #16a34a; border-color: #16a34a; }
    body[data-theme="dark"] .yn-steps li.is-current { color: #93c5fd; }
    body[data-theme="dark"] .yn-steps li.is-current::before { background: #3b82f6; border-color: #3b82f6; }

    body[data-theme="dark"] .flow-footer { color: #94a3b8; }
    body[data-theme="dark"] .flow-footer a { color: #93c5fd; }

    body[data-theme="dark"] .theme-toggle { background: #162741; border-color: #263750; color: #fbbf24; }
    body[data-theme="dark"] .theme-toggle:hover { background: #1c3150; border-color: #3b82f6; }
    body[data-theme="dark"] .theme-toggle .ic-moon { display: none; }
    body[data-theme="dark"] .theme-toggle .ic-sun { display: block; }

    @media (max-width: 480px) {
        .hasil-card { padding-top: 58px; }
        .hasil-card .theme-toggle { top: 10px; right: 10px; }
    }
    @media (prefers-reduced-motion: reduce) { .theme-toggle { transition: none; } }
</style>
<script>
/* Terapkan tema tersimpan secepatnya (kunci sama dengan dashboard customer). */
(function () {
    var theme = 'light';
    try { theme = localStorage.getItem('yesnet-customer-theme') || 'light'; } catch (e) {}
    document.body.dataset.theme = theme === 'dark' ? 'dark' : 'light';
}());
</script>

<div class="card center enter hasil-card">
    <button type="button" class="theme-toggle" id="themeToggle"
            aria-label="Aktifkan tema gelap" aria-pressed="false" title="Ganti tema">
        <svg class="ic-moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
        <svg class="ic-sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
    </button>
<?php if ($ok): ?>
    <?= stateIcon('ok') ?>
    <h2>Pembayaran berhasil</h2>
    <p class="muted" style="margin-top:8px">Order Anda sedang diproses. Tim kami akan melakukan survey dan validasi lokasi.</p>
    <div class="sum" style="max-width:380px;margin:18px auto 0"><span>No. pembayaran</span><b><?= e($by['nomor_pembayaran']) ?></b></div>
    <div class="sum" style="max-width:380px;margin:0 auto"><span>Total</span><b><?= rupiah($by['jumlah']) ?></b></div>
    <div class="actions"><a class="btn btn-primary" href="status_order.php">Lihat Status Order</a></div>
<?php elseif ($pending): ?>
    <?= stateIcon('wait') ?>
    <h2>Pembayaran menunggu konfirmasi</h2>
    <p class="muted" style="margin-top:8px">Status akan diperbarui otomatis setelah Xendit mengonfirmasi pembayaran.</p>
    <div class="sum" style="max-width:380px;margin:18px auto 0"><span>No. pembayaran</span><b><?= e($by['nomor_pembayaran']) ?></b></div>
    <div class="sum" style="max-width:380px;margin:0 auto"><span>Total</span><b><?= rupiah($by['jumlah']) ?></b></div>
    <div class="actions">
        <?php if (!empty($by['xendit_invoice_url'])): ?>
            <a class="btn btn-primary" href="<?= e($by['xendit_invoice_url']) ?>">Lanjutkan pembayaran</a>
        <?php endif; ?>
        <a class="btn" href="hasil_pembayaran.php?id=<?= (int) $by['id'] ?>">Periksa status lagi</a>
    </div>
<?php else: ?>
    <?= stateIcon('err') ?>
    <h2><?= $expired ? 'Invoice pembayaran kedaluwarsa' : 'Pembayaran tidak berhasil' ?></h2>
    <p class="muted" style="margin-top:8px">Tagihan Anda masih tersimpan. Anda dapat membuat invoice pembayaran baru.</p>
    <div class="actions">
        <a class="btn btn-primary" href="pembayaran.php?tagihan=<?= (int) $by['id_tagihan'] ?>">Bayar Lagi</a>
        <a class="btn" href="status_order.php">Lihat Status Order</a>
    </div>
<?php endif; ?>
</div>
<script>
/* ---------------- TEMA (perilaku sama dengan dashboard customer) ---------------- */
(function () {
    var themeToggle = document.getElementById('themeToggle');

    function applyTheme(theme) {
        var isDark = theme === 'dark';
        document.body.dataset.theme = isDark ? 'dark' : 'light';
        if (themeToggle) {
            themeToggle.setAttribute('aria-pressed', isDark ? 'true' : 'false');
            themeToggle.setAttribute('aria-label', isDark ? 'Aktifkan tema terang' : 'Aktifkan tema gelap');
        }
    }

    applyTheme(document.body.dataset.theme);

    if (themeToggle) {
        themeToggle.addEventListener('click', function () {
            var next = document.body.dataset.theme === 'dark' ? 'light' : 'dark';
            applyTheme(next);
            try {
                localStorage.setItem('yesnet-customer-theme', next);
            } catch (error) {
                console.warn('Preferensi tema tidak dapat disimpan.', error);
            }
        });
    }
}());
</script>
<?php require __DIR__ . '/inc/footer.php'; ?>