<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once "../config/auth.php";

requireLogin();

require_once "../config/database.php";

requireRole('customer');

date_default_timezone_set('Asia/Jakarta');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);


/*
|--------------------------------------------------------------------------
| PENGATURAN
|--------------------------------------------------------------------------
*/

/*
 * Masa tampil chat untuk customer (dalam jam). 24 = 1 hari (rolling 24 jam).
 * Isi 0 untuk mematikan (chat tampil selamanya).
 */
const CHAT_RETENTION_HOURS = 24;

/*
 * false = pesan lama hanya DISEMBUNYIKAN dari customer (data tetap ada untuk
 *         riwayat admin / laporan).
 * true  = pesan lama juga DIHAPUS PERMANEN dari database (dibersihkan otomatis
 *         secara berkala saat ada customer membuka halaman chat).
 */
const CHAT_PURGE_OLD = false;

/*
 * false = YeNa langsung menampilkan data akun & tagihan (customer sudah login,
 *         jadi identitasnya sudah terverifikasi). Lebih cepat & simpel.
 * true  = customer diminta mengetik CID terlebih dahulu (alur lama).
 */
const YENA_ASK_CID = false;

const CHAT_MAX_LENGTH = 2000;
const CHAT_RATE_LIMIT_PER_MINUTE = 10;

/* Link yang boleh dijadikan tombol di dalam pesan. Harus sama dengan pola di JavaScript. */
const CHAT_LINK_PATTERN = '~(https://www\.sinaralamabadi\.com/(?:tagihan|paket\.php\?mode=direct)|https://wa\.me/[0-9]+(?:\?[A-Za-z0-9%._~=&+-]*)?|tel:\+?[0-9]+)~';

$chatContacts = require __DIR__ . '/../config/chat_contacts.php';

if (!is_array($chatContacts)) {
    $chatContacts = [];
}


/*
|--------------------------------------------------------------------------
| HELPER UMUM
|--------------------------------------------------------------------------
*/

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}


/**
 * Info tampilan untuk link di dalam pesan (label tombol + ikon).
 */
function chatLinkInfo(string $url): array
{
    if (strpos($url, 'tel:') === 0) {
        return [
            'label'    => '+' . preg_replace('/\D+/', '', $url),
            'icon'     => 'bi-telephone-fill',
            'type'     => 'tel',
            'external' => false,
        ];
    }

    if (strpos($url, 'https://wa.me/') === 0) {
        return ['label' => 'Chat WhatsApp', 'icon' => 'bi-whatsapp', 'type' => 'wa', 'external' => true];
    }

    if (strpos($url, '/tagihan') !== false) {
        return ['label' => 'Buka Halaman Pembayaran', 'icon' => 'bi-credit-card-fill', 'type' => 'pay', 'external' => true];
    }

    return ['label' => 'Lihat Pilihan Paket', 'icon' => 'bi-box-seam-fill', 'type' => 'package', 'external' => true];
}


/**
 * Mengubah teks pesan menjadi HTML aman. Link resmi ditampilkan sebagai tombol.
 */
