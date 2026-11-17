<?php

use App\Providers\AppServiceProvider;

// Setiap modul di app/Modules/<Nama>/<Nama>ServiceProvider.php ditemukan otomatis.
$modules = [];
foreach (glob(__DIR__.'/../app/Modules/*/*ServiceProvider.php') ?: [] as $file) {
    $modules[] = 'App\\Modules\\'.basename(dirname($file)).'\\'.basename($file, '.php');
}
sort($modules);

return [
    AppServiceProvider::class,
    ...$modules,
];
