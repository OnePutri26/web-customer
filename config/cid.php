<?php

/*
|--------------------------------------------------------------------------
| CID (Customer ID) YESNET
|--------------------------------------------------------------------------
| Format : <kode_kategori> + "4" + 9 digit angka
| Contoh : YH4000000101    (YesHome)
|          CG4000000102    (City Garden)
|          YHJ4000000103   (Yeshome Jakarta)
|          TAS104000000104 (Yeshome Tas 10)
|
| - kode_kategori diambil dari tabel cid_categories.
| - Nomor 9 digit memakai SATU urutan bersama untuk semua kategori,
|   jadi nomor yang sama tidak pernah muncul di dua pelanggan.
| - Pendaftar baru otomatis memakai kategori bawaan (YN_CID_DEFAULT_CATEGORY).
|   Admin bisa memindahkan kategori → prefix berubah, nomor tetap.
|
| Prinsip:
| - customers.id tetap PRIMARY KEY internal. Semua relasi (tagihan,
|   pembayaran, complaint, dll.) TIDAK diubah dan tetap memakai customers.id.
| - customers.cid adalah identitas PUBLIK pelanggan (yang ditampilkan).
| - Nomor diambil dari tabel `cid_sequence` (counter yang hanya naik),
|   dikunci dengan SELECT ... FOR UPDATE di dalam transaksi.
| - Setiap CID yang pernah terbit dicatat di `cid_registry`. CID & nomornya
|   tidak pernah diberikan ke pelanggan lain, termasuk jika pelanggan dihapus.
|
| Tabel `cid_sequence` dan `cid_registry` dibuat oleh database/cid_migration.sql.
*/

const YN_CID_SEPARATOR        = '4';
const YN_CID_DIGITS           = 9;
const YN_CID_MAX              = 999999999;
const YN_CID_PATTERN          = '/^([A-Z0-9]{1,10})4([0-9]{9})$/';
const YN_CID_CODE_PATTERN     = '/^[A-Z0-9]{1,10}$/';
const YN_CID_DEFAULT_CATEGORY = 'YH'; // kode_kategori bawaan untuk registrasi (YesHome)

/* ======================== VALIDASI & FORMAT ======================== */

/**
 * Rapikan input CID dari form/pencarian: huruf besar, buang spasi dan tanda minus.
 * Contoh: " yh4-000 000 101 " → "YH4000000101"
 */
function yn_cid_normalize(?string $input): string
{
    $value = strtoupper(trim((string) $input));
    return (string) preg_replace('/[\s\-]+/', '', $value);
}

/** Validasi format CID di backend (wajib, jangan hanya mengandalkan frontend). */
function yn_cid_is_valid(?string $cid): bool
{
    return is_string($cid) && preg_match(YN_CID_PATTERN, $cid) === 1;
}

/** Susun CID dari kode kategori dan nomor urut. ('CG', 101) → CG4000000101 */
function yn_cid_format(string $categoryCode, int $number): string
{
    $categoryCode = strtoupper(trim($categoryCode));
    if (preg_match(YN_CID_CODE_PATTERN, $categoryCode) !== 1) {
        throw new InvalidArgumentException('Kode kategori CID tidak valid: ' . $categoryCode);
    }
    if ($number < 1 || $number > YN_CID_MAX) {
        throw new RangeException('Nomor CID di luar jangkauan: ' . $number);
    }
    return $categoryCode . YN_CID_SEPARATOR . str_pad((string) $number, YN_CID_DIGITS, '0', STR_PAD_LEFT);
}

/** Nomor urut dari CID. CG4000000101 → 101 (0 jika tidak valid). */
function yn_cid_number(?string $cid): int
{
    return yn_cid_is_valid($cid) ? (int) substr((string) $cid, -YN_CID_DIGITS) : 0;
}

/** Kode kategori dari CID. TAS104000000101 → "TAS10" ('' jika tidak valid). */
function yn_cid_category_code(?string $cid): string
{
    return yn_cid_is_valid($cid) ? substr((string) $cid, 0, -(YN_CID_DIGITS + 1)) : '';
}

/** Teks CID untuk ditampilkan. */
function yn_cid_display(?string $cid, string $empty = 'Belum tersedia'): string
{
    $cid = yn_cid_normalize($cid);
    return yn_cid_is_valid($cid) ? $cid : $empty;
}

/* ======================== INTERNAL ======================== */

