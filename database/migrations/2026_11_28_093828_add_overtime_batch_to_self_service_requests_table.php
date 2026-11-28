<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LEMBUR KOLEKTIF (desain mobile 28 Nov 2026): Mandor ke atas mengajukan lembur untuk dirinya + bawahan sekaligus.
 * Satu dokumen tetap = satu karyawan; dokumen yang dikirim bersamaan berbagi batch_id. Pengaju (submitted_by_employee_id)
 * bisa berbeda dari karyawan yang lembur. Superadmin boleh menyesuaikan uraian (approved_description, uraian semula tetap
 * di reason).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('self_service_requests', function (Blueprint $table) {
            $table->uuid('batch_id')->nullable()->after('number')->index();
            $table->foreignUuid('submitted_by_employee_id')->nullable()->after('user_id')->constrained('employees')->nullOnDelete();
            $table->text('approved_description')->nullable()->after('approved_minutes');
        });

        // Pengajuan lama diajukan karyawan itu sendiri.
        DB::table('self_service_requests')->whereNull('submitted_by_employee_id')->update(['submitted_by_employee_id' => DB::raw('employee_id')]);
    }

    public function down(): void
    {
        Schema::table('self_service_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('submitted_by_employee_id');
            $table->dropIndex(['batch_id']);
            $table->dropColumn(['batch_id', 'approved_description']);
        });
    }
};
