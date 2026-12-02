<?php
/*
|--------------------------------------------------------------------------
| YESNET - Lupa / Ubah Password dengan OTP
|--------------------------------------------------------------------------
| 1. Masukkan email, username, atau nomor telepon + pilih kanal (email/WA/SMS)
| 2. Masukkan kode OTP 6 digit (5 menit, sekali pakai, maks 5 percobaan)
| 3. Buat password baru -> disimpan dengan password_hash()
|
| Halaman tidak pernah memberi tahu apakah data yang dimasukkan terdaftar.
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
    error_log('[RESET] Koneksi database tidak ditemukan.');
    http_response_code(500);
    exit('Terjadi kesalahan koneksi database.');
}

$conn->set_charset('utf8mb4');

header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

const RESET_SESSION_MAX_AGE = 1800; // proses reset maksimal 30 menit
const RESET_FORM_WINDOW     = 600;  // form password baru berlaku 10 menit setelah OTP benar

$csrf = yn_csrf('reset');
$channels = otp_channels();
$anyChannel = (bool) array_filter($channels);

$state = $_SESSION['pw_reset'] ?? [];
if (!empty($state['started']) && time() - (int) $state['started'] > RESET_SESSION_MAX_AGE) {
    $state = [];
    unset($_SESSION['pw_reset']);
}

$error = '';
$info = yn_flash('reset') ?? '';
$identitas = '';
$selectedChannel = '';

/*
|--------------------------------------------------------------------------
| HELPER
|--------------------------------------------------------------------------
*/

