<?php

$pageTitle = $pageTitle ?? 'YESNET';
$pageDescription = $pageDescription
    ?? 'Layanan internet fiber YESNET: cek jangkauan, pilih paket, dan pantau pesanan Anda.';
$narrow = $narrow ?? false;
$noindex = $noindex ?? true;

/*
 * ALUR BERLANGGANAN (7 langkah):
 * register.php -> coverage.php -> coverage_hasil.php -> paket.php
 * -> detail_paket.php -> verifikasi.php -> pembayaran.php
 */
$stepLabel = [
    'Biodata',
    'Cek Coverage',
    'Hasil Coverage',
    'Pilih Paket',
    'Detail Paket',
    'Verifikasi',
    'Pembayaran',
];

/*
 * Langkah ditentukan dari nama file, sehingga nomor $step lama di halaman
 * (mis. pembayaran.php masih $step = 3) tidak membuat penanda salah.
 * Halaman di luar alur ini tidak menampilkan penanda langkah.
 */
$stepByScript = [
    'register.php'          => 0,
    'coverage.php'          => 1,
    'coverage_hasil.php'    => 2,
    'paket.php'             => 3,
    'detail_paket.php'      => 4,
    'verifikasi.php'        => 5,
    'pembayaran.php'        => 6,
    'hasil_pembayaran.php'  => 6,
];
$stepScript = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$step = $stepByScript[$stepScript] ?? null;

/* Versi aset untuk mencegah cache lama (file dicari relatif ke folder root). */
$ynAsset = static function (string $relative): ?string {
    $file = __DIR__ . '/../' . $relative;
    if (!is_file($file)) {
        error_log('YESNET header: aset tidak ditemukan: ' . $relative);
        return null;
    }
    return $relative . '?v=' . (string) (@filemtime($file) ?: '1');
};

$cssMain = $ynAsset('assets/css/yesnet.css');
$cssDesign = $ynAsset('assets/css/design-system.css');
$cssFlow = $ynAsset('assets/css/flow.css');

$homeUrl = 'index.php';
/* Cek coverage: coverage.php sendiri mengarahkan ke register.php jika belum login. */
$coverageUrl = 'coverage.php';
$packageUrl = 'paket.php?mode=direct';
$loginUrl = 'login.php';
$statusUrl = 'redirect.php';

$isLoggedInCustomer = function_exists('isCustomer') && isCustomer();
$currentScript = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?> - YESNET</title>
    <meta name="description" content="<?= e($pageDescription) ?>">
    <?php if ($noindex): ?>
    <meta name="robots" content="noindex, nofollow">
    <?php endif; ?>
    <meta name="theme-color" content="#103b73">
    <link rel="icon" type="image/png" href="logo-yesnet.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap">
    <?php if ($cssMain !== null): ?>
    <link rel="stylesheet" href="<?= e($cssMain) ?>">
    <?php endif; ?>
    <?php if ($cssDesign !== null): ?>
    <link rel="stylesheet" href="<?= e($cssDesign) ?>">
    <?php endif; ?>
    <?php if ($cssFlow !== null): ?>
    <link rel="stylesheet" href="<?= e($cssFlow) ?>">
    <?php endif; ?>
</head>
<body class="yn-flow">

<a class="yn-skip-link" href="#konten">Lewati ke konten utama</a>

<header class="navbar">
    <a href="<?= e($homeUrl) ?>" class="brand" aria-label="YESNET - kembali ke beranda">
        <img src="logo-yesnet.png" alt="YESNET" width="110" height="48" class="flow-logo">
    </a>

    <nav class="nav-links" aria-label="Navigasi utama">
        <a href="<?= e($homeUrl) ?>">Beranda</a>
        <a href="<?= e($packageUrl) ?>"<?= $currentScript === 'paket.php' ? ' aria-current="page"' : '' ?>>Paket</a>
        <a href="<?= e($coverageUrl) ?>">Cek Coverage</a>
        <a href="<?= e($statusUrl) ?>"<?= $currentScript === 'status_order.php' ? ' aria-current="page"' : '' ?>>Status Pesanan</a>
        <a href="index.php#bantuan">Bantuan</a>
    </nav>

    <?php if ($isLoggedInCustomer): ?>
        <a href="<?= e($statusUrl) ?>" class="btn btn-primary">Dashboard</a>
    <?php else: ?>
        <a href="<?= e($loginUrl) ?>" class="btn btn-primary">Masuk</a>
    <?php endif; ?>
</header>

<main id="konten" class="wrap<?= $narrow ? ' narrow' : '' ?>" tabindex="-1">

<?php if ($step !== null && $step >= 0 && $step < count($stepLabel)): ?>
    <ol class="yn-steps" aria-label="Progres berlangganan">
        <?php foreach ($stepLabel as $index => $label): ?>
            <?php $stepClass = $index < $step ? 'is-done' : ($index === $step ? 'is-current' : ''); ?>
            <li class="<?= e($stepClass) ?>"<?= $index === $step ? ' aria-current="step"' : '' ?>>
                <span><?= e($label) ?><?php if ($index < $step): ?><span class="yn-sr-only"> (selesai)</span><?php endif; ?></span>
            </li>
        <?php endforeach; ?>
    </ol>

    <p class="stepper-label">
        Langkah <?= $step + 1 ?> dari <?= count($stepLabel) ?>:
        <strong><?= e($stepLabel[$step]) ?></strong>
    </p>
<?php endif; ?>