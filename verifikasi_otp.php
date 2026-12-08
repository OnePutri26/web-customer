<?php

/*
|--------------------------------------------------------------------------
| VERIFIKASI OTP REGISTRASI YESNET
|--------------------------------------------------------------------------
| Alur:
|   register.php / login.php  →  $_SESSION['otp_register']['user_id']
|   1. Pelanggan memilih kanal: Email atau WhatsApp
|   2. Kode 6 digit dikirim (config/otp.php → otp_issue + otp_send)
|   3. Kode dimasukkan → otp_verify → akun diaktifkan → ke login.php
|
| Konfigurasi email & token WhatsApp (Fonnte): config/otp_config.php
*/

session_start();
date_default_timezone_set('Asia/Jakarta');

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/otp.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    error_log('[OTP-PAGE] Koneksi database tidak ditemukan.');
    http_response_code(500);
    exit('Terjadi kesalahan koneksi database.');
}
$conn->set_charset('utf8mb4');

header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

const OTP_PAGE_TUJUAN      = 'register';
const OTP_PAGE_SESSION_TTL = 86400; // sesi verifikasi berlaku 24 jam

/* ======================== SESI VERIFIKASI ======================== */

function otpPageToLogin(string $message, bool $success = false): void
{
    unset($_SESSION['otp_register']);
    $_SESSION[$success ? 'login_success' : 'login_error'] = $message;
    yn_redirect('login.php');
}

$flow = $_SESSION['otp_register'] ?? null;
$userId = is_array($flow) ? (int) ($flow['user_id'] ?? 0) : 0;

if ($userId <= 0) {
    otpPageToLogin('Silakan login untuk melanjutkan verifikasi akun.');
}
if (time() - (int) ($flow['started'] ?? 0) > OTP_PAGE_SESSION_TTL) {
    otpPageToLogin('Sesi verifikasi sudah berakhir. Silakan login untuk melanjutkan verifikasi.');
}

/* ======================== DATA AKUN ======================== */

