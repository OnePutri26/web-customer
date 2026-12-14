<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| YESNET - PORTAL TEKNISI : DAFTAR INSTALASI
|--------------------------------------------------------------------------
| File : teknisi/instalasi.php
| Tab  : aktif (default) | proses | dijadwalkan | selesai | semua
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/inc/init.php';
require_once __DIR__ . '/inc/layout.php';

$tabs = [
    'aktif'       => 'Aktif',
    'dijadwalkan' => 'Terjadwal',
    'proses'      => 'Dikerjakan',
    'selesai'     => 'Selesai',
    'semua'       => 'Semua',
];
$tab = (string) ($_GET['tab'] ?? 'aktif');
if (!isset($tabs[$tab])) {
    $tab = 'aktif';
}
$self = 'instalasi.php' . ($tab !== 'aktif' ? '?tab=' . $tab : '');

tk_handle_post($conn, $technicianId, $namaTeknisi, $self);

$loadError = '';
$all = [];
try {
    $all = tk_installations($conn, $namaTeknisi);
} catch (Throwable $e) {
    error_log('[TEKNISI] Daftar instalasi: ' . $e->getMessage());
    $loadError = 'Data instalasi belum bisa dimuat. Coba muat ulang halaman beberapa saat lagi.';
}

$byTab = [
    'aktif'       => fn ($j) => in_array($j['i_status'], ['dijadwalkan', 'proses'], true),
    'dijadwalkan' => fn ($j) => $j['i_status'] === 'dijadwalkan',
    'proses'      => fn ($j) => $j['i_status'] === 'proses',
    'selesai'     => fn ($j) => $j['i_status'] === 'selesai',
    'semua'       => fn ($j) => true,
];
$tabCount = [];
foreach ($byTab as $k => $fn) {
    $tabCount[$k] = count(array_filter($all, $fn));
}
$list = array_values(array_filter($all, $byTab[$tab]));

/* Pekerjaan aktif: urut dari jadwal terdekat; selain itu terbaru dulu */
if (in_array($tab, ['aktif', 'dijadwalkan', 'proses'], true)) {
    usort($list, function ($a, $b) {
        $pa = $a['i_status'] === 'proses' ? 0 : 1;
        $pb = $b['i_status'] === 'proses' ? 0 : 1;
        return $pa <=> $pb ?: strcmp((string) $a['i_tanggal_jadwal'], (string) $b['i_tanggal_jadwal']);
    });
}

$counts = tk_menu_counts($conn, $technicianId, $namaTeknisi);

tk_page_start('Instalasi', 'instalasi', 'Pemasangan baru yang ditugaskan kepada Anda', $counts);
?>

<?php if ($loadError !== ''): ?>
    <div class="tk-alert tk-alert--bad" role="alert"><i class="bi bi-exclamation-triangle-fill"></i><span><?= e($loadError) ?></span></div>
<?php endif; ?>

<div class="tk-toolbar">
    <nav class="tk-tabs" aria-label="Filter status instalasi">
        <?php foreach ($tabs as $key => $label): ?>
            <a href="instalasi.php<?= $key !== 'aktif' ? '?tab=' . e($key) : '' ?>" class="<?= $tab === $key ? 'is-active' : '' ?>"<?= $tab === $key ? ' aria-current="true"' : '' ?>>
                <?= e($label) ?> <b><?= (int) $tabCount[$key] ?></b>
            </a>
        <?php endforeach; ?>
    </nav>

    <label class="tk-search">
        <i class="bi bi-search" aria-hidden="true"></i>
        <input type="search" placeholder="Cari nama, alamat, nomor..." data-filter="#tkJobList" aria-label="Cari instalasi">
    </label>
</div>

<?php if ($list === []): ?>
    <section class="tk-card">
        <?php
        $emptyText = [
            'aktif'       => ['bi-calendar2-check', 'Belum ada pekerjaan aktif', 'Pekerjaan pemasangan yang ditugaskan admin akan tampil di sini.'],
            'dijadwalkan' => ['bi-calendar2', 'Tidak ada jadwal menunggu', 'Semua jadwal sudah dikerjakan.'],
            'proses'      => ['bi-tools', 'Tidak ada pekerjaan berjalan', 'Tekan "Mulai kerja" pada jadwal untuk memulai pemasangan.'],
            'selesai'     => ['bi-patch-check', 'Belum ada pemasangan selesai', 'Pemasangan yang sudah selesai akan tercatat di sini.'],
            'semua'       => ['bi-inbox', 'Belum ada data instalasi', 'Belum ada instalasi yang ditugaskan kepada Anda.'],
        ][$tab];
        tk_empty(...$emptyText);
        ?>
    </section>
<?php else: ?>
    <div class="tk-list tk-list--grid" id="tkJobList">
        <?php foreach ($list as $job) { tk_install_card($job, $self); } ?>
    </div>
    <p class="tk-filter-empty" hidden>Tidak ada instalasi yang cocok dengan pencarian.</p>
<?php endif; ?>

<?php tk_page_end(); ?>
