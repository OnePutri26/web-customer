<?php
/*
 * YESNET - Lupa Password
 * ---------------------------------------------------------------
 * Alur aman TANPA tabel/kolom database baru:
 *  1. Pengguna memasukkan email / username akun yang sudah terdaftar.
 *  2. Jika akun aktif & punya email, sistem mengirim TAUTAN RESET ke email
 *     yang tersimpan di database (bukan ke email yang diketik pengguna).
 *  3. Tautan berisi token bertanda tangan HMAC-SHA256 yang:
 *       - kedaluwarsa dalam 30 menit,
 *       - terikat ke hash password saat ini, sehingga OTOMATIS tidak berlaku
 *         lagi setelah password diganti (sekali pakai).
 *  4. Pesan yang ditampilkan selalu sama, sehingga orang lain tidak bisa
 *     mengecek apakah sebuah email terdaftar.
 * Satu-satunya data yang diubah: kolom `password` milik akun itu sendiri
 * (disimpan dengan password_hash, sama seperti sistem login yang sudah ada).
 */

session_start();

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require_once __DIR__ . "/config/database.php";
require_once __DIR__ . "/config/auth.php";

date_default_timezone_set("Asia/Jakarta");

const RESET_TTL_SECONDS   = 1800; // 30 menit
const RESET_REQUEST_GAP   = 60;   // jeda minimal antar permintaan (detik)
const RESET_MIN_PASSWORD  = 8;
const YESNET_WA_NUMBER    = '6285604145030';

/* =========================================================
   HELPER
========================================================= */

