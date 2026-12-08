<?php

if (defined('YESNET_OTP_LOADED')) {
    return;
}
define('YESNET_OTP_LOADED', true);

const OTP_LENGTH          = 6;
const OTP_TTL             = 300;   // 5 menit
const OTP_RESEND_COOLDOWN = 60;    // detik
const OTP_MAX_ATTEMPTS    = 5;     // percobaan salah per kode
const OTP_SEND_WINDOW     = 1800;  // 30 menit
const OTP_MAX_SEND_TARGET = 5;     // kode per tujuan dalam window
const OTP_MAX_SEND_IP     = 15;    // kode per IP per jam
const PASSWORD_MIN_LENGTH = 8;

/* =========================================================
   KOMPATIBILITAS HOSTING
   Fungsi yang sering dinonaktifkan hosting dipanggil lewat helper aman.
========================================================= */

function yn_fn(string $name): bool
{
    static $disabled = null;
    if ($disabled === null) {
        $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
    }
    return function_exists($name) && !in_array(strtolower($name), $disabled, true);
}

function yn_strlen(string $s): int
{
    return yn_fn('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen(utf8_safe($s));
}

function yn_substr(string $s, int $start, ?int $len = null): string
{
    if (yn_fn('mb_substr')) {
        return mb_substr($s, $start, $len, 'UTF-8');
    }
    return $len === null ? substr($s, $start) : substr($s, $start, $len);
}

function utf8_safe(string $s): string
{
    return preg_replace('/[\x80-\xBF]/', '', $s) ?? $s; /* hitung karakter tanpa mbstring */
}

/* =========================================================
   KONFIGURASI & KUNCI RAHASIA
========================================================= */

function otp_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = __DIR__ . '/otp_config.php';
        $cfg = is_file($file) ? (array) include $file : [];
        /* use_php_mail default FALSE: mail() di XAMPP/localhost "berhasil" tapi email tidak pernah sampai */
        $cfg += ['smtp' => [], 'whatsapp' => [], 'sms' => [], 'status_pending' => 0, 'status_active' => 1, 'dev_log_file' => '', 'app_url' => '', 'use_php_mail' => false, 'ca_file' => '', 'otp_wajib' => true];
        $cfg['smtp'] += ['host' => '', 'port' => 587, 'encryption' => 'tls', 'username' => '', 'password' => '', 'from_email' => '', 'from_name' => 'YESNET', 'timeout' => 15];
        $cfg['whatsapp'] += ['provider' => '', 'fonnte_token' => '', 'generic' => []];
        $cfg['sms'] += ['url' => ''];

        /* rapikan spasi tak sengaja saat copy-paste */
        foreach (['host', 'username', 'from_email', 'encryption'] as $k) {
            $cfg['smtp'][$k] = trim((string) $cfg['smtp'][$k]);
        }
        $cfg['smtp']['encryption'] = strtolower($cfg['smtp']['encryption']);
        $cfg['whatsapp']['fonnte_token'] = trim((string) $cfg['whatsapp']['fonnte_token']);
        $cfg['whatsapp']['provider'] = strtolower(trim((string) $cfg['whatsapp']['provider']));

        /* Alamat Gmail diisi tapi host kosong -> pakai setelan Gmail otomatis */
        if ($cfg['smtp']['host'] === '' && preg_match('/@(gmail|googlemail)\.com$/i', $cfg['smtp']['username'])) {
            $cfg['smtp']['host'] = 'smtp.gmail.com';
        }
        /* Port & enkripsi harus berpasangan: 465 = ssl, 587 = tls */
        if ((int) $cfg['smtp']['port'] === 465) {
            $cfg['smtp']['encryption'] = 'ssl';
        } elseif ((int) $cfg['smtp']['port'] === 587 && $cfg['smtp']['encryption'] === 'ssl') {
            $cfg['smtp']['encryption'] = 'tls';
        }

        /* Fonnte otomatis aktif jika token diisi */
        if ($cfg['whatsapp']['provider'] === '' && $cfg['whatsapp']['fonnte_token'] !== '') {
            $cfg['whatsapp']['provider'] = 'fonnte';
        }
        /* Pengirim email default = username SMTP; buang spasi pada App Password Gmail */
        if ($cfg['smtp']['from_email'] === '') {
            $cfg['smtp']['from_email'] = $cfg['smtp']['username'];
        }
        if (stripos($cfg['smtp']['host'], 'gmail') !== false) {
            $cfg['smtp']['password'] = str_replace(' ', '', (string) $cfg['smtp']['password']);
            /* Gmail selalu mengirim atas nama akun login; samakan agar tidak ditolak/spam */
            $cfg['smtp']['from_email'] = $cfg['smtp']['username'];
        }
    }
    return $cfg;
}

/* Alasan kegagalan kirim terakhir (tanpa kode OTP). Dipakai halaman cek/tes. */
function otp_last_error(?string $set = null): string
{
    static $last = '';
    if ($set !== null) {
        $last = $set;
        if ($set !== '') {
            error_log('[OTP] ' . $set);
        }
    }
    return $last;
}

/* File sertifikat CA (penting di XAMPP Windows: "certificate verify failed") */
function yn_ca_file(): string
{
    $cands = [
        (string) (otp_config()['ca_file'] ?? ''),
        (string) ini_get('openssl.cafile'),
        (string) ini_get('curl.cainfo'),
        __DIR__ . '/cacert.pem',
    ];
    foreach ($cands as $f) {
        if ($f !== '' && @is_file($f)) {
            return $f;
        }
    }
    return '';
}

