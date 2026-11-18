<?php

namespace Tests\Feature\Organization;

use App\Models\Employee;
use App\Models\PlacementObject;
use App\Models\PositionAssignment;
use App\Support\SinglePlacementObjectMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pengujian pindah data "satu penugasan, satu objek": pivot lama -> kolom placement_object_id,
 * dan laporan CSV untuk Admin SDM (php artisan hr:placement-migration-report).
 *
 * Pivot lama sudah dihapus oleh migrasi, jadi pengujian membuatnya ulang (bentuk sama) lalu menjalankan
 * SinglePlacementObjectMigration seperti yang dilakukan migrasi.
 */
class PlacementObjectMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('assignment_placement_objects', function (Blueprint $table) {
            $table->foreignUuid('assignment_id');
            $table->foreignUuid('placement_object_id');
        });
    }

    public function test_keeps_first_object_by_name_and_logs_the_dropped_ones(): void
    {
        $employee = Employee::factory()->create(['name' => 'Ani', 'registration_number' => '7530']);
        $several = PositionAssignment::factory()->for($employee)->create();
        $single = PositionAssignment::factory()->create();
        $concurrent = PositionAssignment::factory()->for($employee)->atBrmLevel(2)->create(['assignment_status' => 'Plt']);
        $this->link($several, 'Tiket', 'ATV', 'Parkir');
        $this->link($single, 'Tea Walk');
        $this->link($concurrent, 'Bungalow');

        $loggedRows = SinglePlacementObjectMigration::run('position_assignments', 'assignment_placement_objects', 'assignment_id');

        $this->assertSame(1, $loggedRows);
        $this->assertSame('ATV', $several->refresh()->placementObject->name);
        $this->assertSame('Tea Walk', $single->refresh()->placementObject->name);
        // Objek jabatan rangkap TIDAK dibuang.
        $this->assertSame('Bungalow', $concurrent->refresh()->placementObject->name);

        $log = DB::table('placement_migration_logs')->sole();
        $this->assertSame($several->id, $log->row_id);
        $this->assertSame($employee->id, $log->employee_id);
        $this->assertSame('ATV', $log->kept_object_name);
        $this->assertSame('Parkir, Tiket', $log->dropped_object_names);
    }

    public function test_report_command_writes_csv(): void
    {
        $employee = Employee::factory()->create(['name' => 'Ani', 'registration_number' => '7530']);
        $assignment = PositionAssignment::factory()->for($employee)->create();
        $this->link($assignment, 'Tiket', 'ATV');
        SinglePlacementObjectMigration::run('position_assignments', 'assignment_placement_objects', 'assignment_id');
        $path = tempnam(sys_get_temp_dir(), 'csv');

        $this->artisan('hr:placement-migration-report', ['--output' => $path])
            ->expectsOutput("1 baris ditulis ke {$path}.")
            ->assertSuccessful();

        $lines = array_map('str_getcsv', file($path, FILE_IGNORE_NEW_LINES));
        unlink($path);
        $this->assertSame(['Data', 'No. Registrasi', 'Nama Karyawan', 'Jabatan', 'Status Jabatan', 'Objek Dipertahankan', 'Objek Dibuang', 'ID Baris'], $lines[0]);
        $this->assertSame(
            ['Jabatan Karyawan', '7530', 'Ani', $assignment->position->title, 'Definitif', 'ATV', 'Tiket', $assignment->id],
            $lines[1],
        );
    }

    /** Pasang objek-objek (dibuat dengan nama tsb.) ke penugasan lewat pivot lama. */
    private function link(PositionAssignment $assignment, string ...$objectNames): void
    {
        foreach ($objectNames as $name) {
            DB::table('assignment_placement_objects')->insert([
                'assignment_id' => $assignment->id,
                'placement_object_id' => PlacementObject::factory()->create(['name' => $name])->id,
            ]);
        }
    }
}
