<?php
/*
 * biodata.php - Langkah 1 alur berlangganan YesNet
 *   [Biodata + buat akun] -> Cek Coverage -> Hasil Coverage -> Pilih Paket
 *   -> Detail Paket -> Verifikasi -> Pembayaran -> Login -> Dashboard
 *
 * Biodata disimpan ke `calon_pelanggan` DAN sekaligus dibuat akun pelanggan
 * (tabel users + customers), sehingga pelanggan bisa lanjut sampai pembayaran
 * tanpa login. Username & password dipakai untuk login setelah pembayaran.
 *
 * Opsional dari landing: biodata.php?paket=ID&wilayah=jakarta|surabaya
 * Data disimpan ke tabel `calon_pelanggan` (lihat calon_pelanggan.sql). ID lead disimpan
 * di $_SESSION['bd_lead_id'] supaya coverage.php bisa memperbarui statusnya.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* Helper akun (OTP, nomor telepon, password, CID) yang sama dengan register.php.
   Dimuat SEBELUM config/app.php agar tidak ada fungsi yang dobel. */
foreach (['database.php', 'otp.php'] as $cfgPart) {
    if (is_file(__DIR__ . '/config/' . $cfgPart)) {
        require_once __DIR__ . '/config/' . $cfgPart;
    }
}
/* cid.php WAJIB ada. Kalau hilang, lebih baik halaman error daripada
   pelanggan terdaftar tanpa CID (tidak bisa bayar & tidak cocok ke billing). */
require_once __DIR__ . '/config/cid.php';
$cfgFile = __DIR__ . '/config/app.php';
if (is_file($cfgFile)) {
    require_once $cfgFile;
}

