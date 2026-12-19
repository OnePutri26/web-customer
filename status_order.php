<?php

/*
|--------------------------------------------------------------------------
| YESNET - STATUS ORDER CUSTOMER
|--------------------------------------------------------------------------
| Alur:
| Pembayaran -> Survey -> Jadwal -> Teknisi -> Instalasi selesai
| -> Aktivasi -> Customer aktif.
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/config/app.php';

/* ---------- VALIDASI LOGIN DAN ROLE ---------- */

requireRole('customer');

if (!isCustomer()) {
    redirect('login.php');
    exit;
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    error_log('[YesNet status_order] Koneksi database tidak tersedia.');
    http_response_code(500);
    exit('Koneksi database belum tersedia. Silakan hubungi administrator.');
}

$cust = currentCustomer($conn);

if (!$cust || empty($cust['id'])) {
    redirect('login.php');
    exit;
}

$cid = (int) $cust['id'];

$pageTitle = 'Status Order';
$step = 4;

$error = '';
$dbError = false;

$sub = null;
$tg = null;
$pg = null;
$ins = null;
$paket = null;

$done = 0;
$dibayar = false;

$paymentDemo = defined('PAYMENT_DEMO') && PAYMENT_DEMO;

/*
|--------------------------------------------------------------------------
| HELPER QUERY
|--------------------------------------------------------------------------
*/

function soOne(
    mysqli $conn,
    string $sql,
    string $types = '',
    array $params = []
): ?array {
    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        error_log(
            '[YesNet status_order] Prepare gagal: ' . $conn->error
        );

        throw new RuntimeException('Query database gagal disiapkan.');
    }

    try {
        if ($types !== '' && count($params) > 0) {
            $bind = [$types];

            foreach ($params as $key => &$value) {
                $bind[] = &$value;
            }

            if (!call_user_func_array(
                [$stmt, 'bind_param'],
                $bind
            )) {
                throw new RuntimeException(
                    'Parameter query gagal dipasang.'
                );
            }
        }

        if (!$stmt->execute()) {
            error_log(
                '[YesNet status_order] Execute gagal: ' . $stmt->error
            );

            throw new RuntimeException(
                'Query database gagal dijalankan.'
            );
        }

        $result = $stmt->get_result();

        if (!$result) {
            throw new RuntimeException(
                'Hasil query tidak tersedia. Periksa dukungan mysqlnd.'
            );
        }

        $row = $result->fetch_assoc();

        return $row ?: null;
    } finally {
        $stmt->close();
    }
}

function soExec(
    mysqli $conn,
    string $sql,
    string $types = '',
    array $params = []
): void {
    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        error_log(
            '[YesNet status_order] Prepare perubahan gagal: '
            . $conn->error
        );

        throw new RuntimeException(
            'Perubahan database gagal disiapkan.'
        );
    }

    try {
        if ($types !== '' && count($params) > 0) {
            $bind = [$types];

            foreach ($params as $key => &$value) {
                $bind[] = &$value;
            }

            if (!call_user_func_array(
                [$stmt, 'bind_param'],
                $bind
            )) {
                throw new RuntimeException(
                    'Parameter perubahan gagal dipasang.'
                );
            }
        }

        if (!$stmt->execute()) {
            error_log(
                '[YesNet status_order] Perubahan gagal: ' . $stmt->error
            );

            throw new RuntimeException(
                'Perubahan database gagal dijalankan.'
            );
        }
    } finally {
        $stmt->close();
    }
}

function soText($value): string
{
    if ($value === null || $value === '') {
        return '-';
    }

    return function_exists('e')
        ? e((string) $value)
        : htmlspecialchars(
            (string) $value,
            ENT_QUOTES,
            'UTF-8'
        );
}

function soDate($value): ?string
{
    if (!$value) {
        return null;
    }

    $time = strtotime((string) $value);

    return $time !== false
        ? date('d M Y, H.i', $time)
        : null;
}

/*
|--------------------------------------------------------------------------
| AMBIL DATA ORDER
|--------------------------------------------------------------------------
*/

