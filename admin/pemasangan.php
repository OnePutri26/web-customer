<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| YESNET - ADMIN : PEMASANGAN & AKTIVASI PELANGGAN
|--------------------------------------------------------------------------
| File : admin/pemasangan.php
|
| Alur:
|   1. Pengajuan baru         -> admin "Jadwalkan & tugaskan teknisi"
|                                (membuat baris di tabel instalasi, status 'dijadwalkan')
|   2. Teknisi (portal teknisi) -> Mulai -> Selesai
|                                (instalasi.status = 'selesai', pengajuan = 'installed')
|   3. Admin "Aktifkan pelanggan"
|                                (customers.status_langganan = aktif, paket_id, pppoe_username)
|
| Halaman ini berdiri sendiri dan tidak mengubah file admin lain.
| Semua kolom opsional dicek dulu keberadaannya, jadi perbedaan struktur
| tabel tidak membuat halaman error.
|--------------------------------------------------------------------------
*/

/* Login, sesi, dan hak akses admin: sama dengan halaman admin lain.
   JANGAN memanggil session_start() di sini; sesi dimulai oleh session.php. */
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/_sidebar.php';
require_once __DIR__ . '/../config/database.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    http_response_code(500);
    exit('Koneksi database tidak tersedia.');
}

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

/*
|--------------------------------------------------------------------------
| PENGATURAN STATUS PENGAJUAN
|--------------------------------------------------------------------------
| Nilai status pengajuan_pemasangan yang ditulis halaman ini.
| Hanya ditulis jika kolom status menerima nilai tersebut (ENUM dicek otomatis).
| Ubah di sini bila halaman Status Order pelanggan memakai nilai lain.
*/
/* Nilai ini dibaca halaman Status Order pelanggan (status_order.php):
   approved = survei selesai, scheduled = terjadwal, installed = terpasang (diisi portal teknisi).
   Saat aktivasi, status pengajuan TIDAK diubah (tetap 'installed'); tahap aktif dibaca
   dari subscription.status dan customers.status_langganan. */
const PS_STATUS_APPROVED  = ['approved', 'disetujui'];
const PS_STATUS_SCHEDULED = ['scheduled', 'dijadwalkan', 'terjadwal'];

/* Nilai subscription.status saat diaktifkan. */
const PS_SUBSCRIPTION_ACTIVE = ['active', 'aktif'];

/* Nilai status_langganan pelanggan saat diaktifkan (yang pertama diterima kolom). */
const PS_CUSTOMER_ACTIVE = ['aktif', 'active'];

/*
|--------------------------------------------------------------------------
| HELPER
|--------------------------------------------------------------------------
*/

if (!function_exists('e')) {
    function e($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

function ps_cols(mysqli $conn, string $table): array
{
    static $cache = [];
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        return [];
    }
    if (!array_key_exists($table, $cache)) {
        $stmt = $conn->prepare(
            'SELECT column_name, column_type FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $stmt->bind_param('s', $table);
        $stmt->execute();
        $stmt->bind_result($name, $type);
        $cols = [];
        while ($stmt->fetch()) {
            $cols[(string) $name] = strtolower((string) $type);
        }
        $stmt->close();
        $cache[$table] = $cols;
    }
    return $cache[$table];
}

function ps_has(mysqli $conn, string $table, string $column): bool
{
    return array_key_exists($column, ps_cols($conn, $table));
}

function ps_first(mysqli $conn, string $table, array $candidates): ?string
{
    foreach ($candidates as $c) {
        if (ps_has($conn, $table, $c)) {
            return $c;
        }
    }
    return null;
}

/**
 * Nilai pertama dari $candidates yang diterima kolom.
 * ENUM: hanya nilai yang terdaftar. Tipe teks: kandidat pertama.
 */
function ps_allowed_value(mysqli $conn, string $table, string $column, array $candidates): ?string
{
    $type = ps_cols($conn, $table)[$column] ?? null;
    if ($type === null) {
        return null;
    }
    if (str_starts_with($type, 'enum(')) {
        preg_match_all("/'((?:[^'\\\\]|\\\\.|'')*)'/", $type, $m);
        $allowed = array_map(static fn ($v) => strtolower(str_replace("''", "'", $v)), $m[1]);
        foreach ($candidates as $c) {
            if (in_array(strtolower($c), $allowed, true)) {
                return $c;
            }
        }
        return null;
    }
    return $candidates[0] ?? null;
}

/** Ambil semua baris (dengan/tanpa mysqlnd). */
function ps_fetch_all(mysqli_stmt $stmt): array
{
    if (method_exists($stmt, 'get_result')) {
        $result = @$stmt->get_result();
        if ($result instanceof mysqli_result) {
            return $result->fetch_all(MYSQLI_ASSOC);
        }
    }
    $meta = $stmt->result_metadata();
    if (!$meta) {
        return [];
    }
    $row = [];
    $bind = [];
    foreach ($meta->fetch_fields() as $f) {
        $row[$f->name] = null;
        $bind[] = &$row[$f->name];
    }
    call_user_func_array([$stmt, 'bind_result'], $bind);
    $rows = [];
    while ($stmt->fetch()) {
        $rows[] = array_map(static fn ($v) => $v, $row);
    }
    $meta->free();
    return $rows;
}

function ps_query(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $rows = ps_fetch_all($stmt);
    $stmt->close();
    return $rows;
}

function ps_exec(mysqli $conn, string $sql, string $types = '', array $params = []): int
{
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    return $affected;
}

function ps_flash(string $type, string $msg): void
{
    $_SESSION['ps_flash'] = ['type' => $type, 'msg' => $msg];
}

function ps_redirect(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function ps_date(?string $value, bool $withTime = true): string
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
    return ($withTime && date('H:i', $ts) !== '00:00') ? $out . ', ' . date('H:i', $ts) . ' WIB' : $out;
}

function ps_nama_paket($nama): string
{
    $seri = ['yesfun' => 'YES Fun', 'yesplus' => 'YES Plus', 'yesmax' => 'YES Max',
             'yespower' => 'YES Power', 'yesgalaxy' => 'YES Galaxy'];
    $key = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $nama) ?? '');
    return $seri[$key] ?? trim((string) $nama);
}

