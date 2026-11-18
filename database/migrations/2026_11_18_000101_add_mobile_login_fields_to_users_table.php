<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SATU AKUN PER KARYAWAN untuk web dan aplikasi mobile (PRD 8.2, keputusan pemilik 18 Nov 2026):
 *
 *   users.role                 boleh kosong = akun HANYA aplikasi mobile (login web ditolak 403)
 *   users.email                boleh kosong (karyawan Casual sering tanpa email)
 *   users.username             BARU, opsional, unik tanpa membedakan huruf besar/kecil (disimpan huruf kecil)
 *   users.registration_number  BARU, salinan employees.registration_number (ikut berubah lewat observer)
 *
 * Pengenal login = email / NIK / No. Registrasi / username, unik di antara SEMUA akun (dijaga App\Support\LoginIdentifiers).
 * Data lama: registration_number diisi dari karyawan pemilik akun. Tidak ada data yang dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 50)->nullable()->unique()->after('nik');
            $table->string('registration_number', 20)->nullable()->unique()->after('username');
        });

        // Dua langkah terpisah: SQLite membangun ulang tabel untuk setiap perubahan kolom.
        Schema::table('users', function (Blueprint $table) {
            $table->string('email', 150)->nullable()->change();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 30)->nullable()->change();
        });

        DB::table('users')->whereNotNull('employee_id')->update([
            'registration_number' => DB::table('employees')->select('registration_number')->whereColumn('employees.id', 'users.employee_id'),
        ]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['username']);
            $table->dropUnique(['registration_number']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['username', 'registration_number']);
        });
    }
};
