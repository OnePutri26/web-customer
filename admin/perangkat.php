<?php
declare(strict_types=1);

// Halaman admin: daftarkan MAC address router/ONT pelanggan.
// Memakai sesi & pengecekan login admin yang sama dengan halaman admin lain.

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/_sidebar.php';
require_once __DIR__ . '/../config/database.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function h($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

$csrf = adminCsrfToken();
$pesan = '';
$error = '';

$customers = [];
$result = $conn->query("SELECT * FROM customers ORDER BY id");
while ($row = $result->fetch_assoc()) {
    $customers[(int) $row['id']] = $row['nama'] ?? $row['name'] ?? 'Customer';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!adminVerifyCsrf($_POST['csrf'] ?? null)) {
        http_response_code(403);
        exit('Sesi formulir tidak valid, muat ulang halaman.');
    }

    if (($_POST['aksi'] ?? '') === 'hapus') {
        $id = (int) ($_POST['id'] ?? 0);
        $stmt = $conn->prepare("DELETE FROM perangkat WHERE id = ?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $pesan = 'Perangkat dihapus.';
    } else {
        $customerId = (int) ($_POST['customer_id'] ?? 0);
        $nama = trim((string) ($_POST['nama'] ?? '')) ?: 'Router';
        // Menerima AA:BB:CC:DD:EE:FF, AA-BB-CC-DD-EE-FF, atau AABBCCDDEEFF
        $hex = strtoupper(preg_replace('/[\s:.\-]/', '', (string) ($_POST['mac'] ?? '')));

        if (!isset($customers[$customerId])) {
            $error = 'Pilih pelanggan dulu.';
        } elseif (!preg_match('/^[0-9A-F]{12}$/', $hex)) {
            $error = 'MAC address tidak valid. Contoh: AA:BB:CC:DD:EE:FF';
        } elseif (strlen($nama) > 100) {
            $error = 'Nama perangkat terlalu panjang.';
        } else {
            $mac = implode(':', str_split($hex, 2));
            try {
                $stmt = $conn->prepare("INSERT INTO perangkat (customer_id, nama, mac) VALUES (?, ?, ?)");
                $stmt->bind_param('iss', $customerId, $nama, $mac);
                $stmt->execute();
                $pesan = "MAC {$mac} berhasil disimpan.";
            } catch (mysqli_sql_exception $e) {
                if ((int) $e->getCode() !== 1062) {
                    throw $e;
                }
                $error = "MAC {$mac} sudah terdaftar.";
            }
        }
    }
}

$monitor = $conn->query("
    SELECT last_report, jumlah_mac,
           COALESCE(last_report >= NOW() - INTERVAL 3 MINUTE, 0) AS aktif
    FROM monitor_status WHERE id = 1
")->fetch_assoc();
$monitorAktif = !empty($monitor['aktif']);

$perangkat = $conn->query("
    SELECT *, COALESCE(last_seen >= NOW() - INTERVAL 3 MINUTE, 0) AS online
    FROM perangkat ORDER BY id DESC
");
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Perangkat Pelanggan - YESNET</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="assets/admin.css" rel="stylesheet">
</head>
<body>
<div class="admin-shell">
    <?php adminRenderSidebar('perangkat'); ?>
    <main class="admin-main">
        <header class="topbar">
            <button class="sidebar-toggle" type="button" aria-label="Buka navigasi" aria-expanded="false"><i class="bi bi-list"></i></button>
            <div><span class="eyebrow">MONITORING</span><h1>Perangkat Pelanggan</h1></div>
        </header>
        <section class="page-content">

    <div class="alert <?= $monitorAktif ? 'alert-success' : 'alert-warning'; ?>">
        <?php if ($monitorAktif): ?>
            MikroTik terhubung. Laporan terakhir berisi <?= (int) $monitor['jumlah_mac']; ?> MAC aktif.
        <?php else: ?>
            MikroTik belum mengirim laporan dalam 3 menit terakhir.
            Laporan terakhir: <?= h($monitor['last_report'] ?? 'belum pernah'); ?>.
        <?php endif; ?>
    </div>

    <?php if ($pesan): ?><div class="alert alert-success"><?= h($pesan); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?= h($error); ?></div><?php endif; ?>

    <form method="post" class="card card-body mb-4">
        <input type="hidden" name="csrf" value="<?= h($csrf); ?>">
        <div class="row g-3 align-items-end">
            <div class="col-md-4">
                <label class="form-label" for="customer_id">Pelanggan</label>
                <select class="form-select" id="customer_id" name="customer_id" required>
                    <option value="">Pilih pelanggan</option>
                    <?php foreach ($customers as $id => $namaCustomer): ?>
                        <option value="<?= $id; ?>">#<?= $id; ?> <?= h($namaCustomer); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="nama">Nama perangkat</label>
                <input class="form-control" id="nama" name="nama" value="Router" maxlength="100">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="mac">MAC address (WAN)</label>
                <input class="form-control" id="mac" name="mac" placeholder="AA:BB:CC:DD:EE:FF" required>
            </div>
            <div class="col-md-2"><button class="btn btn-primary w-100">Simpan</button></div>
        </div>
    </form>

    <div class="table-responsive">
    <table class="table bg-white align-middle">
        <thead><tr><th>Pelanggan</th><th>Perangkat</th><th>MAC</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php while ($p = $perangkat->fetch_assoc()): ?>
            <tr>
                <td>#<?= (int) $p['customer_id']; ?> <?= h($customers[(int) $p['customer_id']] ?? '-'); ?></td>
                <td><?= h($p['nama']); ?></td>
                <td><code><?= h($p['mac']); ?></code></td>
                <td>
                    <?php if (!$monitorAktif): ?><span class="badge bg-secondary">BELUM DIKETAHUI</span>
                    <?php elseif ($p['online']): ?><span class="badge bg-success">ONLINE</span>
                    <?php else: ?><span class="badge bg-danger">OFFLINE</span><?php endif; ?>
                </td>
                <td class="text-end">
                    <form method="post" onsubmit="return confirm('Hapus perangkat ini?')">
                        <input type="hidden" name="csrf" value="<?= h($csrf); ?>">
                        <input type="hidden" name="aksi" value="hapus">
                        <input type="hidden" name="id" value="<?= (int) $p['id']; ?>">
                        <button class="btn btn-sm btn-outline-danger">Hapus</button>
                    </form>
                </td>
            </tr>
        <?php endwhile; ?>
        </tbody>
    </table>
    </div>
        </section>
    </main>
</div>
<script src="assets/admin.js"></script>
</body>
</html>
