<?php
// Status perangkat milik customer yang sedang login (JSON).

session_start();

require_once "../config/auth.php";
requireLogin();
require_once "../config/database.php";
requireRole('customer');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$userId = (int) ($_SESSION['user_id'] ?? 0);

try {
    // Monitoring dianggap hidup jika MikroTik melapor dalam 3 menit terakhir.
    $row = $conn->query("
        SELECT COALESCE(MAX(last_report) >= NOW() - INTERVAL 3 MINUTE, 0) AS aktif
        FROM monitor_status
    ")->fetch_assoc();
    $monitorAktif = (bool) $row['aktif'];

    $stmt = $conn->prepare("
        SELECT p.nama, p.mac,
               COALESCE(p.last_seen >= NOW() - INTERVAL 3 MINUTE, 0) AS online,
               TIMESTAMPDIFF(SECOND, p.last_seen, NOW()) AS detik_lalu
        FROM perangkat p
        JOIN customers c ON c.id = p.customer_id
        WHERE c.user_id = ?
        ORDER BY p.id
    ");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->bind_result($nama, $mac, $online, $detikLalu);

    $devices = [];
    while ($stmt->fetch()) {
        $devices[] = [
            'nama'       => $nama,
            'mac'        => $mac,
            'status'     => !$monitorAktif ? 'unknown' : ($online ? 'online' : 'offline'),
            'detik_lalu' => $detikLalu === null ? null : (int) $detikLalu,
        ];
    }

    echo json_encode(['devices' => $devices]);
} catch (Throwable $e) {
    error_log('Device status YESNET: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Status perangkat gagal dimuat']);
}
