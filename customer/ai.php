<?php

/*
|--------------------------------------------------------------------------
| PENGATURAN AI YENA (Claude API)
| Simpan file ini di: config/ai.php
| API key dibuat di https://console.anthropic.com  (menu API Keys)
| JANGAN upload file ini ke GitHub / tempat publik.
|--------------------------------------------------------------------------
*/

return [
    // false = AI dimatikan, YeNa hanya memakai menu + FAQ.
    'enabled'    => true,

    // Isi dengan API key Anda (diawali "sk-ant-..."). Bisa juga lewat
    // environment variable ANTHROPIC_API_KEY bila dikosongkan.
    'api_key'    => '',

    // Model cepat & hemat untuk chat customer service.
    'model'      => 'claude-haiku-5-5',

    // Panjang jawaban maksimum dan batas waktu tunggu (detik).
    'max_tokens' => 600,
    'timeout'    => 25,
];