/*
 * Form biodata SELALU ditampilkan (tidak ada redirect otomatis ke coverage).
 * - biodata.php?baru=1 : lupakan pendaftaran sebelumnya di browser ini,
 *   lalu tampilkan form kosong untuk mendaftar dengan data lain.
 * - Kalau browser ini baru saja mendaftar, form tetap tampil dan di atasnya
 *   ada pilihan "Lanjut ke Cek Coverage" atau "Daftar dengan data lain".
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && isset($_GET['baru'])) {
    unset(
        $_SESSION['flow_user_id'], $_SESSION['flow'], $_SESSION['bd_username'], $_SESSION['bd_cid'],
        $_SESSION['bd_lead_id'], $_SESSION['bd_saved_notice'], $_SESSION['bd_saved_at'],
        $_SESSION['bd_promo_code'], $_SESSION['otp_register'], $_SESSION['login_success'],
        $_SESSION['bd_cov_redirect_at']
    );
    header('Location: biodata.php', true, 303);
    exit;
}
$bdSudahDaftar = $_SERVER['REQUEST_METHOD'] !== 'POST'
    && !isset($_GET['sukses'])
    && (int) ($_SESSION['flow_user_id'] ?? 0) > 0;
$bdUsernameTerdaftar = (string) ($_SESSION['bd_username'] ?? '');
$bdCoverageMenolak = false;

if (!function_exists('appUrl')) {
    function appUrl(string $file): string
    {
        foreach (['', 'customer/'] as $dir) {
            if (is_file(__DIR__ . '/' . $dir . $file)) {
                return $dir . $file;
            }
        }
        return $file;
    }
}
if (!function_exists('e')) { function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('ic')) { function ic($n, $c = '') { return '<svg class="ic' . ($c ? ' ' . $c : '') . '" aria-hidden="true"><use href="#i-' . $n . '"/></svg>'; } }

/* ---------- Helper ---------- */
function bdDdl(): string
{
    return "CREATE TABLE IF NOT EXISTS `calon_pelanggan` (
      `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
      `nama` VARCHAR(100) NOT NULL,
      `whatsapp` VARCHAR(20) NOT NULL,
      `email` VARCHAR(150) DEFAULT NULL,
      `provinsi` VARCHAR(100) NOT NULL,
      `kota` VARCHAR(100) NOT NULL,
      `kecamatan` VARCHAR(100) NOT NULL,
      `kelurahan` VARCHAR(100) NOT NULL,
      `alamat_lengkap` TEXT NOT NULL,
      `latitude` DECIMAL(10,7) DEFAULT NULL,
      `longitude` DECIMAL(10,7) DEFAULT NULL,
      `paket_id` INT DEFAULT NULL,
      `promo_code` VARCHAR(32) DEFAULT NULL,
      `wilayah` VARCHAR(30) DEFAULT NULL,
      `status` ENUM('lead','coverage_tersedia','coverage_tidak_tersedia','prospek','order','batal') NOT NULL DEFAULT 'lead',
      `odp_terdekat` VARCHAR(100) DEFAULT NULL,
      `jarak_odp_m` INT UNSIGNED DEFAULT NULL,
      `port_tersedia` SMALLINT UNSIGNED DEFAULT NULL,
      `coverage_checked_at` DATETIME DEFAULT NULL,
      `user_id` INT DEFAULT NULL,
      `persetujuan` TINYINT(1) NOT NULL DEFAULT 0,
      `persetujuan_at` DATETIME DEFAULT NULL,
      `sumber` VARCHAR(30) NOT NULL DEFAULT 'landing',
      `ip_address` VARCHAR(45) DEFAULT NULL,
      `user_agent` VARCHAR(255) DEFAULT NULL,
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `idx_whatsapp` (`whatsapp`),
      KEY `idx_status` (`status`),
      KEY `idx_wilayah` (`wilayah`),
      KEY `idx_created` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
}

function bdEnsureTable(mysqli $conn): void
{
    $r = $conn->query("SHOW TABLES LIKE 'calon_pelanggan'");
    if ($r && $r->num_rows > 0) {
        return;
    }
    $conn->query(bdDdl());
}

/* 0812... / 812... / +62812... -> 62812... */
function bdNormalizePhone(string $v): string
{
    $d = preg_replace('/\D+/', '', $v);
    if ($d === '' || $d === null) return '';
    if (strpos($d, '62') === 0) return $d;
    if ($d[0] === '0') return '62' . substr($d, 1);
    if ($d[0] === '8') return '62' . $d;
    return $d;
}

function bdPhoneDisplay(string $p): string
{
    return strpos($p, '62') === 0 ? '0' . substr($p, 2) : $p;
}

function bdDetectRegion(string $kota, string $prov): string
{
    $h = strtolower($kota . ' ' . $prov);
    if (strpos($h, 'jakarta') !== false) return 'jakarta';
    foreach (['surabaya', 'sidoarjo', 'jawa timur'] as $w) {
        if (strpos($h, $w) !== false) return 'surabaya';
    }
    return '';
}

/* 62812... -> 0812... (format yang dipakai tabel users/customers) */
function bdPhoneAccount(string $wa62): string
{
    if (function_exists('yn_normalize_phone')) {
        $n = (string) yn_normalize_phone(bdPhoneDisplay($wa62));
        if ($n !== '') return $n;
    }
    return bdPhoneDisplay($wa62);
}

function bdPhoneVariants(string $phone0): array
{
    if (function_exists('yn_phone_variants')) {
        return array_values(yn_phone_variants($phone0));
    }
    $tail = ltrim($phone0, '0');
    return [$phone0, '62' . $tail, '+62' . $tail];
}

function bdPasswordError(string $pw, string $confirm): string
{
    if (function_exists('yn_password_error')) {
        return (string) yn_password_error($pw, $confirm);
    }
    if (strlen($pw) < 8 || strlen($pw) > 72 || !preg_match('/[A-Za-z]/', $pw) || !preg_match('/[0-9]/', $pw)) {
        return 'Password minimal 8 karakter dengan kombinasi huruf dan angka.';
    }
    return $pw === $confirm ? '' : 'Konfirmasi password tidak sama.';
}

/* Id user pemilik data (0 jika belum dipakai). */
function bdFindUser(mysqli $conn, string $sql, array $values): int
{
    $st = $conn->prepare($sql);
    $st->bind_param(str_repeat('s', count($values)), ...$values);
    $st->execute();
    $st->bind_result($id);
    $found = $st->fetch() ? (int) $id : 0;
    $st->close();
    return $found;
}

function bdPaket(?mysqli $conn, int $id, string $promoCode = ''): ?array
{
    if (!$conn || $id <= 0) return null;
    try {
        $r = $conn->query('SELECT * FROM paket_wifi WHERE id = ' . (int)$id . ' LIMIT 1');
        $row = $r ? $r->fetch_assoc() : null;
        if ($row) {
            $pricing = packagePriceDetails($row);
            return [
                'id' => (int)$row['id'],
                'nama' => (string)($row['nama_paket'] ?? 'Paket'),
                'mbps' => (int)($row['speed_mbps'] ?? 0),
                'pricing' => $pricing,
                'subscription_promo' => subscriptionPromoDetails(
                    (float) $pricing['harga_normal'],
                    $promoCode
                ),
            ];
        }
    } catch (Throwable $e) {
        error_log('Biodata paket: ' . $e->getMessage());
    }
    return null;
}

/* ---------- Tautan & konfigurasi ---------- */
$loggedIn   = !empty($_SESSION['user_id']);
$loginUrl   = appUrl($loggedIn ? 'redirect.php' : 'login.php');
$loginLabel = $loggedIn ? 'Dashboard Saya' : 'Login Customer';
$homeUrl    = appUrl('index.php');
$coverageUrl = appUrl('coverage.php');
$cssVer = @filemtime(__DIR__ . '/css/biodata.css') ?: 1;
$jsVer  = @filemtime(__DIR__ . '/js/biodata.js') ?: 1;
$dbConn = (isset($conn) && $conn instanceof mysqli) ? $conn : null;
/* Alamat halaman ini tanpa query string (paket/wilayah/promo dikirim lewat input tersembunyi). */
$selfUrl = strtok((string)($_SERVER['REQUEST_URI'] ?? 'biodata.php'), '?') ?: 'biodata.php';

/* Form ini jangan diambil dari cache browser (tombol Kembali), supaya token
   CSRF di halaman selalu yang terbaru. */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

/* true = sesi baru dibuat di request ini (cookie sesi tidak terkirim / hilang). */
$bdSessionBaru = empty($_SESSION['bd_csrf']);
if ($bdSessionBaru) {
    $_SESSION['bd_csrf'] = bin2hex(random_bytes(32));
}

/* ---------- Paket pilihan (opsional) ---------- */
$paketId = (int)($_GET['paket'] ?? $_POST['paket'] ?? 0);
$wilayahReq = strtolower(trim((string)($_GET['wilayah'] ?? $_POST['wilayah'] ?? '')));
if (!in_array($wilayahReq, ['jakarta', 'surabaya'], true)) $wilayahReq = '';
$promoInput = $_GET['promo']
    ?? $_POST['promo']
    ?? (isset($_GET['sukses']) ? ($_SESSION['bd_promo_code'] ?? '') : '');
if (!is_string($promoInput)) {
    http_response_code(400);
    exit('Promo yang dipilih tidak valid.');
}
$promoCode = trim($promoInput);
if ($promoCode !== '' && !array_key_exists($promoCode, subscriptionPromoPlans())) {
    http_response_code(400);
    exit('Promo yang dipilih tidak valid.');
}
$paketInfo = bdPaket($dbConn, $paketId, $promoCode);
if (!$paketInfo) $paketId = 0;
if ($promoCode !== '' && $paketId <= 0) {
    http_response_code(400);
    exit('Promo harus digunakan bersama paket yang valid.');
}

/* ---------- Proses form ---------- */
$old = ['nama' => '', 'whatsapp' => '', 'email' => '', 'provinsi' => '', 'kota' => '', 'kecamatan' => '',
        'kelurahan' => '', 'alamat' => '', 'koordinat' => '', 'setuju' => '',
        'username' => '', 'nik' => ''];
$pwMin = defined('PASSWORD_MIN_LENGTH') ? (int) PASSWORD_MIN_LENGTH : 8;
$errors = [];
$formError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($old as $k => $_) {
        $v = (string)($_POST[$k] ?? '');
        $v = preg_replace('/\s+/u', ' ', $v);
        $old[$k] = mb_substr(trim((string)$v), 0, $k === 'alamat' ? 500 : 150);
    }

    $csrfOk = hash_equals((string) $_SESSION['bd_csrf'], (string)($_POST['csrf'] ?? ''));
    $isBot  = trim((string)($_POST['bd_hp_note'] ?? '')) !== '';
    $tooFast = isset($_SESSION['bd_last']) && (time() - (int)$_SESSION['bd_last']) < 3;

    if ($isBot) {
        $formError = 'Formulir tidak dapat diproses. Muat ulang halaman lalu coba lagi.';
    } elseif (!$csrfOk && $bdSessionBaru) {
        /* Browser tidak mengirim cookie sesi: setiap request dianggap pengunjung baru. */
        error_log('Biodata: cookie sesi tidak terkirim (session_id=' . session_id()
            . ', save_path=' . session_save_path() . ', host=' . ($_SERVER['HTTP_HOST'] ?? '') . ')');
        $formError = 'Sesi Anda tidak tersimpan di browser. Pastikan cookie tidak diblokir, '
            . 'buka halaman ini dari alamat yang sama (mis. selalu https://yesnet.my.id), lalu tekan Simpan sekali lagi.';
    } elseif (!$csrfOk) {
        /* Token lama (halaman dibuka terlalu lama / dari tombol Kembali).
           Form ditampilkan lagi dengan token baru; data yang sudah diisi tetap ada. */
        $formError = 'Halaman ini sudah diperbarui. Isi ulang password, lalu tekan Simpan sekali lagi.';
    } elseif ($tooFast) {
        $formError = 'Mohon tunggu beberapa detik sebelum mengirim ulang.';
    } else {
        if ($old['nama'] === '') $errors['nama'] = 'Nama lengkap wajib diisi.';
        elseif (!preg_match('/^[\p{L}\p{M}\s.\'’-]{3,100}$/u', $old['nama'])) $errors['nama'] = 'Nama hanya boleh berisi huruf (minimal 3 karakter).';

        $wa = bdNormalizePhone($old['whatsapp']);
        if ($old['whatsapp'] === '') $errors['whatsapp'] = 'Nomor WhatsApp wajib diisi.';
        elseif (!preg_match('/^628\d{7,12}$/', $wa)) $errors['whatsapp'] = 'Gunakan nomor WhatsApp yang valid, contoh 081234567890.';

        $old['email'] = strtolower($old['email']);
        if ($old['email'] === '') $errors['email'] = 'Email wajib diisi.';
        elseif (!filter_var($old['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($old['email']) > 120) {
            $errors['email'] = 'Format email tidak valid.';
        }

        /* Data akun (dipakai untuk login setelah pembayaran) */
        if (!preg_match('/^[a-zA-Z0-9._-]{4,50}$/', $old['username'])) {
            $errors['username'] = 'Username 4-50 karakter: huruf, angka, titik, minus, atau garis bawah.';
        }
        $old['nik'] = preg_replace('/\D/', '', $old['nik']) ?? '';
        if (!preg_match('/^[0-9]{16}$/', $old['nik'])) $errors['nik'] = 'NIK wajib 16 digit angka.';
        $pw = (string) ($_POST['password'] ?? '');
        $pwConfirm = (string) ($_POST['password_confirm'] ?? '');
        if (($pwErr = bdPasswordError($pw, $pwConfirm)) !== '') $errors['password'] = $pwErr;

        foreach (['provinsi' => 'provinsi', 'kota' => 'kota/kabupaten', 'kecamatan' => 'kecamatan', 'kelurahan' => 'kelurahan'] as $k => $lbl) {
            if ($old[$k] === '') $errors[$k] = 'Pilih ' . $lbl . '.';
            elseif (mb_strlen($old[$k]) > 100) $errors[$k] = 'Isian ' . $lbl . ' terlalu panjang.';
        }

        if ($old['alamat'] === '') $errors['alamat'] = 'Alamat lengkap wajib diisi.';
        elseif (mb_strlen($old['alamat']) < 10) $errors['alamat'] = 'Tulis alamat lebih lengkap (jalan, nomor, RT/RW).';

        $lat = null; $lng = null;
        if ($old['koordinat'] !== '') {
            if (preg_match('/^(-?\d{1,2}(?:\.\d+)?)\s*[,; ]\s*(-?\d{1,3}(?:\.\d+)?)$/', $old['koordinat'], $m)) {
                $lat = (float)$m[1]; $lng = (float)$m[2];
                if ($lat < -11 || $lat > 6 || $lng < 95 || $lng > 141) {
                    $errors['koordinat'] = 'Koordinat berada di luar wilayah Indonesia.';
                    $lat = $lng = null;
                }
            } else {
                $errors['koordinat'] = 'Format koordinat: latitude, longitude. Contoh: -7.257472, 112.752088';
            }
        }

        if ($old['setuju'] === '') $errors['setuju'] = 'Anda perlu menyetujui kebijakan privasi untuk melanjutkan.';

        if (!$errors && $dbConn) {
            try {
                if (function_exists('otp_ensure_table')) otp_ensure_table($dbConn);
                $phoneAcc = bdPhoneAccount($wa);
                $checks = [
                    ['SELECT id FROM users WHERE username = ? LIMIT 1', [$old['username']], 'username', 'Username sudah digunakan.'],
                    ['SELECT id FROM users WHERE email = ? LIMIT 1', [$old['email']], 'email', 'Email sudah terdaftar.'],
                    ['SELECT user_id FROM customers WHERE nik = ? LIMIT 1', [$old['nik']], 'nik', 'NIK sudah terdaftar.'],
                    ['SELECT id FROM users WHERE telephone IN (?, ?, ?) LIMIT 1', bdPhoneVariants($phoneAcc), 'whatsapp', 'Nomor WhatsApp sudah terdaftar.'],
                ];
                foreach ($checks as [$sql, $vals, $field, $msg]) {
                    if (bdFindUser($dbConn, $sql, $vals) > 0) {
                        $errors[$field] = $msg . ' Jika ini akun Anda, silakan login.';
                    }
                }
            } catch (Throwable $ex) {
                error_log('Biodata cek akun: ' . $ex->getMessage());
                $formError = 'Gagal memeriksa data. Silakan coba lagi.';
            }
        }

        if (!$errors && $formError === '') {
            if (!$dbConn) {
                $formError = 'Layanan penyimpanan sedang tidak tersedia. Silakan coba lagi nanti atau hubungi kami lewat WhatsApp.';
            } else {
                $txOpen = false;
                try {
                    bdEnsureTable($dbConn);
                    $dbConn->begin_transaction();
                    $txOpen = true;

                    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
                    $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
                    $emailDb  = $old['email'] !== '' ? $old['email'] : null;
                    $paketDb  = $paketId > 0 ? $paketId : null;
                    $promoDb  = $promoCode !== '' ? $promoCode : null;
                    $detected = bdDetectRegion($old['kota'], $old['provinsi']);
                    $wilDb    = $detected !== '' ? $detected : ($wilayahReq !== '' ? $wilayahReq : null);
                    $nama = $old['nama']; $prov = $old['provinsi']; $kota = $old['kota'];
                    $kec = $old['kecamatan']; $kel = $old['kelurahan']; $alamat = $old['alamat'];

                    /* Nomor yang sama dengan lead berstatus "lead" dalam 24 jam terakhir diperbarui, bukan digandakan */
                    $existingId = 0;
                    $st = $dbConn->prepare("SELECT id FROM calon_pelanggan WHERE whatsapp = ? AND status = 'lead' AND created_at > (NOW() - INTERVAL 1 DAY) ORDER BY id DESC LIMIT 1");
                    $st->bind_param('s', $wa);
                    $st->execute();
                    $st->bind_result($existingId);
                    if (!$st->fetch()) $existingId = 0;
                    $st->close();

                    if ($existingId > 0) {
                        $st = $dbConn->prepare('UPDATE calon_pelanggan SET nama=?, email=?, provinsi=?, kota=?, kecamatan=?, kelurahan=?, alamat_lengkap=?, latitude=?, longitude=?, paket_id=COALESCE(?, paket_id), wilayah=COALESCE(?, wilayah), promo_code=?, ip_address=?, user_agent=?, persetujuan=1, persetujuan_at=NOW() WHERE id=?');
                        $st->bind_param('sssssssddissssi', $nama, $emailDb, $prov, $kota, $kec, $kel, $alamat, $lat, $lng, $paketDb, $wilDb, $promoDb, $ip, $ua, $existingId);
                        if (!$st->execute()) throw new RuntimeException($st->error);
                        $st->close();
                        $leadId = $existingId;
                    } else {
                        $st = $dbConn->prepare("INSERT INTO calon_pelanggan (nama, whatsapp, email, provinsi, kota, kecamatan, kelurahan, alamat_lengkap, latitude, longitude, paket_id, wilayah, promo_code, ip_address, user_agent, status, persetujuan, persetujuan_at, sumber) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, 'lead', 1, NOW(), 'landing')");
                        $st->bind_param('ssssssssddissss', $nama, $wa, $emailDb, $prov, $kota, $kec, $kel, $alamat, $lat, $lng, $paketDb, $wilDb, $promoDb, $ip, $ua);
                        if (!$st->execute()) throw new RuntimeException($st->error);
                        $leadId = (int)$dbConn->insert_id;
                        $st->close();
                    }

                    /* ---- Buat akun pelanggan (users + customers), sama seperti register.php ---- */
                    $otpWajib = function_exists('otp_required') && otp_required();
                    $statusUser = function_exists('otp_config')
                        ? (int) otp_config()[$otpWajib ? 'status_pending' : 'status_active']
                        : 1;
                    $username = $old['username'];
                    $emailAcc = $old['email'];
                    $nik = $old['nik'];
                    $alamatAkun = implode(', ', array_filter([$alamat, $kel, $kec, $kota, $prov]));
                    $hash = password_hash($pw, PASSWORD_DEFAULT);
                    $role = 'customer';

                    $st = $dbConn->prepare('INSERT INTO users (username, nama, email, telephone, password, role, status) VALUES (?, ?, ?, ?, ?, ?, ?)');
                    $st->bind_param('ssssssi', $username, $nama, $emailAcc, $phoneAcc, $hash, $role, $statusUser);
                    $st->execute();
                    $userId = (int) $dbConn->insert_id;
                    $st->close();
                    if ($userId <= 0) throw new RuntimeException('Gagal mendapatkan ID user.');

                    $statusLangganan = 'belum_berlangganan';
                    $st = $dbConn->prepare('INSERT INTO customers (user_id, paket_id, nama, telephone, email, nik, alamat, status_langganan) VALUES (?, NULL, ?, ?, ?, ?, ?, ?)');
                    $st->bind_param('issssss', $userId, $nama, $phoneAcc, $emailAcc, $nik, $alamatAkun, $statusLangganan);
                    $st->execute();
                    $customerId = (int) $dbConn->insert_id;
                    $st->close();
                    if ($customerId <= 0) throw new RuntimeException('Gagal mendapatkan ID customer.');

                    // CID dibuat di transaksi yang sama: kalau langkah lain gagal, nomor CID ikut batal.
                    $customerCid = yn_cid_issue($dbConn, $customerId, 'registrasi');
                    if ($otpWajib && function_exists('otp_mark_registration')) {
                        otp_mark_registration($dbConn, $userId);
                    }

                    $st = $dbConn->prepare('UPDATE calon_pelanggan SET user_id = ? WHERE id = ?');
                    $st->bind_param('ii', $userId, $leadId);
                    $st->execute();
                    $st->close();

                    $dbConn->commit();
                    $txOpen = false;

                    session_regenerate_id(true);

                    /* Alur baru: pelanggan dikenali tanpa login sampai pembayaran selesai. */
                    unset($_SESSION['flow'], $_SESSION['pending_coverage_package_id'], $_SESSION['coverage_request_id']);
                    $_SESSION['flow_user_id'] = $userId;
                    $_SESSION['bd_username'] = $username;
                    $_SESSION['bd_cid'] = $customerCid;
                    if ($otpWajib) {
                        $_SESSION['otp_register'] = [
                            'user_id' => $userId, 'customer_id' => $customerId,
                            'cid' => $customerCid, 'paket_id' => 0, 'started' => time(),
                        ];
                    }
                    $_SESSION['login_success'] = 'Pendaftaran berhasil' . ($customerCid !== '' ? '. CID kamu: ' . $customerCid : '')
                        . '. Silakan login dengan username dan password Anda.';

                    $_SESSION['bd_lead_id'] = (int)$leadId;
                    if ($promoCode !== '') {
                        $_SESSION['bd_promo_code'] = $promoCode;
                    } else {
                        unset($_SESSION['bd_promo_code']);
                    }
                    $_SESSION['bd_last'] = time();
                    $_SESSION['bd_csrf'] = bin2hex(random_bytes(32));
                    /*
                     * Tampilkan dulu halaman "Data berhasil disimpan" (biodata.php?sukses=1).
                     * Dari sana pelanggan menekan "Lanjut ke Pengecekan Coverage".
                     * Dulu langsung dilempar ke coverage.php; kalau coverage.php
                     * mengembalikan ke biodata.php, pelanggan hanya melihat form
                     * kosong lagi dan mengira datanya belum tersimpan.
                     */
                    $_SESSION['bd_saved_notice'] = 'Biodata dan akun berhasil disimpan. Sekarang tandai lokasi rumah Anda di peta.';
                    $_SESSION['bd_saved_at'] = time();
                    session_write_close(); // pastikan sesi baru tersimpan sebelum pindah halaman
                    header('Location: ' . $selfUrl . '?sukses=1', true, 303);
                    exit;
                } catch (Throwable $ex) {
                    if ($txOpen) {
                        try { $dbConn->rollback(); } catch (Throwable $rb) { error_log('Biodata rollback: ' . $rb->getMessage()); }
                    }
                    error_log('Biodata simpan: ' . $ex->getMessage());
                    $formError = ($ex instanceof mysqli_sql_exception && (int) $ex->getCode() === 1062)
                        ? 'Username, email, atau NIK sudah terdaftar.'
                        : 'Data belum berhasil disimpan. Silakan coba lagi beberapa saat lagi.';
                }
            }
        }
    }
}

/* ---------- Halaman sukses (setelah redirect) ---------- */
$lead = null;
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && isset($_GET['sukses']) && !$bdCoverageMenolak && !empty($_SESSION['bd_lead_id']) && $dbConn) {
    try {
        $r = $dbConn->query('SELECT * FROM calon_pelanggan WHERE id = ' . (int)$_SESSION['bd_lead_id'] . ' LIMIT 1');
        $lead = $r ? $r->fetch_assoc() : null;
    } catch (Throwable $ex) {
        error_log('Biodata baca: ' . $ex->getMessage());
        //$lead tetap null, tapi halamannya masih menampilkan form biodata
    }
}

$lanjutUrl = $coverageUrl;
$paketLead = null;
if ($lead) {
    $promoLeadCode = (string) ($lead['promo_code'] ?? $_SESSION['bd_promo_code'] ?? '');
    if ($promoLeadCode !== '' && !array_key_exists($promoLeadCode, subscriptionPromoPlans())) {
        $promoLeadCode = '';
    }
    $paketLead = bdPaket($dbConn, (int)($lead['paket_id'] ?? 0), $promoLeadCode);
    $fullAddr = implode(', ', array_filter([$lead['alamat_lengkap'], $lead['kelurahan'], $lead['kecamatan'], $lead['kota'], $lead['provinsi']]));
    $q = ['auto' => 1, 'alamat' => $fullAddr];
    if ($lead['latitude'] !== null && $lead['longitude'] !== null) {
        $q['lat'] = $lead['latitude'];
        $q['lng'] = $lead['longitude'];
    }
    $lanjutUrl = $coverageUrl . (strpos($coverageUrl, '?') === false ? '?' : '&') . http_build_query($q);
}

/* Sudah tersimpan tetapi data sesi tidak terbaca (mis. sesi berganti):
   jangan tampilkan form kosong lagi, tampilkan konfirmasi singkat. */
$suksesTanpaData = !$lead
    && $_SERVER['REQUEST_METHOD'] !== 'POST'
    && isset($_GET['sukses']);
$loginPageUrl = appUrl('login.php');

$hasErr = $errors || $formError !== '';
$fe = static function (string $k) use ($errors): string {
    return '<small class="bd-err" id="err-' . e($k) . '" role="alert">' . e($errors[$k] ?? '') . '</small>';
};
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= ($lead || $suksesTanpaData) ? 'Data Berhasil Disimpan' : 'Isi Biodata & Cek Coverage' ?> - YesNet</title>
<meta name="robots" content="noindex">
<meta name="theme-color" content="#0a1d4d">
<meta name="color-scheme" content="light dark">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
<style>
/* ===== YesNet - Halaman Biodata (tema terang & gelap) ===== */
:root {
  color-scheme: light;
  --brand-1: #103b73;
  --brand-2: #14528d;
  --brand-3: #bd2035;
  --grad: linear-gradient(115deg, var(--brand-1), var(--brand-2) 68%, var(--brand-3));
  --bg: #eef3fb;
  --bg-dot: rgba(16, 59, 115, .07);
  --surface: #ffffff;
  --surface-2: #f5f8fe;
  --ink: #0f1f3d;
  --muted: #5b6b8c;
  --line: #dbe4f3;
  --accent: #1d4ed8;
  --accent-soft: #e8f0fd;
  --field: #ffffff;
  --field-dis: #f3f6fb;
  --focus: rgba(37, 99, 235, .18);
  --ok: #12a150;
  --err: #d92d3a;
  --err-soft: #fdecee;
  --err-line: #f6c3c8;
  --shadow: 0 1px 2px rgba(15, 42, 107, .05), 0 24px 60px -28px rgba(15, 42, 107, .32);
  --blob-1: rgba(37, 99, 235, .22);
  --blob-2: rgba(189, 32, 53, .14);
  --header-bg: rgba(10, 29, 77, .92);
  --illu-bg: #e8f0ff;
  --illu-paper: #ffffff;
  --illu-line: #bcd0f7;
  --illu-bar: #d7e4ff;
}
[data-theme="dark"] {
  color-scheme: dark;
  --bg: #070d1a;
  --bg-dot: rgba(148, 178, 255, .06);
  --surface: #0f182b;
  --surface-2: #142039;
  --ink: #e7eefb;
  --muted: #95a4c2;
  --line: #22304d;
  --accent: #7fb0ff;
  --accent-soft: rgba(127, 176, 255, .12);
  --field: #0b1426;
  --field-dis: #111b30;
  --focus: rgba(127, 176, 255, .22);
  --ok: #34d17c;
  --err: #ff6f7d;
  --err-soft: rgba(255, 111, 125, .1);
  --err-line: rgba(255, 111, 125, .35);
  --shadow: 0 1px 2px rgba(0, 0, 0, .4), 0 28px 70px -30px rgba(0, 0, 0, .8);
  --blob-1: rgba(59, 130, 246, .2);
  --blob-2: rgba(225, 29, 72, .14);
  --header-bg: rgba(5, 11, 24, .82);
  --illu-bg: #15233f;
  --illu-paper: #0f182b;
  --illu-line: #2c4675;
  --illu-bar: #22375f;
}

* { box-sizing: border-box; }
html { -webkit-text-size-adjust: 100%; }
body {
  margin: 0;
  min-height: 100vh;
  display: flex;
  flex-direction: column;
  font-family: 'Plus Jakarta Sans', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
  color: var(--ink);
  background:
    radial-gradient(circle at 1px 1px, var(--bg-dot) 1px, transparent 0) 0 0 / 22px 22px,
    var(--bg);
  line-height: 1.55;
  position: relative;
  overflow-x: hidden;
  transition: background-color .3s, color .3s;
}
a { color: var(--accent); }
.ic { width: 1em; height: 1em; flex: none; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
:focus-visible { outline: 3px solid var(--focus); outline-offset: 2px; }

/* Latar bergerak */
.bd-bg { position: fixed; inset: 0; z-index: -1; pointer-events: none; overflow: hidden; }
.bd-bg span { position: absolute; border-radius: 50%; filter: blur(70px); opacity: .9; animation: bd-float 18s ease-in-out infinite; }
.bd-bg .b1 { width: 480px; height: 480px; top: -140px; left: -120px; background: var(--blob-1); }
.bd-bg .b2 { width: 420px; height: 420px; bottom: -160px; right: -120px; background: var(--blob-2); animation-delay: -6s; }
.bd-bg .b3 { width: 300px; height: 300px; top: 40%; left: 60%; background: var(--blob-1); opacity: .5; animation-delay: -12s; }
@keyframes bd-float {
  0%, 100% { transform: translate(0, 0) scale(1); }
  50% { transform: translate(40px, 30px) scale(1.08); }
}

/* ----- Header & footer ----- */
.bd-header { position: sticky; top: 0; z-index: 20; background: var(--header-bg); color: #fff; backdrop-filter: blur(14px); -webkit-backdrop-filter: blur(14px); border-bottom: 1px solid rgba(255, 255, 255, .08); }
.bd-header-in, .bd-footer-in { max-width: 1100px; margin: 0 auto; padding: 12px 20px; display: flex; align-items: center; justify-content: space-between; gap: 16px; }
.bd-head-actions { display: flex; align-items: center; gap: 10px; }
.bd-brand { display: inline-flex; align-items: center; gap: 8px; color: #fff; text-decoration: none; font-size: 22px; }
.bd-brand-image { display: block; width: clamp(118px, 15vw, 146px); height: auto; max-height: 46px; padding: 4px 8px; border-radius: 10px; background: #fff; object-fit: contain; }
.bd-login { display: inline-flex; align-items: center; gap: 7px; background: rgba(255, 255, 255, .1); color: #fff; text-decoration: none; font-size: 13px; font-weight: 700; padding: 9px 15px; border-radius: 999px; border: 1px solid rgba(255, 255, 255, .18); transition: background .2s, border-color .2s; }
.bd-login:hover { background: rgba(255, 255, 255, .18); border-color: rgba(255, 255, 255, .3); }
.bd-theme { width: 40px; height: 40px; display: grid; place-items: center; border-radius: 50%; border: 1px solid rgba(255, 255, 255, .18); background: rgba(255, 255, 255, .1); color: #fff; cursor: pointer; font-size: 18px; transition: background .2s, transform .2s; }
.bd-theme:hover { background: rgba(255, 255, 255, .2); transform: rotate(-12deg); }
.bd-theme .t-sun { display: none; }
[data-theme="dark"] .bd-theme .t-sun { display: block; }
[data-theme="dark"] .bd-theme .t-moon { display: none; }

.bd-footer { background: #0a1d4d; color: #cdd8f2; margin-top: auto; }
[data-theme="dark"] .bd-footer { background: #050b18; border-top: 1px solid var(--line); }
.bd-footer-in { padding: 22px 20px; flex-wrap: wrap; font-size: 13px; }
.bd-footer .bd-brand { font-size: 20px; }
.bd-footer small { display: block; color: #9fb1d9; margin-top: 4px; }
.bd-social { display: flex; gap: 8px; }
.bd-social a { width: 34px; height: 34px; display: grid; place-items: center; border-radius: 10px; background: rgba(255, 255, 255, .08); color: #fff; text-decoration: none; font-size: 12px; font-weight: 700; transition: background .2s, transform .2s; }
.bd-social a:hover { background: var(--brand-2); transform: translateY(-2px); }

/* ----- Layout ----- */
.bd-main { flex: 1; padding: 34px 16px 64px; }
.bd-wrap { max-width: 800px; margin: 0 auto; }
.bd-card {
  position: relative;
  background: var(--surface);
  border: 1px solid var(--line);
  border-radius: 26px;
  padding: 36px;
  box-shadow: var(--shadow);
  overflow: hidden;
  animation: bd-rise .5s cubic-bezier(.2, .8, .2, 1) both;
}
.bd-card::before { content: ""; position: absolute; inset: 0 0 auto 0; height: 5px; background: var(--grad); }
@keyframes bd-rise { from { opacity: 0; transform: translateY(16px); } to { opacity: 1; transform: none; } }

/* ----- Hero ----- */
.bd-hero { text-align: center; margin: 0 auto 26px; max-width: 620px; animation: bd-rise .5s cubic-bezier(.2, .8, .2, 1) both; }
.bd-badge { display: inline-flex; align-items: center; gap: 8px; padding: 7px 14px; border-radius: 999px; background: var(--accent-soft); color: var(--accent); font-size: 12px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; }
.bd-badge i { width: 8px; height: 8px; border-radius: 50%; background: var(--ok); box-shadow: 0 0 0 4px rgba(18, 161, 80, .18); animation: bd-pulse 2s ease-in-out infinite; }
@keyframes bd-pulse { 50% { box-shadow: 0 0 0 7px rgba(18, 161, 80, 0); } }
.bd-hero h1 { margin: 14px 0 8px; font-size: clamp(28px, 5vw, 40px); line-height: 1.12; letter-spacing: -1.2px; font-weight: 800; }
.bd-hero h1 span { background: var(--grad); -webkit-background-clip: text; background-clip: text; color: transparent; }
[data-theme="dark"] .bd-hero h1 span { background: linear-gradient(115deg, #8ab6ff, #c4d8ff 60%, #ff8a9a); -webkit-background-clip: text; background-clip: text; }
.bd-hero p { margin: 0; color: var(--muted); font-size: 15px; }

/* ----- Stepper ----- */
.bd-stepper { list-style: none; margin: 0 auto 22px; padding: 10px 14px; display: flex; align-items: center; max-width: 640px; background: var(--surface); border: 1px solid var(--line); border-radius: 999px; box-shadow: var(--shadow); }
.bd-stepper li { flex: 1; display: flex; align-items: center; gap: 8px; color: var(--muted); font-size: 13px; font-weight: 600; }
.bd-stepper li:last-child { flex: 0 0 auto; }
.bd-stepper li::after { content: ""; flex: 1; height: 2px; margin: 0 10px; border-radius: 2px; background: var(--line); }
.bd-stepper li:last-child::after { display: none; }
.bd-sn { width: 30px; height: 30px; border-radius: 50%; display: grid; place-items: center; background: var(--surface-2); border: 1px solid var(--line); color: var(--muted); font-size: 13px; font-weight: 800; flex: none; }
.bd-stepper .is-active { color: var(--ink); }
.bd-stepper .is-active .bd-sn { background: var(--grad); border-color: transparent; color: #fff; box-shadow: 0 6px 16px -4px rgba(20, 82, 141, .55); }

/* ----- Section heading ----- */
.bd-sec-head { display: flex; align-items: center; gap: 14px; margin-bottom: 18px; }
.bd-sec-ic { width: 48px; height: 48px; border-radius: 15px; display: grid; place-items: center; background: var(--grad); color: #fff; font-size: 22px; flex: none; box-shadow: 0 10px 22px -10px rgba(20, 82, 141, .7); }
.bd-sec-head h2 { margin: 0; font-size: 17px; line-height: 1.3; letter-spacing: -.2px; }
.bd-sec-head p { margin: 2px 0 0; font-size: 13px; color: var(--muted); }
.bd-divider { height: 1px; background: var(--line); border: 0; margin: 28px 0; }

/* ----- Form ----- */
.bd-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 18px 20px; }
.bd-full { grid-column: 1 / -1; }
.bd-field { display: flex; flex-direction: column; gap: 7px; min-width: 0; }
.bd-field > label, .bd-label { font-size: 13px; font-weight: 700; }
.bd-field .req { color: var(--err); }
.bd-field .opt { font-weight: 500; color: var(--muted); }

.bd-field input[type="text"], .bd-field input[type="email"], .bd-field input[type="tel"], .bd-field input[type="password"], .bd-field select, .bd-field textarea {
  width: 100%; font: inherit; font-size: 14.5px; color: var(--ink); background: var(--field);
  border: 1.5px solid var(--line); border-radius: 14px; padding: 0 15px; height: 50px;
  transition: border-color .18s, box-shadow .18s, background-color .3s;
}
.bd-field textarea { height: auto; min-height: 100px; padding: 13px 15px; resize: vertical; }
.bd-field select {
  appearance: none; -webkit-appearance: none; padding-right: 42px; cursor: pointer;
  background: var(--field) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%238a98b6' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E") no-repeat right 15px center / 16px;
}
.bd-field select:disabled { background-color: var(--field-dis); color: var(--muted); cursor: not-allowed; opacity: .8; }
.bd-field input::placeholder, .bd-field textarea::placeholder { color: var(--muted); opacity: .7; }
.bd-field input:hover, .bd-field select:not(:disabled):hover, .bd-field textarea:hover { border-color: color-mix(in srgb, var(--accent) 35%, var(--line)); }
.bd-field input:focus, .bd-field select:focus, .bd-field textarea:focus { outline: none; border-color: var(--accent); box-shadow: 0 0 0 4px var(--focus); }
.bd-field .is-invalid { border-color: var(--err); }
.bd-field .is-invalid:focus { box-shadow: 0 0 0 4px var(--err-soft); }
.bd-err { font-size: 12px; font-weight: 600; color: var(--err); }
.bd-err:empty { display: none; }
.bd-hint { font-size: 12px; color: var(--muted); }

.bd-coord { display: flex; gap: 10px; }
.bd-coord input { flex: 1; min-width: 0; }

.bd-consent { display: flex; gap: 10px; align-items: flex-start; font-size: 13px; color: var(--muted); cursor: pointer; padding: 14px 16px; border-radius: 14px; background: var(--surface-2); border: 1px solid var(--line); }
.bd-consent input { width: 18px; height: 18px; margin: 2px 0 0; accent-color: var(--brand-2); flex: none; }

/* ----- Buttons ----- */
.bd-btn {
  position: relative; overflow: hidden;
  display: inline-flex; align-items: center; justify-content: center; gap: 8px;
  height: 52px; padding: 0 22px; border-radius: 14px; border: 1.5px solid transparent;
  font: inherit; font-size: 15px; font-weight: 700; text-decoration: none; cursor: pointer;
  transition: transform .15s, box-shadow .2s, background-color .2s, border-color .2s;
}
.bd-btn:active { transform: translateY(1px); }
.bd-btn-block { width: 100%; }
.bd-btn-primary { background: var(--grad); color: #fff; box-shadow: 0 14px 28px -14px rgba(20, 82, 141, .8); }
.bd-btn-primary::after { content: ""; position: absolute; top: 0; left: -60%; width: 40%; height: 100%; background: linear-gradient(100deg, transparent, rgba(255, 255, 255, .28), transparent); transform: skewX(-20deg); transition: left .6s; }
.bd-btn-primary:hover { transform: translateY(-1px); box-shadow: 0 18px 34px -14px rgba(20, 82, 141, .9); }
.bd-btn-primary:hover::after { left: 130%; }
.bd-btn-outline { background: var(--surface); color: var(--accent); border-color: color-mix(in srgb, var(--accent) 55%, var(--line)); }
.bd-btn-outline:hover { background: var(--accent-soft); }
.bd-btn-ghost { background: transparent; color: var(--accent); height: 44px; }
.bd-btn-ghost:hover { text-decoration: underline; }
.bd-btn-sm { height: 50px; padding: 0 16px; font-size: 13px; white-space: nowrap; }
.bd-btn:disabled { opacity: .7; cursor: not-allowed; }
.bd-btn.is-loading { color: transparent; pointer-events: none; }
.bd-btn.is-loading::before { content: ""; position: absolute; width: 20px; height: 20px; border-radius: 50%; border: 3px solid rgba(255, 255, 255, .45); border-top-color: #fff; animation: bd-spin .7s linear infinite; }
@keyframes bd-spin { to { transform: rotate(360deg); } }
.bd-actions { margin-top: 26px; display: grid; gap: 8px; }

/* ----- Alerts & notes ----- */
.bd-alert { display: flex; gap: 10px; align-items: flex-start; padding: 13px 15px; border-radius: 14px; margin-bottom: 20px; font-size: 13px; font-weight: 600; background: var(--err-soft); color: var(--err); border: 1px solid var(--err-line); }
.bd-alert .ic { font-size: 18px; margin-top: 1px; }
.bd-note { display: flex; gap: 10px; align-items: center; justify-content: space-between; flex-wrap: wrap; padding: 13px 15px; border-radius: 14px; margin-bottom: 20px; background: var(--accent-soft); border: 1px solid color-mix(in srgb, var(--accent) 25%, transparent); font-size: 13px; }
.bd-note strong { font-weight: 800; }
.bd-geo-msg { font-size: 12px; color: var(--muted); }
.bd-geo-msg.is-ok { color: var(--ok); }
.bd-geo-msg.is-bad { color: var(--err); }
.bd-hp { position: absolute; left: -9999px; width: 1px; height: 1px; overflow: hidden; }
.bd-privacy { margin-top: 18px; padding: 16px 18px; font-size: 12.5px; color: var(--muted); background: var(--surface); border: 1px dashed var(--line); border-radius: 16px; }
.bd-privacy h3 { margin: 0 0 4px; font-size: 13px; color: var(--ink); }
.bd-privacy p { margin: 0; }
.bd-noscript { margin-bottom: 16px; padding: 10px 12px; border-radius: 10px; background: #fff7e0; color: #7a5a00; font-size: 13px; }

/* ----- Success ----- */
.bd-success { text-align: center; padding: 38px 32px 30px; }
.bd-illu { width: 190px; height: auto; margin: 0 auto 4px; display: block; animation: bd-pop .6s cubic-bezier(.2, 1.4, .4, 1) both .1s; }
@keyframes bd-pop { from { opacity: 0; transform: scale(.7); } to { opacity: 1; transform: none; } }
.bd-illu .il-bg { fill: var(--illu-bg); }
.bd-illu .il-paper { fill: var(--illu-paper); stroke: var(--illu-line); }
.bd-illu .il-bar { fill: var(--illu-bar); }
.bd-success h1 { margin: 6px 0 8px; font-size: 26px; line-height: 1.25; letter-spacing: -.6px; }
.bd-success > p { margin: 0 auto 24px; max-width: 480px; color: var(--muted); font-size: 14px; }
.bd-summary { text-align: left; border: 1px solid var(--line); background: var(--surface-2); border-radius: 16px; padding: 18px 20px; margin-bottom: 22px; }
.bd-summary h2 { margin: 0 0 12px; font-size: 14px; }
.bd-summary dl { margin: 0; display: grid; grid-template-columns: 130px 1fr; gap: 9px 0; font-size: 13px; }
.bd-summary dt { color: var(--muted); font-weight: 600; }
.bd-summary dd { margin: 0; font-weight: 700; display: flex; gap: 10px; word-break: break-word; }
.bd-summary dd::before { content: ":"; color: var(--muted); font-weight: 600; }

/* ----- Responsive ----- */
@media (max-width: 640px) {
  .bd-main { padding: 22px 12px 44px; }
  .bd-card { padding: 26px 18px; border-radius: 20px; }
  .bd-grid { grid-template-columns: 1fr; }
  .bd-coord { flex-direction: column; }
  .bd-btn-sm { width: 100%; }
  .bd-stepper { border-radius: 18px; }
  .bd-stepper li:not(.is-active) .bd-sl { display: none; }
  .bd-stepper li::after { margin: 0 6px; }
  .bd-summary dl { grid-template-columns: 105px 1fr; }
  .bd-footer-in { justify-content: center; text-align: center; }
  .bd-login span { display: none; }
}
@media (prefers-reduced-motion: reduce) {
  *, *::before, *::after { transition: none !important; animation: none !important; }
}
</style>
<script>
/* Pasang tema sebelum halaman tampil (mencegah kedip). */
(function () {
  var t = null;
  try { t = localStorage.getItem('yn-theme'); } catch (e) {}
  if (t !== 'light' && t !== 'dark') {
    t = (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light';
  }
  document.documentElement.setAttribute('data-theme', t);
})();
</script>
</head>
<body>

<svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false">
<symbol id="i-wifi" viewBox="0 0 24 24"><path d="M2 8.8a15 15 0 0 1 20 0M5.5 12.3a10 10 0 0 1 13 0M9 15.7a5 5 0 0 1 6 0"/><circle cx="12" cy="19" r="1" fill="currentColor"/></symbol>
<symbol id="i-user" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></symbol>
<symbol id="i-pin" viewBox="0 0 24 24"><path d="M12 22s7-6.5 7-12a7 7 0 0 0-14 0c0 5.5 7 12 7 12z"/><circle cx="12" cy="10" r="2.5"/></symbol>
<symbol id="i-check" viewBox="0 0 24 24"><path d="m5 12 5 5 9-10"/></symbol>
<symbol id="i-arrow" viewBox="0 0 24 24"><path d="M5 12h14m-6-6 6 6-6 6"/></symbol>
<symbol id="i-target" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><circle cx="12" cy="12" r="8"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3"/></symbol>
<symbol id="i-alert" viewBox="0 0 24 24"><path d="M12 3 2 21h20z"/><path d="M12 10v5M12 18v.5"/></symbol>
<symbol id="i-lock" viewBox="0 0 24 24"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></symbol>
<symbol id="i-moon" viewBox="0 0 24 24"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></symbol>
<symbol id="i-sun" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></symbol>
</svg>

<div class="bd-bg" aria-hidden="true"><span class="b1"></span><span class="b2"></span><span class="b3"></span></div>

<header class="bd-header">
  <div class="bd-header-in">
    <a href="<?= e($homeUrl) ?>" class="bd-brand" aria-label="YesNet beranda"><img class="bd-brand-image" src="logo-yesnet.png" alt="YESNET"></a>
    <div class="bd-head-actions">
      <button type="button" class="bd-theme" id="bd-theme" aria-label="Ganti tema terang/gelap" title="Ganti tema">
        <?= ic('moon', 't-moon') ?><?= ic('sun', 't-sun') ?>
      </button>
      <a href="<?= e($loginUrl) ?>" class="bd-login"><?= ic('user') ?><span><?= e($loginLabel) ?></span></a>
    </div>
  </div>
</header>

<main class="bd-main">
<div class="bd-wrap">

<?php if ($lead): ?>
  <!-- ===== Data berhasil disimpan ===== -->
  <section class="bd-card bd-success" aria-labelledby="judul-sukses">
    <svg class="bd-illu" viewBox="0 0 200 160" aria-hidden="true">
      <circle class="il-bg" cx="100" cy="80" r="70"/>
      <rect class="il-paper" x="55" y="38" width="90" height="72" rx="10" stroke-width="2"/>
      <rect class="il-bar" x="68" y="54" width="40" height="6" rx="3"/>
      <rect class="il-bar" x="68" y="68" width="64" height="6" rx="3"/>
      <rect class="il-bar" x="68" y="82" width="50" height="6" rx="3"/>
      <circle cx="135" cy="104" r="20" fill="#1f62ff"/>
      <path d="m126 104 7 7 12-14" fill="none" stroke="#fff" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/>
    </svg>
    <h1 id="judul-sukses">Data Anda Berhasil Disimpan!</h1>
    <p>Akun Anda sudah dibuat. Lanjutkan cek coverage, pilih paket, lalu lakukan pembayaran. Setelah pembayaran, login memakai username dan password Anda untuk masuk ke dashboard.</p>

    <div class="bd-summary">
      <h2>Ringkasan Data</h2>
      <dl>
        <dt>Nama</dt><dd><?= e($lead['nama']) ?></dd>
        <?php if (!empty($_SESSION['bd_username'])): ?>
        <dt>Username</dt><dd><?= e($_SESSION['bd_username']) ?></dd>
        <?php endif; ?>
        <?php if (!empty($_SESSION['bd_cid'])): ?>
        <dt>CID</dt><dd><?= e($_SESSION['bd_cid']) ?></dd>
        <?php endif; ?>
        <dt>No. WhatsApp</dt><dd><?= e(bdPhoneDisplay((string)$lead['whatsapp'])) ?></dd>
        <dt>Alamat</dt><dd><?= e(implode(', ', array_filter([$lead['alamat_lengkap'], $lead['kelurahan'], $lead['kecamatan'], $lead['kota']]))) ?></dd>
      </dl>
    </div>

    <div class="bd-actions">
      <a href="<?= e($lanjutUrl) ?>" class="bd-btn bd-btn-primary bd-btn-block">Lanjut ke Pengecekan Coverage <?= ic('arrow') ?></a>
      <a href="<?= e($homeUrl) ?>" class="bd-btn bd-btn-ghost">Kembali ke Beranda</a>
    </div>
  </section>

<?php elseif ($suksesTanpaData): ?>
  <!-- ===== Tersimpan, tetapi ringkasan tidak bisa dimuat ===== -->
  <section class="bd-card bd-success" aria-labelledby="judul-sukses2">
    <h1 id="judul-sukses2">Pendaftaran Anda sudah tersimpan</h1>
    <?php if ($bdCoverageMenolak): ?>
    <p>Akun Anda sudah dibuat, tetapi halaman cek coverage belum bisa dibuka. Silakan hubungi kami lewat WhatsApp, atau login memakai username dan password yang tadi Anda buat.</p>
    <?php else: ?>
    <p>Akun Anda sudah dibuat. Lanjutkan ke pengecekan coverage, atau login memakai username dan password yang tadi Anda buat.</p>
    <?php endif; ?>
    <div class="bd-actions">
      <a href="<?= e($coverageUrl) ?>" class="bd-btn bd-btn-primary bd-btn-block">Lanjut ke Pengecekan Coverage <?= ic('arrow') ?></a>
      <a href="<?= e($loginPageUrl) ?>" class="bd-btn bd-btn-outline bd-btn-block">Login</a>
    </div>
  </section>

<?php else: ?>
  <!-- ===== Form biodata ===== -->
  <div class="bd-hero">
    <span class="bd-badge"><i></i> Pendaftaran online</span>
    <h1>Mulai berlangganan <span>YesNet</span></h1>
    <p>Isi biodata dan buat akun dalam satu langkah. Setelah itu cek coverage, pilih paket, lalu bayar secara online.</p>
  </div>

  <ol class="bd-stepper" aria-label="Tahapan pendaftaran">
    <li class="is-active" aria-current="step"><span class="bd-sn">1</span><span class="bd-sl">Biodata</span></li>
    <li><span class="bd-sn">2</span><span class="bd-sl">Coverage</span></li>
    <li><span class="bd-sn">3</span><span class="bd-sl">Paket</span></li>
    <li><span class="bd-sn">4</span><span class="bd-sl">Pembayaran</span></li>
  </ol>

  <section class="bd-card">
    <noscript><div class="bd-noscript">Aktifkan JavaScript agar pilihan provinsi sampai kelurahan dapat dimuat.</div></noscript>

    <?php if ($bdSudahDaftar && !$hasErr): ?>
    <div class="bd-note">
      <span>Anda sudah mendaftar<?= $bdUsernameTerdaftar !== '' ? ' sebagai <strong>' . e($bdUsernameTerdaftar) . '</strong>' : '' ?> di browser ini.
        Lanjutkan ke cek coverage, atau isi form di bawah untuk mendaftar dengan data lain.</span>
      <span style="display:flex;gap:12px;flex-wrap:wrap">
        <a href="<?= e($coverageUrl) ?>"><strong>Lanjut ke Cek Coverage &rarr;</strong></a>
        <a href="biodata.php?baru=1">Daftar dengan data lain</a>
      </span>
    </div>
    <?php endif; ?>

    <?php if ($hasErr): ?>
    <div class="bd-alert" role="alert"><?= ic('alert') ?><span><?= $formError !== '' ? e($formError) : 'Periksa kembali isian yang ditandai merah.' ?></span></div>
    <?php endif; ?>

    <?php if ($paketInfo): ?>
    <div class="bd-note">
      <span>Paket pilihan: <strong><?= e($paketInfo['nama']) ?><?= $paketInfo['mbps'] ? ' - ' . (int)$paketInfo['mbps'] . ' Mbps' : '' ?></strong>
        <?php if ($promoCode === '' && $paketInfo['pricing']['promo_aktif']): ?>
          <br><del><?= e(rupiah($paketInfo['pricing']['harga_normal'])) ?></del>
          <strong><?= e(rupiah($paketInfo['pricing']['harga_akhir'])) ?>/bulan</strong>
          (hemat <?= e(rupiah($paketInfo['pricing']['diskon'])) ?>)
        <?php elseif ($paketInfo['pricing']['harga_normal'] > 0): ?>
          <br><?= e(rupiah($paketInfo['pricing']['harga_normal'])) ?>/bulan
        <?php endif; ?>
        <?php if ($promoCode !== ''): ?>
          <br><strong><?= e($paketInfo['subscription_promo']['nama']) ?></strong>:
          bayar <?= (int) $paketInfo['subscription_promo']['bayar_bulan'] ?> bulan,
          gratis <?= (int) $paketInfo['subscription_promo']['bonus_bulan'] ?> bulan.
          Total pembayaran <?= e(rupiah($paketInfo['subscription_promo']['total_bayar'])) ?> untuk
          <?= (int) $paketInfo['subscription_promo']['total_bulan'] ?> bulan layanan.
        <?php endif; ?>
      </span>
      <a href="<?= e($homeUrl) ?>#paket">Ubah paket</a>
    </div>
    <?php endif; ?>

    <form id="bd-form" method="post" action="<?= e($selfUrl) ?>" novalidate autocomplete="on">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['bd_csrf']) ?>">
      <input type="hidden" name="paket" value="<?= (int)$paketId ?>">
      <input type="hidden" name="wilayah" value="<?= e($wilayahReq) ?>">
      <input type="hidden" name="promo" value="<?= e($promoCode) ?>">
      <div class="bd-hp" aria-hidden="true"><label>Jangan diisi<input type="text" name="bd_hp_note" value="" tabindex="-1" autocomplete="off" data-lpignore="true" data-1p-ignore></label></div>

      <div class="bd-sec-head">
        <div class="bd-sec-ic"><?= ic('user') ?></div>
        <div><h2>Data Calon Pelanggan</h2><p>Lengkapi data diri Anda untuk melanjutkan proses pengecekan coverage.</p></div>
      </div>

      <div class="bd-grid">
        <div class="bd-field bd-full">
          <label for="nama">Nama Lengkap <span class="req">*</span></label>
          <input type="text" id="nama" name="nama" value="<?= e($old['nama']) ?>" placeholder="Masukkan nama lengkap" autocomplete="name" maxlength="100" required class="<?= isset($errors['nama']) ? 'is-invalid' : '' ?>">
          <?= $fe('nama') ?>
        </div>
        <div class="bd-field">
          <label for="whatsapp">Nomor WhatsApp <span class="req">*</span></label>
          <input type="tel" id="whatsapp" name="whatsapp" value="<?= e($old['whatsapp']) ?>" placeholder="08xxxxxxxxxx" inputmode="tel" autocomplete="tel" maxlength="20" required class="<?= isset($errors['whatsapp']) ? 'is-invalid' : '' ?>">
          <?= $fe('whatsapp') ?>
        </div>
        <div class="bd-field">
          <label for="email">Email <span class="req">*</span></label>
          <input type="email" id="email" name="email" value="<?= e($old['email']) ?>" placeholder="nama@email.com" autocomplete="email" maxlength="120" required class="<?= isset($errors['email']) ? 'is-invalid' : '' ?>">
          <?= $fe('email') ?>
        </div>
      </div>

      <hr class="bd-divider">

      <div class="bd-sec-head">
        <div class="bd-sec-ic"><?= ic('lock') ?></div>
        <div><h2>Akun Login</h2><p>Dipakai untuk login ke dashboard setelah pembayaran.</p></div>
      </div>

      <div class="bd-grid">
        <div class="bd-field">
          <label for="username">Username <span class="req">*</span></label>
          <input type="text" id="username" name="username" value="<?= e($old['username']) ?>" placeholder="Contoh: pelanggan123" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="50" required class="<?= isset($errors['username']) ? 'is-invalid' : '' ?>">
          <?= $fe('username') ?>
        </div>
        <div class="bd-field">
          <label for="nik">NIK <span class="req">*</span></label>
          <input type="text" id="nik" name="nik" value="<?= e($old['nik']) ?>" placeholder="16 digit sesuai KTP" inputmode="numeric" autocomplete="off" maxlength="16" required class="<?= isset($errors['nik']) ? 'is-invalid' : '' ?>">
          <?= $fe('nik') ?>
        </div>
        <div class="bd-field">
          <label for="password">Password <span class="req">*</span></label>
          <input type="password" id="password" name="password" placeholder="Minimal <?= (int) $pwMin ?> karakter, huruf &amp; angka" autocomplete="new-password" minlength="<?= (int) $pwMin ?>" maxlength="72" required class="<?= isset($errors['password']) ? 'is-invalid' : '' ?>">
          <?= $fe('password') ?>
        </div>
        <div class="bd-field">
          <label for="password_confirm">Konfirmasi Password <span class="req">*</span></label>
          <input type="password" id="password_confirm" name="password_confirm" placeholder="Ulangi password" autocomplete="new-password" maxlength="72" required>
          <small class="bd-err" id="err-password_confirm" role="alert"></small>
        </div>
      </div>

      <hr class="bd-divider">

      <div class="bd-sec-head">
        <div class="bd-sec-ic"><?= ic('pin') ?></div>
        <div><h2>Alamat Pemasangan</h2><p>Pastikan alamat sesuai dengan lokasi pemasangan internet.</p></div>
      </div>

      <div class="bd-grid">
        <div class="bd-field">
          <label for="provinsi">Provinsi <span class="req">*</span></label>
          <select id="provinsi" name="provinsi" data-old="<?= e($old['provinsi']) ?>" required class="<?= isset($errors['provinsi']) ? 'is-invalid' : '' ?>"><option value="">Pilih provinsi</option></select>
          <?= $fe('provinsi') ?>
        </div>
        <div class="bd-field">
          <label for="kota">Kota/Kabupaten <span class="req">*</span></label>
          <select id="kota" name="kota" data-old="<?= e($old['kota']) ?>" required disabled class="<?= isset($errors['kota']) ? 'is-invalid' : '' ?>"><option value="">Pilih kota/kabupaten</option></select>
          <?= $fe('kota') ?>
        </div>
        <div class="bd-field">
          <label for="kecamatan">Kecamatan <span class="req">*</span></label>
          <select id="kecamatan" name="kecamatan" data-old="<?= e($old['kecamatan']) ?>" required disabled class="<?= isset($errors['kecamatan']) ? 'is-invalid' : '' ?>"><option value="">Pilih kecamatan</option></select>
          <?= $fe('kecamatan') ?>
        </div>
        <div class="bd-field">
          <label for="kelurahan">Kelurahan <span class="req">*</span></label>
          <select id="kelurahan" name="kelurahan" data-old="<?= e($old['kelurahan']) ?>" required disabled class="<?= isset($errors['kelurahan']) ? 'is-invalid' : '' ?>"><option value="">Pilih kelurahan</option></select>
          <?= $fe('kelurahan') ?>
        </div>

        <div class="bd-field bd-full">
          <label for="alamat">Alamat Lengkap <span class="req">*</span></label>
          <textarea id="alamat" name="alamat" rows="3" maxlength="500" placeholder="Jalan, nomor rumah, RT/RW, patokan lokasi..." autocomplete="street-address" required class="<?= isset($errors['alamat']) ? 'is-invalid' : '' ?>"><?= e($old['alamat']) ?></textarea>
          <?= $fe('alamat') ?>
        </div>

        <div class="bd-field bd-full">
          <label for="koordinat">Koordinat <span class="opt">(opsional)</span></label>
          <div class="bd-coord">
            <input type="text" id="koordinat" name="koordinat" value="<?= e($old['koordinat']) ?>" placeholder="Latitude, Longitude" inputmode="decimal" autocomplete="off" class="<?= isset($errors['koordinat']) ? 'is-invalid' : '' ?>">
            <button type="button" class="bd-btn bd-btn-outline bd-btn-sm" id="bd-geo"><?= ic('target') ?>Gunakan Lokasi Saya</button>
          </div>
          <span class="bd-geo-msg" id="bd-geo-msg" aria-live="polite"></span>
          <?= $fe('koordinat') ?>
        </div>

        <div class="bd-field bd-full">
          <label class="bd-consent" for="setuju">
            <input type="checkbox" id="setuju" name="setuju" value="1"<?= $old['setuju'] !== '' ? ' checked' : '' ?>>
            <span>Saya menyetujui pengolahan data pribadi sesuai dengan <a href="#kebijakan">Kebijakan Privasi</a>.</span>
          </label>
          <?= $fe('setuju') ?>
        </div>
      </div>

      <div class="bd-actions">
        <button type="submit" class="bd-btn bd-btn-primary bd-btn-block" id="bd-submit">Simpan Biodata &amp; Lanjut Cek Coverage <?= ic('arrow') ?></button>
        <a href="<?= e($homeUrl) ?>" class="bd-btn bd-btn-ghost">Kembali ke Beranda</a>
      </div>
    </form>
  </section>

  <aside class="bd-privacy" id="kebijakan">
    <h3>Kebijakan Privasi</h3>
    <p>Data yang Anda isi dipakai untuk memeriksa ketersediaan jaringan, menjadwalkan survei, dan menghubungi Anda terkait layanan YesNet. Data tetap tersimpan sebagai prospek meskipun jaringan belum tersedia di lokasi Anda, agar kami dapat menghubungi Anda saat jaringan sudah menjangkau area tersebut.</p>
  </aside>
<?php endif; ?>

</div>
</main>

<footer class="bd-footer">
  <div class="bd-footer-in">
    <div>
      <a href="<?= e($homeUrl) ?>" class="bd-brand"><img class="bd-brand-image" src="logo-yesnet.png" alt="YESNET"></a>
      <small>Internet Cepat &amp; Stabil</small>
    </div>
    <div class="bd-social" aria-label="Media sosial">
      <a href="#" aria-label="Facebook">f</a>
      <a href="https://www.instagram.com/yesnet.id/" target="_blank" rel="noopener noreferrer" aria-label="Instagram YesNet">ig</a>
      <a href="#" aria-label="YouTube">yt</a>
      <a href="https://wa.me/6285604145030" target="_blank" rel="noopener" aria-label="WhatsApp">wa</a>
    </div>
    <span>© <?= date('Y') ?> YesNet. All rights reserved.</span>
  </div>
</footer>

<?php if (!$lead && !$suksesTanpaData): ?>
<script>
/* YesNet - Halaman Biodata: dropdown wilayah, lokasi saya, validasi form */
(function () {
  'use strict';

  var form = document.getElementById('bd-form');
  if (!form) return;

  var $ = function (id) { return document.getElementById(id); };

  /* ---------- Util ---------- */
  function normalizePhone(v) {
    var d = String(v || '').replace(/\D+/g, '');
    if (!d) return '';
    if (d.indexOf('62') === 0) return d;
    if (d.charAt(0) === '0') return '62' + d.slice(1);
    if (d.charAt(0) === '8') return '62' + d;
    return d;
  }

  function showErr(id, msg) {
    var span = $('err-' + id);
    var field = $(id);
    if (span) span.textContent = msg || '';
    if (field) {
      field.classList.toggle('is-invalid', !!msg);
      if (msg) field.setAttribute('aria-invalid', 'true'); else field.removeAttribute('aria-invalid');
    }
  }

  /* ---------- Dropdown wilayah (provinsi > kota > kecamatan > kelurahan) ---------- */
  var API = 'https://www.emsifa.com/api-wilayah-indonesia/api/';
  var cache = {};
  var order = ['provinsi', 'kota', 'kecamatan', 'kelurahan'];
  var paths = [
    function () { return 'provinces.json'; },
    function (c) { return 'regencies/' + c + '.json'; },
    function (c) { return 'districts/' + c + '.json'; },
    function (c) { return 'villages/' + c + '.json'; }
  ];
  var labels = {
    provinsi: 'Pilih provinsi',
    kota: 'Pilih kota/kabupaten',
    kecamatan: 'Pilih kecamatan',
    kelurahan: 'Pilih kelurahan'
  };

  function title(s) {
    return String(s).toLowerCase()
      .replace(/(^|\s)(\S)/g, function (m, a, b) { return a + b.toUpperCase(); })
      .replace(/\bDki\b/, 'DKI').replace(/\bDi\b/, 'DI');
  }

  function getJSON(path) {
    if (cache[path]) return Promise.resolve(cache[path]);
    var ctl = ('AbortController' in window) ? new AbortController() : null;
    var timer = setTimeout(function () { if (ctl) ctl.abort(); }, 9000);
    return fetch(API + path, ctl ? { signal: ctl.signal } : undefined)
      .then(function (r) { clearTimeout(timer); if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
      .then(function (d) { cache[path] = d; return d; });
  }

  function currentSelect(i) {
    var el = $(order[i]);
    return el && el.tagName === 'SELECT' ? el : null;
  }

  function fillSelect(sel, items, label) {
    sel.innerHTML = '';
    var first = document.createElement('option');
    first.value = ''; first.textContent = label;
    sel.appendChild(first);
    items.forEach(function (it) {
      var o = document.createElement('option');
      o.value = title(it.name); o.textContent = title(it.name);
      o.setAttribute('data-code', it.id);
      sel.appendChild(o);
    });
  }

  function pickOld(sel) {
    var old = (sel.getAttribute('data-old') || '').toLowerCase();
    sel.removeAttribute('data-old');
    if (!old) return false;
    for (var i = 0; i < sel.options.length; i++) {
      if (sel.options[i].value.toLowerCase() === old) { sel.selectedIndex = i; return true; }
    }
    return false;
  }

  function resetFrom(i) {
    for (; i < order.length; i++) {
      var s = currentSelect(i);
      if (s) { fillSelect(s, [], labels[order[i]]); s.disabled = true; }
    }
  }

  /* Jika API tidak bisa diakses, ganti dropdown dengan kolom ketik manual */
  function toText(from) {
    for (var i = from; i < order.length; i++) {
      var s = currentSelect(i);
      if (!s) continue;
      var inp = document.createElement('input');
      inp.type = 'text';
      inp.id = s.id; inp.name = s.name; inp.className = s.className;
      inp.required = true; inp.maxLength = 100;
      inp.placeholder = 'Ketik ' + labels[order[i]].replace('Pilih ', '');
      inp.value = s.getAttribute('data-old') || '';
      s.parentNode.replaceChild(inp, s);
    }
  }

  function loadLevel(i) {
    var sel = currentSelect(i);
    if (!sel) return Promise.resolve();
    var code = '';
    if (i > 0) {
      var parent = currentSelect(i - 1);
      var opt = parent && parent.options[parent.selectedIndex];
      code = opt ? opt.getAttribute('data-code') : '';
      if (!code) { resetFrom(i); return Promise.resolve(); }
    }
    sel.disabled = true;
    sel.innerHTML = '<option value="">Memuat…</option>';
    return getJSON(paths[i](code)).then(function (items) {
      fillSelect(sel, items, labels[order[i]]);
      sel.disabled = false;
      if (pickOld(sel) && i < order.length - 1) return loadLevel(i + 1);
    }).catch(function () {
      toText(i);
    });
  }

  order.forEach(function (id, i) {
    var el = $(id);
    if (!el || el.tagName !== 'SELECT') return;
    el.addEventListener('change', function () {
      showErr(id, '');
      resetFrom(i + 1);
      if (el.value && i < order.length - 1) loadLevel(i + 1);
    });
  });

  resetFrom(1);
  loadLevel(0);

  /* ---------- Gunakan lokasi saya ---------- */
  var geoBtn = $('bd-geo');
  var geoMsg = $('bd-geo-msg');
  var coord = $('koordinat');

  function say(text, cls) {
    if (!geoMsg) return;
    geoMsg.textContent = text || '';
    geoMsg.className = 'bd-geo-msg' + (cls ? ' ' + cls : '');
  }

  if (geoBtn && coord) {
    geoBtn.addEventListener('click', function () {
      if (!navigator.geolocation) { say('Perangkat Anda tidak mendukung pencarian lokasi.', 'is-bad'); return; }
      if (window.isSecureContext === false) { say('Pencarian lokasi hanya bisa lewat koneksi HTTPS.', 'is-bad'); return; }
      geoBtn.disabled = true;
      say('Mencari lokasi Anda…');
      navigator.geolocation.getCurrentPosition(function (p) {
        coord.value = p.coords.latitude.toFixed(6) + ', ' + p.coords.longitude.toFixed(6);
        showErr('koordinat', '');
        say('Koordinat berhasil diisi.', 'is-ok');
        geoBtn.disabled = false;
      }, function (err) {
        var m = err.code === 1 ? 'Izin lokasi ditolak. Anda bisa mengisi koordinat secara manual atau melewatinya.'
              : err.code === 3 ? 'Waktu pencarian lokasi habis. Coba lagi.'
              : 'Lokasi tidak dapat ditemukan.';
        say(m, 'is-bad');
        geoBtn.disabled = false;
      }, { enableHighAccuracy: true, timeout: 12000, maximumAge: 60000 });
    });
  }

  /* ---------- Validasi (mengikuti aturan di server) ---------- */
  function val(id) {
    var el = $(id);
    return el ? String(el.value || '').replace(/\s+/g, ' ').trim() : '';
  }

  var rules = {
    nama: function () {
      var v = val('nama');
      if (!v) return 'Nama lengkap wajib diisi.';
      if (v.length < 3) return 'Nama minimal 3 karakter.';
      if (!/^[\p{L}\p{M}\s.'’-]+$/u.test(v)) return 'Nama hanya boleh berisi huruf.';
    },
    whatsapp: function () {
      var v = val('whatsapp');
      if (!v) return 'Nomor WhatsApp wajib diisi.';
      if (!/^628\d{7,12}$/.test(normalizePhone(v))) return 'Gunakan nomor WhatsApp yang valid, contoh 081234567890.';
    },
    email: function () {
      var v = val('email');
      if (!v) return 'Email wajib diisi.';
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v)) return 'Format email tidak valid.';
    },
    username: function () {
      if (!/^[a-zA-Z0-9._-]{4,50}$/.test(val('username'))) return 'Username 4-50 karakter: huruf, angka, titik, minus, atau garis bawah.';
    },
    nik: function () {
      if (!/^[0-9]{16}$/.test(val('nik').replace(/\D/g, ''))) return 'NIK wajib 16 digit angka.';
    },
    password: function () {
      var v = $('password') ? $('password').value : '';
      if (v.length < <?= (int) $pwMin ?> || !/[A-Za-z]/.test(v) || !/[0-9]/.test(v)) return 'Password minimal <?= (int) $pwMin ?> karakter dengan kombinasi huruf dan angka.';
    },
    password_confirm: function () {
      if (($('password_confirm') || {}).value !== ($('password') || {}).value) return 'Konfirmasi password tidak sama.';
    },
    provinsi: function () { if (!val('provinsi')) return 'Pilih provinsi.'; },
    kota: function () { if (!val('kota')) return 'Pilih kota/kabupaten.'; },
    kecamatan: function () { if (!val('kecamatan')) return 'Pilih kecamatan.'; },
    kelurahan: function () { if (!val('kelurahan')) return 'Pilih kelurahan.'; },
    alamat: function () {
      var v = val('alamat');
      if (!v) return 'Alamat lengkap wajib diisi.';
      if (v.length < 10) return 'Tulis alamat lebih lengkap (jalan, nomor, RT/RW).';
    },
    koordinat: function () {
      var v = val('koordinat');
      if (!v) return;
      var m = v.match(/^(-?\d{1,2}(?:\.\d+)?)\s*[,; ]\s*(-?\d{1,3}(?:\.\d+)?)$/);
      if (!m) return 'Format koordinat: latitude, longitude. Contoh: -7.257472, 112.752088';
      var lat = parseFloat(m[1]), lng = parseFloat(m[2]);
      if (lat < -11 || lat > 6 || lng < 95 || lng > 141) return 'Koordinat berada di luar wilayah Indonesia.';
    },
    setuju: function () {
      if (!$('setuju').checked) return 'Anda perlu menyetujui kebijakan privasi untuk melanjutkan.';
    }
  };

  var ids = Object.keys(rules);

  ids.forEach(function (id) {
    var el = $(id);
    if (!el) return;
    el.addEventListener('blur', function () { showErr(id, rules[id]() || ''); });
    el.addEventListener(id === 'setuju' ? 'change' : 'input', function () {
      if (el.classList.contains('is-invalid')) showErr(id, rules[id]() || '');
    });
  });

  var phone = $('whatsapp');
  if (phone) phone.addEventListener('input', function () {
    var clean = phone.value.replace(/[^\d+\s-]/g, '');
    if (clean !== phone.value) phone.value = clean;
  });

  var submitBtn = $('bd-submit');

  form.addEventListener('submit', function (ev) {
    var first = null;
    ids.forEach(function (id) {
      var msg = rules[id]() || '';
      showErr(id, msg);
      if (msg && !first) first = $(id);
    });
    if (first) {
      ev.preventDefault();
      first.focus({ preventScroll: true });
      first.scrollIntoView({ behavior: 'smooth', block: 'center' });
      return;
    }
    if (submitBtn) submitBtn.classList.add('is-loading');
  });

  /* tombol kembali dari browser: pulihkan tombol kirim */
  window.addEventListener('pageshow', function () {
    if (submitBtn) submitBtn.classList.remove('is-loading');
  });
})();

</script>
<?php endif; ?>
<script>
/* Tombol tema terang/gelap (pilihan disimpan di browser). */
(function () {
  var btn = document.getElementById('bd-theme');
  if (!btn) return;
  var root = document.documentElement;
  function sync() {
    var dark = root.getAttribute('data-theme') === 'dark';
    btn.setAttribute('aria-pressed', dark ? 'true' : 'false');
    btn.setAttribute('aria-label', dark ? 'Aktifkan tema terang' : 'Aktifkan tema gelap');
    var meta = document.querySelector('meta[name="theme-color"]');
    if (meta) meta.setAttribute('content', dark ? '#050b18' : '#0a1d4d');
  }
  btn.addEventListener('click', function () {
    var next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
    root.setAttribute('data-theme', next);
    try { localStorage.setItem('yn-theme', next); } catch (e) {}
    sync();
  });
  sync();
})();
</script>
</body>
</html>