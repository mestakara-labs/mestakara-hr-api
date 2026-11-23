<?php

namespace Tests\Feature\Audit;

use App\Enums\AuditAction;
use App\Enums\AuditEntity;
use App\Models\AttendanceDay;
use App\Models\AuditLog;
use App\Models\Division;
use App\Models\Employee;
use App\Models\SubUnit;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Database\Seeders\SignatureSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Attendance\AttendanceTestHelpers;
use Tests\TestCase;

/**
 * Pengujian log audit: pencatatan otomatis (trait Auditable), entri manual (login, kunci / buka periode, unggahan),
 * dan GET /audit-logs.
 */
class AuditLogTest extends TestCase
{
    use AttendanceTestHelpers, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-05 10:00:00');
        $this->admin = User::factory()->create(['name' => 'Admin SDM']);
        Sanctum::actingAs($this->admin);
    }

    public function test_master_changes_are_logged_with_old_and_new_values(): void
    {
        $id = $this->postJson('/api/v1/divisions', ['code' => 'WIS', 'name' => 'Bidang Wisata', 'description' => ''])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/divisions/{$id}", ['code' => 'WIS', 'name' => 'Bidang Agrowisata', 'description' => ''])->assertOk();
        $this->deleteJson("/api/v1/divisions/{$id}")->assertOk();

        $logs = AuditLog::where('entity_type', 'bidang')->orderBy('created_at')->orderBy('id')->get();
        $this->assertSame(['dibuat', 'diubah', 'dihapus'], $logs->map(fn (AuditLog $log) => $log->action->value)->all());
        $this->assertSame([['field' => 'name', 'old_value' => 'Bidang Wisata', 'new_value' => 'Bidang Agrowisata']], $logs[1]->changes);
        $this->assertSame(['Admin SDM', 'Superadmin', 'Bidang Agrowisata'], [$logs[1]->user_name, $logs[1]->role, $logs[1]->entity_label]);
        $this->assertSame('127.0.0.1', $logs[1]->ip_address);
    }

    public function test_employee_change_is_logged_with_employee_label(): void
    {
        $employee = Employee::factory()->create(['name' => 'Ani', 'registration_number' => '7761', 'address' => 'Lama']);

        $employee->update(['address' => 'Jl. Puncak']);

        $log = AuditLog::where('entity_type', 'karyawan')->where('action', 'diubah')->sole();
        $this->assertSame('Ani', $log->entity_label);
        $this->assertSame($employee->id, $log->entity_id);
        $this->assertSame([['field' => 'address', 'old_value' => 'Lama', 'new_value' => 'Jl. Puncak']], $log->changes);
    }

    public function test_password_is_never_logged_and_login_is_one_entry(): void
    {
        $account = User::factory()->create(['email' => 'rina@agrowisata.test', 'password' => 'Rahasia#123']);
        $this->assertNotContains('password', array_column(AuditLog::where('entity_id', $account->id)->sole()->changes, 'field'));

        $this->postJson('/api/v1/login', ['login' => 'rina@agrowisata.test', 'password' => 'Rahasia#123'])->assertOk();

        // Login = satu entri "login"; perubahan last_login_at tidak dicatat sebagai "diubah".
        $logs = AuditLog::where('entity_id', $account->id)->where('action', '!=', 'dibuat')->get();
        $this->assertSame(['login'], $logs->map(fn (AuditLog $log) => $log->action->value)->all());
        $this->assertSame($account->name, $logs[0]->user_name);
    }

    public function test_payroll_period_lock_and_unlock_are_logged(): void
    {
        $this->seed(SignatureSettingSeeder::class);

        $this->postJson('/api/v1/payroll/lock', ['period' => '2026-10'])->assertOk();
        $this->postJson('/api/v1/payroll/unlock', ['period' => '2026-10', 'reason' => 'Salah input lembur'])->assertOk();

        $logs = AuditLog::where('entity_type', 'periode-upah')->orderBy('created_at')->orderBy('id')->get();
        $this->assertSame(['dikunci', 'dibuka'], $logs->map(fn (AuditLog $log) => $log->action->value)->all());
        $this->assertSame('Periode Upah Oktober 2026', $logs[0]->entity_label);
        $this->assertSame([['field' => 'alasan', 'old_value' => null, 'new_value' => 'Salah input lembur']], $logs[1]->changes);
    }

    public function test_attendance_upload_is_one_summary_entry_not_one_per_cell(): void
    {
        $this->travelTo('2026-10-20 10:00:00');
        $ani = $this->casual('Ani', '7761');
        $this->casual('Budi', '7530');
        $before = AuditLog::pluck('id')->all();
        $spreadsheet = $this->template('daftar_hadir');
        $this->setCodes($spreadsheet, $ani, [1 => 'K', 2 => 'K', 3 => 'S']);

        $this->import($spreadsheet, 'daftar_hadir')->assertCreated();

        $this->assertSame(3, AttendanceDay::count());
        $this->assertSame(1, AuditLog::whereNotIn('id', $before)->count());
        $log = AuditLog::where('action', 'diunggah')->sole();
        $this->assertSame('unggah-absensi', $log->entity_type->value);
        $this->assertStringStartsWith('Unggah Daftar Hadir Karyawan Casual Oktober 2026', $log->entity_label);
        $changes = array_column($log->changes, 'new_value', 'field');
        $this->assertSame(['2', '0', '3'], [$changes['baris_diproses'], $changes['baris_ditolak'], $changes['dibuat']]);
    }

    public function test_seeder_data_is_not_logged(): void
    {
        $before = AuditLog::count();

        AuditLogger::withoutAuditing(fn () => Division::factory()->create());

        $this->assertSame($before, AuditLog::count());
    }

    public function test_audit_log_endpoint_filters_and_paginates(): void
    {
        Division::factory()->count(3)->create();
        Employee::factory()->create(['name' => 'Siti Aminah']);
        AuditLogger::record(AuditAction::Login, AuditEntity::User, $this->admin->id, 'Admin SDM');

        $response = $this->getJson('/api/v1/audit-logs?entity_type=bidang&per_page=2&page=2')->assertOk();
        $response->assertJsonPath('data.meta', ['current_page' => 2, 'per_page' => 2, 'total' => 3, 'last_page' => 2])
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.entity_type', 'bidang')
            ->assertJsonPath('data.items.0.entity_type_label', 'Bidang')
            ->assertJsonPath('data.items.0.action', 'dibuat')
            ->assertJsonPath('data.items.0.user.name', 'Admin SDM');

        $this->getJson('/api/v1/audit-logs?search=Siti')->assertOk()->assertJsonPath('data.meta.total', 1)->assertJsonPath('data.items.0.entity_label', 'Siti Aminah');
        $this->getJson('/api/v1/audit-logs?action=login')->assertOk()->assertJsonPath('data.meta.total', 1);
        $this->getJson('/api/v1/audit-logs?from=2026-11-06')->assertOk()->assertJsonPath('data.meta.total', 0);
        $this->getJson("/api/v1/audit-logs?user_id={$this->admin->id}&to=2026-11-05")->assertOk()->assertJsonPath('data.meta.total', 5);
        $this->getJson('/api/v1/audit-logs?entity_type=tidak-ada')->assertUnprocessable()->assertJsonValidationErrors('entity_type');

        Sanctum::actingAs(User::factory()->subUnitAdmin(SubUnit::factory()->create())->create());
        $this->getJson('/api/v1/audit-logs')->assertForbidden();
    }
}
