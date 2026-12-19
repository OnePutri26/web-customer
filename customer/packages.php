<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../inc/service_notifications.php';
requireRole('customer');
date_default_timezone_set('Asia/Jakarta');

/* ======================== HELPER ======================== */
/* Dibungkus function_exists agar aman jika sebagian sudah didefinisikan di include bersama. */

if (!function_exists('e')) {
    function e($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('rupiah')) {
    function rupiah($value): string
    {
        return 'Rp ' . number_format((float) $value, 0, ',', '.');
    }
}

if (!function_exists('tableExists')) {
    function tableExists(mysqli $conn, string $table): bool
    {
        static $cache = [];
        if (!isset($cache[$table])) {
            $stmt = $conn->prepare(
                'SELECT 1 FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1'
            );
            $stmt->bind_param('s', $table);
            $stmt->execute();
            $stmt->store_result();
            $cache[$table] = $stmt->num_rows > 0;
            $stmt->close();
        }
        return $cache[$table];
    }
}

if (!function_exists('columnExists')) {
    function columnExists(mysqli $conn, string $table, string $column): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (!isset($cache[$key])) {
            if (!tableExists($conn, $table)) {
                return $cache[$key] = false;
            }
            $stmt = $conn->prepare(
                'SELECT 1 FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1'
            );
            $stmt->bind_param('ss', $table, $column);
            $stmt->execute();
            $stmt->store_result();
            $cache[$key] = $stmt->num_rows > 0;
            $stmt->close();
        }
        return $cache[$key];
    }
}

if (!function_exists('allColumnsExist')) {
    function allColumnsExist(mysqli $conn, string $table, array $columns): bool
    {
        foreach ($columns as $column) {
            if (!columnExists($conn, $table, $column)) {
                return false;
            }
        }
        return tableExists($conn, $table);
    }
}

if (!function_exists('statementFetchAll')) {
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
}

if (!function_exists('queryRows')) {
    function queryRows(mysqli $conn, string $sql, string $types = '', array $params = []): array
    {
        $stmt = $conn->prepare($sql);
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $rows = statementFetchAll($stmt);
        $stmt->close();
        return $rows;
    }
}

if (!function_exists('pick')) {
    function pick(array $row, array $keys, $default = null)
    {
        foreach ($keys as $key) {
            if (isset($row[$key]) && $row[$key] !== '') {
                return $row[$key];
            }
        }
        return $default;
    }
}

/* Cadangan jika normalizeCustomerStatus() tidak tersedia di include bersama. */
if (!function_exists('normalizeCustomerStatus')) {
    function normalizeCustomerStatus($status): string
    {
        $status = strtolower(trim((string) $status));
        return $status === '' ? 'unknown' : str_replace(' ', '_', $status);
    }
}

if (!function_exists('normalizeSubscriptionStatus')) {
    function normalizeSubscriptionStatus($status): string
    {
        $status = strtolower(trim((string) $status));

        if (in_array($status, ['terisolir', 'isolated'], true)) {
            return 'suspended';
        }
        if (in_array($status, ['berhenti berlangganan', 'dihentikan', 'berakhir', 'nonaktif'], true)) {
            return 'terminated';
        }

        $normalized = normalizeCustomerStatus($status);
        return $normalized === 'aktif' ? 'active' : $normalized;
    }
}

/** Kolom pertama yang benar-benar ada di tabel (daftar kandidat tetap, aman untuk SQL). */
function firstExistingColumn(mysqli $conn, string $table, array $candidates): ?string
{
    foreach ($candidates as $column) {
        if (columnExists($conn, $table, $column)) {
            return $column;
        }
    }
    return null;
}

function formatSpeed(?float $speed): string
{
    if ($speed === null) {
        return 'Belum tersedia';
    }
    $decimals = abs($speed - round($speed)) < 0.001 ? 0 : 1;
    return number_format($speed, $decimals, ',', '.') . ' Mbps';
}

function isTruthyFlag($value): bool
{
    return in_array(strtolower(trim((string) $value)), ['1', 'ya', 'yes', 'true', 'aktif', 'rekomendasi', 'recommended'], true);
}

/** Normalisasi wilayah agar "JATIM", " jatim " dan "Jatim" dianggap sama. */
function normalizeRegion($value): string
{
    $value = preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '';
    return mb_strtolower($value, 'UTF-8');
}

/** Label tampilan wilayah (hanya untuk teks, bukan untuk filter). */
function regionLabel($value): string
{
    $map = [
        'jatim'   => 'Jawa Timur',
        'jakarta' => 'Jakarta',
    ];
    $key = normalizeRegion($value);
    return $map[$key] ?? trim((string) $value);
}

/**
 * Kunci wilayah untuk memisahkan katalog: 'surabaya' | 'jakarta' | '' (tidak dikenal).
 * Menerima nilai database seperti "jatim", "Surabaya", "Jawa Timur", "jakarta", "DKI Jakarta".
 */
function regionKeyOf($value): string
{
    $v = normalizeRegion($value);
    if ($v === '') {
        return '';
    }
    foreach (['jatim', 'jawa timur', 'surabaya', 'sby', 'sidoarjo'] as $needle) {
        if (str_contains($v, $needle)) {
            return 'surabaya';
        }
    }
    foreach (['jakarta', 'jkt', 'dki'] as $needle) {
        if (str_contains($v, $needle)) {
            return 'jakarta';
        }
    }
    return '';
}

/** Daftar wilayah katalog paket (kunci URL => label). */
const PACKAGE_REGIONS = [
    'surabaya' => 'Jawa Timur',
    'jakarta'  => 'Jakarta',
];

/**
 * Promo pembayaran di muka: [bayar (bulan), dapat (bulan)].
 * Ubah di sini jika promo berganti.
 */
const PROMO_PRABAYAR = [
    [3, 4],
    [5, 7],
    [8, 12],
];

/**
 * Seri paket yang ditampilkan (urut dari yang terkecil), sama seperti paket.php.
 * Paket dengan nama lain di database TIDAK ditampilkan di katalog.
 */
const PAKET_SERI = [
    'yesfun'    => 'YES Fun',
    'yesplus'   => 'YES Plus',
    'yesmax'    => 'YES Max',
    'yespower'  => 'YES Power',
    'yesgalaxy' => 'YES Galaxy',
];

/** Keterangan tiap paket (sama dengan paket.php). */
const PAKET_INFO = [
    'yesfun'   => ['tagline' => 'Pas untuk browsing, chat & media sosial',      'perangkat' => '1–3 perangkat',  'icon' => 'bi-emoji-smile'],
    'yesplus'   => ['tagline' => 'Streaming HD lancar untuk keluarga kecil',     'perangkat' => '3–5 perangkat',  'icon' => 'bi-play-circle'],
    'yesmax'    => ['tagline' => 'Streaming 4K, kerja & sekolah dari rumah',     'perangkat' => '5–8 perangkat',  'icon' => 'bi-tv'],
    'yespower'  => ['tagline' => 'Gaming online & keluarga besar tanpa rebutan', 'perangkat' => '8–12 perangkat', 'icon' => 'bi-controller'],
    'yesgalaxy' => ['tagline' => 'Kecepatan maksimal untuk kebutuhan berat',     'perangkat' => '12+ perangkat',  'icon' => 'bi-rocket-takeoff'],
];

/** 1000 Mbps -> ['1', 'Gbps'] */
function speedParts(?float $mbps): array
{
    if ($mbps === null) {
        return ['', ''];
    }
    if ($mbps >= 1000 && fmod($mbps, 1000) == 0.0) {
        return [number_format($mbps / 1000, 0, ',', '.'), 'Gbps'];
    }
    $dec = abs($mbps - round($mbps)) < 0.001 ? 0 : 1;
    return [number_format($mbps, $dec, ',', '.'), 'Mbps'];
}

/** Paket yang diberi label "Direkomendasikan" (sama dengan "Paling Populer" di paket.php). */
const PAKET_POPULER = 'yesplus';

