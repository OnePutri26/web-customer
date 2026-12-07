<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| YESNET - Detail & Riwayat Laporan Gangguan (pelanggan)
|--------------------------------------------------------------------------
| Menampilkan progres status, isi laporan, foto bukti, dan seluruh
| riwayat penanganan dari tabel complaint_histories.
*/

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Jakarta');
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/database.php';
/* Opsional: pembuat tabel otomatis. Halaman tetap jalan walau file ini belum di-upload. */
if (is_file(__DIR__ . '/../inc/complaint_schema.php')) {
    require_once __DIR__ . '/../inc/complaint_schema.php';
}
requireRole('customer');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);


/* ======================== HELPER ======================== */

function cdE(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function cdFetchAll(mysqli_stmt $stmt): array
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
        $rows[] = array_map(static fn ($v) => $v, $row);
    }
    $metadata->free();
    return $rows;
}

function cdQuery(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $rows = cdFetchAll($stmt);
    $stmt->close();
    return $rows;
}

function cdTableExists(mysqli $conn, string $table): bool
{
    $table = $conn->real_escape_string($table);
    $result = $conn->query("SHOW TABLES LIKE '{$table}'");
    return $result && $result->num_rows > 0;
}

function cdColumnExists(mysqli $conn, string $table, string $column): bool
{
    $table = $conn->real_escape_string($table);
    $column = $conn->real_escape_string($column);
    $result = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");
    return $result && $result->num_rows > 0;
}

function cdDate($value, string $format = 'd M Y, H:i'): string
{
    $ts = $value ? strtotime((string) $value) : false;
    return $ts !== false ? date($format, $ts) . ' WIB' : '-';
}

/* Sama dengan pengelompokan di complaint.php */
const CD_STATUS_GROUPS = [
    'open'     => ['open', 'baru', 'new', 'pending'],
    'process'  => ['process', 'proses', 'diproses', 'on progress', 'in progress', 'in_progress', 'waiting_confirmation', 'waiting_customer'],
    'closed'   => ['closed', 'selesai', 'resolved'],
    'rejected' => ['rejected', 'ditolak'],
];

function cdStatus($status): string
{
    $status = strtolower(trim((string) ($status ?? '')));
    foreach (CD_STATUS_GROUPS as $key => $values) {
        if (in_array($status, $values, true)) {
            return $key;
        }
    }
    return 'open';
}

const CD_STATUS_META = [
    'open'     => ['Menunggu Penanganan', 'open',     'bi-hourglass-split'],
    'process'  => ['Sedang Diproses',     'process',  'bi-arrow-repeat'],
    'closed'   => ['Selesai',             'closed',   'bi-check-circle-fill'],
    'rejected' => ['Ditolak',             'rejected', 'bi-x-circle-fill'],
];

const CD_CATEGORY_LABELS = [
    'internet_down'       => 'Internet Mati',
    'slow_connection'     => 'Internet Lambat',
    'unstable_connection' => 'Koneksi Tidak Stabil',
    'modem_ont'           => 'Modem / ONT Bermasalah',
    'wifi_not_detected'   => 'WiFi Tidak Terdeteksi',
    'los_red'             => 'Lampu LOS Merah',
    'intermittent'        => 'Koneksi Putus-Putus',
    'high_latency'        => 'Ping Tinggi / Lag',
    'site_blocked'        => 'Situs / Aplikasi Error',
    'los_red_light'       => 'Lampu LOS Merah / Kabel Fiber',
    'wifi_problem'        => 'Masalah WiFi',
    'router_problem'      => 'Masalah Router / ONT',
    'ip_dns'              => 'Masalah IP / DNS',
    'billing'             => 'Billing / Tagihan',
    'other'               => 'Gangguan Lainnya',
];

const CD_PRIORITY_META = [
    'critical' => ['Kritis', 'critical'],
    'high'     => ['Tinggi', 'high'],
    'medium'   => ['Sedang', 'medium'],
    'low'      => ['Rendah', 'low'],
];

function cdPriority($priority): string
{
    $p = strtolower(trim((string) ($priority ?? '')));
    $map = ['kritis' => 'critical', 'tinggi' => 'high', 'urgent' => 'high', 'sedang' => 'medium', 'normal' => 'medium', 'rendah' => 'low'];
    $p = $map[$p] ?? $p;
    return isset(CD_PRIORITY_META[$p]) ? $p : 'medium';
}

