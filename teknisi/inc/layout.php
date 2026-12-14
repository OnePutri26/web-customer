<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| YESNET - PORTAL TEKNISI : LAYOUT (header, sidebar, bottom nav, footer)
|--------------------------------------------------------------------------
| File : teknisi/inc/layout.php
| Pakai:
|   tk_page_start('Judul', 'menu-aktif', 'Subjudul');
|   ... isi halaman ...
|   tk_page_end();
|--------------------------------------------------------------------------
*/

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

function tk_asset(string $path): string
{
    $full = __DIR__ . '/../' . $path;
    $ver = is_file($full) ? (int) filemtime($full) : 1;
    return $path . '?v=' . $ver;
}

function tk_nav_items(): array
{
    return [
        'dashboard' => ['dashboard.php', 'bi-grid-1x2-fill', 'Beranda'],
        'instalasi' => ['instalasi.php', 'bi-router-fill', 'Instalasi'],
        'gangguan'  => ['gangguan.php', 'bi-exclamation-octagon-fill', 'Gangguan'],
        'survei'    => ['survei.php', 'bi-geo-alt-fill', 'Survei'],
        'riwayat'   => ['riwayat.php', 'bi-clock-history', 'Riwayat'],
    ];
}

function tk_page_start(string $title, string $active, string $subtitle = '', array $counts = [], string $backUrl = ''): void
{
    $GLOBALS['tkActive'] = $active;
    $GLOBALS['tkCounts'] = $counts;
    $nama = trim((string) ($_SESSION['nama'] ?? 'Teknisi'));
    $flash = tk_take_flash();
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#103b73" id="tkThemeColor">
<title><?= e($title) ?> | Teknisi YESNET</title>
<link rel="icon" type="image/png" href="../logo-yesnet.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<link rel="stylesheet" href="<?= e(tk_asset('assets/css/teknisi.css')) ?>">
<script>
/* Tema dipasang sebelum halaman tampil agar tidak berkedip. */
(function () {
    var t = 'light';
    try {
        var s = localStorage.getItem('yesnet-teknisi-theme');
        if (s === 'dark' || s === 'light') { t = s; }
        else if (window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches) { t = 'dark'; }
    } catch (e) {}
    document.documentElement.setAttribute('data-theme', t);
})();
</script>
</head>
<body class="tk">

<a class="tk-skip" href="#tkMain">Lewati ke konten</a>

<aside class="tk-side" aria-label="Menu teknisi">
    <a class="tk-side__brand" href="dashboard.php">
        <span class="tk-logo"><img src="../logo-yesnet.png" alt="YESNET" width="120" height="46"></span>
        <span class="tk-side__tag">Portal Teknisi</span>
    </a>

    <nav class="tk-side__nav">
        <?php foreach (tk_nav_items() as $key => [$href, $icon, $label]): ?>
            <a href="<?= e($href) ?>" class="tk-side__link<?= $active === $key ? ' is-active' : '' ?>"<?= $active === $key ? ' aria-current="page"' : '' ?>>
                <i class="bi <?= e($icon) ?>" aria-hidden="true"></i>
                <span><?= e($label) ?></span>
                <?php if (!empty($counts[$key])): ?><b class="tk-count"><?= (int) $counts[$key] ?></b><?php endif; ?>
            </a>
        <?php endforeach; ?>
        <a href="profil.php" class="tk-side__link<?= $active === 'profil' ? ' is-active' : '' ?>">
            <i class="bi bi-person-badge-fill" aria-hidden="true"></i><span>Profil</span>
        </a>
    </nav>

    <div class="tk-side__user">
        <span class="tk-avatar" aria-hidden="true"><?= e(tk_initials($nama)) ?></span>
        <div>
            <strong><?= e($nama) ?></strong>
            <small>Teknisi lapangan</small>
        </div>
        <a href="../logout.php" class="tk-icon-btn" title="Keluar" aria-label="Keluar"><i class="bi bi-box-arrow-right"></i></a>
    </div>
</aside>

<div class="tk-shell">
    <header class="tk-top">
        <?php if ($backUrl !== ''): ?>
            <a href="<?= e($backUrl) ?>" class="tk-icon-btn tk-top__back" aria-label="Kembali"><i class="bi bi-arrow-left"></i></a>
        <?php else: ?>
            <a href="dashboard.php" class="tk-top__logo" aria-label="Beranda teknisi"><img src="../logo-yesnet.png" alt="YESNET" width="96" height="36"></a>
        <?php endif; ?>

        <div class="tk-top__title">
            <h1><?= e($title) ?></h1>
            <?php if ($subtitle !== ''): ?><p><?= e($subtitle) ?></p><?php endif; ?>
        </div>

        <div class="tk-top__actions">
            <button type="button" class="tk-icon-btn" id="tkThemeToggle" aria-label="Aktifkan tema gelap" aria-pressed="false" title="Ganti tema">
                <i class="bi bi-moon-stars" id="tkThemeIcon" aria-hidden="true"></i>
            </button>
            <a href="profil.php" class="tk-avatar tk-avatar--sm tk-top__me" title="Profil" aria-label="Profil"><?= e(tk_initials($nama)) ?></a>
        </div>
    </header>

    <main class="tk-main" id="tkMain">
        <?php if ($flash): ?>
            <div class="tk-alert tk-alert--<?= $flash['type'] === 'success' ? 'ok' : 'bad' ?>" role="<?= $flash['type'] === 'success' ? 'status' : 'alert' ?>" data-autohide>
                <i class="bi <?= $flash['type'] === 'success' ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill' ?>" aria-hidden="true"></i>
                <span><?= e((string) $flash['msg']) ?></span>
                <button type="button" class="tk-alert__close" aria-label="Tutup" data-dismiss><i class="bi bi-x-lg"></i></button>
            </div>
        <?php endif; ?>
    <?php
}

