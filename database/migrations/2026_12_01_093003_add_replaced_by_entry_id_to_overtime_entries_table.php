<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * overtime_entries.replaced_by_entry_id: lembur pengganti (tambah / ubah manual, persetujuan pengajuan mobile).
 * Kosong bila penggantinya unggahan Excel (lihat replaced_by_import_batch_id). Dipakai Approval Lembur web untuk
 * menyebut No. pengajuan pengganti.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('overtime_entries', function (Blueprint $table) {
            $table->foreignUuid('replaced_by_entry_id')->nullable()->after('replaced_by_import_batch_id')
                ->constrained('overtime_entries')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('overtime_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('replaced_by_entry_id');
        });
    }
};
