<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| YESNET - PORTAL TEKNISI : RIWAYAT PEKERJAAN
|--------------------------------------------------------------------------
| File : teknisi/riwayat.php
| Isi  : instalasi selesai + laporan gangguan selesai milik teknisi,
|        dengan ringkasan per bulan.
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/inc/init.php';
require_once __DIR__ . '/inc/layout.php';

$loadError = '';
$installs = [];
$complaints = [];
try {
    $installs = array_values(array_filter(
        tk_installations($conn, $namaTeknisi),
        fn ($j) => $j['i_status'] === 'selesai'
    ));
    $complaints = tk_complaints($conn, $technicianId, 'done');
} catch (Throwable $e) {
    error_log('[TEKNISI] Riwayat: ' . $e->getMessage());
    $loadError = 'Riwayat belum bisa dimuat. Coba muat ulang halaman.';
}

/* Gabungkan jadi satu linimasa */
$items = [];
foreach ($installs as $j) {
    $when = (string) ($j['i_tanggal_pemasangan'] ?: $j['i_tanggal_jadwal']);
    $items[] = [
        'type'  => 'instalasi',
        'when'  => $when,
        'title' => 'Pemasangan · ' . ($j['c_nama'] ?: 'Pelanggan'),
        'sub'   => $j['alamat_view'] ?: '-',
        'meta'  => trim($j['nomor_view'] . ($j['paket_view'] !== '' ? ' · ' . $j['paket_view'] : '')),
        'url'   => 'instalasi_detail.php?id=' . (int) $j['i_id_pengajuan'],
        'badge' => tk_badge('Terpasang', 'ok', 'bi-wifi'),
    ];
}
foreach ($complaints as $k) {
    $category = YESNET_COMPLAINT_CATEGORIES[$k['k_category']] ?? ($k['k_category'] ?: 'Gangguan');
    $items[] = [
        'type'  => 'gangguan',
        'when'  => (string) $k['k_created_at'],
        'title' => 'Gangguan · ' . ($k['c_nama'] ?: 'Pelanggan'),
        'sub'   => $k['k_subject'] ?: $category,
        'meta'  => (string) ($k['k_complaint_code'] ?: ''),
        'url'   => 'gangguan_detail.php?id=' . (int) $k['k_id'],
        'badge' => tk_complaint_badge((string) $k['k_status']),
    ];
}
usort($items, fn ($a, $b) => strcmp($b['when'], $a['when']));

$filter = (string) ($_GET['jenis'] ?? 'semua');
if (!in_array($filter, ['semua', 'instalasi', 'gangguan'], true)) {
    $filter = 'semua';
}
$shown = $filter === 'semua' ? $items : array_values(array_filter($items, fn ($i) => $i['type'] === $filter));

/* Kelompokkan per bulan */
$bulan = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
$groups = [];
foreach ($shown as $it) {
    $ts = strtotime($it['when']);
    $key = $ts === false ? 'Tanpa tanggal' : $bulan[(int) date('n', $ts)] . ' ' . date('Y', $ts);
    $groups[$key][] = $it;
}

$monthKey = date('Y-m');
$installMonth = count(array_filter($installs, fn ($j) => ($t = strtotime((string) ($j['i_tanggal_pemasangan'] ?: $j['i_tanggal_jadwal']))) !== false && date('Y-m', $t) === $monthKey));
$complaintResolved = count(array_filter($complaints, fn ($k) => yesnetComplaintStatus((string) $k['k_status']) === 'resolved'));

$counts = tk_menu_counts($conn, $technicianId, $namaTeknisi);

tk_page_start('Riwayat', 'riwayat', 'Catatan pekerjaan yang sudah Anda selesaikan', $counts);
?>

<?php if ($loadError !== ''): ?>
    <div class="tk-alert tk-alert--bad" role="alert"><i class="bi bi-exclamation-triangle-fill"></i><span><?= e($loadError) ?></span></div>
<?php endif; ?>

<section class="tk-stats tk-stats--3" aria-label="Ringkasan riwayat">
    <div class="tk-stat tk-stat--green">
        <span class="tk-stat__ic"><i class="bi bi-router"></i></span>
        <b><?= count($installs) ?></b><span>Total pemasangan</span>
    </div>
    <div class="tk-stat tk-stat--blue">
        <span class="tk-stat__ic"><i class="bi bi-calendar-month"></i></span>
        <b><?= $installMonth ?></b><span>Pemasangan bulan ini</span>
    </div>
    <div class="tk-stat tk-stat--amber">
        <span class="tk-stat__ic"><i class="bi bi-wrench-adjustable"></i></span>
        <b><?= $complaintResolved ?></b><span>Gangguan teratasi</span>
    </div>
</section>

<div class="tk-toolbar">
    <nav class="tk-tabs" aria-label="Jenis pekerjaan">
        <a href="riwayat.php" class="<?= $filter === 'semua' ? 'is-active' : '' ?>">Semua <b><?= count($items) ?></b></a>
        <a href="riwayat.php?jenis=instalasi" class="<?= $filter === 'instalasi' ? 'is-active' : '' ?>">Instalasi <b><?= count($installs) ?></b></a>
        <a href="riwayat.php?jenis=gangguan" class="<?= $filter === 'gangguan' ? 'is-active' : '' ?>">Gangguan <b><?= count($complaints) ?></b></a>
    </nav>
</div>

<?php if ($groups === []): ?>
    <section class="tk-card">
        <?php tk_empty('bi-clock-history', 'Belum ada riwayat', 'Pekerjaan yang sudah selesai akan tercatat otomatis di sini.'); ?>
    </section>
<?php else: ?>
    <?php foreach ($groups as $month => $rows): ?>
        <section class="tk-section">
            <h2 class="tk-month"><?= e($month) ?> <span><?= count($rows) ?> pekerjaan</span></h2>
            <ul class="tk-card tk-card--flush tk-history">
                <?php foreach ($rows as $it): ?>
                    <li>
                        <a href="<?= e($it['url']) ?>">
                            <span class="tk-history__ic tk-tone--<?= $it['type'] === 'instalasi' ? 'ok' : 'warn' ?>">
                                <i class="bi <?= $it['type'] === 'instalasi' ? 'bi-router-fill' : 'bi-wrench-adjustable' ?>" aria-hidden="true"></i>
                            </span>
                            <span class="tk-history__txt">
                                <strong><?= e($it['title']) ?></strong>
                                <small><?= e($it['sub']) ?></small>
                                <small class="tk-muted"><?= e(tk_date($it['when'], true)) ?><?= $it['meta'] !== '' ? ' · ' . e($it['meta']) : '' ?></small>
                            </span>
                            <?= $it['badge'] ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endforeach; ?>
<?php endif; ?>

<?php tk_page_end(); ?>
