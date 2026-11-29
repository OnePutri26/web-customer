<?php
/*
|--------------------------------------------------------------------------
| PERHITUNGAN BILLING: MARKUP + PEMBAGIAN CUSTOMER / INTERNAL
|--------------------------------------------------------------------------
| Aturan:
|   1. Harga asli paket dinaikkan BILLING_MARKUP_PERCENT (20%).
|   2. Total setelah markup dibagi:
|        - BILLING_CUSTOMER_SHARE_PERCENT (50%) untuk Customer
|        - sisanya (50%) untuk Internal
|   3. Kedua bagian dihitung dari harga SETELAH markup.
|
| Contoh Rp199.000:
|   markup 20%        = Rp39.800
|   total             = Rp238.800
|   bagian customer   = Rp119.400
|   bagian internal   = Rp119.400
|
| Semua hitungan memakai bilangan bulat (rupiah), dibulatkan ke rupiah
| terdekat. Bagian internal = total - bagian customer, sehingga jumlah
| kedua bagian selalu tepat sama dengan total.
|
| File ini dipakai oleh pembayaran.php dan customer/billing.php agar
| perhitungannya konsisten di seluruh data billing.
*/

if (!defined('BILLING_MARKUP_PERCENT')) {
    define('BILLING_MARKUP_PERCENT', 20);
}

if (!defined('BILLING_CUSTOMER_SHARE_PERCENT')) {
    define('BILLING_CUSTOMER_SHARE_PERCENT', 50);
}

if (!function_exists('billingPercentOf')) {
    /**
     * Persentase dari nominal rupiah, dibulatkan ke rupiah terdekat
     * (aritmetika bilangan bulat, tanpa galat float).
     */
    function billingPercentOf(int $amount, int $percent): int
    {
        return intdiv($amount * $percent + 50, 100);
    }
}

if (!function_exists('billingSplit')) {
    /**
     * Hitung rincian billing dari harga asli paket / tagihan.
     *
     * @return array{
     *   harga_asli:int, markup_persen:int, markup:int, total:int,
     *   customer_persen:int, customer:int, internal_persen:int, internal:int
     * }
     */
    function billingSplit($hargaAsli): array
    {
        $base = (int) round((float) $hargaAsli);

        if ($base < 0) {
            $base = 0;
        }

        $markupPercent = (int) BILLING_MARKUP_PERCENT;
        $customerPercent = (int) BILLING_CUSTOMER_SHARE_PERCENT;

        $markup = billingPercentOf($base, $markupPercent);
        $total = $base + $markup;
        $customer = billingPercentOf($total, $customerPercent);
        $internal = $total - $customer;

        return [
            'harga_asli'      => $base,
            'markup_persen'   => $markupPercent,
            'markup'          => $markup,
            'total'           => $total,
            'customer_persen' => $customerPercent,
            'customer'        => $customer,
            'internal_persen' => 100 - $customerPercent,
            'internal'        => $internal,
        ];
    }
}