<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ABSEN OLEH ADMIN DARI APLIKASI (panel Admin Sub Unit / Superadmin di mobile, 28 Nov 2026): waktu = saat dikirim,
 * dicatat dengan posisi GPS HP admin (mode "mobile_admin").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manual_attendances', function (Blueprint $table) {
            $table->decimal('latitude', 10, 7)->nullable()->after('field_duty_place');
            $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            $table->unsignedInteger('accuracy_m')->nullable()->after('longitude');
        });
    }

    public function down(): void
    {
        Schema::table('manual_attendances', function (Blueprint $table) {
            $table->dropColumn(['latitude', 'longitude', 'accuracy_m']);
        });
    }
};
