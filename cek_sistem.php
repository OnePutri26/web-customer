<?php
/*
|--------------------------------------------------------------------------
| YESNET - Cek sistem Register / OTP / Lupa Password
|--------------------------------------------------------------------------
| 1. WAJIB ganti CEK_KUNCI di bawah dengan kata rahasia Anda sendiri.
| 2. Buka:  https://domain-anda/cek_sistem.php?kunci=KATA_RAHASIA_ANDA
| 3. HAPUS FILE INI setelah selesai dipakai (berisi info teknis server).
*/

const CEK_KUNCI = 'GANTI-DENGAN-KATA-RAHASIA';   // minimal 12 karakter, jangan 'yesnet-cek'

if (strlen(CEK_KUNCI) < 12 || CEK_KUNCI === 'GANTI-DENGAN-KATA-RAHASIA'
    || !hash_equals(CEK_KUNCI, (string) ($_GET['kunci'] ?? ''))) {
    http_response_code(404);
    exit('Not Found');
}

error_reporting(E_ALL);
ini_set('display_errors', '1');

/* Tangkap error fatal (mis. dari config/auth.php) dan tampilkan penyebabnya */
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        echo '<div style="font-family:monospace;max-width:900px;margin:20px auto;padding:16px;border-radius:12px;background:#fee2e2;color:#991b1b">'
            . '<b>ERROR FATAL (penyebab HTTP 500):</b><br>' . htmlspecialchars($err['message'])
            . '<br><br><b>File:</b> ' . htmlspecialchars($err['file']) . ' <b>baris</b> ' . (int) $err['line'] . '</div>';
    }
});
header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex');

$rows = [];
function cek(string $label, bool $ok, string $detail = '', bool $wajib = true): void
{
    global $rows;
    $rows[] = [$label, $ok ? 'ok' : ($wajib ? 'gagal' : 'peringatan'), $detail];
}
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

/* ---------- PHP ---------- */
cek('Versi PHP (minimal 7.4)', version_compare(PHP_VERSION, '7.4.0', '>='), PHP_VERSION);
foreach (['mysqli' => true, 'openssl' => false, 'mbstring' => false, 'curl' => false, 'json' => true] as $ext => $wajib) {
    cek('Ekstensi ' . $ext, extension_loaded($ext), extension_loaded($ext) ? 'aktif' : 'tidak aktif', $wajib);
}
$disabled = array_filter(array_map('trim', explode(',', (string) ini_get('disable_functions'))));
$penting = ['getenv', 'mail', 'stream_socket_client', 'stream_socket_enable_crypto', 'curl_exec', 'random_bytes', 'random_int', 'hash_hmac', 'password_hash', 'session_regenerate_id', 'file_put_contents', 'chmod'];
$mati = array_values(array_intersect($penting, $disabled));
cek('Fungsi penting tidak dinonaktifkan', !$mati, $mati ? 'Dinonaktifkan hosting: ' . implode(', ', $mati) : 'semua tersedia', false);
cek('Folder config bisa ditulis', @is_writable(__DIR__ . '/config'), 'tidak wajib (kunci otomatis diturunkan dari config/database.php)', false);

/* ---------- File ---------- */
foreach (['config/database.php', 'config/auth.php', 'config/otp.php', 'config/otp_config.php', 'register.php', 'verifikasi_otp.php',
          'lupa_password.php', 'login.php', 'assets/css/auth.css', 'assets/js/auth.js', 'logo-yesnet.png'] as $f) {
    cek('File ' . $f, is_file(__DIR__ . '/' . $f), is_file(__DIR__ . '/' . $f) ? 'ada' : 'TIDAK ADA - upload file ini', $f !== 'logo-yesnet.png');
}

