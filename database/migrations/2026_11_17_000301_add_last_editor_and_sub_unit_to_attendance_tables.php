<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Absensi & lembur per sub unit (RBAC), hanya data TERAKHIR:
 *   - overtime_entries.updated_by: akun yang terakhir menyimpan lembur (data lama = pembuatnya).
 *   - attendance_import_batches.sub_unit_id: sub unit pengunggah (kosong = Admin SDM). Unggahan Admin Sub Unit hanya
 *     mengganti batch sub unitnya. Data lama diisi dari sub unit akun pengunggah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('overtime_entries', function (Blueprint $table) {
            $table->foreignUuid('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
        });
        DB::table('overtime_entries')->update(['updated_by' => DB::raw('created_by')]);

        Schema::table('attendance_import_batches', function (Blueprint $table) {
            $table->foreignUuid('sub_unit_id')->nullable()->after('employee_category')->constrained('sub_units')->nullOnDelete();
        });
        DB::table('attendance_import_batches')->update([
            'sub_unit_id' => DB::table('users')->select('sub_unit_id')->whereColumn('users.id', 'attendance_import_batches.uploaded_by'),
        ]);
    }

    public function down(): void
    {
        Schema::table('attendance_import_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sub_unit_id');
        });
        Schema::table('overtime_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('updated_by');
        });
    }
};
