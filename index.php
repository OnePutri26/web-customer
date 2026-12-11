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


/* =========================================================================
   DATA TAMPILAN HOMEPAGE (redesign fase 4)
   Semua angka paket & harga berasal dari $paket (tabel paket_wifi) di atas.
   Tidak ada harga, kecepatan, atau klaim teknis yang ditulis manual.
   ========================================================================= */

/* Harga termurah di wilayah terpilih, untuk ringkasan di hero. */
$hargaMulai = null;
foreach ($paketWilayahDipilih as $p) {
    $h = (float) ($p['pricing']['harga_akhir'] ?? 0);
    if ($h > 0 && ($hargaMulai === null || $h < $hargaMulai)) {
        $hargaMulai = $h;
    }
}

$coverageUrl = appUrl('biodata.php') . '?next=coverage';
$statusUrl   = appUrl('redirect.php');
$lupaUrl     = appUrl('lupa_password.php');
$telpTampil  = '0' . substr($telp, 2);

$keunggulan = [
    ['wifi',    'Jaringan fiber optic', 'Koneksi kabel fiber langsung ke rumah atau tempat usaha Anda.'],
    ['check',   'Instalasi gratis',     'Biaya pemasangan dan WiFi router sudah termasuk di semua paket.'],
    ['tag',     'Harga jelas',          'Harga bulanan tampil sejak awal. Tagihan dan pembayaran bisa dicek di dashboard.'],
    ['headset', 'Bantuan mudah',        'Tim kami bisa dihubungi lewat WhatsApp, telepon, atau email.'],
];

/* Alur berlangganan sesuai proses sistem: biodata → coverage → paket → daftar → bayar → pemasangan. */
$langkah = [
    ['pin',   'Cek coverage',             'Anda',       'Isi nama, nomor WhatsApp, dan alamat. Lalu tandai lokasi rumah di peta untuk mengecek jaringan.'],
    ['box',   'Pilih paket',              'Anda',       'Jika alamat terjangkau, pilih paket yang sesuai kebutuhan.'],
    ['user',  'Buat akun',                'Anda',       'Daftar akun pelanggan. Nomor pelanggan (CID) dibuat otomatis oleh sistem.'],
    ['card',  'Bayar tagihan pertama',    'Anda',       'Bayar online lewat transfer bank, e-wallet, atau QRIS. Status pembayaran diperbarui otomatis.'],
    ['tool',  'Survei & pemasangan',      'Tim YESNET', 'Tim kami menghubungi Anda untuk jadwal, lalu teknisi memasang jaringan.'],
    ['check', 'Internet aktif',           'Tim YESNET', 'Layanan aktif. Pantau tagihan dan status layanan di dashboard pelanggan.'],
];

$faq = [
    ['Bagaimana cara berlangganan YESNET?', 'Klik "Cek Coverage", isi data diri dan alamat, lalu tandai lokasi Anda di peta. Jika jaringan tersedia, pilih paket, buat akun, dan bayar tagihan pertama secara online. Setelah itu tim kami menjadwalkan pemasangan.'],
    ['Apakah ada biaya instalasi?', 'Tidak. Semua paket sudah termasuk instalasi dan WiFi router.'],
    ['Apakah harga paket sama di Jakarta dan Jawa Timur?', 'Belum tentu. Harga, kecepatan, dan ketersediaan paket mengikuti wilayah. Pilih wilayah di bagian Paket Internet untuk melihat daftar yang berlaku.'],
    ['Bagaimana promo berlangganan dihitung?', 'Harga normal adalah tarif bulanan dikalikan seluruh bulan layanan. Anda hanya membayar bulan yang dibayar; bulan bonus tidak dikenakan biaya.'],
    ['Bagaimana jika alamat saya belum terjangkau?', 'Di halaman hasil pengecekan, Anda bisa mengirim permintaan perluasan jaringan agar area Anda dipertimbangkan.'],
    ['Apa itu CID?', 'CID adalah nomor pelanggan YESNET yang dibuat otomatis saat Anda mendaftar. Nomor ini tampil di dashboard dan dipakai saat menghubungi layanan pelanggan.'],
    ['Bagaimana cara membayar?', 'Pembayaran dilakukan online melalui halaman pembayaran resmi (transfer bank/virtual account, e-wallet, atau QRIS). Status lunas dikonfirmasi otomatis oleh sistem, bukan dari tangkapan layar.'],
    ['Bagaimana memantau pesanan dan layanan?', 'Masuk ke akun Anda. Halaman status pesanan menampilkan tahap pemasangan, dan dashboard menampilkan paket, CID, serta tagihan.'],
    ['Saya lupa password, bagaimana?', 'Buka halaman Masuk lalu pilih "Lupa password". Kode verifikasi akan dikirim ke email atau WhatsApp yang terdaftar.'],
];

