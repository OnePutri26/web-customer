<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| YESNET - PORTAL TEKNISI : BERANDA
|--------------------------------------------------------------------------
| File : teknisi/dashboard.php
| Isi  : ringkasan tugas hari ini, instalasi aktif, gangguan, survei.
| Aksi POST lama (start/complete/complaint_update/approve_expansion/
| reject_expansion) tetap diterima di halaman ini.
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/inc/init.php';
require_once __DIR__ . '/inc/layout.php';

tk_handle_post($conn, $technicianId, $namaTeknisi, 'dashboard.php');

$loadError = '';
$installations = [];
$complaints = [];
$surveys = [];

try {
    $installations = tk_installations($conn, $namaTeknisi);
} catch (Throwable $e) {
    error_log('[TEKNISI] Beranda instalasi: ' . $e->getMessage());
    $loadError = 'Sebagian data belum bisa dimuat. Coba muat ulang halaman.';
}
try {
    $complaints = tk_complaints($conn, $technicianId, 'active');
} catch (Throwable $e) {
    error_log('[TEKNISI] Beranda complaint: ' . $e->getMessage());
    $loadError = 'Sebagian data belum bisa dimuat. Coba muat ulang halaman.';
}
try {
    $surveys = tk_surveys_pending($conn);
} catch (Throwable $e) {
    error_log('[TEKNISI] Beranda survei: ' . $e->getMessage());
}

$active = array_values(array_filter($installations, fn ($j) => in_array($j['i_status'], ['dijadwalkan', 'proses'], true)));
$today = array_values(array_filter($active, function ($j) {
    if ($j['i_status'] === 'proses' || tk_is_today($j['i_tanggal_jadwal'])) {
        return true;
    }
    /* jadwal yang sudah lewat tetapi belum dikerjakan ikut ditampilkan */
    $ts = strtotime((string) $j['i_tanggal_jadwal']);
    return $ts !== false && date('Y-m-d', $ts) < date('Y-m-d');
}));
$inProgress = array_values(array_filter($active, fn ($j) => $j['i_status'] === 'proses'));
$doneThisMonth = count(array_filter($installations, function ($j) {
    if ($j['i_status'] !== 'selesai') {
        return false;
    }
    $ts = strtotime((string) ($j['i_tanggal_pemasangan'] ?: $j['i_tanggal_jadwal']));
    return $ts !== false && date('Y-m', $ts) === date('Y-m');
}));

/* Urutkan tugas hari ini: yang sedang dikerjakan dulu, lalu jam paling awal */
usort($today, function ($a, $b) {
    $pa = $a['i_status'] === 'proses' ? 0 : 1;
    $pb = $b['i_status'] === 'proses' ? 0 : 1;
    return $pa <=> $pb ?: strcmp((string) $a['i_tanggal_jadwal'], (string) $b['i_tanggal_jadwal']);
});

/* Jadwal mendatang (setelah hari ini) */
$upcoming = array_values(array_filter($active, function ($j) {
    $ts = strtotime((string) $j['i_tanggal_jadwal']);
    return $j['i_status'] === 'dijadwalkan' && $ts !== false && date('Y-m-d', $ts) > date('Y-m-d');
}));
usort($upcoming, fn ($a, $b) => strcmp((string) $a['i_tanggal_jadwal'], (string) $b['i_tanggal_jadwal']));

$counts = [
    'instalasi' => count($active),
    'gangguan'  => count($complaints),
    'survei'    => count($surveys),
];

$jam = (int) date('G');
$sapaan = $jam < 11 ? 'Selamat pagi' : ($jam < 15 ? 'Selamat siang' : ($jam < 18 ? 'Selamat sore' : 'Selamat malam'));
$hari = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'][(int) date('w')];

tk_page_start('Beranda', 'dashboard', $hari . ', ' . tk_date(date('Y-m-d')), $counts);
?>

<section class="tk-hero">
    <div>
        <span class="tk-eyebrow"><?= e($sapaan) ?></span>
        <h2><?= e($namaTeknisi) ?> 👋</h2>
        <p>
            <?php if (count($today) > 0): ?>
                Ada <b><?= count($today) ?> pekerjaan</b> untuk hari ini. Semangat dan utamakan keselamatan kerja!
            <?php else: ?>
                Belum ada pekerjaan instalasi untuk hari ini. Cek laporan gangguan dan survei di bawah.
            <?php endif; ?>
        </p>
    </div>
    <span class="tk-hero__art" aria-hidden="true"><i class="bi bi-tools"></i></span>
</section>

<?php if ($loadError !== ''): ?>
    <div class="tk-alert tk-alert--bad" role="alert"><i class="bi bi-exclamation-triangle-fill"></i><span><?= e($loadError) ?></span></div>
<?php endif; ?>

<section class="tk-stats" aria-label="Ringkasan tugas">
    <a href="instalasi.php" class="tk-stat tk-stat--blue">
        <span class="tk-stat__ic"><i class="bi bi-calendar-check"></i></span>
        <b><?= count($today) ?></b><span>Tugas hari ini</span>
    </a>
    <a href="instalasi.php?tab=proses" class="tk-stat tk-stat--amber">
        <span class="tk-stat__ic"><i class="bi bi-tools"></i></span>
        <b><?= count($inProgress) ?></b><span>Sedang dikerjakan</span>
    </a>
    <a href="gangguan.php" class="tk-stat tk-stat--red">
        <span class="tk-stat__ic"><i class="bi bi-exclamation-octagon"></i></span>
        <b><?= count($complaints) ?></b><span>Gangguan aktif</span>
    </a>
    <a href="riwayat.php" class="tk-stat tk-stat--green">
        <span class="tk-stat__ic"><i class="bi bi-patch-check"></i></span>
        <b><?= $doneThisMonth ?></b><span>Selesai bulan ini</span>
    </a>
