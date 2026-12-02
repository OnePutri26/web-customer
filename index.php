<?php
/* Config dimuat lebih dulu: biasanya sudah memulai session & koneksi database ($conn). */
$cfgFile = __DIR__ . '/config/app.php';
if (is_file($cfgFile)) {
    require_once $cfgFile;
}
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/*
 * Cadangan helper. Fungsi asli dari config/app.php SELALU dipakai jika ada;
 * versi di bawah hanya aktif bila config belum memuatnya, supaya halaman tidak error.
 */
if (!function_exists('rupiah')) {
    function rupiah($v): string { return 'Rp' . number_format((float) $v, 0, ',', '.'); }
}
if (!function_exists('packagePriceDetails')) {
    function packagePriceDetails(array $row): array {
        $h = 0.0;
        foreach (['harga', 'harga_bulanan', 'price', 'tarif'] as $k) {
            if (isset($row[$k]) && is_numeric($row[$k])) { $h = (float) $row[$k]; break; }
        }
        return ['harga_normal' => $h, 'harga_akhir' => $h, 'diskon' => 0, 'promo_aktif' => false, 'promo_jenis' => '', 'promo_nilai' => 0];
    }
}
if (!function_exists('subscriptionPromoPlans')) {
    function subscriptionPromoPlans(): array { return []; }
}
if (!function_exists('subscriptionPromoDetails')) {
    function subscriptionPromoDetails(float $harga, string $code): array {
        $plans = subscriptionPromoPlans();
        $p = $plans[$code] ?? ['bayar_bulan' => 1, 'total_bulan' => 1];
        $normal = $harga * (int) $p['total_bulan'];
        $bayar  = $harga * (int) $p['bayar_bulan'];
        return ['harga_normal' => $normal, 'total_bayar' => $bayar, 'hemat' => $normal - $bayar,
                'persentase_hemat' => $normal > 0 ? ($normal - $bayar) / $normal * 100 : 0];
    }
}

/*
 * Cari lokasi halaman aplikasi secara otomatis: di folder website (root) atau di folder customer/.
 * Jadi tautan tetap benar walau file coverage/paket/pembayaran/login ada di salah satu folder itu.
 */
if (!function_exists('appUrl')) {
    function appUrl(string $file): string
     {
        foreach (['', 'customer/'] as $dir) {
            if (is_file(__DIR__ . '/' . $dir . $file)) {
                return $dir . $file;
            }
        }
        return $file;
    }
}

$loggedIn   = !empty($_SESSION['user_id']);
$loginUrl   = appUrl($loggedIn ? 'redirect.php' : 'login.php');
$loginLabel = $loggedIn ? 'Dashboard Saya' : 'Login Customer';

/* Kontak: ganti dengan nomor asli. Format WhatsApp memakai kode negara tanpa "+" atau "0" di depan. */
$telp      = '6285604145030';
$waNumber  = '6285604145030';
$email     = 'yesnet_official@yesnet.net.id';
$alamatJakarta  = 'Gedung Cyber 1, Lantai 10, Jl. Kuningan Barat No. 8, Jakarta Selatan, 12710';
$alamatSurabaya = 'Wilayah layanan Surabaya dan sekitarnya, Jawa Timur';

/* Media sosial resmi. Ganti '#' dengan URL halaman resmi YesNet. */
$sosmed = [
    'facebook'  => ['label' => 'Facebook',  'icon' => 'fa-facebook-f', 'url' => '#'],
    'instagram' => ['label' => 'Instagram', 'icon' => 'fa-instagram',  'url' => 'https://www.instagram.com/yesnet.id/'],
    'youtube'   => ['label' => 'YouTube',   'icon' => 'fa-youtube',    'url' => '#'],
    'whatsapp'  => ['label' => 'WhatsApp',  'icon' => 'fa-whatsapp',   'url' => ''], /* diisi otomatis dari $waUrl */
];

/*
 * Wilayah yang tersedia. Kunci 'surabaya' dipertahankan agar tautan lama (?wilayah=surabaya,
 * pilih_paket.php, biodata.php) tetap berfungsi; di layar ditampilkan sebagai Jawa Timur (JATIM).
 */
$wilayahList = ['jakarta' => 'Jakarta', 'surabaya' => 'Jawa Timur'];
$wilayahKode = ['jakarta' => 'JAKARTA', 'surabaya' => 'JATIM'];
$wilayahAlias = ['jatim' => 'surabaya', 'jawa timur' => 'surabaya', 'jawa-timur' => 'surabaya', 'sidoarjo' => 'surabaya', 'dki' => 'jakarta', 'dki jakarta' => 'jakarta'];
$wilayahDipilih = strtolower(trim((string)($_GET['wilayah'] ?? 'jakarta')));
$wilayahDipilih = $wilayahAlias[$wilayahDipilih] ?? $wilayahDipilih;
if (!isset($wilayahList[$wilayahDipilih])) { $wilayahDipilih = 'jakarta'; }
$namaWilayah = $wilayahList[$wilayahDipilih];
$alamat = $wilayahDipilih === 'surabaya' ? $alamatSurabaya : $alamatJakarta;

$waUrl     = 'https://wa.me/' . $waNumber . '?text=' . rawurlencode('Halo YesNet, saya ingin berlangganan internet. Mohon info paket yang tersedia untuk alamat saya.');
$sosmed['whatsapp']['url'] = $waUrl;

$cssVer = @filemtime(__DIR__ . '/landing.css') ?: 1;
$jsVer  = @filemtime(__DIR__ . '/assets/js/landing.js') ?: 1;

/*
 * Paket diambil langsung dari tabel paket_wifi, sehingga ID, nama, kecepatan dan harga
 * SELALU sama dengan halaman pembayaran.
 */
$daftarPaket = [];
try {
    if (isset($conn) && $conn instanceof mysqli) {
        $res = $conn->query('SELECT * FROM paket_wifi ORDER BY speed_mbps ASC, id ASC');
        while ($res && ($row = $res->fetch_assoc())) {
            $off = false;
            foreach (['status', 'status_paket'] as $k) {
                if (isset($row[$k]) && in_array(strtolower((string) $row[$k]), ['nonaktif', 'non-aktif', 'tidak aktif', 'inactive', 'disabled', '0'], true)) {
                    $off = true;
                }
            }
            foreach (['aktif', 'is_active'] as $k) {
                if (array_key_exists($k, $row) && $row[$k] !== null && (string) $row[$k] === '0') {
                    $off = true;
                }
            }
            if (!$off) {
                $daftarPaket[] = $row;
            }
        }
    }
} catch (Throwable $e) {
    error_log('Landing paket: ' . $e->getMessage());
}

/*
 * FILTER TAMPILAN (hanya di halaman ini, database TIDAK diubah):
 * tampilkan paket YESFUN ke atas saja. YESLITE, YESECO, YESHOME disembunyikan.
 * Paket yang tidak ada di database suatu wilayah (mis. YESGALAXY di Jakarta) otomatis tidak muncul.
 * Untuk menampilkan paket lain, cukup tambahkan namanya ke daftar ini.
 */
$paketDitampilkan = ['YESFUN', 'YESPLUS', 'YESMAX', 'YESPOWER', 'YESGALAXY'];
$daftarPaket = array_values(array_filter($daftarPaket, static function ($row) use ($paketDitampilkan) {
    $nama = strtoupper(preg_replace('/\s+/', '', (string) ($row['nama_paket'] ?? '')));
    return in_array($nama, $paketDitampilkan, true);
}));

/*
 * Harga per wilayah: jika tabel paket_harga_wifi tersedia, deteksi nama kolom umum.
 * Kolom yang didukung: paket_id/id_paket, wilayah/region/kota, harga/harga_bulanan/price.
 * Jika tabel ini berisi data, paket hanya tampil di wilayah yang punya harganya (filter).
 */