try {
    $stmt = $conn->prepare('SELECT id, nama, email, telephone, status FROM users WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->bind_result($uId, $uNama, $uEmail, $uPhone, $uStatus);
    $found = $stmt->fetch();
    $stmt->close();

    $pending = $found ? otp_registration_pending($conn, $userId) : false;

    $stmt = $conn->prepare('SELECT cid FROM customers WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->bind_result($uCid);
    $customerCid = $stmt->fetch() ? (string) $uCid : '';
    $stmt->close();
} catch (Throwable $ex) {
    error_log('[OTP-PAGE] Ambil data akun: ' . $ex->getMessage());
    http_response_code(500);
    exit('Halaman verifikasi sementara tidak tersedia. Silakan coba beberapa saat lagi.');
}

if (!$found) {
    otpPageToLogin('Akun tidak ditemukan. Silakan daftar ulang.');
}
if (!$pending) {
    otpPageToLogin('Akun kamu sudah terverifikasi. Silakan login.', true);
}

$nama  = trim((string) $uNama);
$email = trim((string) $uEmail);
$phone = yn_normalize_phone((string) $uPhone);

$channelsReady = otp_channels();
$targets = [
    'email'    => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '',
    'whatsapp' => $phone,
];
$available = [
    'email'    => !empty($channelsReady['email']) && $targets['email'] !== '',
    'whatsapp' => !empty($channelsReady['whatsapp']) && $targets['whatsapp'] !== '',
];
$masked = [
    'email'    => $targets['email'] !== '' ? yn_mask_email($targets['email']) : '-',
    'whatsapp' => $targets['whatsapp'] !== '' ? yn_mask_phone($targets['whatsapp']) : '-',
];

/* ======================== AKSI (POST) ======================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = (string) ($_POST['action'] ?? '');

    if (!yn_csrf_check('otp')) {
        yn_flash('otp_error', 'Sesi halaman sudah kedaluwarsa. Silakan coba lagi.');
        yn_redirect('verifikasi_otp.php');
    }

    /* ---- Kirim / kirim ulang kode ---- */
    if ($action === 'send') {
        $channel = (string) ($_POST['channel'] ?? '');

        if (!isset($available[$channel]) || !$available[$channel]) {
            yn_flash('otp_error', 'Metode verifikasi tersebut belum tersedia. Pilih metode lain.');
            yn_redirect('verifikasi_otp.php');
        }

        try {
            $issued = otp_issue($conn, $userId, OTP_PAGE_TUJUAN, $channel, 'user:' . $userId);
        } catch (Throwable $ex) {
            error_log('[OTP-PAGE] otp_issue: ' . $ex->getMessage());
            yn_flash('otp_error', 'Kode gagal dibuat. Silakan coba lagi.');
            yn_redirect('verifikasi_otp.php');
        }

        if (empty($issued['ok'])) {
            yn_flash('otp_error', (string) ($issued['error'] ?? 'Kode belum bisa dikirim. Coba lagi nanti.'));
            yn_redirect('verifikasi_otp.php');
        }

        $sent = otp_send($channel, $targets[$channel], $nama, (string) $issued['code'], OTP_PAGE_TUJUAN);

        if (!$sent) {
            error_log('[OTP-PAGE] Kirim via ' . $channel . ' gagal untuk user #' . $userId . ': ' . otp_last_error());
            /* Kode yang tidak terkirim dihapus agar pelanggan bisa langsung mencoba metode lain */
            try {
                $del = $conn->prepare('DELETE FROM otp_verifikasi WHERE id = ? AND used_at IS NULL');
                $del->bind_param('i', $issued['id']);
                $del->execute();
                $del->close();
            } catch (Throwable $ex) {
                error_log('[OTP-PAGE] Hapus kode gagal kirim: ' . $ex->getMessage());
            }
            $other = $channel === 'email' ? 'WhatsApp' : 'Email';
            yn_flash('otp_error', 'Kode gagal dikirim via ' . otp_channel_label($channel)
                . '. Coba lagi beberapa saat, gunakan ' . $other . ', atau hubungi Customer Service YESNET.');
            yn_redirect('verifikasi_otp.php');
        }

        $_SESSION['otp_register']['otp_id']  = (int) $issued['id'];
        $_SESSION['otp_register']['channel'] = $channel;
        $_SESSION['otp_register']['sent_at'] = time();
        $_SESSION['otp_register']['expires'] = (int) $issued['expires'];

        yn_flash('otp', 'Kode OTP sudah dikirim via ' . otp_channel_label($channel) . ' ke ' . $masked[$channel] . '.');
        yn_redirect('verifikasi_otp.php');
    }

    /* ---- Verifikasi kode ---- */
    if ($action === 'verify') {
        $otpId = (int) ($_SESSION['otp_register']['otp_id'] ?? 0);
        $code  = preg_replace('/\D/', '', (string) ($_POST['code'] ?? ''));

        if ($otpId <= 0) {
            yn_flash('otp_error', 'Kirim kode OTP terlebih dahulu.');
            yn_redirect('verifikasi_otp.php');
        }
        if (strlen($code) !== OTP_LENGTH) {
            yn_flash('otp_error', 'Masukkan ' . OTP_LENGTH . ' digit kode OTP.');
            yn_redirect('verifikasi_otp.php');
        }

        try {
            $result = otp_verify($conn, $otpId, OTP_PAGE_TUJUAN, $code);
        } catch (Throwable $ex) {
            error_log('[OTP-PAGE] otp_verify: ' . $ex->getMessage());
            yn_flash('otp_error', 'Kode belum bisa diperiksa. Silakan coba lagi.');
            yn_redirect('verifikasi_otp.php');
        }

        if (($result['status'] ?? '') !== 'ok' || (int) ($result['user_id'] ?? 0) !== $userId) {
            if (in_array($result['status'] ?? '', ['expired', 'locked', 'used', 'missing'], true)) {
                unset($_SESSION['otp_register']['otp_id'], $_SESSION['otp_register']['channel']);
            }
            yn_flash('otp_error', otp_status_message($result));
            yn_redirect('verifikasi_otp.php');
        }

        /* Kode benar → aktifkan akun */
        try {
            $conn->begin_transaction();
            $active = (int) otp_config()['status_active'];
            $upd = $conn->prepare('UPDATE users SET status = ? WHERE id = ? LIMIT 1');
            $upd->bind_param('ii', $active, $userId);
            $upd->execute();
            $upd->close();
            otp_complete_registration($conn, $userId);
            $conn->commit();
        } catch (Throwable $ex) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('[OTP-PAGE] Aktivasi akun: ' . $ex->getMessage());
            yn_flash('otp_error', 'Kode benar, tetapi akun gagal diaktifkan. Silakan coba lagi atau hubungi Customer Service.');
            yn_redirect('verifikasi_otp.php');
        }

        unset($_SESSION['csrf_otp']);
        otpPageToLogin(
            'Akun berhasil diverifikasi' . ($customerCid !== '' ? ' (CID ' . $customerCid . ')' : '') . '. Silakan login.',
            true
        );
    }

    /* ---- Ganti metode ---- */
    if ($action === 'change') {
        unset($_SESSION['otp_register']['otp_id'], $_SESSION['otp_register']['channel']);
        yn_redirect('verifikasi_otp.php');
    }

    yn_redirect('verifikasi_otp.php');
}

