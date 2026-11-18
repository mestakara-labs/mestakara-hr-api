<?php

namespace Tests\Feature\Attendance;

use App\Models\Employee;
use App\Models\SubUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Pengujian migrasi absensi "hanya data terakhir":
 *   - 2026_11_17_000301: overtime_entries.updated_by (dari created_by) & attendance_import_batches.sub_unit_id (dari pengunggah)
 *   - 2026_11_17_000302: tabel riwayat perubahan diekspor ke CSV lalu dihapus
 */
class AttendanceHistoryMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_history_tables_are_archived_to_csv_before_being_dropped(): void
    {
        Storage::fake('local');
        $migration = $this->migration('2026_11_17_000302_archive_and_drop_attendance_change_history_tables');
        $migration->down();   // buat ulang tabel riwayat (kosong) supaya bisa diisi
        $employee = Employee::factory()->create();
        DB::table('attendance_day_changes')->insert([
            'id' => 'a1', 'employee_id' => $employee->id, 'date' => '2026-10-05', 'action' => 'Diubah', 'source' => 'manual',
            'reason' => 'Surat dokter', 'created_at' => '2026-10-06 08:00:00',
        ]);

        $migration->up();

        $this->assertFalse(Schema::hasTable('attendance_day_changes'));
        $this->assertFalse(Schema::hasTable('overtime_entry_change_items'));
        $files = Storage::disk('local')->files('arsip-riwayat-absensi');
        $this->assertCount(1, $files);   // tabel riwayat yang kosong tidak diarsipkan
        $csv = array_map('str_getcsv', explode("\n", trim(Storage::disk('local')->get(collect($files)->first(fn (string $file) => str_contains($file, '/attendance_day_changes-'))))));
        $this->assertContains('reason', $csv[0]);
        $this->assertSame('Surat dokter', $csv[1][array_search('reason', $csv[0], true)]);
    }

    public function test_last_editor_and_upload_sub_unit_are_backfilled(): void
    {
        $migration = $this->migration('2026_11_17_000301_add_last_editor_and_sub_unit_to_attendance_tables');
        $migration->down();
        $creator = User::factory()->create();
        $uploader = User::factory()->subUnitAdmin($subUnit = SubUnit::factory()->create())->create();
        $employee = Employee::factory()->create();
        DB::table('overtime_entries')->insert([
            'id' => 'o1', 'employee_id' => $employee->id, 'date' => '2026-10-05', 'start_time' => '17:00', 'end_time' => '18:00',
            'duration_minutes' => 60, 'overtime_type' => 'reguler', 'description' => 'Acara', 'source' => 'manual', 'created_by' => $creator->id,
        ]);
        DB::table('attendance_import_batches')->insert([
            'id' => 'b1', 'period' => '2026-10', 'import_type' => 'daftar_hadir', 'employee_category' => 'casual', 'file_name' => 'a.xlsx',
            'uploaded_by' => $uploader->id, 'status' => 'aktif',
        ]);

        $migration->up();

        $this->assertSame($creator->id, DB::table('overtime_entries')->value('updated_by'));
        $this->assertSame($subUnit->id, DB::table('attendance_import_batches')->value('sub_unit_id'));
    }

    private function migration(string $name): object
    {
        return require database_path("migrations/{$name}.php");
    }
}
