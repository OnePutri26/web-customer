<?php
/*
|--------------------------------------------------------------------------
| YESNET CUSTOMER - CSRF HELPER
|--------------------------------------------------------------------------
| Untuk halaman customer yang hanya memuat config/auth.php (tanpa
| config/app.php), misalnya customer/service_request.php.
|
| Tidak membuat mekanisme kedua: nama fungsi, session key ('csrf'), dan
| nama field form ('csrf') SAMA PERSIS dengan csrf_token()/csrf_field()/
| csrf_ok() di config/app.php. Semua definisi dijaga function_exists(),
| jadi bila config/app.php sudah dimuat, versi config/app.php yang dipakai.
|--------------------------------------------------------------------------
*/

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!function_exists('csrf_token')) {
    function csrf_token(): string
    {
        if (
            !isset($_SESSION['csrf'])
            || !is_string($_SESSION['csrf'])
            || $_SESSION['csrf'] === ''
        ) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['csrf'];
    }
}

if (!function_exists('csrf_field')) {
    function csrf_field(): string
    {
        return '<input type="hidden" name="csrf" value="'
            . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8')
            . '">';
    }
}

if (!function_exists('csrf_ok')) {
    function csrf_ok(): bool
    {
        $sessionToken = $_SESSION['csrf'] ?? null;
        $postToken = $_POST['csrf'] ?? null;

        if (
            !is_string($sessionToken)
            || !is_string($postToken)
            || $sessionToken === ''
            || $postToken === ''
        ) {
            return false;
        }

        return hash_equals($sessionToken, $postToken);
    }
}

if (!defined('YESNET_CSRF_MESSAGE')) {
    define(
        'YESNET_CSRF_MESSAGE',
        'Sesi halaman sudah berakhir. Muat ulang halaman, lalu kirim kembali formulir Anda.'
    );
}
