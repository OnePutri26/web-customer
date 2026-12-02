<?php
/*
|--------------------------------------------------------------------------
| YESNET - Verifikasi OTP akun baru
|--------------------------------------------------------------------------
| Dibuka setelah register.php, atau dari login.php ketika akun belum
| diverifikasi. Akun baru bisa dipakai setelah kode OTP benar.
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
    error_log('[OTP] Koneksi database tidak ditemukan.');
    http_response_code(500);
    exit('Terjadi kesalahan koneksi database.');
}

$conn->set_charset('utf8mb4');

header('X-Frame-Options: DENY');
header('Cache-Control: no-store');

const OTP_SESSION_MAX_AGE = 7200; // sesi verifikasi berlaku 2 jam

/*
|--------------------------------------------------------------------------
| SESI VERIFIKASI
|--------------------------------------------------------------------------
*/

$state = $_SESSION['otp_register'] ?? null;

if (!is_array($state) || empty($state['user_id']) || time() - (int)($state['started'] ?? 0) > OTP_SESSION_MAX_AGE) {
    unset($_SESSION['otp_register']);
    $_SESSION['login_error'] = 'Sesi verifikasi berakhir. Silakan login dengan akun Anda untuk melanjutkan verifikasi OTP.';
    yn_redirect('login.php');
}

$userId = (int) $state['user_id'];

$stmt = $conn->prepare('SELECT id, username, nama, email, telephone, role, status, password FROM users WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $userId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    unset($_SESSION['otp_register']);
    yn_redirect('register.php');
}

if (!otp_registration_pending($conn, $userId)) {
    unset($_SESSION['otp_register']);
    $_SESSION['login_success'] = 'Akun Anda sudah terverifikasi. Silakan login.';
    yn_redirect('login.php');
}

/*
|--------------------------------------------------------------------------
| DATA TAMPILAN
|--------------------------------------------------------------------------
*/

$csrf = yn_csrf('otp');
$channels = otp_channels();
$destinations = [
    'email'    => (string) $user['email'],
    'whatsapp' => yn_normalize_phone((string) $user['telephone']),
    'sms'      => yn_normalize_phone((string) $user['telephone']),
];
$masked = [
    'email'    => yn_mask_email($destinations['email']),
    'whatsapp' => yn_mask_phone($destinations['whatsapp']),
    'sms'      => yn_mask_phone($destinations['sms']),
];

$error = '';
$info = yn_flash('otp') ?? '';
$view = !empty($state['otp_id']) ? 'verify' : 'choose';
$successRedirect = '';

/*
|--------------------------------------------------------------------------
| KIRIM OTP
|--------------------------------------------------------------------------
*/

