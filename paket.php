<?php
/**
 * YESNET - Daftar Paket Internet
 * Database: paket_wifi
 * Kolom: id, nama_paket, speed_mbps, harga, wilayah, status, created_at
 *
 * Alur: biodata.php -> coverage.php -> coverage_hasil.php -> paket.php
 *        -> detail_paket.php -> pembayaran.php -> dashboard
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__ . '/config/database.php';

/* =========================================================
   HELPER
========================================================= */

if (!function_exists('e')) {
    function e($value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('rupiah')) {
    function rupiah($nominal): string
    {
        return 'Rp ' . number_format((float)$nominal, 0, ',', '.');
    }
}

function statusPaket($status): array
{
    $value = strtolower(trim((string)$status));

    if (in_array($value, ['aktif', 'active', 'tersedia', 'available', '1'], true)) {
        return ['label' => 'Aktif', 'class' => 'status-active'];
    }

    if (in_array($value, ['nonaktif', 'non-aktif', 'inactive', 'tidak aktif', '0'], true)) {
        return ['label' => 'Nonaktif', 'class' => 'status-inactive'];
    }

    if ($value === '') {
        return ['label' => 'Status belum diatur', 'class' => 'status-unknown'];
    }

    return ['label' => ucwords($value), 'class' => 'status-unknown'];
}

/**
 * Normalisasi nilai wilayah database.
 * JATIM, SURABAYA, SIDOARJO, dan JAWA TIMUR dianggap satu wilayah.
 */
function normalisasiWilayah($wilayah): string
{
    $value = strtoupper(trim((string)$wilayah));

    if (in_array($value, [
        'JATIM',
        'JAWA TIMUR',
        'SURABAYA',
        'KOTA SURABAYA',
        'SIDOARJO'
    ], true)) {
        return 'surabaya';
    }

    if (in_array($value, ['JAKARTA', 'DKI JAKARTA'], true)) {
        return 'jakarta';
    }

    return '';
}

function formatWilayahPaket($wilayah): string
{
    $region = normalisasiWilayah($wilayah);

    if ($region === 'jakarta') {
        return 'Jakarta';
    }

    if ($region === 'surabaya') {
        return 'Jawa Timur';
    }

    return trim((string)$wilayah) !== ''
        ? ucwords(strtolower(trim((string)$wilayah)))
        : 'Wilayah belum ditentukan';
}

function wilayahUntukUrl($wilayah): string
{
    $region = normalisasiWilayah($wilayah);

    if ($region !== '') {
        return $region;
    }

    return strtolower(trim((string)$wilayah));
}

/* =========================================================
   SERI PAKET YANG DITAMPILKAN (urut dari yang terkecil)
   Paket dengan nama lain di database TIDAK ditampilkan
   (termasuk "Murah Meriah", sengaja tidak ditampilkan).
========================================================= */

const PAKET_SERI = [
    'yesfun'   => ['nama' => 'YES Fun',    'tagline' => 'Pas untuk browsing, chat & media sosial',      'perangkat' => '1–3 perangkat',  'icon' => 'bi-emoji-smile'],
    'yesplus'   => ['nama' => 'YES Plus',   'tagline' => 'Streaming HD lancar untuk keluarga kecil',     'perangkat' => '3–5 perangkat',  'icon' => 'bi-play-circle'],
    'yesmax'    => ['nama' => 'YES Max',    'tagline' => 'Streaming 4K, kerja & sekolah dari rumah',     'perangkat' => '5–8 perangkat',  'icon' => 'bi-tv'],
    'yespower'  => ['nama' => 'YES Power',  'tagline' => 'Gaming online & keluarga besar tanpa rebutan', 'perangkat' => '8–12 perangkat', 'icon' => 'bi-controller'],
    'yesgalaxy' => ['nama' => 'YES Galaxy', 'tagline' => 'Kecepatan maksimal untuk kebutuhan berat',     'perangkat' => '12+ perangkat',  'icon' => 'bi-rocket-takeoff'],
];

/* Paket yang diberi label "Paling Populer" */
const PAKET_POPULER = 'yesplus';

function kunciPaket($nama): string
{
    return strtolower(preg_replace('/[^a-z0-9]/i', '', (string)$nama));
}

function infoPaket($nama): array
{
    $key = kunciPaket($nama);
    $info = PAKET_SERI[$key] ?? [
        'nama' => ucwords((string)$nama),
        'tagline' => 'Paket internet YESNET',
        'perangkat' => '',
        'icon' => 'bi-wifi',
    ];
    $info['populer'] = $key === PAKET_POPULER;
    return $info;
}

function formatKecepatan(int $mbps): array
{
    if ($mbps >= 1000 && $mbps % 1000 === 0) {
        return [number_format($mbps / 1000, 0, ',', '.'), 'Gbps'];
    }
    return [number_format($mbps, 0, ',', '.'), 'Mbps'];
}

/* =========================================================
   PILIH WILAYAH
========================================================= */

/*
 * Wilayah pelanggan (dikunci; pelanggan tidak bisa melihat paket wilayah lain):
 *   1. hasil cek coverage   -> $_SESSION['flow']['wilayah']
 *   2. biodata pelanggan    -> calon_pelanggan.wilayah / alamat di tabel customers
 * Nilai internal: 'jakarta' atau 'surabaya' (= Jawa Timur, paket JATIM).
 * Pengunjung yang belum isi biodata / cek coverage tetap bisa memilih wilayah.
 */
function deteksiWilayahTeks(string $teks): string
{
    $t = strtolower($teks);
    if (strpos($t, 'jakarta') !== false) {
        return 'jakarta';
    }
    foreach (['jawa timur', 'jatim', 'surabaya', 'sidoarjo', 'gresik', 'mojokerto', 'pasuruan', 'malang'] as $kata) {
        if (strpos($t, $kata) !== false) {
            return 'surabaya';
        }
    }
    return '';
}

$wilayahPelanggan = strtolower(trim((string)($_SESSION['flow']['wilayah'] ?? '')));
if (!in_array($wilayahPelanggan, ['jakarta', 'surabaya'], true)) {
    $wilayahPelanggan = '';
}

if ($wilayahPelanggan === '') {
    $idUserWilayah = (int)($_SESSION['flow_user_id'] ?? 0);
    if ($idUserWilayah <= 0 && strtolower((string)($_SESSION['role'] ?? '')) === 'customer') {
        $idUserWilayah = (int)($_SESSION['user_id'] ?? 0);
    }
    if ($idUserWilayah > 0) {
        try {
            /* Dari biodata (calon_pelanggan.wilayah: 'jakarta' / 'surabaya') */
            $stmt = $conn->prepare('SELECT wilayah, kota, provinsi FROM calon_pelanggan WHERE user_id = ? ORDER BY id DESC LIMIT 1');
            $stmt->bind_param('i', $idUserWilayah);
            $stmt->execute();
            $rowWil = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($rowWil) {
                $wilayahPelanggan = deteksiWilayahTeks((string)($rowWil['wilayah'] ?? ''))
                    ?: deteksiWilayahTeks(($rowWil['kota'] ?? '') . ' ' . ($rowWil['provinsi'] ?? ''));
            }
        } catch (Throwable $ex) {
            error_log('Paket: wilayah calon_pelanggan tidak terbaca: ' . $ex->getMessage());
        }
        if ($wilayahPelanggan === '') {
            try {
                /* Cadangan: alamat di tabel customers */
                $stmt = $conn->prepare('SELECT alamat FROM customers WHERE user_id = ? LIMIT 1');
                $stmt->bind_param('i', $idUserWilayah);
                $stmt->execute();
                $rowCust = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $wilayahPelanggan = deteksiWilayahTeks((string)($rowCust['alamat'] ?? ''));
            } catch (Throwable $ex) {
                error_log('Paket: alamat customer tidak terbaca: ' . $ex->getMessage());
            }
        }
    }
}

$wilayahTerkunci = $wilayahPelanggan !== '';
$wilayahCoverage = $wilayahPelanggan; /* nama lama, dipakai di bawah */

if ($wilayahTerkunci) {
    /* ?wilayah=... di alamat diabaikan: selalu wilayah pelanggan */
    $wilayahDipilih = $wilayahPelanggan;
} else {
    $wilayahInput = $_GET['wilayah'] ?? '';
    $wilayahDipilih = is_string($wilayahInput) ? strtolower(trim($wilayahInput)) : '';
    if (!in_array($wilayahDipilih, ['jakarta', 'surabaya'], true)) {
        $wilayahDipilih = 'jakarta';
    }
}

$wilayahDb = $wilayahDipilih === 'jakarta' ? 'JAKARTA' : 'JATIM';
$wilayahLabel = $wilayahDipilih === 'jakarta' ? 'Jakarta' : 'Jawa Timur';

$modeCoverage = (string)($_GET['mode'] ?? '') === 'coverage';
$modeQuery = $modeCoverage ? '&mode=coverage' : '';

/* =========================================================
   DATA COVERAGE DARI SESSION
========================================================= */

$coverageFlow = $modeCoverage && !empty($_SESSION['flow']['tersedia']);

$flowAlamat = $coverageFlow
    ? trim((string)($_SESSION['flow']['alamat'] ?? ''))
    : '';

$flowOdp = $coverageFlow
    ? trim((string)($_SESSION['flow']['odp'] ?? ''))
    : '';

$flowJarak = (
    $coverageFlow &&
    isset($_SESSION['flow']['jarak']) &&
    is_numeric($_SESSION['flow']['jarak'])
) ? (float)$_SESSION['flow']['jarak'] : null;

/* =========================================================
   AMBIL PAKET BERDASARKAN WILAYAH
========================================================= */

$packages = [];
$loadError = false;
$errorMessage = '';

try {
    if ($wilayahDipilih === 'jakarta') {
        $wilayahAlias = ['JAKARTA', 'DKI JAKARTA'];
    } else {
        $wilayahAlias = [
            'JATIM',
            'JAWA TIMUR',
            'SURABAYA',
            'KOTA SURABAYA',
            'SIDOARJO'
        ];
    }

    $placeholders = implode(',', array_fill(0, count($wilayahAlias), '?'));

    $namaSeri = array_keys(PAKET_SERI);
    $namaPlaceholders = implode(',', array_fill(0, count($namaSeri), '?'));

    $sql = "
        SELECT
            id,
            nama_paket,
            speed_mbps,
            harga,
            wilayah,
            status,
            created_at
        FROM paket_wifi
        WHERE UPPER(TRIM(COALESCE(wilayah, ''))) IN ($placeholders)
          AND LOWER(REPLACE(TRIM(COALESCE(nama_paket, '')), ' ', '')) IN ($namaPlaceholders)
        ORDER BY
            FIELD(LOWER(REPLACE(TRIM(COALESCE(nama_paket, '')), ' ', '')), $namaPlaceholders),
            harga ASC,
            id ASC
    ";

    $stmt = $conn->prepare($sql);

    $params = array_merge($wilayahAlias, $namaSeri, $namaSeri);
    $types = str_repeat('s', count($params));
    $stmt->bind_param($types, ...$params);

    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $packages[] = $row;
    }

    $stmt->close();

} catch (Throwable $ex) {
    error_log('Paket YESNET gagal dimuat: ' . $ex->getMessage());

    $loadError = true;
    $errorMessage = 'Terjadi kesalahan saat mengambil data paket dari database.';
}

