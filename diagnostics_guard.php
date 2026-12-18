<?php

/*
|--------------------------------------------------------------------------
| Pengaman halaman cek sementara (cid_cek.php, billing_cek.php)
|--------------------------------------------------------------------------
| Taruh di: app/helpers/diagnostics_guard.php
|
| Kunci diambil dari YESNET_DIAGNOSTICS_KEY:
|   1. environment server, atau
|   2. config/billing_api_secret.php  →  'YESNET_DIAGNOSTICS_KEY' => '...'
| Kunci minimal 16 karakter acak. Kunci lama 'yesnet-cek' sudah publik
| dan selalu ditolak.
|
| Buka halaman cek dengan: ...?key=<kunci>
*/

function yesnetDiagnosticsKey(): string
{
    $key = getenv('YESNET_DIAGNOSTICS_KEY');
    if ($key === false || $key === '') {
        $key = $_SERVER['YESNET_DIAGNOSTICS_KEY'] ?? $_ENV['YESNET_DIAGNOSTICS_KEY'] ?? '';
    }
    if ($key === '') {
        $file = dirname(__DIR__, 2) . '/config/billing_api_secret.php';
        if (is_file($file)) {
            $secret = require $file;
            $key = is_array($secret) ? (string) ($secret['YESNET_DIAGNOSTICS_KEY'] ?? '') : '';
        }
    }
    return trim((string) $key);
}

function yesnetDiagnosticsDeny(int $code, string $message): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $message . "\n";
    exit;
}

function yesnetRequireDiagnosticsAccess(): void
{
    header('X-Robots-Tag: noindex, nofollow');

    $expected = yesnetDiagnosticsKey();
    if ($expected === '') {
        yesnetDiagnosticsDeny(403,
            "Halaman cek terkunci: YESNET_DIAGNOSTICS_KEY belum diisi.\n"
            . "Isi di environment server, atau tambahkan baris\n"
            . "  'YESNET_DIAGNOSTICS_KEY' => '<kunci acak minimal 16 karakter>',\n"
            . "di config/billing_api_secret.php.");
    }
    if (strlen($expected) < 16 || $expected === 'yesnet-cek') {
        yesnetDiagnosticsDeny(403,
            'Halaman cek terkunci: YESNET_DIAGNOSTICS_KEY terlalu pendek atau memakai kunci lama. '
            . 'Ganti dengan kunci acak minimal 16 karakter.');
    }

    $given = $_GET['key'] ?? '';
    if (!is_string($given) || $given === '') {
        yesnetDiagnosticsDeny(403, 'Akses ditolak: tambahkan ?key=<YESNET_DIAGNOSTICS_KEY> di akhir alamat.');
    }
    if (!hash_equals($expected, $given)) {
        usleep(500000); // perlambat tebakan kunci
        yesnetDiagnosticsDeny(403, 'Akses ditolak: kunci salah.');
    }
}