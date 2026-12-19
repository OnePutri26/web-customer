<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| YESNET ADMIN - SIDEBAR BERSAMA
|--------------------------------------------------------------------------
| File : admin/_sidebar.php
| Dipakai semua halaman admin agar menu selalu sama:
|
|     require_once __DIR__ . '/_sidebar.php';
|     adminRenderSidebar('dashboard');   // kunci menu yang aktif
|
| Menambah menu baru cukup di ADMIN_MENU di bawah.
|--------------------------------------------------------------------------
*/

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

const ADMIN_MENU = [
    // kunci          => [href, ikon, label]
    'dashboard'     => ['dashboard.php',                   'bi-grid-1x2-fill', 'Dashboard'],
    'customers'     => ['overview.php?section=customers',  'bi-people',        'Pelanggan'],
    'pemasangan'    => ['pemasangan.php',                  'bi-tools',         'Pemasangan & Aktivasi'],
    'invoices'      => ['overview.php?section=invoices',   'bi-receipt',       'Tagihan'],
    'payments'      => ['overview.php?section=payments',   'bi-credit-card',   'Pembayaran'],
    'packages'      => ['overview.php?section=packages',   'bi-box-seam',      'Paket Internet'],
    'complaints'    => ['complaints.php',                  'bi-headset',       'Pengaduan'],
    'coverage'      => ['coverage_requests.php',           'bi-geo-alt',       'Coverage'],
    'technicians'   => ['overview.php?section=technicians','bi-person-gear',   'Teknisi'],
    'perangkat'     => ['perangkat.php',                   'bi-router',        'Perangkat Pelanggan'],
    'network'       => ['overview.php?section=network',    'bi-diagram-3',     'Area Jaringan'],
    'notifications' => ['notifications.php',               'bi-bell',          'Notifikasi Layanan'],
];

function adminRenderSidebar(string $active): void
{
    $esc = static fn ($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
    $nama = (string) ($_SESSION['nama'] ?? '') ?: 'Administrator';
    $initial = strtoupper(substr($nama, 0, 1));
    ?>
    <aside class="admin-sidebar">
        <a class="brand" href="dashboard.php"><span class="brand-mark">Y</span><span>YESNET <small>OPERATIONS</small></span></a>
        <div class="nav-caption">MENU UTAMA</div>
        <nav class="admin-nav" aria-label="Navigasi admin">
            <?php foreach (ADMIN_MENU as $key => [$href, $icon, $label]): ?>
                <a href="<?= $esc($href) ?>"<?= $key === $active ? ' class="active" aria-current="page"' : '' ?>><i class="bi <?= $esc($icon) ?>"></i> <?= $esc($label) ?></a>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar-bottom">
            <div class="admin-profile">
                <span class="profile-avatar"><?= $esc($initial) ?></span>
                <span><strong><?= $esc($nama) ?></strong><small>Administrator</small></span>
            </div>
            <a class="logout-link" href="logout.php"><i class="bi bi-box-arrow-left"></i> Keluar</a>
        </div>
    </aside>
    <?php
}