/**
 * Jalankan $fn dengan mode error mysqli = exception, lalu kembalikan mode semula.
 * Supaya fungsi CID tetap aman walaupun halaman pemanggil tidak memakai
 * mysqli_report(MYSQLI_REPORT_STRICT).
 */
function yn_cid_strict(callable $fn)
{
    $driver = new mysqli_driver();
    $previous = $driver->report_mode;
    $driver->report_mode = MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT;
    try {
        return $fn();
    } finally {
        $driver->report_mode = $previous;
    }
}

/**
 * Ambil kategori dari cid_categories.
 * $categoryId > 0 → kategori itu; selain itu → kategori bawaan (YN_CID_DEFAULT_CATEGORY).
 *
 * @return array{id:int, kode:string}
 */
function yn_cid_category(mysqli $conn, ?int $categoryId = null): array
{
    if ($categoryId !== null && $categoryId > 0) {
        $stmt = $conn->prepare('SELECT id, kode_kategori FROM cid_categories WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $categoryId);
    } else {
        $code = YN_CID_DEFAULT_CATEGORY;
        $stmt = $conn->prepare('SELECT id, kode_kategori FROM cid_categories WHERE kode_kategori = ? ORDER BY id LIMIT 1');
        $stmt->bind_param('s', $code);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        throw new RuntimeException(
            $categoryId ? 'Kategori CID #' . $categoryId . ' tidak ditemukan.'
                        : 'Kategori CID bawaan "' . YN_CID_DEFAULT_CATEGORY . '" tidak ada di cid_categories.'
        );
    }

    $code = strtoupper(trim((string) $row['kode_kategori']));
    if (preg_match(YN_CID_CODE_PATTERN, $code) !== 1) {
        throw new RuntimeException('kode_kategori "' . $code . '" tidak valid (hanya huruf/angka, maks 10).');
    }

    return ['id' => (int) $row['id'], 'kode' => $code];
}

/** Ambil nomor berikutnya dari counter bersama. WAJIB dipanggil di dalam transaksi. */
function yn_cid_next_number(mysqli $conn): int
{
    $result = $conn->query('SELECT last_number FROM cid_sequence WHERE id = 1 FOR UPDATE');
    $row = $result->fetch_assoc();
    $result->free();

    if (!$row) {
        throw new RuntimeException('Tabel cid_sequence belum diinisialisasi. Jalankan database/cid_migration.sql.');
    }

    $next = (int) $row['last_number'] + 1;
    if ($next > YN_CID_MAX) {
        throw new RuntimeException('Nomor CID sudah mencapai batas maksimum.');
    }

    $stmt = $conn->prepare('UPDATE cid_sequence SET last_number = ? WHERE id = 1');
    $stmt->bind_param('i', $next);
    $stmt->execute();
    $stmt->close();

    return $next;
}

/** Apakah nomor ini sudah pernah dipakai (di registry atau di customers)? */
function yn_cid_number_taken(mysqli $conn, int $number, int $exceptCustomerId = 0): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM cid_registry WHERE number = ? AND (customer_id IS NULL OR customer_id <> ?) LIMIT 1');
    $stmt->bind_param('ii', $number, $exceptCustomerId);
    $stmt->execute();
    $taken = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    if ($taken) {
        return true;
    }

    $suffix = YN_CID_SEPARATOR . str_pad((string) $number, YN_CID_DIGITS, '0', STR_PAD_LEFT);
    $like = '%' . $suffix;
    $stmt = $conn->prepare('SELECT cid FROM customers WHERE cid LIKE ? AND id <> ?');
    $stmt->bind_param('si', $like, $exceptCustomerId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_NUM);
    $stmt->close();
    foreach ($rows as [$cid]) {
        if (yn_cid_number(yn_cid_normalize($cid)) === $number) {
            return true;
        }
    }
    return false;
}

/** Catat CID ke registry. Lempar RuntimeException jika CID pernah terbit. */
function yn_cid_register(mysqli $conn, string $cid, int $customerId, string $note): void
{
    $number = yn_cid_number($cid);
    $note = mb_substr($note, 0, 255);
    try {
        $stmt = $conn->prepare('INSERT INTO cid_registry (cid, number, customer_id, note) VALUES (?, ?, ?, ?)');
        $stmt->bind_param('siis', $cid, $number, $customerId, $note);
        $stmt->execute();
        $stmt->close();
    } catch (mysqli_sql_exception $ex) {
        if ((int) $ex->getCode() === 1062) {
            throw new RuntimeException('CID ' . $cid . ' sudah pernah digunakan.', 1062, $ex);
        }
        throw $ex;
    }
}

