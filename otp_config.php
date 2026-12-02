<?php
/*
|--------------------------------------------------------------------------
| KONFIGURASI OTP YESNET (SMTP, WhatsApp, SMS)
|--------------------------------------------------------------------------
| - File ini berformat .php sehingga isinya TIDAK terbaca lewat browser.
| - Jangan unggah file ini ke repository publik (tambahkan ke .gitignore).
| - Setiap nilai bisa juga diisi lewat environment variable server
|   (lihat nama YESNET_* di samping), yang akan menimpa nilai di file ini.
| - Kanal yang belum dikonfigurasi otomatis disembunyikan dari halaman.
*/

return [

    /* Kunci rahasia untuk hash OTP. Kosongkan = dibuat otomatis di config/app_secret.php */
    'app_key' => getenv('YESNET_APP_KEY') ?: '',

    /* Alamat website, dipakai di isi pesan (mis. https://yesnet.net.id) */
    'app_url' => getenv('YESNET_APP_URL') ?: '',

    /* Nilai kolom users.status yang dipakai sistem login saat ini */
    'status_pending' => 0,   // akun baru, belum verifikasi OTP
    'status_active'  => 1,   // akun aktif (sama seperti register lama)

    /* ---------------- EMAIL (SMTP) ---------------- */
    'smtp' => [
        'host'       => getenv('YESNET_SMTP_HOST') ?: '',          // mis. smtp.gmail.com / mail.yesnet.net.id
        'port'       => (int) (getenv('YESNET_SMTP_PORT') ?: 587), // 587 = STARTTLS, 465 = SSL
        'encryption' => getenv('YESNET_SMTP_ENCRYPTION') ?: 'tls', // 'tls' | 'ssl' | 'none'
        'username'   => getenv('YESNET_SMTP_USER') ?: '',
        'password'   => getenv('YESNET_SMTP_PASS') ?: '',          // Gmail: gunakan App Password
        'from_email' => getenv('YESNET_SMTP_FROM') ?: 'yesnet_official@yesnet.net.id',
        'from_name'  => 'YESNET',
        'timeout'    => 15,
    ],

    /* ---------------- WHATSAPP ---------------- */
    'whatsapp' => [
        /* 'fonnte' | 'meta' | 'generic' | '' (nonaktif) */
        'provider' => getenv('YESNET_WA_PROVIDER') ?: '',

        /* Fonnte (https://fonnte.com) */
        'fonnte_token' => getenv('YESNET_FONNTE_TOKEN') ?: '',

        /* WhatsApp Business Cloud API (Meta). Template bertipe AUTHENTICATION
           dengan satu variabel {{1}} = kode OTP dan tombol "copy code". */
        'meta_token'           => getenv('YESNET_META_TOKEN') ?: '',
        'meta_phone_number_id' => getenv('YESNET_META_PHONE_ID') ?: '',
        'meta_template'        => getenv('YESNET_META_TEMPLATE') ?: 'yesnet_otp',
        'meta_language'        => 'id',
        'meta_api_version'     => 'v19.0',
        'meta_copy_button'     => true,

        /* Generic HTTP gateway (lihat bagian 'sms' untuk format) */
        'generic' => [],
    ],

    /* ---------------- SMS GATEWAY (HTTP generik) ----------------
       Cocok untuk Zenziva, Wablas SMS, Twilio-proxy, dsb.
       Placeholder yang didukung: {phone} (62xxx), {phone0} (08xxx), {message}
       Contoh:
       'url'    => 'https://console.zenziva.net/reguler/api/sendsms/',
       'method' => 'POST',
       'params' => ['userkey' => 'xxx', 'passkey' => 'yyy', 'to' => '{phone0}', 'message' => '{message}'],
    */
    'sms' => [
        'url'     => getenv('YESNET_SMS_URL') ?: '',
        'method'  => 'POST',            // 'POST' (form) | 'POST_JSON' | 'GET'
        'headers' => [],                // mis. ['Authorization: Bearer xxx']
        'params'  => [],
        'success_contains' => '',       // teks yang wajib ada di respon sukses (opsional)
    ],

    /* ---------------- MODE PENGEMBANGAN ----------------
       Hanya untuk server lokal. Jika diisi path file DI LUAR folder website,
       kode OTP ditulis ke file tsb agar bisa dites tanpa SMTP/WA.
       WAJIB dikosongkan di server produksi. */
    'dev_log_file' => getenv('YESNET_OTP_DEV_LOG') ?: '',
];