$hargaWilayah = [];
try {
    if (isset($conn) && $conn instanceof mysqli) {
        $tables = $conn->query("SHOW TABLES LIKE 'paket_harga_wifi'");
        if ($tables && $tables->num_rows > 0) {
            $cols = [];
            $cr = $conn->query('SHOW COLUMNS FROM paket_harga_wifi');
            while ($cr && ($c = $cr->fetch_assoc())) $cols[] = $c['Field'];
            $findCol = static function (array $candidates) use ($cols) {
                foreach ($candidates as $candidate) if (in_array($candidate, $cols, true)) return $candidate;
                return null;
            };
            $idCol     = $findCol(['paket_id', 'id_paket', 'wifi_id', 'id_wifi']);
            $regionCol = $findCol(['wilayah', 'region', 'kota', 'lokasi', 'area']);
            $priceCol  = $findCol(['harga', 'harga_bulanan', 'price', 'tarif', 'biaya']);
            $activeCol = $findCol(['status', 'aktif', 'is_active']);
            if ($idCol && $regionCol && $priceCol) {
                $sql = 'SELECT `' . $idCol . '` AS pid, `' . $regionCol . '` AS wilayah, `' . $priceCol . '` AS harga FROM paket_harga_wifi';
                if ($activeCol) $sql .= " WHERE (`$activeCol` IS NULL OR LOWER(CAST(`$activeCol` AS CHAR)) NOT IN ('0','nonaktif','non-aktif','inactive','disabled'))";
                $pr = $conn->query($sql);
                while ($pr && ($hr = $pr->fetch_assoc())) {
                    $reg = strtolower(trim((string)$hr['wilayah']));
                    if (in_array($reg, ['jakarta', 'dki jakarta'], true)) $reg = 'jakarta';
                    if (in_array($reg, ['jatim', 'surabaya', 'surabaya', 'kota surabaya', 'jawa timur'], true)) $reg = 'surabaya';
                    if (is_numeric($hr['harga'])) $hargaWilayah[(int)$hr['pid']][$reg] = (float)$hr['harga'];
                }
            }
        }
    }
} catch (Throwable $e) { error_log('Landing harga wilayah: ' . $e->getMessage()); }
$filterWilayahAktif = !empty($hargaWilayah);

$descDefault = [
    'Untuk browsing dan sosmed sehari-hari',
    'Ideal untuk keluarga dan kerja dari rumah',
    'Untuk streaming dan gaming yang lebih lancar',
    'Performa terbaik untuk bisnis dan banyak perangkat',
];
$ikonRank = ['box', 'users', 'gem', 'tool'];

$paket = [];
$maxMbps = 1;
foreach ($daftarPaket as $i => $row) {
    $pid = (int) ($row['id'] ?? 0);
    $namaAsli = (string) ($row['nama_paket'] ?? ('Paket ' . ($i + 1)));
    $pricing = packagePriceDetails($row);

    /* Paket bundle memakai tarif bulanan normal yang juga dihitung helper order. */
    $baseRaw = (float) $pricing['harga_normal'];
    if ($baseRaw <= 0) $baseRaw = null;

    /*
     * FILTER UTAMA: wilayah diambil dari kolom `wilayah` pada tabel paket_wifi.
     * Nilai JAKARTA hanya tampil di Jakarta; nilai JATIM hanya tampil di Surabaya.
     * Jangan menentukan ketersediaan hanya dari nama paket, karena nama paket
     * (misalnya yeslite) memang berulang untuk tiap wilayah.
     */
    $rowRegion = strtoupper(trim((string)($row['wilayah'] ?? '')));
    if (in_array($rowRegion, ['JATIM', 'JAWA TIMUR', 'SIDOARJO', 'SURABAYA'], true)) {
        $rowRegion = 'surabaya';
    } elseif (in_array($rowRegion, ['JAKARTA', 'DKI JAKARTA'], true)) {
        $rowRegion = 'jakarta';
    } else {
        $rowRegion = strtolower($rowRegion);
    }

    $harga = []; $raw = []; $avail = []; $speedByRegion = [];
    foreach (array_keys($wilayahList) as $wl) {
        $val = $baseRaw;
        $raw[$wl]   = $val;
        $harga[$wl] = $val !== null ? number_format((float)$val, 0, ',', '.') : null;
        $speedByRegion[$wl] = (int)($row['speed_mbps'] ?? 0);
        $avail[$wl] = $baseRaw !== null
            && $rowRegion === $wl
            && (!$filterWilayahAktif || isset($hargaWilayah[$pid][$wl]));
    }

    $desc = '';
    foreach (['deskripsi', 'keterangan', 'deskripsi_paket'] as $k) {
        if (!empty($row[$k]) && is_string($row[$k])) {
            $desc = trim(mb_substr(strip_tags($row[$k]), 0, 70));
            break;
        }
    }
    $mbps = (int) ($row['speed_mbps'] ?? 0);
    $paket[] = [
        'id'    => $pid,
        'nama'  => (string) ($row['nama_paket'] ?? ('Paket ' . ($i + 1))),
        'desc'  => $desc,
        'wilayah' => isset($wilayahList[$rowRegion]) ? $rowRegion : '',
        'unggulan' => strtoupper(trim($namaAsli)) === 'YESFUN',
        'bar'   => 0,
        'mbps'  => $mbps,
        'speed' => $speedByRegion,
        'harga' => $harga,
        'raw'   => $raw,
        'pricing' => $pricing,
        'avail' => $avail,
        'icon'  => 'box',
        'kelas' => '',
    ];
}

/*
 * SEMUA paket aktif per wilayah ditampilkan, urut kecepatan terendah -> tertinggi
 * (tidak lagi dibatasi 4 paket). Data tetap 100% dari tabel paket_wifi.
 */
usort($paket, static function ($a, $b) {
    return [$a['mbps'], $a['id']] <=> [$b['mbps'], $b['id']];
});
$paket = array_values(array_filter($paket, static function ($p) {
    return in_array(true, $p['avail'], true);
}));

$paketPerWilayah = [];   // [wilayah] => daftar index $paket
$maxPerWilayah   = [];   // [wilayah] => kecepatan tertinggi
foreach (array_keys($wilayahList) as $wl) {
    $paketPerWilayah[$wl] = [];
    $maxPerWilayah[$wl] = 1;
    foreach ($paket as $i => $p) {
        if ($p['avail'][$wl]) {
            $paketPerWilayah[$wl][] = $i;
            $maxPerWilayah[$wl] = max($maxPerWilayah[$wl], $p['mbps']);
        }
    }
    $n = count($paketPerWilayah[$wl]);
    foreach ($paketPerWilayah[$wl] as $rank => $i) {
        $tier = $n > 1 ? min(3, (int) floor($rank / $n * 4)) : 0;
        $paket[$i]['icon']  = $ikonRank[$tier];
        $paket[$i]['kelas'] = $tier === 3 ? 'business' : ($tier === 2 ? 'premium' : '');
        if ($paket[$i]['desc'] === '') $paket[$i]['desc'] = $descDefault[$tier];
        /* skala akar agar 10 Mbps vs 1000 Mbps tetap terbaca di speed bar */
        $paket[$i]['bar'] = max(6, (int) round(sqrt($paket[$i]['mbps'] / $maxPerWilayah[$wl]) * 100));
    }
    $maxMbps = max($maxMbps, $maxPerWilayah[$wl]);
}

$jumlahTampil = count($paketPerWilayah[$wilayahDipilih]);
$jumlahPerWilayah = array_map('count', $paketPerWilayah);

$paketWilayahDipilih = array_values(array_filter($paket, static function ($p) use ($wilayahDipilih) {
    return $p['avail'][$wilayahDipilih];
}));

/* YESFUN = paket unggulan (satu per wilayah, langsung dari database) */
$yesfunList = array_values(array_filter($paket, static function ($p) { return $p['unggulan']; }));

/* Pemilih kebutuhan -> rekomendasi dihitung untuk SETIAP wilayah, jadi tetap benar saat wilayah diganti */
$pickIds = [];
foreach (array_keys($wilayahList) as $wl) {
    $list = $paketPerWilayah[$wl];
    $n = count($list);
    if (!$n) { $pickIds[$wl] = [0, 0, 0, 0]; continue; }
    $yf = null;
    foreach ($list as $i) { if ($paket[$i]['unggulan']) $yf = $i; }
    $idx = [
        $list[0],
        $list[min($n - 1, (int) floor(($n - 1) * 0.35))],
        $list[min($n - 1, (int) floor(($n - 1) * 0.6))],
        $list[$n - 1],
    ];
    $pickIds[$wl] = array_map(static function ($i) use ($paket) { return (int) $paket[$i]['id']; }, $idx);
}
$kebutuhan = [
    [0, 'Browsing & Sosmed',  'globe'],
    [1, 'Keluarga',           'users'],
    [2, 'Streaming & Gaming', 'play'],
    [3, 'Bisnis & Kantor',    'briefcase'],
];