/* ======================== GENERATE CID ======================== */

/**
 * Terbitkan CID untuk satu pelanggan dan simpan ke customers.cid
 * (sekaligus customers.cid_category_id).
 *
 * Kategori: customers.cid_category_id jika sudah diisi, selain itu kategori bawaan.
 *
 * WAJIB dipanggil DI DALAM transaksi milik pemanggil (begin_transaction
 * sudah jalan), tepat setelah INSERT ke customers. Contoh: register.php.
 * Kalau transaksi di-rollback, nomor ikut batal (tidak pernah terpakai).
 *
 * - Jika pelanggan sudah punya CID valid → CID lama dikembalikan (tidak berubah).
 * - Jika customers.cid berisi nilai lama yang formatnya tidak valid → diganti,
 *   dan nilai lama dicatat di cid_registry.note.
 *
 * @return string CID yang tersimpan, contoh "YH4000000101"
 */
function yn_cid_issue(mysqli $conn, int $customerId, string $note = 'otomatis'): string
{
    if ($customerId <= 0) {
        throw new InvalidArgumentException('ID customer tidak valid.');
    }

    return yn_cid_strict(function () use ($conn, $customerId, $note): string {

        // Kunci baris pelanggan agar tidak diproses dua kali bersamaan
        $stmt = $conn->prepare('SELECT cid, cid_category_id FROM customers WHERE id = ? LIMIT 1 FOR UPDATE');
        $stmt->bind_param('i', $customerId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            throw new RuntimeException('Customer #' . $customerId . ' tidak ditemukan.');
        }

        $current = yn_cid_normalize($row['cid'] ?? '');
        if (yn_cid_is_valid($current)) {
            return $current; // CID tidak pernah diubah oleh generator
        }
        if ($current !== '') {
            $note .= '; cid lama: ' . $current;
        }

        $category = yn_cid_category($conn, isset($row['cid_category_id']) ? (int) $row['cid_category_id'] : null);

        for ($attempt = 0; $attempt < 25; $attempt++) {

            $number = yn_cid_next_number($conn);
            if (yn_cid_number_taken($conn, $number)) {
                continue; // nomor sudah pernah dipakai → ambil berikutnya
            }

            $cid = yn_cid_format($category['kode'], $number);
            try {
                yn_cid_register($conn, $cid, $customerId, $note);
            } catch (RuntimeException $ex) {
                if ($ex->getCode() === 1062) {
                    continue;
                }
                throw $ex;
            }

            $upd = $conn->prepare('UPDATE customers SET cid = ?, cid_category_id = ? WHERE id = ?');
            $upd->bind_param('sii', $cid, $category['id'], $customerId);
            $upd->execute();
            $upd->close();

            return $cid;
        }

        throw new RuntimeException('Gagal membuat CID unik setelah beberapa percobaan.');
    });
}

/**
 * Versi mandiri: membuka dan menutup transaksinya sendiri.
 * Pakai di halaman admin yang INSERT customers-nya TIDAK di dalam transaksi.
 * Isi customers.cid_category_id dulu jika ingin kategori selain bawaan.
 * JANGAN dipanggil ketika transaksi lain sedang berjalan
 * (begin_transaction di MySQL akan meng-commit transaksi yang sedang terbuka).
 */
function yn_cid_assign(mysqli $conn, int $customerId, string $note = 'otomatis'): string
{
    return yn_cid_strict(function () use ($conn, $customerId, $note): string {
        $conn->begin_transaction();
        try {
            $cid = yn_cid_issue($conn, $customerId, $note);
            $conn->commit();
            return $cid;
        } catch (Throwable $ex) {
            $conn->rollback();
            throw $ex;
        }
    });
}

/* ======================== PERUBAHAN CID OLEH ADMIN ======================== */

/**
 * Pindah kategori pelanggan (khusus admin). Prefix CID ikut berubah,
 * NOMOR TETAP. Contoh: YH4000000101 → CG4000000101.
 * CID lama tetap tercatat di registry dan tidak bisa dipakai pelanggan lain.
 *
 * Pemanggil WAJIB memastikan user yang login ber-role admin.
 */
