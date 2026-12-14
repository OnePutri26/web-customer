<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| YESNET - PORTAL TEKNISI : LAPORAN GANGGUAN (COMPLAINT)
|--------------------------------------------------------------------------
| File : teknisi/gangguan.php
| Isi  : laporan gangguan yang ditugaskan admin ke teknisi yang login.
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/inc/init.php';
require_once __DIR__ . '/inc/layout.php';

$tab = (string) ($_GET['tab'] ?? 'aktif');
if (!in_array($tab, ['aktif', 'selesai'], true)) {
    $tab = 'aktif';
}
$self = 'gangguan.php' . ($tab === 'selesai' ? '?tab=selesai' : '');

tk_handle_post($conn, $technicianId, $namaTeknisi, $self);

$loadError = '';
$active = [];
$done = [];
try {
    $active = tk_complaints($conn, $technicianId, 'active');
    $done = tk_complaints($conn, $technicianId, 'done');
} catch (Throwable $e) {
    error_log('[TEKNISI] Daftar complaint: ' . $e->getMessage());
    $loadError = 'Data laporan gangguan belum bisa dimuat. Coba muat ulang halaman.';
}
$list = $tab === 'aktif' ? $active : $done;

$counts = tk_menu_counts($conn, $technicianId, $namaTeknisi);

tk_page_start('Gangguan', 'gangguan', 'Laporan gangguan pelanggan yang ditugaskan kepada Anda', $counts);
?>

<?php if ($loadError !== ''): ?>
    <div class="tk-alert tk-alert--bad" role="alert"><i class="bi bi-exclamation-triangle-fill"></i><span><?= e($loadError) ?></span></div>
<?php endif; ?>

<div class="tk-toolbar">
    <nav class="tk-tabs" aria-label="Filter laporan">
        <a href="gangguan.php" class="<?= $tab === 'aktif' ? 'is-active' : '' ?>">Perlu ditangani <b><?= count($active) ?></b></a>
        <a href="gangguan.php?tab=selesai" class="<?= $tab === 'selesai' ? 'is-active' : '' ?>">Selesai <b><?= count($done) ?></b></a>
    </nav>
    <label class="tk-search">
        <i class="bi bi-search" aria-hidden="true"></i>
        <input type="search" placeholder="Cari tiket, pelanggan, gangguan..." data-filter="#tkComplaintList" aria-label="Cari laporan">
    </label>
</div>

<?php if ($list === []): ?>
    <section class="tk-card">
        <?php $tab === 'aktif'
            ? tk_empty('bi-emoji-smile', 'Tidak ada gangguan aktif', 'Laporan gangguan yang ditugaskan admin akan muncul di sini.')
            : tk_empty('bi-inbox', 'Belum ada laporan selesai', 'Laporan yang sudah Anda selesaikan akan tercatat di sini.'); ?>
    </section>
<?php else: ?>
    <div class="tk-list tk-list--grid" id="tkComplaintList">
        <?php foreach ($list as $k): ?>
            <?php
            $status = yesnetComplaintStatus((string) $k['k_status']);
            $tone = TK_COMPLAINT_TONE[$status] ?? 'muted';
            $category = YESNET_COMPLAINT_CATEGORIES[$k['k_category']] ?? ($k['k_category'] ?: 'Gangguan');
            $search = mb_strtolower(implode(' ', [$k['k_complaint_code'], $k['c_nama'], $k['k_subject'], $category]));
            $desc = trim((string) $k['k_description']);
            ?>
            <article class="tk-job tk-job--<?= e($tone) ?>" data-search="<?= e($search) ?>">
                <a href="gangguan_detail.php?id=<?= (int) $k['k_id'] ?>" class="tk-job__main">
                    <div class="tk-job__head">
                        <span class="tk-job__no"><?= e($k['k_complaint_code'] ?: '#' . (int) $k['k_id']) ?></span>
                        <?= tk_complaint_badge((string) $k['k_status']) ?>
                    </div>
                    <h3><?= e($k['k_subject'] ?: $category) ?></h3>
                    <p class="tk-job__addr"><i class="bi bi-person" aria-hidden="true"></i><?= e($k['c_nama'] ?: 'Pelanggan') ?></p>
                    <?php if ($desc !== ''): ?>
                        <p class="tk-job__desc"><?= e(mb_strimwidth($desc, 0, 140, '…')) ?></p>
                    <?php endif; ?>
                    <div class="tk-job__meta">
                        <span><i class="bi bi-tag" aria-hidden="true"></i><?= e($category) ?></span>
                        <span><i class="bi bi-clock" aria-hidden="true"></i><?= e(tk_date($k['k_created_at'], true)) ?></span>
                        <?php if ((int) $k['has_attachment'] === 1): ?><span><i class="bi bi-image" aria-hidden="true"></i>Ada foto</span><?php endif; ?>
                    </div>
                    <?php $prio = tk_priority_badge($k['k_priority']); if ($prio !== ''): ?><div class="tk-job__prio"><?= $prio ?></div><?php endif; ?>
                </a>
                <div class="tk-job__actions">
                    <?php $wa = tk_phone_wa($k['c_telephone']); ?>
                    <?php if (!empty($k['c_telephone'])): ?>
                        <a class="tk-icon-btn" href="tel:<?= e($k['c_telephone']) ?>" aria-label="Telepon pelanggan" title="Telepon"><i class="bi bi-telephone-fill"></i></a>
                    <?php endif; ?>
                    <?php if ($wa !== ''): ?>
                        <a class="tk-icon-btn tk-icon-btn--wa" href="https://wa.me/<?= e($wa) ?>" target="_blank" rel="noopener" aria-label="WhatsApp pelanggan" title="WhatsApp"><i class="bi bi-whatsapp"></i></a>
                    <?php endif; ?>
                    <span class="tk-job__spacer"></span>
                    <a href="gangguan_detail.php?id=<?= (int) $k['k_id'] ?>" class="tk-btn tk-btn--sm <?= $tab === 'aktif' ? 'tk-btn--primary' : 'tk-btn--ghost' ?>">
                        <?= $tab === 'aktif' ? '<i class="bi bi-pencil-square"></i> Tangani' : '<i class="bi bi-eye"></i> Lihat' ?>
                    </a>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
    <p class="tk-filter-empty" hidden>Tidak ada laporan yang cocok dengan pencarian.</p>
<?php endif; ?>

<?php tk_page_end(); ?>
