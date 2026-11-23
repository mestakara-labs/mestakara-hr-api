<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ABSEN MANUAL oleh atasan / admin web (desain v2 Bagian E3): satu baris per karyawan per tanggal yang diisi admin.
 * Hasilnya ditulis ke attendance_days dengan sumber "manual"; jam dari aplikasi yang sudah ada tidak ditimpa.
 * Dibatalkan = cancelled_at terisi, attendance_days hari itu dihitung ulang dari absen aplikasi (bila ada).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manual_attendances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('date');
            $table->string('mode', 20);                                 // employee | work_group (asal formulir)
            $table->foreignUuid('work_group_id')->nullable()->constrained('work_groups')->nullOnDelete();
            $table->string('clock_type', 10);                           // in_out | in_only | out_only
            $table->time('clock_in')->nullable();
            $table->time('clock_out')->nullable();
            $table->string('location_mode', 20);                        // work_location | field_duty
            $table->foreignUuid('attendance_location_id')->nullable()->constrained('attendance_locations')->nullOnDelete();
            $table->string('field_duty_place', 255)->nullable();
            $table->string('reason', 500);                              // teks bebas, wajib (keputusan pemilik 23 Nov 2026)
            $table->text('note')->nullable();
            $table->foreignUuid('attachment_file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancel_reason')->nullable();
            $table->timestamps();
            $table->index(['employee_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_attendances');
    }
};