function resetFindUser(mysqli $conn, string $identitas): ?array
{
    $phones = yn_phone_variants($identitas) ?: ['-', '-', '-'];
    $stmt = $conn->prepare("
        SELECT id, username, nama, email, telephone, status, password
        FROM users
        WHERE email = ? OR username = ? OR telephone IN (?, ?, ?)
        ORDER BY id ASC
        LIMIT 1
    ");
    $email = strtolower($identitas);
    $stmt->bind_param('sssss', $email, $identitas, $phones[0], $phones[1], $phones[2]);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/*
 * Pilih kanal otomatis dari data yang diketik:
 *   email          -> Email
 *   nomor telepon  -> WhatsApp (cadangan: SMS)
 *   username       -> Email (cadangan: WhatsApp, lalu SMS)
 */
function resetAutoChannel(string $identitas, array $channels): array
{
    if (filter_var($identitas, FILTER_VALIDATE_EMAIL)) {
        return ['email', !empty($channels['email']) ? '' : 'Pengiriman OTP lewat email belum aktif. Masukkan nomor telepon/WhatsApp Anda.'];
    }
    if (yn_normalize_phone($identitas) !== '') {
        if (!empty($channels['whatsapp'])) {
            return ['whatsapp', ''];
        }
        if (!empty($channels['sms'])) {
            return ['sms', ''];
        }
        return ['whatsapp', 'Pengiriman OTP lewat WhatsApp belum aktif. Masukkan alamat email Anda.'];
    }
    foreach (['email', 'whatsapp', 'sms'] as $ch) {
        if (!empty($channels[$ch])) {
            return [$ch, ''];
        }
    }
    return ['email', 'Layanan pengiriman OTP belum aktif.'];
}

/* Kirim OTP reset. Selalu "berhasil" dari sudut pandang halaman (anti enumerasi),
   kecuali terkena batas kirim. */
function resetIssue(mysqli $conn, ?array $user, string $channel, string $identityKey): array
{
    $dest = '';
    if ($user && yn_status_active($user['status'])) {
        $dest = $channel === 'email' ? (string) $user['email'] : yn_normalize_phone((string) $user['telephone']);
        if ($channel === 'email' && !filter_var($dest, FILTER_VALIDATE_EMAIL)) {
            $dest = '';
        }
    }
    $realUserId = $dest !== '' ? (int) $user['id'] : null;

    $issued = otp_issue($conn, $realUserId, 'reset_password', $channel, $identityKey . '|' . $channel);
    if (!$issued['ok']) {
        return $issued;
    }
    if ($realUserId !== null && !otp_send($channel, $dest, (string) $user['nama'], $issued['code'], 'reset_password')) {
        error_log('[RESET] Gagal mengirim OTP reset via ' . $channel . ' untuk user id ' . $realUserId);
        $issued['send_failed'] = true;
    }
    $issued['user_id'] = $realUserId;
    return $issued;
}

/*
|--------------------------------------------------------------------------
| PROSES
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = (string) ($_POST['action'] ?? '');

    if (!yn_csrf_check('reset')) {
        $error = 'Sesi halaman tidak valid. Silakan muat ulang halaman.';

    } elseif ($action === 'request') {

        $identitas = trim((string) ($_POST['identitas'] ?? ''));
        [$selectedChannel, $channelError] = resetAutoChannel($identitas, $channels);

        if ($identitas === '' || yn_strlen($identitas) > 120) {
            $error = 'Masukkan email, username, atau nomor telepon yang terdaftar.';
        } elseif ($channelError !== '') {
            $error = $channelError;
        } else {
            try {
                $user = resetFindUser($conn, $identitas);
                $identityKey = 'id:' . strtolower(yn_normalize_phone($identitas) ?: $identitas);
                $r = resetIssue($conn, $user, $selectedChannel, $identityKey);
            } catch (Throwable $ex) {
                error_log('[RESET] Permintaan: ' . $ex->getMessage());
                $r = ['ok' => false, 'error' => 'Terjadi kesalahan sistem. Silakan coba lagi.'];
            }

            if ($r['ok']) {
                $_SESSION['pw_reset'] = [
                    'step'         => 'verify',
                    'started'      => time(),
                    'otp_id'       => $r['id'],
                    'user_id'      => $r['user_id'],
                    'channel'      => $selectedChannel,
                    'identity_key' => $identityKey,
                    'expires'      => $r['expires'],
                    'sent_at'      => time(),
                ];
                yn_flash('reset', 'Jika data cocok dengan akun aktif, kode OTP telah dikirim melalui '
                    . otp_channel_label($selectedChannel)
                    . ($selectedChannel === 'email' ? ' ke alamat email yang terdaftar.' : ' ke nomor yang terdaftar.'));
                yn_redirect('lupa_password.php');
            }
            $error = $r['error'];
        }

    } elseif ($action === 'resend' && ($state['step'] ?? '') === 'verify') {

        try {
            $user = null;
            if (!empty($state['user_id'])) {
                $stmt = $conn->prepare('SELECT id, username, nama, email, telephone, status, password FROM users WHERE id = ? LIMIT 1');
                $uid = (int) $state['user_id'];
                $stmt->bind_param('i', $uid);
                $stmt->execute();
                $user = $stmt->get_result()->fetch_assoc() ?: null;
                $stmt->close();
            }
            $r = resetIssue($conn, $user, (string) $state['channel'], (string) $state['identity_key']);
        } catch (Throwable $ex) {
            error_log('[RESET] Kirim ulang: ' . $ex->getMessage());
            $r = ['ok' => false, 'error' => 'Terjadi kesalahan sistem. Silakan coba lagi.'];
        }

        if ($r['ok']) {
            $_SESSION['pw_reset']['otp_id']  = $r['id'];
            $_SESSION['pw_reset']['user_id'] = $r['user_id'];
            $_SESSION['pw_reset']['expires'] = $r['expires'];
            $_SESSION['pw_reset']['sent_at'] = time();
            yn_flash('reset', 'Kode OTP baru telah dikirim. Kode sebelumnya tidak berlaku lagi.');
            yn_redirect('lupa_password.php');
        }
        $error = $r['error'];

    } elseif ($action === 'verify' && ($state['step'] ?? '') === 'verify') {

        $code = preg_replace('/\D/', '', (string) ($_POST['otp'] ?? ''));
        if ($code === '' && isset($_POST['d']) && is_array($_POST['d'])) {
            /* tanpa JavaScript: gabungkan digit dari 6 kotak */
            $code = preg_replace('/\D/', '', implode('', array_map('strval', $_POST['d'])));
        }

        if (strlen($code) !== OTP_LENGTH) {
            $error = 'Masukkan 6 digit kode OTP.';
        } else {
            try {
                $r = otp_verify($conn, (int) $state['otp_id'], 'reset_password', $code);
            } catch (Throwable $ex) {
                error_log('[RESET] Verifikasi: ' . $ex->getMessage());
                $r = ['status' => 'error'];
            }

            if (($r['status'] ?? '') === 'ok' && !empty($state['user_id']) && (int) $r['user_id'] === (int) $state['user_id']) {
                session_regenerate_id(true);
                $_SESSION['pw_reset']['step'] = 'newpass';
                $_SESSION['pw_reset']['verified_until'] = time() + RESET_FORM_WINDOW;
                yn_flash('reset', 'Kode OTP benar. Silakan buat password baru.');
                yn_redirect('lupa_password.php');
            }
            $error = ($r['status'] ?? '') === 'error' ? 'Terjadi kesalahan sistem. Silakan coba lagi.' : otp_status_message($r);
        }

    } elseif ($action === 'save' && ($state['step'] ?? '') === 'newpass') {

        $new = (string) ($_POST['password_baru'] ?? '');
        $confirm = (string) ($_POST['password_konfirmasi'] ?? '');
        $uid = (int) ($state['user_id'] ?? 0);

        if (time() > (int) ($state['verified_until'] ?? 0) || $uid <= 0) {
            unset($_SESSION['pw_reset']);
            $state = [];
            $error = 'Waktu untuk membuat password baru telah habis. Silakan ulangi permintaan kode OTP.';
        } elseif (($pwError = yn_password_error($new, $confirm)) !== '') {
            $error = $pwError;
        } else {
            try {
                $stmt = $conn->prepare('SELECT password FROM users WHERE id = ? LIMIT 1');
                $stmt->bind_param('i', $uid);
                $stmt->execute();
                $stmt->bind_result($oldHash);
                $stmt->fetch();
                $stmt->close();

                if (password_verify($new, (string) $oldHash)) {
                    $error = 'Password baru tidak boleh sama dengan password lama.';
                } else {
                    $hash = password_hash($new, PASSWORD_DEFAULT);
                    $stmt = $conn->prepare('UPDATE users SET password = ? WHERE id = ? LIMIT 1');
                    $stmt->bind_param('si', $hash, $uid);
                    $stmt->execute();
                    $stmt->close();

                    /* Kode reset lain yang masih berlaku dibatalkan */
                    $now = yn_now();
                    $stmt = $conn->prepare("UPDATE otp_verifikasi SET expires_at = ? WHERE user_id = ? AND tujuan = 'reset_password' AND used_at IS NULL");
                    $stmt->bind_param('si', $now, $uid);
                    $stmt->execute();
                    $stmt->close();

                    /* Sesi saat ini dibersihkan; sesi lain dibatalkan lewat yn_session_guard() */
                    $_SESSION = [];
                    session_regenerate_id(true);
                    $_SESSION['login_success'] = 'Password berhasil diubah. Silakan login dengan password baru Anda.';
                    yn_redirect('login.php');
                }
            } catch (Throwable $ex) {
                error_log('[RESET] Simpan password: ' . $ex->getMessage());
                $error = 'Password gagal disimpan. Silakan coba lagi.';
            }
        }

    } elseif ($action === 'restart') {

        unset($_SESSION['pw_reset']);
        yn_redirect('lupa_password.php');

    } else {
        $error = 'Permintaan tidak valid. Silakan ulangi.';
    }

    $state = $_SESSION['pw_reset'] ?? [];
}

