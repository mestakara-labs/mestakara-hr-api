<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KARYAWAN YANG DIKELOLA akun Admin Sub Unit: cakupan data akun itu (bukan lagi seluruh sub unit).
 * Superadmin tidak punya baris (mengelola semua). Daftar diisi manual oleh Superadmin di menu Manajemen Role;
 * karyawan yang dinonaktifkan otomatis keluar dari semua daftar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_account_managed_employees', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'employee_id']);
            $table->index('employee_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_account_managed_employees');
    }
};