/* SMTP dianggap siap hanya jika host, username, dan password terisi */
function otp_smtp_ready(): bool
{
    $s = otp_config()['smtp'];
    return $s['host'] !== '' && $s['username'] !== '' && (string) $s['password'] !== ''
        && filter_var($s['from_email'], FILTER_VALIDATE_EMAIL) && yn_fn('stream_socket_client');
}

function otp_secret(): string
{
    static $key = null;
    if ($key !== null) {
        return $key;
    }
    $cfg = otp_config();
    if (!empty($cfg['app_key']) && strlen((string) $cfg['app_key']) >= 32) {
        return $key = (string) $cfg['app_key'];
    }
    if (defined('APP_KEY') && strlen((string) APP_KEY) >= 32) {
        return $key = (string) APP_KEY;
    }
    $file = __DIR__ . '/app_secret.php';
    if (is_file($file)) {
        $k = include $file;
        if (is_string($k) && strlen($k) >= 32) {
            return $key = $k;
        }
    }
    /* Coba simpan kunci acak sekali (jika folder config bisa ditulis) */
    if (@is_writable(__DIR__)) {
        $k = bin2hex(random_bytes(32));
        if (@file_put_contents($file, "<?php\n/* Dibuat otomatis oleh config/otp.php. Jangan dibagikan. */\nreturn '" . $k . "';\n", LOCK_EX) !== false) {
            if (yn_fn('chmod')) {
                @chmod($file, 0600);
            }
            return $key = $k;
        }
    }
    /*
     * Folder config tidak bisa ditulis (umum di hosting): turunkan kunci yang
     * stabil dan rahasia dari isi config/database.php (berisi kredensial DB,
     * tidak terbaca lewat browser). Halaman TIDAK lagi gagal karena izin folder.
     * Untuk keamanan terbaik tetap isi 'app_key' di config/otp_config.php.
     */
    $seed = (string) @file_get_contents(__DIR__ . '/database.php');
    return $key = hash('sha256', 'yesnet-otp|' . $seed . '|' . __DIR__);
}

/* =========================================================
   HELPER UMUM
========================================================= */

