<?php
/*
|==========================================================================
| KONFIGURASI OTP YESNET
|==========================================================================
| Cukup isi 2 bagian bertanda  >>> ISI DI SINI <<<  di bawah:
|   1. EMAIL     -> agar OTP terkirim ke email (customer mengetik email)
|   2. WHATSAPP  -> agar OTP terkirim ke WhatsApp (customer mengetik no. HP)
|
| Setelah diisi, buka cek_sistem.php?kunci=yesnet-cek lalu klik "Kirim Tes"
| untuk memastikan email & WhatsApp benar-benar masuk.
|
| File .php ini TIDAK bisa dibaca lewat browser. Jangan upload ke GitHub publik.
|==========================================================================
*/

if (!function_exists('yn_env')) {
    function yn_env(string $name): string
    {
        if (function_exists('getenv')) {
            $v = @getenv($name);
            if ($v !== false && $v !== null) {
                return (string) $v;
            }
        }
        return isset($_SERVER[$name]) ? (string) $_SERVER[$name] : '';
    }
}

return [

    /*
    |----------------------------------------------------------------------
    | 1. EMAIL (SMTP)                                  >>> ISI DI SINI <<<
    |----------------------------------------------------------------------
    | Pilihan A - Gmail (paling mudah):
    |   host = smtp.gmail.com, port = 587, encryption = tls
    |   username   = alamat Gmail pengirim, mis. yesnet.otp@gmail.com
    |   password   = APP PASSWORD 16 huruf (BUKAN password Gmail biasa)
    |                Buat di: myaccount.google.com > Keamanan >
    |                Verifikasi 2 Langkah (aktifkan) > Sandi aplikasi
    |   from_email = sama dengan username
    |
    | Pilihan B - Email hosting/cPanel (mis. otp@yesnet.my.id):
    |   host = mail.yesnet.my.id, port = 465, encryption = ssl
    |   username/password = akun email yang dibuat di cPanel
    |
    | Jika port 587 tidak bisa, coba port 465 + encryption 'ssl'.
    */
    'smtp' => [
        'host'       => yn_env('YESNET_SMTP_HOST') ?: '',            // contoh: 'smtp.gmail.com'
        'port'       => (int) (yn_env('YESNET_SMTP_PORT') ?: 587),
        'encryption' => yn_env('YESNET_SMTP_ENCRYPTION') ?: 'tls',   // 'tls' (587) | 'ssl' (465)
        'username'   => yn_env('YESNET_SMTP_USER') ?: '',            // contoh: 'yesnet.otp@gmail.com'
        'password'   => yn_env('YESNET_SMTP_PASS') ?: '',            // contoh: 'abcd efgh ijkl mnop'
        'from_email' => yn_env('YESNET_SMTP_FROM') ?: '',            // kosong = sama dengan username
        'from_name'  => 'YESNET',
        'timeout'    => 15,
    ],

    /*
    |----------------------------------------------------------------------
    | 2. WHATSAPP                                      >>> ISI DI SINI <<<
    |----------------------------------------------------------------------
    | Pilihan A - FONNTE (paling mudah, Indonesia):
    |   1) Daftar di https://fonnte.com
    |   2) Menu Device > Add Device > isi nomor WhatsApp pengirim YESNET
    |   3) Klik Connect > scan QR dari aplikasi WhatsApp di HP pengirim
    |   4) Salin TOKEN device, tempel di 'fonnte_token' di bawah
    |   (provider otomatis menjadi 'fonnte' jika token diisi)
    |
    | Pilihan B - WhatsApp Business Cloud API resmi (Meta):
    |   provider = 'meta', isi meta_token, meta_phone_number_id, dan buat
    |   template AUTHENTICATION bernama sesuai 'meta_template'.
    */
    'whatsapp' => [
        'provider'     => yn_env('YESNET_WA_PROVIDER') ?: '',        // '' = otomatis fonnte jika token ada
        'fonnte_token' => yn_env('YESNET_FONNTE_TOKEN') ?: '',       // contoh: 'Ab12Cd34Ef56Gh78Ij90'

        'meta_token'           => yn_env('YESNET_META_TOKEN') ?: '',
        'meta_phone_number_id' => yn_env('YESNET_META_PHONE_ID') ?: '',
        'meta_template'        => yn_env('YESNET_META_TEMPLATE') ?: 'yesnet_otp',
        'meta_language'        => 'id',
        'meta_api_version'     => 'v19.0',
        'meta_copy_button'     => true,

        'generic' => [],
    ],

    /*
    |----------------------------------------------------------------------
    | (Opsional) SMS GATEWAY - cadangan jika WhatsApp tidak aktif
    |----------------------------------------------------------------------
    | Placeholder: {phone} (62xxx), {phone0} (08xxx), {message}
    | Contoh Zenziva:
    |   'url' => 'https://console.zenziva.net/reguler/api/sendsms/',
    |   'params' => ['userkey'=>'xxx','passkey'=>'yyy','to'=>'{phone0}','message'=>'{message}'],
    */
    'sms' => [
        'url'              => yn_env('YESNET_SMS_URL') ?: '',
        'method'           => 'POST',      // 'POST' | 'POST_JSON' | 'GET'
        'headers'          => [],
        'params'           => [],
        'success_contains' => '',
    ],

    /* ---------------- Lain-lain (biasanya tidak perlu diubah) ---------------- */

    /* Kunci rahasia hash OTP. Kosong = dibuat otomatis. */
    'app_key' => yn_env('YESNET_APP_KEY') ?: '',

    /* Alamat website */
    'app_url' => yn_env('YESNET_APP_URL') ?: 'https://yesnet.my.id',

    /* Nilai kolom users.status */
    'status_pending' => 0,   // akun baru, belum verifikasi OTP
    'status_active'  => 1,   // akun aktif

    /* Jika SMTP kosong, coba mail() bawaan hosting (sering dinonaktifkan) */
    'use_php_mail' => true,

    /* HANYA untuk server lokal: tulis kode OTP ke file ini (di luar folder web).
       WAJIB kosong di server online. */
    'dev_log_file' => yn_env('YESNET_OTP_DEV_LOG') ?: '',
];