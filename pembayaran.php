<?php
/*
 * MODE DEBUG
 * true  = error PHP dan detail error asli ditampilkan di halaman.
 * false = pelanggan hanya melihat pesan umum (WAJIB false di server produksi).
 * Isi error lengkap selalu dicatat ke log error PHP, apa pun nilainya.
 * Set false setelah pembayaran berhasil diuji.
 */
// Debug hanya aktif bila server men-set YESNET_DEBUG=1. JANGAN aktif di produksi.
$pembayaranDebug = getenv('YESNET_DEBUG') === '1';

if ($pembayaranDebug) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);

    // Ubah error fatal (penyebab HTTP 500) menjadi pesan yang terbaca.
    register_shutdown_function(static function () {
        $err = error_get_last();
        $fatal = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR];
        if ($err && in_array($err['type'], $fatal, true)) {
            if (!headers_sent()) {
                http_response_code(200);
                header('Content-Type: text/html; charset=utf-8');
            }
            echo '<pre style="background:#fee;padding:12px;white-space:pre-wrap">'
                . htmlspecialchars('FATAL: ' . $err['message']
                . ' @ ' . basename($err['file']) . ':' . $err['line'])
                . '</pre>';
        }
    });
}

/* Detail error untuk mode debug (kosong jika debug mati). */
$debugDetail = static function (Throwable $e) use ($pembayaranDebug): string {
    return $pembayaranDebug
        ? ' [DEBUG] ' . get_class($e) . ': ' . $e->getMessage()
            . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'
        : '';
};

require_once __DIR__ . '/config/app.php';

/* ==================================================================
   ATURAN TAGIHAN KE CUSTOMER
   ------------------------------------------------------------------
   Total pembayaran = Harga paket (dari paket_wifi) + Biaya Admin + VAT.
   Biaya Admin + VAT = Harga paket x persen metode (tarif gabungan,
   VAT TIDAK ditambahkan lagi).

   Pembagian biaya tambahan Customer/Internal (billingCharges) tetap
   dihitung dan disimpan ke kolom pembukuan seperti sebelumnya, tetapi
   TIDAK ditagihkan ke Customer (sesuai rumus total di atas).
   Jika bagian Customer dari biaya tambahan ingin ikut ditagihkan lagi,
   ubah konstanta di bawah menjadi true.
   ================================================================== */
if (!defined('PEMBAYARAN_TAGIH_BIAYA_TAMBAHAN')) {
    define('PEMBAYARAN_TAGIH_BIAYA_TAMBAHAN', false);
}

/*
 * Pembagian biaya tambahan (PPN & lainnya) 50% Customer / 50% Internal.
 * Jika config/billing_split.php ada di server, file itu yang dipakai.
 */
$billingSplitFile = __DIR__ . '/config/billing_split.php';
if (is_file($billingSplitFile)) {
    require_once $billingSplitFile;
}

if (!defined('BILLING_EXTRA_CHARGES')) {
    define('BILLING_EXTRA_CHARGES', [
        'Biaya tambahan (PPN & lainnya)' => 20,
    ]);
}

if (!defined('BILLING_EXTRA_CUSTOMER_SHARE_PERCENT')) {
    define('BILLING_EXTRA_CUSTOMER_SHARE_PERCENT', 50);
}

if (!function_exists('billingCharges')) {
    /** Hitung rincian pembagian biaya tambahan dari harga paket asli. */
    function billingCharges($hargaAsli): array
    {
        $base = (int) round((float) $hargaAsli);
        if ($base < 0) {
            $base = 0;
        }

        $komponen = [];
        $tambahan = 0;
        $tambahanPersen = 0.0;

        foreach ((array) BILLING_EXTRA_CHARGES as $label => $persen) {
            $persen = (float) $persen;
            $nominal = (int) round($base * $persen / 100);

            $komponen[] = [
                'label'   => (string) $label,
                'persen'  => $persen,
                'nominal' => $nominal,
            ];

            $tambahan += $nominal;
            $tambahanPersen += $persen;
        }

        $customerPercent = (int) BILLING_EXTRA_CUSTOMER_SHARE_PERCENT;
        $customerPart = (int) round($tambahan * $customerPercent / 100);
        $internalPart = $tambahan - $customerPart;

        return [
            'harga_asli'        => $base,
            'komponen'          => $komponen,
            'tambahan_persen'   => $tambahanPersen,
            'tambahan'          => $tambahan,
            'customer_persen'   => $customerPercent,
            'tambahan_customer' => $customerPart,
            'internal_persen'   => 100 - $customerPercent,
            'tambahan_internal' => $internalPart,
            'subtotal_customer' => $base + $customerPart,
            'total_biaya'       => $base + $tambahan,
        ];
    }
}

