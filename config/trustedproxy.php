<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Reverse Proxy Tepercaya
    |--------------------------------------------------------------------------
    | Hanya proxy di daftar ini yang boleh menentukan IP klien & HTTPS lewat header
    | X-Forwarded-*. Default hanya proxy lokal (Nginx/Apache di server yang sama).
    | Isi dengan IP/CIDR load balancer jika memakai proxy terpisah (pisahkan koma).
    | Jangan gunakan '*' kecuali server tidak bisa diakses langsung tanpa proxy,
    | karena siapa pun bisa memalsukan IP untuk melewati rate limit.
    */
    'proxies' => env('TRUSTED_PROXIES', '127.0.0.1,::1'),
];
