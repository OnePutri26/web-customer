<?php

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
    'gmail_alamat'   => '',   // contoh: 'yesnet.otp@gmail.com'
    'gmail_app_pass' => '',   // contoh: 'abcd efgh ijkl mnop'
    'fonnte_token'   => '',   // contoh: 'Ab12Cd34Ef56Gh78Ij90'
];

$YESNET_SMTP_USER = yn_env('YESNET_SMTP_USER') ?: trim($YESNET_OTP['gmail_alamat']);

return [

    'smtp' => [
        'host'       => yn_env('YESNET_SMTP_HOST') ?: ($YESNET_SMTP_USER !== '' ? 'smtp.gmail.com' : ''),
        'port'       => (int) (yn_env('YESNET_SMTP_PORT') ?: 587),
        'encryption' => yn_env('YESNET_SMTP_ENCRYPTION') ?: 'tls',   // 'tls' (587) | 'ssl' (465)
        'username'   => $YESNET_SMTP_USER,
        'password'   => yn_env('YESNET_SMTP_PASS') ?: $YESNET_OTP['gmail_app_pass'],
        'from_email' => yn_env('YESNET_SMTP_FROM') ?: '',            // kosong = sama dengan username
        'from_name'  => 'YESNET',
        'timeout'    => 20,
    ],


    'whatsapp' => [
        'provider'     => yn_env('YESNET_WA_PROVIDER') ?: '',        // '' = otomatis fonnte jika token ada
        'fonnte_token' => yn_env('YESNET_FONNTE_TOKEN') ?: $YESNET_OTP['fonnte_token'],

        'meta_token'           => yn_env('YESNET_META_TOKEN') ?: '',
        'meta_phone_number_id' => yn_env('YESNET_META_PHONE_ID') ?: '',
        'meta_template'        => yn_env('YESNET_META_TEMPLATE') ?: 'yesnet_otp',
        'meta_language'        => 'id',
        'meta_api_version'     => 'v19.0',
        'meta_copy_button'     => true,

        'generic' => [],
    ],


    'sms' => [
        'url'              => yn_env('YESNET_SMS_URL') ?: '',
        'method'           => 'POST',      // 'POST' | 'POST_JSON' | 'GET'
        'headers'          => [],
        'params'           => [],
        'success_contains' => '',
    ],

    /* ---------------- Lain-lain (biasanya tidak perlu diubah) ---------------- */

    'ca_file' => yn_env('YESNET_CA_FILE') ?: '',

    /* Kunci rahasia hash OTP (min. 32 karakter). Kosong = dibuat otomatis. */
    'app_key' => yn_env('YESNET_APP_KEY') ?: '',

    /* Alamat website */
    'app_url' => yn_env('YESNET_APP_URL') ?: 'https://yesnet.my.id',

    /* Nilai kolom users.status */
    'status_pending' => 0,   // akun baru, belum verifikasi OTP
    'status_active'  => 1,   // akun aktif

    /*
     * mail() bawaan PHP. Biarkan FALSE: di XAMPP/localhost mail() melapor
     * "berhasil" padahal email tidak pernah terkirim. Pakai SMTP di atas.
     */
    'use_php_mail' => false,

    /*
     * HANYA untuk server lokal: tulis kode OTP ke file ini (di luar folder web),
     * mis. 'C:/xampp/otp-dev.log'. WAJIB kosong di server online.
     */
    'dev_log_file' => yn_env('YESNET_OTP_DEV_LOG') ?: '',
];