/* ==================================================================
   DAFTAR METODE PEMBAYARAN & PERSEN BIAYA ADMIN + VAT
   ------------------------------------------------------------------
   'persen'   = tarif gabungan Biaya Admin + VAT (tidak ditampilkan ke Customer).
   'channels' = kode metode di Xendit Invoice API. Kode harus sama dengan
                yang aktif di Dashboard Xendit. Metode yang BELUM aktif di
                Xendit sebaiknya dihapus / diberi komentar.
   Urutan di sini = urutan di dropdown. Metode pertama jadi default.
   ================================================================== */
function pembayaranMetodeGroups(): array
{
    return [
        'qr' => [
            'label' => 'Pembayaran QR',
            'items' => [
                'qris' => ['label' => 'QRIS', 'persen' => 2.055, 'channels' => ['QRIS']],
            ],
        ],
        'va' => [
            'label' => 'Virtual Account',
            'items' => [
                'va_mandiri'   => ['label' => 'VA Mandiri',           'persen' => 1.97, 'channels' => ['MANDIRI']],
                'va_bri'       => ['label' => 'VA BRI',               'persen' => 3.36, 'channels' => ['BRI']],
                'va_bca'       => ['label' => 'VA BCA',               'persen' => 3.60, 'channels' => ['BCA']],
                'va_bjb'       => ['label' => 'VA BJB',               'persen' => 4.38, 'channels' => ['BJB']],
                'va_bnc'       => ['label' => 'VA BNC',               'persen' => 4.38, 'channels' => ['BNC']],
                'va_bni'       => ['label' => 'VA BNI',               'persen' => 4.38, 'channels' => ['BNI']],
                'va_bsi'       => ['label' => 'VA BSI',               'persen' => 4.38, 'channels' => ['BSI']],
                'va_cimb'      => ['label' => 'VA CIMB',              'persen' => 4.38, 'channels' => ['CIMB']],
                'va_hana'      => ['label' => 'VA HANA',              'persen' => 4.38, 'channels' => ['HANA']],
                'va_muamalat'  => ['label' => 'VA MUAMALAT',          'persen' => 4.38, 'channels' => ['MUAMALAT']],
                'va_permata'   => ['label' => 'VA PERMATA',           'persen' => 4.38, 'channels' => ['PERMATA']],
                'va_sampoerna' => ['label' => 'VA SAHABAT SAMPOERNA', 'persen' => 4.38, 'channels' => ['SAHABAT_SAMPOERNA']],
            ],
        ],
        'ewallet' => [
            'label' => 'E-Wallet',
            'items' => [
                'shopeepay' => ['label' => 'ShopeePay', 'persen' => 3.35, 'channels' => ['SHOPEEPAY']],
                'dana'      => ['label' => 'DANA',      'persen' => 3.02, 'channels' => ['DANA']],
                'gopay'     => ['label' => 'GoPay',     'persen' => 4.38, 'channels' => ['GOPAY']],
                'ovo'       => ['label' => 'OVO',       'persen' => 4.38, 'channels' => ['OVO']],
                'linkaja'   => ['label' => 'LinkAja',   'persen' => 4.38, 'channels' => ['LINKAJA']],
            ],
        ],
        'retail' => [
            'label' => 'Outlet Ritel',
            'items' => [
                'alfamart' => ['label' => 'Alfamart', 'persen' => 2.28, 'channels' => ['ALFAMART']],
            ],
        ],
        'card' => [
            'label' => 'Kartu',
            'items' => [
                'credit_card' => ['label' => 'Kartu Kredit / Debit', 'persen' => 4.38, 'channels' => ['CREDIT_CARD']],
            ],
        ],
        'paylater' => [
            'label' => 'PayLater',
            'items' => [
                'kredivo' => ['label' => 'Kredivo', 'persen' => 4.38, 'channels' => ['KREDIVO']],
                'akulaku' => ['label' => 'Akulaku', 'persen' => 4.38, 'channels' => ['AKULAKU']],
                'atome'   => ['label' => 'Atome',   'persen' => 4.38, 'channels' => ['ATOME']],
            ],
        ],
    ];
}

/** Semua metode dalam satu daftar: key => opsi. */
function pembayaranMetodeOptions(): array
{
    $out = [];
    foreach (pembayaranMetodeGroups() as $groupKey => $group) {
        foreach ($group['items'] as $key => $opt) {
            $opt['group'] = $groupKey;
            $out[$key] = $opt;
        }
    }
    return $out;
}

/** Ambil satu metode dari key yang dikirim form, atau null jika tidak valid. */
function pembayaranMetodeOption(string $key): ?array
{
    $all = pembayaranMetodeOptions();
    return $all[$key] ?? null;
}

/**
 * Biaya Admin + VAT = harga paket x persen metode.
 * Rupiah di Xendit (IDR) harus bilangan bulat, jadi dibulatkan ke atas
 * ke rupiah penuh (contoh: 2.462,50 -> 2.463; 2.568,75 -> 2.569).
 * round(..., 4) dulu agar galat float tidak ikut dibulatkan ke atas.
 */
function pembayaranHitungFee(int $hargaPaket, array $opt): int
{
    $persen = (float) ($opt['persen'] ?? 0);
    if ($hargaPaket <= 0 || $persen <= 0) {
        return 0;
    }
    return (int) ceil(round($hargaPaket * $persen / 100, 4));
}

