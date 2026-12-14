<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| YESNET - PORTAL TEKNISI : SURVEI PERLUASAN JARINGAN
|--------------------------------------------------------------------------
| File : teknisi/survei.php
| Isi  : pengajuan coverage berstatus 'perlu_survei' + keputusan teknisi
|        (disetujui / ditolak) dan riwayat survei milik teknisi.
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/inc/init.php';
require_once __DIR__ . '/inc/layout.php';

tk_handle_post($conn, $technicianId, $namaTeknisi, 'survei.php');

$loadError = '';
$pending = [];
$mine = [];
$featureReady = tk_table_exists($conn, 'coverage_expansion_requests');
try {
    $pending = tk_surveys_pending($conn);
    $mine = tk_surveys_mine($conn, $technicianId);
} catch (Throwable $e) {
    error_log('[TEKNISI] Survei: ' . $e->getMessage());
    $loadError = 'Data survei belum bisa dimuat. Coba muat ulang halaman.';
}

$counts = tk_menu_counts($conn, $technicianId, $namaTeknisi);

tk_page_start('Survei Lokasi', 'survei', 'Cek kelayakan jaringan di lokasi calon pelanggan', $counts);
?>

<?php if ($loadError !== ''): ?>
    <div class="tk-alert tk-alert--bad" role="alert"><i class="bi bi-exclamation-triangle-fill"></i><span><?= e($loadError) ?></span></div>
<?php endif; ?>

<?php if (!$featureReady): ?>
    <section class="tk-card">
        <?php tk_empty('bi-tools', 'Fitur survei belum aktif', 'Tabel pengajuan perluasan jaringan belum tersedia di database. Hubungi admin.'); ?>
    </section>
<?php else: ?>