function sendRegisterOtp(mysqli $conn, array $user, string $channel, array $destinations): array
{
    $to = $destinations[$channel] ?? '';
    if ($to === '') {
        return ['ok' => false, 'error' => 'Data ' . otp_channel_label($channel) . ' pada akun Anda tidak valid. Pilih metode lain.'];
    }
    $issued = otp_issue($conn, (int) $user['id'], 'register', $channel, $channel . '|' . $to);
    if (!$issued['ok']) {
        return $issued;
    }
    if (!otp_send($channel, $to, (string) $user['nama'], $issued['code'], 'register')) {
        return ['ok' => false, 'error' => 'Kode OTP gagal dikirim melalui ' . otp_channel_label($channel) . '. Coba beberapa saat lagi atau pilih metode lain.'];
    }
    return $issued;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = (string) ($_POST['action'] ?? '');

    if (!yn_csrf_check('otp')) {
        $error = 'Sesi halaman tidak valid. Silakan muat ulang halaman.';

    } elseif ($action === 'send' || $action === 'resend') {

        $channel = $action === 'resend' ? (string) ($state['channel'] ?? '') : (string) ($_POST['channel'] ?? '');

        if (empty($channels[$channel])) {
            $error = 'Pilih metode pengiriman kode yang tersedia.';
        } else {
            try {
                $r = sendRegisterOtp($conn, $user, $channel, $destinations);
            } catch (Throwable $ex) {
                error_log('[OTP] Register kirim: ' . $ex->getMessage());
                $r = ['ok' => false, 'error' => 'Terjadi kesalahan sistem saat mengirim kode.'];
            }

            if ($r['ok']) {
                $_SESSION['otp_register']['otp_id']  = $r['id'];
                $_SESSION['otp_register']['channel'] = $channel;
                $_SESSION['otp_register']['expires'] = $r['expires'];
                $_SESSION['otp_register']['sent_at'] = time();
                yn_flash('otp', 'Kode OTP telah dikirim melalui ' . otp_channel_label($channel) . ' ke ' . $masked[$channel] . '.');
                yn_redirect('verifikasi_otp.php');
            }
            $error = $r['error'];
        }

    } elseif ($action === 'change') {

        unset($_SESSION['otp_register']['otp_id'], $_SESSION['otp_register']['channel'], $_SESSION['otp_register']['expires']);
        yn_redirect('verifikasi_otp.php');

    } elseif ($action === 'verify') {

        $code = preg_replace('/\D/', '', (string) ($_POST['otp'] ?? ''));
        $otpId = (int) ($state['otp_id'] ?? 0);

        if ($otpId <= 0) {
            $error = 'Kirim kode OTP terlebih dahulu.';
        } elseif (strlen($code) !== OTP_LENGTH) {
            $error = 'Masukkan 6 digit kode OTP.';
        } else {
            try {
                $r = otp_verify($conn, $otpId, 'register', $code);
            } catch (Throwable $ex) {
                error_log('[OTP] Register verifikasi: ' . $ex->getMessage());
                $r = ['status' => 'error'];
                $error = 'Terjadi kesalahan sistem. Silakan coba lagi.';
            }

            if (($r['status'] ?? '') === 'ok' && (int) $r['user_id'] === $userId) {

                /* AKTIFKAN AKUN */
                try {
                    $conn->begin_transaction();
                    $active = (int) otp_config()['status_active'];
                    $stmt = $conn->prepare('UPDATE users SET status = ? WHERE id = ? LIMIT 1');
                    $stmt->bind_param('ii', $active, $userId);
                    $stmt->execute();
                    $stmt->close();
                    otp_complete_registration($conn, $userId);
                    $conn->commit();

                    $stmt = $conn->prepare('SELECT id, status_langganan FROM customers WHERE user_id = ? LIMIT 1');
                    $stmt->bind_param('i', $userId);
                    $stmt->execute();
                    $cust = $stmt->get_result()->fetch_assoc() ?: [];
                    $stmt->close();

                    $paketId = (int) ($state['paket_id'] ?? ($_SESSION['flow']['paket_id'] ?? 0));

                    /* LOGIN OTOMATIS (sama seperti alur register sebelumnya) */
                    session_regenerate_id(true);
                    unset($_SESSION['otp_register'], $_SESSION['csrf_otp']);

                    $_SESSION['user_id']          = $userId;
                    $_SESSION['customer_id']      = (int) ($cust['id'] ?? 0);
                    $_SESSION['username']         = $user['username'];
                    $_SESSION['nama']             = $user['nama'];
                    $_SESSION['email']            = $user['email'];
                    $_SESSION['telephone']        = $user['telephone'];
                    $_SESSION['role']             = strtolower(trim((string) ($user['role'] ?: 'customer')));
                    $_SESSION['user_status']      = $active;
                    $_SESSION['status_langganan'] = $cust['status_langganan'] ?? 'belum_berlangganan';
                    $_SESSION['pw_fp']            = yn_password_fingerprint((string) $user['password']);

                    $successRedirect = ($paketId > 0 && !empty($_SESSION['flow']['tersedia'])) ? 'verifikasi.php' : 'coverage.php';
                    $view = 'success';

                } catch (Throwable $ex) {
                    try { $conn->rollback(); } catch (Throwable $ignored) {}
                    error_log('[OTP] Aktivasi akun: ' . $ex->getMessage());
                    $error = 'Kode benar, tetapi akun gagal diaktifkan. Silakan hubungi admin YESNET.';
                }

            } elseif ($error === '') {
                $error = otp_status_message($r);
            }
        }
    }

    if ($view !== 'success') {
        $state = $_SESSION['otp_register'] ?? $state;
        $view = !empty($state['otp_id']) ? 'verify' : 'choose';
    }
}

$sentAt   = (int) ($state['sent_at'] ?? 0);
$expires  = (int) ($state['expires'] ?? 0);
$channel  = (string) ($state['channel'] ?? '');
$cooldown = $sentAt + OTP_RESEND_COOLDOWN;
$anyChannel = (bool) array_filter($channels);

?>
<!DOCTYPE html>
<html lang="id">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex">

<title>Verifikasi OTP | YESNET</title>

<link rel="icon" type="image/png" href="logo-yesnet.png">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<link href="assets/css/yesnet-auth.css?v=<?= (int) @filemtime(__DIR__ . '/assets/css/yesnet-auth.css') ?>" rel="stylesheet">

</head>

<body data-now="<?= time() ?>">

