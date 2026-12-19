<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| YESNET - CUSTOMER : STATUS PEMASANGAN (pengalih)
|--------------------------------------------------------------------------
| File : customer/installation.php
|
| Menu "Status Pemasangan" / "Lihat Pemasangan" di portal pelanggan
| mengarah ke sini. Halaman ini hanya meneruskan pelanggan ke halaman
| yang sesuai status pesanannya (fungsi routing yang sama dengan login),
| misalnya halaman Status Order.
|
| Form pengajuan lama di file ini SUDAH DINONAKTIFKAN karena:
|   - menulis ke tabel `subscriptions` dan membaca tabel `packages`,
|     padahal sistem sekarang memakai `subscription` dan `paket_wifi`;
|   - membuat baris `instalasi` berstatus 'new' tanpa id_pengajuan,
|     yang tidak pernah muncul di admin maupun portal teknisi.
| Pengajuan pemasangan sekarang hanya lewat alur paket.php -> pembayaran.
|--------------------------------------------------------------------------
*/

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';

requireCustomerInstallation($conn);

$userId = (int) ($_SESSION['user_id'] ?? 0);
if ($userId <= 0) {
    header('Location: ../login.php');
    exit;
}

/* GET maupun POST: selalu teruskan ke halaman sesuai status pesanan. */
redirectCustomer($conn, $userId);
exit;