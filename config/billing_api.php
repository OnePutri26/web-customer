<?php

/*
|--------------------------------------------------------------------------
| Koneksi ke API Billing (sesuai dokumen "Dokumentasi API")
|--------------------------------------------------------------------------
| Taruh di: config/billing_api.php  (sejajar config/cid.php)
|
| Pengaturan (pilih SALAH SATU cara, JANGAN ditulis di file ini):
|
| A. Environment server (sama seperti YESNET_DIAGNOSTICS_KEY):
|   YESNET_BILLING_URL       contoh: https://billing.domain-anda.com   (tanpa /api)
|   YESNET_BILLING_USERNAME  username admin billing
|   YESNET_BILLING_PASSWORD  password admin billing
|   YESNET_BILLING_CACHE_DIR (opsional) folder untuk simpan token,
|                            sebaiknya di LUAR public_html
|
| B. Kalau hosting tidak bisa mengisi environment: buat file
|    config/billing_api_secret.php berisi:
|      <?php return [
|          'YESNET_BILLING_URL'      => 'https://billing.domain-anda.com',
|          'YESNET_BILLING_USERNAME' => '...',
|          'YESNET_BILLING_PASSWORD' => '...',
|      ];
|    File .php tidak menampilkan isinya bila dibuka dari browser.
|    Jangan masukkan file ini ke repository.
|
| Hanya dipanggil dari PHP (server). Jangan pernah dari JavaScript browser.
*/

const YN_BILLING_TIMEOUT = 15;          // detik
const YN_BILLING_ERR_NO_TOKEN = 100;    // "API Token is required"

function yn_billing_env(string $name, bool $required = true): string
{
    $v = getenv($name);
    if ($v === false || $v === '') {
        $v = $_SERVER[$name] ?? $_ENV[$name] ?? '';
    }
    if ($v === '') {
        static $secret = null;
        if ($secret === null) {
            $file = __DIR__ . '/billing_api_secret.php';
            $secret = is_file($file) ? (array) (require $file) : [];
        }
        $v = $secret[$name] ?? '';
    }
    if ($required && $v === '') {
        throw new RuntimeException("Environment {$name} belum diisi.");
    }
    return (string) $v;
}

function yn_billing_base_url(): string
{
    return rtrim(yn_billing_env('YESNET_BILLING_URL'), '/') . '/api';
}

function yn_billing_cache_file(string $name): string
{
    $dir = yn_billing_env('YESNET_BILLING_CACHE_DIR', false);
    if ($dir === '') {
        $dir = sys_get_temp_dir() . '/yesnet_billing';
    }
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    return rtrim($dir, '/') . '/' . $name;
}

/**
 * Kirim satu request mentah ke API billing.
 * Ingat: API ini mengirim HTTP 200 walau gagal, jadi selalu cek is_error.
 */
function yn_billing_http(string $method, string $path, array $params = [], ?string $token = null): array
{
    $url = yn_billing_base_url() . '/' . ltrim($path, '/');
    $ch = curl_init();
    $headers = ['Accept: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    if (strtoupper($method) === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    } elseif ($params) {
        $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($params);
    }

    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => YN_BILLING_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $body = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        throw new RuntimeException('Tidak bisa terhubung ke server billing: ' . $curlErr);
    }
    $json = json_decode($body, true);
    if (!is_array($json)) {
        throw new RuntimeException("Respons billing bukan JSON (HTTP {$httpCode}).");
    }
    return $json;
}

function yn_billing_error_message(array $res): string
{
    $msg = $res['message'] ?? '';
    if ($msg === '' && !empty($res['errors'])) {
        $msg = implode('; ', array_map('strval', (array) $res['errors']));
    }
    return $msg !== '' ? $msg : 'Kesalahan tidak diketahui dari server billing.';
}

/**
 * 1. LOGIN — ambil token, simpan di cache sampai hampir kedaluwarsa.
 */
function yn_billing_token(bool $forceLogin = false): string
{
    $file = yn_billing_cache_file('token.json');

    if (!$forceLogin && is_file($file)) {
        $c = json_decode((string) file_get_contents($file), true);
        if (!empty($c['token']) && ($c['expires_at'] ?? 0) > time() + 60) {
            return $c['token'];
        }
    }

    $res = yn_billing_http('POST', 'login', [
        'username' => yn_billing_env('YESNET_BILLING_USERNAME'),
        'password' => yn_billing_env('YESNET_BILLING_PASSWORD'),
    ]);
    if (!empty($res['is_error']) || empty($res['data']) || !is_string($res['data'])) {
        throw new RuntimeException('Login billing gagal: ' . yn_billing_error_message($res));
    }
    $token = $res['data'];

    // Ambil masa berlaku dari isi JWT (exp). Kalau tidak ada, pakai 15 jam
    // (default server 16 jam, dikurangi 1 jam sebagai jaga-jaga).
    $expiresAt = time() + 15 * 3600;
    $parts = explode('.', $token);
    if (count($parts) === 3) {
        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        if (!empty($payload['exp'])) {
            $expiresAt = min($expiresAt, (int) $payload['exp'] - 300);
        }
    }

    file_put_contents($file, json_encode(['token' => $token, 'expires_at' => $expiresAt]), LOCK_EX);
    @chmod($file, 0600);
    return $token;
}