/** Ikon & warna titik timeline berdasarkan jenis kejadian / status baru. */
function cdEventStyle(array $history): array
{
    $event = strtolower((string) ($history['event_type'] ?? ''));
    $new = $history['new_status'] !== null && $history['new_status'] !== ''
        ? cdStatus($history['new_status'])
        : '';

    if ($event === 'created') {
        return ['bi-flag-fill', 'open'];
    }
    if ($new === 'closed') {
        return ['bi-check-circle-fill', 'closed'];
    }
    if ($new === 'rejected') {
        return ['bi-x-circle-fill', 'rejected'];
    }
    if ($new === 'process') {
        return ['bi-tools', 'process'];
    }
    if (in_array($event, ['assigned', 'assign'], true)) {
        return ['bi-person-badge-fill', 'process'];
    }
    return ['bi-chat-left-text-fill', 'note'];
}


/* ======================== DATA ======================== */

$userId = (int) ($_SESSION['user_id'] ?? 0);
$complaintId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if ($userId <= 0) {
    header('Location: ../login.php');
    exit;
}
if (!$complaintId || $complaintId < 1) {
    header('Location: complaint.php');
    exit;
}

if (function_exists('yesnetComplaintEnsureSchema')) {
    try {
        yesnetComplaintEnsureSchema($conn);
    } catch (Throwable $e) {
        error_log('Complaint YESNET schema check: ' . $e->getMessage());
    }
}

/* Pelanggan */
$customerRows = cdQuery($conn, 'SELECT * FROM customers WHERE user_id = ? LIMIT 1', 'i', [$userId]);
if ($customerRows === []) {
    http_response_code(404);
    exit('Data customer tidak ditemukan untuk akun ini.');
}
$customer = $customerRows[0];
$customerId = (int) ($customer['id'] ?? 0);
$nama = trim((string) ($customer['nama'] ?? $customer['name'] ?? $_SESSION['nama'] ?? $_SESSION['username'] ?? 'Customer')) ?: 'Customer';
$statusLanggananRaw = strtolower(trim((string) ($customer['status_langganan'] ?? '')));
$statusLangganan = match (true) {
    in_array($statusLanggananRaw, ['active', 'aktif'], true) => 'active',
    in_array($statusLanggananRaw, ['pending', 'proses', 'menunggu_pemasangan', 'menunggu pemasangan'], true) => 'pending',
    in_array($statusLanggananRaw, ['suspended', 'ditangguhkan'], true) => 'suspended',
    in_array($statusLanggananRaw, ['terminated', 'berakhir', 'nonaktif'], true) => 'terminated',
    default => 'belum_berlangganan',
};