/* Promo: paket dengan diskon bulanan aktif + paket promo berlangganan */
$promoPaket = array_values(array_filter($paket, static function ($p) { return !empty($p['pricing']['promo_aktif']); }));
$promoPlans = subscriptionPromoPlans();
$promoTerbaik = null;
foreach ($promoPlans as $code => $plan) {
    $total = max(1, (int) ($plan['total_bulan'] ?? 1));
    $persen = (int) ($plan['bonus_bulan'] ?? 0) / $total * 100;
    if ($promoTerbaik === null || $persen > $promoTerbaik['persen']) {
        $promoTerbaik = ['code' => $code, 'persen' => $persen] + $plan;
    }
}

/* Label promo diskon bulanan (dipakai kartu paket & sorotan YESFUN) */
$promoLabel = static function (array $p): string {
    $pr = $p['pricing'];
    if (($pr['promo_jenis'] ?? '') === 'persentase') {
        return rtrim(rtrim(number_format((float) ($pr['promo_nilai'] ?? 0), 2, ',', '.'), '0'), ',') . '% OFF';
    }
    return 'Hemat ' . rupiah($pr['diskon'] ?? 0);
};
$pilihUrl = static function (array $p, string $wl): string {
    return appUrl('pilih_paket.php') . '?paket=' . (int) $p['id'] . '&wilayah=' . rawurlencode($wl);
};

$formatSpeed = static function (int $mbps): string {
    return number_format($mbps, 0, ',', '.') . ' Mbps';
};
$formatGbps = static function (int $mbps): string {
    return $mbps >= 1000 ? rtrim(rtrim(number_format($mbps / 1000, 1, ',', '.'), '0'), ',') . ' Gbps' : '';
};

$fitur = [
    ['bolt',    'Kecepatan Tinggi',  'Streaming, gaming, dan bekerja lebih lancar tanpa hambatan.'],
    ['shield',  'Jaringan Stabil',   'Koneksi tetap stabil di segala aktivitas Anda.'],
    ['wifi',    'Fiber Optic',       'Teknologi modern untuk internet terbaik.'],
    ['tag',     'Harga Terjangkau',  'Paket lengkap dengan harga bersahabat.'],
    ['headset', 'Layanan Pelanggan', 'Siap membantu kapan saja saat Anda membutuhkan.'],
];

/* Alur versi customer: singkat, 5 langkah. who: you = dilakukan customer, us = dilakukan tim YesNet */
$langkah = [
    ['user',   'Isi biodata',        'you', 'Isi data diri dan alamat pemasangan terlebih dahulu agar data calon pelanggan tercatat di database.'],
    ['pin',    'Cek coverage',       'you', 'Setelah biodata berhasil disimpan, lanjutkan pengecekan ketersediaan jaringan di alamat Anda.'],
    ['box',   'Pilih paket',        'you', 'Jika jaringan tersedia, pilih paket WiFi yang sesuai dengan kebutuhan Anda.'],
    ['card',   'Konfirmasi dan bayar','you', 'Lanjutkan proses pemesanan dan pembayaran sesuai instruksi.'],
    ['tool',   'Survei dan jadwal',  'us',  'Tim kami mensurvei lokasi lalu menghubungi Anda untuk jadwal pemasangan.'],
    ['check',  'Internet aktif',     'us',  'Teknisi memasang dan mengaktifkan layanan. Pantau semuanya lewat dashboard.'],
];
$pintas = [
    ['Isi Biodata & Cek Coverage', appUrl('biodata.php'), 'pin'],
    ['Lihat Paket', '#paket', 'box'],
    [$loginLabel, $loginUrl, 'user'],
];

$faq = [
    ['Bagaimana cara berlangganan YesNet?', 'Isi biodata terlebih dahulu agar data Anda tercatat, lanjutkan cek coverage, pilih paket jika jaringan tersedia, lalu ikuti proses pemesanan. Setelah data diverifikasi, tim kami melakukan survei dan menjadwalkan instalasi.'],
    ['Apakah ada biaya instalasi?', 'Semua paket sudah termasuk instalasi gratis dan WiFi router.'],
    ['Apakah harga paket sama di Jakarta dan Jawa Timur?', 'Harga, kecepatan, dan ketersediaan paket mengikuti wilayah. Pilih Jakarta atau Jawa Timur (JATIM) di bagian Promo atau Paket untuk melihat daftar yang berlaku.'],
    ['Bagaimana promo berlangganan dihitung?', 'Harga normal dihitung dari tarif bulanan paket dikalikan seluruh bulan layanan. Tagihan hanya mencakup bulan yang dibayar; bulan bonus tidak dikenakan biaya.'],
    ['Bagaimana jika alamat saya belum terjangkau?', 'Anda dapat mengirim form request melalui halaman Cek Coverage agar area Anda dapat kami pertimbangkan.'],
    ['Paket mana yang cocok untuk saya?', 'Untuk browsing dan sosmed, paket dengan kecepatan lebih rendah sudah cukup. Untuk keluarga, streaming, dan gaming, pilih kecepatan yang lebih tinggi. Gunakan pemilih kebutuhan di bagian Paket untuk rekomendasi cepat.'],
    ['Bagaimana memantau layanan setelah aktif?', 'Masuk melalui menu Login Customer untuk membuka dashboard Anda.'],
    ['Ke mana saya bisa bertanya sebelum berlangganan?', 'Hubungi layanan pelanggan kami lewat WhatsApp, telepon, atau email. Kontaknya ada di bagian bawah halaman ini.'],
];

if (!function_exists('e')) { function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('ic')) { function ic($n, $c = '') { return '<svg class="ic' . ($c ? ' ' . $c : '') . '" aria-hidden="true"><use href="#i-' . $n . '"/></svg>'; } }
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>YesNet - Internet Cepat &amp; Stabil untuk Rumah dan Bisnis</title>
<meta name="description" content="YesNet - Internet fiber optic cepat, stabil dan terjangkau untuk rumah, keluarga dan bisnis. Cek coverage, pilih paket, dan lihat promo aktif.">
<meta name="theme-color" content="#1f62ff">
<meta property="og:type" content="website">
<meta property="og:title" content="YesNet - Internet Cepat &amp; Stabil">
<meta property="og:description" content="Internet fiber optic untuk rumah, keluarga dan bisnis. Instalasi gratis. Cek coverage sekarang.">
<meta property="og:image" content="logo-yesnet.png">
<link rel="icon" type="image/png" href="logo-yesnet.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
<!-- Logo resmi media sosial (Font Awesome Brands, hanya set brand agar ringan) -->
<link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/fontawesome.min.css" crossorigin="anonymous" referrerpolicy="no-referrer">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/brands.min.css" crossorigin="anonymous" referrerpolicy="no-referrer">
<link rel="stylesheet" href="landing.css?v=<?= $cssVer ?>">
<script>
(function (d) {
  d.classList.add('js');
  try { if (!sessionStorage.getItem('yn_seen') && !location.hash) d.classList.add('loading'); } catch (e) {}
  /* jaga-jaga: jika landing.js gagal dimuat, tampilkan konten apa adanya */
  setTimeout(function () { if (!d.classList.contains('ready')) d.classList.remove('js', 'loading'); }, 7000);
})(document.documentElement);
</script>
</head>
<body data-region="<?= e($wilayahDipilih) ?>" data-region-names="<?= e(json_encode($wilayahList)) ?>">

<a class="skip-link" href="#paket">Lewati ke paket</a>

<!-- INTRO -->
<div id="loader" aria-hidden="true">
  <div class="ld-inner">
    <img class="ld-brand-image" src="logo-yesnet.png" alt="YESNET">
    <div class="ld-tag">Internet Cepat &amp; Stabil</div>
    <div class="ld-bar"><i></i></div>
    <div class="ld-pct">0%</div>
  </div>
</div>