/** Nominal yang ditagihkan sebelum biaya admin (harga paket [+ bagian customer jika diaktifkan]). */
function pembayaranDasarTagihan(array $split): int
{
    return (int) $split['harga_asli']
        + (PEMBAYARAN_TAGIH_BIAYA_TAMBAHAN ? (int) $split['tambahan_customer'] : 0);
}

/* ------------------------------------------------------------------
   Muat config/xendit.php dengan aman
   ------------------------------------------------------------------ */
$xenditLoadError = '';
try {
    $xenditFile = __DIR__ . '/config/xendit.php';
    if (!is_file($xenditFile)) {
        throw new RuntimeException('File config/xendit.php tidak ditemukan.');
    }
    require_once $xenditFile;

    foreach (['xenditReady', 'xenditConfig', 'xenditCreateInvoice'] as $fn) {
        if (!function_exists($fn)) {
            throw new RuntimeException('Fungsi ' . $fn . ' tidak ditemukan di config/xendit.php.');
        }
    }
} catch (Throwable $e) {
    $xenditLoadError = $debugDetail($e);
    error_log('pembayaran.php gagal memuat xendit.php: ' . $e->getMessage());
    if ($xenditLoadError === '') {
        $xenditLoadError = 'x';
    }
}

/**
 * Expire (nonaktifkan) invoice Xendit lama agar link-nya tidak bisa dibayar lagi.
 * Kegagalan hanya dicatat ke log dan tidak menghentikan pembayaran.
 */
function pembayaranExpireXenditInvoice(string $invoiceId): void
{
    $invoiceId = trim($invoiceId);
    if ($invoiceId === '') {
        return;
    }

    try {
        if (function_exists('xenditExpireInvoice')) {
            xenditExpireInvoice($invoiceId);
            return;
        }

        $cfg = function_exists('xenditConfig') ? (array) xenditConfig() : [];
        $key = '';
        foreach (['secret_key', 'api_key', 'secret', 'key'] as $k) {
            if (!empty($cfg[$k]) && is_string($cfg[$k])) {
                $key = $cfg[$k];
                break;
            }
        }

        if ($key === '' || !function_exists('curl_init')) {
            error_log('Expire invoice Xendit dilewati (API key/cURL tidak tersedia): ' . $invoiceId);
            return;
        }

        $ch = curl_init('https://api.xendit.co/invoices/' . rawurlencode($invoiceId) . '/expire!');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD        => $key . ':',
            CURLOPT_TIMEOUT        => 15,
        ]);
        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode < 200 || $httpCode >= 300) {
            error_log('Expire invoice Xendit gagal (' . $httpCode . ') ' . $invoiceId . ': ' . (string) $response);
        }
    } catch (Throwable $e) {
        error_log('Expire invoice Xendit error ' . $invoiceId . ': ' . $e->getMessage());
    }
}

/*
 * Customer yang sudah login, ATAU pelanggan baru yang masih dalam alur
 * berlangganan (biodata -> coverage -> paket -> verifikasi -> pembayaran).
 * Login dilakukan setelah pembayaran.
 */
if (!isFlowCustomer()) {
    redirect('login.php');
}

$cust = currentCustomer($conn);
if (!$cust) {
    redirect('login.php');
}
$customerId = (int) $cust['id'];
$tagihanId = filter_input(INPUT_GET, 'tagihan', FILTER_VALIDATE_INT);
$error = '';
$payment = null;
$tagihan = null;

/* ------------------------------------------------------------------
   Kolom tabel pembayaran (agar kolom yang kurang tidak membuat 500)
   ------------------------------------------------------------------ */
$pembayaranCols = [];
try {
    $res = $conn->query('SHOW COLUMNS FROM `pembayaran`');
    while ($r = $res->fetch_assoc()) {
        $pembayaranCols[] = (string) $r['Field'];
    }
    $res->free();
} catch (Throwable $e) {
    error_log('pembayaran.php gagal membaca kolom pembayaran: ' . $e->getMessage());
    $error = 'Data pembayaran belum dapat dibaca.' . $debugDetail($e);
}

/* ------------------------------------------------------------------
   Kolom tagihan yang menunjuk ke paket_wifi (jika ada).
   Harga paket diambil dari paket_wifi.harga. Jika tagihan tidak punya
   kolom penghubung, dipakai tagihan.jumlah (harga paket saat order).
   ------------------------------------------------------------------ */
$tagihanPaketCol = '';
try {
    $tagihanCols = [];
    $res = $conn->query('SHOW COLUMNS FROM `tagihan`');
    while ($r = $res->fetch_assoc()) {
        $tagihanCols[] = (string) $r['Field'];
    }
    $res->free();
    foreach (['id_paket', 'paket_id', 'id_paket_wifi', 'paket_wifi_id'] as $c) {
        if (in_array($c, $tagihanCols, true)) {
            $tagihanPaketCol = $c;
            break;
        }
    }
} catch (Throwable $e) {
    error_log('pembayaran.php gagal membaca kolom tagihan: ' . $e->getMessage());
}

