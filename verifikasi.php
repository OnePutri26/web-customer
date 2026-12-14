<?php
require_once __DIR__ . '/config/app.php';

/*
 * ALUR: register.php -> coverage.php -> coverage_hasil.php -> paket.php
 *       -> detail_paket.php -> verifikasi.php (halaman ini) -> pembayaran.php
 */
if (!isCustomer()) {
    $_SESSION['yn_next'] = 'coverage.php';
    redirect('register.php');
}
if (!flow('tersedia') || trim((string) flow('alamat', '')) === '') {
    redirect('coverage.php');
}
if (!flow('paket_id')) {
    $wilayahFlow = (string) flow('wilayah', '');
    redirect('paket.php?mode=coverage'
        . (in_array($wilayahFlow, ['surabaya', 'jakarta'], true) ? '&wilayah=' . $wilayahFlow : '')
        . '#paket');
}
$cust = currentCustomer($conn);
$p = getPaket($conn, (int) flow('paket_id'));
if (!$cust || !$p) {
    redirect('paket.php?mode=coverage');
}
if (isAktif($cust['status_langganan'])) {
    redirect('customer/dashboard.php');
}

/*
 * Paket hanya boleh dipesan jika statusnya aktif (aturan yang sama dengan paket.php).
 * Sebelumnya dicek di order.php; sekarang dicek di sini karena order.php dilewati.
 */
if (!function_exists('paketBisaDibeli')) {
    function paketBisaDibeli(array $paket): bool
    {
        if (!array_key_exists('status', $paket)) {
            return true;
        }
        $status = strtolower(trim((string) ($paket['status'] ?? '')));
        return in_array($status, ['aktif', 'active', 'tersedia', 'available', '1'], true);
    }
}
if (!paketBisaDibeli($p)) {
    redirect('paket.php?mode=coverage');
}

// Alamat pemasangan: pakai dari alur coverage, cadangan alamat saat daftar.
$alamat = trim((string) (flow('alamat') ?: ($cust['alamat'] ?? '')));

/* ========================================================================
   UBAH DATA DIRI
   Nama, WhatsApp, NIK, dan alamat pemasangan bisa diperbaiki di halaman ini.
   Email tidak diubah di sini karena dipakai untuk login.
   ======================================================================== */

/** "+62 812-3456-7890" / "62812..." / "0812..." -> "0812...", atau '' jika tidak valid. */
function verifNormalizePhone(string $raw): string
{
    $digits = preg_replace('/\D/', '', $raw) ?? '';
    if (str_starts_with($digits, '62')) {
        $digits = '0' . substr($digits, 2);
    } elseif (str_starts_with($digits, '8')) {
        $digits = '0' . $digits;
    }
    return preg_match('/^08[1-9][0-9]{7,12}$/', $digits) ? $digits : '';
}

/** Semua bentuk nomor yang mungkin tersimpan: 0812..., 62812..., +62812... */
function verifPhoneVariants(string $phone0): array
{
    $tail = substr($phone0, 1);
    return [$phone0, '62' . $tail, '+62' . $tail];
}