<!-- SPRITE IKON -->
<svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false">
<symbol id="i-wifi" viewBox="0 0 24 24"><path d="M2 8.8a15 15 0 0 1 20 0M5.5 12.3a10 10 0 0 1 13 0M9 15.7a5 5 0 0 1 6 0"/><circle cx="12" cy="19" r="1" fill="currentColor"/></symbol>
<symbol id="i-bolt" viewBox="0 0 24 24"><path d="M13 2 4 14h7l-1 8 9-12h-7z"/></symbol>
<symbol id="i-shield" viewBox="0 0 24 24"><path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6z"/><path d="m9 12 2 2 4-4"/></symbol>
<symbol id="i-tag" viewBox="0 0 24 24"><path d="M3 12V4h8l10 10-8 8z"/><circle cx="7.5" cy="8.5" r="1"/></symbol>
<symbol id="i-headset" viewBox="0 0 24 24"><path d="M4 14v-2a8 8 0 0 1 16 0v2"/><rect x="3" y="14" width="4" height="6" rx="1"/><rect x="17" y="14" width="4" height="6" rx="1"/></symbol>
<symbol id="i-pin" viewBox="0 0 24 24"><path d="M12 22s7-6.5 7-12a7 7 0 0 0-14 0c0 5.5 7 12 7 12z"/><circle cx="12" cy="10" r="2.5"/></symbol>
<symbol id="i-user" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></symbol>
<symbol id="i-users" viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14.2A6.5 6.5 0 0 1 21.5 20"/></symbol>
<symbol id="i-box" viewBox="0 0 24 24"><path d="m12 3 9 5-9 5-9-5zM3 13l9 5 9-5"/></symbol>
<symbol id="i-gem" viewBox="0 0 24 24"><path d="M6 3h12l4 6-10 12L2 9zM2 9h20"/></symbol>
<symbol id="i-tool" viewBox="0 0 24 24"><path d="M14.5 6.5a4 4 0 0 0 5 5L21 13l-8 8-4-4 8-8zM3 21l5-5"/></symbol>
<symbol id="i-search" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m21 21-5-5"/></symbol>
<symbol id="i-check" viewBox="0 0 24 24"><path d="m5 12 5 5 9-10"/></symbol>
<symbol id="i-arrow" viewBox="0 0 24 24"><path d="M5 12h14m-6-6 6 6-6 6"/></symbol>
<symbol id="i-menu" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/></symbol>
<symbol id="i-close" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6 6 18"/></symbol>
<symbol id="i-chat" viewBox="0 0 24 24"><path d="M21 12a8 8 0 0 1-11.6 7.1L3 21l1.9-5.8A8 8 0 1 1 21 12z"/><path d="M9 10c.5 2 2 3.500 4.500 4.500l1.500-1.500-2-1-1 .8a4 4 0 0 1-1.800-1.800l.8-1-1-2z"/></symbol>
<symbol id="i-phone" viewBox="0 0 24 24"><path d="M5 4h4l2 5-2.500 1.500a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2z"/></symbol>
<symbol id="i-mail" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></symbol>
<symbol id="i-play" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="13" rx="2"/><path d="M10 8.500v5l4-2.500zM8 21h8"/></symbol>
<symbol id="i-briefcase" viewBox="0 0 24 24"><rect x="3" y="7" width="18" height="13" rx="2"/><path d="M9 7V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2M3 13h18"/></symbol>
<symbol id="i-globe" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/></symbol>
<symbol id="i-chev" viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></symbol>
<symbol id="i-sparkle" viewBox="0 0 24 24"><path d="m12 3 2 5.500L19.500 10 14 12l-2 5.500L10 12 4.500 10 10 8.500z"/></symbol>
<symbol id="i-laptop" viewBox="0 0 24 24"><rect x="4" y="5" width="16" height="11" rx="1.5"/><path d="M2 20h20"/></symbol>
<symbol id="i-mobile" viewBox="0 0 24 24"><rect x="7" y="2.5" width="10" height="19" rx="2.5"/><path d="M11 18.5h2"/></symbol>
<symbol id="i-game" viewBox="0 0 24 24"><path d="M7 8h10a4.500 4.500 0 0 1 4.400 5.400l-.7 3.200a2.500 2.500 0 0 1-4.300 1.100L14.500 16h-5l-1.900 1.700a2.500 2.500 0 0 1-4.300-1.100l-.7-3.200A4.500 4.500 0 0 1 7 8z"/><path d="M8 10.500v3M6.500 12h3"/><circle cx="15.500" cy="11" r=".6"/><circle cx="17.500" cy="13" r=".6"/></symbol>
<symbol id="i-gift" viewBox="0 0 24 24"><rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13M5 12v8a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-8M7.500 8a2.500 2.500 0 1 1 0-5C10 3 12 8 12 8s2-5 4.500-5a2.500 2.500 0 1 1 0 5"/></symbol>
<symbol id="i-building" viewBox="0 0 24 24"><path d="M4 21V4a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v17M15 9h4a1 1 0 0 1 1 1v11M2 21h20M8 7h3M8 11h3M8 15h3"/></symbol>
<symbol id="i-calendar" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/></symbol>
<symbol id="i-card" viewBox="0 0 24 24"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/></symbol>
</svg>

<!-- NAVBAR -->
<header class="navbar">
  <div class="nav-inner">
    <a href="#home" class="brand" aria-label="YesNet beranda"><img class="brand-image" src="logo-yesnet.png" alt="YESNET"></a>

    <nav class="nav-center" id="menu" aria-label="Menu utama">
      <a href="#home" class="active">Home</a>
      <a href="#keunggulan">Keunggulan</a>
      <a href="#promo">Promo</a>
      <a href="#paket">Paket</a>
      <a href="#alur">Cara Daftar</a>
      <a href="#faq">FAQ</a>
      <a href="#kontak">Kontak</a>
      <a href="<?= e($loginUrl) ?>" class="only-mobile"><?= ic('user') ?><?= e($loginLabel) ?></a>
    </nav>

    <div class="nav-actions">
      <a href="<?= e($loginUrl) ?>" class="nav-login"><?= ic('user') ?><?= e($loginLabel) ?></a>
      <a href="<?= e(appUrl('biodata.php')) ?>?next=coverage" class="btn btn-primary btn-sm">Daftar Sekarang</a>
      <button class="nav-toggle" type="button" aria-label="Buka menu" aria-expanded="false" aria-controls="menu"><?= ic('menu', 'i-open') ?><?= ic('close', 'i-shut') ?></button>
    </div>
  </div>
</header>