/* Rekomendasi kebutuhan → paket di wilayah terpilih (dihitung di atas). */
$pilihanKebutuhan = $pickIds[$wilayahDipilih] ?? [0, 0, 0, 0];

$promoDefaultPackage = $paketWilayahDipilih[0] ?? null;

if (!function_exists('e')) { function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('ic')) { function ic($n, $c = '') { return '<svg class="ic' . ($c ? ' ' . $c : '') . '" aria-hidden="true" focusable="false"><use href="#i-' . $n . '"/></svg>'; } }

$assetVer = static function (string $path): string {
    $t = @filemtime(__DIR__ . '/' . $path);
    return $path . '?v=' . ($t ?: '1');
};
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>YESNET – Internet Fiber untuk Rumah &amp; Usaha di <?= e($namaWilayah) ?></title>
<meta name="description" content="YESNET menyediakan internet fiber optic untuk rumah dan usaha di Jakarta dan Jawa Timur. Cek coverage alamat Anda, bandingkan paket dan harga, lalu berlangganan secara online.">
<meta name="theme-color" content="#103b73">
<link rel="canonical" href="index.php">
<meta property="og:type" content="website">
<meta property="og:title" content="YESNET – Internet Fiber untuk Rumah &amp; Usaha">
<meta property="og:description" content="Cek coverage, bandingkan paket, dan berlangganan internet fiber YESNET secara online. Instalasi gratis.">
<meta property="og:image" content="logo-yesnet.png">
<link rel="icon" type="image/png" href="logo-yesnet.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="<?= e($assetVer('assets/css/design-system.css')) ?>">
<link rel="stylesheet" href="<?= e($assetVer('assets/css/home.css')) ?>">
<script src="<?= e($assetVer('assets/js/home.js')) ?>" defer></script>
</head>
<body class="yn-scope home">
<a class="yn-skip-link" href="#konten">Lewati ke konten utama</a>

<!-- Ikon (SVG sprite, tanpa pustaka eksternal) -->
<svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false">
<symbol id="i-wifi" viewBox="0 0 24 24"><path d="M2 8.8a15 15 0 0 1 20 0M5.5 12.3a10 10 0 0 1 13 0M9 15.7a5 5 0 0 1 6 0"/><circle cx="12" cy="19" r="1" fill="currentColor"/></symbol>
<symbol id="i-check" viewBox="0 0 24 24"><path d="m5 12 5 5 9-10"/></symbol>
<symbol id="i-tag" viewBox="0 0 24 24"><path d="M3 12V4h8l10 10-8 8z"/><circle cx="7.5" cy="8.5" r="1"/></symbol>
<symbol id="i-headset" viewBox="0 0 24 24"><path d="M4 14v-2a8 8 0 0 1 16 0v2"/><rect x="3" y="14" width="4" height="6" rx="1"/><rect x="17" y="14" width="4" height="6" rx="1"/></symbol>
<symbol id="i-pin" viewBox="0 0 24 24"><path d="M12 22s7-6.5 7-12a7 7 0 0 0-14 0c0 5.5 7 12 7 12z"/><circle cx="12" cy="10" r="2.5"/></symbol>
<symbol id="i-user" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></symbol>
<symbol id="i-box" viewBox="0 0 24 24"><path d="m12 3 9 5-9 5-9-5zM3 13l9 5 9-5"/></symbol>
<symbol id="i-tool" viewBox="0 0 24 24"><path d="M14.5 6.5a4 4 0 0 0 5 5L21 13l-8 8-4-4 8-8zM3 21l5-5"/></symbol>
<symbol id="i-card" viewBox="0 0 24 24"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/></symbol>
<symbol id="i-arrow" viewBox="0 0 24 24"><path d="M5 12h14m-6-6 6 6-6 6"/></symbol>
<symbol id="i-menu" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/></symbol>
<symbol id="i-close" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6 6 18"/></symbol>
<symbol id="i-chat" viewBox="0 0 24 24"><path d="M21 12a8 8 0 0 1-11.6 7.1L3 21l1.9-5.8A8 8 0 1 1 21 12z"/></symbol>
<symbol id="i-phone" viewBox="0 0 24 24"><path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2z"/></symbol>
<symbol id="i-mail" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></symbol>
<symbol id="i-chev" viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></symbol>
<symbol id="i-gift" viewBox="0 0 24 24"><rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13M5 12v8a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-8M7.5 8a2.5 2.5 0 1 1 0-5C10 3 12 8 12 8s2-5 4.5-5a2.5 2.5 0 1 1 0 5"/></symbol>
<symbol id="i-search" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m21 21-5-5"/></symbol>
<symbol id="i-link" viewBox="0 0 24 24"><path d="M10 14a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1M14 10a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1"/></symbol>
</svg>

