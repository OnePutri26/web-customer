<?php

session_start();

date_default_timezone_set('Asia/Jakarta');

/*
|--------------------------------------------------------------------------
| ERROR HANDLING
|--------------------------------------------------------------------------
| Error dicatat ke log server, tidak ditampilkan kepada pengunjung.
*/

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/*
|--------------------------------------------------------------------------
| DATABASE & LIBRARY OTP
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/otp.php';
require_once __DIR__ . '/config/cid.php';

if (!isset($conn) || !($conn instanceof mysqli)) {
    error_log('[REGISTER] Koneksi database tidak ditemukan.');
    http_response_code(500);
    exit('Terjadi kesalahan koneksi database.');
}

$conn->set_charset('utf8mb4');

/*
|--------------------------------------------------------------------------
| ALUR BERLANGGANAN
|--------------------------------------------------------------------------
| 1. register.php (isi biodata)  2. coverage.php  3. coverage_hasil.php
| 4. paket.php  5. detail_paket.php  6. verifikasi.php  7. pembayaran.php
|
| 8. login -> dashboard (login dilakukan SETELAH pembayaran)
|
| Customer yang sudah login, atau pelanggan yang biodatanya sudah tersimpan
| di sesi ini, tidak perlu mengisi biodata lagi: langsung ke cek coverage.
| Data diri masih bisa diperbaiki di verifikasi.php.
*/
if (
    (
        (int) ($_SESSION['user_id'] ?? 0) > 0
        && strtolower(trim((string) ($_SESSION['role'] ?? ''))) === 'customer'
    )
    || (int) ($_SESSION['flow_user_id'] ?? 0) > 0
) {
    header('Location: coverage.php');
    exit;
}

header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$csrf = yn_csrf('register');

/*
|--------------------------------------------------------------------------
| ASSET (CSS/JS) + CACHE BUSTING
|--------------------------------------------------------------------------
| Versi diambil dari waktu modifikasi file. Jika file tidak ditemukan,
| dicatat ke log server agar mudah dilacak (penyebab halaman tampil
| polos tanpa styling).
*/

function registerAsset(string $relativePath): string
{
    $fullPath = __DIR__ . '/' . ltrim($relativePath, '/');

    if (!is_file($fullPath)) {
        error_log('[REGISTER] Asset tidak ditemukan: ' . $fullPath);
        return $relativePath;
    }

    return $relativePath . '?v=' . (int) filemtime($fullPath);
}

/*
|--------------------------------------------------------------------------
| FORM DEFAULT
|--------------------------------------------------------------------------
*/

$error = '';

$nama = '';
$username = '';
$email = '';
$telephone = '';
$nik = '';
$alamat = '';

$paketId = isset($_SESSION['flow']['paket_id'])
    ? (int)$_SESSION['flow']['paket_id']
    : 0;

/*
|--------------------------------------------------------------------------
| CEK PAKET DARI SESSION
|--------------------------------------------------------------------------
*/

