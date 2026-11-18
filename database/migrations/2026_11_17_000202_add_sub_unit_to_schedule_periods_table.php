<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Jadwal kerja per bulan menyimpan sub unit regu SAAT jadwal dibuat (RBAC per sub unit):
 * jadwal Oktober di Gunung Mas tetap milik Gunung Mas walaupun regunya dipindah sub unit pada November.
 * Data lama diisi dari sub unit regu sekarang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_periods', function (Blueprint $table) {
            $table->foreignUuid('sub_unit_id')->nullable()->after('work_group_id')->constrained('sub_units')->restrictOnDelete();
        });

        DB::table('schedule_periods')->update([
            'sub_unit_id' => DB::table('work_groups')->select('sub_unit_id')->whereColumn('work_groups.id', 'schedule_periods.work_group_id'),
        ]);
    }

    public function down(): void
    {
        Schema::table('schedule_periods', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sub_unit_id');
        });
    }
};