<!-- ================= HEADER & NAVIGASI ================= -->
<header class="hm-header" id="atas">
  <div class="yn-container hm-header__inner">
    <a href="index.php" class="hm-brand" aria-label="YESNET – beranda">
      <img src="logo-yesnet.png" alt="YESNET" width="110" height="48">
    </a>

    <nav class="hm-nav" id="hm-nav" aria-label="Menu utama">
      <a href="#paket">Paket &amp; Harga</a>
      <a href="#coverage">Cek Coverage</a>
      <a href="#cara">Cara Berlangganan</a>
      <a href="#faq">FAQ</a>
      <a href="#bantuan">Bantuan</a>
      <div class="hm-nav__mobile-extra">
        <a class="yn-btn yn-btn--secondary yn-btn--block" href="<?= e($loginUrl) ?>"><?= ic('user') ?><?= e($loggedIn ? 'Dashboard Saya' : 'Masuk Pelanggan') ?></a>
        <a class="yn-btn yn-btn--primary yn-btn--block" href="<?= e($coverageUrl) ?>"><?= ic('pin') ?>Cek Coverage</a>
      </div>
    </nav>

    <div class="hm-header__actions">
      <a class="hm-login" href="<?= e($loginUrl) ?>"><?= ic('user') ?><span><?= e($loggedIn ? 'Dashboard Saya' : 'Masuk') ?></span></a>
      <a class="yn-btn yn-btn--primary yn-btn--sm hm-header__cta" href="<?= e($coverageUrl) ?>">Cek Coverage</a>
      <button type="button" class="hm-menu-btn" aria-controls="hm-nav" aria-expanded="false" aria-label="Buka menu">
        <span class="hm-menu-btn__open"><?= ic('menu') ?></span><span class="hm-menu-btn__close"><?= ic('close') ?></span>
      </button>
    </div>
  </div>
</header>

<main id="konten" tabindex="-1">

