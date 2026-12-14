<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| YESNET - PORTAL TEKNISI : DETAIL INSTALASI
|--------------------------------------------------------------------------
| File : teknisi/instalasi_detail.php?id=<id_pengajuan>
| Hanya menampilkan instalasi yang ditugaskan ke teknisi yang login.
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/inc/init.php';
require_once __DIR__ . '/inc/layout.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    tk_flash('error', 'Data instalasi tidak ditemukan.');
    tk_redirect('instalasi.php');
}
$self = 'instalasi_detail.php?id=' . $id;

tk_handle_post($conn, $technicianId, $namaTeknisi, $self);

$job = null;
$loadError = '';
try {
    $rows = tk_installations($conn, $namaTeknisi, $id);
    $job = $rows[0] ?? null;
} catch (Throwable $e) {
    error_log('[TEKNISI] Detail instalasi: ' . $e->getMessage());
    $loadError = 'Data instalasi belum bisa dimuat. Coba muat ulang halaman.';
}

if (!$job && $loadError === '') {
    tk_flash('error', 'Instalasi tidak ditemukan atau tidak ditugaskan kepada Anda.');
    tk_redirect('instalasi.php');
}

$counts = tk_menu_counts($conn, $technicianId, $namaTeknisi);

tk_page_start('Detail Instalasi', 'instalasi', $job ? $job['nomor_view'] : '', $counts, 'instalasi.php');

if ($loadError !== ''):
    ?>
    <div class="tk-alert tk-alert--bad" role="alert"><i class="bi bi-exclamation-triangle-fill"></i><span><?= e($loadError) ?></span></div>
    <?php
    tk_page_end();
    exit;
endif;

[$key, $label, $tone, $icon] = tk_install_status($job['i_status']);
$maps = tk_maps_url($job['alamat_view'], $job['lat'], $job['lng']);
$wa = tk_phone_wa($job['telepon_view']);
$catatan = trim((string) ($job['i_catatan'] ?: $job['p_catatan']));

$steps = [
    ['dijadwalkan', 'Dijadwalkan', 'Jadwal pemasangan dari admin.', 'bi-calendar-check', tk_date($job['i_tanggal_jadwal'], true)],
    ['proses', 'Sedang dikerjakan', 'Teknisi berada di lokasi dan memasang jaringan.', 'bi-tools', ''],
    ['selesai', 'Pemasangan selesai', 'Internet pelanggan siap digunakan.', 'bi-wifi', tk_date($job['i_tanggal_pemasangan'], true)],
];
$order = ['dijadwalkan' => 0, 'proses' => 1, 'selesai' => 2];
$pos = $order[$key] ?? -1;
?>

