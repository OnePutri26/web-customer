<?php

session_start();

require_once "../config/auth.php";

requireLogin();

require_once "../config/database.php";

require_once "../config/cid.php";

/* Koneksi ke API billing (opsional). Kalau file atau environment-nya belum
   ada, halaman tetap jalan tanpa data siklus dari billing. */
$billingApiFile = __DIR__ . '/../config/billing_api.php';
if (is_file($billingApiFile)) {
    require_once $billingApiFile;
}

/*
 * Perhitungan billing (harga paket, pembagian biaya tambahan, nominal yang
 * ditagihkan, dan status yang boleh dibayar) ada di config/billing_split.php.
 * File yang sama dipakai pembayaran.php, jadi nominal di halaman ini selalu
 * sama dengan yang dibayar.
 */
require_once __DIR__ . '/../config/billing_split.php';

requireRole('customer');

date_default_timezone_set('Asia/Jakarta');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

const EXTERNAL_PAYMENT_URL = 'https://www.sinaralamabadi.com/tagihan';

/*
|--------------------------------------------------------------------------
| HELPER
|--------------------------------------------------------------------------
*/

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function rupiah($value): string
{
    return 'Rp ' . number_format((float) $value, 0, ',', '.');
}

function formatTanggal($tanggal): string
{
    if (!$tanggal || $tanggal === '-') {
        return '-';
    }

    $time = strtotime((string) $tanggal);

    // Jangan di-escape di sini: pemanggil sudah memakai e(formatTanggal(...)).
    return $time ? date('d M Y', $time) : (string) $tanggal;
}

function tableExists(mysqli $conn, string $table): bool
{
    $table = $conn->real_escape_string($table);
    $result = $conn->query("SHOW TABLES LIKE '{$table}'");

    return $result && $result->num_rows > 0;
}

function columnExists(mysqli $conn, string $table, string $column): bool
{
    $table = $conn->real_escape_string($table);
    $column = $conn->real_escape_string($column);
    $result = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");

    return $result && $result->num_rows > 0;
}

/**
 * Mengembalikan nama kolom pertama yang tersedia dari daftar kandidat.
 */
function firstColumn(mysqli $conn, string $table, array $candidates): ?string
{
    foreach ($candidates as $candidate) {
        if (columnExists($conn, $table, $candidate)) {
            return $candidate;
        }
    }

    return null;
}

/**
 * Mengambil seluruh hasil prepared statement.
 * Mendukung hosting dengan maupun tanpa mysqlnd.
 */
function statementFetchAll(mysqli_stmt $stmt): array
{
    if (method_exists($stmt, 'get_result')) {
        $result = $stmt->get_result();

        if ($result instanceof mysqli_result) {
            return $result->fetch_all(MYSQLI_ASSOC);
        }
    }

    $metadata = $stmt->result_metadata();

    if (!$metadata) {
        return [];
    }

    $row = [];
    $bind = [];

    foreach ($metadata->fetch_fields() as $field) {
        $row[$field->name] = null;
        $bind[] = &$row[$field->name];
    }

    call_user_func_array([$stmt, 'bind_result'], $bind);

    $rows = [];

    while ($stmt->fetch()) {
        $copy = [];

        foreach ($row as $key => $value) {
            $copy[$key] = $value;
        }

        $rows[] = $copy;
    }

    $metadata->free();

    return $rows;
}

function normalizeSubscriptionStatus($status): string
{
    $status = strtolower(trim((string) $status));

    if (in_array($status, ['active', 'aktif'], true)) {
        return 'active';
    }

    if (in_array($status, ['pending', 'proses', 'menunggu_pemasangan', 'menunggu pemasangan'], true)) {
        return 'pending';
    }

    if (in_array($status, ['suspended', 'ditangguhkan'], true)) {
        return 'suspended';
    }

    if (in_array($status, ['terminated', 'berakhir', 'nonaktif'], true)) {
        return 'terminated';
    }

    return 'belum_berlangganan';
}

/**
 * Menyeragamkan status tagihan/pembayaran: paid, pending, unpaid, overdue, expired, failed, unknown.
 */
function normalizeBillStatus($status): string
{
    $status = strtolower(trim((string) $status));

    if (in_array($status, ['paid', 'lunas', 'success', 'berhasil', 'settlement', 'capture'], true)) {
        return 'paid';
    }

    if (in_array($status, ['pending', 'menunggu', 'menunggu pembayaran', 'waiting'], true)) {
        return 'pending';
    }

    if (in_array($status, ['unpaid', 'belum bayar', 'belum dibayar'], true)) {
        return 'unpaid';
    }

    if (in_array($status, ['overdue', 'terlambat', 'jatuh tempo'], true)) {
        return 'overdue';
    }

    if (in_array($status, ['expired', 'kedaluwarsa', 'kadaluarsa'], true)) {
        return 'expired';
    }

    if (in_array($status, ['failed', 'gagal', 'cancel', 'canceled', 'cancelled', 'dibatalkan'], true)) {
        return 'failed';
    }

    return 'unknown';
}

/**
 * Ambil CID pelanggan dari customers.cid (dibuat oleh config/cid.php).
 * Hanya CID dengan format resmi (kode kategori + 4 + 9 digit) yang dipakai;
 * nilai lain dianggap belum ada, supaya pelanggan tidak memasukkan CID salah
 * di halaman pembayaran.
 */
function resolveCustomerCid(array $customer): string
{
    $cid = yn_cid_normalize($customer['cid'] ?? '');

    return yn_cid_is_valid($cid) ? $cid : '';
}

/**
 * Nama kategori CID. Sumber utama: tabel cid_categories (kategori baru dari
 * admin otomatis ikut). Daftar di bawah hanya cadangan bila tabel/kolom
 * namanya tidak ada.
 */