<!-- ================= HERO ================= -->
<section class="hm-hero" aria-labelledby="hero-judul">
  <div class="yn-container hm-hero__grid">
    <div class="hm-hero__text">
      <p class="hm-eyebrow"><?= ic('wifi') ?>Internet fiber optic · Jakarta &amp; Jawa Timur</p>
      <h1 id="hero-judul" class="yn-h1">Internet rumah dan usaha yang cepat, stabil, dan mudah dipasang</h1>
      <p class="yn-lead">YESNET menyediakan layanan internet fiber optic dengan instalasi gratis. Cek dulu apakah alamat Anda sudah terjangkau, lalu pilih paket dan berlangganan secara online.</p>

      <div class="hm-hero__cta">
        <a class="yn-btn yn-btn--primary yn-btn--lg" href="<?= e($coverageUrl) ?>"><?= ic('pin') ?>Cek Coverage Alamat Saya</a>
        <a class="yn-btn yn-btn--secondary yn-btn--lg" href="#paket"><?= ic('box') ?>Lihat Paket &amp; Harga</a>
      </div>
      <p class="hm-hero__links">
        Sudah berlangganan?
        <a href="<?= e($loginUrl) ?>"><?= e($loggedIn ? 'Buka dashboard' : 'Masuk ke akun') ?></a>
        · <a href="<?= e($statusUrl) ?>">Cek status pesanan</a>
      </p>
    </div>

    <aside class="hm-hero__card yn-card yn-card--raised" aria-label="Ringkasan layanan wilayah <?= e($namaWilayah) ?>">
      <p class="hm-hero__card-label">Wilayah <?= e($namaWilayah) ?></p>
      <?php if ($hargaMulai !== null): ?>
        <p class="hm-hero__price"><small>Paket mulai</small><strong><?= e(rupiah($hargaMulai)) ?></strong><small>/bulan</small></p>
        <p class="yn-small yn-muted"><?= (int) $jumlahTampil ?> pilihan paket tersedia</p>
      <?php else: ?>
        <p class="hm-hero__price"><strong>Paket segera tersedia</strong></p>
        <p class="yn-small yn-muted">Hubungi kami untuk informasi paket di wilayah ini.</p>
      <?php endif; ?>
      <ul class="hm-check">
        <li><?= ic('check') ?>Internet unlimited, tanpa batas kuota</li>
        <li><?= ic('check') ?>Instalasi &amp; WiFi router gratis</li>
        <li><?= ic('check') ?>Bayar online, status otomatis</li>
        <li><?= ic('check') ?>Pantau tagihan di dashboard</li>
      </ul>
      <div class="hm-region" role="group" aria-label="Pilih wilayah">
        <?php foreach ($wilayahList as $kode => $nama): ?>
          <a href="?wilayah=<?= e($kode) ?>#paket" class="hm-region__btn<?= $wilayahDipilih === $kode ? ' is-active' : '' ?>"<?= $wilayahDipilih === $kode ? ' aria-current="true"' : '' ?>><?= ic('pin') ?><?= e($nama) ?></a>
        <?php endforeach; ?>
      </div>
    </aside>
  </div>
</section>

<!-- ================= TENTANG & KEUNGGULAN ================= -->
<section class="hm-section" id="tentang" aria-labelledby="tentang-judul">
  <div class="yn-container">
    <div class="hm-head">
      <h2 id="tentang-judul" class="yn-h2">Kenapa memilih YESNET?</h2>
      <p class="yn-lead">YESNET adalah penyedia internet fiber optic untuk rumah, keluarga, dan usaha di wilayah Jakarta dan Jawa Timur.</p>
    </div>
    <ul class="hm-features">
      <?php foreach ($keunggulan as $k): ?>
        <li class="yn-card">
          <span class="hm-icon"><?= ic($k[0]) ?></span>
          <h3><?= e($k[1]) ?></h3>
          <p><?= e($k[2]) ?></p>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
</section>

