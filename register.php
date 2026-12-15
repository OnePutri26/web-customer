<?php
/*
 * register.php
 * Pendaftaran pelanggan sekarang lewat biodata.php (biodata + buat akun),
 * lalu: coverage -> hasil coverage -> paket -> detail paket -> verifikasi
 * -> pembayaran -> login -> dashboard.
 *
 * File ini hanya meneruskan link lama (mis. dari login.php atau halaman lain).
 */
header('Location: biodata.php', true, 302);
exit;