function billingCustomerCidCategory(mysqli $conn, string $cid, ?int $categoryId = null): string
{
    if ($cid === '') {
        return 'Belum tersedia';
    }

    $code = yn_cid_category_code($cid);

    if (tableExists($conn, 'cid_categories')) {
        $nameColumn = firstColumn($conn, 'cid_categories', ['nama_kategori', 'nama', 'name', 'label', 'keterangan']);

        if ($nameColumn !== null) {
            try {
                if ($categoryId !== null && $categoryId > 0) {
                    $stmt = $conn->prepare("SELECT `{$nameColumn}` AS nama FROM cid_categories WHERE id = ? LIMIT 1");
                    $stmt->bind_param('i', $categoryId);
                } else {
                    $stmt = $conn->prepare("SELECT `{$nameColumn}` AS nama FROM cid_categories WHERE kode_kategori = ? ORDER BY id LIMIT 1");
                    $stmt->bind_param('s', $code);
                }
                $stmt->execute();
                $rows = statementFetchAll($stmt);
                $stmt->close();

                $name = trim((string) ($rows[0]['nama'] ?? ''));
                if ($name !== '') {
                    return $name;
                }
            } catch (Throwable $e) {
                error_log('Billing YESNET cid category lookup failed: ' . $e->getMessage());
            }
        }
    }

    $categories = [
        'TAS10' => 'Yeshome Tas 10',
        'TAS8' => 'Yeshome Tas 8',
        'YHJ' => 'Yeshome Jakarta',
        'YHS' => 'Yeshome Surabaya',
        'CMP' => 'Yeshome Cempaka',
        'SDA' => 'Yeshome Sidoarjo',
        'KTP' => 'Yeshome Ketapang',
        'KL' => 'Yeshome Klender',
        'DP' => 'Yeshome Depok',
        'CG' => 'City Garden',
        'MP' => 'Metropolis',
        'S8' => 'Satu 8',
        'TN' => 'The Nest',
        'YC' => 'YesCorp',
        'YH' => 'YesHome',
        'YP' => 'Yesplus',
    ];

    // Cocokkan kode secara utuh, bukan awalan teks. Dengan awalan, CID
    // berkode "YHX" akan salah terbaca sebagai "YH".
    return $categories[$code] ?? 'Tidak dikenal';
}

function billingPeriodLabel(array $bill): string
{
    $period = trim((string) ($bill['periode'] ?? ''));
    if ($period !== '') {
        return $period;
    }

    $month = trim((string) ($bill['periode_bulan'] ?? ''));
    $year = trim((string) ($bill['periode_tahun'] ?? ''));
    $months = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    if (ctype_digit($month) && isset($months[(int) $month])) {
        $month = $months[(int) $month];
    }

    $parts = array_filter([$month, $year], static fn(string $part): bool => $part !== '');

    return $parts ? implode(' ', $parts) : '-';
}

$billStatusMeta = [
    'paid'    => ['Lunas', 'paid', 'bi-check-circle-fill'],
    'pending' => ['Menunggu Pembayaran', 'pending', 'bi-hourglass-split'],
    'unpaid'  => ['Belum Dibayar', 'unpaid', 'bi-exclamation-circle-fill'],
    'overdue' => ['Terlambat', 'overdue', 'bi-exclamation-triangle-fill'],
    'expired' => ['Kedaluwarsa', 'overdue', 'bi-x-circle-fill'],
    'failed'  => ['Gagal', 'overdue', 'bi-x-circle-fill'],
    'unknown' => ['Tidak diketahui', 'pending', 'bi-question-circle-fill'],
];


/*
|--------------------------------------------------------------------------
| CEK LOGIN
|--------------------------------------------------------------------------
*/

$userId = (int) ($_SESSION['user_id'] ?? 0);

if ($userId <= 0) {
    header("Location: ../login.php");
    exit;
}


/*
|--------------------------------------------------------------------------
| DEFAULT DATA
|--------------------------------------------------------------------------
*/

$customer = null;
$customerId = 0;

$nama = $_SESSION['nama'] ?? $_SESSION['username'] ?? 'Customer';
$email = $_SESSION['email'] ?? '';
$telephone = '';
$alamat = '';
$kodePelanggan = '';
$cid = '';
$cidCategory = 'Belum tersedia';

$statusLangganan = 'belum_berlangganan';

$paketNama = 'Belum Memilih Paket';
$paketSpeedLabel = '-';
$paketHarga = 0;

$totalGangguan = 0;
$unreadNotifications = 0;

$tagihan = null;
$tagihanTableAvailable = false;

$jumlahTagihan = 0;
$billSplit = billingCharges(0);
$billDue = 0;
$jatuhTempo = null;
$periodeTagihan = '-';
$nomorTagihan = '-';
$statusTagihan = 'unpaid';
$sisaHari = null;

$payments = [];
$paymentTableAvailable = false;
$totalDibayar = null;
$totalTransaksi = 0;


/*
|--------------------------------------------------------------------------
| CEK TABEL CUSTOMER
|--------------------------------------------------------------------------
*/

if (!tableExists($conn, 'customers')) {
    die("Tabel customers tidak ditemukan.");
}

if (!columnExists($conn, 'customers', 'user_id')) {
    error_log("Billing YESNET: kolom customers.user_id tidak ditemukan.");
    http_response_code(500);
    die("Struktur tabel customers belum sesuai. Kolom user_id tidak ditemukan.");
}


/*
|--------------------------------------------------------------------------
| AMBIL CUSTOMER + PAKET
|--------------------------------------------------------------------------
*/

$paketColumns = [
    'nama_paket' => 'nama_paket',
    'speed_mbps' => 'speed_mbps',
    'harga'      => 'harga_paket',
];

$selectPaket = [];
$joinPaket = "";

$paketTableAvailable =
    tableExists($conn, 'paket_wifi') &&
    columnExists($conn, 'paket_wifi', 'id') &&
    columnExists($conn, 'customers', 'paket_id');

if ($paketTableAvailable) {
    $joinPaket = "LEFT JOIN paket_wifi p ON p.id = c.paket_id";
}

foreach ($paketColumns as $column => $alias) {
    if ($paketTableAvailable && columnExists($conn, 'paket_wifi', $column)) {
        $selectPaket[] = "p.`{$column}` AS `{$alias}`";
    } else {
        $selectPaket[] = "NULL AS `{$alias}`";
    }
}

$sqlCustomer = "
    SELECT
        c.*,
        " . implode(",\n        ", $selectPaket) . "
    FROM customers c
    {$joinPaket}
    WHERE c.user_id = ?
    LIMIT 1
";

try {
    $stmt = $conn->prepare($sqlCustomer);
    $stmt->bind_param("i", $userId);
    $stmt->execute();

    $customerRows = statementFetchAll($stmt);
    $stmt->close();

    if (empty($customerRows)) {
        http_response_code(404);
        die("Data customer tidak ditemukan untuk akun ini.");
    }

    $customer = $customerRows[0];
} catch (Throwable $e) {
    error_log(
        "Billing YESNET customer query error: " . $e->getMessage() .
        " | file: " . $e->getFile() . " | line: " . $e->getLine()
    );

    http_response_code(500);
    die("Data tagihan gagal dimuat. Periksa struktur tabel customers dan paket_wifi atau error log hosting.");
}