$editError = '';
$editSuccess = '';
$editOpen = false;
$edit = [
    'nama'      => (string) ($cust['nama'] ?? ''),
    'telephone' => (string) ($cust['telephone'] ?? ''),
    'nik'       => (string) ($cust['nik'] ?? ''),
    'alamat'    => $alamat,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['aksi'] ?? '') === 'ubah_data') {
    $editOpen = true;
    $edit = [
        'nama'      => trim(preg_replace('/\s+/', ' ', (string) ($_POST['nama'] ?? '')) ?? ''),
        'telephone' => trim((string) ($_POST['telephone'] ?? '')),
        'nik'       => preg_replace('/\D/', '', (string) ($_POST['nik'] ?? '')) ?? '',
        'alamat'    => trim((string) ($_POST['alamat'] ?? '')),
    ];
    $phone = verifNormalizePhone($edit['telephone']);

    if (!csrf_ok()) {
        $editError = 'Sesi kedaluwarsa. Muat ulang halaman.';
    } elseif (mb_strlen($edit['nama']) < 3 || mb_strlen($edit['nama']) > 100) {
        $editError = 'Nama lengkap wajib diisi (3-100 karakter).';
    } elseif (!preg_match("/^[\p{L} .,'-]+$/u", $edit['nama'])) {
        $editError = 'Nama hanya boleh berisi huruf, spasi, titik, koma, atau tanda petik.';
    } elseif ($phone === '') {
        $editError = 'Nomor WhatsApp tidak valid. Contoh: 081234567890.';
    } elseif (!preg_match('/^[0-9]{16}$/', $edit['nik'])) {
        $editError = 'NIK wajib 16 digit angka.';
    } elseif (mb_strlen($edit['alamat']) < 10 || mb_strlen($edit['alamat']) > 500) {
        $editError = 'Alamat pemasangan wajib diisi (10-500 karakter).';
    } else {
        $custId = (int) $cust['id'];
        $userId = (int) $cust['user_id'];

        try {
            /* NIK & nomor tidak boleh dipakai akun lain. */
            $st = $conn->prepare('SELECT id FROM customers WHERE nik = ? AND id <> ? LIMIT 1');
            $st->bind_param('si', $edit['nik'], $custId);
            $st->execute();
            $nikDipakai = (bool) $st->get_result()->fetch_assoc();
            $st->close();

            [$v1, $v2, $v3] = verifPhoneVariants($phone);
            $st = $conn->prepare('SELECT id FROM users WHERE telephone IN (?, ?, ?) AND id <> ? LIMIT 1');
            $st->bind_param('sssi', $v1, $v2, $v3, $userId);
            $st->execute();
            $telDipakai = (bool) $st->get_result()->fetch_assoc();
            $st->close();

            if ($nikDipakai) {
                $editError = 'NIK tersebut sudah terdaftar pada akun lain.';
            } elseif ($telDipakai) {
                $editError = 'Nomor WhatsApp tersebut sudah terdaftar pada akun lain.';
            } else {
                $conn->begin_transaction();
                try {
                    $st = $conn->prepare(
                        'UPDATE customers SET nama = ?, telephone = ?, nik = ?, alamat = ? WHERE id = ? LIMIT 1'
                    );
                    $st->bind_param('ssssi', $edit['nama'], $phone, $edit['nik'], $edit['alamat'], $custId);
                    $st->execute();
                    $st->close();

                    if ($userId > 0) {
                        $st = $conn->prepare('UPDATE users SET nama = ?, telephone = ? WHERE id = ? LIMIT 1');
                        $st->bind_param('ssi', $edit['nama'], $phone, $userId);
                        $st->execute();
                        $st->close();
                    }

                    $conn->commit();
                } catch (Throwable $e) {
                    $conn->rollback();
                    throw $e;
                }

                flowSet(['alamat' => $edit['alamat'], 'verified' => false]);
                $_SESSION['nama'] = $edit['nama'];

                $cust = currentCustomer($conn) ?: $cust;
                $alamat = $edit['alamat'];
                $edit['telephone'] = $phone;
                $editSuccess = 'Data diri berhasil diperbarui. Periksa kembali, lalu lanjutkan.';
                $editOpen = false;
            }
        } catch (Throwable $e) {
            error_log('verifikasi.php gagal mengubah data: ' . $e->getMessage());
            $editError = 'Data belum dapat disimpan. Silakan coba lagi.';
            if (getenv('YESNET_DEBUG') === '1') {
                $editError .= ' [DEBUG] ' . $e->getMessage();
            }
        }
    }
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['aksi'] ?? '') !== 'ubah_data') {
    $tagihanId = 0;

    if (!csrf_ok()) {
        $error = 'Sesi kedaluwarsa. Muat ulang halaman.';
    } elseif (empty($_POST['benar'])) {
        $error = 'Centang pernyataan bahwa data sudah benar.';
    } elseif ($alamat === '') {
        $error = 'Alamat pemasangan belum diisi. Silakan cek coverage terlebih dahulu.';
    } else {
        flowSet(['verified' => true, 'alamat' => $alamat]);

        /*
         * Order (tagihan) dibuat langsung di sini, lalu Customer diarahkan
         * ke pembayaran.php. Halaman order.php tidak dipakai lagi.
         */
        try {
            $tagihanId = (int) ensureOrder($conn, $cust, $p, $alamat);
        } catch (Throwable $e) {
            error_log(
                'verifikasi.php gagal membuat order: ' . get_class($e) . ': ' . $e->getMessage()
                . ' @ ' . $e->getFile() . ':' . $e->getLine()
            );
            $error = 'Order gagal dibuat. Silakan coba lagi.';
            if (getenv('YESNET_DEBUG') === '1') {
                $error .= ' [DEBUG] ' . get_class($e) . ': ' . $e->getMessage()
                    . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
            }
        }

        if ($error === '' && $tagihanId <= 0) {
            $error = 'Order gagal dibuat. Silakan coba lagi.';
        }
    }

    // redirect() di luar try agar exit-nya tidak tertangkap sebagai error.
    if ($error === '' && $tagihanId > 0) {
        redirect('pembayaran.php?tagihan=' . $tagihanId);
    }
}

