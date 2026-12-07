<?php
declare(strict_types=1);

/*
| YESNET - Foto bukti laporan gangguan.
| Hanya pemilik laporan yang bisa membuka fotonya.
*/

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/database.php';
requireRole('customer');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$complaintId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$userId = (int) ($_SESSION['user_id'] ?? 0);

if (!$complaintId || $complaintId < 1 || $userId <= 0) {
    http_response_code(404);
    exit;
}

$mime = '';
$contents = '';

try {
    $stmt = $conn->prepare("
        SELECT a.mime_type, a.contents
        FROM complaint_attachments a
        JOIN complaint c ON c.id = a.complaint_id
        JOIN customers cu ON cu.id = c.id_customer
        WHERE a.complaint_id = ? AND cu.user_id = ?
        ORDER BY a.id DESC
        LIMIT 1
    ");
    $stmt->bind_param('ii', $complaintId, $userId);
    $stmt->execute();
    /* bind_result agar tetap jalan di hosting tanpa mysqlnd */
    $stmt->store_result();
    $stmt->bind_result($mime, $contents);
    $found = $stmt->fetch();
    $stmt->close();
} catch (Throwable $e) {
    error_log('Complaint attachment YESNET: ' . $e->getMessage());
    $found = false;
}

if (!$found || !in_array((string) $mime, ['image/jpeg', 'image/png', 'image/webp'], true) || (string) $contents === '') {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . strlen((string) $contents));
header('Content-Disposition: inline; filename="bukti-laporan-' . $complaintId . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
echo $contents;