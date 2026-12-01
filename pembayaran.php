<?php
/*
 * MODE DEBUG
 * true  = error PHP dan detail error asli ditampilkan di halaman.
 * false = pelanggan hanya melihat pesan umum (WAJIB false di server produksi).
 * Isi error lengkap selalu dicatat ke log error PHP, apa pun nilainya.
 * Set false setelah pembayaran berhasil diuji.
 */
$pembayaranDebug = true;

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

/*
 * Perhitungan billing:
 *   - Harga paket 100% dibayar Customer.
 *   - Biaya tambahan (PPN & lainnya) dibagi 50% Customer / 50% Internal.
 *   - Biaya layanan pembayaran = HARGA PAKET (paket_wifi.harga) x persen metode.
 * Jika config/billing_split.php ada di server, file itu yang dipakai.
 * Jika tidak ada, rumus cadangan di bawah ini yang dipakai (hasilnya sama).
 */
$billingSplitFile = __DIR__ . '/config/billing_split.php';
if (is_file($billingSplitFile)) {
    require_once $billingSplitFile;
}

if (!defined('BILLING_EXTRA_CHARGES')) {
    /*
     * Daftar biaya tambahan: label => persen dari harga paket.
     * Total contoh di ketentuan = 20%. Jika ingin dirinci, misalnya:
     *   'PPN 11%'              => 11,
     *   'Biaya tambahan lain'  => 9,
     */
    define('BILLING_EXTRA_CHARGES', [
        'Biaya tambahan (PPN & lainnya)' => 20,
    ]);
}

if (!defined('BILLING_EXTRA_CUSTOMER_SHARE_PERCENT')) {
    define('BILLING_EXTRA_CUSTOMER_SHARE_PERCENT', 50);
}

