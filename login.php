<?php

/*
|--------------------------------------------------------------------------
| Jika terjadi error fatal, tampilkan pesan yang jelas (bukan layar 500 kosong).
| Detail error tetap hanya dicatat di error log server.
|--------------------------------------------------------------------------
*/
ini_set('display_errors', '0');
ini_set('log_errors', '1');

register_shutdown_function(function () {
    $err = error_get_last();
    if (!$err || !in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        return;
    }
    error_log('[LOGIN] Fatal: ' . $err['message'] . ' di ' . $err['file'] . ':' . $err['line']);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
    }
    echo '<div style="font-family:Arial,sans-serif;max-width:520px;margin:60px auto;padding:24px;border-radius:14px;background:#fff1f2;color:#9f1239">'
        . '<b>Halaman login sedang mengalami gangguan.</b><br>Silakan coba beberapa saat lagi atau hubungi admin YESNET.'
        . '<br><small style="color:#64748b">Admin: buka cek_sistem.php untuk melihat penyebabnya.</small></div>';
});

session_start();

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require_once __DIR__ . "/config/database.php";
require_once __DIR__ . "/config/auth.php";

/*
| Verifikasi OTP TIDAK DIPAKAI lagi.
| config/otp.php hanya dimuat (jika ada) untuk sidik jari sesi.
*/
$otpLib = __DIR__ . "/config/otp.php";
if (is_file($otpLib)) {
    try {
        require_once $otpLib;
    } catch (Throwable $ex) {
        error_log('[LOGIN] Gagal memuat config/otp.php: ' . $ex->getMessage());
    }
}

/*
| Akun hasil pendaftaran yang dulu tertahan di verifikasi OTP
| (status 0 + penanda 'register_pending') langsung diaktifkan saat login.
| Akun yang dinonaktifkan admin TIDAK ikut diaktifkan.
*/
function loginAktifkanAkunBaru(mysqli $conn, int $userId): bool
{
    try {
        $res = $conn->query("SHOW TABLES LIKE 'otp_verifikasi'");
        if (!$res || $res->num_rows === 0) {
            return false;
        }

        $stmt = $conn->prepare("SELECT COUNT(*) FROM otp_verifikasi WHERE user_id = ? AND tujuan = 'register_pending' AND used_at IS NULL");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->bind_result($jumlah);
        $stmt->fetch();
        $stmt->close();

        if ((int)$jumlah === 0) {
            return false;
        }

        $conn->begin_transaction();

        $stmt = $conn->prepare("UPDATE users SET status = 1 WHERE id = ? LIMIT 1");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();

        $stmt = $conn->prepare("UPDATE otp_verifikasi SET used_at = NOW() WHERE user_id = ? AND tujuan = 'register_pending' AND used_at IS NULL");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();

        $conn->commit();
        return true;

    } catch (Throwable $ex) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('[LOGIN] Aktivasi akun baru: ' . $ex->getMessage());
        return false;
    }
}

date_default_timezone_set("Asia/Jakarta");

/* =========================================================
   VARIABEL
========================================================= */

$error = "";
$success = "";
$usernameInput = "";

/* Mode akun terdaftar (existing account): hanya menampilkan info; autentikasi tetap sama. */
$modeExisting = (($_GET['mode'] ?? '') === 'existing');

/* Batas percobaan login per sesi (perlindungan dasar dari tebak password) */
const LOGIN_MAX_ATTEMPTS = 5;
const LOGIN_LOCK_SECONDS = 60;

/* =========================================================
   HELPER
========================================================= */

if (!function_exists('e')) {
    function e($value): string
    {
        return htmlspecialchars(
            (string)($value ?? ''),
            ENT_QUOTES,
            'UTF-8'
        );
    }
}

