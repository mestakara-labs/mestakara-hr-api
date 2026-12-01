<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lembur yang DIGANTI lembur jenis sama dari sumber lain (data terakhir yang berlaku, 1 Des 2026) tidak dihapus:
 * replaced_at terisi = referensi, dikeluarkan dari semua hitungan (global scope OvertimeEntry).
 * replaced_by_import_batch_id hanya terisi bila penggantinya unggahan Excel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('overtime_entries', function (Blueprint $table) {
            $table->timestamp('replaced_at')->nullable()->after('updated_by');
            $table->string('replaced_by_source', 20)->nullable()->after('replaced_at');      // App\Enums\OvertimeSource
            $table->foreignUuid('replaced_by_import_batch_id')->nullable()->after('replaced_by_source')
                ->constrained('attendance_import_batches')->nullOnDelete();
            $table->foreignUuid('replaced_by')->nullable()->after('replaced_by_import_batch_id')
                ->constrained('users')->nullOnDelete();

            $table->index(['replaced_at', 'date']);
        });
    }

    public function down(): void
    {
        Schema::table('overtime_entries', function (Blueprint $table) {
            $table->dropIndex(['replaced_at', 'date']);
            $table->dropConstrainedForeignId('replaced_by');
            $table->dropConstrainedForeignId('replaced_by_import_batch_id');
            $table->dropColumn(['replaced_at', 'replaced_by_source']);
        });
    }
};
