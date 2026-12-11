<?php
require_once __DIR__ . '/../app/helpers/diagnostics_guard.php';
yesnetRequireDiagnosticsAccess();
/*
|--------------------------------------------------------------------------
| CEK KONEKSI AI YENA
| Simpan di folder yang sama dengan chat.php, buka di browser saat login,
| lalu HAPUS file ini setelah AI berjalan.
|--------------------------------------------------------------------------
*/

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once "../config/auth.php";
requireLogin();

header('Content-Type: text/plain; charset=UTF-8');

$file = __DIR__ . '/../config/ai.php';

echo "=== CEK AI YENA ===\n\n";

echo "1. File config/ai.php      : " . (is_file($file) ? 'ADA ✅' : 'TIDAK ADA ❌  -> upload ai.php ke folder config/') . "\n";

$config = is_file($file) ? require $file : [];
$config = is_array($config) ? $config : [];

$key = trim((string) ($config['api_key'] ?? ''));
if ($key === '') {
    $key = trim((string) getenv('ANTHROPIC_API_KEY'));
}

$enabled = (bool) ($config['enabled'] ?? true);
$model   = (string) ($config['model'] ?? 'claude-haiku-5-5');

echo "2. enabled                 : " . ($enabled ? 'true ✅' : "false ❌  -> ubah 'enabled' => true") . "\n";
echo "3. API key                 : " . ($key === '' ? "KOSONG ❌  -> isi 'api_key' => 'sk-ant-...'" : substr($key, 0, 10) . '…' . substr($key, -4) . ' ✅') . "\n";
echo "4. Ekstensi PHP cURL       : " . (function_exists('curl_init') ? 'AKTIF ✅' : 'TIDAK AKTIF ❌  -> aktifkan cURL di cPanel (Select PHP Version)') . "\n";
echo "5. Model                   : {$model}\n\n";

if ($key === '' || !function_exists('curl_init')) {
    echo "Perbaiki poin bertanda ❌ di atas, lalu muat ulang halaman ini.\n";
    exit;
}

echo "6. Tes kirim ke Claude API ...\n";

$ch = curl_init('https://api.anthropic.com/v1/messages');
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 30,
    CURLOPT_HTTPHEADER     => [
        'content-type: application/json',
        'x-api-key: ' . $key,
        'anthropic-version: 2023-06-01',
    ],
    CURLOPT_POSTFIELDS     => json_encode([
        'model'      => $model,
        'max_tokens' => 30,
        'messages'   => [['role' => 'user', 'content' => 'Balas hanya dengan: YeNa siap membantu!']],
    ]),
]);

$body   = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error  = curl_error($ch);
curl_close($ch);

echo "   HTTP status             : {$status}\n";

if ($status === 200) {
    $data = json_decode((string) $body, true);
    echo "   Jawaban AI              : " . ($data['content'][0]['text'] ?? '(kosong)') . "\n\n";
    echo "✅ AI BERJALAN NORMAL. Silakan hapus file cek_ai.php ini.\n";
    exit;
}

echo "   Error cURL              : " . ($error !== '' ? $error : '-') . "\n";
echo "   Respon server           : " . mb_substr((string) $body, 0, 500) . "\n\n";

echo "ARTI ERROR:\n";

if ($status === 0) {
    echo "❌ Hosting tidak bisa terhubung ke api.anthropic.com (diblokir / SSL / firewall).\n"
        . "   Minta provider hosting membuka akses keluar HTTPS ke api.anthropic.com.\n";
} elseif ($status === 401) {
    echo "❌ API key salah atau sudah dihapus. Buat key baru di console.anthropic.com.\n";
} elseif ($status === 400 && stripos((string) $body, 'credit') !== false) {
    echo "❌ Saldo/kredit Anthropic habis atau belum diisi. Isi saldo di console.anthropic.com (Billing).\n";
} elseif ($status === 404 || stripos((string) $body, 'model') !== false) {
    echo "❌ Nama model tidak dikenali. Ganti 'model' di config/ai.php (lihat daftar model di docs.claude.com).\n";
} elseif ($status === 403) {
    echo "❌ Akses ditolak (key tidak punya izin / wilayah). Cek pengaturan akun di console.anthropic.com.\n";
} elseif ($status === 429) {
    echo "❌ Terlalu banyak permintaan / batas pemakaian tercapai. Tunggu sebentar atau naikkan limit.\n";
} else {
    echo "❌ Lihat pesan 'Respon server' di atas untuk detailnya.\n";
}