<main>
<!-- HERO -->
<section id="home" class="hero">
  <div class="hero-content container">
    <div class="hero-text">
      <div class="eyebrow" data-in style="--i:0"><span class="dot"></span>Internet Fiber Optic untuk Rumah &amp; Bisnis</div>
      <h1 data-in style="--i:1">Internet <span class="grad">Cepat &amp; Stabil</span> dengan Harga Terjangkau</h1>
      <p class="hero-description" data-in style="--i:2">Nikmati koneksi fiber optic berkecepatan tinggi untuk rumah, keluarga, dan bisnis Anda. Instalasi gratis di semua paket.</p>

      <form class="hero-check" action="<?= e(appUrl('biodata.php')) ?>" method="get" data-in style="--i:3">
        <input type="hidden" name="next" value="coverage">
        <button type="submit" class="btn btn-primary btn-lg"><span>Isi Biodata &amp; Cek Coverage</span><?= ic('arrow') ?></button>
      </form>
      <p class="hero-hint" data-in style="--i:3">Isi data diri terlebih dahulu. Setelah tersimpan, Anda dapat melanjutkan pengecekan coverage.</p>

      <div class="hero-actions" data-in style="--i:4">
        <a href="#paket" class="btn btn-outline"><?= ic('box') ?>Lihat Paket</a>
        <a href="#promo" class="btn btn-promo"><?= ic('gift') ?>Lihat Promo</a>
        <a href="<?= e($loginUrl) ?>" class="btn-link">Sudah jadi pelanggan? <?= e($loginLabel) ?> <?= ic('arrow') ?></a>
      </div>

      <ul class="hero-stats" data-in style="--i:5">
        <li class="hero-stat"><?= ic('wifi') ?><div><strong><span data-count="99.9" data-dec="1">99,9</span>%</strong><small>Uptime Jaringan</small></div></li>
        <li class="hero-stat"><?= ic('headset') ?><div><strong>Layanan</strong><small>24/7</small></div></li>
        <li class="hero-stat"><?= ic('shield') ?><div><strong>Tim Teknisi</strong><small>Profesional</small></div></li>
      </ul>
    </div>

    <div class="hero-visual">
      <div class="net-stage" data-in style="--i:2" role="img" aria-label="Ilustrasi jaringan YesNet yang menghubungkan laptop, ponsel, TV, dan konsol game">
        <div class="net-glow"></div>
        <div class="orbit o3" style="--t:46s"><i class="sat"></i></div>
        <div class="orbit o2" style="--t:34s">
          <div class="node n-laptop" style="--t:34s;left:0;top:50%"><?= ic('laptop') ?></div>
          <div class="node n-tv" style="--t:34s;left:100%;top:50%"><?= ic('play') ?></div>
        </div>
        <div class="orbit o1" style="--t:24s">
          <div class="node n-phone" style="--t:24s;left:50%;top:0"><?= ic('mobile') ?></div>
          <div class="node n-game" style="--t:24s;left:50%;top:100%"><?= ic('game') ?></div>
        </div>
        <div class="core"><?= ic('wifi') ?></div>

        <div class="speed-card">
          <div class="sc-top"><span>Kecepatan hingga</span><em>Fiber Optic</em></div>
          <div class="sc-num"><b><?= e($formatGbps($maxMbps) ?: $formatSpeed($maxMbps)) ?></b></div>
          <div class="sc-bars" aria-hidden="true">
            <?php foreach ([38,62,48,80,56,92,70,100,64,84,52,76] as $k => $h): ?><i style="--h:<?= $h ?>%;--d:<?= round($k * 0.12, 2) ?>s"></i><?php endforeach; ?>
          </div>
        </div>
      </div>
      <div class="float-chip c1"><i><?= ic('bolt') ?></i><div><strong>Hingga <?= e($formatGbps($maxMbps) ?: $formatSpeed($maxMbps)) ?></strong><small>Fiber optic</small></div></div>
      <div class="float-chip c2"><i class="ok"><?= ic('check') ?></i><div><strong>Instalasi Gratis</strong><small>Semua paket</small></div></div>
      <div class="float-chip c3"><i class="vi"><?= ic('shield') ?></i><div><strong>Jaringan Stabil</strong><small>Siap 24/7</small></div></div>
    </div>
  </div>
</section>

<!-- PITA PROMO BERJALAN -->
<a class="promo-strip" href="#promo" aria-label="Lihat promo berlangganan">
  <div class="strip-track">
    <?php for ($copy = 0; $copy < 2; $copy++): ?>
    <div class="strip-group"<?= $copy ? ' aria-hidden="true"' : '' ?>>
      <?php foreach ($promoPlans as $plan): ?>
      <span class="strip-item"><?= ic('gift') ?><em><?= e($plan['nama'] ?? 'Promo') ?></em>Bayar <?= (int) ($plan['bayar_bulan'] ?? 0) ?> bulan, gratis <?= (int) ($plan['bonus_bulan'] ?? 0) ?> bulan</span>
      <?php endforeach; ?>
      <?php foreach ($promoPaket as $pr): ?>
      <span class="strip-item js-region-item" data-avail="<?= e($pr['wilayah']) ?>"<?= $pr['avail'][$wilayahDipilih] ? '' : ' hidden' ?>><?= ic('tag') ?><em><?= e($pr['nama']) ?></em><?= e($promoLabel($pr)) ?> per bulan</span>
      <?php endforeach; ?>
      <?php if (!$promoPlans && !$promoPaket): ?>
      <span class="strip-item"><?= ic('gift') ?><em>YESNET</em>Promo paket diperbarui secara berkala</span>
      <?php endif; ?>
      <span class="strip-item"><?= ic('check') ?><em>Gratis</em>Instalasi &amp; WiFi router di semua paket</span>
    </div>
    <?php endfor; ?>
  </div>
</a>

<!-- KEUNGGULAN -->
<section id="keunggulan" class="section advantages">
  <div class="container">
    <div class="section-heading reveal">
      <span class="section-label">Kenapa YesNet</span>
      <h2>Internet yang <span class="grad">Bisa Diandalkan</span> Setiap Hari</h2>
      <p>Dari kerja, belajar, sampai hiburan keluarga, semuanya lebih lancar.</p>
    </div>
    <div class="advantage-grid">
      <?php foreach ($fitur as $f): ?>
      <div class="advantage-card reveal tilt">
        <div class="advantage-icon"><?= ic($f[0]) ?></div>
        <h3><?= e($f[1]) ?></h3><p><?= e($f[2]) ?></p>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<?php
/* Pemilih wilayah dipakai di bagian Promo dan Paket; keduanya otomatis sinkron lewat landing.js. */
$regionPicker = static function (string $judul) use ($wilayahList, $wilayahKode, $wilayahDipilih, $jumlahPerWilayah) {
    ob_start(); ?>
    <div class="region-picker reveal" role="group" aria-label="<?= e($judul) ?>">
      <div class="region-picker-title"><?= ic('pin') ?><?= e($judul) ?></div>
      <div class="region-picker-options">
        <?php foreach ($wilayahList as $kode => $nama): ?>
        <a class="region-btn<?= $wilayahDipilih === $kode ? ' active' : '' ?>" href="?wilayah=<?= e($kode) ?>#paket" data-region="<?= e($kode) ?>" aria-pressed="<?= $wilayahDipilih === $kode ? 'true' : 'false' ?>"><?= ic('pin') ?><span><?= e($nama) ?></span><small class="rb-code"><?= e($wilayahKode[$kode] ?? strtoupper($kode)) ?> · <?= (int) ($jumlahPerWilayah[$kode] ?? 0) ?> paket</small></a>
        <?php endforeach; ?>
      </div>
      <p class="region-caption" data-region-caption aria-live="polite">Menampilkan <strong><?= (int) ($jumlahPerWilayah[$wilayahDipilih] ?? 0) ?> paket</strong> untuk wilayah <strong><?= e($wilayahList[$wilayahDipilih]) ?></strong>.</p>
    </div>
    <?php return ob_get_clean();
};
?>

