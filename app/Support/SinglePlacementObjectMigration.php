<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PINDAH DATA OBJEK PENEMPATAN dari tabel pivot (boleh banyak) ke kolom placement_object_id (satu objek).
 * Dipakai sekali oleh migrasi "move_placement_objects_to_single_column".
 *
 *   - Baris dengan beberapa objek: yang dipertahankan = objek pertama menurut NAMA A–Z (pivot tidak menyimpan urutan).
 *   - Setiap baris yang objeknya dibuang dicatat di placement_migration_logs, supaya Admin SDM bisa memeriksa
 *     dan mengoreksi. Cetak laporannya dengan: php artisan hr:placement-migration-report
 */
class SinglePlacementObjectMigration
{
    /**
     * @param  string  $table  tabel pemilik kolom, mis. "position_assignments"
     * @param  string  $pivot  tabel pivot lama, mis. "assignment_placement_objects"
     * @param  string  $pivotKey  kolom di pivot yang menunjuk baris $table, mis. "assignment_id"
     * @return int jumlah baris yang objeknya dibuang sebagian
     */
    public static function run(string $table, string $pivot, string $pivotKey): int
    {
        $objectsPerRow = DB::table($pivot)
            ->join('placement_objects', 'placement_objects.id', '=', "{$pivot}.placement_object_id")
            ->orderBy("{$pivot}.{$pivotKey}")
            ->orderBy('placement_objects.name')
            ->get(["{$pivot}.{$pivotKey} as row_id", 'placement_objects.id', 'placement_objects.name'])
            ->groupBy('row_id');

        $employeeIds = DB::table($table)->whereIn('id', $objectsPerRow->keys())->pluck('employee_id', 'id');
        $loggedRows = 0;

        foreach ($objectsPerRow as $rowId => $objects) {
            $kept = $objects->first();
            DB::table($table)->where('id', $rowId)->update(['placement_object_id' => $kept->id]);

            if ($objects->count() > 1) {
                DB::table('placement_migration_logs')->insert([
                    'id' => (string) Str::uuid(),
                    'source_table' => $table,
                    'row_id' => $rowId,
                    'employee_id' => $employeeIds[$rowId] ?? null,
                    'kept_object_name' => $kept->name,
                    'dropped_object_names' => $objects->slice(1)->pluck('name')->implode(', '),
                    'created_at' => now(),
                ]);
                $loggedRows++;
            }
        }

        return $loggedRows;
    }
}