if (!function_exists('e')) {
    function e($value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

function yn_csrf(string $name): string
{
    if (empty($_SESSION['csrf_' . $name])) {
        $_SESSION['csrf_' . $name] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_' . $name];
}

function yn_csrf_check(string $name): bool
{
    $token = (string) ($_POST['csrf'] ?? $_POST['csrf_token'] ?? '');
    return $token !== '' && !empty($_SESSION['csrf_' . $name]) && hash_equals($_SESSION['csrf_' . $name], $token);
}

function yn_flash(string $key, ?string $msg = null): ?string
{
    if ($msg !== null) {
        $_SESSION['flash_' . $key] = $msg;
        return null;
    }
    $v = $_SESSION['flash_' . $key] ?? null;
    unset($_SESSION['flash_' . $key]);
    return $v;
}

function yn_redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function yn_client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

function yn_now(int $offset = 0): string
{
    return date('Y-m-d H:i:s', time() + $offset);
}

function yn_status_active($status): bool
{
    $s = strtolower(trim((string) $status));
    return in_array($s, ['active', 'aktif', '1', strtolower((string) otp_config()['status_active'])], true);
}

/* Nomor Indonesia -> 08xxxxxxxx. Mengembalikan '' jika tidak valid. */
function yn_normalize_phone(string $phone): string
{
    $p = preg_replace('/[\s\-().]/', '', $phone);
    if (strpos($p, '+62') === 0) {
        $p = '0' . substr($p, 3);
    } elseif (strpos($p, '62') === 0) {
        $p = '0' . substr($p, 2);
    }
    return preg_match('/^08[1-9][0-9]{6,11}$/', $p) ? $p : '';
}

function yn_phone_intl(string $phone): string
{
    $p = yn_normalize_phone($phone);
    return $p === '' ? '' : '62' . substr($p, 1);
}

/* Semua variasi penulisan nomor untuk pencarian di database */
function yn_phone_variants(string $phone): array
{
    $p = yn_normalize_phone($phone);
    if ($p === '') {
        return [];
    }
    $rest = substr($p, 1);
    return [$p, '62' . $rest, '+62' . $rest];
}

function yn_mask_email(string $email): string
{
    if (strpos($email, '@') === false) {
        return '';
    }
    [$u, $d] = explode('@', $email, 2);
    $show = yn_substr($u, 0, min(2, yn_strlen($u)));
    return $show . str_repeat('•', max(3, yn_strlen($u) - 2)) . '@' . $d;
}

function yn_mask_phone(string $phone): string
{
    $p = yn_normalize_phone($phone);
    if ($p === '') {
        return '';
    }
    return substr($p, 0, 4) . str_repeat('•', max(3, strlen($p) - 7)) . substr($p, -3);
}

function yn_password_error(string $password, string $confirm): string
{
    if (strlen($password) < PASSWORD_MIN_LENGTH) {
        return 'Password minimal ' . PASSWORD_MIN_LENGTH . ' karakter.';
    }
    if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) {
        return 'Password harus berisi kombinasi huruf dan angka.';
    }
    if (strlen($password) > 72) {
        return 'Password maksimal 72 karakter.';
    }
    if ($password !== $confirm) {
        return 'Konfirmasi password tidak sama.';
    }
    return '';
}

/* =========================================================
   SIDIK JARI SESI (membatalkan sesi lama setelah ganti password)
   Pasang yn_session_guard($conn) di config/auth.php agar semua halaman
   dashboard ikut memeriksa. Login baru otomatis menyimpan sidik jari.
========================================================= */

function yn_password_fingerprint(string $passwordHash): string
{
    return substr(hash_hmac('sha256', $passwordHash, otp_secret()), 0, 32);
}

function yn_session_guard(mysqli $conn, string $loginUrl = 'login.php'): void
{
    if (empty($_SESSION['user_id'])) {
        return;
    }
    try {
        $uid = (int) $_SESSION['user_id'];
        $stmt = $conn->prepare('SELECT password FROM users WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $stmt->bind_result($hash);
        $found = $stmt->fetch();
        $stmt->close();
    } catch (Throwable $e) {
        return;
    }
    if (!$found) {
        return;
    }
    $fp = yn_password_fingerprint((string) $hash);
    if (empty($_SESSION['pw_fp'])) {
        $_SESSION['pw_fp'] = $fp;
        return;
    }
    if (!hash_equals($_SESSION['pw_fp'], $fp)) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['login_error'] = 'Password akun Anda telah diubah. Silakan login kembali.';
        if (function_exists('appRedirect')) {
            appRedirect('login.php');
        }
        yn_redirect($loginUrl);
    }
}

/* =========================================================
   TABEL OTP
========================================================= */

function otp_ensure_table(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    try {
        $res = $conn->query("SHOW TABLES LIKE 'otp_verifikasi'");
        $exists = $res && $res->num_rows > 0;
    } catch (Throwable $e) {
        $exists = false;
    }
    if (!$exists) {
        try {
            $conn->query("
                CREATE TABLE IF NOT EXISTS otp_verifikasi (
                    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    user_id     INT NULL,
                    tujuan      VARCHAR(30) NOT NULL,
                    channel     VARCHAR(10) NOT NULL,
                    target_hash CHAR(64) NOT NULL,
                    otp_hash    CHAR(64) NOT NULL,
                    attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    expires_at  DATETIME NOT NULL,
                    used_at     DATETIME NULL DEFAULT NULL,
                    ip_address  VARCHAR(45) NULL DEFAULT NULL,
                    created_at  DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_user_tujuan (user_id, tujuan),
                    KEY idx_target (target_hash, created_at),
                    KEY idx_ip (ip_address, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        } catch (Throwable $e) {
            error_log('[OTP] Tabel otp_verifikasi belum ada dan tidak bisa dibuat otomatis: ' . $e->getMessage()
                . ' -> jalankan database/otp_verifikasi.sql lewat phpMyAdmin.');
            throw new RuntimeException('Tabel otp_verifikasi belum tersedia.');
        }
    }
    $done = true;
}

function otp_target_hash(string $target): string
{
    return hash_hmac('sha256', 'target|' . strtolower(trim($target)), otp_secret());
}

function otp_code_hash(int $rowSalt, string $tujuan, string $code): string
{
    return hash_hmac('sha256', 'otp|' . $rowSalt . '|' . $tujuan . '|' . $code, otp_secret());
}

/* Penanda akun hasil registrasi yang belum diverifikasi */
function otp_mark_registration(mysqli $conn, int $userId): void
{
    $stmt = $conn->prepare("
        INSERT INTO otp_verifikasi (user_id, tujuan, channel, target_hash, otp_hash, expires_at, created_at, ip_address)
        VALUES (?, 'register_pending', 'none', ?, ?, ?, ?, ?)
    ");
    $target = otp_target_hash('user:' . $userId);
    $dummy = hash('sha256', random_bytes(32));
    $now = yn_now();
    $ip = yn_client_ip();
    $stmt->bind_param('isssss', $userId, $target, $dummy, $now, $now, $ip);
    $stmt->execute();
    $stmt->close();
}

function otp_registration_pending(mysqli $conn, int $userId): bool
{
    otp_ensure_table($conn);
    $stmt = $conn->prepare("
        SELECT
            SUM(used_at IS NULL)     AS pending,
            SUM(used_at IS NOT NULL) AS done
        FROM otp_verifikasi
        WHERE user_id = ? AND tujuan = 'register_pending'
    ");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->bind_result($pending, $done);
    $stmt->fetch();
    $stmt->close();
    return (int) $pending > 0 && (int) $done === 0;
}

function otp_complete_registration(mysqli $conn, int $userId): void
{
    $now = yn_now();
    $stmt = $conn->prepare("UPDATE otp_verifikasi SET used_at = ? WHERE user_id = ? AND tujuan = 'register_pending' AND used_at IS NULL");
    $stmt->bind_param('si', $now, $userId);
    $stmt->execute();
    $stmt->close();
}

/*
 * Membuat OTP baru. Mengembalikan:
 *   ['ok' => true,  'id' => int, 'code' => '123456', 'expires' => ts]
 *   ['ok' => false, 'error' => '...', 'wait' => detik]
 * $userId boleh null (dipakai lupa password saat akun tidak ditemukan,
 * agar perilaku halaman tetap sama dan tidak membocorkan data).
 */
function otp_issue(mysqli $conn, ?int $userId, string $tujuan, string $channel, string $targetKey): array
{
    otp_ensure_table($conn);
    $target = otp_target_hash($tujuan . '|' . $targetKey);
    $ip = yn_client_ip();

    /* jeda kirim ulang */
    $stmt = $conn->prepare("SELECT created_at FROM otp_verifikasi WHERE target_hash = ? ORDER BY id DESC LIMIT 1");
    $stmt->bind_param('s', $target);
    $stmt->execute();
    $stmt->bind_result($lastCreated);
    if ($stmt->fetch()) {
        $elapsed = time() - strtotime((string) $lastCreated);
        if ($elapsed < OTP_RESEND_COOLDOWN) {
            $stmt->close();
            $wait = OTP_RESEND_COOLDOWN - $elapsed;
            return ['ok' => false, 'wait' => $wait, 'error' => 'Tunggu ' . $wait . ' detik sebelum meminta kode baru.'];
        }
    }
    $stmt->close();

    /* batas per tujuan */
    $since = yn_now(-OTP_SEND_WINDOW);
    $stmt = $conn->prepare("SELECT COUNT(*) FROM otp_verifikasi WHERE target_hash = ? AND created_at >= ?");
    $stmt->bind_param('ss', $target, $since);
    $stmt->execute();
    $stmt->bind_result($countTarget);
    $stmt->fetch();
    $stmt->close();
    if ((int) $countTarget >= OTP_MAX_SEND_TARGET) {
        return ['ok' => false, 'wait' => OTP_SEND_WINDOW, 'error' => 'Batas pengiriman kode tercapai. Coba lagi dalam 30 menit.'];
    }

    /* batas per IP */
    $sinceIp = yn_now(-3600);
    $stmt = $conn->prepare("SELECT COUNT(*) FROM otp_verifikasi WHERE ip_address = ? AND created_at >= ? AND tujuan <> 'register_pending'");
    $stmt->bind_param('ss', $ip, $sinceIp);
    $stmt->execute();
    $stmt->bind_result($countIp);
    $stmt->fetch();
    $stmt->close();
    if ((int) $countIp >= OTP_MAX_SEND_IP) {
        return ['ok' => false, 'wait' => 3600, 'error' => 'Terlalu banyak permintaan kode dari jaringan Anda. Coba lagi nanti.'];
    }

    /* kode lama untuk tujuan yang sama tidak berlaku lagi */
    $now = yn_now();
    if ($userId !== null) {
        $stmt = $conn->prepare("UPDATE otp_verifikasi SET expires_at = ? WHERE user_id = ? AND tujuan = ? AND used_at IS NULL AND expires_at > ?");
        $stmt->bind_param('siss', $now, $userId, $tujuan, $now);
        $stmt->execute();
        $stmt->close();
    }

    $code = str_pad((string) random_int(0, 999999), OTP_LENGTH, '0', STR_PAD_LEFT);
    $expires = time() + OTP_TTL;
    $expiresAt = date('Y-m-d H:i:s', $expires);
    $placeholder = str_repeat('0', 64);

    $stmt = $conn->prepare("
        INSERT INTO otp_verifikasi (user_id, tujuan, channel, target_hash, otp_hash, expires_at, ip_address, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->bind_param('isssssss', $userId, $tujuan, $channel, $target, $placeholder, $expiresAt, $ip, $now);
    $stmt->execute();
    $id = (int) $conn->insert_id;
    $stmt->close();

    $hash = otp_code_hash($id, $tujuan, $code);
    $stmt = $conn->prepare("UPDATE otp_verifikasi SET otp_hash = ? WHERE id = ?");
    $stmt->bind_param('si', $hash, $id);
    $stmt->execute();
    $stmt->close();

    return ['ok' => true, 'id' => $id, 'code' => $code, 'expires' => $expires];
}

/*
 * Verifikasi kode. Status: ok | invalid | expired | locked | used | missing
 * Mengembalikan juga 'user_id' (null untuk permintaan tanpa akun) dan 'left' (sisa percobaan).
 */
function otp_verify(mysqli $conn, int $otpId, string $tujuan, string $code): array
{
    otp_ensure_table($conn);
    $code = preg_replace('/\D/', '', $code);

    $conn->begin_transaction();
    try {
        /* bind_result (bukan get_result) agar jalan juga di hosting tanpa mysqlnd */
        $stmt = $conn->prepare("SELECT id, user_id, otp_hash, attempts, expires_at, used_at FROM otp_verifikasi WHERE id = ? AND tujuan = ? LIMIT 1 FOR UPDATE");
        $stmt->bind_param('is', $otpId, $tujuan);
        $stmt->execute();
        $stmt->bind_result($rId, $rUserId, $rHash, $rAttempts, $rExpires, $rUsed);
        $row = $stmt->fetch()
            ? ['id' => $rId, 'user_id' => $rUserId, 'otp_hash' => $rHash, 'attempts' => $rAttempts, 'expires_at' => $rExpires, 'used_at' => $rUsed]
            : null;
        $stmt->close();

        if (!$row) {
            $conn->commit();
            return ['status' => 'missing', 'left' => 0, 'user_id' => null];
        }
        if ($row['used_at'] !== null) {
            $conn->commit();
            return ['status' => 'used', 'left' => 0, 'user_id' => null];
        }
        if ((int) $row['attempts'] >= OTP_MAX_ATTEMPTS) {
            $conn->commit();
            return ['status' => 'locked', 'left' => 0, 'user_id' => null];
        }
        if (strtotime((string) $row['expires_at']) < time()) {
            $conn->commit();
            return ['status' => 'expired', 'left' => 0, 'user_id' => null];
        }

        $valid = strlen($code) === OTP_LENGTH
            && hash_equals((string) $row['otp_hash'], otp_code_hash((int) $row['id'], $tujuan, $code))
            && $row['user_id'] !== null;

        if (!$valid) {
            $stmt = $conn->prepare("UPDATE otp_verifikasi SET attempts = attempts + 1 WHERE id = ?");
            $stmt->bind_param('i', $otpId);
            $stmt->execute();
            $stmt->close();
            $conn->commit();
            $left = OTP_MAX_ATTEMPTS - ((int) $row['attempts'] + 1);
            return ['status' => $left > 0 ? 'invalid' : 'locked', 'left' => max(0, $left), 'user_id' => null];
        }

        $now = yn_now();
        $stmt = $conn->prepare("UPDATE otp_verifikasi SET used_at = ? WHERE id = ? AND used_at IS NULL");
        $stmt->bind_param('si', $now, $otpId);
        $stmt->execute();
        $changed = $stmt->affected_rows;
        $stmt->close();
        $conn->commit();

        return $changed === 1
            ? ['status' => 'ok', 'left' => 0, 'user_id' => (int) $row['user_id']]
            : ['status' => 'used', 'left' => 0, 'user_id' => null];
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

function otp_status_message(array $r): string
{
    switch ($r['status']) {
        case 'invalid':
            return 'Kode OTP salah. Sisa percobaan: ' . (int) $r['left'] . '.';
        case 'expired':
            return 'Kode OTP sudah kedaluwarsa. Silakan kirim ulang kode.';
        case 'locked':
            return 'Terlalu banyak percobaan salah. Silakan minta kode OTP baru.';
        case 'used':
            return 'Kode OTP sudah digunakan. Silakan minta kode baru.';
        default:
            return 'Kode OTP tidak ditemukan. Silakan kirim kode terlebih dahulu.';
    }
}

/* =========================================================
   KANAL PENGIRIMAN
========================================================= */

function otp_channels(): array
{
    $cfg = otp_config();
    $dev = !empty($cfg['dev_log_file']);
    $wa = $cfg['whatsapp'];
    return [
        'email'    => $dev || otp_smtp_ready() || (!empty($cfg['use_php_mail']) && yn_fn('mail')),
        'whatsapp' => $dev || otp_whatsapp_ready(),
        'sms'      => $dev || !empty($cfg['sms']['url']),
    ];
}

function otp_whatsapp_ready(): bool
{
    $wa = otp_config()['whatsapp'];
    $httpOk = (yn_fn('curl_init') && yn_fn('curl_exec')) || ini_get('allow_url_fopen');
    return $httpOk && (
        ($wa['provider'] === 'fonnte' && $wa['fonnte_token'] !== '')
        || ($wa['provider'] === 'meta' && !empty($wa['meta_token']) && !empty($wa['meta_phone_number_id']))
        || ($wa['provider'] === 'generic' && !empty($wa['generic']['url']))
    );
}

/*
 * Apakah registrasi WAJIB verifikasi OTP?
 * TRUE hanya jika 'otp_wajib' aktif DAN minimal satu kanal (email / WhatsApp)
 * sudah dikonfigurasi. Jika belum ada kanal yang siap, registrasi tidak
 * tersangkut: akun langsung aktif.
 */
function otp_required(): bool
{
    $cfg = otp_config();
    if (empty($cfg['otp_wajib'])) {
        return false;
    }
    $ch = otp_channels();
    return !empty($ch['email']) || !empty($ch['whatsapp']);
}

function otp_channel_label(string $channel): string
{
    return ['email' => 'Email', 'whatsapp' => 'WhatsApp', 'sms' => 'SMS'][$channel] ?? $channel;
}

function otp_message_text(string $code, string $tujuan): string
{
    $aksi = $tujuan === 'reset_password' ? 'mengatur ulang password' : 'verifikasi akun';
    return "Kode OTP YESNET untuk {$aksi}: {$code}\n"
        . "Berlaku " . (OTP_TTL / 60) . " menit. JANGAN berikan kode ini kepada siapa pun, termasuk petugas YESNET.";
}

/* Kirim OTP. Tidak pernah menulis kode ke error_log. */
function otp_send(string $channel, string $to, string $nama, string $code, string $tujuan): bool
{
    $cfg = otp_config();
    otp_last_error('');

    if (!empty($cfg['dev_log_file'])) {
        @file_put_contents(
            (string) $cfg['dev_log_file'],
            '[' . date('c') . "] {$channel} {$to} {$tujuan}: {$code}\n",
            FILE_APPEND | LOCK_EX
        );
        if ($channel === 'email' && !otp_smtp_ready()) {
            return true;
        }
        if ($channel !== 'email' && !otp_channels_real($channel)) {
            return true;
        }
    }

    try {
        if ($channel === 'email') {
            return otp_send_email($to, $nama, $code, $tujuan);
        }
        if ($channel === 'whatsapp') {
            return otp_send_whatsapp(yn_phone_intl($to), $code, $tujuan);
        }
        if ($channel === 'sms') {
            return otp_send_generic($cfg['sms'], yn_phone_intl($to), otp_message_text($code, $tujuan));
        }
    } catch (Throwable $e) {
        otp_last_error('Gagal kirim via ' . $channel . ': ' . $e->getMessage());
    }
    return false;
}

function otp_channels_real(string $channel): bool
{
    $cfg = otp_config();
    if ($channel === 'sms') {
        return !empty($cfg['sms']['url']);
    }
    return otp_whatsapp_ready();
}

function otp_send_email(string $to, string $nama, string $code, string $tujuan): bool
{
    $cfg = otp_config();
    $to = trim(str_replace(["\r", "\n"], '', $to));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        otp_last_error('Alamat email tujuan tidak valid.');
        return false;
    }
    $smtp = $cfg['smtp'];
    $judul = $tujuan === 'reset_password' ? 'Kode Reset Password YESNET' : 'Kode Verifikasi Akun YESNET';
    $sapaan = $nama !== '' ? $nama : 'Pelanggan YESNET';
    $text = "Halo {$sapaan},\r\n\r\n" . str_replace("\n", "\r\n", otp_message_text($code, $tujuan))
        . "\r\n\r\nJika Anda tidak merasa meminta kode ini, abaikan email ini.\r\n\r\nSalam,\r\nTim YESNET";
    $digits = implode('', array_map(static function ($d) {
        return '<span style="display:inline-block;width:42px;height:52px;line-height:52px;margin:0 3px;border-radius:10px;background:#eaf3ff;color:#103c70;font:800 26px Arial,sans-serif;text-align:center">' . $d . '</span>';
    }, str_split($code)));
    $html = '<!doctype html><html><body style="margin:0;background:#f3f7fc;font-family:Arial,sans-serif;color:#172b46">'
        . '<table width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:30px 12px">'
        . '<table width="100%" style="max-width:480px;background:#fff;border-radius:18px;overflow:hidden" cellpadding="0" cellspacing="0">'
        . '<tr><td style="background:linear-gradient(145deg,#123c70,#1555a0);padding:22px 28px;color:#fff;font:800 20px Arial,sans-serif">YESNET</td></tr>'
        . '<tr><td style="padding:28px">'
        . '<p style="margin:0 0 10px;font-size:15px">Halo <b>' . e($sapaan) . '</b>,</p>'
        . '<p style="margin:0 0 20px;font-size:14px;color:#516176">' . e($judul) . ' Anda:</p>'
        . '<div style="text-align:center;margin:0 0 20px">' . $digits . '</div>'
        . '<p style="margin:0 0 8px;font-size:13px;color:#516176">Kode berlaku <b>' . (OTP_TTL / 60) . ' menit</b> dan hanya bisa digunakan satu kali.</p>'
        . '<p style="margin:0;font-size:13px;color:#b42318"><b>Jangan berikan kode ini kepada siapa pun</b>, termasuk petugas YESNET.</p>'
        . '</td></tr><tr><td style="padding:16px 28px;background:#f8fafc;font-size:11px;color:#8492a6">Jika Anda tidak meminta kode ini, abaikan email ini.</td></tr>'
        . '</table></td></tr></table></body></html>';

    if (otp_smtp_ready()) {
        return yn_smtp_send($smtp, $to, $judul, $text, $html);
    }
    if (!empty($cfg['use_php_mail'])) {
        return yn_php_mail($smtp, $to, $judul, $text, $html);
    }
    otp_last_error('SMTP belum dikonfigurasi. Isi alamat Gmail & App Password di config/otp_config.php.');
    return false;
}

/* Cadangan: fungsi mail() bawaan PHP/hosting (cPanel dsb.) jika SMTP belum diisi. */
function yn_php_mail(array $smtp, string $to, string $subject, string $text, string $html): bool
{
    $host = preg_replace('/^www\./', '', (string) ($_SERVER['SERVER_NAME'] ?? 'localhost'));
    $from = !empty($smtp['from_email']) ? (string) $smtp['from_email'] : 'no-reply@' . $host;
    $boundary = 'yn_' . bin2hex(random_bytes(12));
    $headers = 'From: =?UTF-8?B?' . base64_encode((string) ($smtp['from_name'] ?? 'YESNET')) . '?= <' . $from . ">\r\n"
        . "MIME-Version: 1.0\r\n"
        . 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
    $body = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($text))
        . "--{$boundary}\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($html))
        . "--{$boundary}--\r\n";
    if (!yn_fn('mail')) {
        otp_last_error('Fungsi mail() dinonaktifkan hosting. Isi konfigurasi SMTP di config/otp_config.php.');
        return false;
    }
    $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers, '-f' . $from);
    if (!$ok) {
        otp_last_error('mail() gagal. Isi konfigurasi SMTP di config/otp_config.php.');
    }
    return $ok;
}

/*
 * Klien SMTP ringan (STARTTLS / SSL, AUTH LOGIN). Tanpa library tambahan.
 * $log (opsional) diisi transkrip percakapan SMTP untuk halaman tes;
 * password & isi pesan tidak pernah dicatat.
 */
function yn_smtp_send(array $smtp, string $to, string $subject, string $text, string $html, ?array &$log = null): bool
{
    $log = [];
    $host = trim((string) ($smtp['host'] ?? ''));
    $port = (int) ($smtp['port'] ?? 587);
    $enc = strtolower((string) ($smtp['encryption'] ?? 'tls'));
    $timeout = (int) ($smtp['timeout'] ?? 15) ?: 15;
    $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $from = (string) (($smtp['from_email'] ?? '') ?: ($smtp['username'] ?? ''));
    $to = trim(str_replace(["\r", "\n"], '', $to));

    if (!yn_fn('stream_socket_client')) {
        otp_last_error('stream_socket_client() dinonaktifkan hosting; SMTP tidak dapat dipakai.');
        return false;
    }
    if ($enc !== 'none' && !extension_loaded('openssl')) {
        otp_last_error('Ekstensi openssl belum aktif. Aktifkan "extension=openssl" di php.ini lalu restart Apache.');
        return false;
    }

    $ssl = ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host];
    if (($ca = yn_ca_file()) !== '') {
        $ssl['cafile'] = $ca;
    }
    $ctx = stream_context_create(['ssl' => $ssl]);

    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        $hint = stripos($errstr, 'certificate') !== false || stripos($errstr, 'SSL') !== false
            ? ' -> Sertifikat CA tidak ditemukan. Isi openssl.cafile di php.ini atau \'ca_file\' di otp_config.php.'
            : ' -> Port ' . $port . ' mungkin diblokir. Coba port 465 (ssl) atau 587 (tls).';
        otp_last_error("SMTP tidak bisa terhubung ke {$remote}: {$errstr} ({$errno})" . $hint);
        $log[] = '!! ' . otp_last_error();
        return false;
    }
    stream_set_timeout($fp, $timeout);

    $read = static function () use ($fp, &$log): array {
        $data = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $data .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        $log[] = 'S: ' . rtrim($data);
        return [(int) substr($data, 0, 3), trim($data)];
    };
    $cmd = static function (string $c, array $okCodes, string $shown = '') use ($fp, $read, &$log): bool {
        fwrite($fp, $c . "\r\n");
        $shown = $shown !== '' ? $shown : substr($c, 0, 60);
        $log[] = 'C: ' . $shown;
        [$code, $resp] = $read();
        if (!in_array($code, $okCodes, true)) {
            $hint = '';
            if ($code === 535 || $code === 534) {
                $hint = ' -> Username/App Password salah. Gmail wajib memakai App Password 16 huruf (Verifikasi 2 Langkah harus aktif), bukan password Gmail biasa.';
            } elseif ($code === 530) {
                $hint = ' -> Server meminta koneksi aman. Gunakan port 587 + tls atau 465 + ssl.';
            } elseif ($code === 0) {
                $hint = ' -> Server tidak merespons (timeout).';
            }
            otp_last_error('SMTP ' . $shown . ' ditolak: ' . ($resp !== '' ? $resp : 'tanpa respons') . $hint);
            $log[] = '!! ' . otp_last_error();
            return false;
        }
        return true;
    };

    [$code, $greet] = $read();
    if ($code !== 220) {
        otp_last_error('SMTP sapaan server tidak valid: ' . ($greet ?: 'tanpa respons'));
        $log[] = '!! ' . otp_last_error();
        @fclose($fp);
        return false;
    }

    $ehloHost = preg_replace('/[^a-z0-9.\-]/i', '', (string) ($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost';
    $ok = $cmd('EHLO ' . $ehloHost, [250]);

    if ($ok && $enc === 'tls') {
        $ok = $cmd('STARTTLS', [220]);
        if ($ok) {
            $method = STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                    $method |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
                }
            }
            if (!yn_fn('stream_socket_enable_crypto') || !@stream_socket_enable_crypto($fp, true, $method)) {
                otp_last_error('SMTP gagal memulai TLS -> periksa sertifikat CA (openssl.cafile) atau coba port 465 + ssl.');
                $log[] = '!! ' . otp_last_error();
                $ok = false;
            } else {
                $ok = $cmd('EHLO ' . $ehloHost, [250]);
            }
        }
    }
    if ($ok && !empty($smtp['username'])) {
        $ok = $cmd('AUTH LOGIN', [334])
            && $cmd(base64_encode((string) $smtp['username']), [334], '[username]')
            && $cmd(base64_encode((string) $smtp['password']), [235], '[password]');
    }

    $ok = $ok && $cmd('MAIL FROM:<' . $from . '>', [250]) && $cmd('RCPT TO:<' . $to . '>', [250, 251]) && $cmd('DATA', [354]);

    if ($ok) {
        $boundary = 'yn_' . bin2hex(random_bytes(12));
        $fromName = '=?UTF-8?B?' . base64_encode((string) ($smtp['from_name'] ?? 'YESNET')) . '?=';
        $domain = substr(strrchr($from, '@') ?: '@yesnet.local', 1);
        $headers = [
            'Date: ' . date('r'),
            'From: ' . $fromName . ' <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            'X-Mailer: YESNET-OTP',
            'Auto-Submitted: auto-generated',
        ];
        $body = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text))
            . "--{$boundary}\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html))
            . "--{$boundary}--\r\n";
        $message = preg_replace('/^\./m', '..', implode("\r\n", $headers) . "\r\n\r\n" . $body);
        $ok = $cmd($message . "\r\n.", [250], '[isi pesan ' . strlen($message) . ' byte]');
    }

    @fwrite($fp, "QUIT\r\n");
    @fclose($fp);
    return $ok;
}

function otp_send_whatsapp(string $phone62, string $code, string $tujuan): bool
{
    $wa = otp_config()['whatsapp'];
    if ($phone62 === '') {
        otp_last_error('Nomor WhatsApp tujuan tidak valid (harus nomor Indonesia 08xxxxxxxxxx).');
        return false;
    }
    $provider = $wa['provider'] ?? '';

    if ($provider === 'fonnte') {
        [$status, $body] = yn_http('POST', 'https://api.fonnte.com/send', [
            'target' => $phone62,
            'message' => otp_message_text($code, $tujuan),
            'countryCode' => '62',
        ], ['Authorization: ' . $wa['fonnte_token']]);
        $json = json_decode((string) $body, true);
        if ($status === 200 && !empty($json['status'])) {
            return true;
        }
        $reason = is_array($json) ? (string) ($json['reason'] ?? $json['detail'] ?? '') : '';
        $hint = '';
        if ($status === 0) {
            $hint = ' -> Server tidak bisa menghubungi api.fonnte.com (cek internet / sertifikat CA / curl).';
        } elseif (stripos($reason, 'token') !== false) {
            $hint = ' -> Token Fonnte salah. Salin ulang TOKEN device dari dashboard fonnte.com.';
        } elseif (stripos($reason, 'disconnect') !== false) {
            $hint = ' -> Device WhatsApp di Fonnte terputus. Buka dashboard Fonnte lalu scan ulang QR.';
        } elseif (stripos($reason, 'quota') !== false || stripos($reason, 'limit') !== false) {
            $hint = ' -> Kuota/paket Fonnte habis.';
        }
        otp_last_error('Fonnte gagal: HTTP ' . $status . ' ' . substr(preg_replace('/\d{6}/', '******', $reason !== '' ? $reason : (string) $body), 0, 200) . $hint);
        return false;
    }

    if ($provider === 'meta') {
        $components = [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $code]]]];
        if (!empty($wa['meta_copy_button'])) {
            $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $code]]];
        }
        $url = 'https://graph.facebook.com/' . ($wa['meta_api_version'] ?? 'v19.0') . '/' . rawurlencode((string) $wa['meta_phone_number_id']) . '/messages';
        [$status, $body] = yn_http('POST_JSON', $url, [
            'messaging_product' => 'whatsapp',
            'to' => $phone62,
            'type' => 'template',
            'template' => [
                'name' => $wa['meta_template'] ?? 'yesnet_otp',
                'language' => ['code' => $wa['meta_language'] ?? 'id'],
                'components' => $components,
            ],
        ], ['Authorization: Bearer ' . $wa['meta_token']]);
        if ($status >= 200 && $status < 300) {
            return true;
        }
        otp_last_error('WhatsApp Cloud API gagal: HTTP ' . $status . ' ' . substr(preg_replace('/\d{6}/', '******', (string) $body), 0, 300));
        return false;
    }

    if ($provider === 'generic') {
        return otp_send_generic((array) $wa['generic'], $phone62, otp_message_text($code, $tujuan));
    }
    return false;
}