<section class="tk-section">
    <header class="tk-section__head">
        <h2>Menunggu survei <span class="tk-pill"><?= count($pending) ?></span></h2>
        <p>Datangi lokasi, cek jarak ke ODP terdekat, lalu simpan hasilnya.</p>
    </header>

    <?php if ($pending === []): ?>
        <section class="tk-card">
            <?php tk_empty('bi-map', 'Tidak ada survei menunggu', 'Pengajuan perluasan jaringan dari calon pelanggan akan muncul di sini.'); ?>
        </section>
    <?php else: ?>
        <div class="tk-list tk-list--grid">
            <?php foreach ($pending as $r): ?>
                <?php
                $maps = trim((string) $r['r_maps_url']);
                if ($maps === '' || !preg_match('#^https?://#i', $maps)) {
                    $maps = tk_maps_url($r['r_alamat'], $r['r_latitude'], $r['r_longitude']);
                }
                $wa = tk_phone_wa($r['r_telepon']);
                $area = trim(implode(', ', array_filter([(string) $r['r_kelurahan'], (string) $r['r_kecamatan']])));
                ?>
                <article class="tk-card tk-survey" id="survei-<?= (int) $r['r_id'] ?>">
                    <div class="tk-job__head">
                        <span class="tk-job__no"><?= e($r['r_nomor_pengajuan'] ?: '#' . (int) $r['r_id']) ?></span>
                        <?= tk_badge('Perlu survei', 'info', 'bi-binoculars') ?>
                    </div>
                    <h3><?= e($r['r_nama'] ?: 'Calon pelanggan') ?></h3>
                    <p class="tk-job__addr"><i class="bi bi-geo-alt" aria-hidden="true"></i><?= e($r['r_alamat'] ?: '-') ?></p>
                    <div class="tk-job__meta">
                        <?php if ($area !== ''): ?><span><i class="bi bi-pin-map"></i><?= e($area) ?></span><?php endif; ?>
                        <?php if (!empty($r['r_patokan'])): ?><span><i class="bi bi-signpost-2"></i><?= e($r['r_patokan']) ?></span><?php endif; ?>
                        <?php if (is_numeric($r['r_latitude']) && is_numeric($r['r_longitude'])): ?><span><i class="bi bi-crosshair"></i><?= e($r['r_latitude']) ?>, <?= e($r['r_longitude']) ?></span><?php endif; ?>
                        <span><i class="bi bi-clock"></i><?= e(tk_date($r['r_created_at'])) ?></span>
                    </div>
                    <?php if (!empty($r['r_catatan'])): ?>
                        <p class="tk-note"><b>Catatan pelanggan:</b> <?= e($r['r_catatan']) ?></p>
                    <?php endif; ?>
                    <?php if (!empty($r['r_catatan_admin'])): ?>
                        <p class="tk-note tk-note--info"><b>Catatan admin:</b> <?= e($r['r_catatan_admin']) ?></p>
                    <?php endif; ?>

                    <div class="tk-btn-row">
                        <?php if (!empty($r['r_telepon'])): ?>
                            <a href="tel:<?= e($r['r_telepon']) ?>" class="tk-btn tk-btn--ghost tk-btn--sm"><i class="bi bi-telephone-fill"></i> Telepon</a>
                        <?php endif; ?>
                        <?php if ($wa !== ''): ?>
                            <a href="https://wa.me/<?= e($wa) ?>" class="tk-btn tk-btn--wa tk-btn--sm" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> WhatsApp</a>
                        <?php endif; ?>
                        <?php if ($maps !== ''): ?>
                            <a href="<?= e($maps) ?>" class="tk-btn tk-btn--ghost tk-btn--sm" target="_blank" rel="noopener"><i class="bi bi-map"></i> Maps</a>
                        <?php endif; ?>
                    </div>

                    <form method="post" class="tk-form tk-survey__form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="return" value="survei.php">
                        <input type="hidden" name="coverage_request_id" value="<?= (int) $r['r_id'] ?>">
                        <label class="tk-field">
                            <span>Hasil survei <small>(opsional, maks. 500 karakter)</small></span>
                            <textarea name="survey_note" rows="2" maxlength="500" placeholder="Contoh: ODP terdekat ±120 m, jalur tiang tersedia."></textarea>
                        </label>
                        <div class="tk-btn-row tk-btn-row--split">
                            <button type="submit" name="action" value="reject_expansion" class="tk-btn tk-btn--danger-ghost"
                                    data-confirm="Tolak pengajuan dari <?= e($r['r_nama'] ?: 'calon pelanggan') ?>? Lokasi dinyatakan belum bisa dijangkau."
                                    data-confirm-title="Tolak lokasi?" data-confirm-tone="bad">
                                <i class="bi bi-x-circle"></i> Tolak
                            </button>
                            <button type="submit" name="action" value="approve_expansion" class="tk-btn tk-btn--ok"
                                    data-confirm="Setujui pengajuan dari <?= e($r['r_nama'] ?: 'calon pelanggan') ?>? Lokasi dinyatakan bisa dijangkau jaringan."
                                    data-confirm-title="Setujui lokasi?" data-confirm-tone="ok">
                                <i class="bi bi-check-circle"></i> Setujui
                            </button>
                        </div>
                    </form>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php if ($mine !== []): ?>
    <section class="tk-section">
        <header class="tk-section__head">
            <h2>Survei yang sudah saya kerjakan</h2>
        </header>
        <div class="tk-card tk-card--flush">
            <div class="tk-table-wrap">
                <table class="tk-table">
                    <thead><tr><th>Nomor</th><th>Calon pelanggan</th><th>Hasil</th><th>Catatan</th><th>Tanggal</th></tr></thead>
                    <tbody>
                        <?php foreach ($mine as $m): ?>
                            <?php
                            $st = (string) $m['r_status'];
                            $tone = $st === 'disetujui' || $st === 'tersedia' || $st === 'selesai' ? 'ok' : ($st === 'ditolak' ? 'bad' : 'info');
                            ?>
                            <tr>
                                <td data-label="Nomor"><?= e($m['r_nomor_pengajuan'] ?: '#' . (int) $m['r_id']) ?></td>
                                <td data-label="Calon pelanggan"><strong><?= e($m['r_nama'] ?: '-') ?></strong><br><small class="tk-muted"><?= e(mb_strimwidth((string) $m['r_alamat'], 0, 60, '…')) ?></small></td>
                                <td data-label="Hasil"><?= tk_badge(ucwords(str_replace('_', ' ', $st)), $tone) ?></td>
                                <td data-label="Catatan"><?= e($m['r_catatan_teknisi'] ?: '-') ?></td>
                                <td data-label="Tanggal"><?= e(tk_date($m['r_surveyed_at'], true)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
<?php endif; ?>

<?php endif; ?>

<?php tk_page_end(); ?>