/** "yesfun", "YES FUN", "Yes Fun" -> "yesfun" */
function kunciPaket($nama): string
{
    return strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $nama) ?? '');
}

/** Nama tampilan: "yesfun" -> "YES Fun". Nama di luar seri dibiarkan apa adanya. */
function namaTampilPaket($nama): string
{
    return PAKET_SERI[kunciPaket($nama)] ?? trim((string) $nama);
}

/** Posisi paket dalam seri (untuk pengurutan). */
function urutanSeri($nama): int
{
    $pos = array_search(kunciPaket($nama), array_keys(PAKET_SERI), true);
    return $pos === false ? PHP_INT_MAX : (int) $pos;
}

/** Pecah teks fasilitas menjadi daftar butir (baris baru, ; | atau koma). */
function parseBenefits($text): array
{
    $text = trim((string) $text);
    if ($text === '') {
        return [];
    }
    $parts = preg_split('/\r\n|\r|\n|;|\|/', $text) ?: [];
    $parts = array_values(array_filter(array_map('trim', $parts), static fn ($p) => $p !== ''));
    if (count($parts) === 1 && str_contains($parts[0], ',')) {
        $parts = array_values(array_filter(array_map('trim', explode(',', $parts[0])), static fn ($p) => $p !== ''));
    }
    $parts = array_map(static fn ($p) => mb_substr($p, 0, 120), $parts);
    return array_slice($parts, 0, 6);
}

/* ======================== SESSION ======================== */

$userId = (int) ($_SESSION['user_id'] ?? 0);

/* ======================== DEFAULT DATA ======================== */

$packagesError = false;
$packages = [];
$paketNama = null;
$paketSpeed = null;
$paketHarga = null;
$paketWilayah = '';
$currentPaketId = 0;

/* ======================== CUSTOMER ======================== */

if (!tableExists($conn, 'customers')
    || !columnExists($conn, 'customers', 'user_id')
    || !columnExists($conn, 'customers', 'id')) {
    error_log('Packages YESNET: required customer table/columns are unavailable.');
    http_response_code(503);
    die('Halaman sementara tidak tersedia. Silakan coba kembali nanti.');
}

$paketTableReady = allColumnsExist($conn, 'paket_wifi', ['id', 'nama_paket', 'speed_mbps', 'harga']);
$customerHasPaketId = columnExists($conn, 'customers', 'paket_id');
$customerStatusAvailable = columnExists($conn, 'customers', 'status_langganan');

/* Kolom wilayah pada paket_wifi (daftar kandidat tetap, aman untuk SQL). */
$regionCol = $paketTableReady
    ? firstExistingColumn($conn, 'paket_wifi', ['wilayah', 'nama_wilayah', 'lokasi', 'kota', 'area', 'region', 'cabang', 'wilayah_id', 'id_wilayah'])
    : null;

$customerSelect = ['c.id'];
foreach (['paket_id', 'status_langganan', 'nama', 'name'] as $column) {
    if (columnExists($conn, 'customers', $column)) {
        $customerSelect[] = "c.`{$column}`";
    }
}

/* Wilayah yang tercatat langsung pada pelanggan (jika kolomnya ada). */
$customerRegionCol = firstExistingColumn($conn, 'customers', ['wilayah', 'region', 'kota', 'area', 'cabang', 'lokasi']);
if ($customerRegionCol !== null) {
    $customerSelect[] = "c.`{$customerRegionCol}` AS `wilayah_customer`";
}

/* Kategori CID (mis. "Yeshome Jakarta") sebagai petunjuk wilayah terakhir. */
$joinCidCategory = '';
if (
    columnExists($conn, 'customers', 'cid_category_id')
    && allColumnsExist($conn, 'cid_categories', ['id', 'nama_kategori'])
) {
    $joinCidCategory = ' LEFT JOIN cid_categories cc ON cc.id = c.cid_category_id';
    $customerSelect[] = 'cc.`nama_kategori` AS `cid_kategori`';
}

try {
    $rows = queryRows(
        $conn,
        'SELECT ' . implode(', ', $customerSelect) . ' FROM customers c' . $joinCidCategory . ' WHERE c.user_id = ? LIMIT 1',
        'i',
        [$userId]
    );
} catch (Throwable $e) {
    error_log('Packages YESNET customer query error: ' . $e->getMessage()
        . ' | file: ' . $e->getFile() . ' | line: ' . $e->getLine());
    http_response_code(503);
    die('Data halaman sementara tidak tersedia. Silakan coba kembali nanti.');
}

if ($rows === []) {
    http_response_code(404);
    die('Data customer tidak ditemukan untuk akun ini.');
}

$customer = $rows[0];
$customerId = (int) ($customer['id'] ?? 0);

$nama = trim((string) pick($customer, ['nama', 'name'], $_SESSION['nama'] ?? $_SESSION['username'] ?? 'Customer'));
if ($nama === '') {
    $nama = 'Customer';
}

$statusLangganan = $customerStatusAvailable
    ? normalizeSubscriptionStatus($customer['status_langganan'] ?? '')
    : 'unknown';

$statusMap = [
    'active'             => ['Layanan Aktif', 'active', 'bi-check-circle-fill'],
    'pending'            => ['Menunggu Aktivasi', 'pending', 'bi-hourglass-split'],
    'suspended'          => ['Layanan Ditangguhkan', 'suspended', 'bi-pause-circle-fill'],
    'terminated'         => ['Layanan Berakhir', 'terminated', 'bi-x-circle-fill'],
    'belum_berlangganan' => ['Belum Berlangganan', 'pending', 'bi-cart3'],
    'unknown'            => ['Status Belum Tersedia', 'unknown', 'bi-question-circle'],
];
if (!isset($statusMap[$statusLangganan])) {
    $statusLangganan = 'unknown';
}
[$statusLabel, $statusClass, $statusIcon] = $statusMap[$statusLangganan];

/* ======================== PAKET AKTIF PELANGGAN ======================== */
/* Sumber utama: langganan aktif terakhir milik pelanggan yang login (tabel subscription).
   Jika tabel/kolomnya tidak ada atau tidak ada langganan aktif, pakai customers.paket_id.
   Kecepatan dan wilayah SELALU diambil dari baris paket_wifi milik paket aktif tersebut. */

if ($customerHasPaketId) {
    $currentPaketId = (int) ($customer['paket_id'] ?? 0);
}

if (
    $customerId > 0
    && allColumnsExist($conn, 'subscription', ['id', 'id_customer', 'status'])
) {
    $subPaketCol = firstExistingColumn($conn, 'subscription', ['paket_id', 'id_paket']);
    if ($subPaketCol !== null) {
        try {
            $subRows = queryRows(
                $conn,
                "SELECT `{$subPaketCol}` AS paket_id
                 FROM subscription
                 WHERE id_customer = ?
                   AND LOWER(TRIM(status)) IN ('active', 'aktif')
                 ORDER BY id DESC
                 LIMIT 1",
                'i',
                [$customerId]
            );
            if ($subRows !== [] && (int) ($subRows[0]['paket_id'] ?? 0) > 0) {
                $currentPaketId = (int) $subRows[0]['paket_id'];
            }
        } catch (Throwable $e) {
            error_log('Packages YESNET subscription lookup failed: ' . $e->getMessage());
        }
    }
}

if ($currentPaketId > 0 && $paketTableReady) {
    try {
        $curSelect = 'nama_paket, speed_mbps, harga'
            . ($regionCol !== null ? ", `{$regionCol}` AS wilayah" : ', NULL AS wilayah');
        $curRows = queryRows(
            $conn,
            "SELECT {$curSelect} FROM paket_wifi WHERE id = ? LIMIT 1",
            'i',
            [$currentPaketId]
        );
        if ($curRows !== []) {
            $cur = $curRows[0];
            $paketNama = trim((string) ($cur['nama_paket'] ?? '')) ?: null;
            if ($paketNama !== null) {
                $paketNama = namaTampilPaket($paketNama);
            }
            $paketSpeed = is_numeric($cur['speed_mbps'] ?? null) ? (float) $cur['speed_mbps'] : null;
            $paketHarga = is_numeric($cur['harga'] ?? null) ? (float) $cur['harga'] : null;
            $paketWilayah = trim((string) ($cur['wilayah'] ?? ''));
        }
    } catch (Throwable $e) {
        error_log('Packages YESNET current package lookup failed: ' . $e->getMessage());
    }
}