function tk_page_end(): void
{
    $active = (string) ($GLOBALS['tkActive'] ?? '');
    $counts = (array) ($GLOBALS['tkCounts'] ?? []);
    ?>
    </main>

    <footer class="tk-foot">&copy; <?= date('Y') ?> YESNET &middot; Portal Teknisi</footer>
</div>

<nav class="tk-bottom" aria-label="Menu teknisi">
    <?php foreach (tk_nav_items() as $key => [$href, $icon, $label]): ?>
        <a href="<?= e($href) ?>" class="<?= $active === $key ? 'is-active' : '' ?>"<?= $active === $key ? ' aria-current="page"' : '' ?>>
            <span class="tk-bottom__ic">
                <i class="bi <?= e($icon) ?>" aria-hidden="true"></i>
                <?php if (!empty($counts[$key])): ?><b class="tk-dot"><?= (int) $counts[$key] > 9 ? '9+' : (int) $counts[$key] ?></b><?php endif; ?>
            </span>
            <span><?= e($label) ?></span>
        </a>
    <?php endforeach; ?>
</nav>

<!-- Dialog konfirmasi aksi penting -->
<div class="tk-modal" id="tkConfirm" hidden>
    <div class="tk-modal__backdrop" data-close></div>
    <div class="tk-modal__box" role="dialog" aria-modal="true" aria-labelledby="tkConfirmTitle">
        <span class="tk-modal__icon" id="tkConfirmIcon"><i class="bi bi-question-lg"></i></span>
        <h2 id="tkConfirmTitle">Konfirmasi</h2>
        <p id="tkConfirmText"></p>
        <div class="tk-modal__actions">
            <button type="button" class="tk-btn tk-btn--ghost" data-close>Batal</button>
            <button type="button" class="tk-btn tk-btn--primary" id="tkConfirmOk">Ya, lanjutkan</button>
        </div>
    </div>
</div>

<script src="<?= e(tk_asset('assets/js/teknisi.js')) ?>" defer></script>
</body>
</html>
    <?php
}

/** Hitungan badge menu (instalasi aktif, gangguan aktif, survei menunggu). */
function tk_menu_counts(mysqli $conn, int $technicianId, string $namaTeknisi): array
{
    $counts = ['instalasi' => 0, 'gangguan' => 0, 'survei' => 0];
    try {
        if (tk_table_exists($conn, 'instalasi')) {
            $stmt = $conn->prepare("SELECT COUNT(*) FROM instalasi WHERE teknisi = ? AND status IN ('dijadwalkan', 'proses')");
            $stmt->bind_param('s', $namaTeknisi);
            $stmt->execute();
            $stmt->bind_result($n);
            $stmt->fetch();
            $counts['instalasi'] = (int) $n;
            $stmt->close();
        }
        if (tk_table_exists($conn, 'complaint')) {
            $stmt = $conn->prepare("SELECT COUNT(*) FROM complaint WHERE assigned_user_id = ? AND status NOT IN ('resolved', 'rejected')");
            $stmt->bind_param('i', $technicianId);
            $stmt->execute();
            $stmt->bind_result($n);
            $stmt->fetch();
            $counts['gangguan'] = (int) $n;
            $stmt->close();
        }
        if (tk_table_exists($conn, 'coverage_expansion_requests')) {
            $res = $conn->query("SELECT COUNT(*) AS n FROM coverage_expansion_requests WHERE status = 'perlu_survei'");
            $counts['survei'] = (int) ($res->fetch_assoc()['n'] ?? 0);
        }
    } catch (Throwable $e) {
        error_log('[TEKNISI] Hitung menu: ' . $e->getMessage());
    }
    return $counts;
}