/* Token CSRF untuk form login */
if (empty($_SESSION['csrf_login'])) {
    $_SESSION['csrf_login'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_login'];

/* =========================================================
   PESAN DARI SESSION (error / sukses, mis. setelah reset password)
========================================================= */

if (isset($_SESSION['login_error'])) {
    $error = (string)$_SESSION['login_error'];
    unset($_SESSION['login_error']);
}

if (isset($_SESSION['login_success'])) {
    $success = (string)$_SESSION['login_success'];
    unset($_SESSION['login_success']);
}

/* =========================================================
   CEK SUDAH LOGIN
========================================================= */

if (isset($_SESSION['user_id'], $_SESSION['role'])) {
    redirectRoleDashboard(
        $conn,
        (string)$_SESSION['role'],
        (int)$_SESSION['user_id']
    );
}

/* =========================================================
   PROSES LOGIN
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $usernameInput = trim(
        (string)($_POST['username'] ?? '')
    );

    $password = (string)($_POST['password'] ?? '');

    $attempts  = (int)($_SESSION['login_attempts'] ?? 0);
    $lockUntil = (int)($_SESSION['login_lock_until'] ?? 0);

    /* VALIDASI */

    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {

        $error = "Sesi halaman sudah kedaluwarsa. Silakan coba lagi.";

    } elseif ($lockUntil > time()) {

        $error = "Terlalu banyak percobaan login. Coba lagi dalam "
            . ($lockUntil - time()) . " detik.";

    } elseif ($usernameInput === '') {

        $error = "Username atau nama wajib diisi.";

    } elseif ($password === '') {

        $error = "Password wajib diisi.";

    } else {

        /* CARI USER */

        $stmt = $conn->prepare("
            SELECT
                id,
                username,
                nama,
                email,
                telephone,
                password,
                role,
                status
            FROM users
            WHERE
                username = ?
                OR email = ?
                OR nama = ?
            LIMIT 1
        ");

        $stmt->bind_param(
            "sss",
            $usernameInput,
            $usernameInput,
            $usernameInput
        );

        $stmt->execute();

        $result = $stmt->get_result();

        /* USER TIDAK DITEMUKAN */

        if (!$result || $result->num_rows === 0) {

            $error = "Username/nama atau password salah.";

            $stmt->close();

        } else {

            $user = $result->fetch_assoc();

            /* CEK PASSWORD */

            if (
                !password_verify(
                    $password,
                    $user['password']
                )
            ) {

                $error = "Username/nama atau password salah.";

                $stmt->close();

            } else {

                /* CEK STATUS USER */

                $userStatus = strtolower(
                    trim((string)($user['status'] ?? ''))
                );

                $activeStatuses = [
                    'active',
                    'aktif',
                    '1'
                ];

                $bolehMasuk = in_array($userStatus, $activeStatuses, true);

                /*
                 * Akun baru yang masih menunggu OTP:
                 * - OTP wajib & kanal siap -> lanjutkan ke halaman verifikasi OTP
                 * - selain itu            -> langsung diaktifkan
                 */
                if (
                    !$bolehMasuk
                    && function_exists('otp_required') && otp_required()
                    && otp_registration_pending($conn, (int)$user['id'])
                ) {
                    $stmt->close();
                    session_regenerate_id(true);
                    unset($_SESSION['csrf_login'], $_SESSION['login_attempts'], $_SESSION['login_lock_until']);
                    $_SESSION['otp_register'] = [
                        'user_id' => (int)$user['id'],
                        'started' => time(),
                    ];
                    yn_flash('otp', 'Akun kamu belum diverifikasi. Pilih metode untuk menerima kode OTP.');
                    yn_redirect('verifikasi_otp.php');
                }

                if (!$bolehMasuk && loginAktifkanAkunBaru($conn, (int)$user['id'])) {
                    $bolehMasuk = true;
                    $user['status'] = 1;
                }

                if (!$bolehMasuk) {

                    $stmt->close();

                    $error = "Akun Anda sedang tidak aktif. Silakan hubungi admin YESNET.";

                } else {

                    /* LOGIN BERHASIL */

                    session_regenerate_id(true);

                    unset(
                        $_SESSION['login_attempts'],
                        $_SESSION['login_lock_until'],
                        $_SESSION['csrf_login']
                    );

                    $_SESSION['user_id'] = (int)$user['id'];
                    $_SESSION['nama'] = $user['nama'];
                    $_SESSION['username'] = $user['username'];

                    $_SESSION['role'] = strtolower(
                        trim((string)($user['role'] ?? ''))
                    );

                    $_SESSION['user_status'] = $user['status'];

                    /* sidik jari password: sesi otomatis batal jika password diganti */
                    if (function_exists('yn_password_fingerprint')) {
                        try {
                            $_SESSION['pw_fp'] = yn_password_fingerprint((string)$user['password']);
                        } catch (Throwable $ex) {
                            error_log('[LOGIN] Sidik jari sesi: ' . $ex->getMessage());
                        }
                    }

                    $stmt->close();

                    redirectRoleDashboard(
                        $conn,
                        (string)$_SESSION['role'],
                        (int)$user['id']
                    );
                }
            }
        }

        /* Hitung percobaan gagal (hanya untuk username/password salah) */
        if ($error === "Username/nama atau password salah.") {
            $attempts++;
            $_SESSION['login_attempts'] = $attempts;
            if ($attempts >= LOGIN_MAX_ATTEMPTS) {
                $_SESSION['login_lock_until'] = time() + LOGIN_LOCK_SECONDS;
                $_SESSION['login_attempts'] = 0;
                $error = "Terlalu banyak percobaan login. Coba lagi dalam "
                    . LOGIN_LOCK_SECONDS . " detik.";
            }
        }
    }
}

?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <meta
        name="description"
        content="Masuk ke Portal Pelanggan YESNET untuk melihat tagihan, status pemasangan, dan layanan internet Anda."
    >

    <title>Login | YESNET</title>

    <!-- Bootstrap -->
    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <!-- Bootstrap Icons -->
    <link
        rel="stylesheet"
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
    >

    <!-- Google Font -->
    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap"
        rel="stylesheet"
    >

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

    </style>

</head>

<body>

<!-- BACKGROUND -->

<div class="page-background">

    <div class="parallax-layer l1"><div class="background-circle circle-1"></div></div>
    <div class="parallax-layer l2"><div class="background-circle circle-2"></div></div>
    <div class="parallax-layer l3"><div class="background-circle circle-3"></div></div>

</div>

<!-- TOMBOL KEMBALI -->

<a href="index.php" class="back-button">

    <i class="bi bi-arrow-left"></i>

    <span>Kembali</span>

</a>

<!-- LOGIN WRAPPER -->

<div class="login-wrapper">

    <div class="login-container">

        <!-- =================================================
             LEFT PANEL
        ================================================== -->

        <div class="login-info">

            <div class="info-content">

                <div class="wifi-icon">

                    <img
                        src="logo-yesnet.png"
                        alt="Logo YESNET"
                    >

                </div>

                <h1>
                    Portal<br>
                    <span>Pelanggan</span>
                </h1>

                <p>
                    Cek tagihan, status pemasangan, dan layanan
                    internet YESNET Anda di satu tempat.
                </p>

                <div class="feature-list">

                    <div class="feature-item">

                        <div class="feature-icon">
                            <i class="bi bi-check-lg"></i>
                        </div>

                        <span>
                            Kelola data pelanggan
                        </span>

                    </div>

                    <div class="feature-item">

                        <div class="feature-icon">
                            <i class="bi bi-check-lg"></i>
                        </div>

                        <span>
                            Pantau instalasi WiFi
                        </span>

                    </div>

                    <div class="feature-item">

                        <div class="feature-icon">
                            <i class="bi bi-check-lg"></i>
                        </div>

                        <span>
                            Sistem terintegrasi
                        </span>

                    </div>

                </div>

            </div>

        </div>

        <!-- =================================================
             RIGHT PANEL
        ================================================== -->

        <div class="login-card">

            <div class="login-header">

                <h2>
                    Selamat Datang <span class="wave" aria-hidden="true">👋</span>
                </h2>

                <p>
                    Masuk menggunakan username atau nama Anda.
                </p>

            </div>

            <!-- INFO: mode akun terdaftar (existing account) -->

            <?php if ($modeExisting): ?>

                <div class="alert alert-primary mb-4" role="status">
                    <i class="bi bi-person-check-fill me-2"></i>
                    Login dengan akun yang sudah terdaftar (username / nama + password yang sama seperti sebelumnya).
                </div>

            <?php endif; ?>

            <!-- ERROR -->

            <div class="alert alert-danger mb-4" id="formError" role="alert" <?= $error !== '' ? '' : 'hidden' ?>>
                <i class="bi bi-exclamation-triangle-fill me-2"></i>
                <span data-msg><?= e($error) ?></span>
            </div>

            <!-- SUKSES -->

            <div class="alert alert-success mb-4" id="formSuccess" role="status" <?= $success !== '' ? '' : 'hidden' ?>>
                <i class="bi bi-check-circle-fill me-2"></i>
                <span data-msg><?= $success !== '' ? e($success) : 'Login berhasil. Mengarahkan ke dashboard...' ?></span>
            </div>

            <!-- FORM LOGIN -->

            <form
                id="loginForm"
                method="POST"
                action="login.php<?= $modeExisting ? '?mode=existing' : '' ?>"
                autocomplete="on"
                novalidate
            >

                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

                <!-- USERNAME -->

                <div class="mb-3">

                    <label
                        for="username"
                        class="form-label"
                    >
                        Username / Nama
                    </label>

                    <div class="input-wrapper">

                        <span class="input-icon">
                            <i class="bi bi-person"></i>
                        </span>

                        <input
                            type="text"
                            id="username"
                            name="username"
                            class="form-control"
                            placeholder="Masukkan username atau nama"
                            value="<?= e($usernameInput) ?>"
                            autocomplete="username"
                            required
                            autofocus
                        >

                    </div>

                </div>

                <!-- PASSWORD -->

                <div class="mb-4">

                    <label
                        for="password"
                        class="form-label"
                    >
                        Password
                    </label>

                    <div class="input-wrapper">

                        <span class="input-icon">
                            <i class="bi bi-lock"></i>
                        </span>

                        <input
                            type="password"
                            id="password"
                            name="password"
                            class="form-control"
                            placeholder="Masukkan password"
                            autocomplete="current-password"
                            required
                        >

                        <button
                            type="button"
                            class="password-toggle"
                            id="togglePassword"
                            aria-label="Tampilkan password"
                        >
                            <i class="bi bi-eye" id="passwordIcon"></i>
                        </button>

                    </div>

                    <div style="text-align:right;margin-top:8px;font-size:14px">
                        <a href="lupa_password.php">Lupa password?</a>
                    </div>

                </div>

                <!-- LOGIN BUTTON -->

                <button
                    type="submit"
                    class="btn login-btn w-100"
                >

                    <i class="bi bi-box-arrow-in-right me-2"></i>

                    Masuk ke Dashboard

                </button>

            </form>

            <!-- REGISTER -->

            <div class="register-text">

                Belum punya akun?

                <a href="register.php">
                    Daftar sekarang
                </a>

            </div>

            <div class="register-text">

                Pelanggan lama yang sudah terdaftar?

                <a href="login.php?mode=existing" id="existingLink">
                    Masuk sebagai pelanggan lama
                </a>

            </div>

            <!-- SECURITY -->

            <div class="security-text">

                <i class="bi bi-shield-lock-fill"></i>

                Sistem login aman &amp; terproteksi

            </div>

        </div>

    </div>

</div>

<!-- =========================================================
     JAVASCRIPT
========================================================= -->

<script>

document.addEventListener('DOMContentLoaded', function () {

    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const finePointer  = window.matchMedia('(hover: hover) and (pointer: fine)').matches;

    /* =====================================================
       SHOW / HIDE PASSWORD
    ===================================================== */

    const passwordInput = document.getElementById('password');
    const togglePassword = document.getElementById('togglePassword');
    const passwordIcon = document.getElementById('passwordIcon');

    if (passwordInput && togglePassword && passwordIcon) {

        togglePassword.addEventListener('click', function () {

            const isPassword = passwordInput.type === 'password';

            passwordInput.type = isPassword ? 'text' : 'password';

            passwordIcon.className = isPassword
                ? 'bi bi-eye-slash'
                : 'bi bi-eye';

            togglePassword.classList.toggle('is-on', isPassword);

            togglePassword.setAttribute(
                'aria-label',
                isPassword ? 'Sembunyikan password' : 'Tampilkan password'
            );

        });

    }

    /* =====================================================
       PARALLAX RINGAN PADA LINGKARAN BACKGROUND
    ===================================================== */

    const bg = document.querySelector('.page-background');

    if (bg && finePointer && !reduceMotion) {

        let frame = 0;

        document.addEventListener('mousemove', function (e) {

            const x = (e.clientX / window.innerWidth - 0.5) * 2;
            const y = (e.clientY / window.innerHeight - 0.5) * 2;

            if (frame) return;

            frame = requestAnimationFrame(function () {
                frame = 0;
                bg.style.setProperty('--px', x.toFixed(3));
                bg.style.setProperty('--py', y.toFixed(3));
            });

        }, { passive: true });

    }

    /* =====================================================
       RIPPLE PADA TOMBOL LOGIN
    ===================================================== */

    const loginForm = document.getElementById('loginForm');
    const loginButton = document.querySelector('.login-btn');
    const loginCard = document.querySelector('.login-card');
    const errorBox = document.getElementById('formError');
    const successBox = document.getElementById('formSuccess');
    const buttonHTML = loginButton ? loginButton.innerHTML : '';

    if (loginButton && !reduceMotion) {

        loginButton.addEventListener('pointerdown', function (e) {

            const rect = loginButton.getBoundingClientRect();
            const size = Math.max(rect.width, rect.height) * 2;
            const ripple = document.createElement('span');

            ripple.className = 'ripple';
            ripple.style.width = ripple.style.height = size + 'px';
            ripple.style.left = (e.clientX - rect.left - size / 2) + 'px';
            ripple.style.top = (e.clientY - rect.top - size / 2) + 'px';

            loginButton.appendChild(ripple);
            ripple.addEventListener('animationend', function () { ripple.remove(); });

        });

    }

    /* =====================================================
       FEEDBACK BERHASIL / GAGAL
    ===================================================== */

    function shakeCard() {
        if (!loginCard || reduceMotion) return;
        loginCard.classList.remove('shake');
        void loginCard.offsetWidth;
        loginCard.classList.add('shake');
    }

    function showError(message) {
        if (!errorBox) return;
        errorBox.querySelector('[data-msg]').textContent = message;
        errorBox.hidden = false;
        errorBox.style.animation = 'none';
        void errorBox.offsetWidth;
        errorBox.style.animation = '';
        if (successBox) successBox.hidden = true;
        shakeCard();
    }

    function setLoading() {
        loginButton.classList.add('is-loading');
        loginButton.innerHTML = `
            <span
                class="spinner-border spinner-border-sm me-2"
                role="status"
                aria-hidden="true"
            ></span>
            Memproses login...
        `;
    }

    function resetButton() {
        loginButton.classList.remove('is-loading', 'is-success');
        loginButton.disabled = false;
        loginButton.innerHTML = buttonHTML;
    }

    function setSuccess() {
        loginButton.classList.remove('is-loading');
        loginButton.classList.add('is-success');
        loginButton.innerHTML = '<i class="bi bi-check-circle-fill me-2"></i> Login berhasil';
        if (errorBox) errorBox.hidden = true;
        if (successBox) successBox.hidden = false;
    }

    if (errorBox && !errorBox.hidden) {
        shakeCard();
    }

    document.querySelectorAll('.input-wrapper input').forEach(function (input) {
        input.addEventListener('input', function () {
            input.closest('.input-wrapper').classList.remove('is-invalid');
        });
    });

    /* =====================================================
       LOGIN
       Form tetap dikirim ke login.php yang sama. Dengan JavaScript, pengiriman
       dilakukan di latar agar animasi berhasil/gagal bisa tampil.
       Tanpa JavaScript / jika jaringan bermasalah -> form dikirim biasa.
    ===================================================== */

    if (loginForm && loginButton) {

        let busy = false;

        loginForm.addEventListener('submit', function (e) {

            const user = loginForm.username;
            const pass = loginForm.password;

            if (!user.value.trim() || !pass.value) {
                e.preventDefault();
                [user, pass].forEach(function (i) {
                    if (!i.value.trim()) i.closest('.input-wrapper').classList.add('is-invalid');
                });
                showError(!user.value.trim() ? 'Username atau nama wajib diisi.' : 'Password wajib diisi.');
                (!user.value.trim() ? user : pass).focus();
                return;
            }

            if (!window.fetch || !window.DOMParser) {
                setLoading();
                return;
            }

            e.preventDefault();
            if (busy) return;
            busy = true;

            setLoading();

            const startedAt = Date.now();

            fetch(loginForm.getAttribute('action') || window.location.href, {
                method: 'POST',
                body: new FormData(loginForm),
                credentials: 'same-origin',
                redirect: 'follow'
            })
            .then(function (res) {
                return res.text().then(function (html) { return { res: res, html: html }; });
            })
            .then(function (o) {

                const wait = Math.max(0, 500 - (Date.now() - startedAt));

                setTimeout(function () {

                    const doc = new DOMParser().parseFromString(o.html, 'text/html');
                    const err = doc.querySelector('#formError:not([hidden]) [data-msg]');
                    const stillLogin = doc.getElementById('loginForm');

                    if (err && stillLogin) {
                        /* GAGAL */
                        busy = false;
                        resetButton();
                        const token = doc.querySelector('#loginForm [name="csrf_token"]');
                        if (token && loginForm.csrf_token) loginForm.csrf_token.value = token.value;
                        showError(err.textContent.trim());
                        pass.value = '';
                        pass.closest('.input-wrapper').classList.add('is-invalid');
                        pass.focus();
                        return;
                    }

                    /* BERHASIL -> ikuti redirect dashboard dari server */
                    setSuccess();
                    const target = o.res.redirected ? o.res.url : window.location.pathname;
                    setTimeout(function () { window.location.href = target; }, reduceMotion ? 0 : 700);

                }, wait);

            })
            .catch(function () {
                busy = false;
                HTMLFormElement.prototype.submit.call(loginForm);
            });

        });

        window.addEventListener('pageshow', function () {
            if (loginButton.classList.contains('is-loading')) resetButton();
        });

    }

});

</script>

</body>
</html>