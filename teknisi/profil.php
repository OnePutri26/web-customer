<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| YESNET - PORTAL TEKNISI : PROFIL
|--------------------------------------------------------------------------
| File : teknisi/profil.php
| Isi  : data akun teknisi (hanya dibaca), status teknisi dari tabel
|        technicians (jika ada), statistik singkat, tombol keluar.
| Perubahan data akun tetap dilakukan oleh admin.
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/inc/init.php';
require_once __DIR__ . '/inc/layout.php';

$user = [];
$techStatus = '';
$stats = ['instalasi' => 0, 'gangguan' => 0, 'survei' => 0];

try {
    $userCols = tk_cols($conn, 'users');
    $want = array_values(array_intersect(['username', 'nama', 'email', 'telephone', 'role', 'created_at'], $userCols));
    if ($want !== []) {
        $stmt = $conn->prepare('SELECT `' . implode('`, `', $want) . '` FROM users WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $technicianId);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();
    }

    $techCols = tk_cols($conn, 'technicians');
    if (in_array('nama', $techCols, true) && in_array('status', $techCols, true)) {
        $stmt = $conn->prepare('SELECT status FROM technicians WHERE nama = ? LIMIT 1');
        $stmt->bind_param('s', $namaTeknisi);
        $stmt->execute();
        $stmt->bind_result($st);
        if ($stmt->fetch()) {
            $techStatus = (string) $st;
        }
        $stmt->close();
    }

    if (tk_table_exists($conn, 'instalasi')) {
        $stmt = $conn->prepare("SELECT COUNT(*) FROM instalasi WHERE teknisi = ? AND status = 'selesai'");
        $stmt->bind_param('s', $namaTeknisi);
        $stmt->execute();
        $stmt->bind_result($n);
        $stmt->fetch();
        $stats['instalasi'] = (int) $n;
        $stmt->close();
    }
    if (tk_table_exists($conn, 'complaint')) {
        $stmt = $conn->prepare("SELECT COUNT(*) FROM complaint WHERE assigned_user_id = ? AND status = 'resolved'");
        $stmt->bind_param('i', $technicianId);
        $stmt->execute();
        $stmt->bind_result($n);
        $stmt->fetch();
        $stats['gangguan'] = (int) $n;
        $stmt->close();
    }
    if (in_array('surveyed_by', tk_cols($conn, 'coverage_expansion_requests'), true)) {
        $stmt = $conn->prepare('SELECT COUNT(*) FROM coverage_expansion_requests WHERE surveyed_by = ?');
        $stmt->bind_param('i', $technicianId);
        $stmt->execute();
        $stmt->bind_result($n);
        $stmt->fetch();
        $stats['survei'] = (int) $n;
        $stmt->close();
    }
} catch (Throwable $e) {
    error_log('[TEKNISI] Profil: ' . $e->getMessage());
}

$statusTone = [
    'tersedia' => ['Tersedia', 'ok'],
    'bertugas' => ['Sedang bertugas', 'warn'],
    'cuti'     => ['Cuti', 'muted'],
    'nonaktif' => ['Nonaktif', 'bad'],
];

$counts = tk_menu_counts($conn, $technicianId, $namaTeknisi);

tk_page_start('Profil', 'profil', 'Informasi akun teknisi', $counts);
?>

<div class="tk-detail">
    <div class="tk-stack">
        <section class="tk-card tk-profile">
            <span class="tk-avatar tk-avatar--xl"><?= e(tk_initials($namaTeknisi)) ?></span>
            <h2><?= e($user['nama'] ?? $namaTeknisi) ?></h2>
            <p class="tk-muted">Teknisi lapangan YESNET</p>
            <?php if ($techStatus !== ''): ?>
                <?php [$lbl, $tn] = $statusTone[strtolower($techStatus)] ?? [ucfirst($techStatus), 'info']; ?>
                <?= tk_badge($lbl, $tn, 'bi-circle-fill') ?>
            <?php endif; ?>

            <div class="tk-profile__stats">
                <div><b><?= $stats['instalasi'] ?></b><span>Pemasangan</span></div>
                <div><b><?= $stats['gangguan'] ?></b><span>Gangguan selesai</span></div>
                <div><b><?= $stats['survei'] ?></b><span>Survei</span></div>
            </div>
        </section>
    </div>

    <div class="tk-stack">
        <section class="tk-card">
            <header class="tk-card__head"><h2><i class="bi bi-person-vcard"></i> Data akun</h2></header>
            <dl class="tk-dl">
                <div><dt>Nama</dt><dd><?= e($user['nama'] ?? $namaTeknisi) ?></dd></div>
                <?php if (!empty($user['username'])): ?><div><dt>Username</dt><dd><?= e($user['username']) ?></dd></div><?php endif; ?>
                <?php if (!empty($user['email'])): ?><div><dt>Email</dt><dd><?= e($user['email']) ?></dd></div><?php endif; ?>
                <?php if (!empty($user['telephone'])): ?><div><dt>Telepon</dt><dd><?= e($user['telephone']) ?></dd></div><?php endif; ?>
                <?php if (!empty($user['created_at'])): ?><div><dt>Terdaftar sejak</dt><dd><?= e(tk_date($user['created_at'])) ?></dd></div><?php endif; ?>
            </dl>
            <p class="tk-note tk-note--info"><i class="bi bi-info-circle"></i> Untuk mengubah data akun atau password, hubungi admin YESNET.</p>
        </section>

        <section class="tk-card">
            <header class="tk-card__head"><h2><i class="bi bi-gear"></i> Pengaturan</h2></header>
            <div class="tk-setting">
                <div>
                    <strong>Tema gelap</strong>
                    <small>Lebih nyaman di malam hari dan hemat baterai.</small>
                </div>
                <button type="button" class="tk-switch" data-theme-switch role="switch" aria-checked="false" aria-label="Tema gelap"><span></span></button>
            </div>
            <a href="../logout.php" class="tk-btn tk-btn--danger-ghost tk-btn--block"><i class="bi bi-box-arrow-right"></i> Keluar dari akun</a>
        </section>
    </div>
</div>

<?php tk_page_end(); ?>