/** Kartu ringkas satu pekerjaan instalasi (dipakai beranda & daftar instalasi). */
function tk_install_card(array $job, string $returnUrl): void
{
    [$key, $label, $tone, $icon] = tk_install_status($job['i_status']);
    $day = tk_day_label($job['i_tanggal_jadwal']);
    $jadwalTs = strtotime((string) $job['i_tanggal_jadwal']);
    if ($day === '' && $key === 'dijadwalkan' && $jadwalTs !== false && date('Y-m-d', $jadwalTs) < date('Y-m-d')) {
        $day = 'Terlewat';
    }
    $maps = tk_maps_url($job['alamat_view'], $job['lat'], $job['lng']);
    $wa = tk_phone_wa($job['telepon_view']);
    $detail = 'instalasi_detail.php?id=' . (int) $job['i_id_pengajuan'];
    $search = mb_strtolower(implode(' ', [$job['c_nama'], $job['alamat_view'], $job['nomor_view'], $job['paket_view']]));
    ?>
    <article class="tk-job tk-job--<?= e($tone) ?>" data-search="<?= e($search) ?>">
        <a href="<?= e($detail) ?>" class="tk-job__main">
            <div class="tk-job__head">
                <span class="tk-job__no"><?= e($job['nomor_view']) ?></span>
                <?= tk_badge($label, $tone, $icon) ?>
            </div>
            <h3><?= e($job['c_nama'] ?: 'Pelanggan') ?></h3>
            <p class="tk-job__addr"><i class="bi bi-geo-alt" aria-hidden="true"></i><?= e($job['alamat_view'] ?: 'Alamat belum tersedia') ?></p>
            <div class="tk-job__meta">
                <span><i class="bi bi-calendar3" aria-hidden="true"></i><?= e(tk_date($job['i_tanggal_jadwal'], true)) ?><?php if ($day !== ''): ?> <b class="tk-chip<?= $day === 'Terlewat' ? ' tk-chip--bad' : '' ?>"><?= e($day) ?></b><?php endif; ?></span>
                <?php if ($job['paket_view'] !== ''): ?><span><i class="bi bi-wifi" aria-hidden="true"></i><?= e($job['paket_view']) ?></span><?php endif; ?>
            </div>
        </a>
        <div class="tk-job__actions">
            <?php if ($job['telepon_view'] !== ''): ?>
                <a class="tk-icon-btn" href="tel:<?= e($job['telepon_view']) ?>" title="Telepon pelanggan" aria-label="Telepon pelanggan"><i class="bi bi-telephone-fill"></i></a>
            <?php endif; ?>
            <?php if ($wa !== ''): ?>
                <a class="tk-icon-btn tk-icon-btn--wa" href="https://wa.me/<?= e($wa) ?>" target="_blank" rel="noopener" title="WhatsApp pelanggan" aria-label="WhatsApp pelanggan"><i class="bi bi-whatsapp"></i></a>
            <?php endif; ?>
            <?php if ($maps !== ''): ?>
                <a class="tk-icon-btn" href="<?= e($maps) ?>" target="_blank" rel="noopener" title="Buka di Maps" aria-label="Buka lokasi di Maps"><i class="bi bi-map-fill"></i></a>
            <?php endif; ?>
            <span class="tk-job__spacer"></span>
            <?php tk_install_action_form($job, $returnUrl, true); ?>
        </div>
    </article>
    <?php
}

/** Tombol Mulai / Selesaikan (dengan konfirmasi). */
function tk_install_action_form(array $job, string $returnUrl, bool $compact = false): void
{
    $status = strtolower(trim((string) $job['i_status']));
    if ($status !== 'dijadwalkan' && $status !== 'proses') {
        return;
    }
    $start = $status === 'dijadwalkan';
    $name = (string) ($job['c_nama'] ?: 'pelanggan ini');
    ?>
    <form method="post" class="tk-inline-form"
          data-confirm="<?= e($start
              ? 'Mulai pekerjaan pemasangan untuk ' . $name . '? Status akan berubah menjadi "Sedang dikerjakan".'
              : 'Tandai pemasangan untuk ' . $name . ' sudah SELESAI? Pastikan internet pelanggan sudah aktif.') ?>"
          data-confirm-title="<?= $start ? 'Mulai pekerjaan?' : 'Selesaikan pemasangan?' ?>"
          data-confirm-tone="<?= $start ? 'primary' : 'ok' ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="return" value="<?= e($returnUrl) ?>">
        <input type="hidden" name="id_pengajuan" value="<?= (int) $job['i_id_pengajuan'] ?>">
        <input type="hidden" name="action" value="<?= $start ? 'start' : 'complete' ?>">
        <button type="submit" class="tk-btn <?= $start ? 'tk-btn--primary' : 'tk-btn--ok' ?><?= $compact ? ' tk-btn--sm' : ' tk-btn--block' ?>">
            <i class="bi <?= $start ? 'bi-play-fill' : 'bi-check2-circle' ?>" aria-hidden="true"></i>
            <?= $start ? 'Mulai kerja' : 'Selesaikan' ?>
        </button>
    </form>
    <?php
}

function tk_empty(string $icon, string $title, string $text): void
{
    ?>
    <div class="tk-empty">
        <span class="tk-empty__ic"><i class="bi <?= e($icon) ?>" aria-hidden="true"></i></span>
        <strong><?= e($title) ?></strong>
        <p><?= e($text) ?></p>
    </div>
    <?php
}