<!-- ================= PAKET INTERNET ================= -->
<section class="hm-section hm-section--muted" id="paket" aria-labelledby="paket-judul">
  <div class="yn-container">
    <div class="hm-head">
      <h2 id="paket-judul" class="yn-h2">Paket internet &amp; harga</h2>
      <p class="yn-lead">Semua paket termasuk internet unlimited, WiFi router, dan instalasi gratis. Harga per bulan.</p>
    </div>

    <div class="hm-toolbar">
      <div class="hm-tabs" role="group" aria-label="Wilayah pemasangan">
        <?php foreach ($wilayahList as $kode => $nama): ?>
          <a href="?wilayah=<?= e($kode) ?>#paket" class="hm-tab<?= $wilayahDipilih === $kode ? ' is-active' : '' ?>"<?= $wilayahDipilih === $kode ? ' aria-current="true"' : '' ?>>
            <?= e($nama) ?> <span class="hm-tab__count"><?= (int) ($jumlahPerWilayah[$kode] ?? 0) ?></span>
          </a>
        <?php endforeach; ?>
      </div>

      <?php if ($paketWilayahDipilih): ?>
      <div class="hm-needs" role="group" aria-label="Bantu saya memilih">
        <span class="hm-needs__label">Bantu pilih:</span>
        <?php foreach ($kebutuhan as $k): ?>
          <button type="button" class="hm-chip" data-pick="<?= (int) ($pilihanKebutuhan[$k[0]] ?? 0) ?>" aria-pressed="false"><?= e($k[1]) ?></button>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
    <p class="hm-needs__result" id="hm-needs-result" aria-live="polite"></p>

    <?php if ($paketWilayahDipilih): ?>
      <div class="hm-plans">
        <?php foreach ($paketWilayahDipilih as $p): ?>
          <?php
            $pr = $p['pricing'];
            $promoAktif = !empty($pr['promo_aktif']);
            $gbps = $formatGbps((int) $p['mbps']);
          ?>
          <article class="yn-card hm-plan<?= $p['unggulan'] ? ' is-featured' : '' ?>" data-plan-id="<?= (int) $p['id'] ?>" aria-labelledby="plan-<?= (int) $p['id'] ?>">
            <?php if ($p['unggulan'] || $promoAktif): ?>
            <div class="hm-plan__badges">
              <?php if ($p['unggulan']): ?><span class="yn-badge yn-badge--info">Paling diminati</span><?php endif; ?>
              <?php if ($promoAktif): ?><span class="yn-badge yn-badge--promo"><?= e($promoLabel($p)) ?></span><?php endif; ?>
            </div>
            <?php endif; ?>
            <h3 id="plan-<?= (int) $p['id'] ?>" class="hm-plan__name"><?= e($p['nama']) ?></h3>
            <p class="hm-plan__desc"><?= e($p['desc']) ?></p>
            <p class="hm-plan__speed"><strong><?= e(number_format((int) $p['mbps'], 0, ',', '.')) ?></strong> Mbps<?php if ($gbps): ?> <span class="yn-muted">(<?= e($gbps) ?>)</span><?php endif; ?></p>
            <div class="hm-plan__bar" aria-hidden="true"><i style="width:<?= (int) $p['bar'] ?>%"></i></div>
            <div class="hm-plan__price">
              <?php if ($promoAktif): ?>
                <del><?= e(rupiah($pr['harga_normal'])) ?></del>
                <strong><?= e(rupiah($pr['harga_akhir'])) ?></strong><small>/bulan</small>
              <?php elseif ((float) $pr['harga_normal'] > 0): ?>
                <strong><?= e(rupiah($pr['harga_normal'])) ?></strong><small>/bulan</small>
              <?php else: ?>
                <strong class="hm-plan__ask">Hubungi kami</strong>
              <?php endif; ?>
            </div>
            <ul class="yn-plan__features">
              <li>Internet unlimited</li>
              <li>WiFi router</li>
              <li>Instalasi gratis</li>
            </ul>
            <a class="yn-btn <?= $p['unggulan'] ? 'yn-btn--primary' : 'yn-btn--secondary' ?> yn-btn--block" href="<?= e($pilihUrl($p, $wilayahDipilih)) ?>" aria-label="Pilih paket <?= e($p['nama']) ?>">Pilih <?= e($p['nama']) ?><?= ic('arrow') ?></a>
          </article>
        <?php endforeach; ?>
      </div>
      <p class="hm-note">Setelah memilih paket, Anda akan diminta mengecek coverage alamat terlebih dahulu. Butuh saran? <a href="<?= e($waUrl) ?>" target="_blank" rel="noopener">Tanya lewat WhatsApp</a>.</p>
    <?php else: ?>
      <div class="yn-card yn-state">
        <div class="yn-state__icon" aria-hidden="true">i</div>
        <p class="yn-state__title">Paket untuk wilayah <?= e($namaWilayah) ?> belum tersedia</p>
        <p class="yn-state__text">Hubungi tim kami untuk informasi paket dan jadwal pemasangan di wilayah Anda.</p>
        <a class="yn-btn yn-btn--whatsapp" href="<?= e($waUrl) ?>" target="_blank" rel="noopener"><?= ic('chat') ?>Tanya lewat WhatsApp</a>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php if ($promoPlans && $promoDefaultPackage): ?>