if (!function_exists('billingCharges')) {
    /**
     * Hitung rincian billing dari harga paket asli.
     */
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

if (!function_exists('billingPercentLabel')) {
    /** Format persen: 20 -> "20", 1.5 -> "1,5", 2.055 -> "2,055". */
    function billingPercentLabel($persen): string
    {
        $persen = (float) $persen;

        return rtrim(rtrim(number_format($persen, 3, ',', ''), '0'), ',');
    }
}

/* ==================================================================
   DAFTAR METODE PEMBAYARAN & PERSEN BIAYA LAYANAN
   ------------------------------------------------------------------
   Biaya layanan = harga paket (paket_wifi.harga) x persen, dibulatkan ke atas.
   'channels' = kode metode di Xendit Invoice API. Kode harus sama dengan
   yang aktif di Dashboard Xendit Anda. Metode yang BELUM diaktifkan di
   Xendit sebaiknya dihapus / diberi komentar agar invoice tidak gagal.
   ================================================================== */
function pembayaranMetodeGroups(): array
{
    return [
        'ewallet' => [
            'label' => 'E-Wallet',
            'items' => [
                'shopeepay' => ['label' => 'ShopeePay', 'persen' => 3.35, 'channels' => ['SHOPEEPAY']],
                'dana'      => ['label' => 'DANA',      'persen' => 3.02, 'channels' => ['DANA']],
                'ovo'       => ['label' => 'OVO',       'persen' => 4.38, 'channels' => ['OVO']],
                'linkaja'   => ['label' => 'LinkAja',   'persen' => 4.38, 'channels' => ['LINKAJA']],
                'gopay'     => ['label' => 'GoPay',     'persen' => 4.38, 'channels' => ['GOPAY']],
            ],
        ],
        'va' => [
            'label' => 'Virtual Account',
            'items' => [
                'va_mandiri'  => ['label' => 'VA Mandiri',           'persen' => 1.97, 'channels' => ['MANDIRI']],
                'va_bri'      => ['label' => 'VA BRI',               'persen' => 3.36, 'channels' => ['BRI']],
                'va_bca'      => ['label' => 'VA BCA',               'persen' => 3.60, 'channels' => ['BCA']],
                'va_bjb'      => ['label' => 'VA BJB',               'persen' => 4.38, 'channels' => ['BJB']],
                'va_bnc'      => ['label' => 'VA BNC',               'persen' => 4.38, 'channels' => ['BNC']],
                'va_bni'      => ['label' => 'VA BNI',               'persen' => 4.38, 'channels' => ['BNI']],
                'va_bsi'      => ['label' => 'VA BSI',               'persen' => 4.38, 'channels' => ['BSI']],
                'va_cimb'     => ['label' => 'VA CIMB Niaga',        'persen' => 4.38, 'channels' => ['CIMB']],
                'va_hana'     => ['label' => 'VA Hana Bank',         'persen' => 4.38, 'channels' => ['HANA']],
                'va_muamalat' => ['label' => 'VA Muamalat',          'persen' => 4.38, 'channels' => ['MUAMALAT']],
                'va_permata'  => ['label' => 'VA Permata',           'persen' => 4.38, 'channels' => ['PERMATA']],
                'va_sampoerna'=> ['label' => 'VA Sahabat Sampoerna', 'persen' => 4.38, 'channels' => ['SAHABAT_SAMPOERNA']],
            ],
        ],
        'qr' => [
            'label' => 'Pembayaran QR',
            'items' => [
                'qris' => ['label' => 'QRIS', 'persen' => 2.055, 'channels' => ['QRIS']],
            ],
        ],
        'retail' => [
            'label' => 'Outlet Ritel',
            'items' => [
                'alfamart' => ['label' => 'Alfamart', 'persen' => 2.28, 'channels' => ['ALFAMART']],
            ],
        ],
        'card' => [
            'label' => 'Credit Card',
            'items' => [
                'credit_card' => ['label' => 'Kartu Kredit / Debit', 'persen' => 4.38, 'channels' => ['CREDIT_CARD']],
            ],
        ],
        'paylater' => [
            'label' => 'Paylater',
            'items' => [
                'kredivo' => ['label' => 'Kredivo', 'persen' => 4.38, 'channels' => ['KREDIVO']],
                'akulaku' => ['label' => 'Akulaku', 'persen' => 4.38, 'channels' => ['AKULAKU']],
                'atome'   => ['label' => 'Atome',   'persen' => 4.38, 'channels' => ['ATOME']],
            ],
        ],
    ];
}

/** Semua metode dalam satu daftar: key => opsi (+ 'group'). */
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
 * Biaya layanan = harga paket x persen, dibulatkan ke atas ke rupiah penuh.
 * round(..., 4) dulu agar galat float (mis. 3350.0000001) tidak ikut dibulatkan ke atas.
 */
function pembayaranHitungFee(int $hargaPaket, array $opt): int
{
    $persen = (float) ($opt['persen'] ?? 0);
    if ($hargaPaket <= 0 || $persen <= 0) {
        return 0;
    }
    return (int) ceil(round($hargaPaket * $persen / 100, 4));
}

/* ------------------------------------------------------------------
   Muat config/xendit.php dengan aman
   (biaya layanan sekarang dihitung di file ini, bukan di xendit.php)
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

if (!isCustomer()) {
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
   Dipakai untuk mengambil harga langsung dari tabel paket_wifi.
   Jika tidak ada, harga paket diambil dari tagihan.jumlah.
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

/**
 * Info paket untuk tagihan: harga dari paket_wifi jika tagihan terhubung ke paket,
 * jika tidak, pakai tagihan.jumlah.
 */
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
 * Kolom OPSIONAL untuk rincian billing (lihat SQL):
 *   ALTER TABLE pembayaran
 *     ADD COLUMN harga_asli      DECIMAL(15,2) NULL DEFAULT NULL,
 *     ADD COLUMN markup          DECIMAL(15,2) NULL DEFAULT NULL,
 *     ADD COLUMN total_markup    DECIMAL(15,2) NULL DEFAULT NULL,
 *     ADD COLUMN bagian_customer DECIMAL(15,2) NULL DEFAULT NULL,
 *     ADD COLUMN bagian_internal DECIMAL(15,2) NULL DEFAULT NULL;
 *
 * Kolom biaya_layanan juga OPSIONAL:
 *   ALTER TABLE pembayaran
 *     ADD COLUMN biaya_layanan DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER jumlah;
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
        $feeOptionKey = (string) ($_POST['metode'] ?? '');
        $feeOption = pembayaranMetodeOption($feeOptionKey);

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

                // Harga paket dari tabel paket_wifi (atau tagihan.jumlah jika tidak terhubung).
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

                // Harga paket 100% Customer + 50% biaya tambahan.
                $split = billingCharges($amount);
                $customerAmount = (int) $split['subtotal_customer'];
                if ($customerAmount <= 0) {
                    throw new RuntimeException('Nominal subtotal customer tidak valid.');
                }

                // Biaya layanan = harga paket x persen metode yang dipilih.
                $fee = pembayaranHitungFee((int) $split['harga_asli'], $feeOption);
                $total = $customerAmount + $fee;

                $externalId = 'YESNET-C' . $customerId . '-' . strtoupper(bin2hex(random_bytes(16)));
                $paymentNumber = 'PAY-' . strtoupper(bin2hex(random_bytes(8)));
                $method = 'Xendit ' . $feeOption['label'];
                $pending = 'PENDING';

                /*
                 * Invoice pending lama dipakai lagi HANYA jika metode dan nominalnya
                 * sama. Jika berbeda, invoice lama dibatalkan & di-expire di Xendit.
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
                        && (int) round((float) ($row['jumlah'] ?? 0)) === (int) round($total)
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

                // jumlah = subtotal customer + biaya layanan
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
                        $total,
                        $fee,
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
                        $total,
                        $method,
                        $pending,
                        $externalId
                    );
                }
                $stmt->execute();
                $paymentId = (int) $conn->insert_id;
                $stmt->close();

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
                    'amount' => (int) round($total),
                    'currency' => 'IDR',
                    'description' => 'Pembayaran tagihan ' . (string) $tagihan['nomor_tagihan'],
                    'invoice_duration' => 259200,
                    // Kunci invoice ke metode yang dipilih agar fee sesuai.
                    'payment_methods' => $feeOption['channels'],
                    'success_redirect_url' => $baseUrl . '/hasil_pembayaran.php?id=' . $paymentId,
                    'failure_redirect_url' => $baseUrl . '/hasil_pembayaran.php?id=' . $paymentId,
                    'items' => [[
                        'name' => $itemName,
                        'quantity' => 1,
                        'price' => (int) $split['harga_asli'],
                    ]],
                ];
                if ((int) $split['tambahan_customer'] > 0) {
                    $invoicePayload['items'][] = [
                        'name' => 'Biaya tambahan (PPN & lainnya) - bagian Customer '
                            . (int) $split['customer_persen'] . '%',
                        'quantity' => 1,
                        'price' => (int) $split['tambahan_customer'],
                    ];
                }
                if ($fee > 0) {
                    $invoicePayload['fees'] = [[
                        'type' => 'Biaya Layanan ' . $feeOption['label']
                            . ' (' . billingPercentLabel($feeOption['persen']) . '%)',
                        'value' => (int) $fee,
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
        $want = ['id', 'status', 'payment_provider', 'xendit_invoice_url', 'jumlah', 'biaya_layanan', 'metode_pembayaran'];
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

$hasPendingInvoice = $payment
    && ($payment['payment_provider'] ?? '') === 'xendit'
    && strtolower((string) ($payment['status'] ?? '')) === 'pending'
    && !empty($payment['xendit_invoice_url']);

// Rincian yang ditampilkan ke pelanggan.
$hargaPaketTampil = (int) $paketInfo['harga'];
$splitTampil = billingCharges($hargaPaketTampil);
$customerTampil = (int) $splitTampil['subtotal_customer'];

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
 * Cocokkan invoice pending dengan aturan biaya sekarang. Jika nominalnya tidak
 * sesuai (mis. dibuat dengan persen lama), invoice dianggap tidak berlaku.
 */
$pendingMethodKey = '';
$pendingMethodLabel = '';
$pendingStale = false;

if ($hasPendingInvoice) {
    $pendingMethodLabel = (string) ($payment['metode_pembayaran'] ?? '');
    $expectedTotal = null;

    foreach ($feeOptions as $optKey => $opt) {
        if ('Xendit ' . (string) $opt['label'] === $pendingMethodLabel) {
            $pendingMethodKey = (string) $optKey;
            $expectedTotal = $customerTampil + pembayaranHitungFee((int) $splitTampil['harga_asli'], $opt);
            break;
        }
    }

    if (
        $expectedTotal === null
        || (isset($payment['jumlah']) && (int) round((float) $payment['jumlah']) !== $expectedTotal)
    ) {
        // Metode lama sudah tidak ada di daftar, atau nominal tidak sesuai aturan baru.
        $pendingStale = true;
        $hasPendingInvoice = false;
        $pendingMethodKey = '';
    }
}

if ($hasPendingInvoice) {
    if (isset($payment['biaya_layanan'])) {
        $feeTampil = (float) $payment['biaya_layanan'];
        $totalTampil = (float) ($payment['jumlah'] ?? ($customerTampil + $feeTampil));
    } else {
        $totalTampil = (float) ($payment['jumlah'] ?? $customerTampil);
        $feeTampil = max(0.0, $totalTampil - $customerTampil);
    }
} else {
    $feeTampil = 0.0;
    $totalTampil = (float) $customerTampil;
}

// Pertahankan pilihan metode jika halaman dimuat ulang setelah error.
$selectedMethod = (string) ($_POST['metode'] ?? $pendingMethodKey);
if (!isset($feeOptions[$selectedMethod])) {
    $selectedMethod = '';
}
$selectedGroup = $selectedMethod !== '' ? (string) $feeOptions[$selectedMethod]['group'] : '';

$pageTitle = 'Pembayaran';
$step = 3;
$narrow = true;
require __DIR__ . '/inc/header.php';
?>
<style>
    .pay-methods { margin: 6px 0 4px; }
    .pay-group {
        border: 1px solid #e3e8f0;
        border-radius: 10px;
        background: #fff;
        margin-bottom: 10px;
        box-shadow: 0 1px 3px rgba(15, 23, 42, .06);
        overflow: hidden;
    }
    .pay-group > summary {
        list-style: none;
        cursor: pointer;
        padding: 14px 16px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        color: #1a73e8;
        font-weight: 600;
        user-select: none;
    }
    .pay-group > summary::-webkit-details-marker { display: none; }
    .pay-group > summary .pg-meta { color: #64748b; font-weight: 400; font-size: 12px; margin-left: auto; }
    .pay-group > summary .pg-chev {
        width: 9px; height: 9px; flex: none;
        border-right: 2px solid #94a3b8; border-bottom: 2px solid #94a3b8;
        transform: rotate(45deg); transition: transform .2s; margin-top: -4px;
    }
    .pay-group[open] > summary .pg-chev { transform: rotate(-135deg); margin-top: 4px; }
    .pay-group[open] > summary { border-bottom: 1px solid #eef1f6; }
    .pay-opt {
        display: flex; align-items: center; gap: 10px;
        padding: 12px 16px; cursor: pointer;
        border-bottom: 1px dashed #eef1f6;
    }
    .pay-opt:last-child { border-bottom: 0; }
    .pay-opt:hover { background: #f7faff; }
    .pay-opt:has(input:checked) { background: #eef5ff; }
    .pay-opt input { margin: 0; flex: none; }
    .pay-opt .po-name { flex: 1; font-weight: 600; color: #1e293b; }
    .pay-opt .po-pct { display: block; font-size: 12px; font-weight: 400; color: #64748b; }
    .pay-opt .po-fee { font-weight: 700; color: #1e293b; white-space: nowrap; }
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

        <p style="margin:14px 0 4px"><b>Rincian biaya</b></p>
        <div class="sum"><span>Harga paket (100% Customer)</span><b><?= rupiah($splitTampil['harga_asli']) ?></b></div>
        <?php foreach ($splitTampil['komponen'] as $komp): ?>
            <div class="sum"><span><?= e($komp['label']) ?> <?= e(billingPercentLabel($komp['persen'])) ?>%</span><b><?= rupiah($komp['nominal']) ?></b></div>
        <?php endforeach; ?>
        <?php if (count($splitTampil['komponen']) > 1): ?>
            <div class="sum"><span>Total biaya tambahan</span><b><?= rupiah($splitTampil['tambahan']) ?></b></div>
        <?php endif; ?>
        <div class="sum"><span>Biaya tambahan ditanggung Customer (<?= (int) $splitTampil['customer_persen'] ?>%)</span><b><?= rupiah($splitTampil['tambahan_customer']) ?></b></div>
        <div class="sum"><span>Biaya tambahan ditanggung Internal (<?= (int) $splitTampil['internal_persen'] ?>%)</span><b><?= rupiah($splitTampil['tambahan_internal']) ?></b></div>
        <div class="sum"><span><b>Subtotal Customer</b></span><b><?= rupiah($splitTampil['subtotal_customer']) ?></b></div>
        <p class="muted" style="font-size:13px;margin:6px 0 10px">Harga paket dibayar penuh oleh Customer. Biaya tambahan dibagi <?= (int) $splitTampil['customer_persen'] ?>:<?= (int) $splitTampil['internal_persen'] ?>; bagian Internal tidak ditagihkan kepada Anda.</p>

        <?php if ($hasPendingInvoice): ?>
            <?php if ($feeTampil > 0): ?>
                <div class="sum"><span>Biaya layanan pembayaran</span><b><?= rupiah($feeTampil) ?></b></div>
            <?php endif; ?>
            <div class="sum"><span>Total pembayaran</span><b><?= rupiah($totalTampil) ?></b></div>
            <?php if ($pendingMethodLabel !== ''): ?>
                <div class="sum"><span>Metode pembayaran</span><b><?= e(preg_replace('/^Xendit\s+/', '', $pendingMethodLabel)) ?></b></div>
            <?php endif; ?>
            <div class="actions">
                <a class="btn btn-primary" href="<?= e($payment['xendit_invoice_url']) ?>">Lanjutkan pembayaran di Xendit</a>
            </div>
        <?php endif; ?>

        <?php if ($pendingStale): ?>
            <div class="alert err" role="alert">Invoice sebelumnya sudah tidak sesuai dengan rincian biaya terbaru. Silakan pilih metode pembayaran dan buat invoice baru.</div>
        <?php endif; ?>

        <?php if (strtolower((string) $tagihan['status']) !== 'paid' && $metodeGroups): ?>
            <form method="post" action="pembayaran.php?tagihan=<?= (int) $tagihanId ?>" id="pay-form">
                <?= csrf_field() ?>
                <p style="margin:<?= $hasPendingInvoice ? '22px' : '14px' ?> 0 8px"><b><?= $hasPendingInvoice ? 'Ingin ganti metode pembayaran?' : 'Metode Pembayaran' ?></b></p>

                <div class="pay-methods">
                    <?php $firstRadio = true; ?>
                    <?php foreach ($metodeGroups as $groupKey => $group):
                        $persenList = array_map(static fn ($o) => (float) $o['persen'], $group['items']);
                        $minP = min($persenList);
                        $maxP = max($persenList);
                        $meta = $minP === $maxP
                            ? billingPercentLabel($minP) . '%'
                            : billingPercentLabel($minP) . '% – ' . billingPercentLabel($maxP) . '%';
                        ?>
                        <details class="pay-group" data-group="<?= e($groupKey) ?>" <?= $groupKey === $selectedGroup ? 'open' : '' ?>>
                            <summary>
                                <span><?= e($group['label']) ?></span>
                                <span class="pg-meta"><?= e($meta) ?></span>
                                <span class="pg-chev" aria-hidden="true"></span>
                            </summary>
                            <?php foreach ($group['items'] as $key => $opt):
                                $optFee = pembayaranHitungFee((int) $splitTampil['harga_asli'], $opt); ?>
                                <label class="pay-opt">
                                    <input type="radio" name="metode" value="<?= e($key) ?>"
                                           data-fee="<?= (int) $optFee ?>"
                                           data-label="<?= e($opt['label']) ?>"
                                           <?= $firstRadio ? 'required' : '' ?>
                                           <?= (string) $key === $selectedMethod ? 'checked' : '' ?>>
                                    <span class="po-name">
                                        <?= e($opt['label']) ?>
                                        <span class="po-pct"><?= e(billingPercentLabel($opt['persen'])) ?>% × <?= rupiah($splitTampil['harga_asli']) ?></span>
                                    </span>
                                    <span class="po-fee">+ <?= rupiah($optFee) ?></span>
                                </label>
                                <?php $firstRadio = false; ?>
                            <?php endforeach; ?>
                        </details>
                    <?php endforeach; ?>
                </div>

                <div class="sum"><span>Metode dipilih</span><b id="method-view">-</b></div>
                <div class="sum"><span>Biaya layanan pembayaran</span><b id="fee-view">-</b></div>
                <div class="sum"><span>Total pembayaran</span><b id="total-view"><?= rupiah($customerTampil) ?></b></div>
                <p class="muted" style="font-size:13px;margin:8px 0 16px">Biaya layanan = harga paket × persen metode yang dipilih. Invoice hanya akan menampilkan metode tersebut.</p>
                <?php if ($hasPendingInvoice): ?>
                    <p class="muted" style="font-size:13px;margin:-8px 0 16px">Jika Anda memilih metode lain, invoice sebelumnya otomatis dibatalkan dan diganti invoice baru.</p>
                <?php endif; ?>
                <button class="btn btn-primary btn-block" type="submit" id="pay-submit"><?= $hasPendingInvoice ? 'Buat invoice dengan metode ini' : 'Buat invoice Xendit' ?></button>
            </form>
            <script>
            (function () {
                var bill = <?= (int) $customerTampil ?>; // subtotal customer
                var fmt = function (n) { return 'Rp ' + n.toLocaleString('id-ID'); };
                var groups = document.querySelectorAll('.pay-group');
                var btn = document.getElementById('pay-submit');

                function update() {
                    var r = document.querySelector('input[name="metode"]:checked');
                    var fee = r ? parseInt(r.dataset.fee, 10) : 0;
                    document.getElementById('method-view').textContent = r ? r.dataset.label : '-';
                    document.getElementById('fee-view').textContent = r ? fmt(fee) : '-';
                    document.getElementById('total-view').textContent = fmt(bill + fee);
                    btn.disabled = !r;
                }

                // Accordion: hanya satu grup yang terbuka.
                groups.forEach(function (g) {
                    g.addEventListener('toggle', function () {
                        if (!g.open) return;
                        groups.forEach(function (o) { if (o !== g) o.open = false; });
                    });
                });

                document.querySelectorAll('input[name="metode"]').forEach(function (el) {
                    el.addEventListener('change', update);
                });
                update();
            })();
            </script>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/inc/footer.php'; ?>