<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| YESNET - PORTAL TEKNISI : BOOTSTRAP
|--------------------------------------------------------------------------
| File    : teknisi/inc/init.php
| Dipakai : semua halaman di folder teknisi/
|
| Urutan include PENTING:
|   1. config/auth.php  (mendefinisikan requireRole versi lengkap)
|   2. config/app.php   (requireRole di sini dibungkus function_exists,
|                        jadi otomatis dilewati -> tidak bentrok)
| Jika urutannya dibalik, PHP berhenti dengan
| "Cannot redeclare requireRole()" (HTTP 500).
|--------------------------------------------------------------------------
*/

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../inc/complaint.php';

requireRole('teknisi');

header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$technicianId = (int) ($_SESSION['user_id'] ?? 0);
$namaTeknisi  = trim((string) ($_SESSION['nama'] ?? ''));

if ($namaTeknisi === '') {
    http_response_code(403);
    exit('Data akun teknisi tidak lengkap. Hubungi admin YESNET.');
}

/*
|--------------------------------------------------------------------------
| KONSTANTA TAMPILAN
|--------------------------------------------------------------------------
*/

const TK_INSTALL_STATUS = [
    'dijadwalkan' => ['Terjadwal', 'info', 'bi-calendar-check'],
    'proses'      => ['Sedang dikerjakan', 'warn', 'bi-tools'],
    'selesai'     => ['Selesai', 'ok', 'bi-check-circle-fill'],
];

const TK_COMPLAINT_TONE = [
    'pending'              => 'muted',
    'in_progress'          => 'warn',
    'waiting_confirmation' => 'info',
    'resolved'             => 'ok',
    'rejected'             => 'bad',
];

const TK_COMPLAINT_LABEL = [
    'pending'              => 'Menunggu',
    'in_progress'          => 'Sedang ditangani',
    'waiting_confirmation' => 'Menunggu konfirmasi',
    'resolved'             => 'Selesai',
    'rejected'             => 'Ditolak',
];

const TK_PRIORITY = [
    'low'      => ['Rendah', 'muted'],
    'medium'   => ['Sedang', 'info'],
    'high'     => ['Tinggi', 'warn'],
    'urgent'   => ['Darurat', 'bad'],
    'critical' => ['Darurat', 'bad'],
];

/*
|--------------------------------------------------------------------------
| HELPER UMUM
|--------------------------------------------------------------------------
*/

function tk_flash(string $type, string $message): void
{
    $_SESSION['tk_flash'] = ['type' => $type, 'msg' => $message];
}

function tk_take_flash(): ?array
{
    $flash = $_SESSION['tk_flash'] ?? null;
    unset($_SESSION['tk_flash']);
    return is_array($flash) ? $flash : null;
}

/** Halaman tujuan setelah POST: hanya halaman di folder teknisi. */
function tk_return_url(string $fallback): string
{
    $target = (string) ($_POST['return'] ?? '');
    if (preg_match('/^[a-z_]+\.php(\?[a-z_]+=[A-Za-z0-9_-]+(&[a-z_]+=[A-Za-z0-9_-]+)*)?$/', $target)) {
        return $target;
    }
    return $fallback;
}

function tk_redirect(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function tk_table_exists(mysqli $conn, string $table): bool
{
    static $cache = [];
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        return false;
    }
    if (!array_key_exists($table, $cache)) {
        try {
            $res = $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($table) . "'");
            $cache[$table] = $res && $res->num_rows > 0;
        } catch (Throwable $e) {
            $cache[$table] = false;
        }
    }
    return $cache[$table];
}

function tk_cols(mysqli $conn, string $table): array
{
    if (!tk_table_exists($conn, $table)) {
        return [];
    }
    try {
        return ynTableColumns($conn, $table);
    } catch (Throwable $e) {
        error_log('[TEKNISI] SHOW COLUMNS ' . $table . ': ' . $e->getMessage());
        return [];
    }
}