function ps_is_active_status($value): bool
{
    return in_array(strtolower(trim((string) $value)), ['aktif', 'active'], true);
}

/*
|--------------------------------------------------------------------------
| CSRF (khusus halaman ini)
|--------------------------------------------------------------------------
*/

$csrf = adminCsrfToken();

/*
|--------------------------------------------------------------------------
| CEK STRUKTUR TABEL
|--------------------------------------------------------------------------
*/

$schemaErrors = [];
foreach (['pengajuan_pemasangan' => ['id'], 'instalasi' => ['id_pengajuan', 'teknisi', 'status'], 'customers' => ['id']] as $t => $req) {
    if (ps_cols($conn, $t) === []) {
        $schemaErrors[] = "Tabel `{$t}` tidak ditemukan.";
        continue;
    }
    foreach ($req as $c) {
        if (!ps_has($conn, $t, $c)) {
            $schemaErrors[] = "Kolom `{$t}.{$c}` tidak ditemukan.";
        }
    }
}

/* Penghubung pengajuan -> pelanggan */
$pgCustCol = $schemaErrors ? null : ps_first($conn, 'pengajuan_pemasangan', ['id_customer', 'customer_id']);
$pgUserCol = ($schemaErrors || $pgCustCol) ? null : ps_first($conn, 'pengajuan_pemasangan', ['user_id', 'id_user']);
$hasPppoeCol = !$schemaErrors && ps_has($conn, 'customers', 'pppoe_username');

/*
|--------------------------------------------------------------------------
| DAFTAR TEKNISI
|--------------------------------------------------------------------------
| Portal teknisi mencocokkan instalasi.teknisi dengan NAMA akun teknisi,
| jadi nama di sini harus persis sama. Diambil dari tabel users bila ada.
*/

