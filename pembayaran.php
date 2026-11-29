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
 *   - Biaya layanan pembayaran ditambahkan sesuai metode.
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
     * (jumlah persennya tetap 20 bila mengikuti contoh).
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
     *
     * @return array{
     *   harga_asli:int,
     *   komponen:array<int,array{label:string,persen:float,nominal:int}>,
     *   tambahan_persen:float, tambahan:int,
     *   customer_persen:int, tambahan_customer:int,
     *   internal_persen:int, tambahan_internal:int,
     *   subtotal_customer:int, total_biaya:int
     * }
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
    /** Format persen: 20 -> "20", 1.5 -> "1,5". */
    function billingPercentLabel($persen): string
    {
        $persen = (float) $persen;

        return rtrim(rtrim(number_format($persen, 2, ',', ''), '0'), ',');
    }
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

    foreach ([
        'xenditFeeOption',
        'xenditFeeOptions',
        'xenditCustomerFee',
        'xenditReady',
        'xenditConfig',
        'xenditCreateInvoice',
    ] as $fn) {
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
 * Memakai xenditExpireInvoice() dari config/xendit.php jika ada; jika tidak,
 * memanggil API Xendit langsung: POST /invoices/{id}/expire!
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
 * Kolom OPSIONAL untuk menyimpan rincian billing:
 *   harga_asli      = harga paket (100% Customer)
 *   markup          = total biaya tambahan (PPN & lainnya)
 *   total_markup    = harga paket + total biaya tambahan
 *   bagian_customer = biaya tambahan yang ditanggung Customer (50%)
 *   bagian_internal = biaya tambahan yang ditanggung Internal (50%)
 * Jika kolom ada, rincian ikut disimpan. Jika belum ada, pembayaran tetap
 * berjalan normal (tidak menimbulkan error). SQL untuk menambahkannya:
 *
 *   ALTER TABLE pembayaran
 *     ADD COLUMN harga_asli      DECIMAL(15,2) NULL DEFAULT NULL,
 *     ADD COLUMN markup          DECIMAL(15,2) NULL DEFAULT NULL,
 *     ADD COLUMN total_markup    DECIMAL(15,2) NULL DEFAULT NULL,
 *     ADD COLUMN bagian_customer DECIMAL(15,2) NULL DEFAULT NULL,
 *     ADD COLUMN bagian_internal DECIMAL(15,2) NULL DEFAULT NULL;
 */
/*
 * Kolom biaya_layanan juga OPSIONAL. Jika belum ada, biaya layanan tetap
 * ikut ditagihkan (sudah termasuk di kolom jumlah), hanya tidak disimpan
 * terpisah. SQL untuk menambahkannya:
 *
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
 * Tagihan TIDAK boleh dibuat dari halaman ini. Membuka halaman lewat GET
 * (?paket=ID) sebelumnya langsung memanggil ensureOrder(), sehingga alur
 * detail paket -> registrasi -> verifikasi -> order bisa dilewati.
 * Link lama dengan ?paket=ID kini dikembalikan ke awal alur (detail_paket.php).
 * Tagihan hanya dibuat di order.php setelah data diverifikasi.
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
        // Metode pembayaran yang dipilih pelanggan menentukan biaya layanan.
        $feeOption = xenditFeeOption((string) ($_POST['metode'] ?? ''));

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
            $invoicesToExpire = [];   // invoice lama yang diganti, di-expire setelah commit
            try {
                $conn->begin_transaction();
                $transactionOpen = true;
                $stmt = $conn->prepare(
                    'SELECT id, id_customer, nomor_tagihan, jumlah, status
                     FROM tagihan
                     WHERE id = ? AND id_customer = ?
                     LIMIT 1
                     FOR UPDATE'
                );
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

                $amount = (float) $tagihan['jumlah'];   // harga paket asli (tanpa biaya tambahan & biaya layanan)
                if (
                    !is_finite($amount)
                    || $amount <= 0
                    || $amount > PHP_INT_MAX / 100
                    || $amount !== (float) round($amount)
                ) {
                    throw new RuntimeException('Nominal tagihan tidak valid.');
                }

                // Harga paket 100% Customer + 50% biaya tambahan (PPN & lainnya).
                // 50% biaya tambahan lainnya ditanggung Internal dan TIDAK ditagihkan.
                $split = billingCharges($amount);
                $customerAmount = (int) $split['subtotal_customer'];

                if ($customerAmount <= 0) {
                    throw new RuntimeException('Nominal subtotal customer tidak valid.');
                }

                // Biaya layanan dihitung dari metode pembayaran yang dipilih
                // (berdasarkan subtotal Customer):
                // persen untuk 7 metode tertentu, flat Rp 5.000 untuk metode lainnya.
                // Aturannya ada di xenditFeeOptions() pada config/xendit.php.
                $fee = xenditCustomerFee($customerAmount, $feeOption);
                $total = $customerAmount + $fee;

                $externalId = 'YESNET-C' . $customerId . '-' . strtoupper(bin2hex(random_bytes(16)));
                $paymentNumber = 'PAY-' . strtoupper(bin2hex(random_bytes(8)));
                $method = 'Xendit ' . $feeOption['label'];
                $pending = 'PENDING';

                /*
                 * Invoice pending lama dipakai lagi HANYA jika metode pembayaran
                 * dan nominalnya sama dengan pilihan sekarang. Jika pelanggan
                 * memilih metode lain (atau nominal berubah karena aturan billing),
                 * invoice lama dibatalkan dan dibuat invoice baru sesuai metode
                 * yang dipilih. Sebelumnya semua pilihan selalu diarahkan ke
                 * invoice pertama (mis. ShopeePay).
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

                // jumlah = subtotal customer + biaya layanan; biaya_layanan disimpan terpisah untuk pembukuan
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
                    // Tanpa kolom biaya_layanan: biaya tetap termasuk di jumlah.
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

                // Simpan rincian pembagian billing jika kolomnya tersedia.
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

                $baseUrl = xenditConfig()['app_url'];
                $invoicePayload = [
                    'external_id' => $externalId,
                    'amount' => (int) round($total),
                    'currency' => 'IDR',
                    'description' => 'Pembayaran tagihan ' . (string) $tagihan['nomor_tagihan'],
                    'invoice_duration' => 259200,
                    // Kunci invoice ke metode yang dipilih agar fee sesuai dengan metode yang dipakai.
                    'payment_methods' => $feeOption['channels'],
                    'success_redirect_url' => $baseUrl . '/hasil_pembayaran.php?id=' . $paymentId,
                    'failure_redirect_url' => $baseUrl . '/hasil_pembayaran.php?id=' . $paymentId,
                    'items' => [[
                        'name' => 'Paket internet - tagihan ' . (string) $tagihan['nomor_tagihan'],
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
                        'type' => 'Biaya Layanan',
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

                // Nonaktifkan link invoice lama di Xendit (metode/nominal lama).
                foreach ($invoicesToExpire as $oldInvoiceId) {
                    pembayaranExpireXenditInvoice($oldInvoiceId);
                }

                redirect($invoiceUrl);
            } catch (Throwable $e) {
                if ($transactionOpen) {
                    try {
                        if ($paymentId > 0) {
                            // Catat bahwa pembuatan invoice gagal, lalu simpan.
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

                            // Invoice lama sudah tercatat dibatalkan: nonaktifkan juga di Xendit.
                            foreach ($invoicesToExpire as $oldInvoiceId) {
                                pembayaranExpireXenditInvoice($oldInvoiceId);
                            }
                        } else {
                            // Belum ada yang tersimpan: cukup batalkan transaksi.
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
   Muat data tagihan dan pembayaran terakhir (aman terhadap kolom kurang)
   ------------------------------------------------------------------ */
try {
    if ($tagihanId && !$tagihan) {
        $stmt = $conn->prepare(
            'SELECT id, id_customer, nomor_tagihan, jumlah, status
             FROM tagihan
             WHERE id = ? AND id_customer = ?
             LIMIT 1'
        );
        $stmt->bind_param('ii', $tagihanId, $customerId);
        $stmt->execute();
        $tagihan = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
} catch (Throwable $e) {
    error_log('pembayaran.php gagal membaca tagihan: ' . $e->getMessage());
    $error = 'Data tagihan belum dapat dibaca.' . $debugDetail($e);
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

// Tombol "Lanjutkan pembayaran" hanya muncul jika invoice terakhir masih pending.
// Jika sudah expired/failed, pelanggan bisa membuat invoice baru.
$hasPendingInvoice = $payment
    && ($payment['payment_provider'] ?? '') === 'xendit'
    && strtolower((string) ($payment['status'] ?? '')) === 'pending'
    && !empty($payment['xendit_invoice_url']);

// Rincian yang ditampilkan ke pelanggan.
// Jika sudah ada invoice pending, pakai angka yang tersimpan di invoice tersebut.
// Jika belum, biaya layanan dihitung di sisi browser sesuai metode yang dipilih.
$tagihanTampil = $tagihan ? (float) $tagihan['jumlah'] : 0.0;   // harga paket asli

// Rincian harga paket + biaya tambahan (dibagi Customer / Internal), otomatis per tagihan.
$splitTampil = billingCharges($tagihanTampil);
$customerTampil = (float) $splitTampil['subtotal_customer'];      // subtotal yang dibayar pelanggan

$feeOptions = [];
if ($xenditLoadError === '') {
    try {
        $feeOptions = (array) xenditFeeOptions();
    } catch (Throwable $e) {
        error_log('pembayaran.php xenditFeeOptions gagal: ' . $e->getMessage());
        if ($error === '') {
            $error = 'Metode pembayaran belum dapat dimuat.' . $debugDetail($e);
        }
    }
} elseif ($error === '') {
    $error = 'Pembayaran online belum dapat dimuat. Silakan hubungi administrator.'
        . ($xenditLoadError !== 'x' ? $xenditLoadError : '');
}

/*
 * Cocokkan invoice pending dengan metode yang tersedia & aturan billing sekarang.
 * Jika nominalnya tidak sesuai (mis. dibuat dengan rumus lama), invoice itu
 * dianggap tidak berlaku: pelanggan diminta membuat invoice baru.
 */
$pendingMethodKey = '';
$pendingMethodLabel = '';
$pendingStale = false;

if ($hasPendingInvoice) {
    $pendingMethodLabel = (string) ($payment['metode_pembayaran'] ?? '');
    $expectedTotal = null;

    foreach ($feeOptions as $optKey => $opt) {
        if ('Xendit ' . (string) ($opt['label'] ?? '') === $pendingMethodLabel) {
            $pendingMethodKey = (string) $optKey;
            $expectedTotal = (int) round($customerTampil)
                + (int) xenditCustomerFee((int) round($customerTampil), $opt);
            break;
        }
    }

    if (
        $expectedTotal !== null
        && isset($payment['jumlah'])
        && (int) round((float) $payment['jumlah']) !== $expectedTotal
    ) {
        $pendingStale = true;
        $hasPendingInvoice = false;
    }
}

if ($hasPendingInvoice) {
    if (isset($payment['biaya_layanan'])) {
        $feeTampil = (float) $payment['biaya_layanan'];
        $totalTampil = (float) ($payment['jumlah'] ?? ($customerTampil + $feeTampil));
    } else {
        // Kolom biaya_layanan belum ada: biaya = jumlah tersimpan - bagian customer.
        $totalTampil = (float) ($payment['jumlah'] ?? $customerTampil);
        $feeTampil = max(0.0, $totalTampil - $customerTampil);
    }
} else {
    $feeTampil = 0.0;
    $totalTampil = $customerTampil;
}

// Pertahankan pilihan metode jika halaman dimuat ulang setelah error.
// Jika ada invoice pending yang masih berlaku, pilih metodenya secara default.
$selectedMethod = (string) ($_POST['metode'] ?? $pendingMethodKey);
if (!isset($feeOptions[$selectedMethod])) {
    $optionKeys = array_keys($feeOptions);
    $selectedMethod = $optionKeys ? (string) $optionKeys[0] : '';
}

$pageTitle = 'Pembayaran';
$step = 3;
$narrow = true;
require __DIR__ . '/inc/header.php';
?>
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

        <?php if (strtolower((string) $tagihan['status']) !== 'paid' && $feeOptions): ?>
            <form method="post" action="pembayaran.php?tagihan=<?= (int) $tagihanId ?>">
                <?= csrf_field() ?>
                <p style="margin:<?= $hasPendingInvoice ? '22px' : '12px' ?> 0 6px"><b><?= $hasPendingInvoice ? 'Ingin ganti metode pembayaran?' : 'Pilih metode pembayaran' ?></b></p>
                <?php foreach ($feeOptions as $key => $opt):
                    $optFee = xenditCustomerFee((int) round($customerTampil), $opt); ?>
                    <label class="sum" style="cursor:pointer">
                        <span>
                            <input type="radio" name="metode" value="<?= e($key) ?>"
                                   data-fee="<?= (int) $optFee ?>"
                                   <?= (string) $key === $selectedMethod ? 'checked' : '' ?>>
                            <?= e($opt['label']) ?>
                        </span>
                        <b>+ <?= rupiah($optFee) ?></b>
                    </label>
                <?php endforeach; ?>

                <div class="sum"><span>Biaya layanan pembayaran</span><b id="fee-view"></b></div>
                <div class="sum"><span>Total pembayaran</span><b id="total-view"></b></div>
                <p class="muted" style="font-size:13px;margin:8px 0 16px">Biaya layanan mengikuti metode pembayaran yang dipilih. Invoice hanya akan menampilkan metode tersebut.</p>
                <?php if ($hasPendingInvoice): ?>
                    <p class="muted" style="font-size:13px;margin:-8px 0 16px">Jika Anda memilih metode lain, invoice sebelumnya otomatis dibatalkan dan diganti invoice baru.</p>
                <?php endif; ?>
                <button class="btn btn-primary btn-block" type="submit"><?= $hasPendingInvoice ? 'Buat invoice dengan metode ini' : 'Buat invoice Xendit' ?></button>
            </form>
            <script>
            (function () {
                var bill = <?= (int) round($customerTampil) ?>; // subtotal customer
                var fmt = function (n) { return 'Rp ' + n.toLocaleString('id-ID'); };
                function update() {
                    var r = document.querySelector('input[name="metode"]:checked');
                    var fee = r ? parseInt(r.dataset.fee, 10) : 0;
                    document.getElementById('fee-view').textContent = fmt(fee);
                    document.getElementById('total-view').textContent = fmt(bill + fee);
                }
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