$hasCurrent = $currentPaketId > 0 && $paketNama !== null && $paketNama !== '';

/* Pelanggan aktif dengan paket & kecepatan yang diketahui bisa melihat tanda "Upgrade". */
$canUpgrade = $statusLangganan === 'active' && $hasCurrent && $paketSpeed !== null;

/* Variabel lama dipertahankan agar tampilan tetap konsisten:
   katalog sekarang menampilkan SEMUA paket di wilayah pelanggan (bukan hanya paket upgrade). */
$applyUpgradeFilter = false;
$applyRegionFilter  = false;
$regionUnknown      = false;
$regionMismatch     = false;

/* ---------- Wilayah pelanggan ----------
   Urutan sumber: wilayah paket yang dipakai -> kolom wilayah pelanggan -> kategori CID.
   Jika wilayah diketahui, katalog DIKUNCI ke wilayah itu (parameter ?wilayah diabaikan).
   Jika tidak diketahui, pelanggan boleh memilih Jawa Timur / Jakarta. */
$customerRegionKey = regionKeyOf($paketWilayah);
if ($customerRegionKey === '') {
    $customerRegionKey = regionKeyOf($customer['wilayah_customer'] ?? '');
}
if ($customerRegionKey === '') {
    $customerRegionKey = regionKeyOf($customer['cid_kategori'] ?? '');
}
$regionLocked = $customerRegionKey !== '';

if ($regionLocked) {
    $selectedRegion = $customerRegionKey;
} else {
    $wilayahInput = $_GET['wilayah'] ?? '';
    $selectedRegion = is_string($wilayahInput) ? strtolower(trim($wilayahInput)) : '';
    if (!isset(PACKAGE_REGIONS[$selectedRegion])) {
        $selectedRegion = 'surabaya';
    }
}
$selectedRegionLabel = PACKAGE_REGIONS[$selectedRegion];

/* Katalog wilayah hanya bisa dipisah jika paket_wifi punya kolom wilayah. */
$regionCatalogUnavailable = $paketTableReady && $regionCol === null;
if ($regionCatalogUnavailable) {
    error_log('Packages YESNET: kolom wilayah tidak ada di paket_wifi, katalog Jawa Timur/Jakarta tidak dapat dipisah.');
}

/* Label hanya untuk tampilan. */
$paketWilayah = regionLabel($paketWilayah);

/* ======================== DAFTAR PAKET ======================== */
/* Kolom wajib: id, nama_paket, speed_mbps, harga. Kolom lain dipakai hanya jika memang ada. */

if (!$paketTableReady) {
    error_log('Packages YESNET: paket_wifi table or required columns are unavailable.');
    $packagesError = true;
} else {
    $descCol    = firstExistingColumn($conn, 'paket_wifi', ['deskripsi', 'deskripsi_paket', 'keterangan']);
    $benefitCol = firstExistingColumn($conn, 'paket_wifi', ['fasilitas', 'benefit', 'fitur', 'keunggulan']);
    $recCol     = firstExistingColumn($conn, 'paket_wifi', ['is_recommended', 'rekomendasi', 'recommended', 'is_populer', 'populer']);
    $orderCol   = firstExistingColumn($conn, 'paket_wifi', ['urutan', 'sort_order', 'order_no', 'no_urut']);
    $statusCol  = firstExistingColumn($conn, 'paket_wifi', ['status', 'is_active', 'aktif', 'status_paket', 'is_available']);

    $select = ['`id`', '`nama_paket`', '`speed_mbps`', '`harga`'];
    $select[] = $descCol    ? "`{$descCol}` AS `deskripsi`"      : 'NULL AS `deskripsi`';
    $select[] = $benefitCol ? "`{$benefitCol}` AS `fasilitas`"   : 'NULL AS `fasilitas`';
    $select[] = $recCol     ? "`{$recCol}` AS `rekomendasi`"     : 'NULL AS `rekomendasi`';
    $select[] = $regionCol  ? "`{$regionCol}` AS `wilayah`"      : 'NULL AS `wilayah`';

    $where = '';
    if ($statusCol !== null) {
        $where = " WHERE LOWER(TRIM(CAST(`{$statusCol}` AS CHAR))) IN
                   ('1','aktif','active','tersedia','available','ya','yes','true')";
    }

    $orderBy = [];
    if ($orderCol !== null) {
        $orderBy[] = "`{$orderCol}` ASC";
    }
    $orderBy[] = '`speed_mbps` ASC';
    $orderBy[] = '`harga` ASC';
    $orderBy[] = '`id` ASC';

    try {
        $paketRows = queryRows(
            $conn,
            'SELECT ' . implode(', ', $select) . ' FROM paket_wifi' . $where . ' ORDER BY ' . implode(', ', $orderBy)
        );
    } catch (Throwable $e) {
        error_log('Packages YESNET paket query error: ' . $e->getMessage()
            . ' | file: ' . $e->getFile() . ' | line: ' . $e->getLine());
        $paketRows = [];
        $packagesError = true;
    }

    foreach ($paketRows as $row) {
        $id = (int) ($row['id'] ?? 0);
        $name = trim((string) ($row['nama_paket'] ?? ''));
        if ($id <= 0 || $name === '') {
            continue;
        }

        /* Hanya seri YES (YES Fun s/d YES Galaxy) yang ditampilkan. */
        $seriKey = kunciPaket($name);
        if (!isset(PAKET_SERI[$seriKey])) {
            continue;
        }

        /* Pisahkan katalog per wilayah: hanya paket di wilayah pelanggan / wilayah yang dipilih. */
        if ($regionCatalogUnavailable) {
            continue;
        }
        if (regionKeyOf($row['wilayah'] ?? '') !== $selectedRegion) {
            continue;
        }

        $speed = is_numeric($row['speed_mbps'] ?? null) ? (float) $row['speed_mbps'] : null;
        $price = is_numeric($row['harga'] ?? null) ? (float) $row['harga'] : null;

        $group = 'other';

        if ($hasCurrent && $id === $currentPaketId) {
            $group = 'current';
        } elseif ($canUpgrade && $speed !== null && $speed > $paketSpeed + 0.0001) {
            $group = 'upgrade';
        } elseif ($canUpgrade) {
            $group = 'lower';
        }

        /* Tombol aksi: mengikuti mekanisme yang sudah ada, tidak ada perubahan paket di halaman ini. */
        if ($group === 'upgrade') {
            $action = ['type' => 'primary', 'href' => 'upgrade.php?paket=' . $id,
                'icon' => 'bi-arrow-up-circle-fill', 'label' => 'Upgrade ke paket ini'];
        } elseif ($group === 'current') {
            $action = ['type' => 'current', 'href' => '', 'icon' => 'bi-check-circle-fill', 'label' => 'Paket kamu saat ini'];
        } elseif ($group === 'lower') {
            $action = ['type' => 'outline', 'href' => 'chat.php', 'icon' => 'bi-headset', 'label' => 'Tanya CS untuk ganti paket'];
        } elseif ($statusLangganan === 'belum_berlangganan') {
            $action = ['type' => 'primary', 'href' => '../paket.php?mode=direct&paket=' . $id,
                'icon' => 'bi-box-seam-fill', 'label' => 'Pilih paket ini'];
        } elseif ($statusLangganan === 'pending') {
            $action = ['type' => 'outline', 'href' => 'installation.php', 'icon' => 'bi-geo-alt', 'label' => 'Lihat pemasangan'];
        } else {
            $action = ['type' => 'outline', 'href' => 'chat.php', 'icon' => 'bi-headset', 'label' => 'Hubungi CS'];
        }

        $delta = null;
        if ($group === 'upgrade' && $speed !== null && $paketSpeed !== null) {
            $delta = [
                'speed' => $speed - $paketSpeed,
                'price' => ($price !== null && $paketHarga !== null) ? $price - $paketHarga : null,
            ];
        }

        $promos = [];
        if ($price !== null && $price > 0) {
            foreach (PROMO_PRABAYAR as [$bayar, $dapat]) {
                $promos[] = [
                    'bayar'     => $bayar,
                    'dapat'     => $dapat,
                    'gratis'    => $dapat - $bayar,
                    'total'     => $price * $bayar,
                    'per_bulan' => ($price * $bayar) / $dapat,
                    'hemat'     => $price * ($dapat - $bayar),
                ];
            }
        }

        $packages[] = [
            'id'          => $id,
            'promos'      => $promos,
            'name'        => namaTampilPaket($name),
            'order'       => urutanSeri($name),
            'info'        => PAKET_INFO[$seriKey] ?? ['tagline' => '', 'perangkat' => '', 'icon' => 'bi-wifi'],
            'speed'       => $speed,
            'price'       => $price,
            'per_mbps'    => ($speed !== null && $speed > 0 && $price !== null) ? $price / $speed : null,
            'description' => trim((string) ($row['deskripsi'] ?? '')),
            'benefits'    => parseBenefits($row['fasilitas'] ?? ''),
            'recommended' => isTruthyFlag($row['rekomendasi'] ?? '') || $seriKey === PAKET_POPULER,
            'group'       => $group,
            'action'      => $action,
            'delta'       => $delta,
        ];
    }
}