function ps_technicians(mysqli $conn): array
{
    $names = [];
    $nameCol = ps_first($conn, 'users', ['nama', 'name', 'nama_lengkap', 'full_name']);
    $roleCol = ps_first($conn, 'users', ['role', 'level', 'user_role']);
    $statusFilter = ps_has($conn, 'users', 'status') ? " AND LOWER(TRIM(`status`)) IN ('1', 'active', 'aktif')" : '';
    if ($nameCol && $roleCol) {
        try {
            foreach (ps_query($conn, "SELECT `{$nameCol}` AS n FROM users
                    WHERE LOWER(TRIM(`{$roleCol}`)) IN ('teknisi', 'technician'){$statusFilter}
                    ORDER BY `{$nameCol}` ASC") as $r) {
                $n = trim((string) $r['n']);
                if ($n !== '') {
                    $names[$n] = true;
                }
            }
        } catch (Throwable $e) {
            error_log('[ADMIN PEMASANGAN] daftar teknisi: ' . $e->getMessage());
        }
    }
    return array_keys($names);
}

$technicians = $schemaErrors ? [] : ps_technicians($conn);

/*
|--------------------------------------------------------------------------
| AKSI (POST)
|--------------------------------------------------------------------------
*/

$tabInput = (string) ($_GET['tab'] ?? 'jadwal');
$tabs = [
    'jadwal'   => 'Perlu dijadwalkan',
    'proses'   => 'Terjadwal / dikerjakan',
    'aktivasi' => 'Perlu diaktifkan',
    'aktif'    => 'Sudah aktif',
];
$tab = isset($tabs[$tabInput]) ? $tabInput : 'jadwal';
$self = 'pemasangan.php?tab=' . $tab;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !$schemaErrors) {
    if (!adminVerifyCsrf($_POST['csrf'] ?? null)) {
        ps_flash('error', 'Sesi kedaluwarsa. Muat ulang halaman lalu coba lagi.');
        ps_redirect($self);
    }

    $action = (string) ($_POST['action'] ?? '');
    $pengajuanId = filter_input(INPUT_POST, 'id_pengajuan', FILTER_VALIDATE_INT);
    if (!$pengajuanId || $pengajuanId < 1) {
        ps_flash('error', 'Pengajuan tidak valid.');
        ps_redirect($self);
    }

    /* Data pengajuan + pelanggannya */
    $pgSelect = ['p.id'];
    foreach (['paket_id', 'alamat_pemasangan', 'latitude', 'longitude', 'status'] as $c) {
        if (ps_has($conn, 'pengajuan_pemasangan', $c)) {
            $pgSelect[] = "p.`{$c}`";
        }
    }
    if ($pgCustCol) {
        $custJoin = "LEFT JOIN customers c ON c.id = p.`{$pgCustCol}`";
    } elseif ($pgUserCol && ps_has($conn, 'customers', 'user_id')) {
        $custJoin = "LEFT JOIN customers c ON c.user_id = p.`{$pgUserCol}`";
    } else {
        $custJoin = 'LEFT JOIN instalasi i0 ON i0.id_pengajuan = p.id LEFT JOIN customers c ON c.id = i0.id_customer';
    }
    $pg = ps_query($conn, 'SELECT ' . implode(', ', $pgSelect) . ', c.id AS customer_id
        FROM pengajuan_pemasangan p ' . $custJoin . ' WHERE p.id = ? LIMIT 1', 'i', [$pengajuanId])[0] ?? null;

    if (!$pg) {
        ps_flash('error', 'Pengajuan tidak ditemukan.');
        ps_redirect($self);
    }
    $customerId = (int) ($pg['customer_id'] ?? 0);

    /* ---------- 0. Survei & validasi selesai ---------- */
    if ($action === 'approve') {
        $approved = ps_allowed_value($conn, 'pengajuan_pemasangan', 'status', PS_STATUS_APPROVED);
        $current = strtolower(trim((string) ($pg['status'] ?? '')));
        if ($approved === null) {
            ps_flash('error', 'Kolom status pengajuan tidak menerima nilai "approved".');
        } elseif (in_array($current, ['approved', 'scheduled', 'installed'], true)) {
            ps_flash('error', 'Pengajuan ini sudah melewati tahap survei.');
        } else {
            try {
                ps_exec($conn, 'UPDATE pengajuan_pemasangan SET status = ? WHERE id = ?', 'si', [$approved, $pengajuanId]);
                ps_flash('success', 'Survei & validasi ditandai selesai. Tahap ini tercentang di Status Order pelanggan.');
            } catch (Throwable $e) {
                error_log('[ADMIN PEMASANGAN] approve gagal: ' . $e->getMessage());
                ps_flash('error', 'Status survei gagal disimpan. Cek error log server.');
            }
        }
        ps_redirect($self);
    }

    /* ---------- 1. Jadwalkan & tugaskan teknisi ---------- */
    if ($action === 'schedule') {
        $teknisi = trim((string) ($_POST['teknisi'] ?? ''));
        $tanggal = trim((string) ($_POST['tanggal_jadwal'] ?? ''));
        $catatan = trim((string) ($_POST['catatan'] ?? ''));
        $ts = $tanggal !== '' ? strtotime($tanggal) : false;

        if ($teknisi === '' || mb_strlen($teknisi) > 100) {
            ps_flash('error', 'Pilih teknisi yang akan ditugaskan.');
            ps_redirect($self);
        }
        if ($technicians !== [] && !in_array($teknisi, $technicians, true)) {
            ps_flash('error', 'Teknisi tidak terdaftar.');
            ps_redirect($self);
        }
        if ($ts === false || $ts < strtotime('today')) {
            ps_flash('error', 'Isi tanggal & jam jadwal (tidak boleh tanggal yang sudah lewat).');
            ps_redirect($self);
        }
        if (mb_strlen($catatan) > 500) {
            ps_flash('error', 'Catatan maksimal 500 karakter.');
            ps_redirect($self);
        }
        if ($customerId <= 0 && ps_has($conn, 'instalasi', 'id_customer')) {
            ps_flash('error', 'Pengajuan ini belum terhubung ke data pelanggan, sehingga belum bisa dijadwalkan.');
            ps_redirect($self);
        }
        $jadwal = date('Y-m-d H:i:s', $ts);

        try {
            $conn->begin_transaction();

            $existing = ps_query($conn, 'SELECT status FROM instalasi WHERE id_pengajuan = ? LIMIT 1 FOR UPDATE', 'i', [$pengajuanId])[0] ?? null;

            if ($existing && strtolower((string) $existing['status']) === 'selesai') {
                throw new InvalidArgumentException('Pemasangan untuk pengajuan ini sudah selesai.');
            }
            if ($existing && strtolower((string) $existing['status']) === 'proses') {
                throw new InvalidArgumentException('Teknisi sedang mengerjakan pemasangan ini. Jadwal tidak bisa diubah.');
            }

            if ($existing) {
                /* Jadwal ulang / ganti teknisi (hanya selama belum dikerjakan) */
                $set = ['teknisi = ?', "status = 'dijadwalkan'"];
                $types = 's';
                $vals = [$teknisi];
                if (ps_has($conn, 'instalasi', 'tanggal_jadwal')) { $set[] = 'tanggal_jadwal = ?'; $types .= 's'; $vals[] = $jadwal; }
                if (ps_has($conn, 'instalasi', 'catatan') && $catatan !== '') { $set[] = 'catatan = ?'; $types .= 's'; $vals[] = $catatan; }
                $types .= 'i';
                $vals[] = $pengajuanId;
                ps_exec($conn, 'UPDATE instalasi SET ' . implode(', ', $set) . ' WHERE id_pengajuan = ?', $types, $vals);
            } else {
                $data = ['id_pengajuan' => [$pengajuanId, 'i'], 'teknisi' => [$teknisi, 's'], 'status' => ['dijadwalkan', 's']];
                $optional = [
                    'id_customer'    => [$customerId, 'i'],
                    'tanggal_jadwal' => [$jadwal, 's'],
                    'alamat'         => [(string) ($pg['alamat_pemasangan'] ?? ''), 's'],
                    'id_paket'       => [(int) ($pg['paket_id'] ?? 0), 'i'],
                    'latitude'       => [$pg['latitude'] ?? null, 's'],
                    'longitude'      => [$pg['longitude'] ?? null, 's'],
                    'catatan'        => [$catatan, 's'],
                ];
                foreach ($optional as $col => $v) {
                    if (ps_has($conn, 'instalasi', $col)) {
                        $data[$col] = $v;
                    }
                }
                if (ps_has($conn, 'instalasi', 'kode_instalasi')) {
                    $data['kode_instalasi'] = ['INS' . date('ymd') . str_pad((string) $pengajuanId, 5, '0', STR_PAD_LEFT), 's'];
                }
                $cols = array_keys($data);
                ps_exec(
                    $conn,
                    'INSERT INTO instalasi (`' . implode('`, `', $cols) . '`) VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')',
                    implode('', array_column($data, 1)),
                    array_column($data, 0)
                );
            }

            if (ps_has($conn, 'pengajuan_pemasangan', 'jadwal_pemasangan')) {
                ps_exec($conn, 'UPDATE pengajuan_pemasangan SET jadwal_pemasangan = ? WHERE id = ?', 'si', [$jadwal, $pengajuanId]);
            }
            $pgStatus = ps_allowed_value($conn, 'pengajuan_pemasangan', 'status', PS_STATUS_SCHEDULED);
            if ($pgStatus !== null) {
                ps_exec($conn, 'UPDATE pengajuan_pemasangan SET status = ? WHERE id = ?', 'si', [$pgStatus, $pengajuanId]);
            }

            $conn->commit();
            ps_flash('success', 'Pemasangan dijadwalkan ' . ps_date($jadwal) . ' dan ditugaskan ke ' . $teknisi . '.');
        } catch (InvalidArgumentException $e) {
            $conn->rollback();
            ps_flash('error', $e->getMessage());
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('[ADMIN PEMASANGAN] jadwal gagal: ' . $e->getMessage());
            ps_flash('error', 'Jadwal gagal disimpan. Cek error log server.');
        }
        ps_redirect($self);
    }

    /* ---------- 2. Aktifkan pelanggan ---------- */
    if ($action === 'activate') {
        $pppoe = trim((string) ($_POST['pppoe_username'] ?? ''));

        if ($customerId <= 0) {
            ps_flash('error', 'Pengajuan ini belum terhubung ke data pelanggan.');
            ps_redirect($self);
        }
        if ($hasPppoeCol && !preg_match('/^[A-Za-z0-9._@-]{2,64}$/', $pppoe)) {
            ps_flash('error', 'Isi username PPPoE (2–64 karakter: huruf, angka, titik, minus, garis bawah, @).');
            ps_redirect($self);
        }

        $activeValue = ps_allowed_value($conn, 'customers', 'status_langganan', PS_CUSTOMER_ACTIVE);
        if ($activeValue === null) {
            ps_flash('error', 'Kolom customers.status_langganan tidak ditemukan atau tidak menerima nilai "aktif".');
            ps_redirect($self);
        }

        try {
            $conn->begin_transaction();

            $inst = ps_query($conn, 'SELECT status FROM instalasi WHERE id_pengajuan = ? LIMIT 1 FOR UPDATE', 'i', [$pengajuanId])[0] ?? null;
            if (!$inst || strtolower((string) $inst['status']) !== 'selesai') {
                throw new InvalidArgumentException('Pelanggan baru bisa diaktifkan setelah teknisi menandai pemasangan selesai.');
            }

            if ($hasPppoeCol) {
                $dup = ps_query($conn, 'SELECT id FROM customers WHERE pppoe_username = ? AND id <> ? LIMIT 1', 'si', [$pppoe, $customerId]);
                if ($dup !== []) {
                    throw new InvalidArgumentException('Username PPPoE "' . $pppoe . '" sudah dipakai pelanggan lain.');
                }
            }

            /* Langganan terbaru pelanggan (tabel subscription) ikut diaktifkan,
               karena Status Order membaca subscription.status untuk tahap "Aktivasi". */
            $sub = null;
            if (ps_has($conn, 'subscription', 'id_customer') && ps_has($conn, 'subscription', 'status')) {
                $sub = ps_query($conn, 'SELECT * FROM subscription WHERE id_customer = ? ORDER BY id DESC LIMIT 1 FOR UPDATE', 'i', [$customerId])[0] ?? null;
            }
            if ($sub) {
                $subActive = ps_allowed_value($conn, 'subscription', 'status', PS_SUBSCRIPTION_ACTIVE);
                if ($subActive === null) {
                    throw new InvalidArgumentException('Kolom subscription.status tidak menerima nilai "active".');
                }
                $months = max(1, (int) ($sub['masa_berlangganan_bulan'] ?? 1));
                $subSet = ['status = ?'];
                $subTypes = 's';
                $subVals = [$subActive];
                if (ps_has($conn, 'subscription', 'tanggal_mulai')) {
                    $subSet[] = 'tanggal_mulai = CURDATE()';
                }
                if (ps_has($conn, 'subscription', 'tanggal_berakhir')) {
                    $subSet[] = 'tanggal_berakhir = DATE_ADD(CURDATE(), INTERVAL ? MONTH)';
                    $subTypes .= 'i';
                    $subVals[] = $months;
                }
                $subTypes .= 'i';
                $subVals[] = (int) $sub['id'];
                ps_exec($conn, 'UPDATE subscription SET ' . implode(', ', $subSet) . ' WHERE id = ?', $subTypes, $subVals);
            }

            $set = ['status_langganan = ?'];
            $types = 's';
            $vals = [$activeValue];
            if (ps_has($conn, 'customers', 'tgl_mulai')) {
                $set[] = 'tgl_mulai = COALESCE(tgl_mulai, NOW())';
            }
            $paketId = (int) ($pg['paket_id'] ?? 0);
            if ($paketId <= 0 && $sub) {
                $paketId = (int) ($sub['paket_id'] ?? 0);
            }
            if ($paketId > 0 && ps_has($conn, 'customers', 'paket_id')) {
                $set[] = 'paket_id = ?';
                $types .= 'i';
                $vals[] = $paketId;
            }
            if ($hasPppoeCol) {
                $set[] = 'pppoe_username = ?';
                $types .= 's';
                $vals[] = $pppoe;
            }
            $types .= 'i';
            $vals[] = $customerId;
            ps_exec($conn, 'UPDATE customers SET ' . implode(', ', $set) . ' WHERE id = ?', $types, $vals);

            $conn->commit();
            ps_flash('success', 'Pelanggan diaktifkan. Halaman pelanggan sekarang menampilkan layanan aktif.'
                . ($hasPppoeCol ? ' Pastikan PPP secret "' . $pppoe . '" sudah ada di MikroTik.' : ''));
        } catch (InvalidArgumentException $e) {
            $conn->rollback();
            ps_flash('error', $e->getMessage());
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('[ADMIN PEMASANGAN] aktivasi gagal: ' . $e->getMessage());
            ps_flash('error', 'Aktivasi gagal disimpan. Cek error log server.');
        }
        ps_redirect('pemasangan.php?tab=aktif');
    }

    ps_flash('error', 'Aksi tidak dikenal.');
    ps_redirect($self);
}