$customerId = (int) ($customer['id'] ?? 0);

$nama = trim((string) (
    $customer['nama']
    ?? $customer['name']
    ?? $_SESSION['nama']
    ?? $_SESSION['username']
    ?? 'Customer'
));

if ($nama === '') {
    $nama = 'Customer';
}

$email = $customer['email'] ?? $_SESSION['email'] ?? '';
$telephone = $customer['telephone'] ?? $customer['no_hp'] ?? $customer['phone'] ?? '';
$alamat = $customer['alamat'] ?? $customer['address'] ?? '';
$kodePelanggan = $customer['kode_pelanggan'] ?? '';

/* CID pelanggan untuk identitas dan kategori tempat. */
$cid = resolveCustomerCid($customer);
$cidCategory = billingCustomerCidCategory(
    $conn,
    $cid,
    isset($customer['cid_category_id']) ? (int) $customer['cid_category_id'] : null
);

/*
 * Data dari sistem billing (sesuai dokumentasi API): siklus tagihan dan
 * status internet. Dicocokkan lewat ref_no di billing = CID YesNet.
 * Hasil disimpan 10 menit per CID, supaya halaman tidak memanggil API
 * setiap kali dibuka. Kalau API gagal, halaman tetap tampil.
 */
$billingRemote = null;

if ($cid !== '' && function_exists('yn_billing_find_by_ref')) {
    try {
        $cacheFile = yn_billing_cache_file('cust_' . $cid . '.json');
        $cached = is_file($cacheFile) && filemtime($cacheFile) > time() - 600
            ? json_decode((string) file_get_contents($cacheFile), true)
            : null;

        if (is_array($cached)) {
            $billingRemote = $cached['data'] ?? null;
        } else {
            try {
                $found = yn_billing_find_by_ref($cid);
                $billingRemote = $found ? yn_billing_summary($found) : null;
            } catch (Throwable $e) {
                error_log('Billing YESNET API: ' . $e->getMessage());
                $billingRemote = null;
            }
            file_put_contents($cacheFile, json_encode(['data' => $billingRemote]), LOCK_EX);
        }
    } catch (Throwable $e) {
        error_log('Billing YESNET API cache: ' . $e->getMessage());
        $billingRemote = null;
    }
}

$statusLangganan = normalizeSubscriptionStatus($customer['status_langganan'] ?? '');

if (!empty($customer['nama_paket'])) {
    $paketNama = $customer['nama_paket'];
}

if (isset($customer['speed_mbps']) && is_numeric($customer['speed_mbps'])) {
    $paketSpeedLabel = number_format((float) $customer['speed_mbps'], 0, ',', '.') . ' Mbps';
}

if (isset($customer['harga_paket']) && is_numeric($customer['harga_paket'])) {
    $paketHarga = (float) $customer['harga_paket'];
}

/* Rincian biaya untuk harga paket bulanan. */
$paketSplit = billingCharges($paketHarga);


/*
|--------------------------------------------------------------------------
| TAGIHAN AKTIF
|--------------------------------------------------------------------------
*/