<!-- ================= PROMO BERLANGGANAN ================= -->
<section class="hm-section" id="promo" aria-labelledby="promo-judul">
  <div class="yn-container">
    <div class="hm-head">
      <h2 id="promo-judul" class="yn-h2">Promo bayar di muka</h2>
      <p class="yn-lead">Bayar beberapa bulan sekaligus dan dapatkan bulan bonus. Pilih paket untuk melihat total pembayarannya.</p>
    </div>

    <div class="yn-card hm-promo" id="hm-promo" data-biodata-url="<?= e(appUrl('biodata.php')) ?>" data-region="<?= e($wilayahDipilih) ?>">
      <div class="yn-field hm-promo__select">
        <label class="yn-label" for="hm-promo-paket">Paket di wilayah <?= e($namaWilayah) ?></label>
        <select class="yn-select" id="hm-promo-paket">
          <?php foreach ($paketWilayahDipilih as $p): ?>
            <option value="<?= (int) $p['id'] ?>" data-monthly="<?= e((string) (float) $p['pricing']['harga_normal']) ?>"<?= (int) $p['id'] === (int) $promoDefaultPackage['id'] ? ' selected' : '' ?>>
              <?= e($p['nama']) ?> · <?= e($formatSpeed((int) $p['mbps'])) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <span class="yn-hint">Promo dihitung dari tarif bulanan normal dan tidak digabung dengan diskon bulanan.</span>
      </div>

      <div class="hm-promo__plans">
        <?php foreach ($promoPlans as $code => $plan): ?>
          <?php
            $d = subscriptionPromoDetails((float) $promoDefaultPackage['pricing']['harga_normal'], (string) $code);
            $href = appUrl('biodata.php') . '?' . http_build_query([
                'paket'   => (int) $promoDefaultPackage['id'],
                'wilayah' => $wilayahDipilih,
                'promo'   => $code,
            ]);
          ?>
          <article class="hm-promo__plan" data-plan="<?= e($code) ?>" data-pay="<?= (int) $plan['bayar_bulan'] ?>" data-total="<?= (int) $plan['total_bulan'] ?>">
            <h3><?= e($plan['nama']) ?></h3>
            <p class="hm-promo__math">Bayar <strong><?= (int) $plan['bayar_bulan'] ?> bulan</strong>, gratis <strong><?= (int) $plan['bonus_bulan'] ?> bulan</strong></p>
            <dl class="yn-summary">
              <div class="yn-summary__row"><dt>Masa layanan</dt><dd><?= (int) $plan['total_bulan'] ?> bulan</dd></div>
              <div class="yn-summary__row"><dt>Harga normal</dt><dd><del data-normal><?= e(rupiah($d['harga_normal'])) ?></del></dd></div>
              <div class="yn-summary__row"><dt>Anda hemat</dt><dd data-hemat><?= e(rupiah($d['hemat'])) ?></dd></div>
              <div class="yn-summary__row yn-summary__total"><dt>Total bayar</dt><dd data-bayar><?= e(rupiah($d['total_bayar'])) ?></dd></div>
            </dl>
            <a class="yn-btn yn-btn--secondary yn-btn--block" data-promo-link href="<?= e($href) ?>">Pilih <?= e($plan['nama']) ?></a>
          </article>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- ================= CEK COVERAGE ================= -->
