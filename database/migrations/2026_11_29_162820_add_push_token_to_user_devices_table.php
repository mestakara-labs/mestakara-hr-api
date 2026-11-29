<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Token push FCM per perangkat terikat (satu HP = satu token). Push hanya dikirim ke perangkat yang masih terikat,
 * jadi lepas ikatan / logout otomatis menghentikan push ke HP lama.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_devices', function (Blueprint $table) {
            $table->string('push_token', 512)->nullable()->after('app_version');
            $table->timestamp('push_token_updated_at')->nullable()->after('push_token');
            $table->index('push_token');
        });
    }

    public function down(): void
    {
        Schema::table('user_devices', function (Blueprint $table) {
            $table->dropIndex(['push_token']);
        });
        Schema::table('user_devices', function (Blueprint $table) {
            $table->dropColumn(['push_token', 'push_token_updated_at']);
        });
    }
};