/* Urutan tampil: YES Fun -> YES Plus -> YES Max -> YES Power -> YES Galaxy */
usort($packages, static function (array $a, array $b): int {
    return [$a['order'], $a['price'] ?? 0, $a['id']] <=> [$b['order'], $b['price'] ?? 0, $b['id']];
});

$totalPackages = count($packages);

/* Pelanggan aktif sudah di paket tertinggi (pada wilayahnya): filter aktif, tidak ada error, dan tidak ada paket lebih tinggi. */
$totalUpgrades = count(array_filter($packages, static fn (array $p): bool => $p['group'] === 'upgrade'));
$highestReached = false;

/* ======================== NOTIFIKASI (hanya jumlah belum dibaca) ======================== */

$unreadNotifications = 0;
if (allColumnsExist($conn, 'notifications', ['id_user', 'dibaca'])) {
    try {
        $rows = queryRows(
            $conn,
            'SELECT COUNT(*) AS total FROM notifications WHERE (id_user = ? OR id_user IS NULL) AND dibaca = 0',
            'i',
            [$userId]
        );
        $unreadNotifications = (int) ($rows[0]['total'] ?? 0);
    } catch (Throwable $e) {
        error_log('Packages YESNET notification failed: ' . $e->getMessage());
    }
}
try {
    $unreadNotifications += yesnetNotificationUnreadCount($conn, $userId);
} catch (Throwable $e) {
    error_log('Packages YESNET service notification failed: ' . $e->getMessage());
}

/* ======================== TAMPILAN ======================== */

$avatar = strtoupper(substr(trim($nama) ?: 'C', 0, 1));
$currentPage = basename($_SERVER['PHP_SELF']);

$totalGangguan = 0;
if ($customerId > 0 && allColumnsExist($conn, 'complaint', ['id_customer'])) {
    try {
        $sql = 'SELECT COUNT(*) AS total FROM complaint WHERE id_customer = ?';
        if (columnExists($conn, 'complaint', 'status')) {
            $sql .= " AND LOWER(status) NOT IN ('closed', 'resolved')";
        }
        $rows = queryRows($conn, $sql, 'i', [$customerId]);
        $totalGangguan = (int) ($rows[0]['total'] ?? 0);
    } catch (Throwable $e) {
        error_log('Packages YESNET complaint failed: ' . $e->getMessage());
    }
}

$menuMain = [
    ['dashboard.php',      'bi-grid-fill',            'Dashboard'],
    ['usage.php',          'bi-router-fill',          'Internet Saya'],
    ['#paket-dropdown',    'bi-box-seam-fill',        'Paket Internet'],
    ['billing.php',        'bi-receipt-cutoff',       'Tagihan & Pembayaran'],
    ['speedtest.php',      'bi-speedometer2',         'Speed Test'],
    ['complaint.php',      'bi-tools',                'Laporan Gangguan'],
    ['chat.php',           'bi-chat-dots-fill',       'Bantuan / Live Chat'],
];

/* Menu aktif: di halaman ini, cocokkan juga wilayah yang sedang dibuka. */
$activeHref = $currentPage;

$menuService = match ($statusLangganan) {
    'belum_berlangganan' => [['../paket.php?mode=direct', 'bi-box-seam-fill', 'Pilih Paket']],
    'pending'            => [['installation.php', 'bi-hammer', 'Status Pemasangan']],
    'active'             => [['service_request.php', 'bi-plus-circle-fill', 'Layanan Tambahan']],
    default              => [],
};

$heroText = match ($statusLangganan) {
    'active'             => 'Daftar paket internet YESNET untuk wilayah ' . $selectedRegionLabel . '. '
        . ($canUpgrade ? 'Paket bertanda "Upgrade" lebih cepat dari paket yang kamu gunakan sekarang.' : ''),
    'pending'            => 'Pengajuan pemasangan kamu sedang diproses. Kamu tetap bisa melihat daftar paket YESNET.',
    'suspended'          => 'Layanan kamu sedang ditangguhkan. Hubungi Customer Service untuk mengaktifkan kembali.',
    'terminated'         => 'Layanan kamu sudah berakhir. Hubungi Customer Service untuk informasi lebih lanjut.',
    'belum_berlangganan' => 'Kamu belum berlangganan. Pilih paket internet YESNET di wilayah ' . $selectedRegionLabel . ' yang sesuai kebutuhanmu.',
    default              => 'Status langganan belum tersedia. Hubungi Customer Service untuk memastikan kondisi layanan kamu.',
};

[$heroLink, $heroIcon, $heroButton] = match ($statusLangganan) {
    'active'             => $totalPackages > 0 ? ['upgrade.php', 'bi-arrow-up-circle', 'Lihat Upgrade Paket'] : ['billing.php', 'bi-receipt', 'Lihat Tagihan'],
    'pending'            => ['installation.php', 'bi-geo-alt', 'Lihat Pemasangan'],
    'belum_berlangganan' => ['../paket.php?mode=direct', 'bi-box-seam', 'Pilih Paket Internet'],
    default              => ['chat.php', 'bi-headset', 'Hubungi CS'],
};

$listKicker = 'Pilihan paket · Wilayah ' . $selectedRegionLabel;
$listTitle  = 'Paket Internet ' . $selectedRegionLabel;