function registerPaketValid(mysqli $conn, int $paketId): bool
{
    if ($paketId <= 0) {
        return false;
    }
    try {
        $stmt = $conn->prepare('SELECT id FROM paket_wifi WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $paketId);
        $stmt->execute();
        $stmt->bind_result($found);
        $ok = (bool) $stmt->fetch();
        $stmt->close();
        return $ok;
    } catch (Throwable $ex) {
        error_log('[REGISTER] Cek paket: ' . $ex->getMessage());
        return false;
    }
}

if (!registerPaketValid($conn, $paketId)) {
    $paketId = 0;
}

/*
|--------------------------------------------------------------------------
| HELPER CEK DUPLIKAT
|--------------------------------------------------------------------------
| Mengembalikan id user pemilik data (0 jika belum dipakai).
*/

function registerFindUser(mysqli $conn, string $sql, array $values): int
{
    $stmt = $conn->prepare($sql);
    $stmt->bind_param(str_repeat('s', count($values)), ...$values);
    $stmt->execute();
    $stmt->bind_result($id);
    $found = $stmt->fetch() ? (int) $id : 0;
    $stmt->close();
    return $found;
}

/*
|--------------------------------------------------------------------------
| PROSES REGISTRASI
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $nama = trim(preg_replace('/\s+/', ' ', (string)($_POST['nama'] ?? '')));
    $username = trim((string)($_POST['username'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $telephoneInput = trim((string)($_POST['telephone'] ?? ''));
    $telephone = $telephoneInput;

    $password = (string)($_POST['password'] ?? '');
    $passwordConfirm = (string)($_POST['password_confirm'] ?? '');

    $nik = preg_replace('/\D/', '', (string)($_POST['nik'] ?? ''));
    $alamat = trim((string)($_POST['alamat'] ?? ''));

    if (isset($_POST['paket_id']) && registerPaketValid($conn, (int)$_POST['paket_id'])) {
        $paketId = (int)$_POST['paket_id'];
    }

    $telephoneNormal = yn_normalize_phone($telephoneInput);

    /*
    |--------------------------------------------------------------------------
    | VALIDASI SERVER-SIDE
    |--------------------------------------------------------------------------
    */

    if (!yn_csrf_check('register')) {
        $error = 'Sesi pendaftaran tidak valid. Silakan muat ulang halaman.';

    } elseif ($nama === '' || mb_strlen($nama) < 3 || mb_strlen($nama) > 100) {
        $error = 'Nama lengkap wajib diisi (3-100 karakter).';

    } elseif (!preg_match("/^[\p{L} .,'-]+$/u", $nama)) {
        $error = 'Nama lengkap hanya boleh berisi huruf, spasi, titik, koma, atau tanda petik.';

    } elseif (!preg_match('/^[a-zA-Z0-9._-]{4,50}$/', $username)) {
        $error = 'Username harus 4-50 karakter dan hanya menggunakan huruf, angka, titik, minus, atau garis bawah.';

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) {
        $error = 'Format email tidak valid.';

    } elseif ($telephoneNormal === '') {
        $error = 'Nomor telepon/WhatsApp tidak valid. Gunakan nomor Indonesia, contoh 081234567890.';

    } elseif (($pwError = yn_password_error($password, $passwordConfirm)) !== '') {
        $error = $pwError;

    } elseif (!preg_match('/^[0-9]{16}$/', $nik)) {
        $error = 'NIK wajib 16 digit angka.';

    } elseif (mb_strlen($alamat) < 10) {
        $error = 'Alamat lengkap wajib diisi (minimal 10 karakter).';

    } elseif (mb_strlen($alamat) > 500) {
        $error = 'Alamat terlalu panjang (maksimal 500 karakter).';
    }

    /*
    |--------------------------------------------------------------------------
    | CEK DUPLIKAT: USERNAME, EMAIL, NIK, NOMOR TELEPON
    |--------------------------------------------------------------------------
    | Jika data milik akun yang belum verifikasi OTP, arahkan untuk login
    | agar verifikasi bisa dilanjutkan (bukan membuat akun ganda).
    */

    if ($error === '') {

        try {
            otp_ensure_table($conn);

            $checks = [
                ['SELECT id FROM users WHERE username = ? LIMIT 1', [$username], 'Username sudah digunakan.'],
                ['SELECT id FROM users WHERE email = ? LIMIT 1', [$email], 'Email sudah terdaftar.'],
                ['SELECT user_id FROM customers WHERE nik = ? LIMIT 1', [$nik], 'NIK sudah terdaftar.'],
                ['SELECT id FROM users WHERE telephone IN (?, ?, ?) LIMIT 1', yn_phone_variants($telephoneNormal), 'Nomor telepon sudah terdaftar pada akun lain.'],
            ];

            foreach ($checks as [$sql, $values, $message]) {
                $ownerId = registerFindUser($conn, $sql, $values);
                if ($ownerId > 0) {
                    $error = otp_registration_pending($conn, $ownerId)
                        ? $message . ' Akun tersebut belum diverifikasi — silakan login untuk melanjutkan verifikasi OTP.'
                        : $message;
                    break;
                }
            }

        } catch (Throwable $ex) {
            error_log('[REGISTER] Cek duplikat: ' . $ex->getMessage());
            $error = 'Gagal memeriksa data. Silakan coba kembali.';
        }
    }

    /*
    |--------------------------------------------------------------------------
    | SIMPAN REGISTRASI (status akun: menunggu verifikasi OTP)
    |--------------------------------------------------------------------------
    */

    if ($error === '') {

        try {

            $conn->begin_transaction();

            $passwordHash = password_hash($password, PASSWORD_DEFAULT);

            $role = 'customer';

            /* OTP wajib → akun menunggu verifikasi; OTP tidak wajib → langsung aktif */
            $otpWajib = otp_required();
            $status = (int) otp_config()[$otpWajib ? 'status_pending' : 'status_active'];

            /* INSERT USERS */

            $stmt = $conn->prepare("
                INSERT INTO users
                (
                    username,
                    nama,
                    email,
                    telephone,
                    password,
                    role,
                    status
                )
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->bind_param(
                'ssssssi',
                $username,
                $nama,
                $email,
                $telephoneNormal,
                $passwordHash,
                $role,
                $status
            );

            $stmt->execute();
            $userId = (int)$conn->insert_id;
            $stmt->close();

            if ($userId <= 0) {
                throw new Exception('Gagal mendapatkan ID user.');
            }

            /* INSERT CUSTOMERS */

            $statusLangganan = 'belum_berlangganan';

            $stmt = $conn->prepare("
                INSERT INTO customers
                (
                    user_id,
                    paket_id,
                    nama,
                    telephone,
                    email,
                    nik,
                    alamat,
                    status_langganan
                )
                VALUES (?, NULL, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->bind_param(
                'issssss',
                $userId,
                $nama,
                $telephoneNormal,
                $email,
                $nik,
                $alamat,
                $statusLangganan
            );

            $stmt->execute();
            $customerId = (int)$conn->insert_id;
            $stmt->close();

            if ($customerId <= 0) {
                throw new Exception('Gagal mendapatkan ID customer.');
            }

            /* CID PELANGGAN (YH4 + 9 digit), dibuat otomatis di transaksi yang sama.
               Jika pendaftaran gagal & di-rollback, nomor CID ikut batal. */

            $customerCid = yn_cid_issue($conn, $customerId, 'registrasi');

            /* PENANDA: akun wajib verifikasi OTP */

            if ($otpWajib) {
                otp_mark_registration($conn, $userId);
            }

            $conn->commit();

            /*
            |--------------------------------------------------------------------------
            | LANJUT KE CEK COVERAGE (belum login)
            |--------------------------------------------------------------------------
            | Pelanggan baru tidak diarahkan ke login/dashboard di sini.
            | flow_user_id membuat coverage -> paket -> verifikasi -> pembayaran
            | mengenali pelanggan ini. Login (dan verifikasi OTP bila wajib)
            | dilakukan setelah pembayaran.
            */

            session_regenerate_id(true);
            unset($_SESSION['csrf_register']);

            /* Data alur lama dibuang; paket yang dipilih sebelum daftar tetap diingat. */
            unset($_SESSION['flow'], $_SESSION['coverage_request_id']);
            if ($paketId > 0 && empty($_SESSION['pending_coverage_package_id'])) {
                $_SESSION['pending_coverage_package_id'] = $paketId;
            }

            $_SESSION['flow_user_id'] = $userId;
            $_SESSION['nama'] = $nama;
            $_SESSION['telephone'] = $telephoneNormal;

            /* Disimpan untuk verifikasi OTP saat login nanti (jika OTP wajib). */
            if ($otpWajib) {
                $_SESSION['otp_register'] = [
                    'user_id'     => $userId,
                    'customer_id' => $customerId,
                    'cid'         => $customerCid,
                    'paket_id'    => $paketId,
                    'started'     => time(),
                ];
            }

            $_SESSION['login_success'] = 'Pendaftaran berhasil. CID kamu: ' . $customerCid
                . '. Setelah pembayaran, silakan login untuk masuk ke dashboard.';

            yn_redirect('coverage.php');

        } catch (Throwable $ex) {

            try {
                $conn->rollback();
            } catch (Throwable $rollbackError) {
                error_log('[REGISTER] Rollback: ' . $rollbackError->getMessage());
            }

            error_log('[REGISTER] Simpan data: ' . $ex->getMessage());

            if ($ex instanceof mysqli_sql_exception && (int)$ex->getCode() === 1062) {
                $error = 'Username, email, atau NIK sudah terdaftar.';
            } else {
                $error = 'Pendaftaran gagal disimpan. Silakan periksa data dan coba kembali.';
            }
        }
    }

    /* Password tidak pernah dikembalikan ke form */
    unset($password, $passwordConfirm);
}

?>
<!DOCTYPE html>
<html lang="id">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#eef3fb">

<title>Daftar Akun | YESNET</title>

<link rel="icon" type="image/png" href="logo-yesnet.png">

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

<link href="<?= e(registerAsset('assets/css/register.css')) ?>" rel="stylesheet">

</head>

<body class="page-register" data-now="<?= time() ?>">

<!-- BACKGROUND BERGERAK -->
<div class="page-background" aria-hidden="true">
    <div class="parallax-layer l1"><div class="circle circle-one"></div></div>
    <div class="parallax-layer l2"><div class="circle circle-two"></div></div>
    <div class="parallax-layer l3"><div class="circle circle-three"></div></div>
</div>

<a href="index.php" class="back-button" data-transition>
    <i class="bi bi-arrow-left"></i>
    <span>Kembali</span>
</a>

<main class="auth-wrapper">

    <div class="auth-container">

        <!-- =============================================================
             PANEL KIRI — BRANDING & ALUR PENDAFTARAN
             ============================================================= -->
        <section class="auth-info" aria-label="Tentang pendaftaran YESNET">

            <div class="info-content">

                <div class="wifi-icon">
                    <img src="logo-yesnet.png" alt="Logo YESNET" width="168" height="64" decoding="async">
                </div>

                <h1>Bergabung <br>Bersama <span>YESNET</span></h1>

                <p class="lead">
                    Buat akun pelanggan YESNET dan nikmati layanan internet
                    yang cepat, stabil, serta mudah dikelola.
                </p>

                <ol class="flow-steps">
                    <li class="current" style="--i:0">
                        <span class="num">1</span>
                        <div><b>Isi data akun</b><small>Data diri, kontak, dan alamat pemasangan.</small></div>
                    </li>
                    <li style="--i:1">
                        <span class="num">2</span>
                        <div><b>Cek coverage &amp; pilih paket</b><small>Tandai rumah di peta, lalu pilih paket internet.</small></div>
                    </li>
                    <li style="--i:2">
                        <span class="num">3</span>
                        <div><b>Verifikasi &amp; pembayaran</b><small>Periksa data, bayar, lalu login ke dashboard.</small></div>
                    </li>
                </ol>

                <div class="info-badges">
                    <span><i class="bi bi-lightning-charge-fill"></i> Koneksi stabil</span>
                    <span><i class="bi bi-shield-check"></i> Data aman</span>
                    <span><i class="bi bi-headset"></i> Support 24/7</span>
                </div>

            </div>

        </section>

        <!-- =============================================================
             PANEL KANAN — FORM REGISTER
             ============================================================= -->
        <section class="auth-card">

            <div class="stepper" role="list" aria-label="Tahap pendaftaran">
                <div class="st current" role="listitem" aria-current="step"><i>1</i><span>Data Akun</span></div>
                <div class="bar" aria-hidden="true"></div>
                <div class="st" role="listitem"><i>2</i><span>Coverage &amp; Paket</span></div>
                <div class="bar" aria-hidden="true"></div>
                <div class="st" role="listitem"><i>3</i><span>Pembayaran</span></div>
            </div>

            <div class="auth-header">
                <h2>Buat Akun Baru</h2>
                <p>Lengkapi semua data berikut. Setelah itu Anda langsung cek coverage dan memilih paket. Login dilakukan setelah pembayaran.</p>
            </div>

            <div class="alert alert-danger" id="formError" role="alert" aria-live="assertive" <?= $error !== '' ? '' : 'hidden' ?>>
                <i class="bi bi-exclamation-triangle-fill"></i>
                <span data-msg><?= e($error) ?></span>
            </div>

            <form method="POST" action="register.php" id="registerForm" autocomplete="on"
                  data-loading data-validate data-overlay="registerOverlay" novalidate>

                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">

                <?php if ($paketId > 0): ?>
                    <input type="hidden" name="paket_id" value="<?= (int)$paketId ?>">
                <?php endif; ?>

                <div class="form-grid">

                    <!-- NAMA -->
                    <div class="form-group" style="--i:0">
                        <label for="nama" class="auth-label">Nama Lengkap <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="bi bi-person input-icon" aria-hidden="true"></i>
                            <input type="text" class="form-control" id="nama" name="nama" placeholder="Sesuai KTP"
                                value="<?= e($nama) ?>" required minlength="3" maxlength="100" autocomplete="name"
                                data-msg="Nama lengkap 3-100 karakter, hanya huruf, spasi, titik, koma, atau tanda petik.">
                        </div>
                    </div>

                    <!-- USERNAME -->
                    <div class="form-group" style="--i:1">
                        <label for="username" class="auth-label">Username <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="bi bi-at input-icon" aria-hidden="true"></i>
                            <input type="text" class="form-control" id="username" name="username" placeholder="Contoh: pelanggan123"
                                value="<?= e($username) ?>" required minlength="4" maxlength="50" pattern="[a-zA-Z0-9._\-]{4,50}"
                                autocomplete="username" autocapitalize="none" spellcheck="false"
                                data-msg="Username 4-50 karakter: huruf, angka, titik, minus, atau garis bawah.">
                        </div>
                    </div>

                    <!-- EMAIL -->
                    <div class="form-group" style="--i:2">
                        <label for="email" class="auth-label">Email Aktif <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="bi bi-envelope input-icon" aria-hidden="true"></i>
                            <input type="email" class="form-control" id="email" name="email" placeholder="nama@email.com"
                                value="<?= e($email) ?>" required maxlength="120" autocomplete="email" autocapitalize="none"
                                spellcheck="false">
                        </div>
                    </div>

                    <!-- TELEPON -->
                    <div class="form-group" style="--i:3">
                        <label for="telephone" class="auth-label">Nomor Telepon / WhatsApp <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="bi bi-whatsapp input-icon" aria-hidden="true"></i>
                            <input type="tel" class="form-control" id="telephone" name="telephone" placeholder="081234567890"
                                value="<?= e($telephone) ?>" required minlength="10" maxlength="16" autocomplete="tel"
                                inputmode="tel" data-phone="phoneHint" pattern="(\+62|62|0)8[1-9][0-9\s\-]{6,14}"
                                data-msg="Nomor telepon tidak valid. Gunakan nomor Indonesia, contoh 081234567890.">
                        </div>
                        <div class="input-hint" id="phoneHint">Dipakai untuk OTP WhatsApp/SMS.</div>
                    </div>

                    <!-- PASSWORD -->
                    <div class="form-group" style="--i:4">
                        <label for="password" class="auth-label">Password <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="bi bi-lock input-icon" aria-hidden="true"></i>
                            <input type="password" class="form-control" id="password" name="password" placeholder="Buat password"
                                required minlength="<?= PASSWORD_MIN_LENGTH ?>" maxlength="72" autocomplete="new-password"
                                data-strength="strengthBars" data-strength-label="strengthLabel" data-caps="capsWarn"
                                pattern="(?=.*[A-Za-z])(?=.*[0-9]).{8,72}" data-msg="Password minimal 8 karakter dengan kombinasi huruf dan angka.">
                            <button type="button" class="password-toggle" data-target="password" aria-label="Tampilkan password" aria-pressed="false"><i class="bi bi-eye"></i></button>
                        </div>
                        <div class="strength-bars" id="strengthBars" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
                        <div class="input-hint" id="strengthLabel">Minimal 8 karakter, kombinasi huruf dan angka.</div>
                        <div class="caps-warn" id="capsWarn" hidden><i class="bi bi-capslock-fill"></i> Caps Lock aktif</div>
                    </div>

                    <!-- KONFIRMASI PASSWORD -->
                    <div class="form-group" style="--i:5">
                        <label for="password_confirm" class="auth-label">Konfirmasi Password <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="bi bi-shield-lock input-icon" aria-hidden="true"></i>
                            <input type="password" class="form-control" id="password_confirm" name="password_confirm" placeholder="Masukkan ulang password"
                                required minlength="<?= PASSWORD_MIN_LENGTH ?>" maxlength="72" autocomplete="new-password"
                                data-match="password" data-match-hint="matchHint">
                            <button type="button" class="password-toggle" data-target="password_confirm" aria-label="Tampilkan password" aria-pressed="false"><i class="bi bi-eye"></i></button>
                        </div>
                        <div class="input-hint" id="matchHint">Masukkan ulang password yang sama.</div>
                    </div>

                    <!-- NIK -->
                    <div class="form-group full" style="--i:6">
                        <label for="nik" class="auth-label">NIK (Nomor Induk Kependudukan) <span class="req">*</span></label>
                        <div class="input-wrapper">
                            <i class="bi bi-card-text input-icon" aria-hidden="true"></i>
                            <input type="text" class="form-control" id="nik" name="nik" placeholder="16 digit NIK sesuai KTP"
                                value="<?= e($nik) ?>" required minlength="16" maxlength="16" pattern="[0-9]{16}"
                                inputmode="numeric" autocomplete="off" data-digits="16" data-counter="nikCounter"
                                data-msg="NIK wajib 16 digit angka.">
                        </div>
                        <div class="input-hint">
                            <i class="bi bi-lock-fill" aria-hidden="true"></i>
                            Data NIK hanya dipakai untuk administrasi layanan dan tidak ditampilkan publik.
                            <span class="counter" id="nikCounter">0/16</span>
                        </div>
                    </div>

                    <!-- ALAMAT -->
                    <div class="form-group full" style="--i:7">
                        <label for="alamat" class="auth-label">Alamat Lengkap Pemasangan <span class="req">*</span></label>
                        <div class="input-wrapper textarea">
                            <i class="bi bi-geo-alt input-icon" aria-hidden="true"></i>
                            <textarea class="form-control" id="alamat" name="alamat" rows="3" minlength="10" maxlength="500"
                                placeholder="Nama jalan, nomor rumah, RT/RW, kelurahan, kecamatan, kota" required autocomplete="street-address"
                                data-msg="Alamat lengkap minimal 10 karakter."><?= e($alamat) ?></textarea>
                        </div>
                    </div>

                </div>

                <button type="submit" class="auth-btn" id="registerButton" data-loading-text="Menyimpan pendaftaran...">
                    <i class="bi bi-person-plus"></i>
                    <span>Simpan &amp; Lanjut Cek Coverage</span>
                </button>

            </form>

            <div class="foot-text">
                Sudah punya akun? <a href="login.php" data-transition>Login sekarang</a>
            </div>

            <div class="security-text">
                <i class="bi bi-shield-lock-fill"></i>
                Password dienkripsi dan data pribadi Anda diproses secara aman.
            </div>

        </section>

    </div>

</main>

<!-- OVERLAY PROSES: tampil setelah form lolos validasi & dikirim -->
<div class="auth-overlay" id="registerOverlay" role="status" aria-live="polite" hidden>
    <div class="overlay-box">
        <div class="overlay-loader" aria-hidden="true">
            <span></span><span></span><i class="bi bi-wifi"></i>
        </div>
        <p class="overlay-title">Memproses pendaftaran</p>
        <p class="overlay-text">Mohon tunggu sebentar...</p>
        <ol class="overlay-steps">
            <li data-text="Memeriksa kelengkapan data Anda...">Validasi data</li>
            <li data-text="Menyimpan akun pelanggan baru...">Menyimpan pendaftaran</li>
            <li data-text="Menyiapkan halaman cek coverage...">Menyiapkan cek coverage</li>
        </ol>
    </div>
</div>

<script src="<?= e(registerAsset('assets/js/register.js')) ?>" defer></script>

</body>
</html>