$totalPackages = count($packages);


/* =========================================================
   TOMBOL KEMBALI
   Dari alur cek coverage -> kembali ke hasil coverage.
   Selain itu -> kembali ke beranda.
========================================================= */
$backUrl = ($modeCoverage && !empty($_SESSION['flow']['alamat']))
    ? 'coverage_hasil.php'
    : 'index.php';

?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="description" content="Daftar paket internet YESNET berdasarkan wilayah pemasangan.">
    <meta name="theme-color" content="#071a36">
    <meta name="color-scheme" content="light dark">

    <title>Paket Internet | YESNET</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <script>
    /* Tema terang/gelap: sama dengan biodata.php & coverage.php (localStorage 'yn-theme'). */
    (function () {
        var t = null;
        try { t = localStorage.getItem('yn-theme'); } catch (e) {}
        if (t !== 'light' && t !== 'dark') {
            t = (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light';
        }
        document.documentElement.setAttribute('data-theme', t);
    })();
    </script>

    <style>
        /* =====================================================
           WARNA (terang & gelap)
        ===================================================== */
        :root {
            color-scheme: light;
            --brand-1: #103b73;
            --brand-2: #14528d;
            --brand-3: #bd2035;
            --grad: linear-gradient(115deg, var(--brand-1), var(--brand-2) 68%, var(--brand-3));
            --bg: #eef3fb;
            --bg-dot: rgba(16, 59, 115, .07);
            --surface: #ffffff;
            --surface-2: #f4f7fd;
            --ink: #0f1f3d;
            --muted: #5b6b8c;
            --line: #dbe4f3;
            --accent: #1d4ed8;
            --accent-soft: #e8f0fd;
            --ok: #067647;
            --ok-bg: #ecfdf3;
            --ok-line: #abefc6;
            --warn: #93370d;
            --warn-bg: #fffaf0;
            --warn-line: #fedf89;
            --shadow: 0 1px 2px rgba(15, 42, 107, .05), 0 22px 50px -26px rgba(15, 42, 107, .3);
            --hero-ink: #0f1f3d;
            --hero-muted: #5b6b8c;
            --hero-bg:
                radial-gradient(60% 80% at 15% 0%, rgba(37, 99, 235, .16), transparent 60%),
                radial-gradient(50% 70% at 90% 10%, rgba(189, 32, 53, .10), transparent 60%);
        }
        [data-theme="dark"] {
            color-scheme: dark;
            --bg: #070d1a;
            --bg-dot: rgba(148, 178, 255, .06);
            --surface: #0f182b;
            --surface-2: #142039;
            --ink: #e7eefb;
            --muted: #95a4c2;
            --line: #22304d;
            --accent: #8ab6ff;
            --accent-soft: rgba(127, 176, 255, .12);
            --ok: #6ce9a6;
            --ok-bg: rgba(18, 183, 106, .1);
            --ok-line: rgba(18, 183, 106, .35);
            --warn: #fec84b;
            --warn-bg: rgba(247, 144, 9, .1);
            --warn-line: rgba(247, 144, 9, .35);
            --shadow: 0 1px 2px rgba(0, 0, 0, .4), 0 26px 60px -30px rgba(0, 0, 0, .85);
            --hero-ink: #ffffff;
            --hero-muted: #b3c0d8;
            --hero-bg:
                radial-gradient(60% 80% at 15% 0%, rgba(59, 130, 246, .25), transparent 60%),
                radial-gradient(50% 70% at 90% 10%, rgba(225, 29, 72, .16), transparent 60%);
        }

        /* =====================================================
           DASAR
        ===================================================== */
        *, *::before, *::after { box-sizing: border-box; }
        html { -webkit-text-size-adjust: 100%; scroll-behavior: smooth; }
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            font-family: "Plus Jakarta Sans", system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            color: var(--ink);
            line-height: 1.55;
            background:
                radial-gradient(circle at 1px 1px, var(--bg-dot) 1px, transparent 0) 0 0 / 22px 22px,
                var(--bg);
            transition: background-color .3s, color .3s;
        }
        a { color: inherit; text-decoration: none; }
        :focus-visible { outline: 3px solid rgba(37, 99, 235, .45); outline-offset: 2px; }

        /* =====================================================
           NAVBAR: logo + tema + kembali
        ===================================================== */
        .pk-nav {
            position: sticky;
            top: 0;
            z-index: 50;
            background: rgba(7, 26, 54, .94);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
            border-bottom: 1px solid rgba(255, 255, 255, .08);
            padding-top: env(safe-area-inset-top, 0px);
        }
        [data-theme="dark"] .pk-nav { background: rgba(5, 11, 24, .9); }
        .pk-nav-in {
            max-width: 1200px;
            margin: 0 auto;
            padding: 12px 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
        }
        .pk-logo img {
            display: block;
            width: clamp(118px, 15vw, 146px);
            height: auto;
            max-height: 46px;
            padding: 4px 8px;
            border-radius: 10px;
            background: #fff;
            object-fit: contain;
        }
        .pk-nav-actions { display: flex; align-items: center; gap: 10px; }
        .pk-theme {
            width: 40px; height: 40px; flex: none; padding: 0;
            display: grid; place-items: center;
            border-radius: 50%;
            border: 1px solid rgba(255, 255, 255, .18);
            background: rgba(255, 255, 255, .08);
            color: #fff; font-size: 17px; cursor: pointer;
            transition: background .2s, transform .2s;
        }
        .pk-theme:hover { background: rgba(255, 255, 255, .18); transform: rotate(-12deg); }
        .pk-theme .t-sun { display: none; }
        [data-theme="dark"] .pk-theme .t-sun { display: inline; }
        [data-theme="dark"] .pk-theme .t-moon { display: none; }
        .pk-back {
            display: inline-flex; align-items: center; gap: 7px;
            padding: 9px 16px;
            border-radius: 999px;
            border: 1px solid rgba(255, 255, 255, .18);
            background: rgba(255, 255, 255, .08);
            color: #fff; font-size: 13.5px; font-weight: 700;
            transition: background .2s, border-color .2s;
        }
        .pk-back:hover { background: rgba(255, 255, 255, .18); border-color: rgba(255, 255, 255, .3); }

        /* =====================================================
           HERO
        ===================================================== */
        .pk-hero {
            padding: 64px 20px 34px;
            text-align: center;
            background: var(--hero-bg);
        }
        .pk-badge {
            display: inline-flex; align-items: center; gap: 8px;
            padding: 7px 14px;
            border-radius: 999px;
            background: var(--accent-soft);
            border: 1px solid color-mix(in srgb, var(--accent) 25%, transparent);
            color: var(--accent);
            font-size: 12px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase;
        }
        .pk-badge i.dot {
            width: 8px; height: 8px; border-radius: 50%;
            background: #12b76a; box-shadow: 0 0 0 4px rgba(18, 183, 106, .18);
        }
        .pk-hero h1 {
            max-width: 820px;
            margin: 18px auto 0;
            color: var(--hero-ink);
            font-size: clamp(34px, 5.6vw, 58px);
            line-height: 1.08;
            letter-spacing: -1.6px;
            font-weight: 800;
        }
        .pk-hero h1 span {
            background: linear-gradient(110deg, #3b82f6, #6d8bff 45%, #f0607a);
            -webkit-background-clip: text; background-clip: text; color: transparent;
        }
        .pk-hero p {
            max-width: 620px;
            margin: 16px auto 0;
            color: var(--hero-muted);
            font-size: 16px;
            line-height: 1.75;
        }

        /* =====================================================
           ISI
        ===================================================== */
        .pk-main { flex: 1; }
        .package-section { max-width: 1200px; margin: 0 auto; padding: 18px 20px 90px; }

        /* Pilih wilayah */
        .region-picker { display: flex; flex-direction: column; align-items: center; margin: 0 auto 36px; text-align: center; }
        .region-picker-title { display: flex; align-items: center; gap: 8px; margin-bottom: 12px; font-size: 14px; font-weight: 800; }
        .region-picker-title i { color: var(--accent); }
        .region-options {
            display: inline-flex; gap: 6px; padding: 5px;
            border-radius: 999px;
            background: var(--surface);
            border: 1px solid var(--line);
            box-shadow: var(--shadow);
        }
        .region-option {
            display: inline-flex; align-items: center; justify-content: center; gap: 8px;
            min-width: 130px; height: 42px; padding: 0 20px;
            border-radius: 999px;
            color: var(--muted); font-size: 13.5px; font-weight: 700;
            transition: background .2s, color .2s;
        }
        .region-option:not(.active):hover { background: var(--surface-2); color: var(--ink); }
        .region-option.active { background: var(--grad); color: #fff; box-shadow: 0 8px 18px -6px rgba(20, 82, 141, .6); }
        .region-hint { margin: 12px 0 0; color: var(--muted); font-size: 12.5px; }
        .region-hint strong { color: var(--ink); }

        /* Banner coverage */
        .cov-banner {
            display: flex; align-items: center; gap: 14px; flex-wrap: wrap;
            margin: 0 0 28px; padding: 16px 20px;
            border-radius: 16px;
            background: var(--ok-bg); border: 1px solid var(--ok-line); color: var(--ok);
        }
        .cov-banner > i { font-size: 22px; }
        .cov-banner div { flex: 1 1 260px; min-width: 0; }
        .cov-banner strong { display: block; font-size: 15px; }
        .cov-banner span { display: block; font-size: 13px; opacity: .9; overflow-wrap: anywhere; }
        .cov-banner a {
            font-size: 13px; font-weight: 700;
            padding: 8px 14px; border-radius: 999px;
            border: 1px solid currentColor; color: inherit;
        }
        .cov-banner.warn { background: var(--warn-bg); border-color: var(--warn-line); color: var(--warn); }

        /* Judul daftar */
        .package-heading { display: flex; align-items: flex-end; justify-content: space-between; gap: 16px; flex-wrap: wrap; margin-bottom: 26px; }
        .package-heading h2 { margin: 0 0 4px; font-size: 24px; letter-spacing: -.5px; }
        .package-heading p, .package-count { margin: 0; color: var(--muted); font-size: 14px; }
        .package-count strong { color: var(--ink); }

        /* Kartu paket */
        .package-grid { display: flex; flex-wrap: wrap; justify-content: center; gap: 24px; padding-top: 14px; }
        .package-card {
            position: relative;
            display: flex; flex-direction: column;
            flex: 0 1 calc((100% - 48px) / 3);
            min-width: 0;
            padding: 28px 26px 26px;
            background: var(--surface);
            border: 1px solid var(--line);
            border-radius: 24px;
            box-shadow: var(--shadow);
            transition: transform .25s, box-shadow .25s, border-color .25s;
            animation: cardIn .55s cubic-bezier(.2, .8, .2, 1) both;
        }
        .package-card:hover { transform: translateY(-5px); border-color: color-mix(in srgb, var(--accent) 40%, var(--line)); }
        .package-card:nth-child(2) { animation-delay: .06s; }
        .package-card:nth-child(3) { animation-delay: .12s; }
        .package-card:nth-child(4) { animation-delay: .18s; }
        .package-card:nth-child(5) { animation-delay: .24s; }
        .package-card:nth-child(6) { animation-delay: .30s; }
        @keyframes cardIn { from { opacity: 0; transform: translateY(18px); } to { opacity: 1; transform: none; } }

        .card-top { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 18px; }
        .package-icon {
            width: 52px; height: 52px;
            display: grid; place-items: center;
            border-radius: 15px;
            background: var(--accent-soft); color: var(--accent);
            font-size: 23px;
        }
        .package-region {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 6px 11px; border-radius: 999px;
            background: var(--surface-2); color: var(--muted);
            font-size: 12px; font-weight: 700;
        }
        .package-card h3 { margin: 0 0 6px; font-size: 24px; font-weight: 800; letter-spacing: -.5px; overflow-wrap: anywhere; }
        .tagline { margin: 0; min-height: 44px; color: var(--muted); font-size: 14px; line-height: 1.6; }

        .speed { display: flex; align-items: baseline; gap: 6px; margin: 18px 0 16px; }
        .speed strong { font-size: 52px; line-height: 1; font-weight: 800; letter-spacing: -2px; color: var(--ink); }
        .speed span { font-size: 16px; font-weight: 800; color: var(--accent); }

        .features { list-style: none; margin: 0 0 6px; padding: 0; display: grid; gap: 9px; }
        .features li { display: flex; align-items: center; gap: 9px; font-size: 13.5px; }
        .features i {
            flex: none; width: 22px; height: 22px;
            display: grid; place-items: center;
            border-radius: 50%;
            background: var(--accent-soft); color: var(--accent);
            font-size: 11px;
        }

        .price { display: flex; flex-direction: column; gap: 2px; margin: 18px 0 20px; padding-top: 18px; border-top: 1px dashed var(--line); }
        .price small { color: var(--muted); font-size: 12px; }
        .price strong { font-size: 27px; font-weight: 800; letter-spacing: -.5px; }
        .price span { color: var(--muted); font-size: 13px; }

        .choose-btn {
            position: relative; overflow: hidden;
            display: flex; align-items: center; justify-content: center; gap: 8px;
            width: 100%; margin-top: auto; padding: 14px;
            border-radius: 14px;
            border: 1.5px solid color-mix(in srgb, var(--accent) 45%, var(--line));
            background: var(--accent-soft); color: var(--accent);
            font-size: 14px; font-weight: 800;
            transition: background .2s, color .2s, border-color .2s, transform .15s;
        }
        .choose-btn:hover { background: var(--grad); border-color: transparent; color: #fff; }
        .choose-btn i { transition: transform .2s; }
        .choose-btn:hover i { transform: translateX(4px); }
        .choose-btn.disabled { background: var(--surface-2); border-color: var(--line); color: var(--muted); cursor: not-allowed; }
        .choose-btn.disabled:hover { background: var(--surface-2); color: var(--muted); }

        /* Kartu populer */
        .package-card.is-popular {
            border: 2px solid transparent;
            background:
                linear-gradient(var(--surface), var(--surface)) padding-box,
                var(--grad) border-box;
            box-shadow: 0 26px 60px -28px rgba(37, 99, 235, .55);
        }
        .package-card.is-popular .package-icon { background: var(--grad); color: #fff; }
        .package-card.is-popular .choose-btn { background: var(--grad); border-color: transparent; color: #fff; box-shadow: 0 12px 24px -12px rgba(20, 82, 141, .8); }
        .popular-ribbon {
            position: absolute; top: -14px; left: 50%; transform: translateX(-50%);
            display: inline-flex; align-items: center; gap: 6px;
            padding: 6px 14px; border-radius: 999px;
            background: var(--grad); color: #fff;
            font-size: 11.5px; font-weight: 800; letter-spacing: .3px; white-space: nowrap;
            box-shadow: 0 8px 18px -6px rgba(20, 82, 141, .7);
        }

        /* Kosong / error */
        .empty {
            padding: 70px 20px; text-align: center;
            background: var(--surface); border: 1px solid var(--line); border-radius: 22px;
            box-shadow: var(--shadow);
        }
        .empty > i { font-size: 48px; color: var(--muted); }
        .empty h2 { margin: 18px 0 8px; }
        .empty p { margin: 0; color: var(--muted); line-height: 1.7; }
        .retry-btn {
            display: inline-flex; margin-top: 20px; padding: 12px 24px;
            border-radius: 12px; background: var(--grad); color: #fff; font-weight: 800;
        }

        /* Footer */
        .pk-footer { background: #0a1d4d; color: #cdd8f2; text-align: center; padding: 32px 20px calc(32px + env(safe-area-inset-bottom, 0px)); font-size: 13px; }
        [data-theme="dark"] .pk-footer { background: #050b18; border-top: 1px solid var(--line); }
        .pk-footer img { display: inline-block; width: 120px; height: auto; padding: 4px 8px; border-radius: 10px; background: #fff; }
        .pk-footer p { margin: 10px 0 0; color: #9fb1d9; }

        /* =====================================================
           RESPONSIVE
        ===================================================== */
        @media (min-width: 1100px) {
            .package-grid.count-4 .package-card { flex-basis: calc((100% - 72px) / 4); padding: 26px 22px 22px; }
            .package-grid.count-4 .speed strong { font-size: 46px; }
        }
        @media (max-width: 900px) {
            .package-card { flex-basis: calc((100% - 24px) / 2); }
        }
        @media (max-width: 650px) {
            .pk-hero { padding: 44px 16px 24px; }
            .package-section { padding: 12px 14px 64px; }
            .package-card { flex-basis: 100%; padding: 24px 20px 22px; }
            .region-options { width: 100%; }
            .region-option { flex: 1; min-width: 0; padding: 0 12px; }
            .pk-back span { display: none; }
        }
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { animation: none !important; transition: none !important; }
        }
    </style>
</head>

<body>

<!-- ================= NAVBAR ================= -->
<header class="pk-nav">
    <div class="pk-nav-in">
        <a href="index.php" class="pk-logo" aria-label="YESNET beranda">
            <img src="logo-yesnet.png" alt="YESNET">
        </a>
        <div class="pk-nav-actions">
            <button type="button" class="pk-theme" id="pkTheme" aria-label="Ganti tema terang/gelap" title="Ganti tema">
                <i class="bi bi-moon-stars t-moon" aria-hidden="true"></i>
                <i class="bi bi-sun t-sun" aria-hidden="true"></i>
            </button>
            <a href="<?= e($backUrl) ?>" class="pk-back" id="pkBack">
                <i class="bi bi-arrow-left" aria-hidden="true"></i><span>Kembali</span>
            </a>
        </div>
    </div>
</header>

<main class="pk-main">

<!-- ================= HERO ================= -->
<section class="pk-hero">
    <span class="pk-badge"><i class="dot"></i> Paket Internet YESNET</span>
    <h1>Pilih Internet yang <span>Cocok Untukmu</span></h1>
    <p>Pilih paket internet sesuai kebutuhan rumah, bekerja, belajar, streaming, dan hiburan keluarga.</p>
</section>

<!-- ================= DAFTAR PAKET ================= -->
<section class="package-section" id="paket">

    <div class="region-picker">
        <?php if ($wilayahTerkunci): ?>
            <div class="region-picker-title">
                <i class="bi bi-geo-alt-fill"></i>
                <span>Wilayah pemasangan Anda</span>
            </div>
            <div class="region-options">
                <span class="region-option active" aria-current="true">
                    <i class="bi bi-geo-alt"></i><span><?= e($wilayahLabel) ?></span>
                </span>
            </div>
            <p class="region-hint">Paket di bawah ini khusus untuk alamat pemasangan Anda di wilayah <strong><?= e($wilayahLabel) ?></strong>.</p>
        <?php else: ?>
            <div class="region-picker-title">
                <i class="bi bi-geo-alt-fill"></i>
                <span>Pilih wilayah pemasangan</span>
            </div>
            <div class="region-options">
                <a href="paket.php?wilayah=jakarta<?= e($modeQuery) ?>#paket"
                   class="region-option <?= $wilayahDipilih === 'jakarta' ? 'active' : '' ?>"
                   aria-pressed="<?= $wilayahDipilih === 'jakarta' ? 'true' : 'false' ?>">
                    <i class="bi bi-geo-alt"></i><span>Jakarta</span>
                </a>
                <a href="paket.php?wilayah=surabaya<?= e($modeQuery) ?>#paket"
                   class="region-option <?= $wilayahDipilih === 'surabaya' ? 'active' : '' ?>"
                   aria-pressed="<?= $wilayahDipilih === 'surabaya' ? 'true' : 'false' ?>">
                    <i class="bi bi-geo-alt"></i><span>Jawa Timur</span>
                </a>
            </div>
            <p class="region-hint">Menampilkan paket khusus wilayah <strong><?= e($wilayahLabel) ?></strong>.</p>
        <?php endif; ?>
    </div>

    <?php if ($coverageFlow): ?>
        <div class="cov-banner" role="status">
            <i class="bi bi-geo-alt-fill"></i>
            <div>
                <strong>Jaringan tersedia di lokasi Anda</strong>
                <span>
                    <?= e($flowAlamat) ?>
                    <?php if ($flowOdp !== ''): ?>
                        · <?= e($flowOdp) ?>
                        <?php if ($flowJarak !== null): ?>
                            (<?= e(number_format($flowJarak * 1000, 0, ',', '.')) ?> m)
                        <?php endif; ?>
                    <?php endif; ?>
                </span>
            </div>
            <a href="coverage.php">Ganti alamat</a>
        </div>
    <?php elseif ($modeCoverage): ?>
        <div class="cov-banner warn" role="status">
            <i class="bi bi-exclamation-triangle-fill"></i>
            <div>
                <strong>Lokasi Anda belum dicek</strong>
                <span>Cek coverage terlebih dahulu agar ketersediaan jaringan di rumah dapat dipastikan.</span>
            </div>
            <a href="coverage.php">Cek coverage</a>
        </div>
    <?php endif; ?>

    <?php if ($loadError): ?>

        <div class="empty">
            <i class="bi bi-exclamation-circle"></i>
            <h2>Paket Belum Dapat Dimuat</h2>
            <p><?= e($errorMessage) ?> Periksa konfigurasi database dan nama tabel.</p>
            <a class="retry-btn" href="paket.php?wilayah=<?= e($wilayahDipilih) ?><?= e($modeQuery) ?>#paket">Muat Ulang</a>
        </div>

    <?php elseif ($totalPackages > 0): ?>

        <div class="package-heading">
            <div>
                <h2>Paket Internet <?= e($wilayahLabel) ?></h2>
                <p>Mulai dari paket hemat hingga paket tercepat. Pilih yang sesuai kebutuhan Anda.</p>
            </div>
            <div class="package-count">Total <strong><?= (int) $totalPackages ?> paket</strong></div>
        </div>

        <div class="package-grid count-<?= (int) $totalPackages ?>">
            <?php foreach ($packages as $package): ?>
                <?php
                    $packageId = (int) ($package['id'] ?? 0);
                    $packageName = trim((string) ($package['nama_paket'] ?? 'Paket Internet'));
                    $speed = (int) ($package['speed_mbps'] ?? 0);
                    $harga = (float) ($package['harga'] ?? 0);
                    $wilayahLabelPaket = formatWilayahPaket(trim((string) ($package['wilayah'] ?? '')));
                    $statusInfo = statusPaket($package['status'] ?? '');

                    /* Tombol pilih paket -> detail_paket.php (hanya ID; data diambil ulang di sana). */
                    $pilihPaketUrl = 'detail_paket.php?id=' . $packageId;
                    $bisaDipilih = $packageId > 0 && $statusInfo['class'] === 'status-active';

                    $info = infoPaket($packageName);
                    [$speedNum, $speedUnit] = formatKecepatan($speed);
                ?>
                <article class="package-card<?= $info['populer'] ? ' is-popular' : '' ?>">

                    <?php if ($info['populer']): ?>
                        <div class="popular-ribbon"><i class="bi bi-star-fill"></i> Paling Populer</div>
                    <?php endif; ?>

                    <div class="card-top">
                        <div class="package-icon"><i class="bi <?= e($info['icon']) ?>"></i></div>
                        <span class="package-region"><i class="bi bi-geo-alt"></i> <?= e($wilayahLabelPaket) ?></span>
                    </div>

                    <h3><?= e($info['nama']) ?></h3>
                    <p class="tagline"><?= e($info['tagline']) ?></p>

                    <div class="speed">
                        <strong><?= e($speedNum) ?></strong>
                        <span><?= e($speedUnit) ?></span>
                    </div>

                    <ul class="features">
                        <li><i class="bi bi-lightning-charge-fill"></i> Kecepatan hingga <?= e($speedNum . ' ' . $speedUnit) ?></li>
                        <?php if ($info['perangkat'] !== ''): ?>
                            <li><i class="bi bi-phone-fill"></i> Ideal untuk <?= e($info['perangkat']) ?></li>
                        <?php endif; ?>
                        <li><i class="bi bi-wifi"></i> Internet fiber YESNET</li>
                    </ul>

                    <div class="price">
                        <small>Harga langganan</small>
                        <div><strong><?= e(rupiah($harga)) ?></strong> <span>/bulan</span></div>
                    </div>

                    <?php if ($bisaDipilih): ?>
                        <a href="<?= e($pilihPaketUrl) ?>" class="choose-btn">
                            Pilih <?= e($info['nama']) ?> <i class="bi bi-arrow-right"></i>
                        </a>
                    <?php else: ?>
                        <span class="choose-btn disabled" aria-disabled="true">
                            <?= $packageId <= 0 ? 'ID Paket Tidak Valid' : 'Paket Tidak Aktif' ?>
                        </span>
                    <?php endif; ?>

                </article>
            <?php endforeach; ?>
        </div>

    <?php else: ?>

        <div class="empty">
            <i class="bi bi-wifi-off"></i>
            <h2>Paket <?= e($wilayahLabel) ?> Belum Tersedia</h2>
            <p>Belum ada paket internet untuk wilayah <strong><?= e($wilayahLabel) ?></strong> di database YESNET.</p>
        </div>

    <?php endif; ?>

</section>
</main>

<!-- ================= FOOTER ================= -->
<footer class="pk-footer">
    <img src="logo-yesnet.png" alt="YESNET">
    <p>Internet cepat dan stabil untuk kebutuhanmu.</p>
    <p>&copy; <?= date('Y') ?> YESNET. All Rights Reserved.</p>
</footer>

<script>
(function () {
    /* Tombol tema terang/gelap */
    var btn = document.getElementById('pkTheme');
    var root = document.documentElement;
    function sync() {
        var dark = root.getAttribute('data-theme') === 'dark';
        if (btn) {
            btn.setAttribute('aria-pressed', dark ? 'true' : 'false');
            btn.setAttribute('aria-label', dark ? 'Aktifkan tema terang' : 'Aktifkan tema gelap');
        }
        var meta = document.querySelector('meta[name="theme-color"]');
        if (meta) { meta.setAttribute('content', dark ? '#050b18' : '#071a36'); }
    }
    if (btn) {
        btn.addEventListener('click', function () {
            var next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
            root.setAttribute('data-theme', next);
            try { localStorage.setItem('yn-theme', next); } catch (e) {}
            sync();
        });
    }
    sync();
})();
</script>

</body>
</html>