/**
 * Daftar kolom SELECT yang aman: kolom yang tidak ada diganti NULL,
 * sehingga perbedaan struktur tabel tidak membuat halaman error.
 */
function tk_select(mysqli $conn, string $table, string $alias, array $columns): string
{
    $have = tk_cols($conn, $table);
    $parts = [];
    foreach ($columns as $col) {
        $parts[] = in_array($col, $have, true)
            ? "{$alias}.`{$col}` AS {$alias}_{$col}"
            : "NULL AS {$alias}_{$col}";
    }
    return implode(",\n           ", $parts);
}

function tk_date(?string $value, bool $withTime = false): string
{
    $value = trim((string) $value);
    if ($value === '' || str_starts_with($value, '0000')) {
        return '-';
    }
    $ts = strtotime($value);
    if ($ts === false) {
        return $value;
    }
    $bulan = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $out = date('j', $ts) . ' ' . $bulan[(int) date('n', $ts)] . ' ' . date('Y', $ts);
    $hasTime = $withTime && date('H:i', $ts) !== '00:00';
    return $hasTime ? $out . ', ' . date('H:i', $ts) : $out;
}

function tk_day_label(?string $value): string
{
    $value = trim((string) $value);
    if ($value === '') {
        return '';
    }
    $ts = strtotime($value);
    if ($ts === false) {
        return '';
    }
    $d = date('Y-m-d', $ts);
    if ($d === date('Y-m-d')) {
        return 'Hari ini';
    }
    if ($d === date('Y-m-d', strtotime('+1 day'))) {
        return 'Besok';
    }
    if ($d === date('Y-m-d', strtotime('-1 day'))) {
        return 'Kemarin';
    }
    return '';
}

function tk_is_today(?string $value): bool
{
    $ts = strtotime(trim((string) $value));
    return $ts !== false && date('Y-m-d', $ts) === date('Y-m-d');
}

function tk_phone_wa(?string $phone): string
{
    $digits = preg_replace('/\D/', '', (string) $phone);
    if ($digits === '') {
        return '';
    }
    if (str_starts_with($digits, '0')) {
        $digits = '62' . substr($digits, 1);
    } elseif (str_starts_with($digits, '8')) {
        $digits = '62' . $digits;
    }
    return $digits;
}

function tk_maps_url(?string $address, $lat = null, $lng = null): string
{
    if (is_numeric($lat) && is_numeric($lng) && ((float) $lat !== 0.0 || (float) $lng !== 0.0)) {
        return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($lat . ',' . $lng);
    }
    $address = trim((string) $address);
    return $address === '' ? '' : 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($address);
}

function tk_install_status(?string $status): array
{
    $key = strtolower(trim((string) $status));
    if (isset(TK_INSTALL_STATUS[$key])) {
        return [$key, ...TK_INSTALL_STATUS[$key]];
    }
    $label = $key === '' ? 'Belum ada status' : ucwords(str_replace('_', ' ', $key));
    return [$key, $label, 'muted', 'bi-circle'];
}

function tk_badge(string $label, string $tone, string $icon = ''): string
{
    $i = $icon !== '' ? '<i class="bi ' . e($icon) . '" aria-hidden="true"></i>' : '';
    return '<span class="tk-badge tk-badge--' . e($tone) . '">' . $i . e($label) . '</span>';
}

function tk_complaint_badge(string $status): string
{
    $s = yesnetComplaintStatus($status);
    return tk_badge(TK_COMPLAINT_LABEL[$s] ?? ucfirst($s), TK_COMPLAINT_TONE[$s] ?? 'muted');
}

function tk_priority_badge(?string $priority): string
{
    $p = strtolower(trim((string) $priority));
    if (!isset(TK_PRIORITY[$p])) {
        return '';
    }
    [$label, $tone] = TK_PRIORITY[$p];
    return tk_badge('Prioritas ' . $label, $tone, 'bi-flag-fill');
}