/* ---------- Muat library ---------- */
$conn = null;
try {
    session_start();
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    require_once __DIR__ . '/config/database.php';
    cek('Koneksi database ($conn)', isset($conn) && $conn instanceof mysqli, isset($conn) ? get_class($conn) : 'variabel $conn tidak ada');
} catch (Throwable $e) {
    cek('Memuat config/database.php', false, get_class($e) . ': ' . $e->getMessage());
}
$authSrc = (string) @file_get_contents(__DIR__ . '/config/auth.php');
if (preg_match('/require(_once)?\s*\(?\s*__DIR__\s*\.\s*[\'"]\/config\/otp\.php/i', $authSrc)) {
    cek('Baris OTP di config/auth.php', false, "Path salah: di dalam folder config cukup __DIR__ . '/otp.php'");
} elseif (stripos($authSrc, 'otp.php') !== false) {
    cek('Baris OTP di config/auth.php', is_file(__DIR__ . '/config/otp.php'), is_file(__DIR__ . '/config/otp.php') ? 'ada' : 'auth.php memanggil otp.php tetapi file config/otp.php tidak ada');
}
try {
    require_once __DIR__ . '/config/auth.php';
    cek('Memuat config/auth.php', function_exists('redirectRoleDashboard'), 'redirectRoleDashboard() ' . (function_exists('redirectRoleDashboard') ? 'ada' : 'tidak ada'));
} catch (Throwable $e) {
    cek('Memuat config/auth.php', false, get_class($e) . ': ' . $e->getMessage());
}
try {
    require_once __DIR__ . '/config/otp.php';
    cek('Memuat config/otp.php', true, 'OK');
    $secret = otp_secret();
    cek('Kunci keamanan OTP', strlen($secret) >= 32, 'tersedia');
    $ch = otp_channels();
    cek('Kanal Email', $ch['email'], $ch['email'] ? 'aktif' : 'isi SMTP di config/otp_config.php (mail() hosting tidak tersedia)', false);
    cek('Kanal WhatsApp', $ch['whatsapp'], $ch['whatsapp'] ? 'aktif' : 'belum dikonfigurasi', false);
    cek('Kanal SMS', $ch['sms'], $ch['sms'] ? 'aktif' : 'belum dikonfigurasi', false);
    cek('Minimal satu kanal OTP aktif', (bool) array_filter($ch), 'wajib agar OTP bisa dikirim');
} catch (Throwable $e) {
    cek('Memuat config/otp.php', false, get_class($e) . ': ' . $e->getMessage() . ' (baris ' . $e->getLine() . ')');
}

/* ---------- Database ---------- */
if ($conn instanceof mysqli) {
    $kolom = [
        'users'     => ['id', 'username', 'nama', 'email', 'telephone', 'password', 'role', 'status'],
        'customers' => ['id', 'user_id', 'paket_id', 'nama', 'telephone', 'email', 'nik', 'alamat', 'status_langganan'],
    ];
    foreach ($kolom as $tabel => $cols) {
        try {
            $ada = [];
            $tipe = [];
            $res = $conn->query('SHOW COLUMNS FROM `' . $tabel . '`');
            while ($r = $res->fetch_assoc()) {
                $ada[] = $r['Field'];
                $tipe[$r['Field']] = $r['Type'];
            }
            $kurang = array_diff($cols, $ada);
            cek('Tabel ' . $tabel, !$kurang, $kurang ? 'kolom tidak ada: ' . implode(', ', $kurang) : 'kolom lengkap');
            if ($tabel === 'users' && isset($tipe['status'])) {
                $angka = (bool) preg_match('/int|tinyint|bit/i', $tipe['status']);
                cek('Tipe users.status', $angka, $tipe['status'] . ($angka ? '' : ' -> sesuaikan status_pending/status_active di config/otp_config.php'), false);
            }
        } catch (Throwable $e) {
            cek('Tabel ' . $tabel, false, $e->getMessage());
        }
    }
    try {
        otp_ensure_table($conn);
        cek('Tabel otp_verifikasi', true, 'tersedia');
    } catch (Throwable $e) {
        cek('Tabel otp_verifikasi', false, 'tidak bisa dibuat otomatis -> jalankan database/otp_verifikasi.sql di phpMyAdmin');
    }
}