<section class="hm-section hm-section--muted" id="coverage" aria-labelledby="coverage-judul">
  <div class="yn-container hm-coverage">
    <div>
      <h2 id="coverage-judul" class="yn-h2">Cek jaringan di alamat Anda</h2>
      <p class="yn-lead">Pastikan alamat Anda sudah terjangkau jaringan YESNET sebelum memilih paket. Prosesnya kurang dari 2 menit.</p>
      <ol class="hm-mini-steps">
        <li><strong>Isi data singkat</strong><span>Nama, nomor WhatsApp, dan alamat pemasangan.</span></li>
        <li><strong>Tandai lokasi di peta</strong><span>Geser pin ke atap rumah atau tempat usaha Anda.</span></li>
        <li><strong>Lihat hasilnya</strong><span>Jika terjangkau, lanjut pilih paket. Jika belum, Anda bisa mengajukan perluasan jaringan.</span></li>
      </ol>
      <a class="yn-btn yn-btn--primary yn-btn--lg" href="<?= e($coverageUrl) ?>"><?= ic('pin') ?>Mulai Cek Coverage</a>
    </div>
    <div class="yn-card hm-coverage__info">
      <h3 class="yn-h3">Wilayah layanan</h3>
      <ul class="hm-check">
        <?php foreach ($wilayahList as $kode => $nama): ?>
          <li><?= ic('pin') ?><span><strong><?= e($nama) ?></strong> · <?= (int) ($jumlahPerWilayah[$kode] ?? 0) ?> paket</span></li>
        <?php endforeach; ?>
      </ul>
      <p class="yn-small yn-muted">Ketersediaan dihitung dari jarak lokasi Anda ke titik jaringan (ODP) terdekat. Hasil akhir dipastikan saat survei teknisi.</p>
    </div>
  </div>
</section>

<!-- ================= CARA BERLANGGANAN ================= -->
<section class="hm-section" id="cara" aria-labelledby="cara-judul">
  <div class="yn-container">
    <div class="hm-head">
      <h2 id="cara-judul" class="yn-h2">Cara berlangganan</h2>
      <p class="yn-lead">Enam langkah dari pengecekan alamat sampai internet aktif. Langkah yang diberi tanda "Tim YESNET" kami yang mengurus.</p>
    </div>
    <ol class="hm-steps">
      <?php foreach ($langkah as $n => $s): ?>
        <li class="hm-step">
          <span class="hm-step__num" aria-hidden="true"><?= (int) ($n + 1) ?></span>
          <div>
            <h3><?= e($s[1]) ?> <span class="yn-badge <?= $s[2] === 'Anda' ? 'yn-badge--neutral' : 'yn-badge--info' ?>"><?= e($s[2]) ?></span></h3>
            <p><?= e($s[3]) ?></p>
          </div>
        </li>
      <?php endforeach; ?>
    </ol>
    <div class="hm-center">
      <a class="yn-btn yn-btn--primary" href="<?= e($coverageUrl) ?>">Mulai dari langkah 1</a>
    </div>
  </div>
</section>

<!-- ================= FAQ ================= -->
<section class="hm-section hm-section--muted" id="faq" aria-labelledby="faq-judul">
  <div class="yn-container hm-faq">
    <div class="hm-head hm-head--left">
      <h2 id="faq-judul" class="yn-h2">Pertanyaan yang sering ditanyakan</h2>
      <p class="yn-lead">Belum menemukan jawaban? <a href="#bantuan">Hubungi kami</a>.</p>
    </div>
    <div class="hm-faq__list">
      <?php foreach ($faq as $i => $q): ?>
        <details class="hm-faq__item"<?= $i === 0 ? ' open' : '' ?>>
          <summary><?= e($q[0]) ?><?= ic('chev', 'hm-faq__chev') ?></summary>
          <p><?= e($q[1]) ?></p>
        </details>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- ================= BANTUAN ================= -->
<section class="hm-section" id="bantuan" aria-labelledby="bantuan-judul">
  <div class="yn-container">
    <div class="hm-head">
      <h2 id="bantuan-judul" class="yn-h2">Butuh bantuan?</h2>
      <p class="yn-lead">Tim layanan pelanggan YESNET siap membantu pertanyaan sebelum dan sesudah berlangganan.</p>
    </div>
    <div class="hm-support">
      <a class="yn-card hm-support__item" href="<?= e($waUrl) ?>" target="_blank" rel="noopener">
        <span class="hm-icon hm-icon--wa"><?= ic('chat') ?></span>
        <span><strong>WhatsApp</strong><span class="yn-muted"><?= e($telpTampil) ?></span></span>
      </a>
      <a class="yn-card hm-support__item" href="tel:+<?= e($telp) ?>">
        <span class="hm-icon"><?= ic('phone') ?></span>
        <span><strong>Telepon</strong><span class="yn-muted"><?= e($telpTampil) ?></span></span>
      </a>
      <a class="yn-card hm-support__item" href="mailto:<?= e($email) ?>">
        <span class="hm-icon"><?= ic('mail') ?></span>
        <span><strong>Email</strong><span class="yn-muted hm-break"><?= e($email) ?></span></span>
      </a>
      <a class="yn-card hm-support__item" href="<?= e($statusUrl) ?>">
        <span class="hm-icon"><?= ic('search') ?></span>
        <span><strong>Cek status pesanan</strong><span class="yn-muted">Masuk untuk melihat progres</span></span>
      </a>
    </div>
  </div>