try {
    $sub = soOne(
        $conn,
        'SELECT *
         FROM subscription
         WHERE id_customer = ?
         ORDER BY id DESC
         LIMIT 1',
        'i',
        [$cid]
    );

    if (!$sub) {
        redirect('paket.php?mode=direct');
        exit;
    }

    $sid = (int) $sub['id'];

    $tg = soOne(
        $conn,
        'SELECT *
         FROM tagihan
         WHERE id_subscription = ?
           AND id_customer = ?
         ORDER BY id DESC
         LIMIT 1',
        'ii',
        [$sid, $cid]
    );

    $pg = soOne(
        $conn,
        'SELECT *
         FROM pengajuan_pemasangan
         WHERE id_customer = ?
         ORDER BY id DESC
         LIMIT 1',
        'i',
        [$cid]
    );

    if ($pg) {
        $ins = soOne(
            $conn,
            'SELECT *
             FROM instalasi
             WHERE id_pengajuan = ?
               AND id_customer = ?
             ORDER BY id DESC
             LIMIT 1',
            'ii',
            [(int) $pg['id'], $cid]
        );
    }

    $paket = soOne(
        $conn,
        'SELECT *
         FROM paket_wifi
         WHERE id = ?
         LIMIT 1',
        'i',
        [(int) ($sub['paket_id'] ?? 0)]
    );

} catch (Throwable $e) {
    error_log(
        '[YesNet status_order] Gagal mengambil data: '
        . $e->getMessage()
    );

    $dbError = true;
    $error = 'Data status order belum dapat dimuat. Silakan coba kembali nanti.';
}

/*
|--------------------------------------------------------------------------
| HITUNG PROGRES ORDER
|--------------------------------------------------------------------------
*/

if (!$dbError && $sub) {
    $dibayar = $tg
        && strtolower((string) ($tg['status'] ?? '')) === 'paid';

    /*
     * Tahap dihitung dari data yang diisi admin (admin/pemasangan.php) dan
     * teknisi (portal teknisi). Status instalasi juga dibaca langsung agar
     * timeline tetap benar walaupun status pengajuan belum ikut diperbarui.
     *
     *   0 Survey & validasi   -> pengajuan baru / sudah dibayar
     *   1 Jadwal instalasi    -> pengajuan 'approved' (survei selesai)
     *   2 Teknisi datang      -> terjadwal (pengajuan 'scheduled' / instalasi 'dijadwalkan')
     *   3 Instalasi selesai   -> teknisi menekan Mulai (instalasi 'proses')
     *   4 Aktivasi customer   -> terpasang (pengajuan 'installed' / instalasi 'selesai')
     *   5 Customer aktif      -> subscription aktif
     *   6 Semua selesai       -> customers.status_langganan aktif
     */
    if ($pg) {
        $statusPengajuan = strtolower(trim((string) ($pg['status'] ?? '')));
        $statusInstalasi = strtolower(trim((string) ($ins['status'] ?? '')));

        if (
            $statusInstalasi === 'selesai'
            || in_array($statusPengajuan, ['installed', 'active', 'aktif', 'completed', 'selesai'], true)
        ) {
            $done = 4;
        } elseif ($statusInstalasi === 'proses') {
            $done = 3;
        } elseif ($statusInstalasi === 'dijadwalkan' || $statusPengajuan === 'scheduled') {
            $done = 2;
        } elseif (in_array($statusPengajuan, ['approved', 'disetujui'], true)) {
            $done = 1;
        }
    }

    $statusSub = strtolower(trim((string) ($sub['status'] ?? '')));
    $statusCustomer = strtolower(trim((string) ($cust['status_langganan'] ?? '')));
    $customerAktif = in_array($statusCustomer, ['active', 'aktif'], true);

    if ($done >= 4 && in_array($statusSub, ['active', 'aktif'], true)) {
        $done = 5;
    }

    if ($done >= 4 && $customerAktif) {
        $done = 6;
    }
}

/*
|--------------------------------------------------------------------------
| SIMULASI TAHAP BERIKUTNYA - MODE DEMO
|--------------------------------------------------------------------------
*/

