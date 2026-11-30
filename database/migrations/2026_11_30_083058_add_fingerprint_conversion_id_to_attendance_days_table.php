<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * attendance_days.fingerprint_conversion_id: konversi finger print yang terakhir menulis hari itu (sumber finger_print).
 * Diisi ulang setiap kali hari itu ditulis: sumber lain mengosongkannya. Dipakai Batalkan Penerapan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_days', function (Blueprint $table) {
            $table->foreignUuid('fingerprint_conversion_id')->nullable()->after('import_batch_id')
                ->constrained('fingerprint_conversions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_days', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fingerprint_conversion_id');
        });
    }
};
