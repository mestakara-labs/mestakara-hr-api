<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Log audit (RBAC): siapa mengubah apa & kapan, untuk semua data selain absensi / lembur per sel.
 * Nama, peran, & sub unit pengguna DISALIN saat dicatat supaya log tetap terbaca walau akunnya diubah / dihapus.
 * Hanya ditambah, tidak pernah diubah (lihat App\Models\AuditLog).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();   // NULL = Sistem
            $table->string('user_name', 150);
            $table->string('role', 30)->nullable();
            $table->foreignUuid('sub_unit_id')->nullable()->constrained('sub_units')->nullOnDelete();   // sub unit pengguna
            $table->string('action', 20);                    // App\Enums\AuditAction
            $table->string('entity_type', 40);               // App\Enums\AuditEntity
            $table->string('entity_id', 64)->nullable();
            $table->string('entity_label')->nullable();      // mis. nama karyawan
            $table->json('changes')->nullable();             // [{field, old_value, new_value}]
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index('created_at');
            $table->index(['entity_type', 'entity_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