/**
 * Panggil endpoint yang butuh token. Kalau token ditolak, login ulang sekali.
 */
function yn_billing_get(string $path, array $query = []): array
{
    $res = yn_billing_http('GET', $path, $query, yn_billing_token());

    if (!empty($res['is_error'])) {
        // Token kosong/kedaluwarsa/ditolak → login ulang lalu coba sekali lagi.
        $res = yn_billing_http('GET', $path, $query, yn_billing_token(true));
    }
    if (!empty($res['is_error'])) {
        $code = $res['error_code'] ?? '-';
        throw new RuntimeException("Billing error ({$code}): " . yn_billing_error_message($res));
    }
    return $res;
}

/**
 * 2. DAFTAR PELANGGAN
 * $page: angka, atau 'all' untuk semua data.
 * $filters: id, category, apartment_id, active, include, exclude, dll.
 * Hasil: ['data' => [...], 'meta' => ['current_page','last_page','per_page','total']]
 */
function yn_billing_customers(?string $keyword = null, int|string $page = 1, array $filters = []): array
{
    $query = ['page' => $page] + $filters;
    if ($keyword !== null && $keyword !== '') {
        $query['keyword'] = $keyword;
    }
    $res = yn_billing_get('customer/list', $query);
    return ['data' => (array) ($res['data'] ?? []), 'meta' => (array) ($res['_meta'] ?? [])];
}

/**
 * Cari satu pelanggan berdasarkan nomor referensi (ref_no) yang PERSIS sama.
 * Keyword di API bersifat pencarian bebas, jadi hasilnya dicocokkan lagi di sini.
 */
function yn_billing_find_by_ref(string $refNo): ?array
{
    $refNo = trim($refNo);
    if ($refNo === '') {
        return null;
    }
    foreach (yn_billing_customers($refNo, 'all')['data'] as $row) {
        if (strcasecmp((string) ($row['ref_no'] ?? ''), $refNo) === 0) {
            return $row;
        }
    }
    return null;
}

/**
 * 3. DAFTAR SIKLUS — disimpan di cache 1 jam karena jarang berubah.
 * Hasil: [id_siklus => ['label' => 'Cycle 1', 'notes' => 'Tgl 01 - 07', ...]]
 */
function yn_billing_cycles(): array
{
    $file = yn_billing_cache_file('cycles.json');
    if (is_file($file) && filemtime($file) > time() - 3600) {
        $c = json_decode((string) file_get_contents($file), true);
        if (is_array($c)) {
            return $c;
        }
    }

    // Sesuai dokumen: cukup group_by=cycle_bills. Kalau server membagi hasil
    // per halaman (_meta.last_page > 1), ambil ulang dengan page=all.
    $res = yn_billing_get('category/list', ['group_by' => 'cycle_bills']);
    $meta = (array) ($res['_meta'] ?? []);
    if ((int) ($meta['last_page'] ?? 1) > 1) {
        $res = yn_billing_get('category/list', ['group_by' => 'cycle_bills', 'page' => 'all']);
    }
    $out = [];
    foreach ((array) ($res['data'] ?? []) as $row) {
        if (isset($row['id'])) {
            $out[(int) $row['id']] = $row;
        }
    }
    // Hasil kosong tidak disimpan, supaya dicoba lagi pada pemanggilan berikutnya.
    if ($out) {
        file_put_contents($file, json_encode($out), LOCK_EX);
    }
    return $out;
}

/**
 * Ringkasan data pelanggan billing yang siap ditampilkan di halaman CID.
 */
function yn_billing_summary(array $c): array
{
    $cycles = [];
    try {
        $cycles = yn_billing_cycles();
    } catch (Throwable $e) {
        // Siklus gagal dimuat → tetap tampilkan nama siklus dari data pelanggan.
    }
    $cycle = $cycles[(int) ($c['cycle'] ?? 0)] ?? null;

    return [
        'ref_no'          => $c['ref_no'] ?? '',
        'nama'            => $c['name'] ?? '',
        'paket'           => $c['item_name'] ?? '',
        'alamat'          => ($c['full_address'] ?? '') ?: ($c['address'] ?? ''),
        'status'          => $c['status_label'] ?? ($c['status'] ?? ''),
        'aktif'           => empty($c['is_deactive']),
        'internet_aktif'  => (int) ($c['is_internet_active'] ?? 0) === 1,
        'siklus'          => $cycle['label'] ?? ($c['cycle_name'] ?? ''),
        'siklus_tanggal'  => $cycle['notes'] ?? '',
        'periode_tagihan' => $c['billing_period'] ?? '',
        'tanggal_tagihan' => $c['bill_at'] ?? '',
    ];
}