$nik = (string) $cust['nik'];
$nikMask = strlen($nik) > 8 ? substr($nik, 0, 4) . str_repeat('•', strlen($nik) - 8) . substr($nik, -4) : $nik;

$pageTitle = 'Verifikasi Data';
$step = 5;
$narrow = true;
require __DIR__ . '/inc/header.php';
?>
<?php
/*
 * CSS dibaca langsung dari disk lalu ditanam ke halaman, sehingga tampilan
 * tidak bergantung pada URL /assets/..., .htaccess, atau cache.
 * Kalau file tidak ada di server, muncul peringatan merah.
 */
$cssDir = __DIR__ . '/assets/css/';
$cssMissing = [];
echo "<style>\n";
foreach (['yesnet.css', 'verifikasi.css'] as $cssName) {
    if (is_file($cssDir . $cssName)) {
        readfile($cssDir . $cssName);
        echo "\n";
    } else {
        $cssMissing[] = $cssName;
    }
}
?>
/* Form ubah data diri */
.v-edit { margin: 14px 0 4px; border: 1px solid #dbe4f0; border-radius: 14px; background: #f8fbff; }
.v-edit > summary { cursor: pointer; list-style: none; padding: 12px 16px; font-weight: 700; font-size: 14px; color: #1d4ed8; }
.v-edit > summary::-webkit-details-marker { display: none; }
.v-edit[open] > summary { border-bottom: 1px solid #dbe4f0; }
.v-edit-form { display: grid; gap: 6px; padding: 14px 16px 16px; }
.v-edit-form label { margin-top: 6px; font-size: 13px; font-weight: 700; color: #334155; }
.v-edit-form input, .v-edit-form textarea {
    width: 100%; box-sizing: border-box; font: inherit; font-size: 15px; padding: 10px 12px;
    border: 1.5px solid #d3dbe8; border-radius: 10px; background: #fff; color: #0f172a;
}
.v-edit-form input:focus, .v-edit-form textarea:focus { outline: none; border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37,99,235,.15); }
.v-edit-form textarea { resize: vertical; }
.v-edit-form .btn { margin-top: 10px; }
.v-edit-hint { font-size: 12.5px; color: #64748b; line-height: 1.5; }
.v-edit-hint a { color: #1d4ed8; font-weight: 700; }
.v-ok-alert { background: #ecfdf3; border: 1px solid #abefc6; color: #067647; }
<?php
echo "</style>\n";
if ($cssMissing) {
    echo '<div style="max-width:560px;margin:16px auto;padding:14px 16px;border-radius:12px;'
       . 'background:#fff0f0;color:#a4262c;border:1px solid #ffd0d2;font:600 14px system-ui,sans-serif">'
       . 'File CSS tidak ditemukan di server: <b>' . e(implode(', ', $cssMissing)) . '</b><br>'
       . 'Seharusnya ada di: <code>' . e($cssDir) . '</code></div>';
}
?>

<div class="verif">

    <div class="page-head enter">
        <span class="v-eyebrow"><i></i> Langkah 6 · Verifikasi</span>
        <h1>Verifikasi Data</h1>
        <p>Periksa kembali data Anda sebelum order dibuat.</p>
    </div>

    <div class="card enter">
        <div class="v-body">

            <?php if ($error): ?>
                <div class="alert err" role="alert">⚠️ <span><?= e($error) ?></span></div>
            <?php endif; ?>
            <?php if ($editSuccess !== ''): ?>
                <div class="alert v-ok-alert" role="status">✅ <span><?= e($editSuccess) ?></span></div>
            <?php endif; ?>

            <div class="v-title"><span>Data Pelanggan</span></div>

            <div class="v-list">
                <div class="v-row">
                    <div class="v-ico">👤</div>
                    <div class="v-txt"><small>Nama</small><b><?= e($cust['nama']) ?></b></div>
                    <div class="v-ok">✓</div>
                </div>
                <div class="v-row">
                    <div class="v-ico">✉️</div>
                    <div class="v-txt"><small>Email</small><b><?= e($cust['email']) ?></b></div>
                    <div class="v-ok">✓</div>
                </div>
                <div class="v-row">
                    <div class="v-ico">💬</div>
                    <div class="v-txt"><small>WhatsApp</small><b><?= e($cust['telephone']) ?></b></div>
                    <div class="v-ok">✓</div>
                </div>
                <div class="v-row">
                    <div class="v-ico">🪪</div>
                    <div class="v-txt"><small>NIK</small><b class="v-mono"><?= e($nikMask) ?></b></div>
                    <div class="v-ok">✓</div>
                </div>
                <div class="v-row">
                    <div class="v-ico">📍</div>
                    <div class="v-txt"><small>Alamat pemasangan</small><b><?= e($alamat) ?></b></div>
                    <div class="v-ok">✓</div>
                </div>
            </div>

            <!-- UBAH DATA DIRI -->
            <details class="v-edit" <?= $editOpen ? 'open' : '' ?>>
                <summary>✏️ Ubah data diri</summary>

                <form method="post" class="v-edit-form" id="editForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="aksi" value="ubah_data">

                    <?php if ($editError !== ''): ?>
                        <div class="alert err" role="alert">⚠️ <span><?= e($editError) ?></span></div>
                    <?php endif; ?>

                    <label for="ed-nama">Nama lengkap</label>
                    <input type="text" id="ed-nama" name="nama" required minlength="3" maxlength="100"
                           autocomplete="name" value="<?= e($edit['nama']) ?>">

                    <label for="ed-tel">Nomor WhatsApp</label>
                    <input type="tel" id="ed-tel" name="telephone" required maxlength="16" inputmode="tel"
                           autocomplete="tel" placeholder="081234567890" value="<?= e($edit['telephone']) ?>">

                    <label for="ed-nik">NIK</label>
                    <input type="text" id="ed-nik" name="nik" required minlength="16" maxlength="16"
                           pattern="[0-9]{16}" inputmode="numeric" autocomplete="off" value="<?= e($edit['nik']) ?>">

                    <label for="ed-alamat">Alamat pemasangan</label>
                    <textarea id="ed-alamat" name="alamat" required minlength="10" maxlength="500" rows="3"><?= e($edit['alamat']) ?></textarea>
                    <small class="v-edit-hint">
                        Jika rumah pindah ke lokasi lain, <a href="coverage.php">cek coverage ulang</a>
                        agar titik jaringan ikut diperbarui. Email tidak dapat diubah di sini karena dipakai untuk login.
                    </small>

                    <button class="btn btn-primary btn-block" type="submit">Simpan perubahan</button>
                </form>
            </details>

            <div class="v-title"><span>Paket Dipilih</span></div>

            <div class="v-plan">
                <small>Paket internet</small>
                <div class="v-plan-main">
                    <div class="v-plan-name"><?= e($p['nama_paket']) ?></div>
                    <div class="v-plan-speed"><b><?= (int) $p['speed_mbps'] ?></b><span>Mbps</span></div>
                </div>
            </div>

            <div class="v-note">
                <span>🔒</span>
                <div>NIK ditampilkan sebagian demi keamanan. Data Anda hanya dipakai untuk proses pemasangan.</div>
            </div>

            <form method="post" class="v-form" id="verifForm">
                <?= csrf_field() ?>
                <input type="hidden" name="aksi" value="lanjut">

                <label class="v-check">
                    <input type="checkbox" name="benar" value="1">
                    <span class="v-box" aria-hidden="true"></span>
                    <span>Saya menyatakan data di atas sudah benar.</span>
                </label>

                <button class="btn btn-primary btn-block btn-go" type="submit" id="verifBtn">
                    Data Benar, Lanjut ke Pembayaran <span class="arr">→</span>
                </button>

                <a class="v-back" href="detail_paket.php?id=<?= (int) $p['id'] ?>">← Kembali ke detail paket</a>

                <p class="v-back" style="margin-top:6px">
                    Bukan data Anda? <a href="logout.php">Keluar</a> lalu masuk dengan akun yang benar.
                </p>
            </form>
            <script>
            /* Cegah klik ganda: order dibuat saat form ini dikirim. */
            (function () {
                var form = document.getElementById('verifForm');
                var btn = document.getElementById('verifBtn');
                var sent = false;
                form.addEventListener('submit', function (ev) {
                    if (sent) { ev.preventDefault(); return; }
                    sent = true;
                    btn.disabled = true;
                    btn.textContent = 'Memproses…';
                });
            })();
            </script>

        </div>
    </div>

</div>
<?php require __DIR__ . '/inc/footer.php'; ?>