<?php

/*
|--------------------------------------------------------------------------
| CEK KONEKSI API BILLING (SEMENTARA) — HAPUS FILE INI SETELAH SELESAI
|--------------------------------------------------------------------------
| Taruh di folder root (sejajar biodata.php), lalu buka:
|   https://alamat-website/billing_cek.php?key=<YESNET_DIAGNOSTICS_KEY>
|
| Hanya MEMBACA data dari server billing (Login, Daftar Pelanggan,
| Daftar Siklus). Tidak ada data yang diubah. Token & password tidak
| ditampilkan.
*/

// --- Bagian awal: tampilkan masalah sebagai teks, bukan layar "HTTP ERROR 500" ---
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
ini_set('display_errors', '1');
error_reporting(E_ALL);

if (PHP_VERSION_ID < 80000) {
    exit('[GAGAL] Versi PHP server ' . PHP_VERSION . '. Script YesNet butuh PHP 8.0 atau lebih baru.' . "\n"
        . '        Ubah di cPanel → "Select PHP Version" / "MultiPHP Manager".' . "\n");
}

$guardFile = __DIR__ . '/app/helpers/diagnostics_guard.php';
if (!is_file($guardFile)) {
    exit("[GAGAL] File app/helpers/diagnostics_guard.php belum ada di server.\n"
        . "        Upload diagnostics_guard.php ke folder app/helpers/ (buat foldernya jika belum ada).\n");
}
require_once $guardFile;
yesnetRequireDiagnosticsAccess();

$ok = 0;
$fail = 0;
function line(bool $pass, string $label, string $detail = ''): void
{
    global $ok, $fail;
    $pass ? $ok++ : $fail++;
    echo ($pass ? '[OK]    ' : '[GAGAL] ') . $label . ($detail !== '' ? "\n          → {$detail}" : '') . "\n";
}

/** Samarkan nama: "Budi Santoso" → "Bu*** Sa***" */
function mask(string $s): string
{
    return implode(' ', array_map(
        static fn($w) => mb_substr($w, 0, 2) . (mb_strlen($w) > 2 ? '***' : ''),
        preg_split('/\s+/', trim($s)) ?: []
    ));
}

echo "=== CEK API BILLING YESNET ===\n\n";

/* ---------- 1. File & pengaturan ---------- */

$apiFile = __DIR__ . '/config/billing_api.php';
line(is_file($apiFile), 'config/billing_api.php ada');
if (!is_file($apiFile)) {
    exit("\nBerhenti: upload billing_api.php ke folder config/.\n");
}
require_once $apiFile;
line(function_exists('curl_init'), 'ekstensi cURL PHP aktif');

foreach (['YESNET_BILLING_URL', 'YESNET_BILLING_USERNAME', 'YESNET_BILLING_PASSWORD'] as $name) {
    try {
        $v = yn_billing_env($name);
        line(true, "{$name} terisi", $name === 'YESNET_BILLING_URL' ? $v : '');
    } catch (Throwable $e) {
        line(false, "{$name} terisi", 'Isi lewat environment server atau config/billing_api_secret.php');
    }
}
if ($fail > 0) {
    exit("\n=== Hasil: {$ok} OK, {$fail} GAGAL — lengkapi pengaturan dulu ===\n");
}

try {
    $url = yn_billing_env('YESNET_BILLING_URL');
    line(!preg_match('#/api/?$#i', $url), 'YESNET_BILLING_URL tanpa akhiran /api',
        preg_match('#/api/?$#i', $url) ? 'Hapus "/api" di akhir; script menambahkannya sendiri.' : '');
    $dir = dirname(yn_billing_cache_file('x'));
    line(is_writable($dir), 'folder cache token bisa ditulis', $dir);
} catch (Throwable $e) {
    line(false, 'folder cache token', $e->getMessage());
}

/* ---------- 2. Login (dokumen bagian 1) ---------- */