</section>

<div class="tk-grid-2">
    <section class="tk-card">
        <header class="tk-card__head">
            <h2><i class="bi bi-lightning-charge-fill"></i> Pekerjaan hari ini</h2>
            <a href="instalasi.php" class="tk-link">Semua <i class="bi bi-chevron-right"></i></a>
        </header>
        <?php if ($today === []): ?>
            <?php tk_empty('bi-cup-hot', 'Tidak ada jadwal hari ini', 'Jadwal pemasangan baru akan muncul di sini setelah ditugaskan admin.'); ?>
        <?php else: ?>
            <div class="tk-list">
                <?php foreach ($today as $job) { tk_install_card($job, 'dashboard.php'); } ?>
            </div>
        <?php endif; ?>

        <?php if ($upcoming !== []): ?>
            <h3 class="tk-subhead">Jadwal berikutnya</h3>
            <ul class="tk-mini-list">
                <?php foreach (array_slice($upcoming, 0, 4) as $job): ?>
                    <li>
                        <a href="instalasi_detail.php?id=<?= (int) $job['i_id_pengajuan'] ?>">
                            <span class="tk-date-pill">
                                <b><?= e(date('d', strtotime((string) $job['i_tanggal_jadwal']) ?: time())) ?></b>
                                <small><?= e(['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'][(int) date('n', strtotime((string) $job['i_tanggal_jadwal']) ?: time())]) ?></small>
                            </span>
                            <span class="tk-mini-list__txt">
                                <strong><?= e($job['c_nama'] ?: 'Pelanggan') ?></strong>
                                <small><?= e($job['alamat_view'] ?: '-') ?></small>
                            </span>
                            <i class="bi bi-chevron-right" aria-hidden="true"></i>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <div class="tk-stack">
        <section class="tk-card">
            <header class="tk-card__head">
                <h2><i class="bi bi-exclamation-octagon-fill"></i> Gangguan pelanggan</h2>
                <a href="gangguan.php" class="tk-link">Semua <i class="bi bi-chevron-right"></i></a>
            </header>
            <?php if ($complaints === []): ?>
                <?php tk_empty('bi-emoji-smile', 'Tidak ada gangguan aktif', 'Laporan gangguan yang ditugaskan admin akan muncul di sini.'); ?>
            <?php else: ?>
                <ul class="tk-mini-list">
                    <?php foreach (array_slice($complaints, 0, 4) as $k): ?>
                        <li>
                            <a href="gangguan_detail.php?id=<?= (int) $k['k_id'] ?>">
                                <span class="tk-mini-list__ic tk-tone--<?= e(TK_COMPLAINT_TONE[yesnetComplaintStatus((string) $k['k_status'])] ?? 'muted') ?>"><i class="bi bi-wrench-adjustable"></i></span>
                                <span class="tk-mini-list__txt">
                                    <strong><?= e($k['k_subject'] ?: 'Laporan gangguan') ?></strong>
                                    <small><?= e($k['c_nama'] ?: '-') ?> · <?= e($k['k_complaint_code'] ?: '') ?></small>
                                </span>
                                <?= tk_complaint_badge((string) $k['k_status']) ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="tk-card">
            <header class="tk-card__head">
                <h2><i class="bi bi-geo-alt-fill"></i> Survei lokasi</h2>
                <a href="survei.php" class="tk-link">Buka <i class="bi bi-chevron-right"></i></a>
            </header>
            <?php if ($surveys === []): ?>
                <?php tk_empty('bi-map', 'Tidak ada survei menunggu', 'Pengajuan perluasan jaringan yang perlu dicek akan muncul di sini.'); ?>
            <?php else: ?>
                <ul class="tk-mini-list">
                    <?php foreach (array_slice($surveys, 0, 3) as $s): ?>
                        <li>
                            <a href="survei.php#survei-<?= (int) $s['r_id'] ?>">
                                <span class="tk-mini-list__ic tk-tone--info"><i class="bi bi-pin-map"></i></span>
                                <span class="tk-mini-list__txt">
                                    <strong><?= e($s['r_nama'] ?: '-') ?></strong>
                                    <small><?= e($s['r_alamat'] ?: '-') ?></small>
                                </span>
                                <i class="bi bi-chevron-right" aria-hidden="true"></i>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="tk-card tk-card--tips">
            <h2><i class="bi bi-shield-check"></i> Checklist sebelum berangkat</h2>
            <ul class="tk-check">
                <li>Hubungi pelanggan untuk konfirmasi jadwal</li>
                <li>Bawa ONT/router, kabel drop core &amp; konektor</li>
                <li>Gunakan APD saat naik tiang / tangga</li>
                <li>Uji kecepatan bersama pelanggan setelah selesai</li>
            </ul>
        </section>
    </div>
</div>

<?php tk_page_end(); ?>
