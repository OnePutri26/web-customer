<?php

/*
|--------------------------------------------------------------------------
| CEK SISTEM CID (SEMENTARA) — HAPUS FILE INI SETELAH SELESAI
|--------------------------------------------------------------------------
| Taruh di folder root (sejajar register.php), lalu buka:
|   https://alamat-website/cid_cek.php?key=<YESNET_DIAGNOSTICS_KEY>
|
| Semua uji tulis dilakukan di dalam transaksi yang selalu di-ROLLBACK,
| jadi tidak ada data yang tersimpan.
*/

// Kunci lama 'yesnet-cek' sudah publik di repository; kini memakai
// YESNET_DIAGNOSTICS_KEY dari environment server (app/helpers/diagnostics_guard.php).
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
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$ok = 0;
$fail = 0;
function line(bool $pass, string $label, string $detail = ''): void
{
    global $ok, $fail;
    $pass ? $ok++ : $fail++;
    echo ($pass ? '[OK]    ' : '[GAGAL] ') . $label . ($detail !== '' ? "\n          → {$detail}" : '') . "\n";
}

echo "=== CEK SISTEM CID YESNET ===\n\n";

/* ---------- 1. File ---------- */

$cidFile = __DIR__ . '/config/cid.php';
line(is_file($cidFile), 'config/cid.php ada', is_file($cidFile) ? '' : 'Upload cid.php ke folder config/');
if (!is_file($cidFile)) {
    exit("\nBerhenti: config/cid.php belum ada.\n");
}

require_once __DIR__ . '/config/database.php';
require_once $cidFile;

$isNewVersion = defined('YN_CID_DEFAULT_CATEGORY') && function_exists('yn_cid_category');
line($isNewVersion, 'config/cid.php versi terbaru (kode kategori + 4 + 9 digit)',
    $isNewVersion ? '' : 'Masih versi lama. Ganti dengan cid.php terbaru.');

if (!isset($conn) || !($conn instanceof mysqli)) {
    exit("\n[GAGAL] Koneksi database (\$conn) tidak ditemukan.\n");
}
$conn->set_charset('utf8mb4');
$db = $conn->query('SELECT DATABASE()')->fetch_row()[0];
echo "        database aktif: {$db}\n\n";

/* ---------- 2. Struktur tabel ---------- */

function columns(mysqli $conn, string $table): array
{
    $stmt = $conn->prepare('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
                            FROM information_schema.COLUMNS
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $out = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $out[$r['COLUMN_NAME']] = $r;
    }
    $stmt->close();
    return $out;
}

$seqCols = columns($conn, 'cid_sequence');
$regCols = columns($conn, 'cid_registry');
$catCols = columns($conn, 'cid_categories');
$cusCols = columns($conn, 'customers');

line($seqCols !== [], 'tabel cid_sequence ada');
line($regCols !== [], 'tabel cid_registry ada');
line(isset($regCols['number']), 'cid_registry punya kolom number',
    isset($regCols['number']) ? '' : 'Jalankan SQL perbaikan "kolom number" (lihat pesan Claude).');
if (isset($regCols['cid'])) {
    $len = (int) preg_replace('/\D/', '', $regCols['cid']['COLUMN_TYPE']);
    line($len >= 15, 'cid_registry.cid cukup panjang', $regCols['cid']['COLUMN_TYPE'] . ($len < 15 ? ' → ubah ke VARCHAR(50)' : ''));
}
line(isset($catCols['kode_kategori']), 'tabel cid_categories ada');
line(isset($cusCols['cid']), 'customers.cid ada');
line(isset($cusCols['cid_category_id']), 'customers.cid_category_id ada');

foreach (['cid_sequence', 'cid_registry', 'customers', 'cid_categories'] as $t) {
    $eng = $conn->query("SELECT ENGINE FROM information_schema.TABLES
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$t}'")->fetch_row()[0] ?? '-';
    line(strcasecmp((string) $eng, 'InnoDB') === 0, "engine {$t} = InnoDB", (string) $eng);
}

$seq = $seqCols ? $conn->query('SELECT last_number FROM cid_sequence WHERE id = 1')->fetch_row() : null;
line((bool) $seq, 'cid_sequence berisi baris id = 1', $seq ? 'last_number = ' . $seq[0] : 'Jalankan: INSERT IGNORE INTO cid_sequence (id, last_number) VALUES (1, 100);');

$yh = $catCols ? $conn->query("SELECT id, kode_kategori FROM cid_categories WHERE kode_kategori = 'YH'")->fetch_row() : null;
line((bool) $yh, 'kategori bawaan YH ada', $yh ? 'id = ' . $yh[0] : '');

$trg = $conn->query("SHOW TRIGGERS WHERE `Table` = 'customers'")->fetch_all(MYSQLI_ASSOC);
echo '[INFO]  trigger di customers: ' . ($trg ? implode(', ', array_column($trg, 'Trigger')) : 'tidak ada') . "\n";

$fk = $conn->query("SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME
                    FROM information_schema.KEY_COLUMN_USAGE
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers'
                      AND REFERENCED_TABLE_NAME IS NOT NULL")->fetch_all(MYSQLI_ASSOC);
foreach ($fk as $f) {
    echo "[INFO]  foreign key customers.{$f['COLUMN_NAME']} → {$f['REFERENCED_TABLE_NAME']}\n";
}

/* ---------- 3. Simulasi registrasi (di-rollback) ---------- */

echo "\n--- Simulasi registrasi (tidak disimpan) ---\n";

if (!$isNewVersion) {
    echo "Dilewati: perbarui config/cid.php dulu.\n";
} else {
    $conn->begin_transaction();
    try {
        $suffix = bin2hex(random_bytes(3));
        $username = 'cek_cid_' . $suffix;
        $email = $username . '@example.invalid';
        $phone = '0899' . random_int(10000000, 99999999);
        $pass = password_hash('x', PASSWORD_DEFAULT);
        $role = 'customer';
        $status = 0;

        $s = $conn->prepare('INSERT INTO users (username, nama, email, telephone, password, role, status) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $s->bind_param('ssssssi', $username, $username, $email, $phone, $pass, $role, $status);
        $s->execute();
        $userId = (int) $conn->insert_id;
        $s->close();
        line($userId > 0, 'INSERT users');

        $nik = '99' . random_int(10000000, 99999999) . random_int(100000, 999999);
        $alamat = 'Alamat uji cek CID';
        $sl = 'belum_berlangganan';
        $s = $conn->prepare('INSERT INTO customers (user_id, paket_id, nama, telephone, email, nik, alamat, status_langganan) VALUES (?, NULL, ?, ?, ?, ?, ?, ?)');
        $s->bind_param('issssss', $userId, $username, $phone, $email, $nik, $alamat, $sl);
        $s->execute();
        $customerId = (int) $conn->insert_id;
        $s->close();
        line($customerId > 0, 'INSERT customers');

        $cid = yn_cid_issue($conn, $customerId, 'cek');
        line(yn_cid_is_valid($cid), 'yn_cid_issue() membuat CID', $cid);

    } catch (Throwable $ex) {
        line(false, 'simulasi berhenti karena error',
            $ex->getMessage() . ' (' . basename($ex->getFile()) . ':' . $ex->getLine() . ')');
    } finally {
        $conn->rollback();
        echo "[INFO]  simulasi di-rollback, tidak ada data tersimpan\n";
    }
}

echo "\n=== Hasil: {$ok} OK, {$fail} GAGAL ===\n";
echo "Kirim seluruh teks halaman ini ke Claude, lalu HAPUS file cid_cek.php dari server.\n";