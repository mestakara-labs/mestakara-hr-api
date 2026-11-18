<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LOKASI ABSEN (Bagian B, PRD 5 "Lokasi kerja"):
 *
 *   attendance_locations   titik + radius absen. Nonaktif = tidak dikirim ke HP & tidak dipakai cek area; riwayat tetap.
 *                          sub_unit_id hanya bantu pencarian (lokasi boleh dipakai regu sub unit mana pun).
 *   work_group_locations   lokasi absen per regu (banyak-ke-banyak). Karyawan memakai lokasi semua regu tempat ia anggota.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_locations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 150);
            $table->foreignUuid('sub_unit_id')->nullable()->constrained('sub_units')->nullOnDelete();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->unsignedSmallInteger('radius_m');                   // 10–2000
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['is_active', 'name']);
        });

        Schema::create('work_group_locations', function (Blueprint $table) {
            $table->foreignUuid('work_group_id')->constrained('work_groups')->cascadeOnDelete();
            $table->foreignUuid('attendance_location_id')->constrained('attendance_locations')->cascadeOnDelete();
            $table->primary(['work_group_id', 'attendance_location_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_group_locations');
        Schema::dropIfExists('attendance_locations');
    }
};
