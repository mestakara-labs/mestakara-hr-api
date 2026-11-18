<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ATURAN PENGAJUAN layanan mandiri (Bagian F2): satu baris pengaturan. Diperiksa server di endpoint mobile dan dikirim
 * ke HP sebagai keterangan. Baris dibuat otomatis dengan nilai bawaan saat pertama dibaca (SelfServiceSetting::current()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('self_service_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->json('eligible_employment_statuses');                    // App\Enums\EmploymentStatus
            $table->unsignedSmallInteger('leave_min_notice_days')->default(3);   // cuti paling lambat H-n
            $table->unsignedTinyInteger('attachment_max_mb')->default(2);
            $table->string('employee_cancel_rule', 20)->default('while_pending');
            $table->unsignedSmallInteger('overtime_record_max_days_after')->default(2); // lembur paling lambat H+n
            $table->unsignedSmallInteger('overtime_min_start_after_shift_minutes')->nullable(); // NULL = ikut Pengaturan Lembur
            $table->unsignedSmallInteger('supervisor_reminder_days')->default(2);
            $table->boolean('payslip_auto_publish')->default(true);
            $table->boolean('payslip_offline_allowed')->default(false);
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('self_service_settings');
    }
};
