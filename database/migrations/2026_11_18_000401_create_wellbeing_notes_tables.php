<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MOOD & CURHAT (Bagian D, PRD 4.10). Mood disimpan di attendance_events.mood; curhat di tabel ini.
 *
 *   wellbeing_notes               satu curhat. Curhat ANONIM disimpan tanpa attendance_event_id, employee_id, dan
 *                                 received_at; waktunya hanya tanggal + bagian hari (pagi/siang/sore/malam); id-nya UUID
 *                                 acak (bukan berurutan waktu) dan tanpa created_at, supaya tidak bisa ditelusuri ke absen.
 *                                 Sub unit boleh disimpan (rekap), regu tidak.
 *   wellbeing_note_access_logs    siapa membuka detail / mengubah status / catatan tindak lanjut (bukan audit log umum).
 *
 * Disimpan 1 tahun, lalu dianonimkan (anonymized_at): tautan ke karyawan, absen, dan penanggung jawab dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wellbeing_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('attendance_event_id')->nullable()->unique()->constrained('attendance_events')->nullOnDelete();
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignUuid('sub_unit_id')->nullable()->constrained('sub_units')->nullOnDelete();
            $table->string('event_type', 10);                           // clock_in | clock_out
            $table->string('mood', 10)->nullable();                     // App\Enums\Mood
            $table->string('text', 500)->nullable();
            $table->json('tags')->nullable();
            $table->boolean('is_anonymous')->default(false);
            $table->date('received_date');
            $table->string('received_part_of_day', 10);                 // pagi | siang | sore | malam
            $table->timestamp('received_at')->nullable();               // NULL untuk anonim
            $table->string('status', 20)->default('new');               // App\Enums\WellbeingNoteStatus
            $table->foreignUuid('follow_up_owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('follow_up_note')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('anonymized_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->index(['received_date', 'status']);
            $table->index(['sub_unit_id', 'received_date']);
        });

        Schema::create('wellbeing_note_access_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('wellbeing_note_id')->constrained('wellbeing_notes')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name', 150);
            $table->string('action', 20);                               // opened | status_changed | note_changed
            $table->string('detail', 255)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['wellbeing_note_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wellbeing_note_access_logs');
        Schema::dropIfExists('wellbeing_notes');
    }
};
