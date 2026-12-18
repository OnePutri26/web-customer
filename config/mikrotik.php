<?php
/**
 * Konfigurasi koneksi router MikroTik untuk data real-time pelanggan
 * (MAC address, uptime, bandwidth) di halaman Internet Saya.
 *
 * Langkah di MikroTik:
 *   1. Aktifkan service API:  /ip service set api disabled=no address=<IP server web>/32
 *      (atau api-ssl di port 8729 dan isi 'ssl' => true)
 *   2. Buat user khusus HANYA-BACA:
 *      /user group add name=portal-ro policy=read,api,!write,!policy,!test,!winbox,!web,!ssh,!ftp,!telnet
 *      /user add name=portal password=<password kuat> group=portal-ro address=<IP server web>/32
 *
 * Jangan commit file ini ke repository publik karena berisi password router.
 */

return [
    'enabled'    => false,              // ubah ke true setelah data di bawah diisi
    'host'       => '192.168.88.1',
    'port'       => 8728,               // 8729 jika memakai api-ssl
    'ssl'        => false,
    'ssl_verify' => false,              // true jika sertifikat router valid
    'username'   => 'portal',
    'password'   => 'GANTI_PASSWORD',
    'timeout'    => 3,                  // detik

    // Format nama interface PPPoE dinamis di MikroTik. {user} = username PPPoE pelanggan.
    'pppoe_interface_format' => '<pppoe-{user}>',

    // Interval pembaruan di browser (milidetik). Jangan terlalu kecil agar router tidak terbebani.
    'poll_interval_ms' => 3000,

    // Hasil router di-cache per pelanggan (detik) agar banyak tab tidak membanjiri router.
    'cache_seconds' => 2,
];