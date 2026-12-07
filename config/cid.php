<?php

/*
|--------------------------------------------------------------------------
| CID (Customer ID) YESNET
|--------------------------------------------------------------------------
| Format : YH4 + 9 digit angka  → total 12 karakter
| Contoh : YH4000000101, YH4000000102, ...
|
| Prinsip:
| - customers.id tetap PRIMARY KEY internal. Semua relasi (tagihan,
|   pembayaran, complaint, dll.) TIDAK diubah dan tetap memakai customers.id.
| - customers.cid adalah identitas PUBLIK pelanggan (yang ditampilkan).
| - Nomor diambil dari tabel `cid_sequence` (counter yang hanya naik),
|   dikunci dengan SELECT ... FOR UPDATE di dalam transaksi, sehingga dua
|   pendaftaran bersamaan tidak mungkin mendapat nomor yang sama.
| - Setiap CID yang pernah diterbitkan dicatat di `cid_registry`
|   (PRIMARY KEY cid). CID tidak pernah diberikan ulang, termasuk jika
|   pelanggan dihapus.
| - CID bukan turunan langsung dari customers.id.
|
| Tabel `cid_sequence` dan `cid_registry` dibuat oleh database/cid_migration.sql.
*/

const YN_CID_PREFIX  = 'YH4';
const YN_CID_DIGITS  = 9;
const YN_CID_MAX     = 999999999;
const YN_CID_PATTERN = '/^YH4[0-9]{9}$/';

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

/** Ubah nomor urut menjadi CID. 101 → YH4000000101 */
function yn_cid_format(int $number): string
{
    if ($number < 1 || $number > YN_CID_MAX) {
        throw new RangeException('Nomor CID di luar jangkauan: ' . $number);
    }
    return YN_CID_PREFIX . str_pad((string) $number, YN_CID_DIGITS, '0', STR_PAD_LEFT);
}

/** Ambil nomor urut dari CID. YH4000000101 → 101 (0 jika tidak valid). */
function yn_cid_number(?string $cid): int
{
    return yn_cid_is_valid($cid) ? (int) substr((string) $cid, strlen(YN_CID_PREFIX)) : 0;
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

/** Ambil nomor berikutnya dari counter. WAJIB dipanggil di dalam transaksi. */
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

/* ======================== GENERATE CID ======================== */

/**
 * Terbitkan CID untuk satu pelanggan dan simpan ke customers.cid.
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
        $stmt = $conn->prepare('SELECT cid FROM customers WHERE id = ? LIMIT 1 FOR UPDATE');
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
        $note = mb_substr($note, 0, 255);

        for ($attempt = 0; $attempt < 25; $attempt++) {

            $cid = yn_cid_format(yn_cid_next_number($conn));

            // Lewati nomor yang (karena input manual lama) sudah dipakai pelanggan lain
            $check = $conn->prepare('SELECT id FROM customers WHERE cid = ? LIMIT 1');
            $check->bind_param('s', $cid);
            $check->execute();
            $taken = (bool) $check->get_result()->fetch_row();
            $check->close();
            if ($taken) {
                continue;
            }

            // Catat di registry. PRIMARY KEY menjamin CID tidak pernah terbit dua kali.
            try {
                $reg = $conn->prepare('INSERT INTO cid_registry (cid, customer_id, note) VALUES (?, ?, ?)');
                $reg->bind_param('sis', $cid, $customerId, $note);
                $reg->execute();
                $reg->close();
            } catch (mysqli_sql_exception $ex) {
                if ((int) $ex->getCode() === 1062) {
                    continue; // pernah terbit sebelumnya → ambil nomor berikutnya
                }
                throw $ex;
            }

            $upd = $conn->prepare('UPDATE customers SET cid = ? WHERE id = ?');
            $upd->bind_param('si', $cid, $customerId);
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
 * Satu-satunya jalur resmi untuk mengganti CID (khusus administrator).
 * - Format baru divalidasi.
 * - CID baru harus belum pernah terbit (dicek ke cid_registry).
 * - CID lama tetap tercatat di registry → tidak akan pernah dipakai ulang.
 * - Membuka transaksinya sendiri; jangan dipanggil di dalam transaksi lain.
 *
 * Pemanggil WAJIB memastikan user yang login ber-role admin.
 */
function yn_cid_admin_change(mysqli $conn, int $customerId, string $newCid, int $adminUserId, string $reason): string
{
    $newCid = yn_cid_normalize($newCid);
    $reason = trim($reason);

    if (!yn_cid_is_valid($newCid)) {
        throw new InvalidArgumentException('Format CID harus YH4 diikuti 9 digit angka.');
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

            $note = mb_substr(
                'diubah admin #' . $adminUserId . ' dari ' . ($oldCid !== '' ? $oldCid : '-') . ': ' . $reason,
                0,
                255
            );

            try {
                $reg = $conn->prepare('INSERT INTO cid_registry (cid, customer_id, note) VALUES (?, ?, ?)');
                $reg->bind_param('sis', $newCid, $customerId, $note);
                $reg->execute();
                $reg->close();
            } catch (mysqli_sql_exception $ex) {
                if ((int) $ex->getCode() === 1062) {
                    throw new RuntimeException('CID ' . $newCid . ' sudah pernah digunakan dan tidak boleh dipakai ulang.');
                }
                throw $ex;
            }

            // Supaya generator tidak menabrak nomor yang dipilih manual
            $number = yn_cid_number($newCid);
            $seq = $conn->prepare('UPDATE cid_sequence SET last_number = GREATEST(last_number, ?) WHERE id = 1');
            $seq->bind_param('i', $number);
            $seq->execute();
            $seq->close();

            // Izin khusus untuk trigger pelindung CID (database/cid_triggers.sql)
            $conn->query('SET @yn_allow_cid_change = 1');
            try {
                $upd = $conn->prepare('UPDATE customers SET cid = ? WHERE id = ?');
                $upd->bind_param('si', $newCid, $customerId);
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