if (
    !$dbError
    && $paymentDemo
    && $dibayar
    && $done < 6
    && $pg !== null
    && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && function_exists('csrf_ok')
    && csrf_ok()
) {
    $pid = (int) $pg['id'];
    $sid = (int) $sub['id'];

    try {
        if ($done === 0) {
            soExec(
                $conn,
                "UPDATE pengajuan_pemasangan
                 SET status = 'approved'
                 WHERE id = ? AND id_customer = ?",
                'ii',
                [$pid, $cid]
            );

        } elseif ($done === 1) {
            $jadwal = date(
                'Y-m-d 09:00:00',
                strtotime('+1 day')
            );

            $teknisi = 'Teknisi YesNet';

            /*
             * Tabel teknisi bersifat opsional.
             * Jika query gagal, gunakan nama teknisi default.
             */
            try {
                $r = $conn->query(
                    "SELECT nama
                     FROM technicians
                     WHERE status IN ('tersedia', 'bertugas')
                     ORDER BY
                       CASE
                           WHEN status = 'tersedia' THEN 0
                           ELSE 1
                       END,
                       id ASC
                     LIMIT 1"
                );

                if ($r) {
                    $rowTeknisi = $r->fetch_assoc();

                    if (!empty($rowTeknisi['nama'])) {
                        $teknisi = (string) $rowTeknisi['nama'];
                    }

                    $r->free();
                }

            } catch (Throwable $e) {
                error_log(
                    '[YesNet status_order] Lookup teknisi: '
                    . $e->getMessage()
                );
            }

            $alamat = trim(
                (string) ($pg['alamat_pemasangan'] ?? '')
            );

            if ($alamat === '') {
                throw new RuntimeException(
                    'Alamat pemasangan belum tersedia.'
                );
            }

            $conn->begin_transaction();

            try {
                soExec(
                    $conn,
                    "UPDATE pengajuan_pemasangan
                     SET status = 'scheduled',
                         jadwal_pemasangan = ?
                     WHERE id = ? AND id_customer = ?",
                    'sii',
                    [$jadwal, $pid, $cid]
                );

                soExec(
                    $conn,
                    "INSERT INTO instalasi
                     (
                         id_customer,
                         id_pengajuan,
                         teknisi,
                         tanggal_jadwal,
                         status,
                         alamat
                     )
                     VALUES (?, ?, ?, ?, 'dijadwalkan', ?)",
                    'iisss',
                    [$cid, $pid, $teknisi, $jadwal, $alamat]
                );

                $conn->commit();

            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }

        } elseif ($done === 2) {
            soExec(
                $conn,
                "UPDATE instalasi
                 SET status = 'proses'
                 WHERE id_pengajuan = ?
                   AND id_customer = ?",
                'ii',
                [$pid, $cid]
            );

        } elseif ($done === 3) {
            $conn->begin_transaction();

            try {
                soExec(
                    $conn,
                    "UPDATE instalasi
                     SET status = 'selesai',
                         tanggal_pemasangan = NOW()
                     WHERE id_pengajuan = ?
                       AND id_customer = ?",
                    'ii',
                    [$pid, $cid]
                );

                soExec(
                    $conn,
                    "UPDATE pengajuan_pemasangan
                     SET status = 'installed'
                     WHERE id = ? AND id_customer = ?",
                    'ii',
                    [$pid, $cid]
                );

                $conn->commit();

            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }

        } elseif ($done === 4) {
            $subscriptionMonths = max(
                1,
                (int) ($sub['masa_berlangganan_bulan'] ?? 1)
            );
            soExec(
                $conn,
                "UPDATE subscription
                 SET status = 'active',
                     tanggal_mulai = CURDATE(),
                     tanggal_berakhir = DATE_ADD(CURDATE(), INTERVAL ? MONTH)
                 WHERE id = ? AND id_customer = ?",
                'iii',
                [$subscriptionMonths, $sid, $cid]
            );

        } elseif ($done === 5) {
            soExec(
                $conn,
                "UPDATE customers
                 SET status_langganan = 'active',
                     tgl_mulai = NOW()
                 WHERE id = ?",
                'i',
                [$cid]
            );

            $_SESSION['subscription_status'] = 'aktif';
        }

        redirect('status_order.php');
        exit;

    } catch (Throwable $e) {
        if ($conn->errno) {
            try {
                $conn->rollback();
            } catch (Throwable $ignored) {
                // Abaikan kegagalan rollback tambahan.
            }
        }

        error_log(
            '[YesNet status_order] Simulasi gagal: '
            . $e->getMessage()
        );

        $error = 'Tahap order gagal diperbarui. Periksa log server atau hubungi admin.';
    }
}

