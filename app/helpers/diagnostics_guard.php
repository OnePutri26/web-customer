<?php
/*
|--------------------------------------------------------------------------
| YESNET - PENJAGA SKRIP DIAGNOSTIK
|--------------------------------------------------------------------------
| Skrip diagnostik (cek_db.php, cek_xendit.php, cid_cek.php,
| customer/cek_ai.php) membuka informasi internal server. Skrip tersebut
| hanya boleh dijalankan oleh developer, bukan customer atau publik.
|
| Cara mengaktifkan sementara:
|   1. Set environment variable server  YESNET_DIAGNOSTICS_KEY
|      (string acak minimal 32 karakter) lalu restart PHP-FPM/Apache.
|   2. Buka  https://domain/cek_db.php?key=<nilai YESNET_DIAGNOSTICS_KEY>
|   3. Setelah selesai, HAPUS environment variable tersebut lagi.
|
| Tanpa environment variable itu, semua skrip diagnostik menjawab 404
| sehingga keberadaannya tidak terlihat dari luar.
|--------------------------------------------------------------------------
*/

if (!function_exists('yesnetRequireDiagnosticsAccess')) {
    function yesnetRequireDiagnosticsAccess(): void
    {
        $expected = getenv('YESNET_DIAGNOSTICS_KEY');
        if ($expected === false || $expected === '') {
            $expected = (string) ($_SERVER['YESNET_DIAGNOSTICS_KEY'] ?? '');
        }
        $expected = trim((string) $expected);
        $given = trim((string) ($_GET['key'] ?? ''));

        if (
            strlen($expected) < 32
            || $given === ''
            || !hash_equals($expected, $given)
        ) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            exit('Halaman tidak ditemukan.');
        }

        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
    }
}