/* ---------- Kirim tes OTP (email / WhatsApp) ---------- */
$tes = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && function_exists('otp_send')) {
    $logTmp = tempnam(sys_get_temp_dir(), 'yntes');
    $oldLog = ini_get('error_log');
    ini_set('error_log', $logTmp);
    $kode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

    $cfgNow = otp_config();
    if (otp_smtp_ready()) {
        $lewat = 'SMTP ' . $cfgNow['smtp']['host'] . ':' . (int) $cfgNow['smtp']['port'] . ' (' . ($cfgNow['smtp']['encryption'] ?? '') . ') sebagai ' . $cfgNow['smtp']['username'];
    } elseif (!empty($cfgNow['use_php_mail'])) {
        $lewat = 'mail() bawaan hosting (TIDAK disarankan: sering masuk Spam / ditolak Gmail - isi SMTP)';
    } else {
        $lewat = 'BELUM ADA: isi gmail_alamat & gmail_app_pass di config/otp_config.php';
    }

    $tesEmail = trim((string) ($_POST['tes_email'] ?? ''));
    if ($tesEmail !== '') {
        $tes[] = ['Email dikirim lewat', otp_smtp_ready(), $lewat];
        if (!filter_var($tesEmail, FILTER_VALIDATE_EMAIL)) {
            $tes[] = ['Email ' . $tesEmail, false, 'Format email tidak valid.'];
        } else {
            $t = microtime(true);
            $ok = otp_send_email($tesEmail, 'Admin YESNET', $kode, 'register');
            $tes[] = ['Email ke ' . $tesEmail, $ok, ($ok ? 'Terkirim (kode tes ' . $kode . '). Cek kotak masuk & Spam.' : 'GAGAL') . ' - ' . round(microtime(true) - $t, 1) . ' dtk'];
        }
    }
    $tesWa = trim((string) ($_POST['tes_wa'] ?? ''));
    if ($tesWa !== '') {
        $p = yn_phone_intl($tesWa);
        if ($p === '') {
            $tes[] = ['WhatsApp ' . $tesWa, false, 'Nomor tidak valid. Contoh: 081234567890'];
        } else {
            $ok = otp_send_whatsapp($p, $kode, 'register');
            $tes[] = ['WhatsApp ke ' . $p, $ok, $ok ? 'Terkirim (kode tes ' . $kode . '). Cek WhatsApp.' : 'GAGAL'];
        }
    }
    /* Tes alur lupa password untuk data customer sungguhan */
    $tesAkun = trim((string) ($_POST['tes_akun'] ?? ''));
    if ($tesAkun !== '' && $conn instanceof mysqli) {
        $u = null;
        $phones = yn_phone_variants($tesAkun) ?: ['-', '-', '-'];
        try {
            /* bind_result agar tetap jalan di hosting tanpa mysqlnd */
            $stmt = $conn->prepare('SELECT id, username, nama, email, telephone, status FROM users WHERE email = ? OR username = ? OR telephone IN (?, ?, ?) ORDER BY id ASC LIMIT 1');
            $em = strtolower($tesAkun);
            $stmt->bind_param('sssss', $em, $tesAkun, $phones[0], $phones[1], $phones[2]);
            $stmt->execute();
            $stmt->bind_result($uId, $uUsername, $uNama, $uEmail, $uTelp, $uStatus);
            if ($stmt->fetch()) {
                $u = ['id' => $uId, 'username' => $uUsername, 'nama' => $uNama, 'email' => $uEmail, 'telephone' => $uTelp, 'status' => $uStatus];
            }
            $stmt->close();
        } catch (Throwable $e) {
            $tes[] = ['Query tabel users', false, $e->getMessage()];
        }

        /* Kanal dipilih dengan aturan yang SAMA seperti lupa_password.php (resetAutoChannel) */
        $chNow = otp_channels();
        $isEmail = (bool) filter_var($tesAkun, FILTER_VALIDATE_EMAIL);
        $isPhone = yn_normalize_phone($tesAkun) !== '';
        if ($isEmail) {
            $kanal = 'email';
        } elseif ($isPhone) {
            $kanal = !empty($chNow['whatsapp']) ? 'whatsapp' : (!empty($chNow['sms']) ? 'sms' : 'whatsapp');
        } else {
            $kanal = 'email';
            foreach (['email', 'whatsapp', 'sms'] as $c) {
                if (!empty($chNow[$c])) { $kanal = $c; break; }
            }
        }
        $tes[] = ['1. Jenis data diketik', true, ($isEmail ? 'Email' : ($isPhone ? 'Nomor telepon' : 'Username')) . ' -> dikirim via ' . otp_channel_label($kanal)];

        if (!$u) {
            $tes[] = ['2. Akun di tabel users', false, 'TIDAK DITEMUKAN. Email/nomor ini tidak terdaftar, jadi OTP memang tidak dikirim (halaman tetap menampilkan pesan umum demi keamanan).'];
        } else {
            $tes[] = ['2. Akun di tabel users', true, 'Ditemukan: id ' . $u['id'] . ', username ' . $u['username']];
            $aktif = yn_status_active($u['status']);
            $tes[] = ['3. Status akun', $aktif, $aktif ? 'Aktif' : 'TIDAK AKTIF (status = ' . $u['status'] . '). OTP reset hanya dikirim ke akun aktif. Jika akun baru daftar, selesaikan verifikasi OTP pendaftaran atau ubah status menjadi 1.'];
            $tujuan = $kanal === 'email' ? trim((string) $u['email']) : yn_normalize_phone((string) $u['telephone']);
            $valid = $kanal === 'email' ? (bool) filter_var($tujuan, FILTER_VALIDATE_EMAIL) : $tujuan !== '';
            $tes[] = ['4. Tujuan pengiriman', $valid, $valid ? ($kanal === 'email' ? yn_mask_email($tujuan) : yn_mask_phone($tujuan)) :'Data ' . otp_channel_label($kanal) . ' pada akun kosong / tidak valid: "' . ($kanal === 'email' ? $u['email'] : $u['telephone']) . '"'];
            $kanalAktif = !empty(otp_channels()[$kanal]);
            $tes[] = ['5. Kanal ' . otp_channel_label($kanal), $kanalAktif, $kanalAktif ? 'Aktif' : 'BELUM AKTIF - isi konfigurasinya di config/otp_config.php'];
            if ($aktif && $valid && $kanalAktif) {
                $ok = otp_send($kanal, $tujuan, (string) $u['nama'], $kode, 'reset_password');
                $tes[] = ['6. Kirim pesan tes ke akun ini', $ok, $ok ? 'Terkirim (kode tes ' . $kode . ', bukan OTP sungguhan)' : 'GAGAL dikirim - lihat "Detail dari server"'];
            }
        }
    }

    ini_set('error_log', (string) $oldLog);
    $detail = trim((string) @file_get_contents($logTmp));
    @unlink($logTmp);
    if ($detail !== '') {
        $tes[] = ['Detail dari server', false, preg_replace('/^\[[^\]]+\]\s*/m', '', $detail)];
    }
}