/*
|--------------------------------------------------------------------------
| DATA TAMPILAN
|--------------------------------------------------------------------------
*/

$alamatTampil = (string) (
    $pg['alamat_pemasangan'] ?? ''
);

$tahap = [
    [
        'Survey & validasi',
        'Tim memvalidasi lokasi dan data Anda'
        . (!empty($pg['nomor_pengajuan'])
            ? ' · ' . (string) $pg['nomor_pengajuan']
            : '')
    ],
    [
        'Jadwal instalasi',
        !empty($pg['jadwal_pemasangan'])
            ? (soDate($pg['jadwal_pemasangan'])
                ?? 'Jadwal belum tersedia')
            : 'Jadwal ditentukan setelah survey'
    ],
    [
        'Teknisi datang',
        !empty($ins['teknisi'])
            ? 'Teknisi: ' . (string) $ins['teknisi']
            : 'Teknisi tiba di lokasi Anda'
    ],
    [
        'Instalasi selesai',
        !empty($ins['tanggal_pemasangan'])
            ? (soDate($ins['tanggal_pemasangan'])
                ?? 'Tanggal belum tersedia')
            : 'Kabel dan router terpasang'
    ],
    [
        'Aktivasi customer',
        'Akun dan paket diaktifkan'
    ],
    [
        'Customer aktif',
        'Internet siap digunakan'
    ],
];

