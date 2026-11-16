<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Dasar tes yang menyentuh database (PostgreSQL, DB household_test). Tiap tes berjalan di dalam transaksi.
 *
 * Catatan: constraint trigger DEFERRED baru aktif saat COMMIT, yang tidak terjadi di dalam transaksi tes.
 * Untuk menguji trigger semacam itu panggil `DB::statement('SET CONSTRAINTS ALL IMMEDIATE')` setelah menulis data.
 */
abstract class FeatureTestCase extends TestCase
{
    use RefreshDatabase;
}
