<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Jenis upah "Flat Bulanan" diganti nama menjadi "Bulanan" (aturan hitungnya tidak berubah): skema upah karyawan dan
 * potret Daftar Upah yang sudah dikunci.
 */
return new class extends Migration
{
    private const TABLES = ['employee_wage_schemes', 'payroll_snapshot_rows'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->where('wage_type', 'Flat Bulanan')->update(['wage_type' => 'Bulanan']);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->where('wage_type', 'Bulanan')->update(['wage_type' => 'Flat Bulanan']);
        }
    }
};