require __DIR__ . '/inc/header.php';
?>
<style>
    /* ---------- Judul + tombol tema ---------- */
    .so-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 14px; }
    .so-head > div { min-width: 0; }
    .theme-toggle {
        display: inline-flex; align-items: center; justify-content: center; flex: none;
        width: 42px; height: 42px; margin-top: 4px;
        border: 1px solid #e6ebf2; border-radius: 11px;
        background: #fff; color: #526179; cursor: pointer;
        transition: color .2s, background-color .2s, border-color .2s;
    }
    .theme-toggle svg { width: 18px; height: 18px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
    .theme-toggle .ic-sun { display: none; }
    .theme-toggle:hover { color: #2563eb; border-color: #cfe0ff; background: #f7faff; }
    .theme-toggle:focus-visible { outline: 3px solid #93c5fd; outline-offset: 2px; }

    /* ---------- Tema gelap (palet sama dengan dashboard / portal-unified.css) ---------- */
    body[data-theme="dark"] {
        --bg: #0b1220; --card: #121f33; --line: #263750; --soft: #162741;
        --ink: #f8fafc; --navy: #f8fafc; --muted: #94a3b8;
        --blue: #3b82f6; --blue-dark: #2563eb;
        --ok: #22c55e; --err: #f87171; --warn: #fbbf24;
        --yn-bg: #0b1220; --yn-surface: #121f33; --yn-surface-muted: #0f1a2b;
        --yn-border: #263750; --yn-border-strong: #334766;
        --yn-text: #f8fafc; --yn-text-muted: #94a3b8; --yn-text-subtle: #64748b;
        --yn-primary: #3b82f6; --yn-primary-hover: #2563eb; --yn-primary-soft: #162741;
        background: #0b1220; color: #f8fafc;
    }
    body[data-theme="dark"] .navbar { background: rgba(17, 29, 48, .96); border-bottom-color: #263750; box-shadow: 0 8px 30px rgba(0, 0, 0, .25); }
    body[data-theme="dark"] .navbar .brand { color: #f8fafc; }
    body[data-theme="dark"] .navbar .brand img { background: #fff; border-radius: 8px; padding: 3px 6px; }
    body[data-theme="dark"] .navbar .nav-links a { color: #cbd5e1; }
    body[data-theme="dark"] .navbar .nav-links a:hover,
    body[data-theme="dark"] .navbar .nav-links a[aria-current="page"] { color: #93c5fd; }

    body[data-theme="dark"] .btn { background: #121f33; border-color: #3b82f6; color: #93c5fd; }
    body[data-theme="dark"] .btn:hover { background: #162741; box-shadow: 0 10px 22px rgba(0, 0, 0, .3); }
    body[data-theme="dark"] .btn-primary { background: #3b82f6; border-color: transparent; color: #fff; box-shadow: none; }
    body[data-theme="dark"] .btn-primary:hover { background: #2563eb; }

    body[data-theme="dark"] .page-head h1 { color: #f8fafc; }
    body[data-theme="dark"] .page-head p,
    body[data-theme="dark"] .muted { color: #94a3b8; }
    body[data-theme="dark"] .card { background: #121f33; border-color: #263750; box-shadow: 0 8px 26px rgba(0, 0, 0, .25); }

    body[data-theme="dark"] .alert.err { background: rgba(239, 68, 68, .12); border-color: rgba(239, 68, 68, .35); color: #fecaca; }
    body[data-theme="dark"] .alert.ok { background: rgba(34, 197, 94, .12); border-color: rgba(34, 197, 94, .35); color: #bbf7d0; }
    body[data-theme="dark"] .alert.warn { background: rgba(245, 158, 11, .12); border-color: rgba(245, 158, 11, .35); color: #fde68a; }

    /* Timeline progres order */
    body[data-theme="dark"] .timeline li { opacity: .55; }
    body[data-theme="dark"] .timeline li.done,
    body[data-theme="dark"] .timeline li.now { opacity: 1; }
    body[data-theme="dark"] .timeline li::before { background: #121f33; border-color: #334766; }
    body[data-theme="dark"] .timeline li::after { background: #263750; }
    body[data-theme="dark"] .timeline li.done::before { background: #16a34a; border-color: #16a34a; color: #fff; }
    body[data-theme="dark"] .timeline li.done::after { background: #16a34a; }
    body[data-theme="dark"] .timeline li.now::before { border-color: #3b82f6; background: #162741; }
    body[data-theme="dark"] .timeline b { color: #f1f5f9; }
    body[data-theme="dark"] .timeline small { color: #94a3b8; }

    /* Stepper (header lama: .stepper, header baru: .yn-steps) */
    body[data-theme="dark"] .stepper li { background: #263750; }
    body[data-theme="dark"] .stepper-label { color: #94a3b8; }
    body[data-theme="dark"] .stepper-label strong { color: #f1f5f9; }
    body[data-theme="dark"] .yn-steps li { color: #64748b; }
    body[data-theme="dark"] .yn-steps li::before { background: #121f33; border-color: #334766; }
    body[data-theme="dark"] .yn-steps li.is-done { color: #94a3b8; }
    body[data-theme="dark"] .yn-steps li.is-done::before { background: #16a34a; border-color: #16a34a; }
    body[data-theme="dark"] .yn-steps li.is-current { color: #93c5fd; }
    body[data-theme="dark"] .yn-steps li.is-current::before { background: #3b82f6; border-color: #3b82f6; }

    body[data-theme="dark"] .flow-footer { color: #94a3b8; }
    body[data-theme="dark"] .flow-footer a { color: #93c5fd; }

    body[data-theme="dark"] .theme-toggle { background: #162741; border-color: #263750; color: #fbbf24; }
    body[data-theme="dark"] .theme-toggle:hover { background: #1c3150; border-color: #3b82f6; }
    body[data-theme="dark"] .theme-toggle .ic-moon { display: none; }
    body[data-theme="dark"] .theme-toggle .ic-sun { display: block; }

    @media (prefers-reduced-motion: reduce) { .theme-toggle { transition: none; } }
</style>
<script>
/* Terapkan tema tersimpan secepatnya (kunci sama dengan dashboard customer). */
(function () {
    var theme = 'light';
    try { theme = localStorage.getItem('yesnet-customer-theme') || 'light'; } catch (e) {}
    document.body.dataset.theme = theme === 'dark' ? 'dark' : 'light';
}());
</script>

<div class="page-head enter so-head">
    <div>
    <h1>Status Order</h1>

    <p>
        <?= soText($paket['nama_paket'] ?? 'Paket') ?>
        · <?= (int) ($paket['speed_mbps'] ?? 0) ?> Mbps
        <?php if ($alamatTampil !== ''): ?>
            · <?= soText($alamatTampil) ?>
        <?php endif; ?>
    </p>
    </div>
    <button type="button" class="theme-toggle" id="themeToggle"
            aria-label="Aktifkan tema gelap" aria-pressed="false" title="Ganti tema">
        <svg class="ic-moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
        <svg class="ic-sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
    </button>
</div>

<div class="card enter">

    <?php if ($error !== ''): ?>
        <div class="alert err" role="alert">
            <?= soText($error) ?>
        </div>
    <?php endif; ?>

    <?php if ($dbError): ?>

        <p class="muted">
            Data order belum bisa ditampilkan. Silakan muat ulang
            halaman beberapa saat lagi.
        </p>

        <div class="actions">
            <a class="btn btn-primary" href="status_order.php">
                Muat Ulang
            </a>
        </div>

    <?php elseif (!$tg): ?>

        <div class="alert warn">
            Tagihan untuk order ini belum ditemukan. Hubungi admin
            untuk memeriksa data pembayaran.
        </div>

    <?php elseif (!$dibayar): ?>

        <div class="alert warn">
            Pembayaran belum selesai. Selesaikan pembayaran agar
            order dapat diproses.
        </div>

        <div class="actions">
            <a
                class="btn btn-primary"
                href="pembayaran.php?tagihan=<?= (int) $tg['id'] ?>"
            >
                Bayar Sekarang
            </a>
        </div>

    <?php else: ?>

        <ol class="timeline">
            <?php foreach ($tahap as $i => $t): ?>
                <li class="<?= $i < $done
                    ? 'done'
                    : ($i === $done ? 'now' : '') ?>">
                    <div>
                        <b><?= soText($t[0]) ?></b>
                        <small><?= soText($t[1]) ?></small>
                    </div>
                </li>
            <?php endforeach; ?>
        </ol>

        <?php if ($done >= 6): ?>

            <div class="actions">
                <a
                    class="btn btn-primary"
                    href="customer/dashboard.php"
                >
                    Masuk Dashboard
                </a>
            </div>

        <?php elseif ($paymentDemo && $pg !== null): ?>

            <?php if (function_exists('csrf_field')): ?>
                <form method="post" class="actions">
                    <?= csrf_field() ?>

                    <button class="btn btn-outline" type="submit">
                        Simulasi: lanjut ke tahap berikutnya
                    </button>
                </form>
            <?php else: ?>
                <div class="alert warn">
                    Form simulasi tidak tersedia karena konfigurasi
                    keamanan CSRF belum ditemukan.
                </div>
            <?php endif; ?>

            <p
                class="muted center"
                style="font-size:12.5px;margin-top:10px"
            >
                Mode demo. Pada produksi, tahap ini diperbarui oleh
                admin dan teknisi.
            </p>

        <?php elseif (!$pg): ?>

            <div class="alert warn">
                Pengajuan pemasangan belum ditemukan. Hubungi admin
                agar order dapat diproses.
            </div>

        <?php else: ?>

            <p class="muted center" style="font-size:13px">
                Halaman ini diperbarui otomatis saat tim kami
                memproses order Anda.
            </p>

        <?php endif; ?>

    <?php endif; ?>

</div>

<?php if (
    !$dbError
    && $dibayar
    && $done < 6
    && !$paymentDemo
): ?>
<script>
setTimeout(function () {
    window.location.reload();
}, 30000);
</script>
<?php endif; ?>

<script>
/* ---------------- TEMA (perilaku sama dengan dashboard customer) ---------------- */
(function () {
    var themeToggle = document.getElementById('themeToggle');

    function applyTheme(theme) {
        var isDark = theme === 'dark';
        document.body.dataset.theme = isDark ? 'dark' : 'light';
        if (themeToggle) {
            themeToggle.setAttribute('aria-pressed', isDark ? 'true' : 'false');
            themeToggle.setAttribute('aria-label', isDark ? 'Aktifkan tema terang' : 'Aktifkan tema gelap');
        }
    }

    applyTheme(document.body.dataset.theme);

    if (themeToggle) {
        themeToggle.addEventListener('click', function () {
            var next = document.body.dataset.theme === 'dark' ? 'light' : 'dark';
            applyTheme(next);
            try {
                localStorage.setItem('yesnet-customer-theme', next);
            } catch (error) {
                console.warn('Preferensi tema tidak dapat disimpan.', error);
            }
        });
    }
}());
</script>

<?php require __DIR__ . '/inc/footer.php'; ?>