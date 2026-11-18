<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PERANGKAT & TOKEN APLIKASI MOBILE (PRD 4.1, 7.5, 8.2):
 *
 *   user_devices           ikatan akun ↔ HP. Satu akun hanya SATU perangkat aktif (unbound_at kosong).
 *                          pending_events_count = isi header X-Pending-Events terakhir (absen tertunda di HP).
 *   mobile_refresh_tokens  refresh token (hash SHA-256), terikat ke perangkat, sliding 30 hari, diganti setiap dipakai
 *                          dengan masa tenggang (rotated_at + beberapa menit) untuk respons yang hilang.
 *   user_account_events    riwayat akun di web Akun & Perangkat (dibuat, login pertama, reset sandi, lepas HP, ...).
 *
 * Access token tetap memakai personal_access_tokens Sanctum (ability "mobile", berumur 1 jam).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('device_id', 100);
            $table->string('name', 150)->nullable();
            $table->string('platform', 30)->nullable();
            $table->string('os_version', 50)->nullable();
            $table->string('app_version', 30)->nullable();
            $table->timestamp('bound_at');
            $table->timestamp('unbound_at')->nullable();                // NULL = perangkat aktif
            $table->string('unbound_reason', 255)->nullable();
            $table->foreignUuid('unbound_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_seen_at')->nullable();
            $table->unsignedInteger('pending_events_count')->nullable();
            $table->timestamp('pending_reported_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'unbound_at']);
        });

        Schema::create('mobile_refresh_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('user_device_id')->constrained('user_devices')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('rotated_at')->nullable();                // diganti; masih berlaku selama masa tenggang
            $table->uuid('replaced_by_id')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'revoked_at']);
        });

        Schema::create('user_account_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('event', 30);                                // App\Enums\AccountEventType
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name', 150)->nullable();
            $table->string('device_name', 150)->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_account_events');
        Schema::dropIfExists('mobile_refresh_tokens');
        Schema::dropIfExists('user_devices');
    }
};