<div class="tk-detail">
    <div class="tk-stack">
        <section class="tk-card tk-card--head tk-card--<?= e($tone) ?>">
            <div class="tk-detail__top">
                <span class="tk-detail__ic"><i class="bi bi-router-fill" aria-hidden="true"></i></span>
                <div>
                    <span class="tk-eyebrow">Pemasangan baru</span>
                    <h2><?= e($job['c_nama'] ?: 'Pelanggan') ?></h2>
                    <?= tk_badge($label, $tone, $icon) ?>
                </div>
            </div>

            <dl class="tk-dl">
                <div><dt>No. pengajuan</dt><dd><?= e($job['nomor_view']) ?></dd></div>
                <?php if (!empty($job['c_cid'])): ?><div><dt>CID pelanggan</dt><dd><?= e($job['c_cid']) ?></dd></div><?php endif; ?>
                <div><dt>Paket</dt><dd><?= e($job['paket_view'] ?: '-') ?></dd></div>
                <div><dt>Jadwal</dt><dd><?= e(tk_date($job['i_tanggal_jadwal'], true)) ?></dd></div>
                <?php if ($key === 'selesai'): ?><div><dt>Selesai dipasang</dt><dd><?= e(tk_date($job['i_tanggal_pemasangan'], true)) ?></dd></div><?php endif; ?>
            </dl>

            <?php if ($key === 'dijadwalkan' || $key === 'proses'): ?>
                <div class="tk-detail__cta">
                    <?php tk_install_action_form($job, $self); ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="tk-card">
            <header class="tk-card__head"><h2><i class="bi bi-geo-alt-fill"></i> Lokasi pemasangan</h2></header>
            <p class="tk-address"><?= nl2br(e($job['alamat_view'] ?: 'Alamat belum tersedia.')) ?></p>
            <?php if (!empty($job['p_patokan'])): ?>
                <p class="tk-muted"><i class="bi bi-signpost-2"></i> Patokan: <?= e($job['p_patokan']) ?></p>
            <?php endif; ?>
            <?php if (is_numeric($job['lat']) && is_numeric($job['lng'])): ?>
                <p class="tk-muted"><i class="bi bi-crosshair"></i> GPS: <?= e($job['lat']) ?>, <?= e($job['lng']) ?></p>
            <?php endif; ?>
            <?php if ($maps !== ''): ?>
                <a href="<?= e($maps) ?>" class="tk-btn tk-btn--ghost tk-btn--block" target="_blank" rel="noopener"><i class="bi bi-sign-turn-right-fill"></i> Petunjuk arah (Google Maps)</a>
            <?php endif; ?>
        </section>

        <?php if ($catatan !== ''): ?>
            <section class="tk-card">
                <header class="tk-card__head"><h2><i class="bi bi-chat-left-text-fill"></i> Catatan</h2></header>
                <p class="tk-pre"><?= nl2br(e($catatan)) ?></p>
            </section>
        <?php endif; ?>
    </div>

    <div class="tk-stack">
        <section class="tk-card">
            <header class="tk-card__head"><h2><i class="bi bi-person-lines-fill"></i> Kontak pelanggan</h2></header>
            <div class="tk-contact">
                <span class="tk-avatar"><?= e(tk_initials((string) ($job['c_nama'] ?: 'P'))) ?></span>
                <div>
                    <strong><?= e($job['c_nama'] ?: 'Pelanggan') ?></strong>
                    <small><?= e($job['telepon_view'] ?: 'Nomor belum tersedia') ?></small>
                    <?php if (!empty($job['c_email'])): ?><small><?= e($job['c_email']) ?></small><?php endif; ?>
                </div>
            </div>
            <?php if ($job['telepon_view'] !== ''): ?>
                <div class="tk-btn-row">
                    <a href="tel:<?= e($job['telepon_view']) ?>" class="tk-btn tk-btn--ghost"><i class="bi bi-telephone-fill"></i> Telepon</a>
                    <?php if ($wa !== ''): ?>
                        <a href="https://wa.me/<?= e($wa) ?>?text=<?= rawurlencode('Halo ' . ($job['c_nama'] ?: '') . ', saya ' . $namaTeknisi . ' teknisi YESNET untuk pemasangan internet (' . $job['nomor_view'] . ').') ?>" class="tk-btn tk-btn--wa" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> WhatsApp</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="tk-card">
            <header class="tk-card__head"><h2><i class="bi bi-list-check"></i> Progres pekerjaan</h2></header>
            <ol class="tk-timeline">
                <?php foreach ($steps as $i => [$stepKey, $stepTitle, $stepText, $stepIcon, $stepDate]): ?>
                    <?php $state = $pos > $i || $key === 'selesai' ? 'done' : ($pos === $i ? 'current' : 'todo'); ?>
                    <li class="is-<?= $state ?>">
                        <span class="tk-timeline__dot"><i class="bi <?= $state === 'done' ? 'bi-check-lg' : e($stepIcon) ?>" aria-hidden="true"></i></span>
                        <div>
                            <strong><?= e($stepTitle) ?>
                                <?php if ($state === 'current'): ?><?= tk_badge('Sekarang', 'info') ?><?php endif; ?>
                            </strong>
                            <p><?= e($stepText) ?></p>
                            <?php if ($state !== 'todo' && $stepDate !== '' && $stepDate !== '-'): ?><small><?= e($stepDate) ?></small><?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ol>
        </section>

        <?php if ($key !== 'selesai'): ?>
            <section class="tk-card tk-card--tips">
                <h2><i class="bi bi-clipboard-check"></i> Sebelum menekan "Selesaikan"</h2>
                <ul class="tk-check">
                    <li>Lampu PON pada ONT menyala hijau stabil, LOS mati</li>
                    <li>WiFi pelanggan sudah terhubung &amp; dapat browsing</li>
                    <li>Nama &amp; password WiFi sudah diberitahukan ke pelanggan</li>
                    <li>Area kerja bersih, kabel rapi</li>
                </ul>
            </section>
        <?php endif; ?>
    </div>
</div>

<?php tk_page_end(); ?>