function otp_send_generic(array $gw, string $phone62, string $message): bool
{
    if (empty($gw['url']) || $phone62 === '') {
        return false;
    }
    $phone0 = '0' . substr($phone62, 2);
    $params = [];
    foreach ((array) ($gw['params'] ?? []) as $k => $v) {
        $params[$k] = str_replace(['{phone}', '{phone0}', '{message}'], [$phone62, $phone0, $message], (string) $v);
    }
    [$status, $body] = yn_http(strtoupper((string) ($gw['method'] ?? 'POST')), (string) $gw['url'], $params, (array) ($gw['headers'] ?? []));
    $ok = $status >= 200 && $status < 300;
    if ($ok && !empty($gw['success_contains'])) {
        $ok = strpos((string) $body, (string) $gw['success_contains']) !== false;
    }
    if (!$ok) {
        otp_last_error('Gateway gagal: HTTP ' . $status . ' ' . substr(preg_replace('/\d{6}/', '******', (string) $body), 0, 200));
    }
    return $ok;
}

/* HTTP sederhana: curl jika ada, fallback stream. Mengembalikan [status, body]. */
function yn_http(string $method, string $url, array $data, array $headers = []): array
{
    if ($method === 'GET') {
        $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($data);
        $payload = null;
    } elseif ($method === 'POST_JSON') {
        $payload = json_encode($data);
        $headers[] = 'Content-Type: application/json';
    } else {
        $payload = http_build_query($data);
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }

    if (yn_fn('curl_init') && yn_fn('curl_exec')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($method === 'GET') {
            $opts[CURLOPT_HTTPGET] = true;
        } else {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = (string) $payload;
        }
        if (($ca = yn_ca_file()) !== '') {
            $opts[CURLOPT_CAINFO] = $ca;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($body === false) {
            $err = curl_error($ch);
            otp_last_error('HTTP error ke ' . parse_url($url, PHP_URL_HOST) . ': ' . $err
                . (stripos($err, 'certificate') !== false || stripos($err, 'SSL') !== false
                    ? ' -> Isi curl.cainfo di php.ini atau \'ca_file\' di otp_config.php.' : ''));
        }
        curl_close($ch);
        return [$status, (string) $body];
    }

    if (!ini_get('allow_url_fopen')) {
        otp_last_error('curl & allow_url_fopen tidak tersedia di hosting.');
        return [0, ''];
    }
    $sslOpt = ['verify_peer' => true, 'verify_peer_name' => true];
    if (($ca = yn_ca_file()) !== '') {
        $sslOpt['cafile'] = $ca;
    }
    $ctx = stream_context_create([
        'http' => [
            'method' => $method === 'GET' ? 'GET' : 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $payload ?? '',
            'timeout' => 20,
            'ignore_errors' => true,
        ],
        'ssl' => $sslOpt,
    ]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, (string) $body];
}