<?php
// Penerima laporan MAC address aktif dari MikroTik.

require_once __DIR__ . '/../config/monitor_token.php';

header('Content-Type: text/plain; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Hanya menerima POST');
}

if (strlen(MONITOR_TOKEN) < 32) {
    http_response_code(500);
    exit('Token di config/monitor_token.php belum diganti (minimal 32 karakter)');
}

if (!hash_equals(MONITOR_TOKEN, (string) ($_SERVER['HTTP_X_TOKEN'] ?? ''))) {
    http_response_code(403);
    exit('Token salah');
}

require_once __DIR__ . '/../config/database.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    preg_match_all(
        '/(?:[0-9A-F]{2}:){5}[0-9A-F]{2}/',
        strtoupper((string) file_get_contents('php://input')),
        $match
    );
    $macs = array_values(array_unique($match[0]));

    $stmt = $conn->prepare("UPDATE perangkat SET last_seen = NOW() WHERE mac = ?");
    foreach ($macs as $mac) {
        $stmt->bind_param('s', $mac);
        $stmt->execute();
    }
    $stmt->close();

    $jumlah = count($macs);
    $stmt = $conn->prepare("
        INSERT INTO monitor_status (id, last_report, jumlah_mac) VALUES (1, NOW(), ?)
        ON DUPLICATE KEY UPDATE last_report = NOW(), jumlah_mac = VALUES(jumlah_mac)
    ");
    $stmt->bind_param('i', $jumlah);
    $stmt->execute();

    echo "OK {$jumlah} MAC diterima";
} catch (Throwable $e) {
    error_log('Monitor YESNET: ' . $e->getMessage());
    http_response_code(500);
    echo 'Gagal menyimpan, periksa error log';
}
