<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| YESNET - PORTAL TEKNISI : DETAIL & PENANGANAN GANGGUAN
|--------------------------------------------------------------------------
| File : teknisi/gangguan_detail.php?id=<complaint_id>
| Hanya laporan dengan assigned_user_id = teknisi yang login.
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/inc/init.php';
require_once __DIR__ . '/inc/layout.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    tk_flash('error', 'Laporan tidak ditemukan.');
    tk_redirect('gangguan.php');
}
$self = 'gangguan_detail.php?id=' . $id;

tk_handle_post($conn, $technicianId, $namaTeknisi, $self);

$k = null;
$history = [];
$loadError = '';
try {
    $rows = tk_complaints($conn, $technicianId, 'all', $id);
    $k = $rows[0] ?? null;
    if ($k) {
        $history = tk_complaint_history($conn, $id);
    }
} catch (Throwable $e) {
    error_log('[TEKNISI] Detail complaint: ' . $e->getMessage());
    $loadError = 'Data laporan belum bisa dimuat. Coba muat ulang halaman.';
}

if (!$k && $loadError === '') {
    tk_flash('error', 'Laporan tidak ditemukan atau tidak ditugaskan kepada Anda.');
    tk_redirect('gangguan.php');
}

$counts = tk_menu_counts($conn, $technicianId, $namaTeknisi);

tk_page_start('Detail Gangguan', 'gangguan', $k ? (string) ($k['k_complaint_code'] ?: '#' . $id) : '', $counts, 'gangguan.php');

if ($loadError !== ''):
    ?>
    <div class="tk-alert tk-alert--bad" role="alert"><i class="bi bi-exclamation-triangle-fill"></i><span><?= e($loadError) ?></span></div>
    <?php
    tk_page_end();
    exit;
endif;

$status = yesnetComplaintStatus((string) $k['k_status']);
$tone = TK_COMPLAINT_TONE[$status] ?? 'muted';
$category = YESNET_COMPLAINT_CATEGORIES[$k['k_category']] ?? ($k['k_category'] ?: 'Gangguan');
$closed = in_array($status, ['resolved', 'rejected'], true);
$wa = tk_phone_wa($k['c_telephone']);
$maps = tk_maps_url($k['c_alamat']);

$eventIcon = [
    'created'        => 'bi-flag-fill',
    'assigned'       => 'bi-person-check-fill',
    'status_changed' => 'bi-arrow-repeat',
    'resolved'       => 'bi-check-circle-fill',
    'note'           => 'bi-chat-left-text-fill',
];
?>