/*
|--------------------------------------------------------------------------
| DATA DAFTAR
|--------------------------------------------------------------------------
*/

$rows = [];
$loadError = '';

if (!$schemaErrors) {
    $sel = ['p.id AS pg_id'];
    foreach ([
        'nomor_pengajuan' => 'pg_nomor', 'paket_id' => 'pg_paket_id', 'alamat_pemasangan' => 'pg_alamat',
        'telephone' => 'pg_telp', 'status' => 'pg_status', 'created_at' => 'pg_created', 'catatan' => 'pg_catatan',
    ] as $c => $a) {
        $sel[] = ps_has($conn, 'pengajuan_pemasangan', $c) ? "p.`{$c}` AS {$a}" : "NULL AS {$a}";
    }
    foreach (['teknisi' => 'i_teknisi', 'status' => 'i_status', 'tanggal_jadwal' => 'i_jadwal', 'tanggal_pemasangan' => 'i_selesai'] as $c => $a) {
        $sel[] = ps_has($conn, 'instalasi', $c) ? "i.`{$c}` AS {$a}" : "NULL AS {$a}";
    }
    foreach (['id' => 'c_id', 'nama' => 'c_nama', 'cid' => 'c_cid', 'telephone' => 'c_telp',
              'status_langganan' => 'c_status', 'pppoe_username' => 'c_pppoe'] as $c => $a) {
        $sel[] = ps_has($conn, 'customers', $c) ? "c.`{$c}` AS {$a}" : "NULL AS {$a}";
    }
    if (ps_has($conn, 'paket_wifi', 'nama_paket')) {
        $sel[] = 'pk.nama_paket AS pk_nama';
        $sel[] = ps_has($conn, 'paket_wifi', 'speed_mbps') ? 'pk.speed_mbps AS pk_speed' : 'NULL AS pk_speed';
        $sel[] = ps_has($conn, 'paket_wifi', 'wilayah') ? 'pk.wilayah AS pk_wilayah' : 'NULL AS pk_wilayah';
        $paketJoin = ps_has($conn, 'pengajuan_pemasangan', 'paket_id') ? ' LEFT JOIN paket_wifi pk ON pk.id = p.paket_id' : ' LEFT JOIN paket_wifi pk ON 1 = 0';
    } else {
        $sel[] = 'NULL AS pk_nama, NULL AS pk_speed, NULL AS pk_wilayah';
        $paketJoin = '';
    }

    if ($pgCustCol) {
        $custJoin = " LEFT JOIN customers c ON c.id = p.`{$pgCustCol}`";
    } elseif ($pgUserCol && ps_has($conn, 'customers', 'user_id')) {
        $custJoin = " LEFT JOIN customers c ON c.user_id = p.`{$pgUserCol}`";
    } else {
        $custJoin = ' LEFT JOIN customers c ON c.id = i.id_customer';
    }

    $sql = 'SELECT ' . implode(', ', $sel) . '
            FROM pengajuan_pemasangan p
            LEFT JOIN instalasi i ON i.id_pengajuan = p.id'
        . $custJoin . $paketJoin . '
            ORDER BY p.id DESC
            LIMIT 300';

    try {
        $rows = ps_query($conn, $sql);
    } catch (Throwable $e) {
        error_log('[ADMIN PEMASANGAN] daftar: ' . $e->getMessage());
        $loadError = 'Daftar pengajuan gagal dimuat. Cek error log server.';
    }
}

