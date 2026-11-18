<?php

use App\Support\SinglePlacementObjectMigration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SATU KARYAWAN, SATU OBJEK PENEMPATAN.
 *
 *   position_assignments.placement_object_id        objek penugasan (pengganti pivot assignment_placement_objects)
 *   transfer_items.placement_object_id              objek rencana mutasi (pengganti transfer_item_placement_objects)
 *   employee_activation_items.placement_object_id   objek rencana penambahan (pengganti activation_item_placement_objects)
 *   placement_migration_logs                        laporan objek yang dibuang saat pindah data
 *
 * Data lama dipindah oleh SinglePlacementObjectMigration (objek pertama menurut nama A–Z dipertahankan).
 * Pivot lama dihapus di migrasi berikutnya, supaya laporan sudah tersimpan sebelum datanya hilang.
 */
return new class extends Migration
{
    /** [tabel pemilik, pivot lama, kolom pivot yang menunjuk tabel pemilik] */
    private const SOURCES = [
        ['position_assignments', 'assignment_placement_objects', 'assignment_id'],
        ['transfer_items', 'transfer_item_placement_objects', 'transfer_item_id'],
        ['employee_activation_items', 'activation_item_placement_objects', 'activation_item_id'],
    ];

    public function up(): void
    {
        Schema::create('placement_migration_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('source_table', 50);
            $table->uuid('row_id');
            $table->uuid('employee_id')->nullable();
            $table->string('kept_object_name', 150);
            $table->text('dropped_object_names');
            $table->timestamp('created_at')->nullable();
        });

        foreach (self::SOURCES as [$table]) {
            Schema::table($table, function (Blueprint $table) {
                $table->foreignUuid('placement_object_id')->nullable()->after('sub_unit_id')
                    ->constrained('placement_objects')->restrictOnDelete();
            });
        }

        foreach (self::SOURCES as [$table, $pivot, $pivotKey]) {
            SinglePlacementObjectMigration::run($table, $pivot, $pivotKey);
        }
    }

    public function down(): void
    {
        foreach (self::SOURCES as [$table]) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropConstrainedForeignId('placement_object_id');
            });
        }

        Schema::dropIfExists('placement_migration_logs');
    }
};