function yn_cid_change_category(mysqli $conn, int $customerId, int $categoryId, int $adminUserId, string $reason): string
{
    return yn_cid_strict(function () use ($conn, $customerId, $categoryId, $adminUserId, $reason): string {
        $stmt = $conn->prepare('SELECT cid FROM customers WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $customerId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            throw new RuntimeException('Pelanggan tidak ditemukan.');
        }
        $number = yn_cid_number(yn_cid_normalize($row['cid'] ?? ''));
        if ($number === 0) {
            throw new RuntimeException('Pelanggan belum punya CID. Gunakan yn_cid_assign() terlebih dahulu.');
        }

        $category = yn_cid_category($conn, $categoryId);
        return yn_cid_admin_change($conn, $customerId, yn_cid_format($category['kode'], $number), $adminUserId, $reason);
    });
}

/**
 * Satu-satunya jalur resmi untuk mengganti CID (khusus administrator).
 * - Format & kode kategori divalidasi.
 * - Nomor tidak boleh milik pelanggan lain; CID baru harus belum pernah terbit.
 * - CID lama tetap tercatat di registry → tidak akan pernah dipakai ulang.
 * - customers.cid_category_id ikut disesuaikan dengan prefix CID baru.
 * - Membuka transaksinya sendiri; jangan dipanggil di dalam transaksi lain.
 *
 * Pemanggil WAJIB memastikan user yang login ber-role admin.
 */
function yn_cid_admin_change(mysqli $conn, int $customerId, string $newCid, int $adminUserId, string $reason): string
{
    $newCid = yn_cid_normalize($newCid);
    $reason = trim($reason);

    if (!yn_cid_is_valid($newCid)) {
        throw new InvalidArgumentException('Format CID harus kode kategori + 4 + 9 digit angka, contoh YH4000000101.');
    }
    if ($reason === '') {
        throw new InvalidArgumentException('Alasan perubahan CID wajib diisi.');
    }

    return yn_cid_strict(function () use ($conn, $customerId, $newCid, $adminUserId, $reason): string {
        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare('SELECT cid FROM customers WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->bind_param('i', $customerId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row) {
                throw new RuntimeException('Pelanggan tidak ditemukan.');
            }
            $oldCid = yn_cid_normalize($row['cid'] ?? '');
            if ($oldCid === $newCid) {
                $conn->commit();
                return $newCid;
            }

            // Kode kategori harus ada di cid_categories
            $code = yn_cid_category_code($newCid);
            $stmt = $conn->prepare('SELECT id FROM cid_categories WHERE kode_kategori = ? ORDER BY id LIMIT 1');
            $stmt->bind_param('s', $code);
            $stmt->execute();
            $categoryId = (int) ($stmt->get_result()->fetch_row()[0] ?? 0);
            $stmt->close();
            if ($categoryId === 0) {
                throw new RuntimeException('Kode kategori "' . $code . '" tidak terdaftar di cid_categories.');
            }

            $number = yn_cid_number($newCid);
            if (yn_cid_number_taken($conn, $number, $customerId)) {
                throw new RuntimeException('Nomor ' . substr($newCid, -YN_CID_DIGITS) . ' sudah pernah dipakai pelanggan lain.');
            }

            yn_cid_register(
                $conn,
                $newCid,
                $customerId,
                'diubah admin #' . $adminUserId . ' dari ' . ($oldCid !== '' ? $oldCid : '-') . ': ' . $reason
            );

            // Supaya generator tidak menabrak nomor yang dipilih manual
            $seq = $conn->prepare('UPDATE cid_sequence SET last_number = GREATEST(last_number, ?) WHERE id = 1');
            $seq->bind_param('i', $number);
            $seq->execute();
            $seq->close();

            // Izin khusus untuk trigger pelindung CID (database/cid_triggers.sql)
            $conn->query('SET @yn_allow_cid_change = 1');
            try {
                $upd = $conn->prepare('UPDATE customers SET cid = ?, cid_category_id = ? WHERE id = ?');
                $upd->bind_param('sii', $newCid, $categoryId, $customerId);
                $upd->execute();
                $upd->close();
            } finally {
                $conn->query('SET @yn_allow_cid_change = 0');
            }

            $conn->commit();
            return $newCid;

        } catch (Throwable $ex) {
            $conn->rollback();
            throw $ex;
        }
    });
}

/* ======================== PENCARIAN ======================== */

/**
 * Pola LIKE untuk mencari CID dari input bebas.
 * "000101" → "%000101%", "yh4-0000" → "%YH40000%"
 * Pakai bersama: WHERE c.cid LIKE ?
 */
function yn_cid_like_pattern(string $query): string
{
    $q = yn_cid_normalize($query);
    $q = addcslashes($q, '%_\\');
    return '%' . $q . '%';
}