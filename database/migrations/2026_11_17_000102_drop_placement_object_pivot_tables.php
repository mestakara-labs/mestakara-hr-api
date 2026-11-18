<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hapus pivot objek penempatan lama (sudah dipindah ke kolom placement_object_id oleh migrasi sebelumnya).
 * down() membuat ulang pivot dan mengisinya dari kolom (objek yang dibuang tidak kembali).
 */
return new class extends Migration
{
    /** [pivot lama, kolom pivot yang menunjuk tabel pemilik, tabel pemilik] */
    private const PIVOTS = [
        ['assignment_placement_objects', 'assignment_id', 'position_assignments'],
        ['transfer_item_placement_objects', 'transfer_item_id', 'transfer_items'],
        ['activation_item_placement_objects', 'activation_item_id', 'employee_activation_items'],
    ];

    public function up(): void
    {
        foreach (self::PIVOTS as [$pivot]) {
            Schema::dropIfExists($pivot);
        }
    }

    public function down(): void
    {
        foreach (self::PIVOTS as [$pivot, $key, $owner]) {
            Schema::create($pivot, function (Blueprint $table) use ($key, $owner) {
                $table->foreignUuid($key)->constrained($owner)->cascadeOnDelete();
                $table->foreignUuid('placement_object_id')->constrained('placement_objects')->restrictOnDelete();
                $table->primary([$key, 'placement_object_id']);
            });

            DB::table($pivot)->insertUsing(
                [$key, 'placement_object_id'],
                DB::table($owner)->whereNotNull('placement_object_id')->select('id', 'placement_object_id'),
            );
        }
    }
};