if (
    $customerId > 0 &&
    tableExists($conn, 'tagihan') &&
    columnExists($conn, 'tagihan', 'id_customer')
) {
    $tagihanTableAvailable = true;

    $statusCondition = '';

    if (columnExists($conn, 'tagihan', 'status')) {
        // Sama dengan billingIsPayableStatus() di config/billing_split.php.
        $statusCondition = "
            AND LOWER(TRIM(status)) IN (
                'unpaid', 'pending', 'overdue',
                'belum bayar', 'belum dibayar', 'terlambat'
            )
        ";
    }

    $dueColumn = firstColumn($conn, 'tagihan', ['jatuh_tempo', 'tanggal_jatuh_tempo']);
    $order = $dueColumn ? "ORDER BY `{$dueColumn}` ASC" : '';

    try {
        $stmt = $conn->prepare("
            SELECT *
            FROM tagihan
            WHERE id_customer = ?
            {$statusCondition}
            {$order}
            LIMIT 1
        ");
        $stmt->bind_param("i", $customerId);
        $stmt->execute();
        $rows = statementFetchAll($stmt);
        $stmt->close();

        if (!empty($rows)) {
            $tagihan = $rows[0];
            $periodeTagihan = billingPeriodLabel($tagihan);

            $jumlahTagihan = $tagihan['jumlah']
                ?? $tagihan['total']
                ?? $tagihan['nominal']
                ?? $tagihan['amount']
                ?? 0;

            // Pembagian Customer / Internal (pembukuan) + nominal yang ditagihkan.
            $billSplit = billingCharges($jumlahTagihan);
            $billDue = billingCustomerDue($billSplit);

            $jatuhTempo = $tagihan['jatuh_tempo']
                ?? $tagihan['tanggal_jatuh_tempo']
                ?? null;

            $nomorTagihan = $tagihan['nomor_tagihan']
                ?? $tagihan['invoice']
                ?? $tagihan['invoice_number']
                ?? $tagihan['kode_tagihan']
                ?? '-';

            $statusTagihan = normalizeBillStatus($tagihan['status'] ?? 'unpaid');

            // Status "unknown" pada tagihan terbuka diperlakukan sebagai belum dibayar.
            if ($statusTagihan === 'unknown') {
                $statusTagihan = 'unpaid';
            }

            $dueTs = $jatuhTempo ? strtotime((string) $jatuhTempo) : false;

            if ($dueTs !== false) {
                $todayTs = strtotime(date('Y-m-d'));
                $dueDayTs = strtotime(date('Y-m-d', $dueTs));
                $sisaHari = (int) round(($dueDayTs - $todayTs) / 86400);

                if ($sisaHari < 0 && in_array($statusTagihan, ['unpaid', 'pending'], true)) {
                    $statusTagihan = 'overdue';
                }
            }
        }
    } catch (Throwable $e) {
        error_log('Billing YESNET invoice query failed: ' . $e->getMessage());
        $tagihan = null;
    }
}


/*
|--------------------------------------------------------------------------
| RIWAYAT PEMBAYARAN + RINGKASAN
|--------------------------------------------------------------------------
*/

if (
    $customerId > 0 &&
    tableExists($conn, 'pembayaran') &&
    columnExists($conn, 'pembayaran', 'id_customer')
) {
    $paymentTableAvailable = true;

    $orderColumn = firstColumn($conn, 'pembayaran', ['created_at', 'tanggal_bayar']);
    $order = $orderColumn ? "ORDER BY `{$orderColumn}` DESC" : '';

    try {
        $stmt = $conn->prepare("
            SELECT *
            FROM pembayaran
            WHERE id_customer = ?
            {$order}
            LIMIT 10
        ");
        $stmt->bind_param("i", $customerId);
        $stmt->execute();
        $payments = statementFetchAll($stmt);
        $stmt->close();

        $stmt = $conn->prepare("SELECT COUNT(*) AS total FROM pembayaran WHERE id_customer = ?");
        $stmt->bind_param("i", $customerId);
        $stmt->execute();
        $rows = statementFetchAll($stmt);
        $stmt->close();
        $totalTransaksi = (int) ($rows[0]['total'] ?? 0);

        $amountColumn = firstColumn($conn, 'pembayaran', ['jumlah', 'nominal', 'total', 'amount']);

        if ($amountColumn && columnExists($conn, 'pembayaran', 'status')) {
            $stmt = $conn->prepare("
                SELECT COALESCE(SUM(`{$amountColumn}`), 0) AS total
                FROM pembayaran
                WHERE id_customer = ?
                  AND LOWER(status) IN ('paid', 'lunas', 'success', 'berhasil', 'settlement', 'capture')
            ");
            $stmt->bind_param("i", $customerId);
            $stmt->execute();
            $rows = statementFetchAll($stmt);
            $stmt->close();
            $totalDibayar = (float) ($rows[0]['total'] ?? 0);
        }
    } catch (Throwable $e) {
        error_log('Billing YESNET payment query failed: ' . $e->getMessage());
        $payments = [];
    }
}


/*
|--------------------------------------------------------------------------
| TOTAL GANGGUAN (badge menu)
|--------------------------------------------------------------------------
*/

if (
    $customerId > 0 &&
    tableExists($conn, 'complaint') &&
    columnExists($conn, 'complaint', 'id_customer')
) {
    $sqlComplaint = "SELECT COUNT(*) AS total FROM complaint WHERE id_customer = ?";

    if (columnExists($conn, 'complaint', 'status')) {
        $sqlComplaint .= " AND LOWER(status) NOT IN ('closed', 'resolved')";
    }

    try {
        $stmt = $conn->prepare($sqlComplaint);
        $stmt->bind_param("i", $customerId);
        $stmt->execute();
        $rows = statementFetchAll($stmt);
        $totalGangguan = (int) ($rows[0]['total'] ?? 0);
        $stmt->close();
    } catch (Throwable $e) {
        error_log('Billing YESNET complaint count failed: ' . $e->getMessage());
    }
}


/*
|--------------------------------------------------------------------------
| NOTIFIKASI BELUM DIBACA
|--------------------------------------------------------------------------
*/

if (
    tableExists($conn, 'notifications') &&
    columnExists($conn, 'notifications', 'id_user') &&
    columnExists($conn, 'notifications', 'dibaca')
) {
    try {
        $stmt = $conn->prepare("
            SELECT COUNT(*) AS total
            FROM notifications
            WHERE (id_user = ? OR id_user IS NULL)
              AND dibaca = 0
        ");
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $rows = statementFetchAll($stmt);
        $unreadNotifications = (int) ($rows[0]['total'] ?? 0);
        $stmt->close();
    } catch (Throwable $e) {
        error_log('Billing YESNET notification count failed: ' . $e->getMessage());
    }
}


/*
|--------------------------------------------------------------------------
| TAMPILAN
|--------------------------------------------------------------------------
*/

$statusLabels = [
    'active'             => 'Layanan Aktif',
    'pending'            => 'Menunggu Aktivasi',
    'suspended'          => 'Layanan Ditangguhkan',
    'terminated'         => 'Layanan Berakhir',
    'belum_berlangganan' => 'Belum Berlangganan',
];

$statusLabel = $statusLabels[$statusLangganan] ?? 'Belum Berlangganan';

[$tagihanLabel, $tagihanClass, $tagihanIcon] =
    $billStatusMeta[$statusTagihan] ?? $billStatusMeta['unknown'];

$canPay = $tagihan !== null
    && isset($tagihan['id'])
    && in_array($statusTagihan, ['unpaid', 'pending', 'overdue'], true);

$dueNote = null;

if ($tagihan !== null && $sisaHari !== null) {
    if ($sisaHari < 0) {
        $dueNote = 'Terlambat ' . abs($sisaHari) . ' hari';
    } elseif ($sisaHari === 0) {
        $dueNote = 'Jatuh tempo hari ini';
    } else {
        $dueNote = $sisaHari . ' hari lagi';
    }
}

$avatar = mb_strtoupper(mb_substr(trim($nama) ?: 'C', 0, 1, 'UTF-8'), 'UTF-8');

$currentPage = basename($_SERVER['PHP_SELF']);

?>
<!DOCTYPE html>

<html lang="id">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="theme-color" content="#0f4cdb">

    <title>Tagihan Saya - YESNET</title>

    <!-- Bootstrap -->
    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <!-- Bootstrap Icons -->
    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css"
        rel="stylesheet"
    >

    <!-- Dashboard CSS (dasar) -->
    <link rel="stylesheet" href="assets/css/dashboard.css">

    <!-- Billing CSS (khusus halaman ini) -->
    <link rel="stylesheet" href="assets/css/billing.css?v=9">

    <link rel="stylesheet" href="assets/css/portal-unified.css">
    <script defer src="assets/js/portal-ui.js"></script>

</head>


<body class="dashboard-page">

<div class="customer-layout">


    <div class="sidebar-overlay" id="sidebarOverlay"></div>


    <!-- =====================================================
         SIDEBAR
    ====================================================== -->

    <aside class="sidebar" id="sidebar">

        <div class="sidebar-brand">

            <div class="brand-logo">
                <i class="bi bi-wifi"></i>
            </div>

            <div class="brand-text">
                <strong>YESNET</strong>
                <span>Customer Portal</span>
            </div>

            <button type="button" class="sidebar-close" id="sidebarClose" aria-label="Tutup menu">
                <i class="bi bi-x-lg"></i>
            </button>

        </div>


        <div class="sidebar-scroll">

            <div class="menu-section">

                <div class="menu-label">UTAMA</div>

                <a href="dashboard.php" class="menu-item <?= $currentPage === 'dashboard.php' ? 'active' : ''; ?>">
                    <span class="menu-icon"><i class="bi bi-grid-fill"></i></span>
                    <span class="menu-text">Dashboard</span>
                </a>

                <a href="usage.php" class="menu-item <?= $currentPage === 'usage.php' ? 'active' : ''; ?>">
                    <span class="menu-icon"><i class="bi bi-router-fill"></i></span>
                    <span class="menu-text">Internet Saya</span>
                </a>

                <a href="billing.php" class="menu-item <?= $currentPage === 'billing.php' ? 'active' : ''; ?>" aria-current="page">
                    <span class="menu-icon"><i class="bi bi-receipt-cutoff"></i></span>
                    <span class="menu-text">Tagihan Saya</span>
                </a>

                <a href="#riwayat-pembayaran" class="menu-item">
                    <span class="menu-icon"><i class="bi bi-clock-history"></i></span>
                    <span class="menu-text">Riwayat Pembayaran</span>
                </a>

                <a href="speedtest.php" class="menu-item <?= $currentPage === 'speedtest.php' ? 'active' : ''; ?>">
                    <span class="menu-icon"><i class="bi bi-speedometer2"></i></span>
                    <span class="menu-text">Speed Test</span>
                </a>

                <a href="complaint.php" class="menu-item <?= $currentPage === 'complaint.php' ? 'active' : ''; ?>">
                    <span class="menu-icon"><i class="bi bi-tools"></i></span>
                    <span class="menu-text">Laporan Gangguan</span>
                    <?php if ($totalGangguan > 0): ?>
                        <span class="menu-badge"><?= $totalGangguan; ?></span>
                    <?php endif; ?>
                </a>

                <a href="network_status.php" class="menu-item <?= $currentPage === 'network_status.php' ? 'active' : ''; ?>">
                    <span class="menu-icon"><i class="bi bi-globe2"></i></span>
                    <span class="menu-text">Status Jaringan</span>
                </a>

                <a href="upgrade.php" class="menu-item <?= $currentPage === 'upgrade.php' ? 'active' : ''; ?>">
                    <span class="menu-icon"><i class="bi bi-arrow-up-circle-fill"></i></span>
                    <span class="menu-text">Upgrade Paket</span>
                </a>

                <a href="chat.php" class="menu-item <?= $currentPage === 'chat.php' ? 'active' : ''; ?>">
                    <span class="menu-icon"><i class="bi bi-chat-dots-fill"></i></span>
                    <span class="menu-text">Bantuan / Live Chat</span>
                </a>

            </div>


            <div class="menu-section">

                <div class="menu-label">LAYANAN</div>

                <?php if ($statusLangganan === 'belum_berlangganan'): ?>

                    <a href="../paket.php?mode=direct" class="menu-item">
                        <span class="menu-icon"><i class="bi bi-box-seam-fill"></i></span>
                        <span class="menu-text">Pilih Paket</span>
                    </a>

                <?php elseif ($statusLangganan === 'pending'): ?>

                    <a href="installation.php" class="menu-item">
                        <span class="menu-icon"><i class="bi bi-hammer"></i></span>
                        <span class="menu-text">Status Pemasangan</span>
                    </a>

                <?php elseif ($statusLangganan === 'active'): ?>

                    <a href="upgrade.php" class="menu-item">
                        <span class="menu-icon"><i class="bi bi-arrow-up-circle-fill"></i></span>
                        <span class="menu-text">Upgrade Paket</span>
                    </a>

                    <a href="service_request.php" class="menu-item">
                        <span class="menu-icon"><i class="bi bi-plus-circle-fill"></i></span>
                        <span class="menu-text">Layanan Tambahan</span>
                    </a>

                <?php endif; ?>

            </div>


            <div class="menu-section">

                <div class="menu-label">AKUN</div>

                <a href="profile.php" class="menu-item">
                    <span class="menu-icon"><i class="bi bi-person-circle"></i></span>
                    <span class="menu-text">Profile Saya</span>
                </a>

                <a href="notifikasi.php" class="menu-item">
                    <span class="menu-icon"><i class="bi bi-bell-fill"></i></span>
                    <span class="menu-text">Notifikasi</span>
                </a>

                <a href="../logout.php" class="menu-item logout-item">
                    <span class="menu-icon"><i class="bi bi-box-arrow-right"></i></span>
                    <span class="menu-text">Logout</span>
                </a>

            </div>

        </div>


        <div class="sidebar-user">

            <div class="sidebar-user-avatar"><?= e($avatar); ?></div>

            <div class="sidebar-user-info">
                <strong><?= e($nama); ?></strong>
                <span>ID pelanggan #<?= (int) $customerId; ?></span>
            </div>

            <i class="bi bi-three-dots"></i>

        </div>

    </aside>


    <!-- =====================================================
         MAIN CONTENT
    ====================================================== -->

    <main class="main-content">

        <header class="topbar">

            <div class="topbar-left">

                <button type="button" class="mobile-menu-button" id="mobileMenuButton" aria-label="Buka menu">
                    <i class="bi bi-list"></i>
                </button>

                <div>
                    <div class="breadcrumb-text">
                        Customer Portal
                        <span>/</span>
                        Tagihan Saya
                    </div>

                    <h1>Tagihan Saya</h1>
                </div>

            </div>

            <div class="topbar-right">

                <button
                    type="button"
                    class="theme-toggle"
                    id="themeToggle"
                    aria-label="Aktifkan tema gelap"
                    aria-pressed="false"
                    title="Ganti tema"
                >
                    <i class="bi bi-moon-stars" id="themeToggleIcon"></i>
                </button>

                <a href="notifikasi.php" class="notification-button" title="Notifikasi">
                    <i class="bi bi-bell"></i>
                    <span
                        class="notification-count"
                        <?= $unreadNotifications > 0 ? '' : 'hidden'; ?>
                    ><?= $unreadNotifications > 99 ? '99+' : $unreadNotifications; ?></span>
                </a>

                <div class="top-profile">

                    <div class="top-profile-avatar"><?= e($avatar); ?></div>

                    <div class="top-profile-info">
                        <strong><?= e($nama); ?></strong>
                        <span>ID pelanggan #<?= (int) $customerId; ?></span>
                    </div>

                    <i class="bi bi-chevron-down"></i>

                </div>

            </div>

        </header>


        <div class="dashboard-content">


            <div class="section-title-row bill-head">
                <div>
                    <span class="section-kicker">BILLING</span>
                    <h2>Tagihan &amp; Pembayaran</h2>
                </div>
            </div>


            <!-- =================================================
                 RINGKASAN
            ================================================== -->

            <div class="stats-grid bill-stats">

                <div class="stat-card">
                    <div class="stat-top">
                        <div class="stat-icon blue"><i class="bi bi-receipt"></i></div>
                        <span class="stat-tag">TAGIHAN AKTIF</span>
                    </div>
                    <div class="stat-value">
                        <?php if ($tagihan): ?>
                            <?= e(rupiah($billDue)); ?>
                        <?php else: ?>
                            <?= $tagihanTableAvailable ? 'Rp 0' : '—'; ?>
                        <?php endif; ?>
                    </div>
                    <div class="stat-label">
                        <?= $tagihan
                            ? e($tagihanLabel)
                            : ($tagihanTableAvailable ? 'Tidak ada tagihan tertunda' : 'Data tagihan belum tersedia'); ?>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-top">
                        <div class="stat-icon green"><i class="bi bi-check2-circle"></i></div>
                        <span class="stat-tag green">LUNAS</span>
                    </div>
                    <div class="stat-value">
                        <?= $totalDibayar !== null ? e(rupiah($totalDibayar)) : '—'; ?>
                    </div>
                    <div class="stat-label">
                        <?= $totalDibayar !== null
                            ? 'Total pembayaran berhasil'
                            : 'Total pembayaran belum tersedia'; ?>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="stat-top">
                        <div class="stat-icon purple"><i class="bi bi-clock-history"></i></div>
                        <span class="stat-tag">TRANSAKSI</span>
                    </div>
                    <div class="stat-value">
                        <?= $paymentTableAvailable ? (int) $totalTransaksi : '—'; ?>
                    </div>
                    <div class="stat-label">Pembayaran tercatat</div>
                </div>

            </div>


            <!-- =================================================
                 TAGIHAN + DETAIL LAYANAN
            ================================================== -->

            <div class="main-grid bill-grid">

                <!-- TAGIHAN -->
                <div class="main-column">

                    <section class="bill-invoice <?= $tagihan ? 'has-invoice' : 'no-invoice'; ?>">

                        <div class="bill-invoice-deco"></div>

                        <div class="bill-invoice-top">

                            <div class="bill-invoice-icon">
                                <i class="bi <?= $tagihan ? 'bi-receipt' : 'bi-patch-check-fill'; ?>"></i>
                            </div>

                            <?php if ($tagihan): ?>
                                <span class="bill-status <?= e($tagihanClass); ?>">
                                    <i class="bi <?= e($tagihanIcon); ?>"></i>
                                    <?= e($tagihanLabel); ?>
                                </span>
                            <?php endif; ?>

                        </div>

                        <span class="bill-invoice-label">TAGIHAN SAAT INI</span>

                        <?php if ($tagihan): ?>

                            <div class="bill-invoice-amount"><?= e(rupiah($billDue)); ?></div>
                            <p class="bill-invoice-note">
                                <?php if (PEMBAYARAN_TAGIH_BIAYA_TAMBAHAN): ?>
                                    Harga paket penuh + <?= (int) $billSplit['customer_persen']; ?>% biaya tambahan.
                                <?php else: ?>
                                    Harga paket.
                                <?php endif; ?>
                                Biaya Admin + VAT ditambahkan sesuai metode saat membayar.
                            </p>

                            <?php if ($dueNote): ?>
                                <p class="bill-invoice-note"><?= e($dueNote); ?></p>
                            <?php endif; ?>

                            <div class="bill-invoice-meta">

                                <div>
                                    <span>Nomor invoice</span>
                                    <strong><?= e($nomorTagihan); ?></strong>
                                </div>

                                <div>
                                    <span>Jatuh tempo</span>
                                    <strong><?= e(formatTanggal($jatuhTempo)); ?></strong>
                                </div>

                                <div>
                                    <span>Periode tagihan</span>
                                    <strong><?= e($periodeTagihan); ?></strong>
                                </div>

                            </div>

                            <!-- RINCIAN BIAYA BILLING -->
                            <dl class="bill-split">
                                <div>
                                    <dt>Harga paket (100% Customer)</dt>
                                    <dd><?= e(rupiah($billSplit['harga_asli'])); ?></dd>
                                </div>
                                <?php foreach ($billSplit['komponen'] as $komp): ?>
                                    <div>
                                        <dt><?= e($komp['label']); ?> <?= e(billingPercentLabel($komp['persen'])); ?>%</dt>
                                        <dd><?= e(rupiah($komp['nominal'])); ?></dd>
                                    </div>
                                <?php endforeach; ?>
                                <?php if (count($billSplit['komponen']) > 1): ?>
                                    <div>
                                        <dt>Total biaya tambahan</dt>
                                        <dd><?= e(rupiah($billSplit['tambahan'])); ?></dd>
                                    </div>
                                <?php endif; ?>
                                <div class="bill-split-total">
                                    <dt>Ditanggung Customer (<?= (int) $billSplit['customer_persen']; ?>%)</dt>
                                    <dd>
                                        <?php if (PEMBAYARAN_TAGIH_BIAYA_TAMBAHAN): ?>
                                            + <?= e(rupiah($billSplit['tambahan_customer'])); ?>
                                        <?php else: ?>
                                            <?= e(rupiah($billSplit['tambahan_customer'])); ?> <small>(tidak ditagihkan)</small>
                                        <?php endif; ?>
                                    </dd>
                                </div>
                                <div class="bill-split-internal">
                                    <dt>Ditanggung Internal (<?= (int) $billSplit['internal_persen']; ?>%)</dt>
                                    <dd><?= e(rupiah($billSplit['tambahan_internal'])); ?> <small>(tidak ditagihkan)</small></dd>
                                </div>
                                <div class="bill-split-customer">
                                    <dt>Ditagihkan ke Customer</dt>
                                    <dd><?= e(rupiah($billDue)); ?></dd>
                                </div>
                            </dl>

                        <?php else: ?>

                            <div class="bill-invoice-amount bill-invoice-empty">
                                <?= $tagihanTableAvailable ? 'Tidak ada tagihan' : 'Tagihan belum tersedia'; ?>
                            </div>

                            <p class="bill-invoice-note">
                                <?= $tagihanTableAvailable
                                    ? 'Saat ini tidak ada tagihan yang harus dibayar.'
                                    : 'Data tagihan akan tampil setelah sistem penagihan terhubung.'; ?>
                            </p>

                        <?php endif; ?>

                        <!-- TOMBOL BAYAR: selalu tampil, tap langsung ke halaman pembayaran -->
                        <p class="bill-invoice-note bill-pay-note">
                            Anda akan melanjutkan ke halaman pembayaran resmi Sinar Alam Abadi.
                            <?php if ($cid !== ''): ?>
                                Masukkan CID <strong><?= e($cid); ?></strong> di halaman tersebut.
                            <?php else: ?>
                                Siapkan CID Anda untuk dimasukkan di halaman tersebut.
                            <?php endif; ?>
                        </p>

                        <a
                            href="<?= e(EXTERNAL_PAYMENT_URL); ?>"
                            class="bill-pay-button"
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            <i class="bi bi-box-arrow-up-right"></i>
                            Bayar Sekarang
                        </a>

                    </section>

                </div>


                <!-- DETAIL LAYANAN -->
                <div class="side-column">

                    <div class="dashboard-card bill-service">

                        <div class="card-heading compact">
                            <div>
                                <span class="card-kicker">LAYANAN</span>
                                <h3>Detail Layanan</h3>
                            </div>

                            <?php if ($statusLangganan === 'active'): ?>
                                <span class="active-pill">
                                    <i class="bi bi-check-circle-fill"></i>
                                    AKTIF
                                </span>
                            <?php else: ?>
                                <span class="status-pill"><?= e($statusLabel); ?></span>
                            <?php endif; ?>
                        </div>

                        <div class="bill-package">

                            <div class="bill-package-icon">
                                <i class="bi bi-router-fill"></i>
                            </div>

                            <div>
                                <strong><?= e($paketNama); ?></strong>
                                <span><?= e($paketSpeedLabel); ?></span>
                                <?php if ($paketHarga > 0): ?>
                                    <small><?= e(rupiah($paketHarga)); ?> / bulan (harga asli)</small>
                                <?php endif; ?>
                            </div>

                        </div>

                        <dl class="bill-details">

                            <div>
                                <dt>Kode pelanggan</dt>
                                <dd>
                                    <?php if ($cid !== ''): ?>
                                        <?= e($cid); ?>
                                    <?php elseif ($kodePelanggan !== ''): ?>
                                        <?= e($kodePelanggan); ?>
                                    <?php else: ?>
                                        #<?= (int) $customerId; ?>
                                    <?php endif; ?>
                                </dd>
                            </div>

                            <?php if ($paketHarga > 0): ?>
                                <div>
                                    <dt>Biaya tambahan <?= e(billingPercentLabel($paketSplit['tambahan_persen'])); ?>%</dt>
                                    <dd><?= e(rupiah($paketSplit['tambahan'])); ?> / bulan</dd>
                                </div>

                                <div>
                                    <dt>Ditanggung Customer (<?= (int) $paketSplit['customer_persen']; ?>%)</dt>
                                    <dd>
                                        <?= e(rupiah($paketSplit['tambahan_customer'])); ?> / bulan
                                        <?php if (!PEMBAYARAN_TAGIH_BIAYA_TAMBAHAN): ?><small>(tidak ditagihkan)</small><?php endif; ?>
                                    </dd>
                                </div>

                                <div>
                                    <dt>Ditanggung Internal (<?= (int) $paketSplit['internal_persen']; ?>%)</dt>
                                    <dd><?= e(rupiah($paketSplit['tambahan_internal'])); ?> / bulan</dd>
                                </div>

                                <div>
                                    <dt>Ditagihkan ke Customer</dt>
                                    <dd><?= e(rupiah(billingCustomerDue($paketSplit))); ?> / bulan</dd>
                                </div>
                            <?php endif; ?>

                            <div>
                                <dt>Kategori CID</dt>
                                <dd><?= e($cidCategory); ?></dd>
                            </div>

                            <?php if ($billingRemote): ?>
                                <?php if ($billingRemote['siklus'] !== ''): ?>
                                    <div>
                                        <dt>Siklus tagihan</dt>
                                        <dd>
                                            <?= e($billingRemote['siklus']); ?>
                                            <?php if ($billingRemote['siklus_tanggal'] !== ''): ?>
                                                <small>(<?= e($billingRemote['siklus_tanggal']); ?>)</small>
                                            <?php endif; ?>
                                        </dd>
                                    </div>
                                <?php endif; ?>

                                <div>
                                    <dt>Status internet</dt>
                                    <dd><?= $billingRemote['internet_aktif'] ? 'Aktif' : 'Tidak aktif'; ?></dd>
                                </div>
                            <?php endif; ?>

                            <div>
                                <dt>Nama</dt>
                                <dd><?= e($nama); ?></dd>
                            </div>

                            <div>
                                <dt>Email</dt>
                                <dd><?= $email !== '' ? e($email) : '-'; ?></dd>
                            </div>

                            <div>
                                <dt>Nomor HP</dt>
                                <dd><?= $telephone !== '' ? e($telephone) : '-'; ?></dd>
                            </div>

                            <?php if ($alamat !== ''): ?>
                                <div>
                                    <dt>Alamat</dt>
                                    <dd><?= e($alamat); ?></dd>
                                </div>
                            <?php endif; ?>

                        </dl>

                    </div>

                </div>

            </div>


            <!-- =================================================
                 RIWAYAT PEMBAYARAN
            ================================================== -->

            <div class="dashboard-card bill-history" id="riwayat-pembayaran">

                <div class="card-heading compact">

                    <div>
                        <span class="card-kicker">TRANSAKSI</span>
                        <h3>Riwayat Pembayaran</h3>
                        <p>Hingga 10 pembayaran terakhir.</p>
                    </div>

                    <div class="bill-history-icon"><i class="bi bi-clock-history"></i></div>

                </div>

                <div class="bill-table-wrap">

                    <table class="bill-table">

                        <thead>
                            <tr>
                                <th>Tanggal</th>
                                <th>Invoice</th>
                                <th>Jumlah</th>
                                <th>Metode</th>
                                <th>Status</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php if (empty($payments)): ?>

                            <tr>
                                <td colspan="5" class="bill-empty">
                                    <i class="bi bi-receipt"></i>
                                    <strong>
                                        <?= $paymentTableAvailable
                                            ? 'Belum ada riwayat pembayaran'
                                            : 'Riwayat pembayaran belum tersedia'; ?>
                                    </strong>
                                    <span>Pembayaran yang sudah kamu lakukan akan muncul di sini.</span>
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($payments as $payment): ?>

                                <?php
                                $paymentStatus = normalizeBillStatus($payment['status'] ?? '');
                                [$pLabel, $pClass, $pIcon] = $billStatusMeta[$paymentStatus] ?? $billStatusMeta['unknown'];

                                $paymentDate = $payment['tanggal_bayar']
                                    ?? $payment['created_at']
                                    ?? $payment['tanggal']
                                    ?? '-';

                                $paymentInvoice = $payment['nomor_pembayaran']
                                    ?? $payment['nomor_tagihan']
                                    ?? $payment['invoice']
                                    ?? $payment['invoice_number']
                                    ?? $payment['kode_pembayaran']
                                    ?? '-';

                                $paymentAmount = $payment['jumlah']
                                    ?? $payment['nominal']
                                    ?? $payment['total']
                                    ?? $payment['amount']
                                    ?? 0;

                                $paymentMethod = $payment['metode_pembayaran']
                                    ?? $payment['metode']
                                    ?? $payment['method']
                                    ?? '';

                                if ($paymentMethod === '' && !empty($payment['payment_provider'])) {
                                    $paymentMethod = ucfirst((string) $payment['payment_provider']);
                                }

                                if ($paymentMethod === '') {
                                    $paymentMethod = '-';
                                }
                                ?>

                                <tr>
                                    <td data-label="Tanggal"><?= e(formatTanggal($paymentDate)); ?></td>
                                    <td data-label="Invoice"><strong class="bill-invoice-no"><?= e($paymentInvoice); ?></strong></td>
                                    <td data-label="Jumlah"><strong><?= e(rupiah($paymentAmount)); ?></strong></td>
                                    <td data-label="Metode"><?= e($paymentMethod); ?></td>
                                    <td data-label="Status">
                                        <span class="bill-status <?= e($pClass); ?>">
                                            <i class="bi <?= e($pIcon); ?>"></i>
                                            <?= e($pLabel); ?>
                                        </span>
                                    </td>
                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </div>


            <!-- =================================================
                 INFO
            ================================================== -->

            <div class="bill-tips">

                <div class="bill-tip">
                    <div class="bill-tip-icon green"><i class="bi bi-shield-check"></i></div>
                    <div>
                        <strong>Pembayaran aman</strong>
                        <span>Semua pembayaran diproses melalui sistem yang aman.</span>
                    </div>
                </div>

                <div class="bill-tip">
                    <div class="bill-tip-icon blue"><i class="bi bi-calendar-check"></i></div>
                    <div>
                        <strong>Bayar sebelum jatuh tempo</strong>
                        <span>Pembayaran tepat waktu menjaga layanan tetap aktif.</span>
                    </div>
                </div>

                <a href="chat.php" class="bill-tip bill-tip-link">
                    <div class="bill-tip-icon purple"><i class="bi bi-headset"></i></div>
                    <div>
                        <strong>Ada kendala pembayaran?</strong>
                        <span>Chat Customer Service <i class="bi bi-arrow-right"></i></span>
                    </div>
                </a>

            </div>


            <footer class="dashboard-footer">
                <span>© <?= date('Y'); ?> YESNET</span>
                <span>Customer Portal</span>
            </footer>

        </div>

    </main>

</div>


<script>

document.addEventListener('DOMContentLoaded', function () {

    /*
    |----------------------------------------------------------------------
    | MOBILE SIDEBAR
    |----------------------------------------------------------------------
    */

    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('sidebarOverlay');
    const mobileButton = document.getElementById('mobileMenuButton');
    const closeButton = document.getElementById('sidebarClose');

    function openSidebar() {
        if (!sidebar) {
            return;
        }
        sidebar.classList.add('show');
        if (overlay) {
            overlay.classList.add('show');
        }
        document.body.classList.add('sidebar-open');
    }

    function closeSidebar() {
        if (!sidebar) {
            return;
        }
        sidebar.classList.remove('show');
        if (overlay) {
            overlay.classList.remove('show');
        }
        document.body.classList.remove('sidebar-open');
    }

    if (mobileButton) {
        mobileButton.addEventListener('click', openSidebar);
    }
    if (closeButton) {
        closeButton.addEventListener('click', closeSidebar);
    }
    if (overlay) {
        overlay.addEventListener('click', closeSidebar);
    }

    // Tutup sidebar saat menu anchor (#riwayat-pembayaran) dipilih di mobile.
    document.querySelectorAll('.sidebar a[href^="#"]').forEach(function (link) {
        link.addEventListener('click', closeSidebar);
    });


    /*
    |----------------------------------------------------------------------
    | THEME
    |----------------------------------------------------------------------
    */

    const themeToggle = document.getElementById('themeToggle');
    const themeToggleIcon = document.getElementById('themeToggleIcon');

    function applyTheme(theme) {
        const isDark = theme === 'dark';
        document.body.dataset.theme = isDark ? 'dark' : 'light';

        if (themeToggle) {
            themeToggle.setAttribute('aria-pressed', isDark ? 'true' : 'false');
            themeToggle.setAttribute(
                'aria-label',
                isDark ? 'Aktifkan tema terang' : 'Aktifkan tema gelap'
            );
        }

        if (themeToggleIcon) {
            themeToggleIcon.className = isDark ? 'bi bi-sun' : 'bi bi-moon-stars';
        }
    }

    try {
        applyTheme(localStorage.getItem('yesnet-customer-theme') || 'light');
    } catch (error) {
        console.warn('Preferensi tema tidak dapat dibaca.', error);
        applyTheme('light');
    }

    if (themeToggle) {
        themeToggle.addEventListener('click', function () {
            const nextTheme = document.body.dataset.theme === 'dark' ? 'light' : 'dark';
            applyTheme(nextTheme);

            try {
                localStorage.setItem('yesnet-customer-theme', nextTheme);
            } catch (error) {
                console.warn('Preferensi tema tidak dapat disimpan.', error);
            }
        });
    }

});

</script>

</body>

</html>