/* Kelompokkan per tahap. Pengajuan dibatalkan/ditolak tidak ditampilkan. */
$groups = ['jadwal' => [], 'proses' => [], 'aktivasi' => [], 'aktif' => []];
foreach ($rows as $r) {
    $pgStatus = strtolower(trim((string) $r['pg_status']));
    if (in_array($pgStatus, ['cancelled', 'canceled', 'dibatalkan', 'rejected', 'ditolak', 'batal'], true)) {
        continue;
    }
    $iStatus = strtolower(trim((string) $r['i_status']));
    if (ps_is_active_status($r['c_status']) && ($iStatus === 'selesai' || $iStatus === '')) {
        $groups['aktif'][] = $r;
    } elseif ($iStatus === 'selesai') {
        $groups['aktivasi'][] = $r;
    } elseif (in_array($iStatus, ['dijadwalkan', 'proses'], true)) {
        $groups['proses'][] = $r;
    } else {
        $groups['jadwal'][] = $r;
    }
}
$list = $groups[$tab];

$flash = $_SESSION['ps_flash'] ?? null;
unset($_SESSION['ps_flash']);

/* Cek opsional: apakah PPP secret sudah ada di MikroTik (hanya baca). */
$mikrotikCfg = is_file(__DIR__ . '/../config/mikrotik.php') ? (require __DIR__ . '/../config/mikrotik.php') : [];
$mikrotikOn = is_array($mikrotikCfg) && !empty($mikrotikCfg['enabled']) && is_file(__DIR__ . '/../inc/routeros_api.php');
$secretCheck = [];
if ($mikrotikOn && $tab === 'aktivasi' && $list !== []) {
    require_once __DIR__ . '/../inc/routeros_api.php';
    try {
        $api = new RouterOsApi();
        $api->connect(
            (string) $mikrotikCfg['host'], (int) ($mikrotikCfg['port'] ?? 8728),
            (string) $mikrotikCfg['username'], (string) $mikrotikCfg['password'],
            (float) ($mikrotikCfg['timeout'] ?? 3), !empty($mikrotikCfg['ssl']), !empty($mikrotikCfg['ssl_verify'])
        );
        foreach ($api->command('/ppp/secret/print', ['.proplist' => 'name']) as $s) {
            if (isset($s['name'])) {
                $secretCheck[strtolower($s['name'])] = true;
            }
        }
        $api->close();
    } catch (Throwable $e) {
        error_log('[ADMIN PEMASANGAN] cek PPP secret: ' . $e->getMessage());
        $secretCheck = [];
        $mikrotikOn = false;
    }
}

