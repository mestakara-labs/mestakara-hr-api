<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KONVERSI FINGER PRINT (Kehadiran › Konversi Finger Print): file ekspor mesin finger print ("Daftar Catatan")
 * diubah menjadi Daftar Hadir lalu diterapkan ke attendance_days (sumber finger_print).
 *
 *   fingerprint_conversions          satu unggahan file mesin per periode + kategori (+ sub unit): draf / diterapkan / digantikan
 *   fingerprint_conversion_scans     isi file: satu baris per ID mesin, jam scan per tanggal (diisi SEKALI saat unggah)
 *   fingerprint_conversion_days      hari yang DITULIS saat diterapkan + isi sebelumnya (untuk Batalkan Penerapan)
 *   machine_id_mappings              pasangan ID mesin -> karyawan yang disimpan admin (pengecualian dari No. Registrasi)
 *   machine_id_mapping_histories     riwayat pasangan (dibuat / diubah / diabaikan / dilepas); tetap ada walau pasangan dilepas
 *   fingerprint_conversion_settings  pengaturan aturan konversi (SATU baris)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fingerprint_conversions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('period', 7);                                  // YYYY-MM
            $table->string('employee_category', 20);                    // App\Enums\EmployeeCategory (casual / daily_worker)
            $table->foreignUuid('sub_unit_id')->nullable()->constrained('sub_units')->nullOnDelete();
            $table->string('status', 12);                               // App\Enums\FingerprintConversionStatus
            $table->string('file_name');
            $table->unsignedInteger('file_size');                       // byte
            $table->string('file_path');                                // file asli di disk lokal (private)
            $table->date('file_period_start');
            $table->date('file_period_end');
            $table->date('printed_at')->nullable();
            $table->unsignedInteger('machine_id_count')->default(0);
            $table->unsignedInteger('ids_with_scan')->default(0);
            $table->unsignedInteger('total_scans')->default(0);
            $table->json('rules_snapshot')->nullable();                 // pengaturan yang dipakai saat diterapkan
            $table->json('apply_result')->nullable();                   // ringkasan hasil penerapan terakhir
            $table->foreignUuid('superseded_by_id')->nullable()->constrained('fingerprint_conversions')->nullOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->index(['period', 'employee_category', 'status']);
        });

        Schema::create('fingerprint_conversion_scans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('fingerprint_conversion_id')->constrained('fingerprint_conversions')->cascadeOnDelete();
            $table->unsignedInteger('row_number');                      // baris di file (untuk urutan tampil)
            $table->string('machine_id', 20);
            $table->string('machine_name', 100)->nullable();
            $table->json('scans');                                      // {"2026-10-01": ["06:19", "14:13"], ...} hanya tanggal yang berisi

            $table->unique(['fingerprint_conversion_id', 'machine_id'], 'fp_conversion_scans_conversion_machine_unique');
        });

        Schema::create('fingerprint_conversion_days', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('fingerprint_conversion_id')->constrained('fingerprint_conversions')->cascadeOnDelete();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('date');
            $table->string('outcome', 15);                              // App\Enums\AttendanceWriteOutcome: Dibuat / Diubah / Dihapus
            $table->json('previous_values')->nullable();                // isi hari sebelum diterapkan; NULL = sebelumnya kosong
            $table->timestamp('created_at')->nullable();

            $table->index(['fingerprint_conversion_id', 'employee_id'], 'fp_conversion_days_conversion_employee_index');
        });

        Schema::create('machine_id_mappings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('machine_id', 20)->unique();                 // unik GLOBAL (tidak per sub unit)
            $table->string('machine_name', 100)->nullable();            // nama di mesin saat disimpan
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->restrictOnDelete(); // NULL = diabaikan
            $table->string('match_method', 30);                         // App\Enums\MachineIdMatchMethod
            $table->foreignUuid('origin_conversion_id')->nullable()->constrained('fingerprint_conversions')->nullOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('employee_id');
        });

        Schema::create('machine_id_mapping_histories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('machine_id', 20);
            $table->string('action', 10);                               // App\Enums\MachineIdMappingAction
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('previous_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->string('match_method', 30)->nullable();
            $table->foreignUuid('origin_conversion_id')->nullable()->constrained('fingerprint_conversions')->nullOnDelete();
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index('machine_id');
        });

        Schema::create('fingerprint_conversion_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->boolean('night_shift_carry_over')->default(true);
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fingerprint_conversion_settings');
        Schema::dropIfExists('machine_id_mapping_histories');
        Schema::dropIfExists('machine_id_mappings');
        Schema::dropIfExists('fingerprint_conversion_days');
        Schema::dropIfExists('fingerprint_conversion_scans');
        Schema::dropIfExists('fingerprint_conversions');
    }
};