if (!function_exists('e')) {
    function e($value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

function b64url_encode(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function b64url_decode(string $s): string
{
    $d = base64_decode(strtr($s, '-_', '+/'), true);
    return $d === false ? '' : $d;
}

/*
 * Kunci rahasia untuk menandatangani token.
 * Prioritas: konstanta APP_KEY (jika sudah ada di config), lalu file config/reset_secret.php
 * yang dibuat otomatis sekali. File .php dipakai agar isinya tidak terbaca lewat browser.
 */
function resetSecret(): string
{
    if (defined('APP_KEY') && strlen((string) APP_KEY) >= 16) {
        return (string) APP_KEY;
    }
    $file = __DIR__ . '/config/reset_secret.php';
    if (is_file($file)) {
        $key = include $file;
        if (is_string($key) && strlen($key) >= 32) {
            return $key;
        }
    }
    $key = bin2hex(random_bytes(32));
    $ok = @file_put_contents($file, "<?php\n/* Dibuat otomatis oleh lupa_password.php. Jangan dibagikan. */\nreturn '" . $key . "';\n", LOCK_EX);
    if ($ok === false) {
        return '';
    }
    @chmod($file, 0600);
    return $key;
}

function makeResetToken(int $userId, string $passwordHash, string $secret): string
{
    $payload = $userId . '.' . (time() + RESET_TTL_SECONDS);
    $sig = hash_hmac('sha256', $payload . '|' . $passwordHash, $secret);
    return b64url_encode($payload) . '.' . $sig;
}

/* Mengembalikan data user jika token valid, atau null. */
function verifyResetToken(mysqli $conn, string $token, string $secret): ?array
{
    if ($secret === '' || !preg_match('/^[A-Za-z0-9_-]+\.[a-f0-9]{64}$/', $token)) {
        return null;
    }
    [$p, $sig] = explode('.', $token, 2);
    $payload = b64url_decode($p);
    if (!preg_match('/^(\d+)\.(\d+)$/', $payload, $m)) {
        return null;
    }
    $userId = (int) $m[1];
    $exp = (int) $m[2];
    if ($exp < time()) {
        return null;
    }
    $stmt = $conn->prepare("SELECT id, username, nama, email, password, status FROM users WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$user) {
        return null;
    }
    $expected = hash_hmac('sha256', $payload . '|' . $user['password'], $secret);
    if (!hash_equals($expected, $sig)) {
        return null;
    }
    $status = strtolower(trim((string) ($user['status'] ?? '')));
    if (!in_array($status, ['active', 'aktif', '1'], true)) {
        return null;
    }
    return $user;
}

/*
 * Alamat dasar website untuk tautan di email.
 * Disarankan mendefinisikan APP_URL di config (mis. 'https://yesnet.net.id') agar tautan
 * tidak bergantung pada header Host dari browser.
 */
function baseUrl(): string
{
    if (defined('APP_URL') && APP_URL) {
        return rtrim((string) APP_URL, '/');
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
    $host = (string) ($_SERVER['SERVER_NAME'] ?? 'localhost');
    $port = (int) ($_SERVER['SERVER_PORT'] ?? 80);
    $portPart = ($https && $port !== 443) || (!$https && $port !== 80) ? ':' . $port : '';
    $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $portPart . $dir;
}

/*
 * Kirim email reset. Jika server Anda memakai mailer sendiri (PHPMailer/SMTP),
 * ganti isi fungsi ini; parameter dan nilai kembaliannya (true/false) tetap sama.
 */
function sendResetEmail(string $to, string $nama, string $link): bool
{
    $fromHost = preg_replace('/^www\./', '', (string) ($_SERVER['SERVER_NAME'] ?? 'yesnet.net.id'));
    $from = defined('MAIL_FROM') ? (string) MAIL_FROM : 'no-reply@' . $fromHost;
    $subject = '=?UTF-8?B?' . base64_encode('Reset Password Akun YESNET') . '?=';
    $menit = (int) (RESET_TTL_SECONDS / 60);
    $body = "Halo " . ($nama !== '' ? $nama : 'Pelanggan YESNET') . ",\r\n\r\n"
        . "Kami menerima permintaan untuk mengatur ulang password akun YESNET Anda.\r\n"
        . "Klik tautan berikut untuk membuat password baru (berlaku {$menit} menit, sekali pakai):\r\n\r\n"
        . $link . "\r\n\r\n"
        . "Jika Anda tidak meminta reset password, abaikan email ini. Password Anda tidak akan berubah.\r\n\r\n"
        . "Salam,\r\nTim YESNET";
    $headers = "From: YESNET <{$from}>\r\n"
        . "MIME-Version: 1.0\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: 8bit\r\n";
    return @mail($to, $subject, $body, $headers);
}

/* =========================================================
   STATE
========================================================= */

if (empty($_SESSION['csrf_reset'])) {
    $_SESSION['csrf_reset'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_reset'];

$secret = resetSecret();
$token  = trim((string) ($_POST['token'] ?? $_GET['token'] ?? ''));
$mode   = $token !== '' ? 'reset' : 'request';

$error = '';
$info  = '';
$identityInput = '';
$resetUser = null;
$waHelp = 'https://wa.me/' . YESNET_WA_NUMBER . '?text=' . rawurlencode('Halo YESNET, saya lupa password akun pelanggan saya. Mohon bantuan reset.');

if ($secret === '') {
    $error = 'Fitur reset password belum dapat digunakan (kunci keamanan tidak dapat dibuat). Silakan hubungi admin YESNET.';
}

/* Sudah login? Langsung ke dashboard. */
if (isset($_SESSION['user_id'], $_SESSION['role'])) {
    redirectRoleDashboard($conn, (string) $_SESSION['role'], (int) $_SESSION['user_id']);
}

/* =========================================================
   MODE 1: MINTA TAUTAN RESET
========================================================= */

if ($mode === 'request' && $_SERVER['REQUEST_METHOD'] === 'POST' && $secret !== '') {

    $identityInput = trim((string) ($_POST['identitas'] ?? ''));
    $lastRequest = (int) ($_SESSION['reset_last_request'] ?? 0);

    if (!hash_equals($csrfToken, (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Sesi halaman sudah kedaluwarsa. Silakan coba lagi.';
    } elseif ($identityInput === '') {
        $error = 'Email atau username wajib diisi.';
    } elseif ($lastRequest > 0 && time() - $lastRequest < RESET_REQUEST_GAP) {
        $error = 'Mohon tunggu ' . (RESET_REQUEST_GAP - (time() - $lastRequest)) . ' detik sebelum meminta tautan lagi.';
    } else {
        $_SESSION['reset_last_request'] = time();

        $stmt = $conn->prepare("
            SELECT id, username, nama, email, password, status
            FROM users
            WHERE email = ? OR username = ?
            LIMIT 1
        ");
        $stmt->bind_param("ss", $identityInput, $identityInput);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $mailOk = true;
        if ($user) {
            $status = strtolower(trim((string) ($user['status'] ?? '')));
            $email = trim((string) ($user['email'] ?? ''));
            if (in_array($status, ['active', 'aktif', '1'], true) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $link = baseUrl() . '/lupa_password.php?token=' . rawurlencode(makeResetToken((int) $user['id'], (string) $user['password'], $secret));
                $mailOk = sendResetEmail($email, (string) ($user['nama'] ?? ''), $link);
                if (!$mailOk) {
                    error_log('YESNET reset password: gagal mengirim email ke user id ' . (int) $user['id']);
                }
            }
        }

        /* Pesan sama untuk semua kasus (mencegah pengecekan akun terdaftar). */
        $info = 'Jika data tersebut terdaftar pada akun aktif, tautan reset password telah dikirim ke email akun tersebut. '
            . 'Tautan berlaku ' . (int) (RESET_TTL_SECONDS / 60) . ' menit. Periksa juga folder Spam.';
        if (!$mailOk) {
            $info .= ' Jika email tidak kunjung masuk, hubungi admin YESNET melalui WhatsApp.';
        }
        $identityInput = '';
    }
}

/* =========================================================
   MODE 2: BUAT PASSWORD BARU
========================================================= */

if ($mode === 'reset' && $secret !== '') {

    $resetUser = verifyResetToken($conn, $token, $secret);

    if (!$resetUser) {
        $error = 'Tautan reset tidak valid, sudah dipakai, atau sudah kedaluwarsa. Silakan minta tautan baru.';
        $mode = 'request';
        $token = '';
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {

        $new  = (string) ($_POST['password_baru'] ?? '');
        $conf = (string) ($_POST['password_konfirmasi'] ?? '');

        if (!hash_equals($csrfToken, (string) ($_POST['csrf_token'] ?? ''))) {
            $error = 'Sesi halaman sudah kedaluwarsa. Silakan coba lagi.';
        } elseif (mb_strlen($new) < RESET_MIN_PASSWORD) {
            $error = 'Password baru minimal ' . RESET_MIN_PASSWORD . ' karakter.';
        } elseif (!preg_match('/[A-Za-z]/', $new) || !preg_match('/\d/', $new)) {
            $error = 'Password baru harus berisi kombinasi huruf dan angka.';
        } elseif ($new !== $conf) {
            $error = 'Konfirmasi password tidak sama.';
        } elseif (password_verify($new, (string) $resetUser['password'])) {
            $error = 'Password baru tidak boleh sama dengan password lama.';
        } else {
            $hash = password_hash($new, PASSWORD_DEFAULT);
            $uid = (int) $resetUser['id'];
            $stmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ? LIMIT 1");
            $stmt->bind_param("si", $hash, $uid);
            $stmt->execute();
            $stmt->close();

            unset($_SESSION['csrf_reset'], $_SESSION['reset_last_request']);
            session_regenerate_id(true);

            $_SESSION['login_success'] = 'Password berhasil diperbarui. Silakan login dengan password baru Anda.';
            header('Location: login.php');
            exit;
        }
    }
}


?>
<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#071a36">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">

    <title><?= $mode === 'reset' ? 'Buat Password Baru' : 'Lupa Password' ?> | YESNET</title>

    <link rel="icon" type="image/png" href="logo-yesnet.png">

    <!-- Bootstrap -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- Google Font -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">

    <style>

        /* =====================================================
           RESET
        ===================================================== */

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        :root {
            --primary: #1555a0;
            --primary-dark: #103c70;
            --primary-light: #eaf3ff;
            --text-dark: #14243a;
            --text-muted: #718096;
        }

        body {
            min-height: 100vh;
            overflow-x: hidden;

            font-family: 'Inter', sans-serif;

            background: #f3f7fc;
            color: var(--text-dark);
        }

        /* =====================================================
           BACKGROUND ANIMATION
        ===================================================== */

        .page-background {
            position: fixed;
            inset: 0;
            z-index: -2;

            overflow: hidden;

            background:
                radial-gradient(
                    circle at 10% 10%,
                    rgba(37, 99, 235, .12),
                    transparent 30%
                ),
                radial-gradient(
                    circle at 90% 90%,
                    rgba(15, 72, 135, .12),
                    transparent 35%
                ),
                linear-gradient(
                    135deg,
                    #f8fbff,
                    #edf4fc
                );
        }

        .background-circle {
            position: absolute;

            border-radius: 50%;

            filter: blur(2px);

            opacity: .45;

            animation: floatCircle 12s ease-in-out infinite;
        }

        .circle-1 {
            width: 330px;
            height: 330px;

            top: -100px;
            left: -90px;

            background: rgba(37, 99, 235, .12);
        }

        .circle-2 {
            width: 430px;
            height: 430px;

            right: -150px;
            bottom: -180px;

            background: rgba(18, 65, 125, .12);

            animation-delay: -5s;
        }

        .circle-3 {
            width: 120px;
            height: 120px;

            top: 65%;
            left: 12%;

            background: rgba(59, 130, 246, .10);

            animation-delay: -3s;
        }

        @keyframes floatCircle {
            0%, 100% {
                transform: translate(0, 0) scale(1);
            }

            50% {
                transform: translate(25px, -30px) scale(1.08);
            }
        }

        /* =====================================================
           BACK BUTTON
        ===================================================== */

        .back-button {
            position: fixed;
            top: 25px;
            left: 30px;
            z-index: 100;

            display: inline-flex;
            align-items: center;
            gap: 9px;

            padding: 11px 19px;

            border: 1px solid rgba(21, 85, 160, .15);
            border-radius: 50px;

            background: rgba(255, 255, 255, .85);

            color: #174779;

            font-size: 13px;
            font-weight: 700;

            text-decoration: none;

            box-shadow: 0 5px 20px rgba(15, 45, 80, .06);

            backdrop-filter: blur(12px);

            transition: all .3s ease;

            animation: slideDown .7s ease both;
        }

        .back-button i {
            font-size: 16px;
            transition: transform .3s ease;
        }

        .back-button:hover {
            background: #1555a0;
            color: #fff;

            border-color: #1555a0;

            transform: translateY(-3px);

            box-shadow: 0 10px 25px rgba(21, 85, 160, .22);
        }

        .back-button:hover i {
            transform: translateX(-4px);
        }

        /* =====================================================
           LOGIN WRAPPER
        ===================================================== */

        .login-wrapper {
            min-height: 100vh;

            display: flex;
            align-items: center;
            justify-content: center;

            padding: 85px 25px 40px;
        }

        .login-container {
            width: 100%;
            max-width: 1080px;

            min-height: 620px;

            display: grid;
            grid-template-columns: 1fr 1fr;

            background: #fff;

            border-radius: 28px;

            overflow: hidden;

            box-shadow:
                0 30px 80px rgba(15, 40, 75, .12),
                0 5px 20px rgba(15, 40, 75, .04);

            animation: cardAppear .85s cubic-bezier(.2,.8,.2,1) both;
        }

        @keyframes cardAppear {
            from {
                opacity: 0;
                transform: translateY(35px) scale(.97);
            }

            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        @keyframes slideDown {
            from {
                opacity: 0;
                transform: translateY(-15px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        /* =====================================================
           LEFT PANEL
        ===================================================== */

        .login-info {
            position: relative;

            display: flex;
            flex-direction: column;
            justify-content: center;

            padding: 65px 55px;

            overflow: hidden;

            background:
                radial-gradient(
                    circle at 90% 10%,
                    rgba(255,255,255,.13),
                    transparent 30%
                ),
                linear-gradient(
                    145deg,
                    #123c70,
                    #1555a0 55%,
                    #1c6bb8
                );

            color: #fff;
        }

        .login-info::before {
            content: "";

            position: absolute;

            width: 320px;
            height: 320px;

            right: -130px;
            top: -130px;

            border: 1px solid rgba(255,255,255,.12);
            border-radius: 50%;

            animation: rotateCircle 25s linear infinite;
        }

        .login-info::after {
            content: "";

            position: absolute;

            width: 220px;
            height: 220px;

            right: -70px;
            top: -70px;

            border: 1px solid rgba(255,255,255,.10);
            border-radius: 50%;

            animation: rotateCircle 20s linear infinite reverse;
        }

        @keyframes rotateCircle {
            from {
                transform: rotate(0deg);
            }

            to {
                transform: rotate(360deg);
            }
        }

        .info-content {
            position: relative;
            z-index: 2;
        }

        /* LOGO */

        .wifi-icon {
            width: 105px;
            height: 105px;

            display: flex;
            align-items: center;
            justify-content: center;

            margin-bottom: 30px;

            border-radius: 25px;

            background: rgba(255,255,255,.13);

            border: 1px solid rgba(255,255,255,.22);

            backdrop-filter: blur(10px);

            animation: logoFloat 4s ease-in-out infinite;
        }

        .wifi-icon img {
            width: 82px;
            height: 82px;

            object-fit: contain;

            filter: drop-shadow(0 5px 12px rgba(0,0,0,.15));
        }

        @keyframes logoFloat {
            0%, 100% {
                transform: translateY(0);
            }

            50% {
                transform: translateY(-9px);
            }
        }

        .login-info h1 {
            font-size: 43px;
            line-height: 1.12;

            font-weight: 900;

            letter-spacing: -1.8px;

            margin-bottom: 22px;
        }

        .login-info h1 span {
            color: #a9d6ff;
        }

        .login-info > .info-content > p {
            max-width: 390px;

            color: rgba(255,255,255,.78);

            font-size: 14px;
            line-height: 1.9;

            margin-bottom: 35px;
        }

        /* =====================================================
           FEATURE LIST
        ===================================================== */

        .feature-list {
            display: flex;
            flex-direction: column;
            gap: 17px;
        }

        .feature-item {
            display: flex;
            align-items: center;
            gap: 13px;

            color: rgba(255,255,255,.92);

            font-size: 14px;
            font-weight: 500;

            opacity: 0;

            animation: featureAppear .6s ease forwards;
        }

        .feature-item:nth-child(1) {
            animation-delay: .5s;
        }

        .feature-item:nth-child(2) {
            animation-delay: .7s;
        }

        .feature-item:nth-child(3) {
            animation-delay: .9s;
        }

        @keyframes featureAppear {
            from {
                opacity: 0;
                transform: translateX(-20px);
            }

            to {
                opacity: 1;
                transform: translateX(0);
            }
        }

        .feature-icon {
            width: 29px;
            height: 29px;

            display: flex;
            align-items: center;
            justify-content: center;

            border-radius: 50%;

            background: rgba(255,255,255,.17);

            border: 1px solid rgba(255,255,255,.25);

            color: #fff;

            font-size: 13px;
            font-weight: 900;
        }

        /* =====================================================
           RIGHT PANEL
        ===================================================== */

        .login-card {
            display: flex;
            flex-direction: column;
            justify-content: center;

            padding: 65px 55px;

            background: #fff;

            animation: fadeRight .9s ease both;
        }

        @keyframes fadeRight {
            from {
                opacity: 0;
                transform: translateX(25px);
            }

            to {
                opacity: 1;
                transform: translateX(0);
            }
        }

        .login-header {
            margin-bottom: 35px;
        }

        .login-header h2 {
            color: #172b46;

            font-size: 29px;
            font-weight: 900;

            letter-spacing: -1px;

            margin-bottom: 10px;
        }

        .login-header p {
            color: #8492a6;

            font-size: 13px;
            line-height: 1.7;

            margin: 0;
        }

        /* =====================================================
           ALERT
        ===================================================== */

        .alert {
            border: none;
            border-radius: 12px;

            font-size: 13px;

            animation: alertAppear .4s ease both;
        }

        @keyframes alertAppear {
            from {
                opacity: 0;
                transform: translateY(-10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        /* =====================================================
           FORM INPUT
        ===================================================== */

        .form-label {
            color: #263b56;

            font-size: 13px;
            font-weight: 700;

            margin-bottom: 9px;
        }

        .input-wrapper {
            position: relative;
        }

        .input-icon {
            position: absolute;

            top: 50%;
            left: 16px;

            transform: translateY(-50%);

            color: #8ba0b9;

            font-size: 17px;

            pointer-events: none;

            transition: color .3s ease;
        }

        .form-control {
            width: 100%;
            height: 54px;

            padding: 12px 48px;

            border: 1px solid #e0e8f1;
            border-radius: 12px;

            background: #f9fbfe;

            color: #1e293b;

            font-size: 13px;

            box-shadow: none;

            transition: all .3s ease;
        }

        .form-control::placeholder {
            color: #aab6c5;
        }

        .form-control:hover {
            border-color: #b8cce3;
        }

        .form-control:focus {
            background: #fff;

            border-color: #2869b2;

            box-shadow: 0 0 0 4px rgba(37,99,235,.10);

            outline: none;
        }

        .input-wrapper:focus-within .input-icon {
            color: #2563eb;
        }

        /* SHOW PASSWORD */

        .password-toggle {
            position: absolute;

            top: 50%;
            right: 15px;

            transform: translateY(-50%);

            border: none;
            background: transparent;

            color: #8ba0b9;

            font-size: 17px;

            cursor: pointer;

            transition: color .2s ease;
        }

        .password-toggle:hover {
            color: #1555a0;
        }

        /* =====================================================
           LOGIN BUTTON
        ===================================================== */

        .login-btn {
            position: relative;
            overflow: hidden;

            display: flex;
            align-items: center;
            justify-content: center;

            height: 54px;

            border: none;
            border-radius: 12px;

            background: linear-gradient(
                110deg,
                #123f78,
                #1761aa
            );

            color: #fff;

            font-size: 14px;
            font-weight: 800;

            box-shadow: 0 8px 20px rgba(21,85,160,.18);

            transition: all .3s ease;
        }

        .login-btn::before {
            content: "";

            position: absolute;

            top: 0;
            left: -110%;

            width: 70%;
            height: 100%;

            background: linear-gradient(
                90deg,
                transparent,
                rgba(255,255,255,.25),
                transparent
            );

            transform: skewX(-20deg);

            transition: left .6s ease;
        }

        .login-btn:hover::before {
            left: 140%;
        }

        .login-btn:hover {
            background: linear-gradient(
                110deg,
                #0e315d,
                #1555a0
            );

            color: #fff;

            transform: translateY(-3px);

            box-shadow: 0 13px 28px rgba(21,85,160,.27);
        }

        .login-btn:active {
            transform: translateY(0);
        }

        /* =====================================================
           REGISTER
        ===================================================== */

        .register-text {
            margin-top: 25px;

            text-align: center;

            color: #8492a6;

            font-size: 13px;
        }

        .register-text a {
            color: #1555a0;

            font-weight: 800;

            text-decoration: none;

            transition: color .2s ease;
        }

        .register-text a:hover {
            color: #0d315d;
            text-decoration: underline;
        }

        /* =====================================================
           SECURITY
        ===================================================== */

        .security-text {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 7px;

            margin-top: 28px;
            padding-top: 20px;

            border-top: 1px solid #edf1f6;

            color: #8a9aaf;

            font-size: 11px;
            font-weight: 600;
        }

        .security-text i {
            color: #18a56b;
            font-size: 14px;
        }

        /* =====================================================
           RESPONSIVE
        ===================================================== */

        @media (max-width: 900px) {

            .login-container {
                max-width: 760px;
            }

            .login-info {
                padding: 50px 35px;
            }

            .login-card {
                padding: 50px 35px;
            }

            .login-info h1 {
                font-size: 35px;
            }

            .login-header h2 {
                font-size: 25px;
            }
        }

        @media (max-width: 650px) {

            .login-wrapper {
                padding: 90px 16px 30px;
            }

            .login-container {
                max-width: 430px;

                grid-template-columns: 1fr;

                border-radius: 22px;
            }

            .login-info {
                min-height: auto;

                padding: 35px 28px;

                text-align: center;
            }

            .wifi-icon {
                width: 75px;
                height: 75px;

                margin: 0 auto 20px;

                border-radius: 20px;
            }

            .wifi-icon img {
                width: 60px;
                height: 60px;
            }

            .login-info h1 {
                font-size: 30px;
                margin-bottom: 12px;
            }

            .login-info > .info-content > p {
                margin: 0 auto 22px;
                font-size: 12px;
            }

            .feature-list {
                display: none;
            }

            .login-card {
                padding: 38px 27px;
            }

            .login-header {
                margin-bottom: 25px;
            }

            .login-header h2 {
                font-size: 25px;
            }

            .back-button {
                top: 18px;
                left: 16px;

                padding: 9px 15px;

                font-size: 12px;
            }
        }

        @media (max-width: 380px) {

            .login-info {
                padding: 30px 20px;
            }

            .login-card {
                padding: 32px 20px;
            }

            .login-header h2 {
                font-size: 23px;
            }
        }


        /* =====================================================
           ANIMASI TAMBAHAN (tampilan tidak diubah)
        ===================================================== */

        /* gradient background bergerak pelan */
        .page-background {
            background-size: 100% 100%, 100% 100%, 220% 220%;
            animation: bgShift 20s ease-in-out infinite;
        }

        @keyframes bgShift {
            0%, 100% { background-position: 0 0, 0 0, 0% 50%; }
            50%      { background-position: 0 0, 0 0, 100% 50%; }
        }

        /* parallax ringan: lingkaran ikut kursor (diisi oleh JS) */
        .parallax-layer {
            position: absolute;
            inset: 0;
            transform: translate3d(calc(var(--px, 0) * var(--depth, 18px)), calc(var(--py, 0) * var(--depth, 18px)), 0);
            transition: transform .6s cubic-bezier(.2,.8,.2,1);
            will-change: transform;
        }

        .parallax-layer.l2 { --depth: -26px; }
        .parallax-layer.l3 { --depth: 34px; }

        /* isi panel muncul bertahap (fade-in + slide-up) */
        .info-content > .wifi-icon,
        .info-content > h1,
        .info-content > p,
        .login-header,
        .login-card form > div,
        .login-card form > .login-btn,
        .register-text,
        .security-text {
            animation: slideUp .7s cubic-bezier(.2,.8,.2,1) both;
        }

        .info-content > h1        { animation-delay: .15s; }
        .info-content > p         { animation-delay: .25s; }
        .login-header             { animation-delay: .2s; }
        .login-card form > div:nth-of-type(1) { animation-delay: .3s; }
        .login-card form > div:nth-of-type(2) { animation-delay: .38s; }
        .login-card form > .login-btn         { animation-delay: .46s; }
        .register-text            { animation-delay: .54s; }
        .security-text            { animation-delay: .62s; }

        /* .wifi-icon tetap melayang setelah muncul */
        .info-content > .wifi-icon {
            animation: slideUp .7s cubic-bezier(.2,.8,.2,1) both, logoFloat 4s 1s ease-in-out infinite;
        }

        @keyframes slideUp {
            from { opacity: 0; transform: translateY(18px); }
            to   { opacity: 1; transform: translateY(0); }
        }

        .login-header h2 .wave {
            display: inline-block;
            transform-origin: 70% 70%;
            animation: wave 2.2s 1.2s ease-in-out 2;
        }

        @keyframes wave {
            0%, 100% { transform: rotate(0); }
            20% { transform: rotate(16deg); }
            40% { transform: rotate(-8deg); }
            60% { transform: rotate(12deg); }
        }

        /* fokus input: kolom sedikit naik, ikon membesar, garis bawah bergerak */
        .input-wrapper {
            transition: transform .3s cubic-bezier(.2,.8,.2,1);
        }

        .input-wrapper::after {
            content: "";
            position: absolute;
            left: 14px;
            right: 14px;
            bottom: 0;
            height: 2px;
            border-radius: 2px;
            background: linear-gradient(90deg, #123f78, #1761aa);
            transform: scaleX(0);
            transition: transform .4s cubic-bezier(.2,.8,.2,1);
            pointer-events: none;
        }

        .input-wrapper:focus-within {
            transform: translateY(-2px);
        }

        .input-wrapper:focus-within::after {
            transform: scaleX(1);
        }

        .input-wrapper:focus-within .input-icon {
            transform: translateY(-50%) scale(1.15);
        }

        .input-icon {
            transition: color .3s ease, transform .3s cubic-bezier(.34,1.45,.64,1);
        }

        .input-wrapper.is-invalid .form-control {
            border-color: #e5484d;
            box-shadow: 0 0 0 4px rgba(229,72,77,.10);
        }

        .password-toggle i {
            display: inline-block;
            transition: transform .3s cubic-bezier(.34,1.45,.64,1);
        }

        .password-toggle.is-on i {
            transform: rotate(-12deg) scale(1.1);
        }

        /* tombol login: hover scale + ripple + loading + sukses */
        .login-btn:hover {
            transform: translateY(-3px) scale(1.015);
        }

        .login-btn:active {
            transform: scale(.98);
        }

        .login-btn .ripple {
            position: absolute;
            border-radius: 50%;
            background: rgba(255,255,255,.35);
            transform: scale(0);
            animation: ripple .6s ease-out forwards;
            pointer-events: none;
        }

        @keyframes ripple {
            to { transform: scale(1); opacity: 0; }
        }

        .login-btn.is-loading {
            pointer-events: none;
            opacity: .92;
        }

        .login-btn.is-success {
            pointer-events: none;
            background: linear-gradient(110deg, #15803d, #22c55e);
            box-shadow: 0 10px 24px rgba(22,163,74,.3);
        }

        .login-btn.is-success .bi-check-circle-fill {
            animation: popIn .45s cubic-bezier(.34,1.45,.64,1) both;
        }

        @keyframes popIn {
            from { transform: scale(0); }
            to   { transform: scale(1); }
        }

        /* feedback gagal: kartu bergetar halus */
        .login-card.shake {
            animation: shake .45s ease;
        }

        @keyframes shake {
            0%, 100% { transform: translateX(0); }
            20%, 60% { transform: translateX(-7px); }
            40%, 80% { transform: translateX(7px); }
        }

        /* tautan tambahan */
        .forgot-row {
            display: flex;
            justify-content: flex-end;
            margin-top: 9px;
        }

        .text-link {
            position: relative;
            color: #1555a0;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
            transition: color .2s ease;
        }

        .text-link::after {
            content: "";
            position: absolute;
            left: 0;
            right: 0;
            bottom: -2px;
            height: 1.5px;
            background: currentColor;
            transform: scaleX(0);
            transform-origin: right;
            transition: transform .3s ease;
        }

        .text-link:hover {
            color: #0d315d;
        }

        .text-link:hover::after {
            transform: scaleX(1);
            transform-origin: left;
        }

        .register-text + .register-text {
            margin-top: 8px;
        }

        .register-text code {
            padding: 2px 6px;
            border-radius: 6px;
            background: var(--primary-light);
            color: var(--primary);
            font-size: 11px;
            font-weight: 700;
        }

        .alert[hidden] {
            display: none !important;
        }

        /* =====================================================
           ACCESSIBILITY
        ===================================================== */

        @media (prefers-reduced-motion: reduce) {

            *,
            *::before,
            *::after {
                animation-delay: 0s !important;
                animation-duration: .01ms !important;
                animation-iteration-count: 1 !important;
                transition-duration: .01ms !important;
                scroll-behavior: auto !important;
            }

        }


        /* ===== halaman lupa password (1 kolom, gaya sama dengan login) ===== */
        .login-container.single {
            max-width: 500px;
            min-height: 0;
            grid-template-columns: 1fr;
        }

        .reset-logo {
            width: 64px;
            height: 64px;
            margin-bottom: 22px;
            border-radius: 18px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(145deg, #123c70, #1555a0 55%, #1c6bb8);
            box-shadow: 0 10px 24px rgba(21,85,160,.25);
            animation: slideUp .7s cubic-bezier(.2,.8,.2,1) both, logoFloat 4s 1s ease-in-out infinite;
        }

        .reset-logo img {
            width: 50px;
            height: 50px;
            object-fit: contain;
        }

        .pw-meter {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 5px;
            margin-top: 9px;
        }

        .pw-meter i {
            height: 5px;
            border-radius: 5px;
            background: #e3e9f2;
            transition: background .3s ease;
        }

        .pw-meter[data-s="1"] i:nth-child(-n+1) { background: #ef4444; }
        .pw-meter[data-s="2"] i:nth-child(-n+2) { background: #f59e0b; }
        .pw-meter[data-s="3"] i:nth-child(-n+3) { background: #3b82f6; }
        .pw-meter[data-s="4"] i { background: #16a34a; }

    </style>

</head>

<body>

<div class="page-background">
    <div class="parallax-layer l1"><div class="background-circle circle-1"></div></div>
    <div class="parallax-layer l2"><div class="background-circle circle-2"></div></div>
    <div class="parallax-layer l3"><div class="background-circle circle-3"></div></div>
</div>

<a href="login.php" class="back-button">
    <i class="bi bi-arrow-left"></i>
    <span>Kembali ke Login</span>
</a>

<div class="login-wrapper">

    <div class="login-container single">

        <div class="login-card">

            <div class="reset-logo">
                <img src="logo-yesnet.png" alt="Logo YESNET">
            </div>

            <?php if ($mode === 'reset'): ?>

                <div class="login-header">
                    <h2>Buat Password Baru</h2>
                    <p>Untuk akun <strong><?= e($resetUser['username'] ?? $resetUser['nama'] ?? '') ?></strong>. Minimal <?= RESET_MIN_PASSWORD ?> karakter, kombinasi huruf dan angka.</p>
                </div>

                <div class="alert alert-danger mb-4" id="formError" role="alert" <?= $error !== '' ? '' : 'hidden' ?>>
                    <i class="bi bi-exclamation-triangle-fill me-2"></i>
                    <span data-msg><?= e($error) ?></span>
                </div>

                <form method="POST" action="lupa_password.php" data-loading novalidate>
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="token" value="<?= e($token) ?>">
                    <input type="text" name="username" value="<?= e($resetUser['username'] ?? '') ?>" autocomplete="username" hidden>

                    <div class="mb-3">
                        <label for="password_baru" class="form-label">Password baru</label>
                        <div class="input-wrapper">
                            <span class="input-icon"><i class="bi bi-lock"></i></span>
                            <input type="password" id="password_baru" name="password_baru" class="form-control"
                                placeholder="Minimal <?= RESET_MIN_PASSWORD ?> karakter" autocomplete="new-password" required autofocus>
                            <button type="button" class="password-toggle" data-toggle="password_baru" aria-label="Tampilkan password"><i class="bi bi-eye"></i></button>
                        </div>
                        <div class="pw-meter" id="pwMeter" data-s="0" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
                    </div>

                    <div class="mb-4">
                        <label for="password_konfirmasi" class="form-label">Ulangi password baru</label>
                        <div class="input-wrapper">
                            <span class="input-icon"><i class="bi bi-shield-lock"></i></span>
                            <input type="password" id="password_konfirmasi" name="password_konfirmasi" class="form-control"
                                placeholder="Ketik ulang password baru" autocomplete="new-password" required>
                            <button type="button" class="password-toggle" data-toggle="password_konfirmasi" aria-label="Tampilkan password"><i class="bi bi-eye"></i></button>
                        </div>
                    </div>

                    <button type="submit" class="btn login-btn w-100">
                        <i class="bi bi-check2-circle me-2"></i>
                        Simpan Password Baru
                    </button>
                </form>

            <?php else: ?>

                <div class="login-header">
                    <h2>Lupa / Ubah Password</h2>
                    <p>Masukkan email atau username akun Anda. Tautan aman untuk membuat password baru akan dikirim ke email yang terdaftar.</p>
                </div>

                <div class="alert alert-danger mb-4" id="formError" role="alert" <?= $error !== '' ? '' : 'hidden' ?>>
                    <i class="bi bi-exclamation-triangle-fill me-2"></i>
                    <span data-msg><?= e($error) ?></span>
                </div>

                <?php if ($info !== ''): ?>
                <div class="alert alert-success mb-4" role="status">
                    <i class="bi bi-envelope-check-fill me-2"></i>
                    <?= e($info) ?>
                </div>
                <?php endif; ?>

                <form method="POST" action="lupa_password.php" data-loading novalidate>
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

                    <div class="mb-4">
                        <label for="identitas" class="form-label">Email / Username</label>
                        <div class="input-wrapper">
                            <span class="input-icon"><i class="bi bi-envelope"></i></span>
                            <input type="text" id="identitas" name="identitas" class="form-control" placeholder="contoh: nama@email.com"
                                value="<?= e($identityInput) ?>" autocomplete="email" autocapitalize="none" spellcheck="false" required autofocus>
                        </div>
                    </div>

                    <button type="submit" class="btn login-btn w-100" <?= $secret === '' ? 'disabled' : '' ?>>
                        <i class="bi bi-send me-2"></i>
                        Kirim Tautan Reset
                    </button>
                </form>

                <div class="register-text">
                    Tidak punya email terdaftar?
                    <a href="<?= e($waHelp) ?>" target="_blank" rel="noopener">Hubungi admin via WhatsApp</a>
                </div>

                <div class="register-text">
                    Sudah ingat password?
                    <a href="login.php">Kembali ke login</a>
                </div>

            <?php endif; ?>

            <div class="security-text">
                <i class="bi bi-shield-lock-fill"></i>
                Tautan reset terenkripsi, berlaku <?= (int) (RESET_TTL_SECONDS / 60) ?> menit &amp; sekali pakai
            </div>

        </div>

    </div>

</div>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* tampil / sembunyikan password */
    document.querySelectorAll('.password-toggle[data-toggle]').forEach(function (btn) {
        const input = document.getElementById(btn.getAttribute('data-toggle'));
        const icon = btn.querySelector('i');
        btn.addEventListener('click', function () {
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            icon.className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
            btn.classList.toggle('is-on', show);
            btn.setAttribute('aria-label', show ? 'Sembunyikan password' : 'Tampilkan password');
        });
    });

    /* parallax ringan */
    const bg = document.querySelector('.page-background');
    if (bg && !reduceMotion && window.matchMedia('(hover: hover)').matches) {
        let frame = 0;
        document.addEventListener('mousemove', function (e) {
            const x = (e.clientX / window.innerWidth - 0.5) * 2, y = (e.clientY / window.innerHeight - 0.5) * 2;
            if (frame) return;
            frame = requestAnimationFrame(function () {
                frame = 0;
                bg.style.setProperty('--px', x.toFixed(3));
                bg.style.setProperty('--py', y.toFixed(3));
            });
        }, { passive: true });
    }

    /* meter kekuatan password */
    const pw = document.getElementById('password_baru'), meter = document.getElementById('pwMeter');
    if (pw && meter) {
        pw.addEventListener('input', function () {
            const v = pw.value; let s = 0;
            if (v.length >= 8) s++;
            if (/[A-Z]/.test(v) && /[a-z]/.test(v)) s++;
            if (/\d/.test(v)) s++;
            if (/[^A-Za-z0-9]/.test(v) || v.length >= 12) s++;
            meter.setAttribute('data-s', v ? Math.max(1, s) : 0);
        });
    }

    const card = document.querySelector('.login-card');
    const errorBox = document.getElementById('formError');
    function shake() {
        if (!card || reduceMotion) return;
        card.classList.remove('shake'); void card.offsetWidth; card.classList.add('shake');
    }
    if (errorBox && !errorBox.hidden) shake();

    /* validasi ringan + loading */
    document.querySelectorAll('form[data-loading]').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            const a = form.querySelector('[name="password_baru"]'), b = form.querySelector('[name="password_konfirmasi"]');
            if (a && b && a.value !== b.value) {
                e.preventDefault();
                b.closest('.input-wrapper').classList.add('is-invalid');
                errorBox.querySelector('[data-msg]').textContent = 'Konfirmasi password tidak sama.';
                errorBox.hidden = false;
                shake();
                return;
            }
            const btn = form.querySelector('.login-btn');
            btn.classList.add('is-loading');
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span> Memproses...';
        });
    });

    window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
});
</script>

</body>
</html>