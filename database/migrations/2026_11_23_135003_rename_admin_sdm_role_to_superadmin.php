<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Peran "Admin SDM" berganti nama menjadi "Superadmin" (keputusan pemilik 23 Nov 2026, desain v2). Nilai lama di
 * users.role dan audit_logs.role (peran pelaku saat kejadian) ikut diganti supaya filter & label seragam.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('role', 'Admin SDM')->update(['role' => 'Superadmin']);
        DB::table('audit_logs')->where('role', 'Admin SDM')->update(['role' => 'Superadmin']);
    }

    public function down(): void
    {
        DB::table('users')->where('role', 'Superadmin')->update(['role' => 'Admin SDM']);
        DB::table('audit_logs')->where('role', 'Superadmin')->update(['role' => 'Admin SDM']);
    }
};