function tk_initials(string $name): string
{
    $words = preg_split('/\s+/', trim($name)) ?: [];
    $out = '';
    foreach (array_slice($words, 0, 2) as $w) {
        $out .= mb_strtoupper(mb_substr($w, 0, 1));
    }
    return $out !== '' ? $out : 'T';
}

/*
|--------------------------------------------------------------------------
| DATA: INSTALASI YANG DITUGASKAN
|--------------------------------------------------------------------------
| Penugasan instalasi memakai kolom instalasi.teknisi = nama teknisi
| (sama seperti dashboard teknisi sebelumnya).
*/

function tk_installations(mysqli $conn, string $namaTeknisi, ?int $onlyPengajuanId = null): array
{
    if (!tk_table_exists($conn, 'instalasi')) {
        return [];
    }

    $select = [tk_select($conn, 'instalasi', 'i', [
        'id_pengajuan', 'id_customer', 'alamat', 'tanggal_jadwal', 'status', 'teknisi',
        'tanggal_pemasangan', 'latitude', 'longitude', 'catatan', 'kode_instalasi', 'id_paket',
    ])];
    $joins = '';

    $custCols = tk_cols($conn, 'customers');
    if ($custCols !== [] && in_array('id', $custCols, true)) {
        $select[] = tk_select($conn, 'customers', 'c', ['nama', 'telephone', 'email', 'cid', 'paket_id', 'alamat']);
        $joins .= "\n    LEFT JOIN customers c ON c.id = i.id_customer";
    } else {
        $select[] = 'NULL AS c_nama, NULL AS c_telephone, NULL AS c_email, NULL AS c_cid, NULL AS c_paket_id, NULL AS c_alamat';
    }

    $pgCols = tk_cols($conn, 'pengajuan_pemasangan');
    if ($pgCols !== [] && in_array('id', $pgCols, true)) {
        $select[] = tk_select($conn, 'pengajuan_pemasangan', 'p', [
            'nomor_pengajuan', 'paket_id', 'telephone', 'alamat_pemasangan', 'jadwal_pemasangan',
            'status', 'patokan', 'catatan', 'latitude', 'longitude',
        ]);
        $joins .= "\n    LEFT JOIN pengajuan_pemasangan p ON p.id = i.id_pengajuan";
    } else {
        $select[] = 'NULL AS p_nomor_pengajuan, NULL AS p_paket_id, NULL AS p_telephone, NULL AS p_alamat_pemasangan,
                     NULL AS p_jadwal_pemasangan, NULL AS p_status, NULL AS p_patokan, NULL AS p_catatan,
                     NULL AS p_latitude, NULL AS p_longitude';
    }

    $sql = "SELECT " . implode(",\n           ", $select) . "\n    FROM instalasi i" . $joins
        . "\n    WHERE i.teknisi = ?"
        . ($onlyPengajuanId !== null ? ' AND i.id_pengajuan = ?' : '')
        . (in_array('tanggal_jadwal', tk_cols($conn, 'instalasi'), true) ? "\n    ORDER BY i.tanggal_jadwal DESC" : '');

    $stmt = $conn->prepare($sql);
    if ($onlyPengajuanId !== null) {
        $stmt->bind_param('si', $namaTeknisi, $onlyPengajuanId);
    } else {
        $stmt->bind_param('s', $namaTeknisi);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $paketIds = [];
    foreach ($rows as &$r) {
        $r['paket_ref'] = (int) ($r['i_id_paket'] ?: ($r['p_paket_id'] ?: $r['c_paket_id']));
        $r['alamat_view'] = trim((string) ($r['i_alamat'] ?: ($r['p_alamat_pemasangan'] ?: $r['c_alamat'])));
        $r['telepon_view'] = trim((string) ($r['c_telephone'] ?: $r['p_telephone']));
        $r['lat'] = $r['i_latitude'] ?? $r['p_latitude'];
        $r['lng'] = $r['i_longitude'] ?? $r['p_longitude'];
        $r['nomor_view'] = trim((string) ($r['p_nomor_pengajuan'] ?: $r['i_kode_instalasi']));
        if ($r['nomor_view'] === '') {
            $r['nomor_view'] = '#' . (int) $r['i_id_pengajuan'];
        }
        if ($r['paket_ref'] > 0) {
            $paketIds[$r['paket_ref']] = true;
        }
    }
    unset($r);

    $paket = tk_paket_map($conn, array_keys($paketIds));
    foreach ($rows as &$r) {
        $r['paket_view'] = $paket[$r['paket_ref']] ?? '';
    }
    unset($r);

    return $rows;
}

/** Nama + kecepatan paket diambil dari tabel paket_wifi (tidak dikarang). */
function tk_paket_map(mysqli $conn, array $ids): array
{
    $ids = array_values(array_filter(array_map('intval', $ids), fn ($v) => $v > 0));
    $cols = tk_cols($conn, 'paket_wifi');
    if ($ids === [] || !in_array('id', $cols, true) || !in_array('nama_paket', $cols, true)) {
        return [];
    }
    $speedCol = in_array('speed_mbps', $cols, true) ? 'speed_mbps' : (in_array('kecepatan', $cols, true) ? 'kecepatan' : null);
    $sql = 'SELECT id, nama_paket' . ($speedCol ? ", `{$speedCol}` AS speed" : ', NULL AS speed')
        . ' FROM paket_wifi WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    try {
        $stmt = $conn->prepare($sql);
        $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
        $stmt->execute();
        $res = $stmt->get_result();
        $map = [];
        while ($row = $res->fetch_assoc()) {
            $speed = trim((string) $row['speed']);
            if ($speed !== '' && is_numeric($speed)) {
                $speed .= ' Mbps';
            }
            $map[(int) $row['id']] = trim($row['nama_paket'] . ($speed !== '' ? ' · ' . $speed : ''));
        }
        $stmt->close();
        return $map;
    } catch (Throwable $e) {
        error_log('[TEKNISI] Paket: ' . $e->getMessage());
        return [];
    }
}

