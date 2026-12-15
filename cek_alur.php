<?php
/*
 * cek_alur.php - HALAMAN CEK SEMENTARA (hapus setelah alur berjalan normal)
 * Buka SETELAH mengisi biodata, di browser yang sama.
 * Menunjukkan file mana di server yang belum versi terbaru dan apakah
 * session pelanggan sudah terbentuk. Tidak menampilkan password atau data rahasia.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex');

$root = __DIR__;
$rows = [];
$add = static function (string $label, bool $ok, string $note = '') use (&$rows): void {
    $rows[] = [$label, $ok, $note];
};
$has = static function (string $file, string $marker) use ($root): ?bool {
    $path = $root . '/' . $file;
    if (!is_file($path)) {
        return null;
    }
    return strpos((string) file_get_contents($path), $marker) !== false;
};

/* 1. Versi file */
$files = [
    'config/app.php'      => ['function flowUserId', 'berisi fungsi isFlowCustomer / flowUserId'],
    'biodata.php'         => ['flow_user_id', 'membuat akun & lanjut ke coverage'],
    'coverage.php'        => ['covFlowUserId', 'cek coverage tanpa login'],
    'coverage_hasil.php'  => ['isFlowCustomer', 'hasil coverage tanpa login'],
    'paket.php'           => ['murahmeriah', 'daftar paket (versi baru)'],
    'detail_paket.php'    => ['isFlowCustomer', 'detail paket tanpa login'],
    'verifikasi.php'      => ['isFlowCustomer', 'verifikasi + buat tagihan'],
    'pembayaran.php'      => ['isFlowCustomer', 'pembayaran tanpa login'],
    'inc/header.php'      => ['stepByScript', 'penanda langkah alur baru'],
    'register.php'        => ['biodata.php', 'meneruskan ke biodata.php'],
];
foreach ($files as $file => [$marker, $desc]) {
    $r = $has($file, $marker);
    $add(
        'File ' . $file,
        $r === true,
        $r === null ? 'FILE TIDAK ADA di ' . $root . '/' . $file : ($r ? 'versi terbaru (' . $desc . ')' : 'MASIH VERSI LAMA - timpa dengan file terbaru')
    );
}

/* 2. Session pelanggan (harus sudah isi biodata di browser ini) */
$flowUid = (int) ($_SESSION['flow_user_id'] ?? 0);
$loginUid = (int) ($_SESSION['user_id'] ?? 0);
$role = (string) ($_SESSION['role'] ?? '');
$add('Session biodata (flow_user_id)', $flowUid > 0 || ($loginUid > 0 && strtolower($role) === 'customer'),
    $flowUid > 0 ? 'terisi (user #' . $flowUid . ')' : ($loginUid > 0 ? 'login sebagai user #' . $loginUid . ' (role: ' . htmlspecialchars($role) . ')' : 'KOSONG - biodata belum tersimpan di browser ini'));
$add('Data coverage di session', true,
    !empty($_SESSION['flow']['alamat']) ? 'sudah cek coverage (tersedia: ' . (!empty($_SESSION['flow']['tersedia']) ? 'ya' : 'tidak') . ')' : 'belum cek coverage (normal jika baru isi biodata)');

/* 3. Helper & database */
try {
    foreach (['database.php', 'otp.php', 'cid.php'] as $cfg) {
        if (is_file($root . '/config/' . $cfg)) {
            require_once $root . '/config/' . $cfg;
        }
    }
    if (is_file($root . '/config/app.php')) {
        require_once $root . '/config/app.php';
    }
    $add('Fungsi isFlowCustomer()', function_exists('isFlowCustomer'), function_exists('isFlowCustomer') ? 'tersedia' : 'TIDAK ADA - config/app.php masih versi lama');
    $add('Helper akun (otp.php / cid.php)', function_exists('otp_required') && function_exists('yn_cid_issue'), 'dipakai biodata.php untuk membuat akun');

    if (isset($conn) && $conn instanceof mysqli) {
        $add('Koneksi database', true, 'terhubung');
        $uid = $flowUid > 0 ? $flowUid : $loginUid;
        if ($uid > 0) {
            $st = $conn->prepare('SELECT id, nama FROM customers WHERE user_id = ? LIMIT 1');
            $st->bind_param('i', $uid);
            $st->execute();
            $c = $st->get_result()->fetch_assoc();
            $st->close();
            $add('Data customer untuk user ini', (bool) $c, $c ? 'customer #' . (int) $c['id'] . ' (' . htmlspecialchars((string) $c['nama']) . ')' : 'TIDAK DITEMUKAN di tabel customers');
        }
    } else {
        $add('Koneksi database', false, 'variabel $conn tidak tersedia');
    }
} catch (Throwable $e) {
    $add('Pemeriksaan helper/database', false, 'Error: ' . htmlspecialchars($e->getMessage()));
}

$allOk = !in_array(false, array_column($rows, 1), true);
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Cek Alur YesNet</title>
<style>
body { font-family: system-ui, sans-serif; background: #f3f6fb; color: #0f1f3d; margin: 0; padding: 24px 14px; }
.box { max-width: 760px; margin: 0 auto; background: #fff; border: 1px solid #dbe4f3; border-radius: 16px; padding: 22px; }
h1 { font-size: 20px; margin: 0 0 6px; }
p { color: #5b6b8c; font-size: 14px; margin: 0 0 16px; }
table { width: 100%; border-collapse: collapse; font-size: 14px; }
td { padding: 10px 8px; border-top: 1px solid #e6ecf6; vertical-align: top; }
td:first-child { width: 28px; font-size: 16px; }
td:nth-child(2) { font-weight: 700; width: 38%; }
.bad td { background: #fff4f4; }
.sum { margin-top: 16px; padding: 12px 14px; border-radius: 12px; font-weight: 700; }
.sum.ok { background: #ecfdf3; color: #067647; }
.sum.no { background: #fef3f2; color: #b42318; }
</style>
</head>
<body>
<div class="box">
  <h1>Cek alur pendaftaran YesNet</h1>
  <p>Buka halaman ini setelah mengisi biodata, di browser yang sama. Kirim screenshot halaman ini jika ada tanda ❌. Hapus file <b>cek_alur.php</b> setelah selesai.</p>
  <table>
    <?php foreach ($rows as [$label, $ok, $note]): ?>
      <tr class="<?= $ok ? '' : 'bad' ?>">
        <td><?= $ok ? '✅' : '❌' ?></td>
        <td><?= htmlspecialchars($label) ?></td>
        <td><?= $note ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
  <div class="sum <?= $allOk ? 'ok' : 'no' ?>">
    <?= $allOk ? 'Semua beres. Buka coverage.php untuk lanjut cek coverage.' : 'Ada yang belum beres (lihat baris bertanda ❌).' ?>
  </div>
</div>
</body>
</html>