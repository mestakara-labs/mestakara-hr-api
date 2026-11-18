<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * LAYANAN MANDIRI TAHAP 2 (Bagian F):
 *
 *   leave_types                  Jenis Izin & Cuti. TIDAK ada saldo / "potong saldo": karyawan Casual tidak punya hak cuti,
 *                                yang dicatat hanya akumulasinya (keputusan pemilik 18 Nov 2026).
 *   self_service_requests        SATU tabel pengajuan: permit, leave, overtime, field_duty.
 *                                Alur: pending_supervisor → pending_hr → approved; rejected / cancelled.
 *                                Keputusan atasan & Admin SDM (siapa, kapan, alasan) disimpan di kolom baris ini.
 *   self_service_request_files   lampiran (tabel files)
 *   mobile_notifications         notifikasi aplikasi (GET /mobile/notifications)
 *   payslip_receipts             slip upah yang terbit di aplikasi: dibuka / diunduh
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('group', 10);                                // permit | leave
            $table->string('name', 100)->unique();
            $table->string('attendance_code', 3);                       // App\Enums\AttendanceCode
            $table->string('unit', 10);                                 // day | workday | hour
            $table->string('attachment_rule', 20);                      // none | optional | required | required_over_days
            $table->unsignedSmallInteger('attachment_over_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('self_service_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('number', 30)->unique();                     // mis. PGJ-2611-0001
            $table->string('type', 15);                                 // App\Enums\SelfServiceType
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('leave_type_id')->nullable()->constrained('leave_types')->restrictOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->boolean('all_day')->default(true);
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->decimal('duration_days', 6, 1)->default(0);
            $table->decimal('duration_hours', 6, 2)->default(0);
            $table->text('reason')->nullable();
            $table->foreignUuid('substitute_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('phone', 30)->nullable();
            $table->foreignUuid('attendance_event_id')->nullable()->constrained('attendance_events')->nullOnDelete();
            $table->foreignUuid('clock_out_event_id')->nullable()->constrained('attendance_events')->nullOnDelete();
            $table->json('details')->nullable();                        // dinas luar: tujuan, agenda, ...; lembur: jenis
            $table->string('status', 20);                               // App\Enums\SelfServiceStatus
            $table->timestamp('submitted_at');
            $table->string('supervisor_decision', 10)->nullable();      // approved | rejected
            $table->foreignUuid('supervisor_decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('supervisor_decided_at')->nullable();
            $table->text('supervisor_reason')->nullable();
            $table->text('supervisor_note')->nullable();
            $table->timestamp('supervisor_reminded_at')->nullable();
            $table->foreignUuid('hr_decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('hr_decided_at')->nullable();
            $table->text('hr_note')->nullable();
            $table->string('reject_reason_code', 30)->nullable();
            $table->text('reject_reason')->nullable();
            $table->text('note_for_employee')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignUuid('overtime_entry_id')->nullable()->constrained('overtime_entries')->nullOnDelete();
            $table->timestamps();
            $table->index(['employee_id', 'start_date']);
            $table->index(['status', 'type']);
        });

        Schema::create('self_service_request_files', function (Blueprint $table) {
            $table->foreignUuid('self_service_request_id')->constrained('self_service_requests')->cascadeOnDelete();
            $table->foreignUuid('file_id')->constrained('files')->cascadeOnDelete();
            $table->primary(['self_service_request_id', 'file_id']);
        });

        Schema::create('mobile_notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 40);
            $table->string('title', 150);
            $table->string('body', 500);
            $table->json('data')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('payslip_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('period', 7);
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->timestamp('published_at');
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('downloaded_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();
            $table->unique(['period', 'employee_id']);
        });

        $now = now();
        $types = [
            ['leave', 'Cuti Tahunan', 'C', 'workday', 'optional', null, true],
            ['permit', 'Sakit', 'S', 'day', 'required_over_days', 1, true],
            ['permit', 'Keperluan Keluarga', 'I', 'day', 'optional', null, true],
            ['permit', 'Datang Terlambat', 'K', 'hour', 'optional', null, true],
            ['permit', 'Pulang Cepat', 'K', 'hour', 'optional', null, true],
            ['permit', 'Keluar Kantor', 'K', 'hour', 'optional', null, true],
            ['leave', 'Cuti Melahirkan', 'C', 'day', 'required', null, false],
        ];
        foreach ($types as $index => [$group, $name, $code, $unit, $rule, $over, $active]) {
            DB::table('leave_types')->insert([
                'id' => (string) Str::uuid7(), 'group' => $group, 'name' => $name, 'attendance_code' => $code, 'unit' => $unit,
                'attachment_rule' => $rule, 'attachment_over_days' => $over, 'is_active' => $active, 'sort_order' => $index + 1,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payslip_receipts');
        Schema::dropIfExists('mobile_notifications');
        Schema::dropIfExists('self_service_request_files');
        Schema::dropIfExists('self_service_requests');
        Schema::dropIfExists('leave_types');
    }
};
