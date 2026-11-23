<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * APPROVAL LEMBUR (desain v2 Bagian C): jam & biaya lembur yang DISETUJUI Superadmin disimpan di pengajuan
 * (jam diajukan tetap di start_time / end_time). Penyesuaian jam dicatat siapa, kapan, dan alasannya.
 * Biaya disimpan saat disetujui supaya rekap tidak berubah bila skema upah / pengaturan lembur diubah kemudian.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('self_service_requests', function (Blueprint $table) {
            $table->time('approved_start_time')->nullable()->after('end_time');
            $table->time('approved_end_time')->nullable()->after('approved_start_time');
            $table->unsignedSmallInteger('approved_minutes')->nullable()->after('approved_end_time');
            $table->unsignedInteger('requested_cost')->nullable()->after('approved_minutes');
            $table->unsignedInteger('approved_cost')->nullable()->after('requested_cost');
            $table->unsignedInteger('hourly_rate')->nullable()->after('approved_cost');
            $table->text('adjustment_reason')->nullable()->after('note_for_employee');
            $table->foreignUuid('adjusted_by')->nullable()->after('adjustment_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('adjusted_at')->nullable()->after('adjusted_by');
        });
    }

    public function down(): void
    {
        Schema::table('self_service_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('adjusted_by');
            $table->dropColumn([
                'approved_start_time', 'approved_end_time', 'approved_minutes', 'requested_cost', 'approved_cost', 'hourly_rate',
                'adjustment_reason', 'adjusted_at',
            ]);
        });
    }
};