<div class="tk-detail">
    <div class="tk-stack">
        <section class="tk-card tk-card--head tk-card--<?= e($tone) ?>">
            <div class="tk-detail__top">
                <span class="tk-detail__ic tk-detail__ic--red"><i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i></span>
                <div>
                    <span class="tk-eyebrow"><?= e($category) ?></span>
                    <h2><?= e($k['k_subject'] ?: $category) ?></h2>
                    <div class="tk-badges">
                        <?= tk_complaint_badge((string) $k['k_status']) ?>
                        <?= tk_priority_badge($k['k_priority']) ?>
                    </div>
                </div>
            </div>
            <dl class="tk-dl">
                <div><dt>No. tiket</dt><dd><?= e($k['k_complaint_code'] ?: '#' . $id) ?></dd></div>
                <div><dt>Dilaporkan</dt><dd><?= e(tk_date($k['k_created_at'], true)) ?></dd></div>
                <?php if (!empty($k['c_cid'])): ?><div><dt>CID pelanggan</dt><dd><?= e($k['c_cid']) ?></dd></div><?php endif; ?>
            </dl>
            <h3 class="tk-subhead">Keluhan pelanggan</h3>
            <p class="tk-pre"><?= nl2br(e(trim((string) $k['k_description']) ?: '-')) ?></p>

            <?php if ((int) $k['has_attachment'] === 1): ?>
                <h3 class="tk-subhead">Foto bukti</h3>
                <a href="complaint_attachment.php?id=<?= (int) $k['k_id'] ?>" target="_blank" rel="noopener" class="tk-photo">
                    <img src="complaint_attachment.php?id=<?= (int) $k['k_id'] ?>" alt="Foto bukti gangguan dari pelanggan" loading="lazy">
                    <span><i class="bi bi-arrows-fullscreen"></i> Perbesar</span>
                </a>
            <?php endif; ?>
        </section>

        <?php if (!$closed): ?>
            <section class="tk-card" id="tangani">
                <header class="tk-card__head"><h2><i class="bi bi-pencil-square"></i> Update penanganan</h2></header>
                <form method="post" class="tk-form" data-loading>
                    <?= csrf_field() ?>
                    <input type="hidden" name="return" value="<?= e($self) ?>">
                    <input type="hidden" name="action" value="complaint_update">
                    <input type="hidden" name="complaint_id" value="<?= (int) $k['k_id'] ?>">

                    <fieldset class="tk-choice">
                        <legend>Status laporan</legend>
                        <?php foreach ([
                            'in_progress'          => ['bi-tools', 'Sedang ditangani', 'Saya sedang mengecek / memperbaiki.'],
                            'waiting_confirmation' => ['bi-hourglass-split', 'Menunggu konfirmasi', 'Perbaikan selesai, menunggu konfirmasi pelanggan.'],
                            'resolved'             => ['bi-check-circle', 'Selesai', 'Gangguan sudah teratasi.'],
                        ] as $value => [$ic, $title, $hint]): ?>
                            <label class="tk-choice__item">
                                <input type="radio" name="complaint_status" value="<?= e($value) ?>" required <?= $status === $value || ($status === 'pending' && $value === 'in_progress') ? 'checked' : '' ?>>
                                <span class="tk-choice__box">
                                    <i class="bi <?= e($ic) ?>" aria-hidden="true"></i>
                                    <span><strong><?= e($title) ?></strong><small><?= e($hint) ?></small></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>

                    <label class="tk-field">
                        <span>Catatan untuk pelanggan <small>(opsional)</small></span>
                        <textarea name="complaint_note" rows="4" maxlength="2000" data-count="tkNoteCount"
                                  placeholder="Contoh: Kabel drop core putus di depan rumah, sudah disambung ulang. Koneksi normal kembali."></textarea>
                        <small class="tk-field__count"><span id="tkNoteCount">0</span>/2000</small>
                    </label>

                    <button type="submit" class="tk-btn tk-btn--primary tk-btn--block">
                        <i class="bi bi-save2"></i> Simpan perkembangan
                    </button>
                </form>
            </section>
        <?php endif; ?>
    </div>

    <div class="tk-stack">
        <section class="tk-card">
            <header class="tk-card__head"><h2><i class="bi bi-person-lines-fill"></i> Pelanggan</h2></header>
            <div class="tk-contact">
                <span class="tk-avatar"><?= e(tk_initials((string) ($k['c_nama'] ?: 'P'))) ?></span>
                <div>
                    <strong><?= e($k['c_nama'] ?: 'Pelanggan') ?></strong>
                    <small><?= e($k['c_telephone'] ?: 'Nomor belum tersedia') ?></small>
                    <?php if (!empty($k['c_email'])): ?><small><?= e($k['c_email']) ?></small><?php endif; ?>
                </div>
            </div>
            <?php if (!empty($k['c_alamat'])): ?>
                <p class="tk-address"><i class="bi bi-geo-alt"></i> <?= nl2br(e($k['c_alamat'])) ?></p>
            <?php endif; ?>
            <div class="tk-btn-row">
                <?php if (!empty($k['c_telephone'])): ?>
                    <a href="tel:<?= e($k['c_telephone']) ?>" class="tk-btn tk-btn--ghost"><i class="bi bi-telephone-fill"></i> Telepon</a>
                <?php endif; ?>
                <?php if ($wa !== ''): ?>
                    <a href="https://wa.me/<?= e($wa) ?>?text=<?= rawurlencode('Halo ' . ($k['c_nama'] ?: '') . ', saya ' . $namaTeknisi . ' teknisi YESNET terkait laporan ' . ($k['k_complaint_code'] ?: '') . '.') ?>" class="tk-btn tk-btn--wa" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> WhatsApp</a>
                <?php endif; ?>
                <?php if ($maps !== ''): ?>
                    <a href="<?= e($maps) ?>" class="tk-btn tk-btn--ghost" target="_blank" rel="noopener"><i class="bi bi-map"></i> Maps</a>
                <?php endif; ?>
            </div>
        </section>

        <section class="tk-card">
            <header class="tk-card__head"><h2><i class="bi bi-clock-history"></i> Riwayat laporan</h2></header>
            <?php if ($history === []): ?>
                <p class="tk-muted">Belum ada riwayat.</p>
            <?php else: ?>
                <ol class="tk-timeline tk-timeline--log">
                    <?php foreach ($history as $h): ?>
                        <?php $type = (string) $h['event_type']; ?>
                        <li class="is-done tk-log--<?= e($type) ?>">
                            <span class="tk-timeline__dot"><i class="bi <?= e($eventIcon[$type] ?? 'bi-dot') ?>" aria-hidden="true"></i></span>
                            <div>
                                <strong><?= e($h['actor_name'] ?: 'Sistem') ?></strong>
                                <p><?= nl2br(e((string) $h['description'])) ?></p>
                                <small><?= e(tk_date($h['created_at'], true)) ?></small>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </section>
    </div>
</div>

<?php tk_page_end(); ?>
