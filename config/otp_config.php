<?php
/*
|--------------------------------------------------------------------------
| YESNET - Konfigurasi pengiriman OTP
|--------------------------------------------------------------------------
| Cukup isi bagian $YESNET_OTP di bawah. Bagian lain biasanya tidak perlu diubah.
| File ini berisi password & token: JANGAN dibagikan / di-upload ke GitHub.
*/

if (!function_exists('yn_env')) {
    function yn_env(string $name): string
    {
        if (function_exists('getenv')) {
            $v = @getenv($name);
            if ($v !== false && $v !== null && $v !== '') {
                return (string) $v;
            }
        }
        return isset($_SERVER[$name]) ? (string) $_SERVER[$name] : '';
    }
}

$YESNET_OTP = [

    /* ===== EMAIL ===== */
    'email_alamat'   => '',      // contoh Gmail: 'yesnet.otp@gmail.com'  | email hosting: 'otp@yesnet.my.id'
    'email_password' => '',      // Gmail: App Password 16 huruf ('abcd efgh ijkl mnop') | email hosting: password akun email cPanel

    /*
     * Kosongkan untuk Gmail (otomatis smtp.gmail.com : 587 tls).
     * Jika hosting memblokir koneksi ke Gmail, pakai email hosting:
     *   'email_host' => 'mail.yesnet.my.id', 'email_port' => 465
     */
    'email_host'     => '',
    'email_port'     => 0,       // 0 = otomatis (587 Gmail). 465 = ssl, 587 = tls

    /* ===== WHATSAPP (Fonnte) ===== */
    'fonnte_token'   => '',      // token device dari dashboard fonnte.com

    /* ===== KUNCI RAHASIA =====
     * String acak min. 32 karakter, isi SEKALI lalu jangan diubah-ubah.
     * Buat di: phpMyAdmin > SQL > jalankan  SELECT SHA2(RAND(), 256);
     * lalu salin hasilnya ke sini.
     * Catatan: mengganti kunci ini membuat OTP yang sedang berjalan tidak berlaku
     * dan semua user yang sedang login harus login ulang satu kali.
     */
    'app_key'        => '',

    /* ===== WAJIB OTP SAAT REGISTRASI =====
     * true  = pendaftar baru harus memasukkan kode OTP (email / WhatsApp).
     *         Otomatis TIDAK wajib selama email & token Fonnte di atas masih kosong.
     * false = OTP dimatikan, akun langsung aktif setelah daftar.
     */
    'otp_wajib'      => true,
];

/* ---------------- Turunan otomatis (tidak perlu diubah) ---------------- */

$YN_USER = yn_env('YESNET_SMTP_USER') ?: trim($YESNET_OTP['email_alamat']);
$YN_HOST = yn_env('YESNET_SMTP_HOST') ?: trim($YESNET_OTP['email_host']);
if ($YN_HOST === '' && preg_match('/@(gmail|googlemail)\.com$/i', $YN_USER)) {
    $YN_HOST = 'smtp.gmail.com';
}
$YN_PORT = (int) (yn_env('YESNET_SMTP_PORT') ?: ($YESNET_OTP['email_port'] ?: 587));

return [

    'smtp' => [
        'host'       => $YN_HOST,
        'port'       => $YN_PORT,
        'encryption' => yn_env('YESNET_SMTP_ENCRYPTION') ?: ($YN_PORT === 465 ? 'ssl' : 'tls'),
        'username'   => $YN_USER,
        'password'   => yn_env('YESNET_SMTP_PASS') ?: (string) $YESNET_OTP['email_password'],
        'from_email' => yn_env('YESNET_SMTP_FROM') ?: '',            // kosong = sama dengan username
        'from_name'  => 'YESNET',
        'timeout'    => 20,
    ],

    'whatsapp' => [
        'provider'     => yn_env('YESNET_WA_PROVIDER') ?: '',        // '' = otomatis fonnte jika token ada
        'fonnte_token' => yn_env('YESNET_FONNTE_TOKEN') ?: trim($YESNET_OTP['fonnte_token']),

        /* WhatsApp Cloud API (Meta) - hanya jika provider = 'meta' */
        'meta_token'           => yn_env('YESNET_META_TOKEN') ?: '',
        'meta_phone_number_id' => yn_env('YESNET_META_PHONE_ID') ?: '',
        'meta_template'        => yn_env('YESNET_META_TEMPLATE') ?: 'yesnet_otp',
        'meta_language'        => 'id',
        'meta_api_version'     => 'v19.0',
        'meta_copy_button'     => false,   // true HANYA jika template Meta punya tombol "Salin kode"

        'generic' => [],
    ],

    'sms' => [
        'url'              => yn_env('YESNET_SMS_URL') ?: '',
        'method'           => 'POST',      // 'POST' | 'POST_JSON' | 'GET'
        'headers'          => [],
        'params'           => [],
        'success_contains' => '',
    ],

    /* ---------------- Lain-lain ---------------- */

    'ca_file' => yn_env('YESNET_CA_FILE') ?: '',

    'app_key' => yn_env('YESNET_APP_KEY') ?: trim($YESNET_OTP['app_key']),

    'app_url' => yn_env('YESNET_APP_URL') ?: 'https://yesnet.my.id',

    /* Nilai kolom users.status (cek dengan cek_sistem.php) */
    'status_pending' => 0,   // akun baru, belum verifikasi OTP
    'status_active'  => 1,   // akun aktif

    /* mail() bawaan PHP. Biarkan FALSE, pakai SMTP di atas. */
    'use_php_mail' => false,

    /* Wajib OTP saat registrasi (lihat $YESNET_OTP['otp_wajib'] di atas) */
    'otp_wajib' => (bool) ($YESNET_OTP['otp_wajib'] ?? true),

    /* HANYA untuk server lokal (XAMPP). WAJIB kosong di server online. */
    'dev_log_file' => yn_env('YESNET_OTP_DEV_LOG') ?: '',
];