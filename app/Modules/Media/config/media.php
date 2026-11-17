<?php

use Illuminate\Support\Env;

return [
    // Disk penyimpanan media: config('filesystems.media_disk') diutamakan, lalu nilai ini, lalu disk bawaan Laravel.
    'disk' => Env::get('MEDIA_DISK'),

    // Batas ukuran unggahan per jenis (KB).
    'max_kb' => [
        'photo' => 25 * 1024,
        'video' => 512 * 1024,
        'audio' => 100 * 1024,
        'document' => 25 * 1024,
        'other' => 10 * 1024,
    ],

    // Pemindai malware: null (default, tidak memindai) | clamav
    'scanner' => Env::get('MEDIA_SCANNER', 'null'),
    'clamav' => [
        'host' => Env::get('CLAMAV_HOST', 'clamav'),
        'port' => (int) Env::get('CLAMAV_PORT', 3310),
        'timeout' => 10,
    ],

    'youtube' => [
        'max_attempts' => 3,
        'backoff' => [60, 300, 900],   // detik antar percobaan
    ],
];
