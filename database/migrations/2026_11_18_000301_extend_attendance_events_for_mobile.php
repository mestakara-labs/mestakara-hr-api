<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ABSEN MOBILE (Bagian C, PRD 8.2). Hanya MENAMBAH kolom; attendance_events tetap log mentah yang tidak diubah.
 *
 *   attendance_events (+)
 *     work_date               tanggal hari kerja (jadwal) yang dipakai anti-ganda & rekap; shift malam = tanggal mulai shift
 *     status                  accepted | rejected (rejected hanya untuk period_locked: tetap disimpan untuk koreksi manual)
 *     reject_code             kode tolak (period_locked)
 *     time_source             server (online, waktu server) | device (offline, jam HP); occurred_at mengikuti sumber ini
 *     is_offline, received_at
 *     attendance_location_id  lokasi terdekat (kosong untuk absen oleh atasan / dinas luar)
 *     distance_m, effective_distance_m (= jarak − akurasi)
 *     user_device_id, device_name, integrity (json), integrity_verdict (ok | warning)
 *     recorded_by             akun atasan pencatat (absen oleh atasan), kosong = absen sendiri
 *     mood, attendance_mode (regular | field_duty), field_duty (json: tujuan, agenda, pihak, estimasi selesai, no. surat)
 *
 *   attendance_event_reviews  status tinjauan Absen Bertanda (satu baris per absen bertanda; absen tanpa tanda tidak
 *                             punya baris). Dipisah supaya log mentah tetap tidak pernah diubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_events', function (Blueprint $table) {
            $table->date('work_date')->nullable()->after('event_type');
            $table->string('status', 10)->default('accepted')->after('work_date');
            $table->string('reject_code', 30)->nullable()->after('status');
            $table->string('time_source', 10)->default('server')->after('device_time');
            $table->boolean('is_offline')->default(false)->after('time_source');
            $table->timestamp('received_at')->nullable()->after('is_offline');
            $table->foreignUuid('attendance_location_id')->nullable()->after('accuracy_m')->constrained('attendance_locations')->nullOnDelete();
            $table->unsignedInteger('distance_m')->nullable()->after('attendance_location_id');
            $table->integer('effective_distance_m')->nullable()->after('distance_m');
            $table->foreignUuid('user_device_id')->nullable()->after('device_id')->constrained('user_devices')->nullOnDelete();
            $table->string('device_name', 150)->nullable()->after('user_device_id');
            $table->json('integrity')->nullable()->after('device_name');
            $table->string('integrity_verdict', 10)->nullable()->after('integrity');
            $table->foreignUuid('recorded_by')->nullable()->after('invalid_reason')->constrained('users')->nullOnDelete();
            $table->string('mood', 10)->nullable()->after('recorded_by');
            $table->string('attendance_mode', 15)->default('regular')->after('mood');
            $table->json('field_duty')->nullable()->after('attendance_mode');
            $table->index(['employee_id', 'work_date', 'event_type', 'status'], 'attendance_events_employee_day_index');
            $table->index(['recorded_by', 'work_date']);
            $table->index(['work_date', 'status']);
        });

        Schema::create('attendance_event_reviews', function (Blueprint $table) {
            $table->foreignUuid('attendance_event_id')->primary()->constrained('attendance_events')->cascadeOnDelete();
            $table->json('flags');                                      // App\Enums\AttendanceFlag
            $table->string('status', 20);                               // App\Enums\AttendanceReviewStatus
            $table->text('note')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_event_reviews');

        Schema::table('attendance_events', function (Blueprint $table) {
            $table->dropIndex('attendance_events_employee_day_index');
            $table->dropIndex(['recorded_by', 'work_date']);
            $table->dropIndex(['work_date', 'status']);
            $table->dropConstrainedForeignId('attendance_location_id');
            $table->dropConstrainedForeignId('user_device_id');
            $table->dropConstrainedForeignId('recorded_by');
        });
        Schema::table('attendance_events', function (Blueprint $table) {
            $table->dropColumn([
                'work_date', 'status', 'reject_code', 'time_source', 'is_offline', 'received_at', 'distance_m',
                'effective_distance_m', 'device_name', 'integrity', 'integrity_verdict', 'mood', 'attendance_mode', 'field_duty',
            ]);
        });
    }
};