</section>

</main>

<!-- ================= FOOTER ================= -->
<footer class="hm-footer">
  <div class="yn-container hm-footer__grid">
    <div>
      <img src="logo-yesnet.png" alt="YESNET" width="110" height="48" class="hm-footer__logo">
      <p>Internet fiber optic untuk rumah, keluarga, dan usaha di Jakarta dan Jawa Timur.</p>
    </div>
    <nav aria-label="Layanan">
      <h2>Layanan</h2>
      <a href="#paket">Paket &amp; harga</a>
      <a href="#coverage">Cek coverage</a>
      <a href="#cara">Cara berlangganan</a>
      <a href="#faq">FAQ</a>
    </nav>
    <nav aria-label="Akun pelanggan">
      <h2>Pelanggan</h2>
      <a href="<?= e($loginUrl) ?>"><?= e($loggedIn ? 'Dashboard saya' : 'Masuk') ?></a>
      <?php if (!$loggedIn): ?><a href="<?= e(appUrl('register.php')) ?>">Daftar akun</a><?php endif; ?>
      <a href="<?= e($statusUrl) ?>">Cek status pesanan</a>
      <a href="<?= e($lupaUrl) ?>">Lupa password</a>
    </nav>
    <div>
      <h2>Kontak</h2>
      <p class="hm-footer__contact"><?= ic('phone') ?><a href="tel:+<?= e($telp) ?>"><?= e($telpTampil) ?></a></p>
      <p class="hm-footer__contact"><?= ic('mail') ?><a href="mailto:<?= e($email) ?>" class="hm-break"><?= e($email) ?></a></p>
      <p class="hm-footer__contact"><?= ic('pin') ?><span><?= e($alamat) ?></span></p>
      <?php
        $sosmedAktif = array_filter($sosmed, static function ($sm) {
            return $sm['url'] !== '' && $sm['url'] !== '#';
        });
        unset($sosmedAktif['whatsapp']); /* WhatsApp sudah ada di kontak & bantuan */
      ?>
      <?php if ($sosmedAktif): ?>
        <p class="hm-footer__social">
          <?php foreach ($sosmedAktif as $sm): ?>
            <a href="<?= e($sm['url']) ?>" target="_blank" rel="noopener noreferrer"><?= e($sm['label']) ?></a>
          <?php endforeach; ?>
        </p>
      <?php endif; ?>
    </div>
  </div>
  <div class="yn-container hm-footer__bottom">
    <span>&copy; <?= date('Y') ?> YESNET. Hak cipta dilindungi.</span>
    <a href="#atas">Kembali ke atas</a>
  </div>
</footer>

<!-- Aksi cepat di ponsel -->
<div class="hm-mobilebar" aria-label="Aksi cepat">
  <a class="yn-btn yn-btn--whatsapp" href="<?= e($waUrl) ?>" target="_blank" rel="noopener" aria-label="Chat WhatsApp YESNET"><?= ic('chat') ?><span>WhatsApp</span></a>
  <a class="yn-btn yn-btn--primary" href="<?= e($coverageUrl) ?>"><?= ic('pin') ?>Cek Coverage</a>
</div>
<a class="hm-wa-float" href="<?= e($waUrl) ?>" target="_blank" rel="noopener" aria-label="Chat WhatsApp YESNET"><?= ic('chat') ?><span>Chat WhatsApp</span></a>
</body>
</html>