<!-- PROMO (sengaja ditempatkan di atas daftar paket & YESFUN) -->
<section id="promo" class="section promo-section">
  <div class="container">
    <div class="section-heading reveal">
      <span class="section-label">Promo Paket</span>
      <h2>Bayar Bulan Pilihan, <span class="grad">Nikmati Bonus Bulan</span></h2>
      <p>Pilih wilayah dan paket, lalu lihat harga normal, total pembayaran, serta bulan gratis secara langsung.</p>
    </div>

    <div class="promo-banner reveal reveal-zoom">
      <span class="pb-orb o1" aria-hidden="true"></span><span class="pb-orb o2" aria-hidden="true"></span><span class="pb-orb o3" aria-hidden="true"></span>
      <div class="pb-text">
        <span class="pb-tag"><?= ic('gift') ?>Promo Berlangganan YESNET</span>
        <?php if ($promoTerbaik): ?>
        <h3>Bayar <b><?= (int) $promoTerbaik['bayar_bulan'] ?> bulan</b>, gratis <b><?= (int) $promoTerbaik['bonus_bulan'] ?> bulan</b></h3>
        <p>Hemat hingga <strong><?= e(number_format($promoTerbaik['persen'], 0, ',', '.')) ?>%</strong> dari harga normal. Berlaku untuk paket aktif di wilayah <strong data-region-name><?= e($namaWilayah) ?></strong>.</p>
        <?php else: ?>
        <h3>Internet fiber dengan <b>instalasi gratis</b></h3>
        <p>Promo paket diperbarui secara berkala untuk wilayah <strong data-region-name><?= e($namaWilayah) ?></strong>.</p>
        <?php endif; ?>
        <div class="pb-actions">
          <a href="#promo-simulator" class="btn btn-light"><?= ic('sparkle') ?>Simulasikan Promo</a>
          <a href="#paket" class="btn btn-ghost">Lihat Semua Paket <?= ic('arrow') ?></a>
        </div>
      </div>
      <?php if ($promoPlans): ?>
      <ul class="pb-plans">
        <?php foreach ($promoPlans as $code => $plan): ?>
        <li class="pb-plan<?= $promoTerbaik && $promoTerbaik['code'] === $code ? ' best' : '' ?>">
          <span class="pb-plan-name"><?= e($plan['nama'] ?? $code) ?></span>
          <span class="pb-plan-math"><b><?= (int) $plan['bayar_bulan'] ?></b> bayar <i>+</i> <b><?= (int) $plan['bonus_bulan'] ?></b> gratis</span>
          <span class="pb-plan-total"><?= (int) $plan['total_bulan'] ?> bulan layanan</span>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </div>

    <?= $regionPicker('Pilih wilayah pemasangan') ?>

    <?php if ($paket && $promoPlans): ?>
    <?php $promoDefaultPackage = $paketWilayahDipilih[0] ?? $paket[0]; ?>
    <div class="promo-simulator reveal" id="promo-simulator"
      data-region="<?= e($wilayahDipilih) ?>"
      data-biodata-url="<?= e(appUrl('biodata.php')) ?>">
      <div class="promo-sim-head">
        <div>
          <label class="promo-package-label" for="promo-package">Pilih paket internet</label>
          <select id="promo-package" class="promo-package-select">
            <?php foreach ($paket as $p): ?>
              <option value="<?= (int) $p['id'] ?>"
                data-name="<?= e($p['nama']) ?>"
                data-mbps="<?= (int) $p['mbps'] ?>"
                <?php foreach ($wilayahList as $kode => $nama): ?>
                  data-raw-<?= e($kode) ?>="<?= e((string) ($p['raw'][$kode] ?? '')) ?>"
                <?php endforeach; ?>
                data-avail="<?= e(implode(' ', array_keys(array_filter($p['avail'])))) ?>"
                <?= empty($p['avail'][$wilayahDipilih]) ? 'disabled' : '' ?>
                <?= (int) $p['id'] === (int) $promoDefaultPackage['id'] ? 'selected' : '' ?>>
                <?= e($p['nama']) ?> · <?= e($formatSpeed((int) $p['mbps'])) ?> · <?= e($wilayahKode[$p['wilayah']] ?? '') ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="promo-sim-rate">
          <p class="promo-monthly-rate" id="promo-monthly-rate">Tarif bulanan normal: <?= e(rupiah($promoDefaultPackage['pricing']['harga_normal'])) ?>/bulan</p>
          <p class="promo-sim-hint">Simulasi memakai tarif bulanan normal dari database dan tidak menumpuk promo bulanan lainnya.</p>
        </div>
      </div>
      <div class="promo-grid promo-plan-grid">
        <?php foreach ($promoPlans as $code => $plan): ?>
          <?php
            $initialDetails = subscriptionPromoDetails(
                (float) ($promoDefaultPackage['raw'][$wilayahDipilih] ?? 0),
                (string) $code
            );
            $popular = $code === 'super_hemat';
            $promoHref = appUrl('biodata.php') . '?' . http_build_query([
                'paket' => (int) $promoDefaultPackage['id'],
                'wilayah' => $wilayahDipilih,
                'promo' => $code,
            ]);
          ?>
          <article class="promo-card promo-plan reveal tilt<?= $popular ? ' is-best-value' : '' ?>"
            data-promo-card="<?= e($code) ?>"
            data-pay-months="<?= (int) $plan['bayar_bulan'] ?>"
            data-free-months="<?= (int) $plan['bonus_bulan'] ?>"
            data-total-months="<?= (int) $plan['total_bulan'] ?>">
            <?php if ($popular): ?><span class="promo-best-label">Paling hemat</span><?php endif; ?>
            <div class="promo-head">
              <div class="promo-icon"><?= ic('gift') ?></div>
              <div><h3><?= e($plan['nama']) ?></h3><small>Bayar <?= (int) $plan['bayar_bulan'] ?> bulan · Gratis <?= (int) $plan['bonus_bulan'] ?> bulan</small></div>
            </div>
            <div class="promo-months" aria-hidden="true">
              <?php for ($m = 0; $m < (int) $plan['total_bulan'] && $m < 24; $m++): ?><i class="<?= $m >= (int) $plan['bayar_bulan'] ? 'free' : '' ?>" style="--m:<?= $m ?>"></i><?php endfor; ?>
            </div>
            <p class="promo-total-months"><strong><?= (int) $plan['total_bulan'] ?> bulan</strong> masa berlangganan</p>
            <div class="promo-prices">
              <span>Harga normal <del data-promo-normal><?= e(rupiah($initialDetails['harga_normal'])) ?></del></span>
              <span>Total hemat <strong data-promo-saving><?= e(rupiah($initialDetails['hemat'])) ?></strong></span>
              <span>Penghematan <strong data-promo-percent><?= e(number_format($initialDetails['persentase_hemat'], 2, ',', '.')) ?>%</strong></span>
              <span>Harga setelah promo / total bayar <strong class="promo-final" data-promo-payable><?= e(rupiah($initialDetails['total_bayar'])) ?></strong></span>
            </div>
            <a class="btn btn-primary btn-sm promo-select" data-promo-select="<?= e($code) ?>" href="<?= e($promoHref) ?>">Pilih Promo <?= ic('arrow') ?></a>
          </article>
        <?php endforeach; ?>
      </div>
      <div class="promo-sim-foot">
        <p class="promo-selection-status" id="promo-selection-status" aria-live="polite">Belum ada promo dipilih. Pilih salah satu promo untuk melanjutkan.</p>
        <a class="btn btn-primary promo-continue" id="promo-continue" href="<?= e(appUrl('biodata.php')) ?>">Lanjutkan dengan Promo Terpilih <?= ic('arrow') ?></a>
      </div>
    </div>
    <?php elseif (!$paket): ?>
      <div class="promo-empty reveal">
        <strong>Paket belum tersedia di wilayah <?= e($namaWilayah) ?>.</strong>
        <span>Pilih wilayah lain untuk melihat pilihan paket dan simulasi promo.</span>
      </div>
    <?php endif; ?>
  </div>
</section>

