<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * attendance_day_references: isi hari absensi yang DIGANTI data dari sumber lain (data terakhir yang berlaku, 1 Des 2026).
 * Hanya referensi untuk dibandingkan admin: tidak dihitung di rekap, upah, target DW, maupun template.
 * Satu referensi per (karyawan, tanggal, sumber lama); penggantian berikutnya dari sumber yang sama menimpanya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_day_references', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('date');
            $table->string('source', 20);                               // App\Enums\AttendanceSource: sumber data lama
            $table->string('status_code', 3);                           // App\Enums\AttendanceCode: kode data lama
            $table->json('values');                                     // isian data lama (AttendanceDay::DATA_FIELDS)
            $table->foreignUuid('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recorded_at')->nullable();               // kapan data lama disimpan
            $table->foreignUuid('import_batch_id')->nullable()->constrained('attendance_import_batches')->nullOnDelete();
            $table->foreignUuid('fingerprint_conversion_id')->nullable()->constrained('fingerprint_conversions')->nullOnDelete();
            $table->string('replaced_by_source', 20);                   // App\Enums\AttendanceSource: sumber pengganti
            $table->foreignUuid('replaced_by_import_batch_id')->nullable()->constrained('attendance_import_batches')->nullOnDelete();
            $table->foreignUuid('replaced_by_conversion_id')->nullable()->constrained('fingerprint_conversions')->nullOnDelete();
            $table->foreignUuid('replaced_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('replaced_at');

            $table->unique(['employee_id', 'date', 'source']);
            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_day_references');
    }
};