<div class="page-background" aria-hidden="true">
    <div class="parallax-layer l1"><div class="circle circle-one"></div></div>
    <div class="parallax-layer l2"><div class="circle circle-two"></div></div>
    <div class="parallax-layer l3"><div class="circle circle-three"></div></div>
</div>

<?php if ($view !== 'success'): ?>
<a href="login.php" class="back-button" data-transition>
    <i class="bi bi-arrow-left"></i>
    <span>Login</span>
</a>
<?php endif; ?>

<main class="auth-wrapper">

    <div class="auth-container medium">

        <!-- PANEL KIRI -->

        <section class="auth-info">
            <div class="info-content">

                <div class="wifi-icon">
                    <img src="logo-yesnet.png" alt="Logo YESNET">
                </div>

                <h1>Verifikasi<br><span>Akun Anda</span></h1>

                <p class="lead">
                    Demi keamanan, akun YESNET baru perlu diverifikasi dengan kode OTP
                    sebelum dapat digunakan.
                </p>

                <ol class="flow-steps">
                    <li class="done" style="--i:0"><span class="num"><i class="bi bi-check-lg"></i></span><div><b>Data akun tersimpan</b><small>Halo, <?= e($user['nama']) ?>.</small></div></li>
                    <li class="<?= $view === 'success' ? 'done' : 'current' ?>" style="--i:1"><span class="num"><?= $view === 'success' ? '<i class="bi bi-check-lg"></i>' : '2' ?></span><div><b>Verifikasi OTP</b><small>Kode 6 digit, berlaku <?= OTP_TTL / 60 ?> menit.</small></div></li>
                    <li class="<?= $view === 'success' ? 'done' : '' ?>" style="--i:2"><span class="num"><?= $view === 'success' ? '<i class="bi bi-check-lg"></i>' : '3' ?></span><div><b>Akun aktif</b><small>Lanjutkan cek coverage &amp; pilih paket.</small></div></li>
                </ol>

            </div>
        </section>

        <!-- PANEL KANAN -->

        <section class="auth-card">

            <div class="stepper" aria-label="Tahap pendaftaran">
                <div class="st done"><i><i class="bi bi-check"></i></i><span>Data Akun</span></div>
                <div class="bar fill"></div>
                <div class="st <?= $view === 'success' ? 'done' : 'current' ?>"><i><?= $view === 'success' ? '<i class="bi bi-check"></i>' : '2' ?></i><span>Verifikasi OTP</span></div>
                <div class="bar <?= $view === 'success' ? 'fill' : '' ?>"></div>
                <div class="st <?= $view === 'success' ? 'done' : '' ?>"><i><?= $view === 'success' ? '<i class="bi bi-check"></i>' : '3' ?></i><span>Selesai</span></div>
            </div>

            <?php if ($view === 'success'): ?>

                <div class="success-view" data-redirect="<?= e($successRedirect) ?>" data-delay="3400">
                    <div class="success-mark" aria-hidden="true">
                        <svg viewBox="0 0 100 100"><circle class="c" cx="50" cy="50" r="45"/><path class="k" d="M30 52 L45 66 L71 38"/></svg>
                    </div>
                    <h2>Verifikasi Berhasil!</h2>
                    <p>Akun <strong><?= e($user['username']) ?></strong> sudah aktif.<br>Mengarahkan Anda ke langkah berikutnya...</p>
                    <div class="redirect-bar"><i></i></div>
                    <p style="margin-top:14px"><a href="<?= e($successRedirect) ?>" class="foot-text" style="color:#1555a0;font-weight:800">Lanjutkan sekarang &rarr;</a></p>
                </div>

            <?php else: ?>

                <div class="auth-header">
                    <h2><?= $view === 'verify' ? 'Masukkan Kode OTP' : 'Pilih Metode Verifikasi' ?></h2>
                    <p>
                        <?= $view === 'verify'
                            ? 'Ketik 6 digit kode yang kami kirim. Kode hanya bisa digunakan satu kali.'
                            : 'Kami akan mengirim kode OTP 6 digit untuk memastikan email atau nomor Anda aktif.' ?>
                    </p>
                </div>

                <div class="alert alert-danger" id="formError" role="alert" <?= $error !== '' ? '' : 'hidden' ?>>
                    <i class="bi bi-exclamation-triangle-fill"></i><span data-msg><?= e($error) ?></span>
                </div>

                <?php if ($info !== '' && $error === ''): ?>
                    <div class="alert alert-success" role="status"><i class="bi bi-check-circle-fill"></i><span><?= e($info) ?></span></div>
                <?php endif; ?>

                <?php if ($view === 'choose'): ?>

                    <?php if (!$anyChannel): ?>
                        <div class="alert alert-warning"><i class="bi bi-tools"></i><span>Layanan pengiriman OTP belum dikonfigurasi. Hubungi admin YESNET untuk aktivasi akun.</span></div>
                    <?php endif; ?>

                    <form method="POST" action="verifikasi_otp.php" data-loading>
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="send">

                        <div class="channel-list" role="radiogroup" aria-label="Metode pengiriman OTP">
                            <?php
                            $opts = [
                                'email'    => ['bi-envelope-fill', 'Email', ''],
                                'whatsapp' => ['bi-whatsapp', 'WhatsApp', 'wa'],
                                'sms'      => ['bi-chat-dots-fill', 'SMS', 'sms'],
                            ];
                            $first = true; $i = 0;
                            foreach ($opts as $key => [$icon, $label, $cls]):
                                $enabled = !empty($channels[$key]) && $masked[$key] !== '';
                            ?>
                            <label class="channel-option <?= $cls ?><?= $enabled ? '' : ' disabled' ?>" style="--i:<?= $i++ ?>">
                                <input type="radio" name="channel" value="<?= $key ?>" <?= $enabled ? '' : 'disabled' ?> <?= $enabled && $first ? 'checked' : '' ?>>
                                <span class="ci"><i class="bi <?= $icon ?>"></i></span>
                                <span><b><?= $label ?></b><small><?= $enabled ? 'Kirim ke ' . e($masked[$key]) : 'Belum tersedia' ?></small></span>
                                <span class="check"><i class="bi bi-check"></i></span>
                            </label>
                            <?php if ($enabled) { $first = false; } endforeach; ?>
                        </div>

                        <button type="submit" class="auth-btn" data-loading-text="Mengirim kode..." <?= $anyChannel ? '' : 'disabled' ?>>
                            <i class="bi bi-send"></i> Kirim Kode OTP
                        </button>
                    </form>

                <?php else: ?>

                    <div class="otp-target">
                        <i class="bi <?= $channel === 'email' ? 'bi-envelope-fill' : ($channel === 'whatsapp' ? 'bi-whatsapp' : 'bi-chat-dots-fill') ?>"></i>
                        <span>Kode dikirim via <b><?= e(otp_channel_label($channel)) ?></b> ke <b><?= e($masked[$channel] ?? '') ?></b></span>
                    </div>

                    <form method="POST" action="verifikasi_otp.php" id="otpForm" data-loading>
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="verify">
                        <input type="hidden" name="otp" id="otpValue">

                        <label class="auth-label" for="otp1">Kode OTP</label>
                        <div class="otp-boxes<?= $error !== '' ? ' error' : '' ?>" data-target="otpValue">
                            <?php for ($k = 1; $k <= OTP_LENGTH; $k++): ?>
                                <input type="text" id="otp<?= $k ?>" inputmode="numeric" pattern="[0-9]*" maxlength="<?= $k === 1 ? OTP_LENGTH : 1 ?>"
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
                            <i class="bi bi-shield-check"></i> Verifikasi &amp; Aktifkan Akun
                        </button>
                    </form>

                    <div style="display:flex;gap:10px;margin-top:12px">
                        <form method="POST" action="verifikasi_otp.php" style="flex:1" data-loading>
                            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="resend">
                            <button type="submit" class="resend-btn" style="width:100%;justify-content:center;min-height:44px" data-cooldown-until="<?= $cooldown ?>">
                                <i class="bi bi-arrow-repeat"></i><span class="rs-label">Kirim ulang</span>
                            </button>
                        </form>
                        <form method="POST" action="verifikasi_otp.php" style="flex:1">
                            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="change">
                            <button type="submit" class="resend-btn" style="width:100%;justify-content:center;min-height:44px">
                                <i class="bi bi-arrow-left-right"></i><span>Ganti metode</span>
                            </button>
                        </form>
                    </div>

                <?php endif; ?>

                <div class="foot-text">
                    Salah memasukkan data? <a href="https://wa.me/6285604145030" target="_blank" rel="noopener">Hubungi admin YESNET</a>
                </div>

            <?php endif; ?>

            <div class="security-text">
                <i class="bi bi-shield-lock-fill"></i>
                Kode OTP berlaku <?= OTP_TTL / 60 ?> menit, sekali pakai, maks. <?= OTP_MAX_ATTEMPTS ?>x percobaan.
            </div>

        </section>

    </div>

</main>

<script src="assets/js/yesnet-auth.js?v=<?= (int) @filemtime(__DIR__ . '/assets/js/yesnet-auth.js') ?>" defer></script>

</body>
</html>