/*
|--------------------------------------------------------------------------
| DATA: COMPLAINT YANG DITUGASKAN
|--------------------------------------------------------------------------
*/

function tk_complaints(mysqli $conn, int $technicianId, string $scope = 'active', ?int $onlyId = null): array
{
    if (!tk_table_exists($conn, 'complaint')) {
        return [];
    }

    $hasAttach = tk_table_exists($conn, 'complaint_attachments');
    $custCols = tk_cols($conn, 'customers');

    $select = tk_select($conn, 'complaint', 'k', [
        'id', 'complaint_code', 'category', 'subject', 'description', 'priority', 'status', 'created_at',
    ]);
    $select .= ",\n           " . ($custCols !== []
        ? tk_select($conn, 'customers', 'c', ['nama', 'telephone', 'email', 'alamat', 'cid'])
        : 'NULL AS c_nama, NULL AS c_telephone, NULL AS c_email, NULL AS c_alamat, NULL AS c_cid');
    $select .= ",\n           " . ($hasAttach
        ? 'EXISTS(SELECT 1 FROM complaint_attachments a WHERE a.complaint_id = k.id) AS has_attachment'
        : '0 AS has_attachment');

    $where = 'k.assigned_user_id = ?';
    if ($onlyId !== null) {
        $where .= ' AND k.id = ?';
    } elseif ($scope === 'active') {
        $where .= " AND k.status NOT IN ('resolved', 'rejected')";
    } elseif ($scope === 'done') {
        $where .= " AND k.status IN ('resolved', 'rejected')";
    }

    $order = in_array('created_at', tk_cols($conn, 'complaint'), true)
        ? ($scope === 'active' ? 'k.created_at ASC' : 'k.created_at DESC')
        : 'k.id DESC';

    $sql = "SELECT {$select}
            FROM complaint k
            " . ($custCols !== [] ? 'LEFT JOIN customers c ON c.id = k.id_customer' : '') . "
            WHERE {$where}
            ORDER BY {$order}";

    $stmt = $conn->prepare($sql);
    if ($onlyId !== null) {
        $stmt->bind_param('ii', $technicianId, $onlyId);
    } else {
        $stmt->bind_param('i', $technicianId);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

function tk_complaint_history(mysqli $conn, int $complaintId): array
{
    if (!tk_table_exists($conn, 'complaint_histories')) {
        return [];
    }
    $stmt = $conn->prepare("
        SELECT actor_name, event_type, description, old_status, new_status, created_at
        FROM complaint_histories
        WHERE complaint_id = ?
        ORDER BY created_at ASC, id ASC
    ");
    $stmt->bind_param('i', $complaintId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/*
|--------------------------------------------------------------------------
| DATA: SURVEI PERLUASAN JARINGAN
|--------------------------------------------------------------------------
*/

function tk_surveys_pending(mysqli $conn): array
{
    if (!tk_table_exists($conn, 'coverage_expansion_requests')) {
        return [];
    }
    $select = tk_select($conn, 'coverage_expansion_requests', 'r', [
        'id', 'nomor_pengajuan', 'nama', 'telepon', 'email', 'alamat', 'kelurahan', 'kecamatan',
        'patokan', 'latitude', 'longitude', 'maps_url', 'catatan', 'catatan_admin', 'status', 'created_at',
    ]);
    $res = $conn->query("
        SELECT {$select}
        FROM coverage_expansion_requests r
        WHERE r.status = 'perlu_survei'
        ORDER BY r.created_at ASC
    ");
    return $res->fetch_all(MYSQLI_ASSOC);
}

function tk_surveys_mine(mysqli $conn, int $technicianId, int $limit = 30): array
{
    $cols = tk_cols($conn, 'coverage_expansion_requests');
    if (!in_array('surveyed_by', $cols, true)) {
        return [];
    }
    $select = tk_select($conn, 'coverage_expansion_requests', 'r', [
        'id', 'nomor_pengajuan', 'nama', 'alamat', 'status', 'catatan_teknisi', 'surveyed_at',
    ]);
    $order = in_array('surveyed_at', $cols, true) ? 'r.surveyed_at DESC' : 'r.id DESC';
    $stmt = $conn->prepare("
        SELECT {$select}
        FROM coverage_expansion_requests r
        WHERE r.surveyed_by = ?
        ORDER BY {$order}
        LIMIT {$limit}
    ");
    $stmt->bind_param('i', $technicianId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/*
|--------------------------------------------------------------------------
| PROSES AKSI (POST)
|--------------------------------------------------------------------------
| Logika perubahan data SAMA dengan dashboard teknisi sebelumnya:
| - instalasi: start (dijadwalkan -> proses), complete (proses -> selesai
|   + pengajuan_pemasangan.status = 'installed')
| - complaint_update: status in_progress / waiting_confirmation / resolved
|   + riwayat ke complaint_histories
| - approve_expansion / reject_expansion: hasil survei coverage
| Setiap halaman memanggil tk_handle_post() sebelum menampilkan HTML.
*/

function tk_handle_post(mysqli $conn, int $technicianId, string $namaTeknisi, string $fallback): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }

    $back = tk_return_url($fallback);
    $action = (string) ($_POST['action'] ?? '');

    if (!csrf_ok()) {
        tk_flash('error', 'Sesi kedaluwarsa. Muat ulang halaman lalu coba lagi.');
        tk_redirect($back);
    }

    if ($action === 'complaint_update') {
        tk_action_complaint($conn, $technicianId);
    } elseif (in_array($action, ['approve_expansion', 'reject_expansion'], true)) {
        tk_action_survey($conn, $technicianId, $action);
    } elseif (in_array($action, ['start', 'complete'], true)) {
        tk_action_installation($conn, $namaTeknisi, $action);
    } else {
        tk_flash('error', 'Permintaan perubahan status tidak valid.');
    }

    tk_redirect($back);
}

function tk_action_installation(mysqli $conn, string $namaTeknisi, string $action): void
{
    $pengajuanId = filter_input(INPUT_POST, 'id_pengajuan', FILTER_VALIDATE_INT);
    if (!$pengajuanId) {
        tk_flash('error', 'Permintaan perubahan status tidak valid.');
        return;
    }

    try {
        $conn->begin_transaction();
        $stmt = $conn->prepare("
            SELECT status
            FROM instalasi
            WHERE id_pengajuan = ? AND teknisi = ?
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->bind_param('is', $pengajuanId, $namaTeknisi);
        $stmt->execute();
        $installation = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $expectedStatus = $action === 'start' ? 'dijadwalkan' : 'proses';
        if (!$installation || $installation['status'] !== $expectedStatus) {
            throw new RuntimeException('Installation is not assigned or cannot change from its current state.');
        }

        if ($action === 'start') {
            $stmt = $conn->prepare("
                UPDATE instalasi SET status = 'proses'
                WHERE id_pengajuan = ? AND teknisi = ? AND status = 'dijadwalkan'
            ");
            $stmt->bind_param('is', $pengajuanId, $namaTeknisi);
            $stmt->execute();
            $stmt->close();
        } else {
            $stmt = $conn->prepare("
                UPDATE instalasi
                SET status = 'selesai', tanggal_pemasangan = NOW()
                WHERE id_pengajuan = ? AND teknisi = ? AND status = 'proses'
            ");
            $stmt->bind_param('is', $pengajuanId, $namaTeknisi);
            $stmt->execute();
            $stmt->close();

            $stmt = $conn->prepare("
                UPDATE pengajuan_pemasangan
                SET status = 'installed'
                WHERE id = ?
            ");
            $stmt->bind_param('i', $pengajuanId);
            $stmt->execute();
            $stmt->close();
        }

        $conn->commit();
        tk_flash('success', $action === 'start'
            ? 'Pekerjaan dimulai. Status instalasi: sedang dikerjakan.'
            : 'Pemasangan selesai. Terima kasih, data sudah tersimpan.');
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $rollbackError) {
            error_log('Technician installation rollback failed: ' . $rollbackError->getMessage());
        }
        error_log('Technician installation update failed: ' . $e->getMessage());
        tk_flash('error', 'Status instalasi gagal diperbarui. Pastikan pekerjaan masih ditugaskan kepada Anda.');
    }
}

function tk_action_complaint(mysqli $conn, int $technicianId): void
{
    $complaintId = filter_input(INPUT_POST, 'complaint_id', FILTER_VALIDATE_INT);
    $statusInput = $_POST['complaint_status'] ?? '';
    $noteInput = $_POST['complaint_note'] ?? '';
    $complaintStatus = is_string($statusInput) ? $statusInput : '';
    $complaintNote = is_string($noteInput) ? trim($noteInput) : '';
    $noteLength = preg_match_all('/./us', $complaintNote);

    if (
        !is_string($statusInput) || !is_string($noteInput)
        || !$complaintId || $complaintId < 1
        || !in_array($complaintStatus, ['in_progress', 'waiting_confirmation', 'resolved'], true)
        || $noteLength === false || $noteLength > 2000
    ) {
        tk_flash('error', 'Data penanganan laporan tidak valid.');
        return;
    }

    try {
        $conn->begin_transaction();
        $stmt = $conn->prepare("
            SELECT status
            FROM complaint
            WHERE id = ? AND assigned_user_id = ?
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->bind_param('ii', $complaintId, $technicianId);
        $stmt->execute();
        $assignedComplaint = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$assignedComplaint) {
            throw new InvalidArgumentException('Laporan tidak ditugaskan kepada akun Anda.');
        }

        $oldStatus = yesnetComplaintStatus((string) $assignedComplaint['status']);
        $stmt = $conn->prepare('UPDATE complaint SET status = ? WHERE id = ? AND assigned_user_id = ?');
        $stmt->bind_param('sii', $complaintStatus, $complaintId, $technicianId);
        $stmt->execute();
        $stmt->close();

        $technicianName = trim((string) ($_SESSION['nama'] ?? 'Teknisi')) ?: 'Teknisi';
        if ($oldStatus !== $complaintStatus) {
            yesnetComplaintAddHistory(
                $conn,
                $complaintId,
                $technicianId,
                $technicianName,
                $complaintStatus === 'resolved' ? 'resolved' : 'status_changed',
                $complaintStatus === 'resolved'
                    ? 'Teknisi menyelesaikan laporan.'
                    : 'Teknisi mengubah status menjadi ' . YESNET_COMPLAINT_STATUSES[$complaintStatus] . '.',
                $oldStatus,
                $complaintStatus
            );
        }
        if ($complaintNote !== '') {
            yesnetComplaintAddHistory(
                $conn,
                $complaintId,
                $technicianId,
                $technicianName,
                'note',
                $complaintNote
            );
        }
        $conn->commit();
        tk_flash('success', $complaintStatus === 'resolved'
            ? 'Laporan ditandai selesai.'
            : 'Perkembangan laporan tersimpan.');
    } catch (InvalidArgumentException $e) {
        try {
            $conn->rollback();
        } catch (Throwable $rollbackError) {
            error_log('Technician complaint rollback failed: ' . $rollbackError->getMessage());
        }
        tk_flash('error', $e->getMessage());
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $rollbackError) {
            error_log('Technician complaint rollback failed: ' . $rollbackError->getMessage());
        }
        error_log('Technician complaint update failed: ' . $e->getMessage());
        tk_flash('error', 'Laporan gagal diperbarui. Pastikan laporan masih ditugaskan kepada Anda.');
    }
}

function tk_action_survey(mysqli $conn, int $technicianId, string $action): void
{
    $coverageRequestId = filter_input(INPUT_POST, 'coverage_request_id', FILTER_VALIDATE_INT);
    $surveyNote = trim((string) ($_POST['survey_note'] ?? ''));
    $surveyLength = preg_match_all('/./us', $surveyNote);

    if (!$coverageRequestId || $surveyLength === false || $surveyLength > 500) {
        tk_flash('error', 'Data hasil survei tidak valid.');
        return;
    }

    $decision = $action === 'approve_expansion' ? 'disetujui' : 'ditolak';
    try {
        $stmt = $conn->prepare("
            UPDATE coverage_expansion_requests
            SET status = ?, catatan_teknisi = ?, surveyed_by = ?, surveyed_at = NOW()
            WHERE id = ? AND status = 'perlu_survei'
        ");
        $stmt->bind_param('ssii', $decision, $surveyNote, $technicianId, $coverageRequestId);
        $stmt->execute();
        $changed = $stmt->affected_rows;
        $stmt->close();

        if ($changed !== 1) {
            throw new RuntimeException('Coverage request is not waiting for a technician survey.');
        }
        tk_flash('success', $decision === 'disetujui'
            ? 'Hasil survei tersimpan: lokasi DISETUJUI.'
            : 'Hasil survei tersimpan: lokasi DITOLAK.');
    } catch (Throwable $e) {
        error_log('Technician coverage survey update failed: ' . $e->getMessage());
        tk_flash('error', 'Keputusan survei gagal disimpan. Pastikan pengajuan masih berstatus survei.');
    }
}
