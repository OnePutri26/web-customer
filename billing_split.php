<?php
/*
|--------------------------------------------------------------------------
| PERHITUNGAN BILLING: HARGA PAKET + BIAYA TAMBAHAN (DIBAGI 50:50)
|--------------------------------------------------------------------------
| Aturan:
|   1. Harga paket asli 100% dibayar Customer (TIDAK dibagi).
|   2. Biaya tambahan (PPN dan biaya lainnya) dihitung dari harga paket
|      sesuai persentase di BILLING_EXTRA_CHARGES.
|   3. Total biaya tambahan dibagi:
|        - BILLING_EXTRA_CUSTOMER_SHARE_PERCENT (50%) ditanggung Customer
|        - sisanya (50%) ditanggung Internal (TIDAK ditagihkan ke Customer)
|   4. Subtotal Customer = harga paket + bagian Customer dari biaya tambahan.
|   5. Biaya layanan pembayaran (Xendit) ditambahkan di atas subtotal
|      Customer oleh pembayaran.php, sesuai metode pembayaran.
|
| Contoh harga paket Rp125.000:
|   biaya tambahan 20%            = Rp25.000
|   ditanggung Customer (50%)     = Rp12.500
|   ditanggung Internal (50%)     = Rp12.500
|   subtotal Customer             = Rp137.500
|   + biaya layanan pembayaran    = sesuai metode (mis. Rp1.688)
|   total pembayaran Customer     = Rp139.188
|
| Semua nominal dibulatkan ke rupiah terdekat. Bagian Internal =
| total biaya tambahan - bagian Customer, sehingga jumlahnya selalu pas.
*/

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