/* ---------- Error log terakhir ---------- */
$logFile = (string) ini_get('error_log');
$kandidat = array_filter([$logFile, __DIR__ . '/error_log', __DIR__ . '/config/error_log', __DIR__ . '/php_errorlog']);
$logLines = [];
foreach ($kandidat as $lf) {
    if (@is_file($lf) && @is_readable($lf)) {
        $lines = @file($lf, FILE_IGNORE_NEW_LINES) ?: [];
        foreach (array_slice($lines, -400) as $l) {
            if (preg_match('/Fatal|Uncaught|Parse error|\[OTP\]|\[RESET\]|\[REGISTER\]|\[LOGIN\]/i', $l)) {
                $logLines[] = $l;
            }
        }
        $logLines = array_slice($logLines, -12);
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="id"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Cek Sistem YESNET</title>
<style>
body{font-family:system-ui,Segoe UI,sans-serif;background:#f3f7fc;color:#172b46;margin:0;padding:24px}
.box{max-width:900px;margin:auto;background:#fff;border-radius:16px;padding:24px;box-shadow:0 10px 30px rgba(15,40,75,.08)}
h1{font-size:20px;margin:0 0 4px}p{color:#64748b;font-size:13px;margin:0 0 16px}
table{width:100%;border-collapse:collapse;font-size:13px}td{padding:9px 8px;border-top:1px solid #edf1f6;vertical-align:top}
.b{display:inline-block;padding:2px 9px;border-radius:99px;font-weight:700;font-size:11px}
.ok{background:#dcfce7;color:#166534}.gagal{background:#fee2e2;color:#991b1b}.peringatan{background:#fef3c7;color:#92400e}
pre{background:#0f172a;color:#e2e8f0;padding:12px;border-radius:10px;font-size:11.5px;overflow:auto;white-space:pre-wrap}
.warn{margin-top:16px;padding:10px 12px;border-radius:10px;background:#fff1f2;color:#9f1239;font-size:13px;font-weight:600}
</style></head><body><div class="box">
<h1>Cek Sistem Register / OTP / Lupa Password</h1>
<p>Baris <b>gagal</b> adalah penyebab error yang harus diperbaiki. <b>Peringatan</b> tidak wajib.</p>
<table>
<?php foreach ($rows as [$l, $st, $d]): ?>
<tr><td style="width:38%"><?= h($l) ?></td><td style="width:90px"><span class="b <?= $st ?>"><?= strtoupper($st) ?></span></td><td><?= h($d) ?></td></tr>
<?php endforeach; ?>
</table>
<h1 style="margin-top:22px;font-size:16px">Kirim Tes OTP</h1>
<p>Isi salah satu atau keduanya, lalu klik Kirim Tes. Pesan tes memakai kode acak (bukan OTP sungguhan).</p>
<form method="POST" style="display:grid;grid-template-columns:1fr 1fr auto;gap:10px;align-items:end">
  <label style="font-size:12px;font-weight:700">Email tujuan<br><input name="tes_email" type="email" placeholder="email@anda.com" style="width:100%;padding:10px;border:1px solid #dbe3ee;border-radius:9px;margin-top:4px"></label>
  <label style="font-size:12px;font-weight:700">No. WhatsApp tujuan<br><input name="tes_wa" type="tel" placeholder="081234567890" style="width:100%;padding:10px;border:1px solid #dbe3ee;border-radius:9px;margin-top:4px"></label>
  <button style="padding:11px 18px;border:0;border-radius:9px;background:#1555a0;color:#fff;font-weight:700;cursor:pointer">Kirim Tes</button>
</form>

<h1 style="margin-top:22px;font-size:16px">Tes Alur Lupa Password</h1>
<p>Masukkan email / nomor / username customer yang dipakai di halaman Lupa Password. Sistem menelusuri langkah demi langkah kenapa OTP terkirim atau tidak.</p>
<form method="POST" style="display:grid;grid-template-columns:1fr auto;gap:10px;align-items:end">
  <label style="font-size:12px;font-weight:700">Email / No. telepon / Username customer<br><input name="tes_akun" placeholder="contoh: nama@email.com atau 0812..." style="width:100%;padding:10px;border:1px solid #dbe3ee;border-radius:9px;margin-top:4px"></label>
  <button style="padding:11px 18px;border:0;border-radius:9px;background:#16a34a;color:#fff;font-weight:700;cursor:pointer">Telusuri</button>
</form>
<?php if ($tes): ?>
<table style="margin-top:12px">
<?php foreach ($tes as [$l, $ok, $d]): ?>
<tr><td style="width:38%"><?= h($l) ?></td><td style="width:90px"><span class="b <?= $ok ? 'ok' : 'gagal' ?>"><?= $ok ? 'OK' : 'GAGAL' ?></span></td><td style="white-space:pre-wrap"><?= h($d) ?></td></tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<?php if ($logLines): ?>
<h1 style="margin-top:20px;font-size:16px">Error log terakhir</h1>
<pre><?= h(implode("\n", $logLines)) ?></pre>
<?php else: ?>
<p style="margin-top:16px">Error log tidak dapat dibaca dari sini. Lihat menu <b>Errors / Error Log</b> di panel hosting.</p>
<?php endif; ?>
<div class="warn">Setelah selesai, HAPUS file cek_sistem.php dari hosting.</div>
</div></body></html>