$csrfToken = e($_SESSION['csrf_notification'] ??= bin2hex(random_bytes(32)));
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0f4cdb">
    <title>Paket Internet <?= e($selectedRegionLabel); ?> - YESNET</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/dashboard.css">
    <link rel="stylesheet" href="assets/css/portal-unified.css">
    <link rel="stylesheet" href="assets/css/packages.css?v=<?= (int) @filemtime(__DIR__ . '/assets/css/packages.css'); ?>">
    <meta name="notification-csrf" content="<?= $csrfToken; ?>">
    <style>
        /* Dropdown menu Paket Internet (Surabaya / Jakarta) */
        .menu-dropdown > summary { list-style: none; cursor: pointer; user-select: none; }
        .menu-dropdown > summary::-webkit-details-marker { display: none; }
        .menu-dropdown > summary::marker { content: ''; }
        .menu-dropdown-caret { margin-left: auto; font-size: 12px; opacity: .7; transition: transform .2s ease; }
        .menu-dropdown[open] .menu-dropdown-caret { transform: rotate(180deg); }
        .menu-submenu { position: relative; display: flex; flex-direction: column; gap: 2px; margin: 4px 0 6px; padding-left: 26px; }
        .menu-submenu::before { content: ''; position: absolute; left: 25px; top: 6px; bottom: 6px; width: 1px; background: currentColor; opacity: .15; }
        .menu-subitem { min-height: 0; padding-top: 9px; padding-bottom: 9px; padding-left: 16px; font-size: .92em; }
        .menu-subdot { width: 6px; height: 6px; margin-right: 10px; flex-shrink: 0; border-radius: 50%; background: currentColor; opacity: .4; }
        .menu-subitem.is-active { font-weight: 700; color: #3b82f6; }
        .menu-subitem.is-active .menu-subdot { opacity: 1; background: #3b82f6; box-shadow: 0 0 0 3px rgba(59, 130, 246, .18); }
        @media (prefers-reduced-motion: reduce) { .menu-dropdown-caret { transition: none; } }

        /* ===== Kartu paket seri YES (warna latar & teks ikut tema terang/gelap) ===== */
        .yes-grid { display: flex !important; flex-wrap: wrap; justify-content: center; gap: 22px; padding-top: 14px; }
        .yes-grid > .yes-card { flex: 0 1 calc((100% - 44px) / 3); min-width: 0; }
        @media (min-width: 1200px) { .yes-grid.count-4 > .yes-card { flex-basis: calc((100% - 66px) / 4); } }
        @media (max-width: 1100px) { .yes-grid > .yes-card { flex-basis: calc((100% - 22px) / 2); } }
        @media (max-width: 640px)  { .yes-grid > .yes-card { flex-basis: 100%; } }

        .yes-card, .yes-card * { box-sizing: border-box; }
        .yes-card { position: relative; display: flex; flex-direction: column; padding: 24px 22px 22px !important; border-radius: 22px !important; overflow: visible !important; animation: yesIn .5s cubic-bezier(.2,.8,.2,1) both; }
        .yes-card:nth-child(2) { animation-delay: .06s; } .yes-card:nth-child(3) { animation-delay: .12s; }
        .yes-card:nth-child(4) { animation-delay: .18s; } .yes-card:nth-child(5) { animation-delay: .24s; }
        @keyframes yesIn { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }

        .yes-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; margin-bottom: 16px; }
        .yes-icon { flex: none; width: 50px; height: 50px; border-radius: 15px; display: grid; place-items: center; font-size: 22px; color: #2563eb; background: rgba(37, 99, 235, .12); }
        .yes-top .plan-badges { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 6px; margin: 0; }
        .yes-region { display: inline-flex; align-items: center; gap: 5px; padding: 5px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 700; background: rgba(100, 116, 139, .12); opacity: .85; }

        .yes-name { margin: 0 0 4px !important; font-size: 22px !important; font-weight: 900 !important; letter-spacing: -.4px; }
        .yes-tagline { margin: 0; min-height: 42px; font-size: 13.5px; line-height: 1.55; opacity: .7; }

        .yes-speed { display: flex; align-items: baseline; gap: 6px; margin: 16px 0 14px; }
        .yes-speed strong { font-size: 46px; line-height: 1; font-weight: 900; letter-spacing: -2px; }
        .yes-speed span { font-size: 15px; font-weight: 800; color: #2563eb; }
        .yes-speed em { font-style: normal; opacity: .6; }

        .yes-features { list-style: none; margin: 0 0 4px; padding: 0; display: grid; gap: 8px; }
        .yes-features li { display: flex; align-items: center; gap: 9px; font-size: 13.5px; }
        .yes-features li span { opacity: .85; }
        .yes-features i { flex: none; width: 22px; height: 22px; border-radius: 50%; display: grid; place-items: center; font-size: 11px; color: #2563eb; background: rgba(37, 99, 235, .12); }

        .yes-price { margin-top: 16px; padding-top: 14px; border-top: 1px solid rgba(100, 116, 139, .18); }
        .yes-price small { display: block; font-size: 12px; opacity: .6; }
        .yes-price strong { font-size: 25px; font-weight: 900; letter-spacing: -.5px; }
        .yes-price span { margin-left: 4px; font-size: 13px; opacity: .6; }
        .yes-price em { font-style: normal; opacity: .6; }

        .yes-delta { margin-top: 12px; }
        .yes-action { margin-top: auto; padding-top: 16px; }
        .yes-action .plan-button { width: 100%; justify-content: center; }

        .yes-ribbon { position: absolute; top: -13px; left: 50%; transform: translateX(-50%); z-index: 2; display: inline-flex; align-items: center; gap: 6px; padding: 5px 14px; border-radius: 999px; white-space: nowrap; color: #fff; font-size: 11.5px; font-weight: 800; background: linear-gradient(110deg, #123f78, #2563eb 70%, #a51e4d); box-shadow: 0 8px 18px rgba(37, 99, 235, .3); }
        .yes-card.is-recommended:not(.is-current) { border: 2px solid #2563eb !important; box-shadow: 0 20px 48px rgba(37, 99, 235, .16) !important; }
        .yes-card.is-recommended:not(.is-current) .yes-icon,
        .yes-card.is-current .yes-icon { color: #fff; background: linear-gradient(145deg, #2563eb, #1d4ed8); }
        .yes-card.is-current { border: 2px solid #16a34a !important; }
        .yes-card.is-current .yes-icon { background: linear-gradient(145deg, #16a34a, #15803d); }

        @media (prefers-reduced-motion: reduce) { .yes-card { animation: none; } }

        /* ===== Promo bayar di muka ===== */
        .promo-banner { margin: 4px 0 26px; padding: 20px 22px; border-radius: 20px; color: #fff;
            background: linear-gradient(120deg, #123f78, #2563eb 62%, #a51e4d); box-shadow: 0 16px 36px rgba(37, 99, 235, .22); }
        .promo-banner-head { display: flex; align-items: center; gap: 14px; margin-bottom: 16px; }
        .promo-banner-icon { flex: none; width: 46px; height: 46px; border-radius: 14px; display: grid; place-items: center;
            font-size: 21px; background: rgba(255, 255, 255, .18); }
        .promo-banner-kicker { display: block; font-size: 11.5px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; opacity: .85; }
        .promo-banner h3 { margin: 2px 0 0; font-size: 19px; font-weight: 900; color: #fff; }
        .promo-tiles { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
        .promo-tile { padding: 14px 16px; border-radius: 14px; background: rgba(255, 255, 255, .14);
            border: 1px solid rgba(255, 255, 255, .25); }
        .promo-tile-main { display: block; font-size: 16px; font-weight: 700; }
        .promo-tile-main strong { font-size: 24px; font-weight: 900; }
        .promo-tile-sub { display: block; margin-top: 2px; font-size: 12.5px; opacity: .85; }
        .promo-banner-note { margin: 14px 0 0; font-size: 12.5px; opacity: .9; }
        .promo-banner-note a { color: #fff; font-weight: 800; text-decoration: underline; }
        @media (max-width: 640px) { .promo-tiles { grid-template-columns: 1fr; } .promo-banner { padding: 18px; } }

        .yes-promo { margin-top: 14px; padding: 12px 14px; border-radius: 14px;
            border: 1px dashed rgba(165, 30, 77, .35); background: rgba(165, 30, 77, .05); }
        .yes-promo-title { display: flex; align-items: center; gap: 6px; margin-bottom: 8px; font-size: 12px; font-weight: 800; color: #a51e4d; }
        .yes-promo ul { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
        .yes-promo li { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; }
        .yes-promo-term { font-size: 12.5px; font-weight: 700; white-space: nowrap; }
        .yes-promo-price { display: flex; flex-direction: column; align-items: flex-end; text-align: right; }
        .yes-promo-price strong { font-size: 13.5px; font-weight: 900; }
        .yes-promo-price small { font-size: 11px; opacity: .65; }
        .dashboard-page[data-theme="dark"] .yes-promo { border-color: rgba(244, 114, 182, .35); background: rgba(244, 114, 182, .06); }
        .dashboard-page[data-theme="dark"] .yes-promo-title { color: #f9a8d4; }
    </style>
    <script defer src="assets/js/portal-ui.js"></script>
    <script defer src="assets/js/packages.js"></script>
</head>

<body class="dashboard-page packages-page">
<div class="customer-layout">

    <div class="sidebar-overlay" id="sidebarOverlay" aria-hidden="true"></div>

    <!-- ===================== SIDEBAR ===================== -->
    <aside class="sidebar" id="sidebar" aria-label="Navigasi pelanggan">
        <div class="sidebar-brand">
            <div class="brand-logo"><i class="bi bi-wifi"></i></div>
            <div class="brand-text">
                <strong>YESNET</strong>
                <span>Customer Portal</span>
            </div>
            <button type="button" class="sidebar-close" id="sidebarClose" aria-label="Tutup menu">
                <i class="bi bi-x-lg"></i>
            </button>
        </div>

        <nav class="sidebar-scroll">
            <div class="menu-section">
                <div class="menu-label">Utama</div>
                <?php foreach ($menuMain as [$href, $icon, $label]): ?>
                    <?php if ($href === '#paket-dropdown' && $regionLocked): ?>
                        <!-- Wilayah pelanggan sudah diketahui: cukup satu menu. -->
                        <a href="packages.php"
                           class="menu-item <?= $currentPage === 'packages.php' ? 'active' : ''; ?>"
                           <?= $currentPage === 'packages.php' ? 'aria-current="page"' : ''; ?>>
                            <span class="menu-icon"><i class="bi <?= e($icon); ?>"></i></span>
                            <span class="menu-text"><?= e($label); ?></span>
                        </a>
                        <?php continue; ?>
                    <?php endif; ?>
                    <?php if ($href === '#paket-dropdown'): ?>
                        <!-- Dropdown Paket Internet: Surabaya / Jakarta -->
                        <details class="menu-dropdown" <?= $currentPage === 'packages.php' ? 'open' : ''; ?>>
                            <summary class="menu-item <?= $currentPage === 'packages.php' ? 'active' : ''; ?>">
                                <span class="menu-icon"><i class="bi <?= e($icon); ?>"></i></span>
                                <span class="menu-text"><?= e($label); ?></span>
                                <i class="bi bi-chevron-down menu-dropdown-caret" aria-hidden="true"></i>
                            </summary>
                            <div class="menu-submenu">
                                <?php foreach (PACKAGE_REGIONS as $regionKey => $regionName): ?>
                                    <?php $isRegionActive = $currentPage === 'packages.php' && $selectedRegion === $regionKey; ?>
                                    <a href="packages.php?wilayah=<?= e($regionKey); ?>"
                                       class="menu-item menu-subitem <?= $isRegionActive ? 'is-active' : ''; ?>"
                                       <?= $isRegionActive ? 'aria-current="page"' : ''; ?>>
                                        <span class="menu-subdot" aria-hidden="true"></span>
                                        <span class="menu-text"><?= e($regionName); ?></span>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        </details>
                        <?php continue; ?>
                    <?php endif; ?>
                    <a href="<?= e($href); ?>"
                       class="menu-item <?= $activeHref === $href ? 'active' : ''; ?>"
                       <?= $activeHref === $href ? 'aria-current="page"' : ''; ?>>
                        <span class="menu-icon"><i class="bi <?= e($icon); ?>"></i></span>
                        <span class="menu-text"><?= e($label); ?></span>
                        <?php if ($href === 'complaint.php' && $totalGangguan > 0): ?>
                            <span class="menu-badge"><?= $totalGangguan; ?></span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </div>

            <?php if ($menuService !== []): ?>
                <div class="menu-section">
                    <div class="menu-label">Layanan</div>
                    <?php foreach ($menuService as [$href, $icon, $label]): ?>
                        <a href="<?= e($href); ?>" class="menu-item">
                            <span class="menu-icon"><i class="bi <?= e($icon); ?>"></i></span>
                            <span class="menu-text"><?= e($label); ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="menu-section">
                <div class="menu-label">Akun</div>
                <a href="profile.php" class="menu-item">
                    <span class="menu-icon"><i class="bi bi-person-circle"></i></span>
                    <span class="menu-text">Pengaturan Akun</span>
                </a>
                <a href="notifikasi.php" class="menu-item">
                    <span class="menu-icon"><i class="bi bi-bell-fill"></i></span>
                    <span class="menu-text">Notifikasi</span>
                </a>
                <a href="../logout.php" class="menu-item logout-item">
                    <span class="menu-icon"><i class="bi bi-box-arrow-right"></i></span>
                    <span class="menu-text">Keluar</span>
                </a>
            </div>
        </nav>

        <div class="sidebar-user">
            <div class="sidebar-user-avatar"><?= e($avatar); ?></div>
            <div class="sidebar-user-info">
                <strong><?= e($nama); ?></strong>
                <span>ID pelanggan #<?= $customerId; ?></span>
            </div>
        </div>
    </aside>

    <!-- ===================== MAIN ===================== -->
    <main class="main-content">

        <header class="topbar">
            <div class="topbar-left">
                <button type="button" class="mobile-menu-button" id="mobileMenuButton"
                        aria-label="Buka menu" aria-controls="sidebar" aria-expanded="false">
                    <i class="bi bi-list"></i>
                </button>
                <div>
                    <div class="breadcrumb-text">Customer Portal <span>/</span> Paket Internet <span>/</span> <?= e($selectedRegionLabel); ?></div>
                    <h1>Paket Internet <?= e($selectedRegionLabel); ?></h1>
                </div>
            </div>

            <div class="topbar-right">
                <button type="button" class="theme-toggle" id="themeToggle"
                        aria-label="Aktifkan tema gelap" aria-pressed="false" title="Ganti tema">
                    <i class="bi bi-moon-stars" id="themeToggleIcon"></i>
                </button>

                <a href="notifikasi.php" class="notification-button" aria-label="Buka notifikasi" title="Notifikasi">
                    <i class="bi bi-bell"></i>
                    <?php if ($unreadNotifications > 0): ?>
                        <span class="notification-count"><?= $unreadNotifications > 99 ? '99+' : $unreadNotifications; ?></span>
                    <?php endif; ?>
                </a>

                <a href="profile.php" class="top-profile" aria-label="Buka pengaturan akun">
                    <div class="top-profile-avatar"><?= e($avatar); ?></div>
                    <div class="top-profile-info">
                        <strong><?= e($nama); ?></strong>
                        <span>ID pelanggan #<?= $customerId; ?></span>
                    </div>
                </a>
            </div>
        </header>

        <div class="dashboard-content">

            <!-- ---------- HERO ---------- -->
            <section class="welcome-hero packages-hero">
                <div class="hero-decoration hero-decoration-one"></div>
                <div class="hero-decoration hero-decoration-two"></div>

                <div class="hero-content">
                    <div class="hero-label"><span class="hero-label-dot"></span> Katalog Paket</div>
                    <h2>Paket internet YESNET</h2>
                    <p><?= e($heroText); ?></p>
                    <div class="hero-actions">
                        <a href="<?= e($heroLink); ?>" class="hero-button">
                            <i class="bi <?= e($heroIcon); ?>"></i> <?= e($heroButton); ?>
                        </a>
                    </div>
                </div>

                <div class="hero-visual" aria-hidden="true">
                    <div class="wifi-orbit orbit-one"></div>
                    <div class="wifi-orbit orbit-two"></div>
                    <div class="wifi-core"><i class="bi bi-box-seam"></i></div>
                    <span class="signal-dot dot-one"></span>
                    <span class="signal-dot dot-two"></span>
                    <span class="signal-dot dot-three"></span>
                </div>
            </section>

            <!-- ---------- PAKET SAYA ---------- -->
            <div class="section-title-row">
                <div>
                    <span class="section-kicker">Langganan</span>
                    <h2>Paket saya</h2>
                </div>
            </div>

            <div class="plan-overview">
                <section class="dashboard-card current-plan-card" aria-label="Paket yang sedang digunakan">
                    <?php if ($hasCurrent): ?>
                        <div class="current-plan-head">
                            <div class="current-plan-icon"><i class="bi bi-router-fill"></i></div>
                            <div>
                                <span class="card-kicker">Paket saat ini</span>
                                <h3><?= e($paketNama); ?></h3>
                            </div>
                            <span class="active-pill status-<?= e($statusClass); ?>">
                                <i class="bi <?= e($statusIcon); ?>"></i> <?= e($statusLabel); ?>
                            </span>
                        </div>

                        <div class="current-plan-facts">
                            <div>
                                <span>Kecepatan</span>
                                <strong><?= e(formatSpeed($paketSpeed)); ?></strong>
                            </div>
                            <div>
                                <span>Harga berlangganan</span>
                                <strong><?= $paketHarga !== null ? e(rupiah($paketHarga)) . ' <small>/ bulan</small>' : 'Belum tersedia'; ?></strong>
                            </div>
                            <div>
                                <span><?= $paketWilayah !== '' ? 'Wilayah' : 'Status langganan'; ?></span>
                                <strong><?= e($paketWilayah !== '' ? $paketWilayah : $statusLabel); ?></strong>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="current-plan-empty">
                            <div class="empty-icon"><i class="bi bi-box-seam"></i></div>
                            <strong>
                                <?= $statusLangganan === 'belum_berlangganan' ? 'Kamu belum berlangganan' : 'Paket aktif belum tersedia'; ?>
                            </strong>
                            <span>
                                <?= $statusLangganan === 'belum_berlangganan'
                                    ? 'Pilih salah satu paket di bawah untuk memulai langganan.'
                                    : 'Kami belum menemukan paket yang terhubung dengan akun kamu. Hubungi Customer Service untuk memastikan.'; ?>
                            </span>
                        </div>
                    <?php endif; ?>
                </section>

                <section class="dashboard-card plan-summary-card" aria-label="Ringkasan paket">
                    <div class="plan-summary-item">
                        <div class="stat-icon blue"><i class="bi bi-grid-fill"></i></div>
                        <div>
                            <strong><?= $packagesError ? '—' : ($canUpgrade ? $totalUpgrades : $totalPackages); ?></strong>
                            <span><?= $canUpgrade ? 'Paket upgrade tersedia' : 'Paket tersedia di ' . e($selectedRegionLabel); ?></span>
                        </div>
                    </div>
                    <div class="plan-summary-item">
                        <div class="stat-icon green"><i class="bi bi-speedometer2"></i></div>
                        <div>
                            <strong><?= $paketSpeed !== null ? e(formatSpeed($paketSpeed)) : '—'; ?></strong>
                            <span>Kecepatan saat ini</span>
                        </div>
                    </div>
                    <a href="<?= $statusLangganan === 'active' ? 'upgrade.php' : 'chat.php'; ?>" class="full-outline-button">
                        <i class="bi <?= $statusLangganan === 'active' ? 'bi-arrow-up-circle' : 'bi-headset'; ?>"></i>
                        <?= $statusLangganan === 'active' ? 'Buka halaman upgrade' : 'Hubungi Customer Service'; ?>
                        <i class="bi bi-arrow-right"></i>
                    </a>
                </section>
            </div>

            <!-- ---------- DAFTAR PAKET ---------- -->
            <div class="section-title-row">
                <div>
                    <span class="section-kicker"><?= e($listKicker); ?></span>
                    <h2><?= e($listTitle); ?></h2>
                </div>
            </div>

            <?php if ($packagesError): ?>
                <section class="state-card plan-state unknown-state">
                    <div class="state-icon"><i class="bi bi-exclamation-triangle"></i></div>
                    <span class="state-label">Daftar paket</span>
                    <h2>Daftar paket belum dapat ditampilkan</h2>
                    <p>Terjadi kendala saat memuat data paket. Silakan coba lagi nanti atau hubungi Customer Service.</p>
                    <a href="chat.php" class="state-button"><i class="bi bi-headset"></i> Hubungi Customer Service</a>
                </section>
            <?php elseif ($regionCatalogUnavailable): ?>
                <section class="state-card plan-state unknown-state">
                    <div class="state-icon"><i class="bi bi-geo-alt"></i></div>
                    <span class="state-label">Wilayah paket</span>
                    <h2>Paket per wilayah belum dapat ditampilkan</h2>
                    <p>Data wilayah paket belum tersedia, sehingga paket Surabaya dan Jakarta belum dapat dipisahkan. Hubungi Customer Service untuk bantuan.</p>
                    <a href="chat.php" class="state-button"><i class="bi bi-headset"></i> Hubungi Customer Service</a>
                </section>
            <?php elseif ($regionMismatch): ?>
                <section class="state-card plan-state unknown-state">
                    <div class="state-icon"><i class="bi bi-geo-alt"></i></div>
                    <span class="state-label">Wilayah paket</span>
                    <h2>Paket <?= e($selectedRegionLabel); ?> tidak tersedia untuk akun kamu</h2>
                    <p>
                        Paket aktif kamu, <strong><?= e($paketNama); ?></strong>, berada di wilayah
                        <strong><?= e(PACKAGE_REGIONS[$customerRegionKey]); ?></strong>. Upgrade hanya bisa
                        dilakukan ke paket di wilayah yang sama.
                    </p>
                    <a href="packages.php?wilayah=<?= e($customerRegionKey); ?>" class="state-button">
                        <i class="bi bi-box-seam-fill"></i> Lihat Paket Internet <?= e(PACKAGE_REGIONS[$customerRegionKey]); ?>
                    </a>
                </section>
            <?php elseif ($regionUnknown): ?>
                <section class="state-card plan-state unknown-state">
                    <div class="state-icon"><i class="bi bi-geo-alt"></i></div>
                    <span class="state-label">Wilayah paket</span>
                    <h2>Wilayah paket aktif belum tersedia</h2>
                    <p>
                        Kami belum dapat menentukan wilayah dari paket <strong><?= e($paketNama); ?></strong>,
                        sehingga pilihan upgrade belum dapat ditampilkan. Hubungi Customer Service untuk bantuan.
                    </p>
                    <a href="chat.php" class="state-button"><i class="bi bi-headset"></i> Hubungi Customer Service</a>
                </section>
            <?php elseif ($highestReached): ?>
                <section class="state-card plan-state max-state">
                    <div class="state-icon"><i class="bi bi-trophy-fill"></i></div>
                    <span class="state-label">Paket tertinggi</span>
                    <h2>Belum tersedia paket upgrade yang lebih tinggi</h2>
                    <p>
                        Kamu sudah menggunakan paket tertinggi<?= $applyRegionFilter ? ' di wilayah ' . e($paketWilayah) : ''; ?>,
                        yaitu <strong><?= e($paketNama); ?></strong>
                        (<?= e(formatSpeed($paketSpeed)); ?>). Kami akan menampilkan pilihan baru di sini
                        saat paket dengan kecepatan lebih tinggi tersedia.
                    </p>
                    <a href="chat.php" class="state-button"><i class="bi bi-headset"></i> Hubungi Customer Service</a>
                </section>
            <?php elseif ($packages === []): ?>
                <section class="state-card plan-state unknown-state">
                    <div class="state-icon"><i class="bi bi-box-seam"></i></div>
                    <span class="state-label">Daftar paket</span>
                    <h2>Belum ada paket yang tersedia</h2>
                    <p>Saat ini belum ada paket internet di wilayah <?= e($selectedRegionLabel); ?> yang dapat dipilih. Silakan cek kembali nanti.</p>
                </section>
            <?php else: ?>
                <?php if ($applyUpgradeFilter): ?>
                    <div class="plan-scope-note" role="status">
                        <i class="bi bi-funnel-fill"></i>
                        <span>
                            Menampilkan <strong><?= $totalPackages; ?> paket</strong>
                            <?php if ($applyRegionFilter): ?>
                                di wilayah <strong><?= e($paketWilayah); ?></strong>
                            <?php endif; ?>
                            dengan kecepatan di atas
                            <strong><?= e($paketNama); ?> (<?= e(formatSpeed($paketSpeed)); ?>)</strong>.
                        </span>
                    </div>
                <?php endif; ?>

                <!-- PROMO BAYAR DI MUKA -->
                <section class="promo-banner" aria-labelledby="promoTitle">
                    <div class="promo-banner-head">
                        <span class="promo-banner-icon"><i class="bi bi-gift-fill"></i></span>
                        <div>
                            <span class="promo-banner-kicker">Promo bayar di muka</span>
                            <h3 id="promoTitle">Bayar lebih awal, dapat bulan gratis</h3>
                        </div>
                    </div>
                    <div class="promo-tiles">
                        <?php foreach (PROMO_PRABAYAR as [$bayar, $dapat]): ?>
                            <div class="promo-tile">
                                <span class="promo-tile-main">Bayar <strong><?= (int) $bayar; ?></strong> dapat <strong><?= (int) $dapat; ?></strong></span>
                                <span class="promo-tile-sub">bulan · gratis <?= (int) ($dapat - $bayar); ?> bulan</span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <p class="promo-banner-note">
                        Harga promo tiap paket tercantum di kartu paket di bawah.
                        Untuk mengambil promo, hubungi <a href="chat.php">Customer Service</a>.
                    </p>
                </section>

                <div class="plan-grid yes-grid count-<?= (int) $totalPackages; ?>" id="planGrid">
                    <?php foreach ($packages as $p): ?>
                        <?php
                        $classes = 'plan-card';
                        if ($p['group'] === 'current') { $classes .= ' is-current'; }
                        if ($p['recommended']) { $classes .= ' is-recommended'; }
                        $action = $p['action'];
                        ?>
                        <?php [$spNum, $spUnit] = speedParts($p['speed']); ?>
                        <article class="<?= e($classes); ?> yes-card" data-group="<?= e($p['group']); ?>">

                            <?php if ($p['recommended'] && $p['group'] !== 'current'): ?>
                                <div class="yes-ribbon"><i class="bi bi-star-fill"></i> Direkomendasikan</div>
                            <?php endif; ?>

                            <div class="yes-top">
                                <div class="yes-icon"><i class="bi <?= e($p['info']['icon']); ?>"></i></div>
                                <div class="plan-badges">
                                    <?php if ($p['group'] === 'current'): ?>
                                        <span class="plan-badge badge-current"><i class="bi bi-check-circle-fill"></i> Paket kamu</span>
                                    <?php endif; ?>
                                    <?php if ($p['group'] === 'upgrade'): ?>
                                        <span class="plan-badge badge-upgrade"><i class="bi bi-arrow-up-circle-fill"></i> Upgrade</span>
                                    <?php endif; ?>
                                    <span class="yes-region"><i class="bi bi-geo-alt"></i> <?= e($selectedRegionLabel); ?></span>
                                </div>
                            </div>

                            <h3 class="plan-name yes-name"><?= e($p['name']); ?></h3>

                            <?php if ($p['description'] !== ''): ?>
                                <p class="yes-tagline"><?= e($p['description']); ?></p>
                            <?php elseif ($p['info']['tagline'] !== ''): ?>
                                <p class="yes-tagline"><?= e($p['info']['tagline']); ?></p>
                            <?php endif; ?>

                            <div class="yes-speed">
                                <?php if ($spNum !== ''): ?>
                                    <strong><?= e($spNum); ?></strong><span><?= e($spUnit); ?></span>
                                <?php else: ?>
                                    <em>Kecepatan belum tersedia</em>
                                <?php endif; ?>
                            </div>

                            <ul class="yes-features">
                                <?php if ($p['benefits'] !== []): ?>
                                    <?php foreach ($p['benefits'] as $benefit): ?>
                                        <li><i class="bi bi-check-lg"></i><span><?= e($benefit); ?></span></li>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <?php if ($spNum !== ''): ?>
                                        <li><i class="bi bi-lightning-charge-fill"></i><span>Kecepatan hingga <?= e($spNum . ' ' . $spUnit); ?></span></li>
                                    <?php endif; ?>
                                    <?php if ($p['info']['perangkat'] !== ''): ?>
                                        <li><i class="bi bi-phone-fill"></i><span>Ideal untuk <?= e($p['info']['perangkat']); ?></span></li>
                                    <?php endif; ?>
                                    <li><i class="bi bi-wifi"></i><span>Internet fiber YESNET</span></li>
                                <?php endif; ?>
                            </ul>

                            <div class="yes-price">
                                <small>Harga langganan</small>
                                <?php if ($p['price'] !== null): ?>
                                    <div><strong><?= e(rupiah($p['price'])); ?></strong><span>/bulan</span></div>
                                <?php else: ?>
                                    <div><em>Harga belum tersedia</em></div>
                                <?php endif; ?>
                            </div>

                            <?php if ($p['promos'] !== []): ?>
                                <div class="yes-promo">
                                    <span class="yes-promo-title"><i class="bi bi-gift"></i> Promo bayar di muka</span>
                                    <ul>
                                        <?php foreach ($p['promos'] as $promo): ?>
                                            <li>
                                                <span class="yes-promo-term">Bayar <?= (int) $promo['bayar']; ?> dapat <?= (int) $promo['dapat']; ?> bln</span>
                                                <span class="yes-promo-price">
                                                    <strong><?= e(rupiah($promo['total'])); ?></strong>
                                                    <small>≈ <?= e(rupiah(round($promo['per_bulan']))); ?>/bln · hemat <?= e(rupiah($promo['hemat'])); ?></small>
                                                </span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            <?php endif; ?>

                            <?php if ($p['delta'] !== null): ?>
                                <div class="plan-delta yes-delta">
                                    <i class="bi bi-graph-up-arrow"></i>
                                    <span>
                                        <?= e(formatSpeed(max(0.0, $p['delta']['speed']))); ?> lebih cepat
                                        <?php if ($p['delta']['price'] !== null && $p['delta']['price'] > 0): ?>
                                            · +<?= e(rupiah($p['delta']['price'])); ?>/bln
                                        <?php endif; ?>
                                    </span>
                                </div>
                            <?php endif; ?>

                            <div class="plan-action yes-action">
                                <?php if ($action['type'] === 'current'): ?>
                                    <span class="plan-button is-current-state">
                                        <i class="bi <?= e($action['icon']); ?>"></i> <?= e($action['label']); ?>
                                    </span>
                                <?php else: ?>
                                    <a href="<?= e($action['href']); ?>"
                                       class="plan-button <?= $action['type'] === 'primary' ? 'is-primary' : 'is-outline'; ?>">
                                        <i class="bi <?= e($action['icon']); ?>"></i> <?= e($action['label']); ?>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>

                <div class="plan-filter-empty" id="planFilterEmpty" hidden role="status">
                    Tidak ada paket untuk filter ini.
                </div>

                <p class="plan-note">
                    <i class="bi bi-info-circle"></i>
                    Perubahan paket hanya dilakukan melalui halaman <a href="upgrade.php">Upgrade Paket</a>.
                    Halaman ini tidak mengubah langganan kamu secara otomatis.
                </p>
            <?php endif; ?>

            <footer class="dashboard-footer">
                <span>© <?= date('Y'); ?> YESNET</span>
                <span>Customer Portal</span>
            </footer>
        </div>
    </main>
</div>
</body>
</html>