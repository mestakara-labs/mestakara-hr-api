<?php

namespace Tests\Feature\Mobile;

use App\Models\AttendanceEvent;
use App\Models\AttendanceLocation;
use App\Models\Shift;
use App\Models\SubUnit;
use App\Models\User;
use App\Models\WorkGroup;
use Database\Seeders\MobileDemoCleanupSeeder;
use Database\Seeders\MobileDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Seeder data uji aplikasi mobile (dev) dan pembersihnya: dibuat lengkap, lalu terhapus tanpa menyentuh data karyawan.
 */
class MobileDemoSeederTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    public function test_seed_then_cleanup_restores_original_state(): void
    {
        $subUnit = SubUnit::factory()->create(['name' => 'Gunung Mas']);
        $employees = collect(range(1, 5))->map(fn (int $i) => $this->employeeWithAssignment($subUnit, attributes: ['name' => "Casual {$i}"]));
        $usersBefore = User::query()->count();
        $auditsBefore = DB::table('audit_logs')->count();

        $this->seed(MobileDemoSeeder::class);

        $this->assertSame(4, DB::table('work_group_members')->count());
        $this->assertSame(3, DB::table('assignment_supervisors')->count());
        $this->assertNotNull(User::query()->where('username', 'uji.atasan')->value('id'));
        $this->assertSame(1, AttendanceLocation::query()->count());
        $this->assertSame($auditsBefore, DB::table('audit_logs')->count());

        $casual = User::query()->where('username', 'uji.casual')->firstOrFail();
        $headers = $this->mobileHeaders($casual);
        $this->withHeaders($headers)->getJson('/api/v1/mobile/me')
            ->assertOk()
            ->assertJsonPath('data.capabilities.can_clock_self', true);
        AttendanceEvent::query()->create([
            'employee_id' => $casual->employee_id, 'event_type' => 'clock_in', 'work_date' => now()->toDateString(),
            'occurred_at' => now(), 'is_valid' => true,
        ]);

        $this->seed(MobileDemoCleanupSeeder::class);

        $this->assertSame($usersBefore, User::query()->count());
        $this->assertSame(0, WorkGroup::query()->count());
        $this->assertSame(0, Shift::query()->count());
        $this->assertSame(0, AttendanceLocation::query()->count());
        $this->assertSame(0, AttendanceEvent::query()->count());
        $this->assertSame(0, DB::table('assignment_supervisors')->count());
        $this->assertSame(0, DB::table('schedules')->count());
        $this->assertSame(5, $employees->count());
        $this->assertSame(5, DB::table('employees')->where('employment_status', 'Karyawan Casual')->count());
    }
}