<!-- PAKET -->
<section id="paket" class="section packages-section">
  <div class="container">
    <div class="section-heading reveal">
      <span class="section-label">Paket Internet</span>
      <h2>Pilih Paket yang <span class="grad">Sesuai Kebutuhan</span> Anda</h2>
      <p>Semua paket sudah termasuk Internet Unlimited, WiFi Router, dan Instalasi Gratis. Diurutkan dari kecepatan terendah hingga tertinggi.</p>
    </div>

    <?= $regionPicker('Pilih wilayah paket') ?>

    <!-- SOROTAN YESFUN: paket unggulan, data per wilayah dari database -->
    <?php foreach ($yesfunList as $y): ?>
    <?php $yRegion = $y['wilayah']; $yPct = min(100, max(8, $y['bar'])); ?>
    <div class="yesfun-spotlight reveal js-region-item" data-avail="<?= e($yRegion) ?>"<?= $y['avail'][$wilayahDipilih] ? '' : ' hidden' ?>>
      <span class="ys-shine" aria-hidden="true"></span>
      <div class="ys-body">
        <span class="ys-badge"><?= ic('sparkle') ?>Paket Unggulan YESNET</span>
        <h3><?= e($y['nama']) ?></h3>
        <p class="ys-desc"><?= e($y['desc']) ?></p>
        <ul class="ys-meta">
          <li><?= ic('pin') ?><?= e($wilayahList[$yRegion] ?? '') ?> <small><?= e($wilayahKode[$yRegion] ?? '') ?></small></li>
          <li><?= ic('wifi') ?>Internet Unlimited</li>
          <li><?= ic('check') ?>Router &amp; Instalasi Gratis</li>
        </ul>
        <div class="ys-price">
          <?php if (!empty($y['pricing']['promo_aktif'])): ?>
            <del><?= e(rupiah($y['pricing']['harga_normal'])) ?></del><span class="discount-chip"><?= e($promoLabel($y)) ?></span>
            <strong><?= e(rupiah($y['pricing']['harga_akhir'])) ?></strong><small>/bulan</small>
          <?php elseif (($y['harga'][$yRegion] ?? null) !== null): ?>
            <span class="cur">Rp</span><strong><?= e($y['harga'][$yRegion]) ?></strong><small>/bulan</small>
          <?php else: ?>
            <strong>Hubungi kami</strong>
          <?php endif; ?>
        </div>
        <div class="ys-actions">
          <a href="<?= e($pilihUrl($y, $yRegion)) ?>" class="btn btn-light">Pilih <?= e($y['nama']) ?> <?= ic('arrow') ?></a>
          <a href="#promo" class="btn btn-ghost"><?= ic('gift') ?>Cek promo</a>
        </div>
      </div>
      <div class="ys-gauge" style="--p:<?= (int) $yPct ?>" aria-label="Kecepatan <?= e($formatSpeed((int) $y['mbps'])) ?>">
        <svg viewBox="0 0 120 120" aria-hidden="true">
          <defs><linearGradient id="ysg-<?= (int) $y['id'] ?>" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#7dd3fc"/><stop offset="1" stop-color="#ff6b7d"/></linearGradient></defs>
          <circle class="g-track" cx="60" cy="60" r="50" pathLength="100"/>
          <circle class="g-fill" cx="60" cy="60" r="50" pathLength="100" stroke="url(#ysg-<?= (int) $y['id'] ?>)"/>
        </svg>
        <div class="g-num"><b data-count="<?= (int) $y['mbps'] ?>"><?= (int) $y['mbps'] ?></b><small>Mbps</small></div>
        <span class="g-cap">Kecepatan hingga</span>
      </div>
    </div>
    <?php endforeach; ?>

    <?php if ($paket): ?>
    <div class="picker reveal">
      <div class="picker-title"><?= ic('sparkle') ?>Bingung memilih? Pilih kebutuhan Anda:</div>
      <div class="chips" role="group" aria-label="Kebutuhan internet">
        <?php foreach ($kebutuhan as $k): ?>
        <button type="button" class="chip" data-pick="<?= (int) ($pickIds[$wilayahDipilih][$k[0]] ?? 0) ?>"
          <?php foreach ($wilayahList as $kode => $nama): ?>data-pick-<?= e($kode) ?>="<?= (int) ($pickIds[$kode][$k[0]] ?? 0) ?>" <?php endforeach; ?>
          aria-pressed="false"><?= ic($k[2]) ?><?= e($k[1]) ?></button>
        <?php endforeach; ?>
      </div>
      <p class="picker-result" id="pick-result" aria-live="polite"></p>
    </div>
    <?php endif; ?>

    <div class="packages-grid">
      <?php foreach ($paket as $p): ?>
      <?php $pReg = $p['wilayah']; $gbps = $formatGbps((int) $p['mbps']); ?>
      <article class="package-card reveal tilt <?= e($p['kelas']) ?><?= $p['unggulan'] ? ' featured' : '' ?>"
        data-id="<?= e($p['id']) ?>" data-name="<?= e($p['nama']) ?>" data-speed="<?= (int)$p['mbps'] ?>"
        data-price="<?= e($p['harga'][$wilayahDipilih] ?? '') ?>" data-region="<?= e($pReg) ?>"
        data-price-normal="<?= e((string) $p['pricing']['harga_normal']) ?>"
        data-price-promo="<?= e((string) $p['pricing']['harga_akhir']) ?>"
        data-promo-active="<?= !empty($p['pricing']['promo_aktif']) ? '1' : '0' ?>"
        data-promo-label="<?= e($promoLabel($p)) ?>"
        data-avail="<?= e(implode(' ', array_keys(array_filter($p['avail'])))) ?>"
        <?php foreach ($wilayahList as $kode => $nama): ?>data-price-<?= e($kode) ?>="<?= e($p['harga'][$kode] ?? '') ?>" data-raw-<?= e($kode) ?>="<?= e($p['raw'][$kode] ?? '') ?>" data-speed-<?= e($kode) ?>="<?= (int)($p['speed'][$kode] ?? $p['mbps']) ?>" <?php endforeach; ?>
        <?= $p['avail'][$wilayahDipilih] ? '' : 'hidden' ?>>
        <?php if ($p['unggulan']): ?><div class="popular-label featured-label"><?= ic('sparkle') ?>Paket Unggulan</div><?php endif; ?>
        <div class="package-top">
          <div class="package-icon"><?= ic($p['icon']) ?></div>
          <div><h3><?= e($p['nama']) ?></h3><small><?= e($p['desc']) ?></small></div>
        </div>
        <span class="package-region"><?= ic('pin') ?><?= e($wilayahList[$pReg] ?? '') ?><b><?= e($wilayahKode[$pReg] ?? '') ?></b></span>
        <div class="package-speed"><?= ic('wifi') ?><span><?= e($formatSpeed((int) $p['mbps'])) ?></span><?php if ($gbps): ?><em class="speed-gbps"><?= e($gbps) ?></em><?php endif; ?></div>
        <div class="speed-bar" aria-hidden="true"><i style="--w:<?= (int) $p['bar'] ?>%"></i></div>
        <div class="package-price">
          <?php if (!empty($p['pricing']['promo_aktif'])): ?>
          <del class="price-normal"><?= e(rupiah($p['pricing']['harga_normal'])) ?></del>
          <span class="discount-chip"><?= e($promoLabel($p)) ?></span>
          <strong class="price-current"><?= e(rupiah($p['pricing']['harga_akhir'])) ?></strong><small>/bulan</small>
          <?php else: ?>
            <?php $hg = $p['harga'][$pReg] ?? null; if ($hg !== null): ?><span class="cur">Rp</span><?= e($hg) ?><small>/bulan</small><?php else: ?><span class="cur">Hubungi kami</span><?php endif; ?>
          <?php endif; ?>
        </div>
        <a class="package-promo" href="#promo"><?= ic('gift') ?><?= !empty($p['pricing']['promo_aktif']) ? 'Lihat detail promo' : 'Lihat promo paket' ?></a>
        <ul>
          <li><?= ic('check') ?>Internet Unlimited</li>
          <li><?= ic('check') ?>WiFi Router</li>
          <li><?= ic('check') ?>Instalasi Gratis</li>
        </ul>
        <a href="<?= e($pilihUrl($p, $pReg !== '' ? $pReg : $wilayahDipilih)) ?>" class="package-button" aria-label="Pilih paket <?= e($p['nama']) ?> wilayah <?= e($wilayahList[$pReg] ?? $namaWilayah) ?>">Pilih Paket <?= ic('arrow') ?></a>
      </article>
      <?php endforeach; ?>
    </div>

    <div class="packages-empty" id="packages-empty"<?= $jumlahTampil ? ' hidden' : '' ?>>
      <?= ic('pin') ?>
      <h3>Paket untuk wilayah ini belum tersedia</h3>
      <p>Hubungi tim kami untuk info paket dan jadwal pemasangan di wilayah Anda.</p>
      <a href="<?= e($waUrl) ?>" class="btn btn-wa btn-sm" target="_blank" rel="noopener"><?= ic('chat') ?>Tanya lewat WhatsApp</a>
    </div>

    <p class="packages-note reveal">Butuh bantuan memilih? <a href="<?= e($waUrl) ?>" target="_blank" rel="noopener">Chat kami lewat WhatsApp</a></p>
  </div>
</section>