echo "\n--- 1. Login ---\n";
try {
    $token = yn_billing_token(true);
    $parts = explode('.', $token);
    line(count($parts) === 3, 'login berhasil, token JWT diterima', 'panjang token ' . strlen($token) . ' karakter');
    $payload = count($parts) === 3 ? json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true) : null;
    if (!empty($payload['exp'])) {
        $hours = round(((int) $payload['exp'] - time()) / 3600, 1);
        echo "[INFO]  token berlaku ±{$hours} jam lagi\n";
    }
} catch (Throwable $e) {
    line(false, 'login', $e->getMessage());
    exit("\n=== Hasil: {$ok} OK, {$fail} GAGAL — periksa URL, username, password ===\n");
}

/* ---------- 3. Daftar Siklus (dokumen bagian 3) ---------- */

echo "\n--- 2. Daftar Siklus ---\n";
try {
    @unlink(yn_billing_cache_file('cycles.json'));
    $cycles = yn_billing_cycles();
    line($cycles !== [], 'daftar siklus diterima', count($cycles) . ' siklus');
    foreach ($cycles as $id => $c) {
        echo "        {$id}  " . ($c['label'] ?? '-') . '  (' . ($c['notes'] ?? '-') . ")\n";
    }
} catch (Throwable $e) {
    line(false, 'daftar siklus', $e->getMessage());
}

/* ---------- 4. Daftar Pelanggan (dokumen bagian 2) ---------- */

echo "\n--- 3. Daftar Pelanggan ---\n";
try {
    $list = yn_billing_customers(null, 1);
    $meta = $list['meta'];
    line(true, 'daftar pelanggan diterima',
        'total ' . ($meta['total'] ?? '?') . ' pelanggan, ' . ($meta['last_page'] ?? '?') . ' halaman');
    echo "[INFO]  contoh ref_no di billing (5 pertama):\n";
    foreach (array_slice($list['data'], 0, 5) as $c) {
        echo '        ' . str_pad((string) ($c['ref_no'] ?? '-'), 20) . mask((string) ($c['name'] ?? '')) . "\n";
    }
    $first = $list['data'][0] ?? [];
    $need = ['ref_no', 'name', 'item_name', 'is_internet_active', 'cycle', 'cycle_name', 'is_deactive'];
    $missing = array_diff($need, array_keys($first));
    line($first === [] || $missing === [], 'field yang dipakai halaman Tagihan tersedia',
        $missing ? 'tidak ada: ' . implode(', ', $missing) : '');
} catch (Throwable $e) {
    line(false, 'daftar pelanggan', $e->getMessage());
}

/* ---------- 5. Cocokkan CID YesNet dengan ref_no billing ---------- */

echo "\n--- 4. CID YesNet = ref_no di billing? ---\n";
$dbFile = __DIR__ . '/config/database.php';
try {
    if (is_file($dbFile)) {
        require_once $dbFile;
    }
} catch (Throwable $e) {
    echo "[INFO]  koneksi database YesNet gagal: " . $e->getMessage() . "\n";
}
if (isset($conn) && $conn instanceof mysqli) {
    try {
        $res = $conn->query("SELECT cid FROM customers WHERE cid IS NOT NULL AND cid <> '' ORDER BY id DESC LIMIT 5");
        $cids = $res ? array_column($res->fetch_all(MYSQLI_ASSOC), 'cid') : [];
        if (!$cids) {
            echo "[INFO]  belum ada pelanggan YesNet yang punya CID\n";
        }
        $found = 0;
        foreach ($cids as $cid) {
            $row = yn_billing_find_by_ref((string) $cid);
            echo '        ' . str_pad((string) $cid, 20) . ($row ? 'DITEMUKAN di billing' : 'tidak ditemukan') . "\n";
            $found += $row ? 1 : 0;
        }
        if ($cids) {
            line($found > 0, 'minimal satu CID YesNet ditemukan sebagai ref_no di billing',
                $found > 0 ? '' : 'ref_no di billing belum diisi dengan CID YesNet');
        }
    } catch (Throwable $e) {
        line(false, 'cek CID', $e->getMessage());
    }
} else {
    echo "[INFO]  database YesNet tidak terbaca, langkah ini dilewati\n";
}

echo "\n=== Hasil: {$ok} OK, {$fail} GAGAL ===\n";
echo "Kirim seluruh teks halaman ini ke Claude, lalu HAPUS file billing_cek.php dari server.\n";