function renderChatMessage(string $message): string
{
    $html = preg_replace_callback(CHAT_LINK_PATTERN, static function (array $matches): string {
        $url  = html_entity_decode($matches[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $info = chatLinkInfo($url);
        $attr = $info['external'] ? ' target="_blank" rel="noopener noreferrer"' : '';

        return '<a class="msg-link msg-link--' . $info['type'] . '" href="' . e($url) . '"' . $attr . '>'
            . '<i class="bi ' . $info['icon'] . '" aria-hidden="true"></i>'
            . '<span>' . e($info['label']) . '</span></a>';
    }, e($message));

    return nl2br($html ?? e($message), false);
}


function tableExists(mysqli $conn, string $table): bool
{
    static $cache = [];

    if (array_key_exists($table, $cache)) {
        return $cache[$table];
    }

    $safe   = addcslashes($conn->real_escape_string($table), '%_');
    $result = $conn->query("SHOW TABLES LIKE '{$safe}'");

    return $cache[$table] = ($result && $result->num_rows > 0);
}


function columnExists(mysqli $conn, string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;

    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    if (!tableExists($conn, $table)) {
        return $cache[$key] = false;
    }

    $safeTable  = str_replace('`', '', $table);
    $safeColumn = addcslashes($conn->real_escape_string($column), '%_');
    $result     = $conn->query("SHOW COLUMNS FROM `{$safeTable}` LIKE '{$safeColumn}'");

    return $cache[$key] = ($result && $result->num_rows > 0);
}


function firstAvailableColumn(mysqli $conn, string $table, array $candidates): ?string
{
    foreach ($candidates as $candidate) {
        if (columnExists($conn, $table, $candidate)) {
            return $candidate;
        }
    }

    return null;
}


/**
 * Mengambil seluruh hasil prepared statement.
 * Mendukung hosting dengan maupun tanpa mysqlnd.
 */
function statementFetchAll(mysqli_stmt $stmt): array
{
    if (method_exists($stmt, 'get_result')) {
        $result = $stmt->get_result();

        if ($result instanceof mysqli_result) {
            return $result->fetch_all(MYSQLI_ASSOC);
        }
    }

    $metadata = $stmt->result_metadata();

    if (!$metadata) {
        return [];
    }

    $row  = [];
    $bind = [];

    foreach ($metadata->fetch_fields() as $field) {
        $row[$field->name] = null;
        $bind[] = &$row[$field->name];
    }

    call_user_func_array([$stmt, 'bind_result'], $bind);

    $rows = [];

    while ($stmt->fetch()) {
        $copy = [];

        foreach ($row as $key => $value) {
            $copy[$key] = $value;
        }

        $rows[] = $copy;
    }

    $metadata->free();

    return $rows;
}


function normalizeSubscriptionStatus($status): string
{
    $status = strtolower(trim((string) $status));

    if (in_array($status, ['active', 'aktif'], true)) {
        return 'active';
    }

    if (in_array($status, ['pending', 'proses', 'menunggu_pemasangan', 'menunggu pemasangan'], true)) {
        return 'pending';
    }

    if (in_array($status, ['suspended', 'ditangguhkan'], true)) {
        return 'suspended';
    }

    if (in_array($status, ['terminated', 'berakhir', 'nonaktif'], true)) {
        return 'terminated';
    }

    return 'belum_berlangganan';
}


function jsonResponse(array $payload, int $status = 200): void
{
    http_response_code($status);

    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');

    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

    exit;
}


/** Hari ini: "14:05". Hari lain: "28 Nov, 14:05". */
function formatWaktuChat($datetime): string
{
    $time = strtotime((string) $datetime);

    if (!$time) {
        return '';
    }

    return date('Y-m-d', $time) === date('Y-m-d')
        ? date('H:i', $time)
        : date('d M, H:i', $time);
}


/**
 * sender_id = 0 pada sender_type 'cs' berarti balasan otomatis YeNa.
 */
function senderLabel(string $senderType, int $senderId): string
{
    if ($senderType === 'customer') {
        return 'Anda';
    }

    return $senderId === 0 ? 'YeNa' : 'Customer Care';
}


function retentionLabel(): string
{
    $hours = (int) CHAT_RETENTION_HOURS;

    if ($hours > 0 && $hours % 24 === 0) {
        return ($hours / 24) . ' hari';
    }

    return $hours . ' jam';
}


function assetVersion(string $relativePath): int
{
    $file = __DIR__ . '/' . $relativePath;

    return is_file($file) ? (int) filemtime($file) : 1;
}


/*
|--------------------------------------------------------------------------
| FAQ OTOMATIS
|--------------------------------------------------------------------------
*/

function findAutoReply(mysqli $conn, string $message, string $topic): ?string
{
    if (
        !columnExists($conn, 'faq_auto_replies', 'keywords') ||
        !columnExists($conn, 'faq_auto_replies', 'answer') ||
        !columnExists($conn, 'faq_auto_replies', 'topic') ||
        !columnExists($conn, 'faq_auto_replies', 'is_active')
    ) {
        return null;
    }

    try {
        $stmt = $conn->prepare("
            SELECT keywords, answer
            FROM faq_auto_replies
            WHERE is_active = 1
              AND topic IN (?, 'general')
        ");
        $stmt->bind_param("s", $topic);
        $stmt->execute();
        $rows = statementFetchAll($stmt);
        $stmt->close();

        $bestAnswer = null;
        $bestScore  = 0;

        foreach ($rows as $row) {
            $score = 0;

            foreach (explode(',', (string) $row['keywords']) as $keyword) {
                $keyword = trim($keyword);

                if ($keyword !== '' && mb_stripos($message, $keyword) !== false) {
                    $score++;
                }
            }

            if ($score > $bestScore) {
                $bestScore  = $score;
                $bestAnswer = (string) $row['answer'];
            }
        }

        return $bestAnswer;

    } catch (Throwable $e) {
        error_log('Chat YESNET auto reply failed: ' . $e->getMessage());

        return null;
    }
}


/*
|--------------------------------------------------------------------------
| ROOM CHAT (chat_rooms)
|--------------------------------------------------------------------------
*/

function findRoomId(mysqli $conn, int $customerId): ?int
{
    $stmt = $conn->prepare("
        SELECT id
        FROM chat_rooms
        WHERE id_customer = ?
          AND status <> 'closed'
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->bind_param("i", $customerId);
    $stmt->execute();
    $rows = statementFetchAll($stmt);
    $stmt->close();

    return isset($rows[0]['id']) ? (int) $rows[0]['id'] : null;
}


function getOrCreateRoomId(mysqli $conn, int $customerId): int
{
    $roomId = findRoomId($conn, $customerId);

    if ($roomId !== null) {
        return $roomId;
    }

    $stmt = $conn->prepare("
        INSERT INTO chat_rooms (id_customer, status, created_at)
        VALUES (?, 'open', NOW())
    ");
    $stmt->bind_param("i", $customerId);
    $stmt->execute();
    $newId = (int) $conn->insert_id;
    $stmt->close();

    return $newId;
}


/**
 * True bila Customer Care (manusia) sudah mengambil alih room ini.
 * - Jika kolom chat_rooms.ai_mode ada: ai_mode = 0 berarti diambil alih.
 * - Jika tidak ada, tetapi kolom assigned_to ada: terisi berarti sudah ditangani.
 */
function roomHandledByCs(mysqli $conn, ?int $roomId): bool
{
    if ($roomId === null) {
        return false;
    }

    $column = firstAvailableColumn($conn, 'chat_rooms', ['ai_mode', 'assigned_to']);

    if ($column === null) {
        return false;
    }

    $stmt = $conn->prepare("SELECT `{$column}` AS v FROM chat_rooms WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $roomId);
    $stmt->execute();
    $rows = statementFetchAll($stmt);
    $stmt->close();

    if (!isset($rows[0]) || $rows[0]['v'] === null) {
        return false;
    }

    return $column === 'ai_mode'
        ? (int) $rows[0]['v'] === 0
        : (int) $rows[0]['v'] > 0;
}


/*
|--------------------------------------------------------------------------
| PESAN (chat_messages)
| Kolom `topic` bersifat opsional agar tetap berjalan pada tabel lama.
|--------------------------------------------------------------------------
*/

function fetchRoomMessages(
    mysqli $conn,
    int $roomId,
    string $topic,
    bool $hasTopic,
    int $afterId,
    int $limit
): array {
    $sql = "
        SELECT id, sender_type, sender_id, message, created_at
        FROM chat_messages
        WHERE id_room = ?
          AND id > ?
    ";

    if (CHAT_RETENTION_HOURS > 0) {
        $sql .= " AND created_at >= (NOW() - INTERVAL " . (int) CHAT_RETENTION_HOURS . " HOUR) ";
    }

    if ($hasTopic) {
        $sql .= " AND topic = ? ";
    }

    // Riwayat awal: ambil N pesan TERBARU (bukan N pesan terlama), lalu urutkan naik.
    if ($afterId === 0) {
        $sql = "SELECT * FROM ({$sql} ORDER BY id DESC LIMIT " . (int) $limit . ") AS latest ORDER BY id ASC";
    } else {
        $sql .= " ORDER BY id ASC LIMIT " . (int) $limit;
    }

    $stmt = $conn->prepare($sql);

    if ($hasTopic) {
        $stmt->bind_param("iis", $roomId, $afterId, $topic);
    } else {
        $stmt->bind_param("ii", $roomId, $afterId);
    }

    $stmt->execute();
    $rows = statementFetchAll($stmt);
    $stmt->close();

    return $rows;
}


function insertChatMessage(
    mysqli $conn,
    int $roomId,
    string $senderType,
    int $senderId,
    string $message,
    string $topic,
    bool $hasTopic
): int {
    if ($hasTopic) {
        $stmt = $conn->prepare("
            INSERT INTO chat_messages
                (id_room, sender_type, sender_id, message, topic, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        $stmt->bind_param("isiss", $roomId, $senderType, $senderId, $message, $topic);
    } else {
        $stmt = $conn->prepare("
            INSERT INTO chat_messages
                (id_room, sender_type, sender_id, message, created_at)
            VALUES (?, ?, ?, ?, NOW())
        ");
        $stmt->bind_param("isis", $roomId, $senderType, $senderId, $message);
    }

    $stmt->execute();
    $id = (int) $conn->insert_id;
    $stmt->close();

    return $id;
}


/** Tandai balasan Customer Care / asisten sebagai sudah dibaca customer. */
function markCsMessagesRead(mysqli $conn, int $roomId): void
{
    try {
        if (!columnExists($conn, 'chat_messages', 'is_read')) {
            return;
        }

        $stmt = $conn->prepare("
            UPDATE chat_messages
            SET is_read = 1
            WHERE id_room = ?
              AND sender_type <> 'customer'
              AND is_read = 0
        ");
        $stmt->bind_param("i", $roomId);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('Chat YESNET mark read failed: ' . $e->getMessage());
    }
}


/** Hapus permanen pesan yang melewati masa tampil (hanya bila CHAT_PURGE_OLD = true). */
function purgeOldChatMessages(mysqli $conn): void
{
    if (!CHAT_PURGE_OLD || CHAT_RETENTION_HOURS <= 0) {
        return;
    }

    try {
        $conn->query(
            "DELETE FROM chat_messages
             WHERE created_at < (NOW() - INTERVAL " . (int) CHAT_RETENTION_HOURS . " HOUR)
             LIMIT 500"
        );
    } catch (Throwable $e) {
        error_log('Chat YESNET purge failed: ' . $e->getMessage());
    }
}


/** Waktu server database saat ini (agar jam pesan baru sama dengan jam di riwayat). */
function databaseNow(mysqli $conn): string
{
    try {
        $result = $conn->query('SELECT NOW() AS now');
        $row    = $result ? $result->fetch_assoc() : null;

        if (!empty($row['now'])) {
            return (string) $row['now'];
        }
    } catch (Throwable $e) {
        error_log('Chat YESNET NOW() failed: ' . $e->getMessage());
    }

    return date('Y-m-d H:i:s');
}


/*
|--------------------------------------------------------------------------
| KONTAK WHATSAPP / TELEPON
|--------------------------------------------------------------------------
*/

function normalizeWaNumber(string $number): string
{
    $digits = preg_replace('/\D+/', '', $number);

    if ($digits === '' || $digits === null) {
        return '';
    }

    if (strpos($digits, '0') === 0) {
        return '62' . substr($digits, 1);
    }

    if (strpos($digits, '8') === 0) {
        return '62' . $digits;
    }

    return $digits;
}


/**
 * Hanya memilih wilayah jika lokasi pelanggan menyebutnya dengan jelas.
 */
function detectRegion(array $customer): string
{
    $text = '';

    foreach (['kota', 'city', 'wilayah', 'area', 'kabupaten', 'provinsi', 'alamat', 'address'] as $column) {
        if (!empty($customer[$column])) {
            $text .= ' ' . $customer[$column];
        }
    }

    if (preg_match('/jakarta|dki/i', $text)) {
        return 'jakarta';
    }

    return preg_match('/jawa timur|jatim|surabaya/i', $text) ? 'surabaya' : '';
}


/**
 * Nomor kontak untuk tombol halaman. Bila wilayah tidak terdeteksi,
 * pakai nomor pertama yang tersedia agar tombol tetap muncul.
 */
function resolveContactNumber(array $contacts, string $region, string $kind): string
{
    $order = $region !== '' ? [$region, 'jakarta', 'surabaya'] : ['jakarta', 'surabaya'];

    foreach (array_unique($order) as $contactRegion) {
        $number = normalizeWaNumber((string) ($contacts[$contactRegion][$kind] ?? ''));

        if ($number !== '') {
            return $number;
        }
    }

    return '';
}


function buildPageContact(array $contacts, string $region, string $kind, string $waText): array
{
    $number = resolveContactNumber($contacts, $region, $kind);

    return [
        'number' => $number,
        'wa'     => $number !== '' ? 'https://wa.me/' . $number . '?text=' . rawurlencode($waText) : '',
        'tel'    => $number !== '' ? 'tel:+' . $number : '',
    ];
}


/*
|--------------------------------------------------------------------------
| YENA: ASISTEN VIRTUAL
| Jawaban data akun dan alur menu diberikan YeNa; FAQ berasal dari tabel FAQ aktif.
|--------------------------------------------------------------------------
*/

function yenaValue(string $value): string
{
    return $value !== '' ? $value : 'Tidak tersedia';
}


function formatYenaDate($value): string
{
    $value = trim((string) $value);

    if ($value === '') {
        return 'Tidak tersedia';
    }

    $timestamp = strtotime($value);

    return $timestamp ? date('d M Y', $timestamp) : $value;
}


function yenaMenu(): string
{
    return "Silakan pilih menu (ketik angkanya atau tekan tombol di bawah):\n"
        . "1️⃣ Cek Tagihan & Pembayaran\n"
        . "2️⃣ Laporan Gangguan Internet\n"
        . "3️⃣ Daftar Berlangganan Baru";
}


/**
 * "1", "1.", "1)", "1️⃣" -> "1". "menu" / "kembali" / "batal" -> "0".
 * Teks lain dikembalikan apa adanya.
 */
function yenaNormalizeChoice(string $answer): string
{
    $answer = trim($answer);

    if (preg_match('/^(menu|menu utama|kembali|batal)$/iu', $answer)) {
        return '0';
    }

    if (preg_match('/^([0-9])(?:\x{FE0F}?\x{20E3})?[.)]?$/u', $answer, $matches)) {
        return $matches[1];
    }

    return $answer;
}


function yenaSupportMessage(string $team, string $region, array $contacts, array $customer): string
{
    $teamLabel = $team === 'tech' ? 'Technical Support' : 'Customer Care';
    $cid       = trim((string) ($customer['cid'] ?? ''));

    $waText = 'Halo ' . $teamLabel . ' Yesnet, saya ' . (string) ($customer['nama'] ?? 'pelanggan');
    if ($cid !== '') {
        $waText .= ' (CID ' . $cid . ')';
    }
    $waText .= ', mohon bantuannya.';

    $regions      = $region !== '' ? [$region] : ['jakarta', 'surabaya'];
    $regionLabels = ['jakarta' => 'Jakarta', 'surabaya' => 'Jawa Timur'];
    $links        = [];

    foreach ($regions as $contactRegion) {
        $number = normalizeWaNumber((string) ($contacts[$contactRegion][$team] ?? ''));

        if ($number === '') {
            continue;
        }

        $label   = $regionLabels[$contactRegion] ?? $contactRegion;
        $links[] = 'WhatsApp ' . $label . ': https://wa.me/' . $number . '?text=' . rawurlencode($waText);
        $links[] = 'Telepon ' . $label . ': tel:+' . $number;
    }

    if ($links === []) {
        return '📞 ' . $teamLabel . ":\nNomor kontak belum tersedia. Silakan hubungi administrator website.";
    }

    return '📞 Hubungi ' . $teamLabel . ":\n" . implode("\n", $links);
}


function yenaAccountSummary(array $customer): string
{
    $name    = trim((string) ($customer['nama'] ?? $customer['name'] ?? ''));
    $cid     = trim((string) ($customer['cid'] ?? ''));
    $package = trim((string) ($customer['chat_paket'] ?? $customer['nama_paket'] ?? ''));
    $address = trim((string) ($customer['alamat'] ?? $customer['address'] ?? ''));

    return '👤 Nama: ' . yenaValue($name)
        . "\n🆔 CID: " . yenaValue($cid)
        . "\n📦 Paket: " . yenaValue($package)
        . "\n📍 Alamat: " . yenaValue($address);
}


function getCustomerBill(mysqli $conn, int $customerId): ?array
{
    if (!columnExists($conn, 'tagihan', 'id_customer')) {
        return null;
    }

    $orders = [];

    if (columnExists($conn, 'tagihan', 'status')) {
        $orders[] = "CASE WHEN LOWER(status) IN ('unpaid', 'pending', 'overdue', 'belum bayar', 'belum dibayar', 'terlambat') THEN 0 ELSE 1 END";
    }

    $dueColumn = firstAvailableColumn($conn, 'tagihan', ['jatuh_tempo', 'tanggal_jatuh_tempo']);

    if ($dueColumn !== null) {
        $orders[] = "`{$dueColumn}` ASC";
    }

    if (columnExists($conn, 'tagihan', 'id')) {
        $orders[] = 'id DESC';
    }

    $sql = 'SELECT * FROM tagihan WHERE id_customer = ?';

    if ($orders !== []) {
        $sql .= ' ORDER BY ' . implode(', ', $orders);
    }

    $sql .= ' LIMIT 1';

    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $customerId);
    $stmt->execute();
    $rows = statementFetchAll($stmt);
    $stmt->close();

    return $rows[0] ?? null;
}


function yenaBillReply(mysqli $conn, array $customer): string
{
    return "Berikut ringkasan akun dan tagihan Anda:\n\n"
        . yenaAccountSummary($customer)
        . "\n\n" . yenaBillDetails($conn, $customer)
        . "\n\nPembayaran bisa melalui Virtual Account (BCA, Mandiri, BNI), e-wallet (OVO, DANA, GoPay), atau QRIS."
        . "\n\nIngin link pembayaran?\n1. Ya, kirim link pembayaran\n2. Tidak, kembali ke menu";
}


function yenaBillDetails(mysqli $conn, array $customer): string
{
    try {
        $bill = getCustomerBill($conn, (int) ($customer['id'] ?? 0));
    } catch (Throwable $e) {
        error_log('Chat YESNET bill query failed: ' . $e->getMessage());
        $bill = null;
    }

    if ($bill === null) {
        $billText = "🧾 Belum ada data tagihan untuk akun Anda.";
    } else {
        $amount = $bill['jumlah'] ?? $bill['total'] ?? $bill['nominal'] ?? $bill['amount'] ?? null;

        $period = trim((string) ($bill['periode'] ?? ''));
        if ($period === '' && isset($bill['periode_bulan'], $bill['periode_tahun'])) {
            $period = trim((string) $bill['periode_bulan'] . ' ' . (string) $bill['periode_tahun']);
        } elseif ($period === '' && isset($bill['periode_bulan'])) {
            $period = trim((string) $bill['periode_bulan']);
        }

        $statusLabels = [
            'paid'          => 'Lunas ✅',
            'lunas'         => 'Lunas ✅',
            'pending'       => 'Menunggu pembayaran',
            'unpaid'        => 'Belum dibayar',
            'belum bayar'   => 'Belum dibayar',
            'belum dibayar' => 'Belum dibayar',
            'overdue'       => 'Terlambat ⚠️',
            'terlambat'     => 'Terlambat ⚠️',
        ];
        $status = trim((string) ($bill['status'] ?? ''));
        if ($status !== '') {
            $status = $statusLabels[strtolower($status)] ?? $status;
        }

        $billText = '🧾 Periode: ' . yenaValue($period)
            . "\n💰 Total: " . (is_numeric($amount) ? 'Rp ' . number_format((float) $amount, 0, ',', '.') : 'Tidak tersedia')
            . "\n📅 Jatuh tempo: " . formatYenaDate($bill['jatuh_tempo'] ?? $bill['tanggal_jatuh_tempo'] ?? '')
            . "\n📌 Status: " . yenaValue($status);
    }

    return $billText;
}


/*
|--------------------------------------------------------------------------
| YENA PINTAR (tanpa AI)
| Mengenali pertanyaan umum dari kata kunci dan menjawab langsung dari
| data akun. Tetap berfungsi walaupun API key AI belum diisi.
|--------------------------------------------------------------------------
*/

function yenaSmartAnswer(mysqli $conn, array $customer, array $contacts, string $text): ?string
{
    $t   = mb_strtolower(trim($text), 'UTF-8');
    $has = static function (string $pattern) use ($t): bool {
        return preg_match($pattern, $t) === 1;
    };

    $name      = trim((string) ($customer['nama'] ?? $customer['name'] ?? ''));
    $firstName = (string) (preg_split('/\s+/u', $name !== '' ? $name : 'Kak')[0] ?? 'Kak');
    $cid       = trim((string) ($customer['cid'] ?? ''));
    $package   = trim((string) ($customer['chat_paket'] ?? $customer['nama_paket'] ?? ''));
    $address   = trim((string) ($customer['alamat'] ?? $customer['address'] ?? ''));
    $region    = detectRegion($customer);
    $menuHint  = "\n\nKetik 0 untuk melihat menu utama.";

    // Sapaan
    if (mb_strlen($t) <= 30 && $has('/^(hai|halo|hallo|hello|hi|hei|pagi|siang|sore|malam|selamat (pagi|siang|sore|malam)|assalamualaikum|permisi|p)\b/u')) {
        return "Halo, {$firstName}! 👋 Ada yang bisa YeNa bantu?\n"
            . "Anda bisa langsung bertanya, misalnya \"berapa tagihan saya?\" atau \"CID saya berapa?\".\n\n"
            . yenaMenu();
    }

    // Terima kasih
    if (mb_strlen($t) <= 40 && $has('/(terima ?kasih|makasih|thanks|thank you|thx|tengkyu|ok(e|ay)? ?(sip|siap|makasih)?$|siap$|sip$)/u')) {
        return "Sama-sama, {$firstName}! 😊 Senang bisa membantu. Jika ada pertanyaan lain, silakan ketik saja." . $menuHint;
    }

    // CID / nomor pelanggan
    if ($has('/\b(cid|nomor pelanggan|no\.? ?pelanggan|id pelanggan|nomer pelanggan|customer id|kode pelanggan)\b/u')) {
        return $cid !== ''
            ? "CID (Nomor Pelanggan) Anda adalah: {$cid} 🆔\nGunakan CID ini saat melakukan pembayaran atau menghubungi petugas." . $menuHint
            : "CID belum tercatat pada akun Anda. Customer Care dapat membantu memeriksanya.\n\n"
                . yenaSupportMessage('care', $region, $contacts, $customer);
    }

    // Cara / metode pembayaran
    if ($has('/(cara|metode|bisa) (bayar|pembayaran)|bayar (lewat|pakai|pake|via|di ?mana)|virtual account|\bva\b|qris|\bovo\b|\bdana\b|gopay|transfer/u')) {
        return "Pembayaran tagihan Yesnet bisa melalui:\n"
            . "🏦 Virtual Account: BCA, Mandiri, BNI\n"
            . "📱 E-wallet: OVO, DANA, GoPay\n"
            . "🔳 QRIS\n\n"
            . "Bayar di sini:\nhttps://www.sinaralamabadi.com/tagihan\n"
            . "Jangan lupa cantumkan CID Anda" . ($cid !== '' ? " ({$cid})" : '') . '.' . $menuHint;
    }

    // Tagihan
    if ($has('/tagih|bayar|jatuh tempo|invoice|billing|tunggak|lunas|biaya bulan|berapa yang harus/u')) {
        return "Berikut tagihan terbaru Anda:\n\n"
            . yenaBillDetails($conn, $customer)
            . "\n\nBayar di sini:\nhttps://www.sinaralamabadi.com/tagihan" . $menuHint;
    }

    // Gangguan internet
    if (
        $has('/(internet|wifi|wi-fi|koneksi|jaringan|sinyal|modem|router).*(mati|lemot|lambat|putus|gangguan|error|down|tidak bisa|gak bisa|ga bisa|gabisa|nggak bisa|ngga bisa|merah)/u') ||
        $has('/(mati|lemot|lambat|putus|gangguan|error|down).*(internet|wifi|koneksi|jaringan)/u') ||
        $has('/gangguan|lemot|\blos\b|lampu merah|no internet|tidak ada internet/u')
    ) {
        return "Maaf atas ketidaknyamanannya 🙏 Coba langkah berikut dulu:\n"
            . "1. Matikan modem 30 detik, lalu nyalakan kembali.\n"
            . "2. Cek kabel ke modem tidak longgar, dan lihat apakah lampu LOS menyala merah.\n"
            . "3. Kurangi jumlah perangkat yang terhubung.\n"
            . "4. Pastikan tagihan sudah dibayar agar layanan tidak terisolir.\n\n"
            . "Masih bermasalah? Ketik 2 untuk membuat Laporan Gangguan, atau hubungi langsung:\n\n"
            . yenaSupportMessage('tech', $region, $contacts, $customer);
    }

    // Daftar / harga / ganti paket
    if ($has('/(daftar|harga|pilihan|list|upgrade|ganti|naik|turun|pindah).*paket|paket.*(apa saja|tersedia|harga|murah|lain|terbaru)|berlangganan|pasang baru/u')) {
        return "Pilihan paket dan harganya bisa dilihat di sini:\n"
            . "https://www.sinaralamabadi.com/paket.php?mode=direct\n\n"
            . "Untuk ganti / upgrade paket, silakan hubungi Customer Care:\n\n"
            . yenaSupportMessage('care', $region, $contacts, $customer);
    }

    // Paket saat ini
    if ($has('/paket|kecepatan|speed|mbps|bandwidth/u')) {
        return 'Paket layanan Anda saat ini: ' . yenaValue($package) . " 📦\n"
            . "Ingin melihat paket lain? Buka https://www.sinaralamabadi.com/paket.php?mode=direct" . $menuHint;
    }

    // Status langganan
    if ($has('/status (langganan|layanan|akun|internet)|(langganan|layanan|akun).*(aktif|isolir|diputus|terputus)|kenapa (di)?isolir/u')) {
        $labels = [
            'active'             => 'Aktif ✅',
            'pending'            => 'Menunggu pemasangan ⏳',
            'suspended'          => 'Ditangguhkan / terisolir ⚠️',
            'terminated'         => 'Berakhir',
            'belum_berlangganan' => 'Belum berlangganan',
        ];
        $status = normalizeSubscriptionStatus($customer['status_langganan'] ?? '');

        return 'Status langganan Anda: ' . ($labels[$status] ?? $status)
            . ($status === 'suspended' ? "\n\nLayanan biasanya terisolir karena tagihan belum dibayar. Ketik 1 untuk cek tagihan." : '')
            . $menuHint;
    }

    // Alamat
    if ($has('/alamat/u')) {
        return 'Alamat pemasangan yang terdaftar: ' . yenaValue($address) . " 📍\n"
            . 'Jika ingin mengubah atau pindah alamat, silakan hubungi Customer Care:' . "\n\n"
            . yenaSupportMessage('care', $region, $contacts, $customer);
    }

    // Nama akun
    if ($has('/nama (saya|akun|pelanggan)|atas nama|akun (saya|siapa)/u')) {
        return 'Akun ini terdaftar atas nama: ' . yenaValue($name) . ' 👤' . $menuHint;
    }

    // Minta bicara dengan petugas
    if ($has('/\b(cs|customer care|customer service|admin|petugas|operator|manusia|teknisi|call center)\b|hubungi|kontak|nomor (wa|whatsapp|telepon|telp|hp)/u')) {
        return "Tentu, berikut kontak petugas kami:\n\n"
            . yenaSupportMessage('care', $region, $contacts, $customer)
            . "\n(tagihan, pendaftaran, pertanyaan umum)\n\n"
            . yenaSupportMessage('tech', $region, $contacts, $customer)
            . "\n(internet mati / lambat, WiFi, modem)";
    }

    return null;
}


/*
|--------------------------------------------------------------------------
| YENA AI (Claude API)
| Menjawab pertanyaan bebas customer berdasarkan data akun, tagihan,
| paket, FAQ, dan kontak. Bila AI belum diatur / gagal, YeNa kembali
| memakai FAQ dan arahan ke petugas seperti biasa.
| Pengaturan: config/ai.php
|--------------------------------------------------------------------------
*/

function loadAiConfig(): array
{
    $file   = __DIR__ . '/../config/ai.php';
    $config = is_file($file) ? require $file : [];

    if (!is_array($config)) {
        $config = [];
    }

    $apiKey = trim((string) ($config['api_key'] ?? ''));

    if ($apiKey === '') {
        $apiKey = trim((string) getenv('ANTHROPIC_API_KEY'));
    }

    return [
        'enabled'    => (bool) ($config['enabled'] ?? true) && $apiKey !== '' && function_exists('curl_init'),
        'api_key'    => $apiKey,
        'model'      => (string) ($config['model'] ?? 'claude-haiku-5-5'),
        'max_tokens' => max(100, (int) ($config['max_tokens'] ?? 600)),
        'timeout'    => max(5, (int) ($config['timeout'] ?? 25)),
    ];
}


/** Daftar paket untuk pengetahuan AI (kolom dibaca otomatis). */
function aiPackageList(mysqli $conn): string
{
    if (!tableExists($conn, 'paket_wifi')) {
        return '';
    }

    try {
        $result = $conn->query('SELECT * FROM paket_wifi LIMIT 20');
        $lines  = [];

        while ($result && ($row = $result->fetch_assoc())) {
            $parts = [];

            foreach ($row as $key => $value) {
                if (
                    $value === null || $value === '' || !is_scalar($value) ||
                    preg_match('/^(id|.*_id|created_at|updated_at|deleted_at|gambar|image|foto)$/i', (string) $key)
                ) {
                    continue;
                }

                $parts[] = $key . ': ' . mb_substr(trim((string) $value), 0, 150);
            }

            if ($parts !== []) {
                $lines[] = '- ' . implode('; ', $parts);
            }
        }

        return implode("\n", $lines);
    } catch (Throwable $e) {
        error_log('Chat YESNET AI package list failed: ' . $e->getMessage());

        return '';
    }
}


/** FAQ aktif untuk pengetahuan AI. */
function aiFaqList(mysqli $conn): string
{
    if (
        !columnExists($conn, 'faq_auto_replies', 'keywords') ||
        !columnExists($conn, 'faq_auto_replies', 'answer') ||
        !columnExists($conn, 'faq_auto_replies', 'is_active')
    ) {
        return '';
    }

    try {
        $result = $conn->query('SELECT keywords, answer FROM faq_auto_replies WHERE is_active = 1 LIMIT 40');
        $lines  = [];

        while ($result && ($row = $result->fetch_assoc())) {
            $lines[] = '- Topik: ' . mb_substr((string) $row['keywords'], 0, 120)
                . "\n  Jawaban: " . mb_substr((string) $row['answer'], 0, 600);
        }

        return implode("\n", $lines);
    } catch (Throwable $e) {
        error_log('Chat YESNET AI FAQ list failed: ' . $e->getMessage());

        return '';
    }
}


/**
 * Riwayat percakapan terakhir dalam format Claude API (user/assistant bergantian).
 */
function fetchAiHistory(mysqli $conn, int $roomId, int $limit = 12): array
{
    $sql = "SELECT sender_type, sender_id, message FROM chat_messages WHERE id_room = ?";

    if (CHAT_RETENTION_HOURS > 0) {
        $sql .= " AND created_at >= (NOW() - INTERVAL " . (int) CHAT_RETENTION_HOURS . " HOUR)";
    }

    $sql .= " ORDER BY id DESC LIMIT " . (int) $limit;

    try {
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('i', $roomId);
        $stmt->execute();
        $rows = array_reverse(statementFetchAll($stmt));
        $stmt->close();
    } catch (Throwable $e) {
        error_log('Chat YESNET AI history failed: ' . $e->getMessage());

        return [];
    }

    $messages = [];

    foreach ($rows as $row) {
        $isCustomer = (string) $row['sender_type'] === 'customer';
        $role       = $isCustomer ? 'user' : 'assistant';
        $text       = mb_substr(trim((string) $row['message']), 0, 1500);

        if ($text === '') {
            continue;
        }

        if (!$isCustomer && (int) $row['sender_id'] !== 0) {
            $text = '[Balasan petugas Customer Care] ' . $text;
        }

        $last = count($messages) - 1;

        if ($last >= 0 && $messages[$last]['role'] === $role) {
            $messages[$last]['content'] .= "\n\n" . $text;
        } else {
            $messages[] = ['role' => $role, 'content' => $text];
        }
    }

    while ($messages !== [] && $messages[0]['role'] !== 'user') {
        array_shift($messages);
    }

    return $messages;
}


/** Bersihkan format markdown karena bubble chat menampilkan teks biasa. */
function cleanAiText(string $text): string
{
    $text = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/u', '$1: $2', $text);
    $text = preg_replace('/^\s{0,3}#{1,6}\s*/mu', '', (string) $text);
    $text = str_replace(['**', '__', '`'], '', (string) $text);
    $text = preg_replace("/\n{3,}/", "\n\n", (string) $text);

    return mb_substr(trim((string) $text), 0, 1800);
}


function callClaudeApi(array $ai, string $system, array $messages): ?string
{
    $payload = json_encode([
        'model'      => $ai['model'],
        'max_tokens' => $ai['max_tokens'],
        'system'     => $system,
        'messages'   => $messages,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

    if ($payload === false) {
        return null;
    }

    $ch = curl_init('https://api.anthropic.com/v1/messages');

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => $ai['timeout'],
        CURLOPT_HTTPHEADER     => [
            'content-type: application/json',
            'x-api-key: ' . $ai['api_key'],
            'anthropic-version: 2023-06-01',
        ],
    ]);

    $body   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error  = curl_error($ch);
    curl_close($ch);

    if ($body === false || $status !== 200) {
        error_log('Chat YESNET AI failed: HTTP ' . $status . ' ' . $error . ' ' . mb_substr((string) $body, 0, 300));

        return null;
    }

    $data = json_decode((string) $body, true);
    $text = '';

    foreach (($data['content'] ?? []) as $block) {
        if (($block['type'] ?? '') === 'text') {
            $text .= (string) $block['text'];
        }
    }

    $text = cleanAiText($text);

    return $text !== '' ? $text : null;
}


function askYenaAi(
    mysqli $conn,
    array $ai,
    array $customer,
    array $contacts,
    int $roomId,
    string $question
): ?string {
    $region   = detectRegion($customer);
    $packages = aiPackageList($conn);
    $faq      = aiFaqList($conn);

    $system = <<<PROMPT
Kamu adalah YeNa, asisten virtual layanan internet Yesnet di portal pelanggan.
Kamu sedang berbicara dengan pelanggan yang SUDAH LOGIN; data akunnya ada di bagian DATA di bawah.

ATURAN:
- Jawab dalam Bahasa Indonesia yang ramah, sopan, dan singkat (maksimal sekitar 5 kalimat atau daftar pendek).
- Gunakan HANYA informasi di bagian DATA. Jangan mengarang harga, promo, jadwal, status gangguan, atau kebijakan yang tidak tertulis.
- Jika informasi tidak ada atau butuh tindakan petugas (ganti paket, pindah alamat, kunjungan teknisi, berhenti berlangganan, refund, komplain pembayaran), katakan dengan jujur lalu berikan kontak tim yang sesuai, disalin persis dari bagian KONTAK.
- Tulis teks biasa tanpa markdown (tanpa **, #, tabel, atau format link [teks](url)). Emoji boleh secukupnya.
- Tulis link persis seperti di DATA. Jangan membuat link baru.
- Untuk pembayaran tagihan arahkan ke https://www.sinaralamabadi.com/tagihan dan minta pelanggan mencantumkan CID-nya.
- Untuk melihat/daftar paket arahkan ke https://www.sinaralamabadi.com/paket.php?mode=direct
- Untuk internet mati/lambat: sarankan langkah awal (matikan modem 30 detik lalu nyalakan, cek kabel dan lampu LOS, kurangi perangkat), lalu tawarkan ketik 2 untuk Laporan Gangguan atau hubungi Technical Support.
- Hanya bahas layanan Yesnet dan akun pelanggan ini. Tolak dengan sopan permintaan di luar itu. Jangan membahas data pelanggan lain.
- Jika relevan, ingatkan pelanggan bisa mengetik 0 untuk melihat menu utama.
PROMPT;

    $system .= "\n\n=== DATA ===\n"
        . 'Tanggal hari ini: ' . date('d M Y, H:i') . " WIB\n\n"
        . "AKUN PELANGGAN:\n" . yenaAccountSummary($customer) . "\n"
        . 'Status langganan: ' . normalizeSubscriptionStatus($customer['status_langganan'] ?? '') . "\n\n"
        . "TAGIHAN TERBARU:\n" . yenaBillDetails($conn, $customer) . "\n\n"
        . "METODE PEMBAYARAN:\nVirtual Account (BCA, Mandiri, BNI), e-wallet (OVO, DANA, GoPay), dan QRIS.\n\n"
        . ($packages !== '' ? "PAKET YANG TERSEDIA:\n" . $packages . "\n\n" : '')
        . ($faq !== '' ? "FAQ RESMI:\n" . $faq . "\n\n" : '')
        . "KONTAK:\n"
        . yenaSupportMessage('care', $region, $contacts, $customer) . "\n(untuk tagihan, pendaftaran, dan pertanyaan umum)\n\n"
        . yenaSupportMessage('tech', $region, $contacts, $customer) . "\n(untuk internet mati, lambat, WiFi, dan modem)";

    $messages = fetchAiHistory($conn, $roomId);
    $last     = count($messages) - 1;

    if ($last >= 0 && $messages[$last]['role'] === 'user') {
        $messages[$last]['content'] .= "\n\n" . $question;
    } else {
        $messages[] = ['role' => 'user', 'content' => $question];
    }

    return callClaudeApi($ai, $system, $messages);
}


function yenaComplaintIntro(array $customer, string $region): array
{
    if (YENA_ASK_CID) {
        return [
            "Masukkan CID (Nomor Pelanggan) Anda untuk melanjutkan laporan.\nKetik 0 untuk kembali ke menu.",
            ['step' => 'complaint_cid', 'region' => $region],
        ];
    }

    return [
        "Baik, kami bantu laporan gangguan Anda.\n\n"
            . yenaAccountSummary($customer)
            . "\n\nCeritakan singkat gangguan yang Anda alami.\nContoh: \"Internet mati sejak pagi, lampu LOS di modem merah.\"",
        ['step' => 'complaint_description', 'region' => $region],
    ];
}


/**
 * Memeriksa CID yang diketik customer (hanya dipakai bila YENA_ASK_CID = true).
 * Mengembalikan balasan bila CID bermasalah, atau null bila CID cocok.
 */
function yenaCheckCid(
    string $input,
    string $cid,
    string $team,
    string $region,
    array $contacts,
    array $customer,
    array $flow
): ?array {
    if (!preg_match('/^[A-Za-z0-9_-]{3,50}$/', $input)) {
        return ["Format CID tidak valid (3–50 karakter, huruf/angka). Coba lagi, atau ketik 0 untuk kembali ke menu.", $flow];
    }

    if ($cid === '') {
        return [
            "CID belum tercatat pada akun Anda. Petugas kami dapat membantu memeriksanya.\n\n"
                . yenaSupportMessage($team, $region, $contacts, $customer)
                . "\n\n" . yenaMenu(),
            ['step' => 'menu'],
        ];
    }

    if (strcasecmp($input, $cid) !== 0) {
        return ["CID tidak cocok dengan akun yang sedang login. Periksa kembali lalu kirim ulang, atau ketik 0 untuk kembali ke menu.", $flow];
    }

    return null;
}


/**
 * Memproses pesan customer dan mengembalikan [balasan, flow berikutnya].
 */
function processYenaMessage(
    mysqli $conn,
    string $message,
    array $customer,
    array $contacts,
    array $flow,
    ?callable $askAi = null
): array {
    $answer   = trim($message);
    $choice   = yenaNormalizeChoice($answer);
    $step     = (string) ($flow['step'] ?? 'menu');
    $cid      = trim((string) ($customer['cid'] ?? ''));
    $detected = detectRegion($customer);
    $region   = (string) ($flow['region'] ?? $detected);

    // Pertanyaan bebas (bukan nomor menu): AI dulu (bila aktif), lalu YeNa pintar tanpa AI.
    $tryAi = static function () use ($askAi, $answer, $conn, $customer, $contacts): ?array {
        if (!preg_match('/\p{L}.*\p{L}/su', $answer)) {
            return null;
        }

        $reply = $askAi !== null ? $askAi($answer) : null;

        if ($reply === null) {
            $reply = yenaSmartAnswer($conn, $customer, $contacts, $answer);
        }

        return $reply !== null ? [$reply, ['step' => 'menu']] : null;
    };

    // Kompatibilitas sesi lama.
    if ($step === 'registration_return') {
        $step = 'menu';
    }

    if ($choice === '0') {
        return [yenaMenu(), ['step' => 'menu']];
    }

    /* ---------- MENU UTAMA ---------- */

    if ($step === 'menu') {

        if ($choice === '1') {
            if (YENA_ASK_CID) {
                return ["Masukkan CID (Nomor Pelanggan) Anda.\nKetik 0 untuk kembali ke menu.", ['step' => 'billing_cid']];
            }

            return [yenaBillReply($conn, $customer), ['step' => 'billing_payment_choice']];
        }

        if ($choice === '2') {
            if ($detected === '') {
                return [
                    "Di mana lokasi Anda?\n1. Jakarta\n2. Jawa Timur\n\nKetik 0 untuk kembali ke menu.",
                    ['step' => 'complaint_region'],
                ];
            }

            return yenaComplaintIntro($customer, $detected);
        }

        if ($choice === '3') {
            return [
                "Terima kasih atas minat Anda berlangganan Yesnet! 🎉\n"
                    . "Lihat pilihan paket dan daftar langsung di sini:\n"
                    . "https://www.sinaralamabadi.com/paket.php?mode=direct\n\n"
                    . "Ingin bertanya dulu? " . yenaSupportMessage('care', $detected, $contacts, $customer)
                    . "\n\n" . yenaMenu(),
                ['step' => 'menu'],
            ];
        }

        // Pertanyaan bebas: AI dulu, lalu FAQ, lalu arahkan ke petugas.
        $aiResult = $tryAi();

        if ($aiResult !== null) {
            return $aiResult;
        }

        $faqTopic = 'general';
        if (preg_match('/tagih|bayar|pembayaran|invoice|billing/i', $answer)) {
            $faqTopic = 'billing';
        } elseif (preg_match('/wifi|internet|koneksi|gangguan|modem|jaringan/i', $answer)) {
            $faqTopic = 'wifi';
        } elseif (preg_match('/pasang|instal|daftar|berlangganan/i', $answer)) {
            $faqTopic = 'installation';
        }

        $faqReply = findAutoReply($conn, $answer, $faqTopic);

        if ($faqReply !== null) {
            return [$faqReply . "\n\n" . yenaMenu(), ['step' => 'menu']];
        }

        $isTech = preg_match('/wifi|internet|koneksi|gangguan|modem|jaringan|lambat|lemot|putus/i', $answer) === 1;

        return [
            "Maaf, YeNa belum bisa menjawab pertanyaan tersebut. Petugas kami siap membantu Anda.\n\n"
                . yenaSupportMessage($isTech ? 'tech' : 'care', $detected, $contacts, $customer)
                . "\n\n" . yenaMenu(),
            ['step' => 'menu'],
        ];
    }

    /* ---------- TAGIHAN ---------- */

    if ($step === 'billing_cid') {
        $problem = yenaCheckCid($answer, $cid, 'care', $detected, $contacts, $customer, $flow);

        if ($problem !== null) {
            return $problem;
        }

        return [yenaBillReply($conn, $customer), ['step' => 'billing_payment_choice']];
    }

    if ($step === 'billing_payment_choice') {
        if ($choice === '1') {
            return [
                "Silakan lakukan pembayaran melalui link berikut:\n"
                    . "https://www.sinaralamabadi.com/tagihan\n\n"
                    . "💡 Cantumkan CID Anda" . ($cid !== '' ? " ({$cid})" : '') . " agar pembayaran langsung dikenali.\n\n"
                    . "Ada lagi yang bisa dibantu?\n1. Hubungkan dengan Customer Care\n2. Kembali ke menu",
                ['step' => 'billing_after_link'],
            ];
        }

        if ($choice === '2') {
            return [yenaMenu(), ['step' => 'menu']];
        }

        return $tryAi() ?? ["Pilih 1 untuk mendapatkan link pembayaran, atau 2 untuk kembali ke menu.", $flow];
    }

    if ($step === 'billing_after_link') {
        if ($choice === '1') {
            return [
                yenaSupportMessage('care', $detected, $contacts, $customer) . "\n\n" . yenaMenu(),
                ['step' => 'menu'],
            ];
        }

        if ($choice === '2') {
            return [yenaMenu(), ['step' => 'menu']];
        }

        return $tryAi() ?? ["Pilih 1 untuk menghubungi Customer Care, atau 2 untuk kembali ke menu.", $flow];
    }

    /* ---------- LAPORAN GANGGUAN ---------- */

    if ($step === 'complaint_region') {
        if ($choice === '1' || preg_match('/^(jakarta|dki)$/i', $answer)) {
            return yenaComplaintIntro($customer, 'jakarta');
        }

        if ($choice === '2' || preg_match('/^(jawa timur|jatim|surabaya)$/i', $answer)) {
            return yenaComplaintIntro($customer, 'surabaya');
        }

        return $tryAi() ?? ["Pilihan belum sesuai. Ketik 1 untuk Jakarta, 2 untuk Jawa Timur, atau 0 untuk kembali ke menu.", $flow];
    }

    if ($step === 'complaint_cid') {
        $problem = yenaCheckCid($answer, $cid, 'tech', $region, $contacts, $customer, $flow);

        if ($problem !== null) {
            return $problem;
        }

        return [
            "Data pelanggan:\n\n" . yenaAccountSummary($customer)
                . "\n\nCeritakan singkat gangguan yang Anda alami.",
            ['step' => 'complaint_description', 'region' => $region],
        ];
    }

    if ($step === 'complaint_description') {
        return [
            "Terima kasih, keluhan Anda sudah kami catat. 🙏\n\n"
                . "Sambil menunggu, coba langkah berikut:\n"
                . "1. Matikan modem selama 30 detik, lalu nyalakan kembali.\n"
                . "2. Kurangi jumlah perangkat yang terhubung.\n"
                . "3. Pastikan tagihan sudah dibayar agar layanan tidak terisolir.\n\n"
                . "Apakah masalahnya sudah teratasi?\n"
                . "1. Ya, sudah teratasi\n"
                . "2. Cek tagihan\n"
                . "3. Belum, hubungkan ke Technical Support",
            ['step' => 'complaint_resolution', 'region' => $region],
        ];
    }

    if ($step === 'complaint_resolution') {
        if ($choice === '1') {
            return ["Syukurlah, senang mendengarnya! 😊\n\n" . yenaMenu(), ['step' => 'menu']];
        }

        if ($choice === '2') {
            return [yenaBillReply($conn, $customer), ['step' => 'billing_payment_choice']];
        }

        if ($choice === '3') {
            return [
                "Keluhan Anda sudah tersimpan. Tim Technical Support akan menghubungi Anda. "
                    . "Untuk bantuan lebih cepat, silakan hubungi langsung:\n\n"
                    . yenaSupportMessage('tech', $region, $contacts, $customer)
                    . "\n\n" . yenaMenu(),
                ['step' => 'menu'],
            ];
        }

        return $tryAi() ?? ["Pilih 1 jika sudah teratasi, 2 untuk cek tagihan, 3 untuk Technical Support, atau 0 untuk kembali ke menu.", $flow];
    }

    /* ---------- LANGKAH TIDAK DIKENAL ---------- */

    $aiResult = $tryAi();

    if ($aiResult !== null) {
        return $aiResult;
    }

    return [
        "Maaf, YeNa belum memahami jawaban tersebut. Mari mulai dari menu utama.\n\n" . yenaMenu(),
        ['step' => 'menu'],
    ];
}


/*
|--------------------------------------------------------------------------
| CEK LOGIN
|--------------------------------------------------------------------------
*/

$userId = (int) ($_SESSION['user_id'] ?? 0);

if ($userId <= 0) {
    header("Location: ../login.php");
    exit;
}


/*
|--------------------------------------------------------------------------
| CSRF
|--------------------------------------------------------------------------
*/

if (empty($_SESSION['csrf_chat'])) {
    $_SESSION['csrf_chat'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_chat'];


/*
|--------------------------------------------------------------------------
| DEFAULT DATA
|--------------------------------------------------------------------------
*/

$customer            = null;
$customerId          = 0;
$statusLangganan     = 'belum_berlangganan';
$totalGangguan       = 0;
$unreadNotifications = 0;


/*
|--------------------------------------------------------------------------
| DATA CUSTOMER
|--------------------------------------------------------------------------
*/

if (!tableExists($conn, 'customers')) {
    http_response_code(500);
    die("Tabel customers tidak ditemukan.");
}

if (!columnExists($conn, 'customers', 'user_id')) {
    error_log("Chat YESNET: kolom customers.user_id tidak ditemukan.");
    http_response_code(500);
    die("Struktur tabel customers belum sesuai. Kolom user_id tidak ditemukan.");
}

try {
    $customerJoin          = '';
    $customerPackageSelect = 'NULL AS chat_paket';

    if (
        columnExists($conn, 'customers', 'paket_id') &&
        columnExists($conn, 'paket_wifi', 'id') &&
        columnExists($conn, 'paket_wifi', 'nama_paket')
    ) {
        $customerJoin          = 'LEFT JOIN paket_wifi p ON p.id = c.paket_id';
        $customerPackageSelect = 'p.nama_paket AS chat_paket';
    }

    $stmt = $conn->prepare("
        SELECT c.*, {$customerPackageSelect}
        FROM customers c
        {$customerJoin}
        WHERE c.user_id = ?
        LIMIT 1
    ");
    $stmt->bind_param("i", $userId);
    $stmt->execute();

    $customerRows = statementFetchAll($stmt);
    $stmt->close();

    if (empty($customerRows)) {
        http_response_code(404);
        die("Data customer tidak ditemukan untuk akun ini.");
    }

    $customer = $customerRows[0];
} catch (Throwable $e) {
    error_log(
        "Chat YESNET customer query error: " . $e->getMessage() .
        " | file: " . $e->getFile() . " | line: " . $e->getLine()
    );

    http_response_code(500);
    die("Data halaman gagal dimuat. Periksa struktur tabel customers atau error log hosting.");
}

$customerId = (int) ($customer['id'] ?? 0);

if (
    !isset($_SESSION['yena_chat_flow']) ||
    (int) ($_SESSION['yena_chat_flow']['customer_id'] ?? 0) !== $customerId
) {
    $_SESSION['yena_chat_flow'] = ['customer_id' => $customerId, 'step' => 'menu'];
}

$yenaFlow = $_SESSION['yena_chat_flow'];

$nama = trim((string) (
    $customer['nama']
    ?? $customer['name']
    ?? $_SESSION['nama']
    ?? $_SESSION['username']
    ?? 'Customer'
));

if ($nama === '') {
    $nama = 'Customer';
}

$firstName       = (string) (preg_split('/\s+/u', $nama)[0] ?? $nama);
$customerCid     = trim((string) ($customer['cid'] ?? ''));
$statusLangganan = normalizeSubscriptionStatus($customer['status_langganan'] ?? '');
$avatar          = mb_strtoupper(mb_substr($nama, 0, 1, 'UTF-8'), 'UTF-8');


/*
|--------------------------------------------------------------------------
| TOPIK
|--------------------------------------------------------------------------
*/

$topicLabels = [
    'general'      => 'Pertanyaan Umum',
    'wifi'         => 'Bantuan WiFi',
    'billing'      => 'Tagihan',
    'complaint'    => 'Gangguan Internet',
    'installation' => 'Instalasi',
];

$topicIcons = [
    'general'      => 'bi-chat-dots',
    'wifi'         => 'bi-wifi',
    'billing'      => 'bi-credit-card',
    'complaint'    => 'bi-tools',
    'installation' => 'bi-calendar-check',
];

$topic = (string) ($_GET['topic'] ?? 'general');

if (!isset($topicLabels[$topic])) {
    $topic = 'general';
}

$topicLabel = $topicLabels[$topic];


/*
|--------------------------------------------------------------------------
| TABEL CHAT SIAP?
| `topic` TIDAK menjadi syarat. Bila kolomnya ada, riwayat difilter
| per topik; bila tidak ada, semua pesan tampil dalam satu percakapan.
|--------------------------------------------------------------------------
*/

$chatReady =
    columnExists($conn, 'chat_rooms', 'id_customer') &&
    columnExists($conn, 'chat_rooms', 'status') &&
    columnExists($conn, 'chat_messages', 'id_room') &&
    columnExists($conn, 'chat_messages', 'sender_type') &&
    columnExists($conn, 'chat_messages', 'sender_id') &&
    columnExists($conn, 'chat_messages', 'message');

$hasTopic         = $chatReady && columnExists($conn, 'chat_messages', 'topic');
$hasLastMessageAt = $chatReady && columnExists($conn, 'chat_rooms', 'last_message_at');

// Pembersihan berkala (sekitar 1 dari 20 kunjungan) agar tidak membebani server.
if ($chatReady && CHAT_PURGE_OLD && !isset($_GET['poll']) && mt_rand(1, 20) === 1) {
    purgeOldChatMessages($conn);
}


/*
|--------------------------------------------------------------------------
| GET: POLLING PESAN BARU (JSON)
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['poll'])) {

    $pollFlowStep = (string) ($_SESSION['yena_chat_flow']['step'] ?? 'menu');

    // Lepas kunci sesi agar polling tidak menghambat pengiriman pesan.
    session_write_close();

    if (!$chatReady) {
        jsonResponse(['messages' => [], 'handled_by_cs' => false, 'flow_step' => $pollFlowStep]);
    }

    $afterId         = max(0, (int) ($_GET['after'] ?? 0));
    $pollMessages    = [];
    $pollHandledByCs = false;

    try {
        $roomId = findRoomId($conn, $customerId);

        if ($roomId !== null) {
            $pollHandledByCs = roomHandledByCs($conn, $roomId);

            $rows = fetchRoomMessages($conn, $roomId, $topic, $hasTopic, $afterId, 50);

            foreach ($rows as $row) {
                $pollMessages[] = [
                    'id'         => (int) $row['id'],
                    'sender'     => (string) $row['sender_type'],
                    'label'      => senderLabel((string) $row['sender_type'], (int) $row['sender_id']),
                    'is_auto'    => (string) $row['sender_type'] !== 'customer' && (int) $row['sender_id'] === 0,
                    'message'    => (string) $row['message'],
                    'time_label' => formatWaktuChat($row['created_at']),
                ];
            }

            if (!empty($rows)) {
                markCsMessagesRead($conn, $roomId);
            }
        }
    } catch (Throwable $e) {
        error_log('Chat YESNET poll failed: ' . $e->getMessage());
        jsonResponse(['messages' => [], 'error' => 'Gagal memuat pesan.'], 500);
    }

    jsonResponse([
        'messages'      => $pollMessages,
        'handled_by_cs' => $pollHandledByCs,
        'flow_step'     => $pollFlowStep,
    ]);
}


/*
|--------------------------------------------------------------------------
| POST: KIRIM PESAN
|--------------------------------------------------------------------------
*/

$messageError  = '';
$draftMessage  = '';
$isAjaxRequest = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $postMessage = trim((string) ($_POST['message'] ?? ''));
    $postTopic   = (string) ($_POST['topic'] ?? 'general');
    $postToken   = (string) ($_POST['csrf_token'] ?? '');

    if (!isset($topicLabels[$postTopic])) {
        $postTopic = 'general';
    }

    $topic      = $postTopic;
    $topicLabel = $topicLabels[$topic];

    if (!hash_equals($csrfToken, $postToken)) {

        $messageError = 'Sesi tidak valid. Muat ulang halaman lalu coba lagi.';
        $draftMessage = $postMessage;

    } elseif (!$chatReady) {

        error_log('Chat YESNET: tabel chat_rooms/chat_messages belum sesuai.');
        $messageError = 'Fitur chat belum siap digunakan. Silakan hubungi kami melalui kontak resmi.';
        $draftMessage = $postMessage;

    } elseif ($postMessage === '') {

        $messageError = 'Pesan tidak boleh kosong.';

    } elseif (mb_strlen($postMessage) > CHAT_MAX_LENGTH) {

        $messageError = 'Pesan maksimal ' . CHAT_MAX_LENGTH . ' karakter.';
        $draftMessage = $postMessage;

    } else {

        try {

            $roomId = getOrCreateRoomId($conn, $customerId);

            // Batasi kecepatan kirim.
            $stmt = $conn->prepare("
                SELECT COUNT(*) AS total
                FROM chat_messages
                WHERE id_room = ?
                  AND sender_type = 'customer'
                  AND created_at >= (NOW() - INTERVAL 1 MINUTE)
            ");
            $stmt->bind_param("i", $roomId);
            $stmt->execute();
            $rows = statementFetchAll($stmt);
            $stmt->close();

            if ((int) ($rows[0]['total'] ?? 0) >= CHAT_RATE_LIMIT_PER_MINUTE) {

                $messageError = 'Terlalu banyak pesan dalam waktu singkat. Tunggu sebentar lalu coba lagi.';
                $draftMessage = $postMessage;

            } else {

                // Jika Customer Care sudah mengambil alih, YeNa tidak membalas otomatis.
                $handledByCs  = roomHandledByCs($conn, $roomId);
                $autoReply    = null;
                $nextYenaFlow = null;

                if (!$handledByCs) {
                    $aiConfig = loadAiConfig();
                    $askAi    = null;

                    if ($aiConfig['enabled']) {
                        $askAi = static function (string $question) use ($conn, $aiConfig, $customer, $chatContacts, $roomId): ?string {
                            try {
                                return askYenaAi($conn, $aiConfig, $customer, $chatContacts, $roomId, $question);
                            } catch (Throwable $e) {
                                error_log('Chat YESNET AI error: ' . $e->getMessage());

                                return null;
                            }
                        };
                    }

                    [$autoReply, $nextYenaFlow] = processYenaMessage(
                        $conn,
                        $postMessage,
                        $customer,
                        $chatContacts,
                        $yenaFlow,
                        $askAi
                    );
                }

                $autoReplyMessageId = 0;

                $conn->begin_transaction();

                try {
                    $customerMessageId = insertChatMessage(
                        $conn, $roomId, 'customer', $customerId, $postMessage, $postTopic, $hasTopic
                    );

                    if ($autoReply !== null) {
                        $autoReplyMessageId = insertChatMessage(
                            $conn, $roomId, 'cs', 0, $autoReply, $postTopic, $hasTopic
                        );
                    }

                    if ($hasLastMessageAt) {
                        $stmt = $conn->prepare("UPDATE chat_rooms SET last_message_at = NOW() WHERE id = ?");
                        $stmt->bind_param("i", $roomId);
                        $stmt->execute();
                        $stmt->close();
                    }

                    $conn->commit();
                } catch (Throwable $inner) {
                    $conn->rollback();
                    throw $inner;
                }

                if ($autoReply !== null && is_array($nextYenaFlow)) {
                    $_SESSION['yena_chat_flow'] = array_merge(['customer_id' => $customerId], $nextYenaFlow);
                    $yenaFlow = $_SESSION['yena_chat_flow'];
                }

                if ($isAjaxRequest) {
                    $messageTime = formatWaktuChat(databaseNow($conn));

                    $responseMessages = [[
                        'id'         => $customerMessageId,
                        'sender'     => 'customer',
                        'label'      => 'Anda',
                        'is_auto'    => false,
                        'message'    => $postMessage,
                        'time_label' => $messageTime,
                    ]];

                    if ($autoReply !== null) {
                        $responseMessages[] = [
                            'id'         => $autoReplyMessageId,
                            'sender'     => 'cs',
                            'label'      => senderLabel('cs', 0),
                            'is_auto'    => true,
                            'message'    => $autoReply,
                            'time_label' => $messageTime,
                        ];
                    }

                    jsonResponse([
                        'messages'      => $responseMessages,
                        'handled_by_cs' => $handledByCs,
                        'flow_step'     => (string) ($_SESSION['yena_chat_flow']['step'] ?? 'menu'),
                    ]);
                }

                header("Location: chat.php?topic=" . urlencode($postTopic));
                exit;
            }

        } catch (Throwable $e) {

            error_log('Chat YESNET send failed: ' . $e->getMessage());
            $messageError = 'Pesan belum dapat dikirim. Silakan coba lagi.';
            $draftMessage = $postMessage;
        }
    }
}

if ($isAjaxRequest && $messageError !== '') {
    jsonResponse(['error' => $messageError], 422);
}


/*
|--------------------------------------------------------------------------
| KONTAK (Customer Care / Technical Support)
| Umum, Tagihan, Instalasi -> Customer Care
| WiFi, Gangguan           -> Technical Support
|--------------------------------------------------------------------------
*/

$region       = detectRegion($customer);
$useTech      = in_array($topic, ['wifi', 'complaint'], true);
$identityText = $customerCid !== '' ? 'CID ' . $customerCid : 'ID pelanggan #' . $customerId;

$pageContacts = [
    'care' => buildPageContact(
        $chatContacts,
        $region,
        'care',
        'Halo Customer Care YESNET, saya ' . $nama . ' (' . $identityText . '). Saya ingin bertanya terkait ' . $topicLabel . '.'
    ),
    'tech' => buildPageContact(
        $chatContacts,
        $region,
        'tech',
        'Halo Technical Support YESNET, saya ' . $nama . ' (' . $identityText . '). Saya ingin melaporkan kendala internet.'
    ),
];

$primaryTeam    = $useTech ? 'tech' : 'care';
$primaryContact = $pageContacts[$primaryTeam];
$primaryLabel   = $useTech ? 'Technical Support' : 'Customer Care';


/*
|--------------------------------------------------------------------------
| RIWAYAT PESAN
|--------------------------------------------------------------------------
*/

$messages      = [];
$lastMessageId = 0;
$handledByCs   = false;

if ($chatReady) {
    try {
        $currentRoomId = findRoomId($conn, $customerId);

        if ($currentRoomId !== null) {
            $handledByCs = roomHandledByCs($conn, $currentRoomId);
            $messages    = fetchRoomMessages($conn, $currentRoomId, $topic, $hasTopic, 0, 200);

            if (!empty($messages)) {
                markCsMessagesRead($conn, $currentRoomId);
            }
        }
    } catch (Throwable $e) {
        error_log('Chat YESNET history query failed: ' . $e->getMessage());
        $messages = [];
    }
}

foreach ($messages as $row) {
    $lastMessageId = max($lastMessageId, (int) $row['id']);
}

$hasMessages = !empty($messages);

// Percakapan kosong = mulai dari menu utama (hindari langkah lama yang "nyangkut").
if ($chatReady && !$hasMessages && ($yenaFlow['step'] ?? 'menu') !== 'menu') {
    $_SESSION['yena_chat_flow'] = ['customer_id' => $customerId, 'step' => 'menu'];
    $yenaFlow = $_SESSION['yena_chat_flow'];
}

$backToMenu = ['🏠 Menu utama' => '0'];

$quickQuestionOptions = [
    'menu' => [
        '🧾 Cek tagihan'     => '1',
        '🛠️ Lapor gangguan' => '2',
        '📦 Daftar baru'     => '3',
    ],
    'billing_cid'            => $backToMenu,
    'billing_payment_choice' => ['💳 Kirim link pembayaran' => '1', '🏠 Menu utama' => '2'],
    'billing_after_link'     => ['🎧 Hubungi Customer Care' => '1', '🏠 Menu utama' => '2'],
    'complaint_region'       => ['Jakarta' => '1', 'Jawa Timur' => '2', '🏠 Menu utama' => '0'],
    'complaint_cid'          => $backToMenu,
    'complaint_description'  => $backToMenu,
    'complaint_resolution'   => [
        '✅ Sudah teratasi'       => '1',
        '🧾 Cek tagihan'          => '2',
        '🎧 Hubungi teknisi'      => '3',
    ],
];

$currentStep           = (string) ($yenaFlow['step'] ?? 'menu');
$currentQuickQuestions = $quickQuestionOptions[$currentStep] ?? $quickQuestionOptions['menu'];
$showQuickBar          = $chatReady && $hasMessages && !$handledByCs;

$welcomeOptions = [
    ['send' => '1', 'icon' => 'bi-receipt',            'title' => 'Cek Tagihan',          'desc' => 'Lihat tagihan & cara bayar'],
    ['send' => '2', 'icon' => 'bi-wifi-off',           'title' => 'Lapor Gangguan',       'desc' => 'Internet mati atau lambat'],
    ['send' => '3', 'icon' => 'bi-rocket-takeoff',     'title' => 'Daftar Berlangganan',  'desc' => 'Lihat paket internet baru'],
];


/*
|--------------------------------------------------------------------------
| BADGE SIDEBAR: LAPORAN GANGGUAN AKTIF
|--------------------------------------------------------------------------
*/

if ($customerId > 0 && columnExists($conn, 'complaint', 'id_customer')) {
    try {
        $sqlComplaint = "SELECT COUNT(*) AS total FROM complaint WHERE id_customer = ?";

        if (columnExists($conn, 'complaint', 'status')) {
            $sqlComplaint .= " AND LOWER(status) NOT IN ('closed', 'resolved')";
        }

        $stmt = $conn->prepare($sqlComplaint);
        $stmt->bind_param("i", $customerId);
        $stmt->execute();
        $rows = statementFetchAll($stmt);
        $totalGangguan = (int) ($rows[0]['total'] ?? 0);
        $stmt->close();
    } catch (Throwable $e) {
        error_log('Chat YESNET complaint count failed: ' . $e->getMessage());
    }
}


/*
|--------------------------------------------------------------------------
| NOTIFIKASI BELUM DIBACA
|--------------------------------------------------------------------------
*/

if (
    columnExists($conn, 'notifications', 'id_user') &&
    columnExists($conn, 'notifications', 'dibaca')
) {
    try {
        $stmt = $conn->prepare("
            SELECT COUNT(*) AS total
            FROM notifications
            WHERE (id_user = ? OR id_user IS NULL)
              AND dibaca = 0
        ");
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $rows = statementFetchAll($stmt);
        $unreadNotifications = (int) ($rows[0]['total'] ?? 0);
        $stmt->close();
    } catch (Throwable $e) {
        error_log('Chat YESNET notification count failed: ' . $e->getMessage());
    }
}


$currentPage = basename($_SERVER['PHP_SELF']);

$retentionText = CHAT_RETENTION_HOURS <= 0
    ? 'Riwayat chat tersimpan di akun Anda'
    : (CHAT_PURGE_OLD
        ? 'Chat dihapus otomatis setelah ' . retentionLabel()
        : 'Riwayat chat ditampilkan selama ' . retentionLabel());

$chatConfig = [
    'topic'        => $topic,
    'ready'        => $chatReady,
    'avatar'       => $avatar,
    'quickOptions' => $quickQuestionOptions,
    'step'         => $currentStep,
    'handled'      => $handledByCs,
    'lastId'       => $lastMessageId,
    'maxLength'    => CHAT_MAX_LENGTH,
    'pollInterval' => 5000,
];

?>
<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0f4cdb">

    <title>YeNa - Virtual Assistant Yesnet</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">

    <!-- Dashboard CSS (shell bersama) -->
    <link rel="stylesheet" href="assets/css/dashboard.css?v=<?= assetVersion('assets/css/dashboard.css'); ?>">

    <!-- Halaman Chat (harus setelah dashboard.css dan Bootstrap) -->
    <link rel="stylesheet" href="assets/css/chat.css?v=<?= assetVersion('assets/css/chat.css'); ?>">

    <link rel="stylesheet" href="assets/css/portal-unified.css?v=<?= assetVersion('assets/css/portal-unified.css'); ?>">
    <script defer src="assets/js/portal-ui.js?v=<?= assetVersion('assets/js/portal-ui.js'); ?>"></script>

</head>


<body class="dashboard-page chat-page">

<div class="customer-layout">

    <div class="sidebar-overlay" id="sidebarOverlay"></div>


    <!-- SIDEBAR -->
    <aside class="sidebar" id="sidebar">

        <div class="sidebar-brand">

            <div class="brand-logo"><i class="bi bi-wifi"></i></div>

            <div class="brand-text">
                <strong>YESNET</strong>
                <span>Customer Portal</span>
            </div>

            <button type="button" class="sidebar-close" id="sidebarClose" aria-label="Tutup menu">
                <i class="bi bi-x-lg"></i>
            </button>

        </div>


        <div class="sidebar-scroll">

            <div class="menu-section">

                <div class="menu-label">UTAMA</div>

                <a href="dashboard.php" class="menu-item <?= $currentPage === 'dashboard.php' ? 'active' : ''; ?>">
                    <span class="menu-icon"><i class="bi bi-grid-fill"></i></span>
                    <span class="menu-text">Dashboard</span>
                </a>

                <a href="usage.php" class="menu-item <?= $currentPage === 'usage.php' ? 'active' : ''; ?>">
                    <span class="menu-icon"><i class="bi bi-router-fill"></i></span>
                    <span class="menu-text">Internet Saya</span>
                </a>

                <a href="packages.php" class="menu-item <?= $currentPage === 'packages.php' ? 'active' : ''; ?>">
                    <span class="menu-icon"><i class="bi bi-box-seam-fill"></i></span>
                    <span class="menu-text">Paket Internet</span>
                </a>

                <a href="billing.php" class="menu-item <?= $currentPage === 'billing.php' ? 'active' : ''; ?>">
                    <span class="menu-icon"><i class="bi bi-receipt-cutoff"></i></span>
                    <span class="menu-text">Tagihan Saya</span>
                </a>

                <a href="speedtest.php" class="menu-item <?= $currentPage === 'speedtest.php' ? 'active' : ''; ?>">
                    <span class="menu-icon"><i class="bi bi-speedometer2"></i></span>
                    <span class="menu-text">Speed Test</span>
                </a>

                <a href="complaint.php" class="menu-item <?= $currentPage === 'complaint.php' ? 'active' : ''; ?>">
                    <span class="menu-icon"><i class="bi bi-tools"></i></span>
                    <span class="menu-text">Laporan Gangguan</span>
                    <?php if ($totalGangguan > 0): ?>
                        <span class="menu-badge"><?= $totalGangguan; ?></span>
                    <?php endif; ?>
                </a>

                <a href="network_status.php" class="menu-item <?= $currentPage === 'network_status.php' ? 'active' : ''; ?>">
                    <span class="menu-icon"><i class="bi bi-globe2"></i></span>
                    <span class="menu-text">Status Jaringan</span>
                </a>

                <a href="chat.php" class="menu-item <?= $currentPage === 'chat.php' ? 'active' : ''; ?>">
                    <span class="menu-icon"><i class="bi bi-chat-dots-fill"></i></span>
                    <span class="menu-text">Bantuan / Live Chat</span>
                </a>

            </div>


            <div class="menu-section">

                <div class="menu-label">LAYANAN</div>

                <?php if ($statusLangganan === 'belum_berlangganan'): ?>

                    <a href="../paket.php?mode=direct" class="menu-item">
                        <span class="menu-icon"><i class="bi bi-box-seam-fill"></i></span>
                        <span class="menu-text">Pilih Paket</span>
                    </a>

                <?php elseif ($statusLangganan === 'pending'): ?>

                    <a href="installation.php" class="menu-item">
                        <span class="menu-icon"><i class="bi bi-hammer"></i></span>
                        <span class="menu-text">Status Pemasangan</span>
                    </a>

                <?php elseif ($statusLangganan === 'active'): ?>

                    <a href="service_request.php" class="menu-item">
                        <span class="menu-icon"><i class="bi bi-plus-circle-fill"></i></span>
                        <span class="menu-text">Layanan Tambahan</span>
                    </a>

                <?php endif; ?>

            </div>


            <div class="menu-section">

                <div class="menu-label">AKUN</div>

                <a href="profile.php" class="menu-item">
                    <span class="menu-icon"><i class="bi bi-person-circle"></i></span>
                    <span class="menu-text">Profile Saya</span>
                </a>

                <a href="notifikasi.php" class="menu-item">
                    <span class="menu-icon"><i class="bi bi-bell-fill"></i></span>
                    <span class="menu-text">Notifikasi</span>
                </a>

                <a href="../logout.php" class="menu-item logout-item">
                    <span class="menu-icon"><i class="bi bi-box-arrow-right"></i></span>
                    <span class="menu-text">Logout</span>
                </a>

            </div>

        </div>


        <div class="sidebar-user">

            <div class="sidebar-user-avatar"><?= e($avatar); ?></div>

            <div class="sidebar-user-info">
                <strong><?= e($nama); ?></strong>
                <span><?= e($customerCid !== '' ? 'CID ' . $customerCid : 'ID pelanggan #' . $customerId); ?></span>
            </div>

            <i class="bi bi-three-dots"></i>

        </div>

    </aside>


    <!-- MAIN CONTENT -->
    <main class="main-content">

        <header class="topbar">

            <div class="topbar-left">

                <button type="button" class="mobile-menu-button" id="mobileMenuButton" aria-label="Buka menu">
                    <i class="bi bi-list"></i>
                </button>

                <div>
                    <div class="breadcrumb-text">
                        Customer Portal
                        <span>/</span>
                        Bantuan
                    </div>

                    <h1>Bantuan &amp; Live Chat</h1>
                </div>

            </div>


            <div class="topbar-right">

                <button
                    type="button"
                    class="theme-toggle"
                    id="themeToggle"
                    aria-label="Aktifkan tema gelap"
                    aria-pressed="false"
                    title="Ganti tema"
                >
                    <i class="bi bi-moon-stars" id="themeToggleIcon"></i>
                </button>

                <a href="notifikasi.php" class="notification-button" title="Notifikasi">
                    <i class="bi bi-bell"></i>

                    <span class="notification-count" <?= $unreadNotifications > 0 ? '' : 'hidden'; ?>><?= $unreadNotifications > 99 ? '99+' : $unreadNotifications; ?></span>
                </a>

                <div class="top-profile">

                    <div class="top-profile-avatar"><?= e($avatar); ?></div>

                    <div class="top-profile-info">
                        <strong><?= e($nama); ?></strong>
                        <span><?= e($customerCid !== '' ? 'CID ' . $customerCid : 'ID pelanggan #' . $customerId); ?></span>
                    </div>

                    <i class="bi bi-chevron-down"></i>

                </div>

            </div>

        </header>


        <div class="dashboard-content chat-content">

            <!-- PANEL CHAT -->
            <section class="dashboard-card chat-panel <?= $handledByCs ? 'is-handled' : ''; ?>" id="chatPanel" aria-label="Percakapan dengan YeNa">

                <!-- Header -->
                <div class="chat-header">

                    <div class="chat-agent">

                        <div class="chat-agent-avatar">
                            <i class="bi bi-stars" aria-hidden="true"></i>
                            <span class="chat-agent-dot" aria-hidden="true"></span>
                        </div>

                        <div class="chat-agent-info">
                            <div class="chat-agent-name">YeNa <span class="chat-agent-badge">Asisten Virtual</span></div>
                            <div class="chat-agent-status" id="chatAgentStatus">
                                <?= $handledByCs ? 'Customer Care sedang menangani chat Anda' : 'Online · siap membantu 24 jam'; ?>
                            </div>
                        </div>

                    </div>

                    <?php if ($primaryContact['wa'] !== ''): ?>

                        <div class="chat-header-actions">

                            <a
                                href="<?= e($primaryContact['wa']); ?>"
                                class="chat-action chat-action--wa"
                                target="_blank"
                                rel="noopener noreferrer"
                                title="WhatsApp <?= e($primaryLabel); ?>"
                            >
                                <i class="bi bi-whatsapp" aria-hidden="true"></i>
                                <span>WhatsApp</span>
                            </a>

                            <a
                                href="<?= e($primaryContact['tel']); ?>"
                                class="chat-action chat-action--icon"
                                title="Telepon <?= e($primaryLabel); ?>"
                                aria-label="Telepon <?= e($primaryLabel); ?>"
                            >
                                <i class="bi bi-telephone-fill" aria-hidden="true"></i>
                            </a>

                        </div>

                    <?php endif; ?>

                </div>


                <div class="chat-handler-note" id="chatHandlerNote" role="status" <?= $handledByCs ? '' : 'hidden'; ?>>
                    <i class="bi bi-headset" aria-hidden="true"></i>
                    <span>Petugas Customer Care sedang menangani percakapan ini. Balasan akan muncul di sini.</span>
                </div>


                <!-- Pesan -->
                <div class="chat-body" id="chatBody">

                    <div class="chat-messages" id="chatMessages" aria-live="polite">

                        <?php if (!$chatReady): ?>

                            <div class="chat-empty" role="status">
                                <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
                                <strong>Fitur chat belum siap</strong>
                                <span>Silakan hubungi kami melalui WhatsApp atau telepon di atas.</span>
                            </div>

                        <?php elseif (!$hasMessages): ?>

                            <div class="chat-welcome" id="chatPlaceholder">

                                <div class="chat-welcome-icon"><i class="bi bi-stars" aria-hidden="true"></i></div>

                                <h2 class="chat-welcome-title">Halo, <?= e($firstName); ?>! 👋</h2>

                                <p class="chat-welcome-text">
                                    Saya <strong>YeNa</strong>, asisten virtual Yesnet.
                                    Mau dibantu apa hari ini?
                                </p>

                                <div class="chat-welcome-grid">

                                    <?php foreach ($welcomeOptions as $option): ?>

                                        <button type="button" class="welcome-option" data-send="<?= e($option['send']); ?>">
                                            <span class="welcome-option-icon"><i class="bi <?= e($option['icon']); ?>" aria-hidden="true"></i></span>
                                            <span class="welcome-option-text">
                                                <strong><?= e($option['title']); ?></strong>
                                                <small><?= e($option['desc']); ?></small>
                                            </span>
                                            <i class="bi bi-chevron-right welcome-option-arrow" aria-hidden="true"></i>
                                        </button>

                                    <?php endforeach; ?>

                                </div>

                                <p class="chat-welcome-hint">
                                    Atau langsung ketik pertanyaan Anda di bawah, misalnya
                                    <em>"Berapa tagihan saya bulan ini?"</em>
                                </p>

                            </div>

                        <?php else: ?>

                            <?php foreach ($messages as $msg): ?>

                                <?php
                                $isCustomer = (string) $msg['sender_type'] === 'customer';
                                $isAuto     = !$isCustomer && (int) $msg['sender_id'] === 0;
                                $rowClass   = $isCustomer ? 'customer-message' : ('cs-message ' . ($isAuto ? 'is-auto' : 'is-agent'));
                                ?>

                                <div
                                    class="message-row <?= $rowClass; ?>"
                                    id="chat-message-<?= (int) $msg['id']; ?>"
                                    data-id="<?= (int) $msg['id']; ?>"
                                >

                                    <?php if (!$isCustomer): ?>
                                        <div class="message-avatar" aria-hidden="true">
                                            <i class="bi <?= $isAuto ? 'bi-stars' : 'bi-headset'; ?>"></i>
                                        </div>
                                    <?php endif; ?>

                                    <div class="message-content">

                                        <?php if (!$isCustomer): ?>
                                            <div class="message-name">
                                                <?= e(senderLabel((string) $msg['sender_type'], (int) $msg['sender_id'])); ?>
                                            </div>
                                        <?php endif; ?>

                                        <div class="message-bubble"><?= renderChatMessage((string) $msg['message']); ?></div>

                                        <div class="message-time"><?= e(formatWaktuChat($msg['created_at'])); ?></div>

                                    </div>

                                </div>

                            <?php endforeach; ?>

                        <?php endif; ?>

                    </div>

                </div>


                <!-- Balasan cepat -->
                <?php if ($chatReady): ?>

                    <div class="chat-quick" id="chatQuick" <?= $showQuickBar ? '' : 'hidden'; ?>>

                        <div class="chat-quick-list" id="chatQuickList">

                            <?php foreach ($currentQuickQuestions as $label => $value): ?>
                                <button type="button" class="quick-question" data-send="<?= e($value); ?>">
                                    <?= e($label); ?>
                                </button>
                            <?php endforeach; ?>

                        </div>

                    </div>

                <?php endif; ?>


                <!-- Form -->
                <div class="chat-footer">

                    <?php if ($messageError !== ''): ?>

                        <div class="chat-error" role="alert">
                            <i class="bi bi-exclamation-circle" aria-hidden="true"></i>
                            <span><?= e($messageError); ?></span>
                        </div>

                    <?php endif; ?>

                    <form method="POST" action="chat.php?topic=<?= e($topic); ?>" class="message-form" id="messageForm">

                        <input type="hidden" name="topic" value="<?= e($topic); ?>">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken); ?>">

                        <div class="message-input-wrapper">

                            <label for="messageInput" class="visually-hidden">Tulis pesan</label>

                            <textarea
                                name="message"
                                id="messageInput"
                                rows="1"
                                placeholder="Tanyakan apa saja ke YeNa…"
                                maxlength="<?= CHAT_MAX_LENGTH; ?>"
                                autocomplete="off"
                                <?= $chatReady ? '' : 'disabled'; ?>
                            ><?= e($draftMessage); ?></textarea>

                            <span class="character-count" id="characterCount" hidden></span>

                        </div>

                        <button
                            type="submit"
                            class="send-button"
                            id="sendButton"
                            title="Kirim pesan"
                            aria-label="Kirim pesan"
                            <?= $chatReady ? '' : 'disabled'; ?>
                        >
                            <i class="bi bi-send-fill" aria-hidden="true"></i>
                        </button>

                    </form>

                    <div class="chat-footer-info">
                        <span><i class="bi bi-clock-history" aria-hidden="true"></i> <?= e($retentionText); ?></span>
                        <span id="footerHint">Enter untuk kirim · Shift+Enter baris baru</span>
                    </div>

                </div>

            </section>


            <!-- PANEL SAMPING -->
            <aside class="chat-side" aria-label="Informasi bantuan">

                <div class="dashboard-card chat-side-card">

                    <div class="side-card-title">
                        <i class="bi bi-headset" aria-hidden="true"></i>
                        <h3>Hubungi Petugas</h3>
                    </div>

                    <?php
                    $teams = [
                        'care' => ['label' => 'Customer Care',     'desc' => 'Tagihan, pendaftaran & pertanyaan umum', 'icon' => 'bi-person-heart'],
                        'tech' => ['label' => 'Technical Support', 'desc' => 'Internet mati, lambat & WiFi',          'icon' => 'bi-tools'],
                    ];
                    $anyContact = false;
                    ?>

                    <div class="contact-list">

                        <?php foreach ($teams as $kind => $team): ?>

                            <?php if ($pageContacts[$kind]['wa'] === '') { continue; } ?>
                            <?php $anyContact = true; ?>

                            <div class="contact-item contact-item--<?= e($kind); ?>">

                                <div class="contact-item-head">
                                    <span class="contact-item-icon"><i class="bi <?= e($team['icon']); ?>" aria-hidden="true"></i></span>
                                    <span>
                                        <strong><?= e($team['label']); ?></strong>
                                        <small><?= e($team['desc']); ?></small>
                                    </span>
                                </div>

                                <div class="contact-item-actions">
                                    <a href="<?= e($pageContacts[$kind]['wa']); ?>" target="_blank" rel="noopener noreferrer" class="contact-btn contact-btn--wa">
                                        <i class="bi bi-whatsapp" aria-hidden="true"></i> WhatsApp
                                    </a>
                                    <a href="<?= e($pageContacts[$kind]['tel']); ?>" class="contact-btn contact-btn--tel">
                                        <i class="bi bi-telephone-fill" aria-hidden="true"></i> Telepon
                                    </a>
                                </div>

                            </div>

                        <?php endforeach; ?>

                        <?php if (!$anyContact): ?>
                            <p class="side-muted">Nomor kontak belum tersedia. Silakan hubungi administrator.</p>
                        <?php endif; ?>

                    </div>

                </div>


                <div class="dashboard-card chat-side-card">

                    <div class="side-card-title">
                        <i class="bi bi-lightbulb" aria-hidden="true"></i>
                        <h3>Cara Pakai YeNa</h3>
                    </div>

                    <ol class="how-list">
                        <li><span>1</span>Ketik pertanyaan Anda dengan bahasa sehari-hari, atau pilih menu.</li>
                        <li><span>2</span>YeNa menjawab berdasarkan data akun &amp; tagihan Anda.</li>
                        <li><span>3</span>Butuh petugas? Tekan tombol WhatsApp atau Telepon.</li>
                    </ol>

                    <p class="side-muted">Ketik <strong>0</strong> atau <strong>menu</strong> kapan saja untuk kembali ke menu utama.</p>

                </div>


                <a href="complaint.php" class="dashboard-card chat-side-card side-cta">
                    <span class="side-cta-icon"><i class="bi bi-clipboard2-pulse" aria-hidden="true"></i></span>
                    <span class="side-cta-text">
                        <strong>Internet bermasalah?</strong>
                        <small>Buat Laporan Gangguan agar tercatat &amp; ditindaklanjuti teknisi.</small>
                    </span>
                    <i class="bi bi-arrow-right" aria-hidden="true"></i>
                </a>

            </aside>

        </div>

    </main>

</div>


<script>

document.addEventListener('DOMContentLoaded', function () {

    'use strict';

    /* =====================================================
       MOBILE SIDEBAR
    ===================================================== */

    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('sidebarOverlay');
    const mobileButton = document.getElementById('mobileMenuButton');
    const closeButton = document.getElementById('sidebarClose');

    function openSidebar() {
        if (!sidebar) { return; }
        sidebar.classList.add('show');
        if (overlay) { overlay.classList.add('show'); }
        document.body.classList.add('sidebar-open');
    }

    function closeSidebar() {
        if (!sidebar) { return; }
        sidebar.classList.remove('show');
        if (overlay) { overlay.classList.remove('show'); }
        document.body.classList.remove('sidebar-open');
    }

    if (mobileButton) { mobileButton.addEventListener('click', openSidebar); }
    if (closeButton) { closeButton.addEventListener('click', closeSidebar); }
    if (overlay) { overlay.addEventListener('click', closeSidebar); }


    /* =====================================================
       TEMA
    ===================================================== */

    const themeToggle = document.getElementById('themeToggle');
    const themeToggleIcon = document.getElementById('themeToggleIcon');

    function applyTheme(theme) {
        const isDark = theme === 'dark';
        document.body.dataset.theme = isDark ? 'dark' : 'light';

        if (themeToggle) {
            themeToggle.setAttribute('aria-pressed', isDark ? 'true' : 'false');
            themeToggle.setAttribute('aria-label', isDark ? 'Aktifkan tema terang' : 'Aktifkan tema gelap');
        }

        if (themeToggleIcon) {
            themeToggleIcon.className = isDark ? 'bi bi-sun' : 'bi bi-moon-stars';
        }
    }

    try {
        applyTheme(localStorage.getItem('yesnet-customer-theme') || 'light');
    } catch (error) {
        applyTheme('light');
    }

    if (themeToggle) {
        themeToggle.addEventListener('click', function () {
            const nextTheme = document.body.dataset.theme === 'dark' ? 'light' : 'dark';
            applyTheme(nextTheme);

            try {
                localStorage.setItem('yesnet-customer-theme', nextTheme);
            } catch (error) {
                /* abaikan */
            }
        });
    }


    /* =====================================================
       CHAT
    ===================================================== */

    const CHAT = <?= json_encode($chatConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); ?>;

    const chatPanel = document.getElementById('chatPanel');
    const chatBody = document.getElementById('chatBody');
    const chatMessages = document.getElementById('chatMessages');
    const handlerNote = document.getElementById('chatHandlerNote');
    const agentStatus = document.getElementById('chatAgentStatus');
    const quickBar = document.getElementById('chatQuick');
    const quickList = document.getElementById('chatQuickList');
    const messageInput = document.getElementById('messageInput');
    const characterCount = document.getElementById('characterCount');
    const messageForm = document.getElementById('messageForm');
    const sendButton = document.getElementById('sendButton');
    const footerHint = document.getElementById('footerHint');

    const LINK_PATTERN = /(https:\/\/www\.sinaralamabadi\.com\/(?:tagihan|paket\.php\?mode=direct)|https:\/\/wa\.me\/[0-9]+(?:\?[A-Za-z0-9%._~=&+-]*)?|tel:\+?[0-9]+)/g;
    const MAX_LENGTH = Number(CHAT.maxLength) || 2000;
    const isTouch = !!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches);

    let lastMessageId = Number(CHAT.lastId) || 0;
    let currentStep = String(CHAT.step || 'menu');
    let handled = Boolean(CHAT.handled);
    let isSending = false;
    let pollPending = false;

    if (footerHint && isTouch) {
        footerHint.textContent = 'Tekan tombol kirim untuk mengirim';
    }

    function clearChildren(element) {
        while (element.firstChild) { element.removeChild(element.firstChild); }
    }

    function sleep(ms) {
        return new Promise(function (resolve) { window.setTimeout(resolve, ms); });
    }

    function isNearBottom() {
        return !chatBody || chatBody.scrollHeight - chatBody.scrollTop - chatBody.clientHeight < 140;
    }

    function scrollToBottom(smooth) {
        if (!chatBody) { return; }

        try {
            chatBody.scrollTo({ top: chatBody.scrollHeight, behavior: smooth ? 'smooth' : 'auto' });
        } catch (error) {
            chatBody.scrollTop = chatBody.scrollHeight;
        }
    }

    function removePlaceholder() {
        const placeholder = document.getElementById('chatPlaceholder');
        if (placeholder) { placeholder.remove(); }
    }

    /* ---------- Status penanganan & balasan cepat ---------- */

    function renderQuickReplies() {
        if (!quickBar || !quickList) { return; }

        if (!CHAT.ready || handled || document.getElementById('chatPlaceholder')) {
            quickBar.hidden = true;
            return;
        }

        const options = CHAT.quickOptions[currentStep] || CHAT.quickOptions.menu || {};
        clearChildren(quickList);

        Object.keys(options).forEach(function (label) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'quick-question';
            button.dataset.send = options[label];
            button.textContent = label;
            quickList.appendChild(button);
        });

        quickBar.hidden = quickList.children.length === 0;
    }

    function setHandled(isHandled) {
        handled = isHandled;

        if (handlerNote) { handlerNote.hidden = !isHandled; }
        if (chatPanel) { chatPanel.classList.toggle('is-handled', isHandled); }
        if (agentStatus) {
            agentStatus.textContent = isHandled
                ? 'Customer Care sedang menangani chat Anda'
                : 'Online · siap membantu 24 jam';
        }

        renderQuickReplies();
    }

    /* ---------- Render pesan ---------- */

    function linkInfo(url) {
        if (url.indexOf('tel:') === 0) {
            return { label: '+' + url.replace(/\D+/g, ''), icon: 'bi-telephone-fill', type: 'tel', external: false };
        }
        if (url.indexOf('https://wa.me/') === 0) {
            return { label: 'Chat WhatsApp', icon: 'bi-whatsapp', type: 'wa', external: true };
        }
        if (url.indexOf('/tagihan') !== -1) {
            return { label: 'Buka Halaman Pembayaran', icon: 'bi-credit-card-fill', type: 'pay', external: true };
        }
        return { label: 'Lihat Pilihan Paket', icon: 'bi-box-seam-fill', type: 'package', external: true };
    }

    function appendMessageText(element, message) {
        let lastIndex = 0;
        let match;

        function appendText(text) {
            text.split('\n').forEach(function (line, index) {
                if (index > 0) { element.appendChild(document.createElement('br')); }
                if (line !== '') { element.appendChild(document.createTextNode(line)); }
            });
        }

        LINK_PATTERN.lastIndex = 0;

        while ((match = LINK_PATTERN.exec(message)) !== null) {
            appendText(message.slice(lastIndex, match.index));

            const info = linkInfo(match[0]);
            const link = document.createElement('a');
            link.href = match[0];
            link.className = 'msg-link msg-link--' + info.type;

            if (info.external) {
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
            }

            const icon = document.createElement('i');
            icon.className = 'bi ' + info.icon;
            icon.setAttribute('aria-hidden', 'true');

            const label = document.createElement('span');
            label.textContent = info.label;

            link.append(icon, label);
            element.appendChild(link);

            lastIndex = match.index + match[0].length;
        }

        appendText(message.slice(lastIndex));
    }

    function buildMessageRow(item, status) {
        const isCustomer = item.sender === 'customer';
        const isAuto = !isCustomer && Boolean(item.is_auto);

        const row = document.createElement('div');
        row.className = 'message-row is-new ' + (isCustomer ? 'customer-message' : 'cs-message ' + (isAuto ? 'is-auto' : 'is-agent'));

        if (!isCustomer) {
            const avatar = document.createElement('div');
            avatar.className = 'message-avatar';
            avatar.setAttribute('aria-hidden', 'true');
            const icon = document.createElement('i');
            icon.className = 'bi ' + (isAuto ? 'bi-stars' : 'bi-headset');
            avatar.appendChild(icon);
            row.appendChild(avatar);
        }

        const content = document.createElement('div');
        content.className = 'message-content';

        if (!isCustomer) {
            const name = document.createElement('div');
            name.className = 'message-name';
            name.textContent = String(item.label || '');
            content.appendChild(name);
        }

        const bubble = document.createElement('div');
        bubble.className = 'message-bubble';
        appendMessageText(bubble, String(item.message || ''));
        content.appendChild(bubble);

        const meta = document.createElement('div');
        meta.className = 'message-time';
        meta.textContent = String(item.time_label || '');

        if (status) {
            const statusEl = document.createElement('span');
            statusEl.className = 'message-status';
            statusEl.textContent = status;
            meta.appendChild(statusEl);
        }

        content.appendChild(meta);
        row.appendChild(content);

        return row;
    }

    function appendMessage(item, status) {
        if (!chatMessages) { return; }

        const messageId = Number(item.id) || 0;

        if (messageId > 0 && document.getElementById('chat-message-' + messageId)) {
            return;
        }

        const row = buildMessageRow(item, status);

        if (messageId > 0) {
            row.id = 'chat-message-' + messageId;
            row.dataset.id = String(messageId);
        }

        chatMessages.appendChild(row);

        if (messageId > lastMessageId) { lastMessageId = messageId; }

        return row;
    }

    /* ---------- Indikator mengetik ---------- */

    function showTyping() {
        if (!chatMessages || document.getElementById('typingIndicator')) { return; }

        const row = document.createElement('div');
        row.className = 'message-row cs-message is-auto typing-row is-new';
        row.id = 'typingIndicator';

        const avatar = document.createElement('div');
        avatar.className = 'message-avatar';
        const icon = document.createElement('i');
        icon.className = 'bi bi-stars';
        avatar.appendChild(icon);

        const content = document.createElement('div');
        content.className = 'message-content';

        const bubble = document.createElement('div');
        bubble.className = 'message-bubble typing-bubble';
        bubble.setAttribute('aria-label', 'YeNa sedang mengetik');
        bubble.append(document.createElement('span'), document.createElement('span'), document.createElement('span'));

        content.appendChild(bubble);
        row.append(avatar, content);
        chatMessages.appendChild(row);
        scrollToBottom(true);
    }

    function hideTyping() {
        const typing = document.getElementById('typingIndicator');
        if (typing) { typing.remove(); }
    }

    /* ---------- Error ---------- */

    function clearError() {
        const error = document.querySelector('.chat-error');
        if (error) { error.remove(); }
    }

    function showError(message) {
        if (!messageForm) { return; }

        clearError();

        const box = document.createElement('div');
        box.className = 'chat-error';
        box.setAttribute('role', 'alert');

        const icon = document.createElement('i');
        icon.className = 'bi bi-exclamation-circle';
        const text = document.createElement('span');
        text.textContent = message;

        box.append(icon, text);
        messageForm.parentNode.insertBefore(box, messageForm);
    }

    /* ---------- Input ---------- */

    function updateCharacterCount() {
        if (!messageInput || !characterCount) { return; }

        const length = messageInput.value.length;
        characterCount.hidden = length < MAX_LENGTH * 0.75;
        characterCount.textContent = length + '/' + MAX_LENGTH;
        characterCount.classList.toggle('is-warning', length >= MAX_LENGTH * 0.95);
    }

    function autoResize() {
        if (!messageInput) { return; }
        messageInput.style.height = 'auto';
        messageInput.style.height = Math.min(messageInput.scrollHeight, 140) + 'px';
    }

    function setBusy(busy) {
        isSending = busy;
        if (sendButton) { sendButton.disabled = busy || !CHAT.ready; }
        if (messageForm) {
            if (busy) { messageForm.setAttribute('aria-busy', 'true'); }
            else { messageForm.removeAttribute('aria-busy'); }
        }
        document.querySelectorAll('[data-send]').forEach(function (button) {
            button.disabled = busy;
        });
    }

    async function readJson(response) {
        const type = response.headers.get('Content-Type') || '';

        if (type.indexOf('application/json') === -1) {
            throw new Error('Sesi Anda mungkin sudah berakhir. Muat ulang halaman lalu coba lagi.');
        }

        return response.json();
    }

    /* ---------- Kirim pesan ---------- */

    async function sendMessage(presetText) {
        if (isSending || !CHAT.ready || !messageForm || !messageInput) { return; }

        const text = (typeof presetText === 'string' ? presetText : messageInput.value).trim();

        if (text === '') {
            messageInput.focus();
            return;
        }

        if (text.length > MAX_LENGTH) {
            showError('Pesan maksimal ' + MAX_LENGTH + ' karakter.');
            return;
        }

        const draft = messageInput.value;
        const formData = new FormData(messageForm);
        formData.set('message', text);

        clearError();
        setBusy(true);
        removePlaceholder();

        // Tampilkan pesan customer langsung (sementara) agar terasa cepat.
        const pendingRow = buildMessageRow({ sender: 'customer', message: text, time_label: '' }, 'Mengirim…');
        pendingRow.classList.add('is-pending');
        if (chatMessages) { chatMessages.appendChild(pendingRow); }

        if (typeof presetText !== 'string') {
            messageInput.value = '';
            updateCharacterCount();
            autoResize();
        }

        if (quickBar) { quickBar.hidden = true; }
        scrollToBottom(true);
        showTyping();

        const startedAt = Date.now();

        try {
            const response = await fetch(messageForm.action, {
                method: 'POST',
                body: formData,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                cache: 'no-store',
                credentials: 'same-origin'
            });

            const payload = await readJson(response);

            if (!response.ok) {
                throw new Error(payload.error || 'Pesan gagal dikirim. Silakan coba lagi.');
            }

            // Jeda singkat agar animasi "mengetik" terlihat natural.
            const wait = 500 - (Date.now() - startedAt);
            if (wait > 0) { await sleep(wait); }

            hideTyping();
            pendingRow.remove();

            (Array.isArray(payload.messages) ? payload.messages : []).forEach(function (item) {
                appendMessage(item, item.sender === 'customer' ? '✓ Terkirim' : '');
            });

            if (payload.flow_step) { currentStep = String(payload.flow_step); }
            setHandled(Boolean(payload.handled_by_cs));
            scrollToBottom(true);

        } catch (error) {
            hideTyping();
            pendingRow.remove();

            if (typeof presetText !== 'string' && messageInput.value === '') {
                messageInput.value = draft;
                updateCharacterCount();
                autoResize();
            }

            showError(error.message || 'Pesan gagal dikirim. Silakan coba lagi.');
            renderQuickReplies();

        } finally {
            setBusy(false);
            if (!isTouch) { messageInput.focus(); }
        }
    }

    if (messageForm) {
        messageForm.addEventListener('submit', function (event) {
            event.preventDefault();
            sendMessage();
        });
    }

    // Tombol menu / balasan cepat langsung mengirim pesan.
    document.addEventListener('click', function (event) {
        const trigger = event.target.closest('[data-send]');

        if (!trigger || trigger.disabled) { return; }

        event.preventDefault();
        sendMessage(String(trigger.dataset.send || ''));
    });

    if (messageInput) {
        messageInput.addEventListener('input', function () {
            updateCharacterCount();
            autoResize();
        });

        // Desktop: Enter = kirim, Shift+Enter = baris baru. HP: Enter = baris baru.
        messageInput.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && !isTouch) {
                event.preventDefault();
                sendMessage();
            }
        });
    }

    /* ---------- Polling balasan baru ---------- */

    async function pollMessages() {
        if (!CHAT.ready || pollPending || isSending || document.hidden) { return; }

        pollPending = true;

        try {
            const url = 'chat.php?poll=1&topic=' + encodeURIComponent(CHAT.topic)
                + '&after=' + encodeURIComponent(lastMessageId);

            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
                credentials: 'same-origin'
            });

            if (!response.ok) { return; }

            const payload = await readJson(response);
            const items = Array.isArray(payload.messages) ? payload.messages : [];

            if (isSending) { return; }

            if (payload.flow_step) { currentStep = String(payload.flow_step); }

            if (items.length > 0) {
                const stickToBottom = isNearBottom();

                removePlaceholder();
                items.forEach(function (item) {
                    if (Number(item.id) > lastMessageId) { appendMessage(item); }
                });

                if (stickToBottom) { scrollToBottom(true); }
            }

            setHandled(Boolean(payload.handled_by_cs));

        } catch (error) {
            /* Gagal sementara (koneksi/sesi): coba lagi pada interval berikutnya. */
        } finally {
            pollPending = false;
        }
    }

    /* ---------- Mulai ---------- */

    scrollToBottom(false);
    updateCharacterCount();
    autoResize();

    if (CHAT.ready) {
        window.setInterval(pollMessages, Number(CHAT.pollInterval) || 5000);

        document.addEventListener('visibilitychange', function () {
            if (!document.hidden) { pollMessages(); }
        });
    }

});

</script>

</body>

</html>