<!-- CARA BERLANGGANAN -->
<section id="alur" class="section steps-section">
  <div class="container">
    <div class="section-heading reveal">
      <span class="section-label">Cara Berlangganan</span>
      <h2>Berlangganan YesNet <span class="grad">Semudah 3 Langkah</span></h2>
      <p>Cukup cek alamat, pilih paket, lalu tunggu teknisi kami datang.</p>
    </div>

    <ol class="steps">
      <li class="step reveal">
        <span class="step-num">1</span>
        <div class="step-icon"><?= ic('pin') ?></div>
        <h3>Isi Biodata &amp; Cek Coverage</h3>
        <p>Isi data diri terlebih dahulu agar tercatat sebagai calon pelanggan, lalu lanjutkan pengecekan jaringan.</p>
        <a href="<?= e(appUrl('biodata.php')) ?>" class="step-link">Isi biodata dulu <?= ic('arrow') ?></a>
      </li>
      <li class="step reveal">
        <span class="step-num">2</span>
        <div class="step-icon"><?= ic('box') ?></div>
        <h3>Pilih Paket &amp; Daftar</h3>
        <p>Pilih paket yang sesuai, daftar sebagai customer, lalu lakukan pembayaran.</p>
        <a href="#paket" class="step-link">Lihat paket <?= ic('arrow') ?></a>
      </li>
      <li class="step reveal">
        <span class="step-num">3</span>
        <div class="step-icon"><?= ic('wifi') ?></div>
        <h3>Instalasi &amp; Aktif</h3>
        <p>Teknisi memasang sesuai jadwal. Setelah aktif, pantau layanan lewat dashboard.</p>
        <a href="<?= e($loginUrl) ?>" class="step-link"><?= e($loginLabel) ?> <?= ic('arrow') ?></a>
      </li>
    </ol>

    <details class="flow-details reveal">
      <summary>Lihat detail alur lengkap <?= ic('chev', 'chev') ?></summary>
      <div class="flow-body">
        <p class="flow-legend"><span class="who you">Anda</span> yang melakukan &nbsp; <span class="who us">Tim YesNet</span> yang mengurus</p>
        <ol class="timeline">
          <?php foreach ($langkah as $n => $s): ?>
          <li class="tl-item" style="--k:<?= (int) $n ?>">
            <span class="tl-dot"><?= $s[2] === 'us' && $n === count($langkah) - 1 ? ic('check') : (int) ($n + 1) ?></span>
            <div class="tl-card">
              <div class="tl-head"><h4><?= e($s[1]) ?></h4><span class="who <?= e($s[2]) ?>"><?= $s[2] === 'you' ? 'Anda' : 'Tim YesNet' ?></span></div>
              <p><?= e($s[3]) ?></p>
            </div>
          </li>
          <?php endforeach; ?>
        </ol>
        <div class="flow-quick">
          <?php foreach ($pintas as $q): ?>
          <a href="<?= e($q[1]) ?>" class="btn btn-outline btn-sm"><?= ic($q[2]) ?><?= e($q[0]) ?></a>
          <?php endforeach; ?>
        </div>
      </div>
    </details>
  </div>
</section>

<!-- COVERAGE -->
<section id="coverage" class="section coverage-section">
  <div class="container">
    <div class="coverage-box reveal">
      <div class="coverage-content">
        <div class="coverage-heading">
          <div class="coverage-icon"><?= ic('pin') ?></div>
          <div><h2>Cek Coverage</h2><p>Pastikan alamat Anda sudah terjangkau jaringan YesNet.</p></div>
        </div>
        <form action="<?= e(appUrl('biodata.php')) ?>" method="get" class="coverage-form">
          <input type="hidden" name="next" value="coverage">
          <button type="submit" class="btn btn-light"><span>Isi Biodata &amp; Cek Coverage</span><?= ic('arrow') ?></button>
        </form>
        <div class="coverage-steps">
          <div class="coverage-step"><b>1</b><div><strong>Masukkan Alamat</strong><small>Ketik alamat lengkap rumah Anda</small></div></div>
          <div class="coverage-step"><b>2</b><div><strong>Cek Ketersediaan</strong><small>Kami cek jaringan di lokasi Anda</small></div></div>
          <div class="coverage-step"><b>3</b><div><strong>Pilih Paket</strong><small>Dapatkan rekomendasi paket terbaik</small></div></div>
        </div>
      </div>
      <div class="coverage-map" aria-hidden="true">
        <div class="map-ring"></div><div class="map-ring r2"></div>
        <div class="map-pin"><?= ic('pin') ?></div>
        <div class="coverage-status"><i><?= ic('check') ?></i><div><strong>Jaringan YesNet</strong><small>Cek ketersediaan di lokasi Anda</small></div></div>
      </div>
    </div>
  </div>
</section>

<!-- FAQ -->
<section id="faq" class="section faq-section">
  <div class="container">
    <div class="section-heading reveal">
      <span class="section-label">FAQ</span>
      <h2>Pertanyaan yang <span class="grad">Sering Ditanyakan</span></h2>
      <p>Belum menemukan jawabannya? Tim kami siap membantu.</p>
    </div>
    <div class="faq-list">
      <?php foreach ($faq as $i => $q): ?>
      <details class="faq-item reveal"<?= $i === 0 ? ' open' : '' ?>>
        <summary><?= e($q[0]) ?><?= ic('chev', 'chev') ?></summary>
        <p><?= e($q[1]) ?></p>
      </details>
      <?php endforeach; ?>
    </div>

    <div class="cta-band reveal">
      <div><h3>Siap menikmati internet yang lebih cepat?</h3><p>Cek alamat Anda sekarang atau langsung pilih paket.</p></div>
      <div class="cta-actions">
        <a href="<?= e(appUrl('biodata.php')) ?>?next=coverage" class="btn btn-light"><?= ic('user') ?>Isi Biodata &amp; Cek Coverage</a>
        <a href="#paket" class="btn btn-ghost">Pilih Paket</a>
      </div>
    </div>
  </div>
</section>
</main>

<footer id="kontak">
  <div class="container">
    <div class="footer-inner">
      <div class="footer-brand">
        <a href="#home" class="brand footer-logo" aria-label="YESNET"><img class="footer-brand-image" src="logo-yesnet.png" alt="YESNET"></a>
        <p>Internet Cepat &amp; Stabil untuk rumah, keluarga, dan bisnis Anda.</p>
        <a href="<?= e($waUrl) ?>" class="btn btn-wa btn-sm" target="_blank" rel="noopener"><?= ic('chat') ?>Chat WhatsApp</a>
      </div>
      <div class="footer-column"><h4>Tautan Cepat</h4>
        <a href="#home">Home</a><a href="#keunggulan">Keunggulan</a><a href="#promo">Promo</a><a href="#paket">Paket</a><a href="#alur">Cara Daftar</a><a href="#faq">FAQ</a></div>
      <div class="footer-column"><h4>Hubungi Kami</h4>
        <a href="tel:<?= e($telp) ?>"><?= ic('phone') ?><?= e($telp) ?></a>
        <a href="mailto:<?= e($email) ?>"><?= ic('mail') ?><?= e($email) ?></a>
        <a href="<?= e(appUrl('biodata.php')) ?>?next=coverage" id="footer-alamat" data-alamat-jakarta="<?= e($alamatJakarta) ?>" data-alamat-surabaya="<?= e($alamatSurabaya) ?>"><?= ic('pin') ?><span class="addr-text"><?= e($alamat) ?></span></a></div>
      <div class="footer-column"><h4>Ikuti Kami</h4>
        <div class="social-links">
          <?php foreach ($sosmed as $key => $sm): $ext = $sm['url'] !== '' && $sm['url'] !== '#'; ?>
          <a href="<?= e($sm['url'] !== '' ? $sm['url'] : '#') ?>" class="social-link s-<?= e($key) ?>" aria-label="<?= e($sm['label']) ?> YesNet" title="<?= e($sm['label']) ?>"<?= $ext ? ' target="_blank" rel="noopener noreferrer"' : '' ?>><i class="fa-brands <?= e($sm['icon']) ?>" aria-hidden="true"></i><span class="sr-only"><?= e($sm['label']) ?></span></a>
          <?php endforeach; ?>
        </div></div></div>
    </div>
    <div class="footer-bottom"><span>© <?= date('Y') ?> YesNet. All rights reserved.</span><span>Internet Cepat &amp; Stabil</span></div>
  </div>
</footer>

<!-- AKSES CEPAT -->
<a href="<?= e($waUrl) ?>" class="wa-float" target="_blank" rel="noopener" aria-label="Chat WhatsApp YesNet"><?= ic('chat') ?><span>Chat WhatsApp</span></a>
<div class="mbar" id="mbar">
  <a href="<?= e(appUrl('biodata.php')) ?>?next=coverage" class="btn btn-outline"><?= ic('user') ?>Isi Biodata</a>
  <a href="#paket" class="btn btn-primary">Pilih Paket</a>
</div>

<script src="assets/js/landing.js?v=<?= $jsVer ?>" defer></script>
</body>
</html>