$step = $state['step'] ?? 'identify';
if ($step === 'newpass' && time() > (int) ($state['verified_until'] ?? 0)) {
    unset($_SESSION['pw_reset']);
    $step = 'identify';
    $error = $error ?: 'Waktu untuk membuat password baru telah habis. Silakan ulangi.';
}

$expires  = (int) ($state['expires'] ?? 0);
$cooldown = (int) ($state['sent_at'] ?? 0) + OTP_RESEND_COOLDOWN;
$channelNow = (string) ($state['channel'] ?? '');
$stepIndex = ['identify' => 1, 'verify' => 2, 'newpass' => 3][$step];

?>
<!DOCTYPE html>
<html lang="id">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">

<title>Lupa Password | YESNET</title>

<link rel="icon" type="image/png" href="logo-yesnet.png">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<link href="assets/css/auth.css?v=<?= (int) @filemtime(__DIR__ . '/assets/css/auth.css') ?>" rel="stylesheet">

</head>

<body data-now="<?= time() ?>">

<div class="page-background" aria-hidden="true">
    <div class="parallax-layer l1"><div class="circle circle-one"></div></div>
    <div class="parallax-layer l2"><div class="circle circle-two"></div></div>
    <div class="parallax-layer l3"><div class="circle circle-three"></div></div>
</div>

<a href="login.php" class="back-button" data-transition>
    <i class="bi bi-arrow-left"></i>
    <span>Kembali ke Login</span>
</a>