/* Laporan (hanya milik pelanggan yang login) */
$complaint = null;
try {
    $rows = cdQuery($conn, '
        SELECT c.*
        FROM complaint c
        JOIN customers cu ON cu.id = c.id_customer
        WHERE c.id = ? AND cu.user_id = ?
        LIMIT 1
    ', 'ii', [$complaintId, $userId]);
    $complaint = $rows[0] ?? null;
} catch (Throwable $e) {
    error_log('Complaint detail YESNET: ' . $e->getMessage());
}

if (!$complaint) {
    $_SESSION['complaint_flash'] = ['type' => 'error', 'message' => 'Laporan tidak ditemukan.'];
    header('Location: complaint.php');
    exit;
}

/* Riwayat penanganan */
$histories = [];
if (cdTableExists($conn, 'complaint_histories')) {
    try {
        $histories = cdQuery($conn, '
            SELECT actor_name, event_type, description, old_status, new_status, created_at
            FROM complaint_histories
            WHERE complaint_id = ?
            ORDER BY created_at ASC, id ASC
        ', 'i', [$complaintId]);
    } catch (Throwable $e) {
        error_log('Complaint detail YESNET history: ' . $e->getMessage());
    }
}

/* Laporan lama tanpa riwayat: tampilkan kejadian "dibuat" dari created_at */
if ($histories === []) {
    $histories[] = [
        'actor_name'  => $nama,
        'event_type'  => 'created',
        'description' => 'Laporan dibuat dan menunggu penanganan.',
        'old_status'  => null,
        'new_status'  => 'pending',
        'created_at'  => $complaint['created_at'] ?? null,
    ];
}

/* Foto bukti */
$hasAttachment = false;
if (cdTableExists($conn, 'complaint_attachments')) {
    try {
        $hasAttachment = cdQuery($conn, 'SELECT 1 AS ada FROM complaint_attachments WHERE complaint_id = ? LIMIT 1', 'i', [$complaintId]) !== [];
    } catch (Throwable $e) {
        error_log('Complaint detail YESNET attachment: ' . $e->getMessage());
    }
}

/* Badge menu & notifikasi */
$totalGangguan = 0;
try {
    $rows = cdQuery($conn, "
        SELECT COUNT(*) AS total FROM complaint
        WHERE id_customer = ?
          AND LOWER(TRIM(status)) NOT IN ('closed', 'selesai', 'resolved', 'rejected', 'ditolak')
    ", 'i', [$customerId]);
    $totalGangguan = (int) ($rows[0]['total'] ?? 0);
} catch (Throwable $e) {
    error_log('Complaint detail YESNET badge: ' . $e->getMessage());
}

$unreadNotifications = 0;
if (cdTableExists($conn, 'notifications') && cdColumnExists($conn, 'notifications', 'id_user') && cdColumnExists($conn, 'notifications', 'dibaca')) {
    try {
        $rows = cdQuery($conn, 'SELECT COUNT(*) AS total FROM notifications WHERE (id_user = ? OR id_user IS NULL) AND dibaca = 0', 'i', [$userId]);
        $unreadNotifications = (int) ($rows[0]['total'] ?? 0);
    } catch (Throwable $e) {
        error_log('Complaint detail YESNET notification: ' . $e->getMessage());
    }
}

/* Flash (mis. setelah laporan baru dikirim) */
$flash = $_SESSION['complaint_flash'] ?? null;
unset($_SESSION['complaint_flash']);
if (!is_array($flash) || empty($flash['message'])) {
    $flash = null;
}


/* ======================== TAMPILAN ======================== */

$status = cdStatus($complaint['status'] ?? '');
[$statusLabel, $statusClass, $statusIcon] = CD_STATUS_META[$status];

$priority = cdPriority($complaint['priority'] ?? $complaint['prioritas'] ?? '');
[$priorityLabel, $priorityClass] = CD_PRIORITY_META[$priority];

$categoryKey = strtolower(trim((string) ($complaint['category'] ?? '')));
$categoryLabel = CD_CATEGORY_LABELS[$categoryKey] ?? ($categoryKey !== '' ? ucfirst(str_replace('_', ' ', $categoryKey)) : 'Gangguan Lainnya');

$ticket = trim((string) ($complaint['complaint_code'] ?? '')) ?: 'Tiket #' . $complaintId;
$subject = trim((string) ($complaint['subject'] ?? '')) ?: 'Tanpa judul';

/* Pisahkan detail tambahan ("— Mulai terjadi: … · Perangkat terdampak: …") */
$descriptionFull = trim((string) ($complaint['description'] ?? ''));
$descriptionMain = $descriptionFull;
$extraDetails = [];
$sepPos = mb_strrpos($descriptionFull, "\n\n— ");
if ($sepPos !== false) {
    $descriptionMain = trim(mb_substr($descriptionFull, 0, $sepPos));
    foreach (explode(' · ', trim(mb_substr($descriptionFull, $sepPos + 4))) as $part) {
        $pair = array_map('trim', explode(':', $part, 2));
        if (count($pair) === 2 && $pair[0] !== '' && $pair[1] !== '') {
            $extraDetails[] = $pair;
        }
    }
}

$lastHistory = end($histories);
$lastUpdate = $lastHistory['created_at'] ?? ($complaint['created_at'] ?? null);

/* Langkah progres */
if ($status === 'rejected') {
    $steps = [['Laporan dikirim', 'bi-send-fill'], ['Ditolak', 'bi-x-lg']];
    $currentStep = 1;
} else {
    $steps = [['Laporan dikirim', 'bi-send-fill'], ['Diproses tim teknis', 'bi-tools'], ['Selesai', 'bi-check-lg']];
    $currentStep = ['open' => 0, 'process' => 1, 'closed' => 2][$status];
}

$statusNote = match ($status) {
    'open'     => 'Laporan kamu sudah kami terima dan sedang menunggu ditangani tim teknis.',
    'process'  => 'Tim teknis sedang menangani gangguan ini. Setiap perkembangan akan muncul di riwayat di bawah.',
    'closed'   => 'Gangguan sudah ditangani. Jika masalah muncul lagi, buat laporan baru.',
    'rejected' => 'Laporan ini tidak dapat diproses. Lihat keterangan di riwayat penanganan.',
};

$avatar = strtoupper(substr(trim($nama) ?: 'C', 0, 1));
$canReport = in_array($statusLangganan, ['active', 'suspended', 'pending'], true);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0f4cdb">
    <title><?= cdE($ticket) ?> - Laporan Gangguan - YESNET</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/dashboard.css">
    <link rel="stylesheet" href="assets/css/complaint.css?v=13">
    <link rel="stylesheet" href="assets/css/portal-unified.css">
    <script defer src="assets/js/portal-ui.js"></script>

    <style>
        .cd-back { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 14px; font-size: 13px; font-weight: 700; color: #2563eb; text-decoration: none; }
        .cd-back:hover { text-decoration: underline; }

        .cd-flash { display: flex; gap: 10px; align-items: center; margin-bottom: 16px; padding: 12px 16px; border-radius: 14px; font-size: 13.5px; font-weight: 600; }
        .cd-flash.is-success { background: rgba(22, 163, 74, .1); color: #15803d; border: 1px solid rgba(22, 163, 74, .25); }
        .cd-flash.is-error { background: rgba(220, 38, 38, .08); color: #b91c1c; border: 1px solid rgba(220, 38, 38, .25); }

        /* Kepala laporan */
        .cd-head { display: flex; flex-wrap: wrap; gap: 16px; align-items: flex-start; justify-content: space-between; }
        .cd-code { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 800; letter-spacing: .04em; color: #2563eb; }
        .cd-title { margin: 6px 0 6px; font-size: 22px; font-weight: 900; letter-spacing: -.3px; }
        .cd-sub { font-size: 13px; opacity: .7; }
        .cd-status { display: inline-flex; align-items: center; gap: 7px; padding: 8px 14px; border-radius: 999px; font-size: 13px; font-weight: 800; white-space: nowrap; }
        .cd-status.open { background: rgba(234, 88, 12, .12); color: #c2410c; }
        .cd-status.process { background: rgba(37, 99, 235, .12); color: #1d4ed8; }
        .cd-status.closed { background: rgba(22, 163, 74, .12); color: #15803d; }
        .cd-status.rejected { background: rgba(220, 38, 38, .1); color: #b91c1c; }

        /* Progres */
        .cd-steps { display: flex; align-items: flex-start; margin: 24px 0 6px; }
        .cd-step { flex: 1; position: relative; text-align: center; font-size: 12.5px; font-weight: 700; opacity: .5; }
        .cd-step::before { content: ""; position: absolute; top: 18px; left: calc(-50% + 22px); right: calc(50% + 22px); height: 3px; border-radius: 3px; background: rgba(100, 116, 139, .25); }
        .cd-step:first-child::before { display: none; }
        .cd-step-dot { width: 38px; height: 38px; margin: 0 auto 8px; border-radius: 50%; display: grid; place-items: center; font-size: 15px; background: rgba(100, 116, 139, .15); }
        .cd-step.done, .cd-step.current { opacity: 1; }
        .cd-step.done::before, .cd-step.current::before { background: #2563eb; }
        .cd-step.done .cd-step-dot { background: #2563eb; color: #fff; }
        .cd-step.current .cd-step-dot { background: #2563eb; color: #fff; box-shadow: 0 0 0 6px rgba(37, 99, 235, .18); }
        .cd-steps.is-closed .cd-step .cd-step-dot { background: #16a34a; color: #fff; }
        .cd-steps.is-closed .cd-step::before { background: #16a34a; }
        .cd-steps.is-closed .cd-step.current .cd-step-dot { box-shadow: 0 0 0 6px rgba(22, 163, 74, .18); }
        .cd-steps.is-rejected .cd-step.current .cd-step-dot { background: #dc2626; box-shadow: 0 0 0 6px rgba(220, 38, 38, .15); }
        .cd-steps.is-rejected .cd-step.current::before { background: #dc2626; }
        .cd-status-note { display: flex; gap: 9px; align-items: flex-start; margin-top: 16px; padding: 12px 14px; border-radius: 12px; background: rgba(100, 116, 139, .08); font-size: 13px; }

        /* Isi */
        .cd-grid { display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr); gap: 20px; margin-top: 20px; align-items: start; }
        @media (max-width: 991px) { .cd-grid { grid-template-columns: 1fr; } }
        .cd-section-title { margin: 0 0 10px; font-size: 13px; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; opacity: .6; }
        .cd-desc { margin: 0; white-space: pre-wrap; font-size: 14px; line-height: 1.7; }
        .cd-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px; }
        .cd-chip { display: inline-flex; align-items: center; gap: 6px; padding: 6px 11px; border-radius: 999px; font-size: 12.5px; background: rgba(37, 99, 235, .08); }
        .cd-chip b { font-weight: 700; }
        .cd-evidence { display: block; margin-top: 10px; }
        .cd-evidence img { max-width: 100%; max-height: 380px; border-radius: 14px; border: 1px solid rgba(100, 116, 139, .2); }

        .cd-info { list-style: none; margin: 0; padding: 0; display: grid; gap: 12px; }
        .cd-info li { display: flex; justify-content: space-between; gap: 12px; font-size: 13.5px; padding-bottom: 12px; border-bottom: 1px solid rgba(100, 116, 139, .14); }
        .cd-info li:last-child { border-bottom: 0; padding-bottom: 0; }
        .cd-info span { opacity: .65; }
        .cd-info strong { text-align: right; font-weight: 700; }
        .cd-prio { display: inline-flex; padding: 3px 10px; border-radius: 999px; font-size: 12px; }
        .cd-prio.critical { background: rgba(220, 38, 38, .12); color: #b91c1c; }
        .cd-prio.high { background: rgba(234, 88, 12, .12); color: #c2410c; }
        .cd-prio.medium { background: rgba(37, 99, 235, .12); color: #1d4ed8; }
        .cd-prio.low { background: rgba(100, 116, 139, .14); }

        /* Riwayat */
        .cd-timeline { list-style: none; margin: 6px 0 0; padding: 0; }
        .cd-tl-item { position: relative; display: flex; gap: 14px; padding-bottom: 22px; }
        .cd-tl-item:not(:last-child)::before { content: ""; position: absolute; top: 36px; bottom: 0; left: 17px; width: 2px; background: rgba(100, 116, 139, .2); }
        .cd-tl-dot { flex: none; width: 36px; height: 36px; border-radius: 50%; display: grid; place-items: center; font-size: 14px; color: #fff; background: #64748b; }
        .cd-tl-dot.open { background: #ea580c; }
        .cd-tl-dot.process { background: #2563eb; }
        .cd-tl-dot.closed { background: #16a34a; }
        .cd-tl-dot.rejected { background: #dc2626; }
        .cd-tl-dot.note { background: #7c3aed; }
        .cd-tl-item.is-latest .cd-tl-dot { box-shadow: 0 0 0 5px rgba(37, 99, 235, .16); }
        .cd-tl-body { flex: 1; min-width: 0; padding-top: 6px; }
        .cd-tl-text { font-size: 14px; font-weight: 600; line-height: 1.5; }
        .cd-tl-meta { margin-top: 4px; font-size: 12px; opacity: .6; }
        .cd-tl-new { display: inline-block; margin-left: 6px; padding: 1px 8px; border-radius: 999px; font-size: 11px; font-weight: 800; background: rgba(37, 99, 235, .12); color: #1d4ed8; vertical-align: middle; }

        .cd-actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 20px; }
    </style>
</head>

<body class="dashboard-page">
<div class="customer-layout">

    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <!-- ===================== SIDEBAR ===================== -->
    <aside class="sidebar" id="sidebar">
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

        <div class="sidebar-scroll">
            <div class="menu-section">
                <div class="menu-label">UTAMA</div>
                <a href="dashboard.php" class="menu-item"><span class="menu-icon"><i class="bi bi-grid-fill"></i></span><span class="menu-text">Dashboard</span></a>
                <a href="usage.php" class="menu-item"><span class="menu-icon"><i class="bi bi-router-fill"></i></span><span class="menu-text">Internet Saya</span></a>
                <a href="packages.php" class="menu-item"><span class="menu-icon"><i class="bi bi-box-seam-fill"></i></span><span class="menu-text">Paket Internet</span></a>
                <a href="billing.php" class="menu-item"><span class="menu-icon"><i class="bi bi-receipt-cutoff"></i></span><span class="menu-text">Tagihan Saya</span></a>
                <a href="speedtest.php" class="menu-item"><span class="menu-icon"><i class="bi bi-speedometer2"></i></span><span class="menu-text">Speed Test</span></a>
                <a href="complaint.php" class="menu-item active" aria-current="page">
                    <span class="menu-icon"><i class="bi bi-tools"></i></span>
                    <span class="menu-text">Laporan Gangguan</span>
                    <?php if ($totalGangguan > 0): ?><span class="menu-badge"><?= $totalGangguan ?></span><?php endif; ?>
                </a>
                <a href="network_status.php" class="menu-item"><span class="menu-icon"><i class="bi bi-globe2"></i></span><span class="menu-text">Status Jaringan</span></a>
                <a href="chat.php" class="menu-item"><span class="menu-icon"><i class="bi bi-chat-dots-fill"></i></span><span class="menu-text">Bantuan / Live Chat</span></a>
            </div>

            <div class="menu-section">
                <div class="menu-label">LAYANAN</div>
                <?php if ($statusLangganan === 'belum_berlangganan'): ?>
                    <a href="../paket.php?mode=direct" class="menu-item"><span class="menu-icon"><i class="bi bi-box-seam-fill"></i></span><span class="menu-text">Pilih Paket</span></a>
                <?php elseif ($statusLangganan === 'pending'): ?>
                    <a href="installation.php" class="menu-item"><span class="menu-icon"><i class="bi bi-hammer"></i></span><span class="menu-text">Status Pemasangan</span></a>
                <?php elseif ($statusLangganan === 'active'): ?>
                    <a href="service_request.php" class="menu-item"><span class="menu-icon"><i class="bi bi-plus-circle-fill"></i></span><span class="menu-text">Layanan Tambahan</span></a>
                <?php endif; ?>
            </div>

            <div class="menu-section">
                <div class="menu-label">AKUN</div>
                <a href="profile.php" class="menu-item"><span class="menu-icon"><i class="bi bi-person-circle"></i></span><span class="menu-text">Profile Saya</span></a>
                <a href="notifikasi.php" class="menu-item"><span class="menu-icon"><i class="bi bi-bell-fill"></i></span><span class="menu-text">Notifikasi</span></a>
                <a href="../logout.php" class="menu-item logout-item"><span class="menu-icon"><i class="bi bi-box-arrow-right"></i></span><span class="menu-text">Logout</span></a>
            </div>
        </div>

        <div class="sidebar-user">
            <div class="sidebar-user-avatar"><?= cdE($avatar) ?></div>
            <div class="sidebar-user-info">
                <strong><?= cdE($nama) ?></strong>
                <span>ID pelanggan #<?= $customerId ?></span>
            </div>
            <i class="bi bi-three-dots"></i>
        </div>
    </aside>

    <!-- ===================== MAIN ===================== -->
    <main class="main-content">

        <header class="topbar">
            <div class="topbar-left">
                <button type="button" class="mobile-menu-button" id="mobileMenuButton" aria-label="Buka menu">
                    <i class="bi bi-list"></i>
                </button>
                <div>
                    <div class="breadcrumb-text">
                        Customer Portal <span>/</span> Laporan Gangguan <span>/</span> <?= cdE($ticket) ?>
                    </div>
                    <h1>Detail Laporan</h1>
                </div>
            </div>
            <div class="topbar-right">
                <button type="button" class="theme-toggle" id="themeToggle" aria-label="Aktifkan tema gelap" aria-pressed="false" title="Ganti tema">
                    <i class="bi bi-moon-stars" id="themeToggleIcon"></i>
                </button>
                <a href="notifikasi.php" class="notification-button" title="Notifikasi">
                    <i class="bi bi-bell"></i>
                    <span class="notification-count" <?= $unreadNotifications > 0 ? '' : 'hidden' ?>><?= $unreadNotifications > 99 ? '99+' : $unreadNotifications ?></span>
                </a>
                <div class="top-profile">
                    <div class="top-profile-avatar"><?= cdE($avatar) ?></div>
                    <div class="top-profile-info">
                        <strong><?= cdE($nama) ?></strong>
                        <span>ID pelanggan #<?= $customerId ?></span>
                    </div>
                    <i class="bi bi-chevron-down"></i>
                </div>
            </div>
        </header>

        <div class="dashboard-content">

            <a href="complaint.php" class="cd-back"><i class="bi bi-arrow-left"></i> Kembali ke riwayat laporan</a>

            <?php if ($flash): ?>
                <div class="cd-flash <?= ($flash['type'] ?? '') === 'error' ? 'is-error' : 'is-success' ?>" role="status">
                    <i class="bi <?= ($flash['type'] ?? '') === 'error' ? 'bi-exclamation-triangle-fill' : 'bi-check-circle-fill' ?>"></i>
                    <span><?= cdE($flash['message']) ?></span>
                </div>
            <?php endif; ?>

            <!-- ---------- KEPALA + PROGRES ---------- -->
            <section class="dashboard-card">
                <div class="cd-head">
                    <div>
                        <span class="cd-code"><i class="bi bi-ticket-perforated-fill"></i> <?= cdE($ticket) ?></span>
                        <h2 class="cd-title"><?= cdE($subject) ?></h2>
                        <div class="cd-sub"><?= cdE($categoryLabel) ?> · Dilaporkan <?= cdE(cdDate($complaint['created_at'] ?? null)) ?></div>
                    </div>
                    <span class="cd-status <?= cdE($statusClass) ?>"><i class="bi <?= cdE($statusIcon) ?>"></i> <?= cdE($statusLabel) ?></span>
                </div>

                <div class="cd-steps <?= $status === 'closed' ? 'is-closed' : ($status === 'rejected' ? 'is-rejected' : '') ?>" aria-label="Progres laporan">
                    <?php foreach ($steps as $i => [$stepLabel, $stepIcon]): ?>
                        <div class="cd-step <?= $i < $currentStep ? 'done' : ($i === $currentStep ? 'current' : '') ?>">
                            <div class="cd-step-dot"><i class="bi <?= cdE($i < $currentStep ? 'bi-check-lg' : $stepIcon) ?>"></i></div>
                            <?= cdE($stepLabel) ?>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="cd-status-note">
                    <i class="bi bi-info-circle-fill" style="color:#2563eb"></i>
                    <span><?= cdE($statusNote) ?></span>
                </div>
            </section>

            <div class="cd-grid">

                <!-- ---------- KIRI: ISI + RIWAYAT ---------- -->
                <div>
                    <section class="dashboard-card">
                        <h3 class="cd-section-title">Deskripsi gangguan</h3>
                        <p class="cd-desc"><?= cdE($descriptionMain !== '' ? $descriptionMain : '-') ?></p>

                        <?php if ($extraDetails !== []): ?>
                            <div class="cd-chips">
                                <?php foreach ($extraDetails as [$label, $value]): ?>
                                    <span class="cd-chip"><i class="bi bi-dot"></i><b><?= cdE($label) ?>:</b> <?= cdE($value) ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($hasAttachment): ?>
                            <h3 class="cd-section-title" style="margin-top:22px">Foto bukti</h3>
                            <a class="cd-evidence" href="complaint_attachment.php?id=<?= (int) $complaintId ?>" target="_blank" rel="noopener">
                                <img src="complaint_attachment.php?id=<?= (int) $complaintId ?>" alt="Foto bukti laporan" loading="lazy">
                            </a>
                        <?php endif; ?>
                    </section>

                    <section class="dashboard-card" style="margin-top:20px" aria-labelledby="cdHistoryTitle">
                        <div class="card-heading compact">
                            <div>
                                <span class="card-kicker">RIWAYAT</span>
                                <h3 id="cdHistoryTitle">Riwayat penanganan</h3>
                                <p>Setiap perkembangan laporan tercatat di sini.</p>
                            </div>
                        </div>

                        <ol class="cd-timeline">
                            <?php $lastIndex = count($histories) - 1; ?>
                            <?php foreach ($histories as $i => $history): ?>
                                <?php [$evIcon, $evClass] = cdEventStyle($history); ?>
                                <li class="cd-tl-item <?= $i === $lastIndex ? 'is-latest' : '' ?>">
                                    <div class="cd-tl-dot <?= cdE($evClass) ?>"><i class="bi <?= cdE($evIcon) ?>"></i></div>
                                    <div class="cd-tl-body">
                                        <div class="cd-tl-text">
                                            <?= cdE($history['description'] ?? '') ?>
                                            <?php if ($i === $lastIndex && $lastIndex > 0): ?><span class="cd-tl-new">Terbaru</span><?php endif; ?>
                                        </div>
                                        <div class="cd-tl-meta">
                                            <?= cdE(cdDate($history['created_at'] ?? null)) ?>
                                            <?php if (trim((string) ($history['actor_name'] ?? '')) !== ''): ?>
                                                · <?= cdE($history['actor_name']) ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    </section>
                </div>

                <!-- ---------- KANAN: INFO ---------- -->
                <aside>
                    <section class="dashboard-card">
                        <h3 class="cd-section-title">Informasi laporan</h3>
                        <ul class="cd-info">
                            <li><span>Nomor tiket</span><strong><?= cdE($ticket) ?></strong></li>
                            <li><span>Jenis gangguan</span><strong><?= cdE($categoryLabel) ?></strong></li>
                            <li><span>Prioritas</span><strong><span class="cd-prio <?= cdE($priorityClass) ?>"><?= cdE($priorityLabel) ?></span></strong></li>
                            <li><span>Status</span><strong><?= cdE($statusLabel) ?></strong></li>
                            <li><span>Dilaporkan</span><strong><?= cdE(cdDate($complaint['created_at'] ?? null)) ?></strong></li>
                            <li><span>Update terakhir</span><strong><?= cdE(cdDate($lastUpdate)) ?></strong></li>
                        </ul>

                        <div class="cd-actions">
                            <?php if ($status === 'closed' && $canReport): ?>
                                <a href="complaint_create.php?category=<?= cdE($categoryKey) ?>" class="cp-create"><i class="bi bi-arrow-repeat"></i> Masih terjadi? Lapor lagi</a>
                            <?php endif; ?>
                            <a href="chat.php?topic=complaint&amp;ticket=<?= urlencode($ticket) ?>" class="cp-link">Chat Technical Support <i class="bi bi-arrow-right"></i></a>
                        </div>
                    </section>
                </aside>

            </div>

            <footer class="dashboard-footer">
                <span>© <?= date('Y') ?> YESNET</span>
                <span>Customer Portal</span>
            </footer>
        </div>
    </main>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('sidebarOverlay');
    const open = function () { if (sidebar) { sidebar.classList.add('show'); overlay && overlay.classList.add('show'); document.body.classList.add('sidebar-open'); } };
    const close = function () { if (sidebar) { sidebar.classList.remove('show'); overlay && overlay.classList.remove('show'); document.body.classList.remove('sidebar-open'); } };
    document.getElementById('mobileMenuButton')?.addEventListener('click', open);
    document.getElementById('sidebarClose')?.addEventListener('click', close);
    overlay?.addEventListener('click', close);

    const toggle = document.getElementById('themeToggle');
    const icon = document.getElementById('themeToggleIcon');
    function applyTheme(theme) {
        const dark = theme === 'dark';
        document.body.dataset.theme = dark ? 'dark' : 'light';
        toggle?.setAttribute('aria-pressed', dark ? 'true' : 'false');
        toggle?.setAttribute('aria-label', dark ? 'Aktifkan tema terang' : 'Aktifkan tema gelap');
        if (icon) { icon.className = dark ? 'bi bi-sun' : 'bi bi-moon-stars'; }
    }
    try { applyTheme(localStorage.getItem('yesnet-customer-theme') || 'light'); } catch (e) { applyTheme('light'); }
    toggle?.addEventListener('click', function () {
        const next = document.body.dataset.theme === 'dark' ? 'light' : 'dark';
        applyTheme(next);
        try { localStorage.setItem('yesnet-customer-theme', next); } catch (e) {}
    });
});
</script>
</body>
</html>