<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unggahan kini MENGGANTI data sumber lain (1 Des 2026): conflict_count -> replaced_count. Angka batch lama ikut
 * terbawa (keputusan pemilik). Tabel attendance_import_conflicts dibiarkan apa adanya dan tidak diisi lagi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_import_batches', function (Blueprint $table) {
            $table->renameColumn('conflict_count', 'replaced_count');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_import_batches', function (Blueprint $table) {
            $table->renameColumn('replaced_count', 'conflict_count');
        });
    }
};