<main class="auth-wrapper">

    <div class="auth-container single">

        <section class="auth-card">

            <div class="mini-logo"><img src="logo-yesnet.png" alt="Logo YESNET"></div>

            <div class="stepper" aria-label="Tahap reset password">
                <?php foreach ([1 => 'Identitas', 2 => 'Kode OTP', 3 => 'Password Baru'] as $n => $label): ?>
                    <?php if ($n > 1): ?><div class="bar <?= $stepIndex >= $n ? 'fill' : '' ?>"></div><?php endif; ?>
                    <div class="st <?= $stepIndex > $n ? 'done' : ($stepIndex === $n ? 'current' : '') ?>">
                        <i><?= $stepIndex > $n ? '<i class="bi bi-check"></i>' : $n ?></i><span><?= $label ?></span>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="auth-header">
                <?php if ($step === 'identify'): ?>
                    <h2>Lupa Password?</h2>
                    <p>Masukkan email atau nomor telepon akun Anda. Kode OTP otomatis dikirim ke email atau WhatsApp sesuai data yang Anda isi.</p>
                <?php elseif ($step === 'verify'): ?>
                    <h2>Masukkan Kode OTP</h2>
                    <p>Periksa <?= $channelNow === 'email' ? 'kotak masuk email (juga folder Spam)' : e(otp_channel_label($channelNow)) ?> Anda, lalu ketik 6 digit kodenya.</p>
                <?php else: ?>
                    <h2>Buat Password Baru</h2>
                    <p>Gunakan minimal <?= PASSWORD_MIN_LENGTH ?> karakter dengan kombinasi huruf dan angka.</p>
                <?php endif; ?>
            </div>

            <div class="alert alert-danger" id="formError" role="alert" <?= $error !== '' ? '' : 'hidden' ?>>
                <i class="bi bi-exclamation-triangle-fill"></i><span data-msg><?= e($error) ?></span>
            </div>

            <?php if ($info !== '' && $error === ''): ?>
                <div class="alert alert-success" role="status"><i class="bi bi-check-circle-fill"></i><span><?= e($info) ?></span></div>
            <?php endif; ?>

            <?php if ($step === 'identify'): ?>

                <?php if (!$anyChannel): ?>
                    <div class="alert alert-warning"><i class="bi bi-tools"></i><span>Layanan pengiriman OTP belum dikonfigurasi. Hubungi admin YESNET untuk reset password.</span></div>
                <?php endif; ?>

                <form method="POST" action="lupa_password.php" data-loading data-validate novalidate>
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="request">

                    <div class="form-group">
                        <label for="identitas" class="auth-label">Email / Username / No. Telepon</label>
                        <div class="input-wrapper">
                            <i class="bi bi-person-vcard input-icon"></i>
                            <input type="text" id="identitas" name="identitas" class="form-control" placeholder="nama@email.com atau 081234567890"
                                value="<?= e($identitas) ?>" maxlength="120" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus
                                data-autochannel="channelAuto">
                        </div>
                    </div>

                    <div class="channel-auto" id="channelAuto" aria-live="polite"
                        data-email="<?= !empty($channels['email']) ? '1' : '0' ?>"
                        data-whatsapp="<?= !empty($channels['whatsapp']) ? '1' : '0' ?>"
                        data-sms="<?= !empty($channels['sms']) ? '1' : '0' ?>">
                        <span class="ca-item" data-ch="email"><i class="bi bi-envelope-fill"></i><span><b>Email</b> → kode dikirim ke email<?= empty($channels['email']) ? ' <em>(belum aktif)</em>' : '' ?></span></span>
                        <span class="ca-item wa" data-ch="whatsapp"><i class="bi bi-whatsapp"></i><span><b>No. telepon</b> → kode dikirim ke WhatsApp<?= empty($channels['whatsapp']) && empty($channels['sms']) ? ' <em>(belum aktif)</em>' : '' ?></span></span>
                    </div>

                    <button type="submit" class="auth-btn" data-loading-text="Mengirim kode..." <?= $anyChannel ? '' : 'disabled' ?>>
                        <i class="bi bi-send"></i> Kirim Kode OTP
                    </button>
                </form>

                <div class="foot-text">Sudah ingat password? <a href="login.php" data-transition>Kembali ke login</a></div>

            <?php elseif ($step === 'verify'): ?>

                <div class="otp-target">
                    <i class="bi <?= $channelNow === 'email' ? 'bi-envelope-fill' : ($channelNow === 'whatsapp' ? 'bi-whatsapp' : 'bi-chat-dots-fill') ?>"></i>
                    <span>Metode: <b><?= e(otp_channel_label($channelNow)) ?></b>. Kode tidak masuk? Pastikan data yang Anda masukkan sudah benar.</span>
                </div>

                <form method="POST" action="lupa_password.php" id="otpForm" data-loading>
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="verify">
                    <input type="hidden" name="otp" id="otpValue">

                    <label class="auth-label" for="otp1">Kode OTP</label>
                    <div class="otp-boxes<?= $error !== '' ? ' error' : '' ?>" data-target="otpValue">
                        <?php for ($k = 1; $k <= OTP_LENGTH; $k++): ?>
                            <input type="text" id="otp<?= $k ?>" name="d[]" inputmode="numeric" pattern="[0-9]*" maxlength="<?= $k === 1 ? OTP_LENGTH : 1 ?>"
                                aria-label="Digit <?= $k ?>" style="--i:<?= $k ?>" <?= $k === 1 ? 'autocomplete="one-time-code" autofocus' : 'autocomplete="off"' ?>>
                        <?php endfor; ?>
                    </div>

                    <div class="otp-meta">
                        <div class="countdown" data-expires="<?= $expires ?>" data-total="<?= OTP_TTL ?>" data-disable="verifyBtn">
                            <div class="ring"><svg viewBox="0 0 44 44"><circle class="track" cx="22" cy="22" r="19" pathLength="100"/><circle class="prog" cx="22" cy="22" r="19" pathLength="100"/></svg><span class="t">--:--</span></div>
                            <span class="cd-label">Kode berlaku hingga waktu habis.</span>
                        </div>
                    </div>

                    <button type="submit" class="auth-btn" id="verifyBtn" data-loading-text="Memverifikasi...">
                        <i class="bi bi-shield-check"></i> Verifikasi Kode
                    </button>
                </form>

                <div style="display:flex;gap:10px;margin-top:12px">
                    <form method="POST" action="lupa_password.php" style="flex:1" data-loading>
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="resend">
                        <button type="submit" class="resend-btn" style="width:100%;justify-content:center;min-height:44px" data-cooldown-until="<?= $cooldown ?>">
                            <i class="bi bi-arrow-repeat"></i><span class="rs-label">Kirim ulang</span>
                        </button>
                    </form>
                    <form method="POST" action="lupa_password.php" style="flex:1">
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="restart">
                        <button type="submit" class="resend-btn" style="width:100%;justify-content:center;min-height:44px">
                            <i class="bi bi-arrow-counterclockwise"></i><span>Ubah data</span>
                        </button>
                    </form>
                </div>

            <?php else: ?>

                <form method="POST" action="lupa_password.php" data-loading data-validate novalidate>
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="save">

                    <div class="form-group">
                        <label for="password_baru" class="auth-label">Password baru</label>
                        <div class="input-wrapper">
                            <i class="bi bi-lock input-icon"></i>
                            <input type="password" id="password_baru" name="password_baru" class="form-control" placeholder="Minimal <?= PASSWORD_MIN_LENGTH ?> karakter"
                                required minlength="<?= PASSWORD_MIN_LENGTH ?>" maxlength="72" autocomplete="new-password" autofocus
                                data-strength="strengthBars" data-strength-label="strengthLabel" data-caps="capsWarn"
                                pattern="(?=.*[A-Za-z])(?=.*[0-9]).{8,72}" data-msg="Password minimal 8 karakter dengan kombinasi huruf dan angka.">
                            <button type="button" class="password-toggle" data-target="password_baru" aria-label="Tampilkan password"><i class="bi bi-eye"></i></button>
                        </div>
                        <div class="strength-bars" id="strengthBars" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
                        <div class="input-hint" id="strengthLabel">Minimal 8 karakter, kombinasi huruf dan angka.</div>
                        <div class="caps-warn" id="capsWarn" hidden><i class="bi bi-capslock-fill"></i> Caps Lock aktif</div>
                    </div>

                    <div class="form-group">
                        <label for="password_konfirmasi" class="auth-label">Konfirmasi password baru</label>
                        <div class="input-wrapper">
                            <i class="bi bi-shield-lock input-icon"></i>
                            <input type="password" id="password_konfirmasi" name="password_konfirmasi" class="form-control" placeholder="Ketik ulang password baru"
                                required minlength="<?= PASSWORD_MIN_LENGTH ?>" maxlength="72" autocomplete="new-password"
                                data-match="password_baru" data-match-hint="matchHint">
                            <button type="button" class="password-toggle" data-target="password_konfirmasi" aria-label="Tampilkan password"><i class="bi bi-eye"></i></button>
                        </div>
                        <div class="input-hint" id="matchHint">Masukkan ulang password yang sama.</div>
                    </div>

                    <button type="submit" class="auth-btn" data-loading-text="Menyimpan password...">
                        <i class="bi bi-check2-circle"></i> Simpan Password Baru
                    </button>
                </form>

            <?php endif; ?>

            <div class="security-text">
                <i class="bi bi-shield-lock-fill"></i>
                OTP berlaku <?= OTP_TTL / 60 ?> menit &amp; sekali pakai. Jangan bagikan kode kepada siapa pun.
            </div>

        </section>

    </div>

</main>

<script src="assets/js/auth.js?v=<?= (int) @filemtime(__DIR__ . '/assets/js/auth.js') ?>" defer></script>

</body>
</html>