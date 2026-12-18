<?php
declare(strict_types=1);

/**
 * YESNET - Data real-time "Internet Saya" (JSON).
 * Mengembalikan MAC address, uptime, IP, dan bandwidth saat ini milik pelanggan yang login.
 *
 * Sumber data:
 *   1. Router MikroTik (PPPoE active + monitor-traffic) jika config/mikrotik.php aktif.
 *   2. Jika router tidak tersedia: MAC dari tabel customers (bila kolomnya ada).
 *      Bandwidth & uptime TIDAK dikarang; dikembalikan null.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/auth.php';
requireLogin();
require_once __DIR__ . '/../config/database.php';
requireRole('customer');
require_once __DIR__ . '/../inc/routeros_api.php';

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

$userId = (int) ($_SESSION['user_id'] ?? 0);

/* Lepas kunci sesi agar polling tidak memblokir halaman lain. */
session_write_close();

function liveRespond(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($userId <= 0) {
    liveRespond(401, ['ok' => false, 'error' => 'Sesi berakhir. Silakan login kembali.']);
}

/* ======================== HELPER ======================== */

function liveColumns(mysqli $conn, string $table): array
{
    $columns = [];
    $stmt = $conn->prepare(
        'SELECT column_name FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $stmt->bind_result($name);
    while ($stmt->fetch()) {
        $columns[strtolower((string) $name)] = (string) $name;
    }
    $stmt->close();
    return $columns;
}

/** Ambil seluruh baris prepared statement (dengan/tanpa mysqlnd). */
function liveFetchAll(mysqli_stmt $stmt): array
{
    if (method_exists($stmt, 'get_result')) {
        $result = @$stmt->get_result();
        if ($result instanceof mysqli_result) {
            return $result->fetch_all(MYSQLI_ASSOC);
        }
    }

    $metadata = $stmt->result_metadata();
    if (!$metadata) {
        return [];
    }

    $row = [];
    $bind = [];
    foreach ($metadata->fetch_fields() as $field) {
        $row[$field->name] = null;
        $bind[] = &$row[$field->name];
    }
    call_user_func_array([$stmt, 'bind_result'], $bind);

    $rows = [];
    while ($stmt->fetch()) {
        $rows[] = array_map(static fn ($v) => $v, $row);
    }
    $metadata->free();

    return $rows;
}

function liveFirstColumn(array $columns, array $candidates): ?string
{
    foreach ($candidates as $candidate) {
        if (isset($columns[$candidate])) {
            return $columns[$candidate];
        }
    }
    return null;
}

function liveNormalizeMac($value): ?string
{
    $hex = strtoupper(preg_replace('/[^0-9a-fA-F]/', '', (string) $value) ?? '');
    if (strlen($hex) !== 12) {
        return null;
    }
    return implode(':', str_split($hex, 2));
}

/** "1w2d3h4m5s" atau "2d03:04:05" atau "03:04:05" -> detik */
function liveParseUptime($value): ?int
{
    $value = trim((string) $value);
    if ($value === '') {
        return null;
    }

    $seconds = 0;
    $matched = false;

    if (preg_match('/(\d+):(\d{2}):(\d{2})$/', $value, $clock)) {
        $seconds += (int) $clock[1] * 3600 + (int) $clock[2] * 60 + (int) $clock[3];
        $value = substr($value, 0, -strlen($clock[0]));
        $matched = true;
    }

    $units = ['w' => 604800, 'd' => 86400, 'h' => 3600, 'm' => 60, 's' => 1];
    if (preg_match_all('/(\d+)([wdhms])/', $value, $parts, PREG_SET_ORDER)) {
        foreach ($parts as $part) {
            $seconds += (int) $part[1] * $units[$part[2]];
        }
        $matched = true;
    }

    return $matched ? $seconds : null;
}

/* ======================== CUSTOMER ======================== */

try {
    $customerColumns = liveColumns($conn, 'customers');
} catch (Throwable $e) {
    error_log('Usage live YESNET: gagal membaca struktur customers: ' . $e->getMessage());
    liveRespond(503, ['ok' => false, 'error' => 'Data sementara tidak tersedia.']);
}

$pppoeColumn = liveFirstColumn($customerColumns, [
    'pppoe_username', 'pppoe_user', 'username_pppoe', 'user_pppoe', 'pppoe', 'pppoe_secret', 'secret_name',
]);
$macColumn = liveFirstColumn($customerColumns, [
    'mac_address', 'mac', 'mac_ont', 'ont_mac', 'mac_router', 'router_mac',
]);

$select = ['`id`'];
if ($pppoeColumn !== null) {
    $select[] = "`{$pppoeColumn}` AS pppoe_username";
}
if ($macColumn !== null) {
    $select[] = "`{$macColumn}` AS mac_address";
}

try {
    $stmt = $conn->prepare('SELECT ' . implode(', ', $select) . ' FROM customers WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $customer = liveFetchAll($stmt)[0] ?? null;
    $stmt->close();
} catch (Throwable $e) {
    error_log('Usage live YESNET customer query failed: ' . $e->getMessage());
    liveRespond(503, ['ok' => false, 'error' => 'Data sementara tidak tersedia.']);
}

if (!$customer) {
    liveRespond(404, ['ok' => false, 'error' => 'Data customer tidak ditemukan.']);
}

$customerId = (int) $customer['id'];
$pppoeUser = trim((string) ($customer['pppoe_username'] ?? ''));
$dbMac = liveNormalizeMac($customer['mac_address'] ?? '');

$data = [
    'source'         => 'none',
    'online'         => null,
    'mac_address'    => $dbMac,
    'ip_address'     => null,
    'uptime_seconds' => null,
    'download_bps'   => null,
    'upload_bps'     => null,
    'message'        => null,
    'checked_at'     => date('c'),
];

/* ======================== ROUTER ======================== */

$configFile = __DIR__ . '/../config/mikrotik.php';
$config = is_file($configFile) ? (require $configFile) : [];
$routerEnabled = is_array($config) && !empty($config['enabled']);

if (!$routerEnabled) {
    $data['source'] = $dbMac !== null ? 'database' : 'none';
    $data['message'] = 'Monitoring real-time belum terhubung ke router.';
    liveRespond(200, ['ok' => true, 'data' => $data]);
}

if ($pppoeUser === '') {
    $data['source'] = $dbMac !== null ? 'database' : 'none';
    $data['message'] = 'Akun PPPoE belum terhubung ke data pelanggan. Hubungi Customer Service.';
    if ($pppoeColumn === null) {
        error_log('Usage live YESNET: kolom username PPPoE tidak ditemukan di tabel customers.');
    }
    liveRespond(200, ['ok' => true, 'data' => $data]);
}

/* Cache singkat per pelanggan agar router tidak dibanjiri permintaan. */
$cacheSeconds = max(0, (int) ($config['cache_seconds'] ?? 2));
$cacheFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
    . 'yesnet_live_' . hash('sha256', 'customer:' . $customerId) . '.json';

if ($cacheSeconds > 0 && is_file($cacheFile) && (time() - (int) @filemtime($cacheFile)) < $cacheSeconds) {
    $cached = json_decode((string) @file_get_contents($cacheFile), true);
    if (is_array($cached)) {
        liveRespond(200, ['ok' => true, 'data' => $cached]);
    }
}

$api = new RouterOsApi();

try {
    $api->connect(
        (string) ($config['host'] ?? ''),
        (int) ($config['port'] ?? 8728),
        (string) ($config['username'] ?? ''),
        (string) ($config['password'] ?? ''),
        (float) ($config['timeout'] ?? 3),
        !empty($config['ssl']),
        !empty($config['ssl_verify'])
    );

    $data['source'] = 'router';

    $active = $api->command('/ppp/active/print', [], ['name' => $pppoeUser]);
    $session = $active[0] ?? null;

    if ($session === null) {
        $data['online'] = false;
        $data['message'] = 'Perangkat sedang offline atau tidak terhubung ke jaringan.';
    } else {
        $data['online'] = true;
        $data['mac_address'] = liveNormalizeMac($session['caller-id'] ?? '') ?? $dbMac;
        $data['ip_address'] = filter_var($session['address'] ?? '', FILTER_VALIDATE_IP) ?: null;
        $data['uptime_seconds'] = liveParseUptime($session['uptime'] ?? '');

        $interface = str_replace(
            '{user}',
            $pppoeUser,
            (string) ($config['pppoe_interface_format'] ?? '<pppoe-{user}>')
        );

        try {
            $traffic = $api->command('/interface/monitor-traffic', ['interface' => $interface, 'once' => '']);
            $row = $traffic[0] ?? [];
            /* Dari sisi router: tx = data ke pelanggan (download), rx = dari pelanggan (upload). */
            $data['download_bps'] = is_numeric($row['tx-bits-per-second'] ?? null) ? (int) $row['tx-bits-per-second'] : null;
            $data['upload_bps'] = is_numeric($row['rx-bits-per-second'] ?? null) ? (int) $row['rx-bits-per-second'] : null;
        } catch (Throwable $e) {
            error_log('Usage live YESNET monitor-traffic failed for customer ' . $customerId . ': ' . $e->getMessage());
            $data['message'] = 'Bandwidth real-time belum dapat dibaca.';
        }
    }
} catch (Throwable $e) {
    error_log('Usage live YESNET router error for customer ' . $customerId . ': ' . $e->getMessage());
    $data['source'] = $dbMac !== null ? 'database' : 'none';
    $data['online'] = null;
    $data['message'] = 'Data real-time sementara tidak tersedia.';
} finally {
    $api->close();
}

if ($cacheSeconds > 0 && $data['source'] === 'router') {
    @file_put_contents($cacheFile, json_encode($data), LOCK_EX);
}

liveRespond(200, ['ok' => true, 'data' => $data]);