/* ======================== DATA TAMPILAN ======================== */

$csrf       = yn_csrf('otp');
$notice     = yn_flash('otp');
$errorMsg   = yn_flash('otp_error');
$flow       = $_SESSION['otp_register'];
$otpId      = (int) ($flow['otp_id'] ?? 0);
$channel    = (string) ($flow['channel'] ?? '');
$expires    = (int) ($flow['expires'] ?? 0);
$sentAt     = (int) ($flow['sent_at'] ?? 0);

if ($otpId > 0 && $expires > 0 && $expires < time()) {
    $errorMsg = $errorMsg ?: 'Kode OTP sudah kedaluwarsa. Silakan kirim ulang kode.';
}

$stepCode     = $otpId > 0 && isset($available[$channel]);
$resendWait   = $stepCode ? max(0, OTP_RESEND_COOLDOWN - (time() - $sentAt)) : 0;
$noChannel    = !$available['email'] && !$available['whatsapp'];
$channelIcons = ['email' => 'bi-envelope-fill', 'whatsapp' => 'bi-whatsapp'];
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#eef3fb">
<title>Verifikasi Akun | YESNET</title>
<link rel="icon" type="image/png" href="logo-yesnet.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body {
        min-height: 100vh; font-family: 'Inter', system-ui, sans-serif; color: #14243a;
        background:
            radial-gradient(circle at 10% 10%, rgba(37, 99, 235, .12), transparent 30%),
            radial-gradient(circle at 90% 90%, rgba(15, 72, 135, .12), transparent 35%),
            linear-gradient(135deg, #f8fbff, #edf4fc);
        display: flex; align-items: center; justify-content: center; padding: 32px 16px;
    }
    .otp-card {
        width: 100%; max-width: 480px; background: #fff; border-radius: 24px; overflow: hidden;
        box-shadow: 0 30px 80px rgba(15, 40, 75, .12), 0 5px 20px rgba(15, 40, 75, .04);
        animation: appear .6s cubic-bezier(.2, .8, .2, 1) both;
    }
    @keyframes appear { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: none; } }
    .otp-head {
        padding: 28px 32px 24px; color: #fff;
        background: radial-gradient(circle at 90% 10%, rgba(255, 255, 255, .13), transparent 30%),
                    linear-gradient(145deg, #123c70, #1555a0 55%, #1c6bb8);
    }
    .otp-brand { display: flex; align-items: center; gap: 12px; margin-bottom: 20px; }
    .otp-brand img { width: 46px; height: 46px; object-fit: contain; background: rgba(255, 255, 255, .15); border-radius: 12px; padding: 4px; }
    .otp-brand strong { font-size: 18px; font-weight: 900; letter-spacing: -.3px; }
    .stepper { display: flex; align-items: center; gap: 8px; font-size: 12px; font-weight: 600; }
    .stepper .st { display: flex; align-items: center; gap: 6px; opacity: .7; white-space: nowrap; }
    .stepper .st i {
        width: 22px; height: 22px; border-radius: 50%; display: grid; place-items: center;
        font-style: normal; font-size: 11px; font-weight: 800; background: rgba(255, 255, 255, .2);
    }
    .stepper .st.done, .stepper .st.current { opacity: 1; }
    .stepper .st.done i { background: #22c55e; }
    .stepper .st.current i { background: #fff; color: #1555a0; }
    .stepper .bar { flex: 1; height: 2px; background: rgba(255, 255, 255, .3); border-radius: 2px; min-width: 12px; }
    .otp-body { padding: 28px 32px 30px; }
    h1 { font-size: 23px; font-weight: 900; letter-spacing: -.6px; color: #172b46; margin-bottom: 8px; }
    .lead { font-size: 13px; line-height: 1.7; color: #718096; margin-bottom: 20px; }
    .lead b { color: #172b46; }
    .alert { display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border-radius: 12px; font-size: 13px; line-height: 1.5; margin-bottom: 18px; }
    .alert-error { background: #fff1f2; color: #9f1239; }
    .alert-success { background: #ecfdf5; color: #047857; }
    .alert-info { background: #eaf3ff; color: #123c70; }
    .cid-info {
        display: flex; align-items: center; gap: 10px; padding: 12px 14px; margin-bottom: 20px;
        border: 1px dashed #b8cce3; border-radius: 12px; font-size: 12px; color: #516176;
    }
    .cid-info strong { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 14px; color: #123c70; letter-spacing: .05em; }
    .methods { display: grid; gap: 12px; }
    .method {
        width: 100%; display: flex; align-items: center; gap: 14px; padding: 16px; text-align: left;
        border: 1.5px solid #e0e8f1; border-radius: 14px; background: #f9fbfe; cursor: pointer;
        font: inherit; color: inherit; transition: border-color .2s, transform .2s, box-shadow .2s;
    }
    .method:hover:not(:disabled) { border-color: #2869b2; transform: translateY(-2px); box-shadow: 0 8px 20px rgba(21, 85, 160, .1); }
    .method:focus-visible { outline: 3px solid rgba(37, 99, 235, .35); outline-offset: 2px; }
    .method:disabled { cursor: not-allowed; opacity: .55; }
    .method-icon { flex: 0 0 auto; width: 44px; height: 44px; border-radius: 12px; display: grid; place-items: center; font-size: 20px; color: #fff; }
    .method-icon.email { background: linear-gradient(135deg, #1555a0, #2563eb); }
    .method-icon.whatsapp { background: linear-gradient(135deg, #15803d, #22c55e); }
    .method-text { flex: 1; min-width: 0; }
    .method-text strong { display: block; font-size: 14px; font-weight: 800; color: #172b46; }
    .method-text span { display: block; font-size: 12px; color: #718096; overflow-wrap: anywhere; }
    .method .bi-chevron-right { color: #8ba0b9; }
    .code-input {
        width: 100%; height: 62px; text-align: center; font-size: 28px; font-weight: 800; letter-spacing: 14px;
        padding-left: 14px; font-family: ui-monospace, Menlo, Consolas, monospace; color: #123c70;
        border: 1.5px solid #e0e8f1; border-radius: 14px; background: #f9fbfe; transition: border-color .2s, box-shadow .2s;
    }
    .code-input:focus { outline: none; border-color: #2869b2; background: #fff; box-shadow: 0 0 0 4px rgba(37, 99, 235, .1); }
    .btn-primary {
        width: 100%; height: 52px; margin-top: 16px; border: 0; border-radius: 12px; cursor: pointer;
        background: linear-gradient(110deg, #123f78, #1761aa); color: #fff; font: 800 14px 'Inter', sans-serif;
        display: flex; align-items: center; justify-content: center; gap: 8px;
        box-shadow: 0 8px 20px rgba(21, 85, 160, .18); transition: transform .2s, box-shadow .2s;
    }
    .btn-primary:hover:not(:disabled) { transform: translateY(-2px); box-shadow: 0 13px 28px rgba(21, 85, 160, .27); }
    .btn-primary:disabled { opacity: .6; cursor: not-allowed; }
    .row-actions { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-top: 16px; flex-wrap: wrap; }
    .link-btn { border: 0; background: none; padding: 0; font: 700 12px 'Inter', sans-serif; color: #1555a0; cursor: pointer; }
    .link-btn:disabled { color: #8ba0b9; cursor: default; }
    .link-btn:hover:not(:disabled) { text-decoration: underline; }
    .expire { font-size: 12px; color: #718096; margin-top: 10px; text-align: center; }
    .foot { margin-top: 24px; padding-top: 18px; border-top: 1px solid #edf1f6; text-align: center; font-size: 12px; color: #8492a6; }
    .foot a { color: #1555a0; font-weight: 700; text-decoration: none; }
    .foot a:hover { text-decoration: underline; }
    @media (max-width: 420px) {
        .otp-head, .otp-body { padding-left: 22px; padding-right: 22px; }
        .stepper span { display: none; }
        .code-input { letter-spacing: 10px; font-size: 24px; }
    }
    @media (prefers-reduced-motion: reduce) { * { animation: none !important; transition: none !important; } }
</style>
</head>
<body>

<main class="otp-card">

    <header class="otp-head">
        <div class="otp-brand">
            <img src="logo-yesnet.png" alt="Logo YESNET" width="46" height="46">
            <strong>YESNET</strong>
        </div>
        <div class="stepper" role="list" aria-label="Tahap pendaftaran">
            <div class="st done" role="listitem"><i>✓</i><span>Data Akun</span></div>
            <div class="bar" aria-hidden="true"></div>
            <div class="st current" role="listitem" aria-current="step"><i>2</i><span>Verifikasi OTP</span></div>
            <div class="bar" aria-hidden="true"></div>
            <div class="st" role="listitem"><i>3</i><span>Selesai</span></div>
        </div>
    </header>

    <section class="otp-body">

        <?php if ($notice): ?>
            <div class="alert alert-success" role="status"><i class="bi bi-check-circle-fill"></i><span><?= e($notice) ?></span></div>
        <?php endif; ?>
        <?php if ($errorMsg): ?>
            <div class="alert alert-error" role="alert"><i class="bi bi-exclamation-triangle-fill"></i><span><?= e($errorMsg) ?></span></div>
        <?php endif; ?>

        <?php if ($customerCid !== ''): ?>
            <div class="cid-info">
                <i class="bi bi-person-badge-fill" aria-hidden="true"></i>
                <span>Customer ID kamu<br><strong><?= e($customerCid) ?></strong></span>
            </div>
        <?php endif; ?>

        <?php if ($stepCode): ?>

            <!-- ============ LANGKAH 2: MASUKKAN KODE ============ -->
            <h1>Masukkan kode OTP</h1>
            <p class="lead">
                Kode <?= OTP_LENGTH ?> digit sudah dikirim via <b><?= e(otp_channel_label($channel)) ?></b>
                ke <b><?= e($masked[$channel]) ?></b>.
                <?= $channel === 'email' ? 'Cek juga folder Spam / Promosi.' : '' ?>
            </p>

            <form method="POST" action="verifikasi_otp.php" id="verifyForm" autocomplete="off">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="verify">
                <label for="code" class="visually-hidden" style="position:absolute;left:-9999px">Kode OTP</label>
                <input type="text" id="code" name="code" class="code-input" inputmode="numeric" pattern="[0-9]*"
                       maxlength="<?= OTP_LENGTH ?>" autocomplete="one-time-code" placeholder="••••••" required autofocus>
                <button type="submit" class="btn-primary" id="verifyBtn" disabled>
                    <i class="bi bi-shield-check"></i> Verifikasi Akun
                </button>
            </form>

            <?php if ($expires > time()): ?>
                <p class="expire">Kode berlaku sampai pukul <b><?= e(date('H:i', $expires)) ?> WIB</b>.</p>
            <?php endif; ?>

            <div class="row-actions">
                <form method="POST" action="verifikasi_otp.php">
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="send">
                    <input type="hidden" name="channel" value="<?= e($channel) ?>">
                    <button type="submit" class="link-btn" id="resendBtn" data-wait="<?= (int) $resendWait ?>" <?= $resendWait > 0 ? 'disabled' : '' ?>>
                        <i class="bi bi-arrow-repeat"></i>
                        <span id="resendText"><?= $resendWait > 0 ? 'Kirim ulang dalam ' . (int) $resendWait . ' dtk' : 'Kirim ulang kode' ?></span>
                    </button>
                </form>
                <form method="POST" action="verifikasi_otp.php">
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="change">
                    <button type="submit" class="link-btn"><i class="bi bi-arrow-left-right"></i> Ganti metode</button>
                </form>
            </div>

        <?php else: ?>

            <!-- ============ LANGKAH 1: PILIH METODE ============ -->
            <h1>Verifikasi akun kamu</h1>
            <p class="lead">
                Halo <b><?= e($nama !== '' ? $nama : 'Pelanggan YESNET') ?></b>, pilih ke mana kode OTP
                <?= OTP_LENGTH ?> digit akan dikirim.
            </p>

            <?php if ($noChannel): ?>
                <div class="alert alert-info" role="status">
                    <i class="bi bi-info-circle-fill"></i>
                    <span>Pengiriman kode OTP sedang tidak tersedia. Silakan hubungi Customer Service YESNET untuk mengaktifkan akun kamu.</span>
                </div>
            <?php endif; ?>

            <div class="methods">
                <?php foreach (['whatsapp', 'email'] as $ch): ?>
                    <form method="POST" action="verifikasi_otp.php">
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="send">
                        <input type="hidden" name="channel" value="<?= e($ch) ?>">
                        <button type="submit" class="method" <?= $available[$ch] ? '' : 'disabled' ?>>
                            <span class="method-icon <?= e($ch) ?>"><i class="bi <?= e($channelIcons[$ch]) ?>"></i></span>
                            <span class="method-text">
                                <strong>Kirim via <?= e(otp_channel_label($ch)) ?></strong>
                                <span><?= $available[$ch] ? e($masked[$ch]) : 'Belum tersedia' ?></span>
                            </span>
                            <i class="bi bi-chevron-right" aria-hidden="true"></i>
                        </button>
                    </form>
                <?php endforeach; ?>
            </div>

        <?php endif; ?>

        <div class="foot">
            Ada kendala? Hubungi Customer Service YESNET · <a href="login.php">Kembali ke login</a>
        </div>
    </section>
</main>

<script>
document.addEventListener('DOMContentLoaded', function () {
    /* Hanya angka, tombol aktif setelah 6 digit */
    const code = document.getElementById('code');
    const verifyBtn = document.getElementById('verifyBtn');
    if (code && verifyBtn) {
        const max = parseInt(code.getAttribute('maxlength'), 10) || 6;
        const sync = function () {
            code.value = code.value.replace(/\D/g, '').slice(0, max);
            verifyBtn.disabled = code.value.length !== max;
        };
        code.addEventListener('input', sync);
        sync();
        document.getElementById('verifyForm').addEventListener('submit', function () {
            verifyBtn.disabled = true;
            verifyBtn.innerHTML = 'Memeriksa kode...';
        });
    }

    /* Hitung mundur kirim ulang */
    const resend = document.getElementById('resendBtn');
    const resendText = document.getElementById('resendText');
    if (resend && resendText) {
        let wait = parseInt(resend.dataset.wait, 10) || 0;
        if (wait > 0) {
            const timer = setInterval(function () {
                wait -= 1;
                if (wait <= 0) {
                    clearInterval(timer);
                    resend.disabled = false;
                    resendText.textContent = 'Kirim ulang kode';
                } else {
                    resendText.textContent = 'Kirim ulang dalam ' + wait + ' dtk';
                }
            }, 1000);
        }
    }

    /* Cegah klik ganda saat mengirim kode */
    document.querySelectorAll('form').forEach(function (form) {
        const action = form.querySelector('[name="action"]');
        if (!action || action.value !== 'send') { return; }
        form.addEventListener('submit', function () {
            const btn = form.querySelector('button');
            if (btn) {
                setTimeout(function () { btn.disabled = true; }, 0);
                const label = btn.querySelector('.method-text span') || btn.querySelector('span');
                if (label) { label.textContent = 'Mengirim kode...'; }
            }
        });
    });
});
</script>
</body>
</html>