$tagihanSelect = 'SELECT id, id_customer, nomor_tagihan, jumlah, status'
    . ($tagihanPaketCol !== '' ? ', `' . $tagihanPaketCol . '` AS paket_ref' : '')
    . ' FROM tagihan WHERE id = ? AND id_customer = ? LIMIT 1';

/** Info paket untuk tagihan: harga dari paket_wifi, cadangan tagihan.jumlah. */
function pembayaranPaketInfo(mysqli $conn, ?array $tagihan): array
{
    $info = [
        'harga'  => $tagihan ? (int) round((float) $tagihan['jumlah']) : 0,
        'nama'   => '',
        'speed'  => '',
        'sumber' => 'tagihan',
    ];

    $paketId = (int) ($tagihan['paket_ref'] ?? 0);
    if ($paketId <= 0) {
        return $info;
    }

    $stmt = $conn->prepare('SELECT nama_paket, speed_mbps, harga FROM paket_wifi WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $paketId);
    $stmt->execute();
    $paket = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($paket && (float) $paket['harga'] > 0) {
        $info['harga']  = (int) round((float) $paket['harga']);
        $info['nama']   = (string) $paket['nama_paket'];
        $info['speed']  = (string) $paket['speed_mbps'];
        $info['sumber'] = 'paket_wifi';
    }

    return $info;
}

$requiredCols = [
    'id_tagihan',
    'id_customer',
    'nomor_pembayaran',
    'jumlah',
    'metode_pembayaran',
    'status',
    'transaction_status',
    'payment_provider',
    'payment_gateway',
    'xendit_external_id',
    'xendit_invoice_id',
    'xendit_invoice_url',
];

/*
 * Kolom OPSIONAL untuk pembukuan:
 *   ALTER TABLE pembayaran
 *     ADD COLUMN harga_asli      DECIMAL(15,2) NULL DEFAULT NULL,
 *     ADD COLUMN markup          DECIMAL(15,2) NULL DEFAULT NULL,
 *     ADD COLUMN total_markup    DECIMAL(15,2) NULL DEFAULT NULL,
 *     ADD COLUMN bagian_customer DECIMAL(15,2) NULL DEFAULT NULL,
 *     ADD COLUMN bagian_internal DECIMAL(15,2) NULL DEFAULT NULL;
 *
 *   ALTER TABLE pembayaran
 *     ADD COLUMN biaya_layanan DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER jumlah;
 *
 * biaya_layanan = Biaya Admin + VAT.
 */
$hasFeeCol = in_array('biaya_layanan', $pembayaranCols, true);

$splitCols = ['harga_asli', 'markup', 'total_markup', 'bagian_customer', 'bagian_internal'];
$availableSplitCols = $pembayaranCols
    ? array_values(array_intersect($splitCols, $pembayaranCols))
    : [];

$missingCols = $pembayaranCols
    ? array_values(array_diff($requiredCols, $pembayaranCols))
    : [];

/*
 * Tagihan TIDAK boleh dibuat dari halaman ini. Link lama dengan ?paket=ID
 * dikembalikan ke awal alur (detail_paket.php).
 */
if (!$tagihanId && isset($_GET['paket'])) {
    $packageId = filter_input(INPUT_GET, 'paket', FILTER_VALIDATE_INT);
    redirect($packageId ? 'detail_paket.php?id=' . (int) $packageId : 'paket.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tagihanId) {
    if ($xenditLoadError !== '') {
        $error = 'Pembayaran online belum dapat dimuat. Silakan hubungi administrator.'
            . ($xenditLoadError !== 'x' ? $xenditLoadError : '');
    } elseif (!csrf_ok()) {
        $error = 'Sesi kedaluwarsa. Muat ulang halaman sebelum melanjutkan.';
    } else {
        $feeOption = pembayaranMetodeOption((string) ($_POST['metode'] ?? ''));

        if ($feeOption === null) {
            $error = 'Silakan pilih metode pembayaran terlebih dahulu.';
        } elseif (!xenditReady()) {
            error_log('Xendit payment unavailable: payment credentials, webhook token, HTTPS app URL, or cURL are missing.');
            $error = 'Pembayaran online belum dikonfigurasi. Silakan hubungi administrator.';
            if ($pembayaranDebug) {
                $error .= ' [DEBUG] xenditReady() bernilai false: cek API key, webhook token, app_url HTTPS, dan ekstensi cURL.';
            }
        } elseif ($missingCols) {
            error_log('Tabel pembayaran belum punya kolom: ' . implode(', ', $missingCols));
            $error = 'Invoice pembayaran belum berhasil dibuat. Silakan coba kembali.';
            if ($pembayaranDebug) {
                $error .= ' [DEBUG] Tabel pembayaran belum punya kolom: ' . implode(', ', $missingCols);
            }
        } else {
            $transactionOpen = false;
            $paymentId = 0;
            $invoicesToExpire = [];
            try {
                $conn->begin_transaction();
                $transactionOpen = true;

                // Kunci baris tagihan agar dua klik bersamaan tidak membuat invoice ganda.
                $stmt = $conn->prepare($tagihanSelect . ' FOR UPDATE');
                $stmt->bind_param('ii', $tagihanId, $customerId);
                $stmt->execute();
                $tagihan = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$tagihan) {
                    throw new RuntimeException('Tagihan tidak ditemukan.');
                }
                if (!in_array(strtolower((string) $tagihan['status']), ['unpaid', 'pending'], true)) {
                    throw new RuntimeException('Tagihan ini tidak lagi dapat dibayar.');
                }

                // Harga paket asli dari database (paket_wifi).
                $paketInfo = pembayaranPaketInfo($conn, $tagihan);
                $amount = (float) $paketInfo['harga'];
                if (
                    !is_finite($amount)
                    || $amount <= 0
                    || $amount > PHP_INT_MAX / 100
                    || $amount !== (float) round($amount)
                ) {
                    throw new RuntimeException('Nominal harga paket tidak valid.');
                }

                // Pembagian Customer/Internal tetap dihitung untuk pembukuan.
                $split = billingCharges($amount);
                $dasar = pembayaranDasarTagihan($split);

                // Biaya Admin + VAT dan total, dihitung ulang di server (bukan dari browser).
                $fee = pembayaranHitungFee((int) $split['harga_asli'], $feeOption);
                $total = $dasar + $fee;

                $externalId = 'YESNET-C' . $customerId . '-' . strtoupper(bin2hex(random_bytes(16)));
                $paymentNumber = 'PAY-' . strtoupper(bin2hex(random_bytes(8)));
                $method = 'Xendit ' . $feeOption['label'];
                $pending = 'PENDING';

                /*
                 * Cegah invoice ganda:
                 * - Invoice pending dengan metode & nominal SAMA dipakai lagi.
                 * - Invoice pending lain dibatalkan dan di-expire di Xendit.
                 */
                $stmt = $conn->prepare(
                    "SELECT id, xendit_invoice_id, xendit_invoice_url, metode_pembayaran, jumlah
                     FROM pembayaran
                     WHERE id_tagihan = ? AND payment_provider = 'xendit'
                       AND status = 'pending'
                     ORDER BY id DESC
                     FOR UPDATE"
                );
                $stmt->bind_param('i', $tagihanId);
                $stmt->execute();
                $pendingRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmt->close();

                foreach ($pendingRows as $row) {
                    $sameInvoice = (string) ($row['metode_pembayaran'] ?? '') === $method
                        && (int) round((float) ($row['jumlah'] ?? 0)) === $total
                        && !empty($row['xendit_invoice_url']);

                    if ($sameInvoice) {
                        $conn->commit();
                        $transactionOpen = false;
                        redirect((string) $row['xendit_invoice_url']);
                    }
                }

                if ($pendingRows) {
                    $stmt = $conn->prepare(
                        "UPDATE pembayaran
                         SET status = 'cancelled', transaction_status = 'REPLACED'
                         WHERE id_tagihan = ? AND payment_provider = 'xendit'
                           AND status = 'pending'"
                    );
                    $stmt->bind_param('i', $tagihanId);
                    $stmt->execute();
                    $stmt->close();

                    foreach ($pendingRows as $row) {
                        $invoicesToExpire[] = (string) ($row['xendit_invoice_id'] ?? '');
                    }
                }

                // jumlah = total yang ditagihkan; biaya_layanan = Biaya Admin + VAT
                $totalDb = (float) $total;
                $feeDb = (float) $fee;
                if ($hasFeeCol) {
                    $stmt = $conn->prepare(
                        "INSERT INTO pembayaran
                            (id_tagihan, id_customer, nomor_pembayaran, jumlah, biaya_layanan,
                             metode_pembayaran, status, transaction_status,
                             payment_provider, payment_gateway, xendit_external_id)
                         VALUES (?, ?, ?, ?, ?, ?, 'pending', ?, 'xendit', 'xendit', ?)"
                    );
                    $stmt->bind_param(
                        'iisddsss',
                        $tagihanId,
                        $customerId,
                        $paymentNumber,
                        $totalDb,
                        $feeDb,
                        $method,
                        $pending,
                        $externalId
                    );
                } else {
                    $stmt = $conn->prepare(
                        "INSERT INTO pembayaran
                            (id_tagihan, id_customer, nomor_pembayaran, jumlah,
                             metode_pembayaran, status, transaction_status,
                             payment_provider, payment_gateway, xendit_external_id)
                         VALUES (?, ?, ?, ?, ?, 'pending', ?, 'xendit', 'xendit', ?)"
                    );
                    $stmt->bind_param(
                        'iisdsss',
                        $tagihanId,
                        $customerId,
                        $paymentNumber,
                        $totalDb,
                        $method,
                        $pending,
                        $externalId
                    );
                }
                $stmt->execute();
                $paymentId = (int) $conn->insert_id;
                $stmt->close();

                // Simpan pembagian Customer/Internal untuk pembukuan (jika kolomnya ada).
                if ($availableSplitCols) {
                    $splitValues = [
                        'harga_asli'      => (float) $split['harga_asli'],
                        'markup'          => (float) $split['tambahan'],
                        'total_markup'    => (float) $split['total_biaya'],
                        'bagian_customer' => (float) $split['tambahan_customer'],
                        'bagian_internal' => (float) $split['tambahan_internal'],
                    ];

                    $setParts = [];
                    $setValues = [];
                    foreach ($availableSplitCols as $col) {
                        $setParts[] = '`' . $col . '` = ?';
                        $setValues[] = $splitValues[$col];
                    }
                    $setValues[] = $paymentId;

                    $stmt = $conn->prepare(
                        'UPDATE pembayaran SET ' . implode(', ', $setParts) . ' WHERE id = ? LIMIT 1'
                    );
                    $stmt->bind_param(str_repeat('d', count($availableSplitCols)) . 'i', ...$setValues);
                    $stmt->execute();
                    $stmt->close();
                }

                $itemName = 'Paket internet'
                    . ($paketInfo['nama'] !== '' ? ' ' . $paketInfo['nama'] : '')
                    . ' - tagihan ' . (string) $tagihan['nomor_tagihan'];

                $baseUrl = xenditConfig()['app_url'];
                $invoicePayload = [
                    'external_id' => $externalId,
                    'amount' => $total,   // sama persis dengan Total Pembayaran di halaman
                    'currency' => 'IDR',
                    'description' => 'Pembayaran tagihan ' . (string) $tagihan['nomor_tagihan'],
                    'invoice_duration' => 259200,
                    // Invoice dikunci ke metode yang dipilih agar biaya sesuai.
                    'payment_methods' => $feeOption['channels'],
                    'success_redirect_url' => $baseUrl . '/hasil_pembayaran.php?id=' . $paymentId,
                    'failure_redirect_url' => $baseUrl . '/hasil_pembayaran.php?id=' . $paymentId,
                    'items' => [[
                        'name' => $itemName,
                        'quantity' => 1,
                        'price' => (int) $split['harga_asli'],
                    ]],
                ];
                if (PEMBAYARAN_TAGIH_BIAYA_TAMBAHAN && (int) $split['tambahan_customer'] > 0) {
                    $invoicePayload['items'][] = [
                        'name' => 'Biaya tambahan',
                        'quantity' => 1,
                        'price' => (int) $split['tambahan_customer'],
                    ];
                }
                if ($fee > 0) {
                    $invoicePayload['fees'] = [[
                        'type' => 'Biaya Admin + VAT',
                        'value' => $fee,
                    ]];
                }
                $payerEmail = filter_var((string) ($cust['email'] ?? ''), FILTER_VALIDATE_EMAIL);
                if (is_string($payerEmail)) {
                    $invoicePayload['payer_email'] = $payerEmail;
                }
                $invoice = xenditCreateInvoice($invoicePayload);

                $invoiceId = trim((string) ($invoice['id'] ?? ''));
                $invoiceUrl = trim((string) ($invoice['invoice_url'] ?? ''));
                if (
                    $invoiceId === ''
                    || (string) ($invoice['external_id'] ?? '') !== $externalId
                    || filter_var($invoiceUrl, FILTER_VALIDATE_URL) === false
                    || strtolower((string) parse_url($invoiceUrl, PHP_URL_SCHEME)) !== 'https'
                ) {
                    throw new RuntimeException('Respons invoice Xendit tidak lengkap atau tidak valid.');
                }
                if (isset($invoice['amount']) && (int) round((float) $invoice['amount']) !== $total) {
                    throw new RuntimeException('Nominal invoice Xendit tidak sama dengan total pembayaran.');
                }

                $stmt = $conn->prepare(
                    "UPDATE pembayaran
                     SET xendit_invoice_id = ?, xendit_invoice_url = ?,
                         transaction_status = 'PENDING'
                     WHERE id = ? AND xendit_external_id = ?
                     LIMIT 1"
                );
                $stmt->bind_param('ssis', $invoiceId, $invoiceUrl, $paymentId, $externalId);
                $stmt->execute();
                $stmt->close();

                $conn->commit();
                $transactionOpen = false;

                foreach ($invoicesToExpire as $oldInvoiceId) {
                    pembayaranExpireXenditInvoice($oldInvoiceId);
                }

                redirect($invoiceUrl);
            } catch (Throwable $e) {
                if ($transactionOpen) {
                    try {
                        if ($paymentId > 0) {
                            $stmt = $conn->prepare(
                                "UPDATE pembayaran
                                 SET status = 'failed', transaction_status = 'INVOICE_ERROR'
                                 WHERE id = ? AND status = 'pending'
                                 LIMIT 1"
                            );
                            $stmt->bind_param('i', $paymentId);
                            $stmt->execute();
                            $stmt->close();
                            $conn->commit();

                            foreach ($invoicesToExpire as $oldInvoiceId) {
                                pembayaranExpireXenditInvoice($oldInvoiceId);
                            }
                        } else {
                            $conn->rollback();
                        }
                    } catch (Throwable $persistError) {
                        $conn->rollback();
                        error_log('Gagal menyimpan status pembuatan invoice: ' . $persistError->getMessage());
                    }
                }
                error_log('Gagal membuat invoice Xendit: ' . $e->getMessage());
                $error = 'Invoice pembayaran belum berhasil dibuat. Silakan coba kembali.'
                    . $debugDetail($e);
            }
        }
    }
}

/* ------------------------------------------------------------------
   Muat data tagihan, paket, dan pembayaran terakhir
   ------------------------------------------------------------------ */
$paketInfo = ['harga' => 0, 'nama' => '', 'speed' => '', 'sumber' => 'tagihan'];
try {
    if ($tagihanId && !$tagihan) {
        $stmt = $conn->prepare($tagihanSelect);
        $stmt->bind_param('ii', $tagihanId, $customerId);
        $stmt->execute();
        $tagihan = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
    if ($tagihan) {
        $paketInfo = pembayaranPaketInfo($conn, $tagihan);
    }
} catch (Throwable $e) {
    error_log('pembayaran.php gagal membaca tagihan/paket: ' . $e->getMessage());
    $error = 'Data tagihan belum dapat dibaca.' . $debugDetail($e);
    if ($tagihan) {
        $paketInfo['harga'] = (int) round((float) $tagihan['jumlah']);
    }
}

if (!$tagihan && $error === '') {
    redirect('paket.php?mode=direct');
}

if ($tagihan) {
    try {
        $want = ['id', 'status', 'payment_provider', 'xendit_invoice_url', 'jumlah', 'metode_pembayaran'];
        $have = $pembayaranCols
            ? array_values(array_intersect($want, $pembayaranCols))
            : ['id', 'status'];

        $stmt = $conn->prepare(
            'SELECT `' . implode('`, `', $have) . '`
             FROM pembayaran
             WHERE id_tagihan = ? AND id_customer = ?
             ORDER BY id DESC
             LIMIT 1'
        );
        $stmt->bind_param('ii', $tagihanId, $customerId);
        $stmt->execute();
        $payment = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (Throwable $e) {
        $payment = null;
        error_log('pembayaran.php gagal membaca pembayaran: ' . $e->getMessage());
        if ($error === '') {
            $error = 'Data pembayaran belum dapat dibaca.' . $debugDetail($e);
        }
    }

    if (strtolower((string) $tagihan['status']) === 'paid' && $payment) {
        redirect('hasil_pembayaran.php?id=' . (int) $payment['id']);
    }
}

/* ------------------------------------------------------------------
   Data tampilan
   ------------------------------------------------------------------ */
$splitTampil = billingCharges((int) $paketInfo['harga']);
$hargaPaketTampil = (int) $splitTampil['harga_asli'];
$dasarTampil = pembayaranDasarTagihan($splitTampil);

$metodeGroups = [];
$feeOptions = [];
if ($xenditLoadError === '') {
    $metodeGroups = pembayaranMetodeGroups();
    $feeOptions = pembayaranMetodeOptions();
} elseif ($error === '') {
    $error = 'Pembayaran online belum dapat dimuat. Silakan hubungi administrator.'
        . ($xenditLoadError !== 'x' ? $xenditLoadError : '');
}

/*
 * Invoice pending terakhir dianggap masih berlaku hanya jika metodenya ada di
 * daftar dan nominalnya sama dengan aturan sekarang. Invoice lama (rumus lama)
 * tidak dipakai lagi; saat Customer menekan Bayar, invoice baru dibuat dan
 * invoice lama di-expire.
 */
$pendingMethodKey = '';
$pendingMethodLabel = '';
$pendingUrl = '';
if (
    $payment
    && ($payment['payment_provider'] ?? '') === 'xendit'
    && strtolower((string) ($payment['status'] ?? '')) === 'pending'
    && !empty($payment['xendit_invoice_url'])
) {
    foreach ($feeOptions as $optKey => $opt) {
        if ('Xendit ' . $opt['label'] === (string) ($payment['metode_pembayaran'] ?? '')) {
            $expected = $dasarTampil + pembayaranHitungFee($hargaPaketTampil, $opt);
            if (!isset($payment['jumlah']) || (int) round((float) $payment['jumlah']) === $expected) {
                $pendingMethodKey = (string) $optKey;
                $pendingMethodLabel = (string) $opt['label'];
                $pendingUrl = (string) $payment['xendit_invoice_url'];
            }
            break;
        }
    }
}

// Metode terpilih: kiriman form (setelah error) > invoice pending > metode pertama.
$selectedMethod = (string) ($_POST['metode'] ?? $pendingMethodKey);
if (!isset($feeOptions[$selectedMethod])) {
    $optionKeys = array_keys($feeOptions);
    $selectedMethod = $optionKeys ? (string) $optionKeys[0] : '';
}

$feeTampil = $selectedMethod !== '' ? pembayaranHitungFee($hargaPaketTampil, $feeOptions[$selectedMethod]) : 0;
$totalTampil = $dasarTampil + $feeTampil;

$pageTitle = 'Pembayaran';
$step = 3;
$narrow = true;
require __DIR__ . '/inc/header.php';
?>
<style>
    .pay-field { margin: 16px 0 6px; }
    .pay-field label { display: block; font-weight: 600; margin-bottom: 8px; }
    .pay-select {
        width: 100%;
        padding: 12px 40px 12px 14px;
        font: inherit;
        font-size: 15px;
        color: #1e293b;
        background: #fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath d='M1 1l5 5 5-5' stroke='%2394a3b8' stroke-width='2' fill='none' stroke-linecap='round'/%3E%3C/svg%3E") no-repeat right 14px center;
        border: 1px solid #d6dde8;
        border-radius: 10px;
        appearance: none;
        -webkit-appearance: none;
        cursor: pointer;
        box-sizing: border-box;
    }
    .pay-select:focus { outline: none; border-color: #1a73e8; box-shadow: 0 0 0 3px rgba(26, 115, 232, .15); }
    .pay-total { font-size: 17px; }
    .pay-total b { color: #1a73e8; }
    .pay-note { font-size: 13px; margin: 10px 0 16px; }
</style>

<div class="page-head enter">
    <h1>Pembayaran</h1>
    <p>Pilih metode pembayaran, lalu bayar tagihan secara aman melalui halaman pembayaran Xendit.</p>
</div>
<div class="card enter">
    <?php if ($error !== ''): ?>
        <div class="alert err" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if ($tagihan): ?>
        <div class="sum"><span>No. tagihan</span><b><?= e($tagihan['nomor_tagihan']) ?></b></div>
        <?php if ($paketInfo['nama'] !== ''): ?>
            <div class="sum"><span>Paket</span><b><?= e($paketInfo['nama']) ?><?= $paketInfo['speed'] !== '' ? ' (' . e($paketInfo['speed']) . ' Mbps)' : '' ?></b></div>
        <?php endif; ?>

        <?php if (strtolower((string) $tagihan['status']) !== 'paid' && $feeOptions): ?>
            <form method="post" action="pembayaran.php?tagihan=<?= (int) $tagihanId ?>" id="pay-form">
                <?= csrf_field() ?>

                <div class="pay-field">
                    <label for="metode">Metode Pembayaran</label>
                    <select name="metode" id="metode" class="pay-select" required>
                        <?php foreach ($metodeGroups as $group): ?>
                            <optgroup label="<?= e($group['label']) ?>">
                                <?php foreach ($group['items'] as $key => $opt): ?>
                                    <option value="<?= e($key) ?>"
                                            data-fee="<?= pembayaranHitungFee($hargaPaketTampil, $opt) ?>"
                                            <?= (string) $key === $selectedMethod ? 'selected' : '' ?>>
                                        <?= e($opt['label']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="sum"><span>Harga Paket Internet</span><b><?= rupiah($dasarTampil) ?></b></div>
                <div class="sum"><span>Biaya Admin + VAT</span><b id="fee-view"><?= rupiah($feeTampil) ?></b></div>
                <div class="sum pay-total"><span><b style="color:inherit">Total Pembayaran</b></span><b id="total-view"><?= rupiah($totalTampil) ?></b></div>

                <?php if ($pendingUrl !== ''): ?>
                    <p class="muted pay-note">Anda memiliki invoice <?= e($pendingMethodLabel) ?> yang belum dibayar. Jika memilih metode lain, invoice tersebut otomatis dibatalkan dan diganti.</p>
                <?php else: ?>
                    <p class="muted pay-note">Anda akan diarahkan ke halaman pembayaran Xendit.</p>
                <?php endif; ?>

                <button class="btn btn-primary btn-block" type="submit" id="pay-submit">Bayar Sekarang</button>
            </form>
            <script>
            (function () {
                var dasar = <?= (int) $dasarTampil ?>;
                var select = document.getElementById('metode');
                var form = document.getElementById('pay-form');
                var btn = document.getElementById('pay-submit');
                var fmt = function (n) { return 'Rp ' + n.toLocaleString('id-ID'); };

                function update() {
                    var opt = select.options[select.selectedIndex];
                    var fee = opt ? parseInt(opt.getAttribute('data-fee'), 10) || 0 : 0;
                    document.getElementById('fee-view').textContent = fmt(fee);
                    document.getElementById('total-view').textContent = fmt(dasar + fee);
                }

                select.addEventListener('change', update);
                // Cegah klik ganda yang bisa membuat dua invoice.
                form.addEventListener('submit', function () {
                    btn.disabled = true;
                    btn.textContent = 'Memproses...';
                });
                update();
            })();
            </script>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/inc/footer.php'; ?>