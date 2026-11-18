<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Akun per sub unit (RBAC):
 *   - users.sub_unit_id: sub unit akun "Admin Sub Unit" (kosong untuk "Admin SDM").
 *   - users.nik boleh kosong: NIK akun disalin dari data karyawan, dan karyawan Casual/DW tidak punya NIK.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignUuid('sub_unit_id')->nullable()->after('role')->constrained('sub_units')->restrictOnDelete();
            $table->string('nik', 20)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Dua langkah terpisah: SQLite membangun ulang tabel untuk tiap perubahan dan gagal kalau digabung.
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sub_unit_id');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->string('nik', 20)->nullable(false)->change();
        });
    }
};