$minDate = date('Y-m-d\TH:i');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pemasangan &amp; Aktivasi - Admin YESNET</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="assets/admin.css" rel="stylesheet">
    <style>
        .ps-scope { --card:#fff; --line:#e3e9f2; --text:#172033; --muted:#64748b; --blue:#2563eb; --green:#16a34a; }
        .ps-scope * { box-sizing: border-box; }
        .ps-intro { margin: 0 0 16px; color: var(--muted); font-size: 13px; }
        .ps-flow { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-bottom: 18px; }
        .ps-flow div { padding: 12px 14px; border-radius: 12px; background: var(--card); border: 1px solid var(--line); font-size: 13px; color: var(--muted); }
        .ps-flow strong { display: block; color: var(--text); margin-bottom: 2px; }
        .ps-alert { display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border-radius: 12px; margin-bottom: 14px; border: 1px solid; }
        .ps-alert.ok { background: #f0fdf4; border-color: #bbf7d0; color: #14532d; }
        .ps-alert.bad { background: #fef2f2; border-color: #fecaca; color: #7f1d1d; }
        .ps-alert.warn { background: #fffbeb; border-color: #fde68a; color: #78350f; }
        .ps-alert code { background: rgba(0,0,0,.06); padding: 1px 5px; border-radius: 5px; }
        .ps-tabs { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 14px; }
        .ps-tabs a { padding: 9px 14px; border-radius: 10px; border: 1px solid var(--line); background: var(--card); color: var(--text); text-decoration: none; font-weight: 700; }
        .ps-tabs a b { display: inline-block; min-width: 22px; margin-left: 6px; padding: 1px 7px; border-radius: 999px; background: #eef2f7; text-align: center; font-size: 12px; }
        .ps-tabs a.is-active { background: var(--blue); border-color: var(--blue); color: #fff; }
        .ps-tabs a.is-active b { background: rgba(255,255,255,.25); }
        .ps-card { background: var(--card); border: 1px solid var(--line); border-radius: 14px; overflow: hidden; }
        .ps-row { display: grid; grid-template-columns: 1.3fr 1.2fr 1fr 1.4fr; gap: 14px; padding: 16px; border-bottom: 1px solid var(--line); align-items: start; }
        .ps-row:last-child { border-bottom: 0; }
        .ps-row small { display: block; color: var(--muted); font-size: 12px; margin-top: 2px; }
        .ps-row strong { font-weight: 800; }
        .ps-label { font-size: 11px; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; color: var(--muted); margin-bottom: 3px; }
        .ps-badge { display: inline-flex; align-items: center; gap: 5px; padding: 3px 9px; border-radius: 999px; font-size: 12px; font-weight: 700; background: #eef2f7; color: #334155; }
        .ps-badge.info { background: #eff6ff; color: #1d4ed8; }
        .ps-badge.warn { background: #fffbeb; color: #b45309; }
        .ps-badge.ok { background: #f0fdf4; color: #15803d; }
        .ps-badge.bad { background: #fef2f2; color: #b91c1c; }
        form.ps-form { display: grid; gap: 8px; }
        .ps-form label { font-size: 12px; font-weight: 700; color: var(--muted); }
        .ps-form input, .ps-form select, .ps-form textarea { width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 9px; font: inherit; background: #fff; color: var(--text); }
        .ps-form textarea { min-height: 54px; resize: vertical; }
        .ps-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 9px 14px; border: 0; border-radius: 10px; font: inherit; font-weight: 800; cursor: pointer; color: #fff; background: var(--blue); }
        .ps-btn.green { background: var(--green); }
        .ps-btn:focus-visible, .ps-form input:focus-visible, .ps-form select:focus-visible { outline: 2px solid var(--blue); outline-offset: 2px; }
        .ps-empty { padding: 40px 16px; text-align: center; color: var(--muted); }
        .ps-empty i { font-size: 30px; display: block; margin-bottom: 8px; }
        .ps-note { margin: 0; font-size: 12px; color: var(--muted); line-height: 1.5; }
        @media (max-width: 900px) {
            .ps-row { grid-template-columns: 1fr 1fr; }
            .ps-flow { grid-template-columns: 1fr; }
        }
        @media (max-width: 560px) { .ps-row { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<div class="admin-shell">
    <?php adminRenderSidebar('pemasangan'); ?>
    <main class="admin-main">
        <header class="topbar">
            <button class="sidebar-toggle" type="button" aria-label="Buka navigasi" aria-expanded="false"><i class="bi bi-list"></i></button>
            <div><span class="eyebrow">OPERASIONAL</span><h1>Pemasangan &amp; Aktivasi</h1></div>
        </header>
        <section class="page-content ps-scope">

    <p class="ps-intro">Jadwalkan teknisi untuk pengajuan baru, lalu aktifkan pelanggan setelah pemasangan selesai.</p>

    <div class="ps-flow" aria-label="Alur pemasangan">
        <div><strong>1. Admin survei &amp; menjadwalkan</strong>Tandai survei selesai, lalu pilih teknisi dan tanggal. Pekerjaan muncul di portal teknisi.</div>
        <div><strong>2. Teknisi memasang</strong>Teknisi menekan Mulai, lalu Selesai setelah router terpasang.</div>
        <div><strong>3. Admin mengaktifkan</strong>Isi username PPPoE, lalu pelanggan langsung aktif di portalnya.</div>
    </div>

    <?php if ($flash): ?>
        <div class="ps-alert <?= $flash['type'] === 'success' ? 'ok' : 'bad'; ?>" role="<?= $flash['type'] === 'success' ? 'status' : 'alert'; ?>">
            <i class="bi <?= $flash['type'] === 'success' ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill'; ?>"></i>
            <span><?= e($flash['msg']); ?></span>
        </div>
    <?php endif; ?>

    <?php if ($schemaErrors): ?>
        <div class="ps-alert bad" role="alert">
            <i class="bi bi-database-exclamation"></i>
            <span>Struktur database belum sesuai: <?= e(implode(' ', $schemaErrors)); ?></span>
        </div>
    <?php else: ?>

        <?php if (!$hasPppoeCol): ?>
            <div class="ps-alert warn">
                <i class="bi bi-info-circle-fill"></i>
                <span>
                    Kolom <code>customers.pppoe_username</code> belum ada, jadi username PPPoE tidak bisa disimpan
                    dan data real-time pelanggan tidak bisa dibaca. Jalankan sekali di phpMyAdmin:
                    <code>ALTER TABLE customers ADD COLUMN pppoe_username VARCHAR(64) NULL, ADD UNIQUE KEY uq_customers_pppoe (pppoe_username);</code>
                </span>
            </div>
        <?php endif; ?>

        <?php if ($technicians === []): ?>
            <div class="ps-alert warn">
                <i class="bi bi-person-exclamation"></i>
                <span>Daftar akun teknisi tidak ditemukan di tabel <code>users</code>. Nama teknisi diketik manual dan harus
                    <strong>persis sama</strong> dengan nama akun teknisi agar pekerjaannya muncul di portal teknisi.</span>
            </div>
        <?php endif; ?>

        <?php if ($loadError !== ''): ?>
            <div class="ps-alert bad" role="alert"><i class="bi bi-exclamation-triangle-fill"></i><span><?= e($loadError); ?></span></div>
        <?php endif; ?>

        <nav class="ps-tabs" aria-label="Tahap pemasangan">
            <?php foreach ($tabs as $key => $label): ?>
                <a href="pemasangan.php?tab=<?= e($key); ?>" class="<?= $tab === $key ? 'is-active' : ''; ?>" <?= $tab === $key ? 'aria-current="page"' : ''; ?>>
                    <?= e($label); ?><b><?= count($groups[$key]); ?></b>
                </a>
            <?php endforeach; ?>
        </nav>

        <section class="ps-card">
            <?php if ($list === []): ?>
                <div class="ps-empty">
                    <i class="bi bi-inbox"></i>
                    Tidak ada pengajuan di tahap ini.
                </div>
            <?php endif; ?>

            <?php foreach ($list as $r): ?>
                <?php
                $pid = (int) $r['pg_id'];
                $nomor = trim((string) $r['pg_nomor']) ?: ('#' . $pid);
                $paket = $r['pk_nama'] ? ps_nama_paket($r['pk_nama']) . ($r['pk_speed'] !== null ? ' · ' . (float) $r['pk_speed'] . ' Mbps' : '') : '-';
                $iStatus = strtolower((string) $r['i_status']);
                $badge = match ($iStatus) {
                    'dijadwalkan' => ['Terjadwal', 'info'],
                    'proses'      => ['Sedang dikerjakan', 'warn'],
                    'selesai'     => ps_is_active_status($r['c_status']) ? ['Pelanggan aktif', 'ok'] : ['Terpasang, belum aktif', 'warn'],
                    default       => ['Belum dijadwalkan', ''],
                };
                $suggestPppoe = trim((string) ($r['c_pppoe'] ?: $r['c_cid']));
                ?>
                <article class="ps-row">
                    <div>
                        <div class="ps-label">Pengajuan</div>
                        <strong><?= e($nomor); ?></strong>
                        <small>Masuk <?= e(ps_date($r['pg_created'], false)); ?><?= $r['pg_status'] ? ' · status: ' . e($r['pg_status']) : ''; ?></small>
                        <div style="margin-top:6px"><span class="ps-badge <?= e($badge[1]); ?>"><?= e($badge[0]); ?></span></div>
                    </div>

                    <div>
                        <div class="ps-label">Pelanggan</div>
                        <strong><?= e($r['c_nama'] ?: '— belum terhubung —'); ?></strong>
                        <small><?= $r['c_cid'] ? 'CID ' . e($r['c_cid']) . ' · ' : ''; ?><?= e($r['c_telp'] ?: ($r['pg_telp'] ?: '-')); ?></small>
                        <small><?= e($r['pg_alamat'] ?: '-'); ?></small>
                    </div>

                    <div>
                        <div class="ps-label">Paket</div>
                        <strong><?= e($paket); ?></strong>
                        <?php if ($r['pk_wilayah']): ?><small>Wilayah <?= e($r['pk_wilayah']); ?></small><?php endif; ?>
                        <?php if ($r['i_teknisi']): ?>
                            <div class="ps-label" style="margin-top:8px">Teknisi</div>
                            <strong><?= e($r['i_teknisi']); ?></strong>
                            <small>Jadwal <?= e(ps_date($r['i_jadwal'])); ?></small>
                            <?php if ($iStatus === 'selesai'): ?><small>Selesai <?= e(ps_date($r['i_selesai'])); ?></small><?php endif; ?>
                        <?php endif; ?>
                    </div>

                    <div>
                        <?php if ($tab === 'jadwal' && !in_array(strtolower((string) $r['pg_status']), ['approved', 'disetujui'], true)): ?>
                            <form method="post" class="ps-form" style="margin-bottom:12px">
                                <input type="hidden" name="csrf" value="<?= e($csrf); ?>">
                                <input type="hidden" name="action" value="approve">
                                <input type="hidden" name="id_pengajuan" value="<?= $pid; ?>">
                                <button type="submit" class="ps-btn" style="background:#475569"><i class="bi bi-clipboard-check"></i> Survei &amp; validasi selesai</button>
                            </form>
                        <?php elseif ($tab === 'jadwal'): ?>
                            <p class="ps-note" style="margin-bottom:10px"><i class="bi bi-check-circle-fill" style="color:var(--green)"></i> Survei selesai. Lanjutkan dengan menjadwalkan teknisi.</p>
                        <?php endif; ?>

                        <?php if ($tab === 'jadwal' || ($tab === 'proses' && $iStatus === 'dijadwalkan')): ?>
                            <form method="post" class="ps-form">
                                <input type="hidden" name="csrf" value="<?= e($csrf); ?>">
                                <input type="hidden" name="action" value="schedule">
                                <input type="hidden" name="id_pengajuan" value="<?= $pid; ?>">

                                <label for="tek<?= $pid; ?>">Teknisi</label>
                                <?php if ($technicians !== []): ?>
                                    <select id="tek<?= $pid; ?>" name="teknisi" required>
                                        <option value="">Pilih teknisi…</option>
                                        <?php foreach ($technicians as $t): ?>
                                            <option value="<?= e($t); ?>" <?= $t === $r['i_teknisi'] ? 'selected' : ''; ?>><?= e($t); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php else: ?>
                                    <input id="tek<?= $pid; ?>" name="teknisi" maxlength="100" required value="<?= e($r['i_teknisi'] ?? ''); ?>" placeholder="Nama akun teknisi">
                                <?php endif; ?>

                                <label for="jdw<?= $pid; ?>">Tanggal &amp; jam</label>
                                <input id="jdw<?= $pid; ?>" type="datetime-local" name="tanggal_jadwal" required min="<?= e($minDate); ?>"
                                       value="<?= $r['i_jadwal'] && strtotime((string) $r['i_jadwal']) ? e(date('Y-m-d\TH:i', strtotime((string) $r['i_jadwal']))) : ''; ?>">

                                <label for="cat<?= $pid; ?>">Catatan untuk teknisi (opsional)</label>
                                <textarea id="cat<?= $pid; ?>" name="catatan" maxlength="500"></textarea>

                                <button type="submit" class="ps-btn">
                                    <i class="bi bi-calendar-check"></i>
                                    <?= $iStatus === 'dijadwalkan' ? 'Simpan jadwal baru' : 'Jadwalkan & tugaskan'; ?>
                                </button>
                            </form>

                        <?php elseif ($tab === 'proses'): ?>
                            <p class="ps-note">Teknisi sedang mengerjakan. Pelanggan bisa diaktifkan setelah teknisi menekan <strong>Selesai</strong> di portal teknisi.</p>

                        <?php elseif ($tab === 'aktivasi'): ?>
                            <form method="post" class="ps-form" onsubmit="return confirm('Aktifkan pelanggan ini? Status layanannya akan menjadi aktif.');">
                                <input type="hidden" name="csrf" value="<?= e($csrf); ?>">
                                <input type="hidden" name="action" value="activate">
                                <input type="hidden" name="id_pengajuan" value="<?= $pid; ?>">

                                <?php if ($hasPppoeCol): ?>
                                    <label for="ppp<?= $pid; ?>">Username PPPoE (nama PPP secret di MikroTik)</label>
                                    <input id="ppp<?= $pid; ?>" name="pppoe_username" required maxlength="64"
                                           pattern="[A-Za-z0-9._@\-]{2,64}" value="<?= e($suggestPppoe); ?>">
                                    <?php if ($mikrotikOn && $suggestPppoe !== ''): ?>
                                        <?php if (isset($secretCheck[strtolower($suggestPppoe)])): ?>
                                            <span class="ps-badge ok"><i class="bi bi-check-circle-fill"></i> Secret ditemukan di MikroTik</span>
                                        <?php else: ?>
                                            <span class="ps-badge bad"><i class="bi bi-x-circle-fill"></i> Secret "<?= e($suggestPppoe); ?>" belum ada di MikroTik</span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                <?php endif; ?>

                                <button type="submit" class="ps-btn green"><i class="bi bi-power"></i> Aktifkan pelanggan</button>
                                <p class="ps-note">Buat PPP secret di MikroTik lebih dulu dengan profil kecepatan sesuai paket.</p>
                            </form>

                        <?php else: ?>
                            <p class="ps-note">
                                <i class="bi bi-check-circle-fill" style="color:var(--green)"></i>
                                Aktif<?= $r['c_pppoe'] ? ' · PPPoE <strong>' . e($r['c_pppoe']) . '</strong>' : ''; ?>
                            </p>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

            <footer class="page-footer">YESNET Internal Operations <span>·</span> <?= date('Y') ?></footer>
        </section>
    </main>
</div>
<script src="assets/admin.js"></script>
</body>
</html>