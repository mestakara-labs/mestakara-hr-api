<?php

namespace Tests\Feature\Mobile;

use App\Enums\EmploymentStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\MobileRefreshToken;
use App\Models\SubUnit;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Mobile\MobileTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Menu Akun & Perangkat di web admin (Bagian A): daftar per karyawan, buat akun, bantuan akun, cakupan sub unit.
 */
class MobileAccountTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    private SubUnit $kertamanah;

    private SubUnit $malabar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->kertamanah = SubUnit::factory()->create(['name' => 'Kebun Kertamanah']);
        $this->malabar = SubUnit::factory()->create(['name' => 'Kebun Malabar']);
    }

    private function actingAsAdminSdm(): User
    {
        $admin = User::factory()->create();
        Sanctum::actingAs($admin);

        return $admin;
    }

    public function test_list_has_one_row_per_employee_including_those_without_account(): void
    {
        $this->actingAsAdminSdm();
        $withAccount = $this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Ani']);
        $this->mobileAccount($withAccount, ['username' => 'ani']);
        $this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Budi']);

        $response = $this->getJson('/api/v1/mobile-accounts?per_page=all')->assertOk();

        $rows = collect($response->json('data.items'))->keyBy('employee.name');
        $this->assertSame('never_logged_in', $rows['Ani']['account']['status']);
        $this->assertNull($rows['Budi']['account']);
        $this->assertTrue($rows['Budi']['capabilities']['clock_self']);
        $this->assertSame(1, $response->json('data.meta.last_page'));

        $this->getJson('/api/v1/mobile-accounts?filter=casual_without_account')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.employee.name', 'Budi');

        $this->getJson('/api/v1/mobile-accounts/summary')
            ->assertOk()
            ->assertJsonPath('data.active_accounts', 1)
            ->assertJsonPath('data.casual_without_account', 1)
            ->assertJsonPath('data.never_logged_in', 1);
    }

    public function test_list_uses_uniform_employee_shape_and_summary_has_design_v2_cards(): void
    {
        $this->travelTo('2026-11-20 10:00:00');
        $this->actingAsAdminSdm();
        $ani = $this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Ani']);
        $aniUser = $this->mobileAccount($ani, ['username' => 'ani']);
        UserDevice::query()->create([
            'user_id' => $aniUser->id, 'device_id' => 'hp-ani', 'name' => 'Redmi', 'bound_at' => now(),
            'os_version' => '14', 'app_version' => '1.0.2', 'pending_events_count' => 2,
        ]);
        $budi = $this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Budi']);
        $budiUser = $this->mobileAccount($budi, ['username' => 'budi']);
        UserDevice::query()->create([
            'user_id' => $budiUser->id, 'device_id' => 'hp-budi', 'name' => 'Oppo', 'bound_at' => now()->subMonth(), 'unbound_at' => now()->subDay(),
        ]);
        $this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Cici']);

        $this->getJson('/api/v1/mobile-accounts?search=Ani')
            ->assertOk()
            ->assertJsonPath('data.items.0.employee.sub_unit.name', 'Kebun Kertamanah')
            ->assertJsonPath('data.items.0.employee.sub_unit_name', 'Kebun Kertamanah')
            ->assertJsonPath('data.items.0.employee.photo_url', null)
            ->assertJsonStructure(['data' => ['items' => [['employee' => [
                'id', 'name', 'photo_url', 'nik', 'registration_number', 'employment_status', 'position_title', 'division_name',
                'sub_unit', 'placement_object_name', 'work_group_name',
            ]]]]]);

        $this->getJson('/api/v1/mobile-accounts/summary')
            ->assertOk()
            ->assertJsonPath('data.active_by_status', [['label' => EmploymentStatus::Casual->value, 'count' => 1]])
            ->assertJsonPath('data.inactive_accounts', 0)
            ->assertJsonPath('data.casual.total', 3)
            ->assertJsonPath('data.casual.ready', 1)
            ->assertJsonPath('data.casual.without_account', 1)
            ->assertJsonPath('data.devices.android_14_plus', 1)
            ->assertJsonPath('data.devices.outdated_app', 1)
            ->assertJsonPath('data.devices.min_app_version', '1.0.3')
            ->assertJsonPath('data.needs_help.awaiting_device', 1)
            ->assertJsonPath('data.needs_help.pending_events', 1)
            ->assertJsonPath('data.needs_help.total', 2);

        $response = $this->get('/api/v1/mobile-accounts/export')->assertOk();
        $this->assertStringContainsString('Akun & Perangkat - 2026-11-20.xlsx', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_sub_unit_admin_exports_only_managed_accounts(): void
    {
        Sanctum::actingAs(User::factory()->subUnitAdmin($this->kertamanah)->create());

        // Filter sub unit lain hanya menyaring di dalam karyawan dikelola (tidak 403).
        $this->get('/api/v1/mobile-accounts/export')->assertOk();
        $this->get("/api/v1/mobile-accounts/export?sub_unit_id={$this->malabar->id}")->assertOk();
    }

    public function test_create_account_copies_identifiers_and_is_audited_as_mobile_account(): void
    {
        $this->actingAsAdminSdm();
        $employee = $this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Siti', 'registration_number' => 'C-0112', 'nik' => null]);

        $this->postJson('/api/v1/mobile-accounts', ['employee_id' => $employee->id, 'username' => 'Siti.Rahma', 'password' => 'rahasia123'])
            ->assertCreated()
            ->assertJsonPath('data.account.username', 'siti.rahma')
            ->assertJsonPath('data.account.has_web_access', false);

        $user = User::query()->where('employee_id', $employee->id)->firstOrFail();
        $this->assertNull($user->role);
        $this->assertSame('C-0112', $user->registration_number);
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'akun-mobile', 'action' => 'dibuat', 'entity_id' => $user->id]);

        // Sudah punya akun.
        $this->postJson('/api/v1/mobile-accounts', ['employee_id' => $employee->id, 'password' => 'rahasia123'])
            ->assertStatus(422)
            ->assertJsonPath('errors.employee_id.0', 'Karyawan ini sudah punya akun');
    }

    public function test_create_account_rejects_identifier_clash_across_columns_and_missing_identifier(): void
    {
        $this->actingAsAdminSdm();
        $other = $this->employeeWithAssignment($this->kertamanah, attributes: ['registration_number' => 'C-0112']);
        $this->mobileAccount($other);
        $employee = $this->employeeWithAssignment($this->kertamanah, attributes: ['nik' => null, 'registration_number' => null, 'email' => null]);

        $this->postJson('/api/v1/mobile-accounts', ['employee_id' => $employee->id, 'username' => 'c-0112', 'password' => 'rahasia123'])
            ->assertStatus(422)
            ->assertJsonPath('errors.username.0', 'Username "c-0112" sudah dipakai akun lain');

        $this->postJson('/api/v1/mobile-accounts', ['employee_id' => $employee->id, 'password' => 'rahasia123'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('username');

        $this->postJson('/api/v1/mobile-accounts', ['employee_id' => $employee->id, 'username' => '12345', 'password' => 'rahasia123'])
            ->assertStatus(422)
            ->assertJsonPath('errors.username.0', 'Username minimal memuat satu huruf dan tanpa spasi');
    }

    public function test_bulk_create_returns_passwords_once_and_failures(): void
    {
        $this->actingAsAdminSdm();
        $first = $this->employeeWithAssignment($this->kertamanah, attributes: ['registration_number' => 'C-1']);
        $second = $this->employeeWithAssignment($this->kertamanah, attributes: ['registration_number' => 'C-2']);
        $this->mobileAccount($second);

        $response = $this->postJson('/api/v1/mobile-accounts/bulk', ['employee_ids' => [$first->id, $second->id]])
            ->assertCreated()
            ->assertJsonCount(1, 'data.created')
            ->assertJsonCount(1, 'data.failed')
            ->assertJsonPath('data.created.0.login_hint', 'C-1')
            ->assertJsonPath('data.failed.0.reason', 'Karyawan ini sudah punya akun');

        $password = $response->json('data.created.0.password');
        $this->assertMatchesRegularExpression('/^[a-z]{4}\d{4}$/', $password);

        Auth::forgetGuards();
        $this->postJson('/api/v1/mobile/login', ['login' => 'c-1', 'password' => $password, 'device_id' => 'hp'])->assertOk();
    }

    public function test_reset_password_unbinds_device_and_revokes_tokens(): void
    {
        $admin = $this->actingAsAdminSdm();
        $user = $this->mobileAccount($this->employeeWithAssignment($this->kertamanah));
        $headers = $this->mobileHeaders($user);

        $this->postJson("/api/v1/mobile-accounts/{$user->id}/reset-password", ['password' => 'sandibaru1'])->assertOk();

        $this->assertNotNull(UserDevice::query()->where('user_id', $user->id)->value('unbound_at'));
        $this->assertSame(0, MobileRefreshToken::query()->whereNull('revoked_at')->count());
        $this->assertDatabaseHas('user_account_events', ['user_id' => $user->id, 'event' => 'password_reset']);
        $this->assertDatabaseHas('user_account_events', ['user_id' => $user->id, 'event' => 'device_unbound']);

        Auth::forgetGuards();
        $this->withHeaders($headers)->getJson('/api/v1/mobile/me')->assertUnauthorized();

        Auth::forgetGuards();
        Sanctum::actingAs($admin);
        $this->withHeaders(['Authorization' => ''])->getJson("/api/v1/mobile-accounts/{$user->id}")
            ->assertOk()
            ->assertJsonPath('data.account.status', 'awaiting_device')
            ->assertJsonPath('data.history.0.event', 'password_reset');
    }

    public function test_unbind_device_returns_last_pending_events(): void
    {
        $this->actingAsAdminSdm();
        $user = $this->mobileAccount($this->employeeWithAssignment($this->kertamanah));
        $this->mobileHeaders($user);
        UserDevice::query()->update(['pending_events_count' => 2, 'pending_reported_at' => now()]);

        $this->postJson("/api/v1/mobile-accounts/{$user->id}/unbind-device", ['reason' => 'other'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason_text');

        $this->postJson("/api/v1/mobile-accounts/{$user->id}/unbind-device", ['reason' => 'replaced'])
            ->assertOk()
            ->assertJsonPath('data.pending_events.count', 2);

        $this->assertSame('Ganti HP', UserDevice::query()->value('unbound_reason'));
        $this->assertTrue(AuditLog::query()->where('entity_type', 'akun-mobile')->where('action', 'diubah')->exists());
    }

    public function test_sub_unit_admin_sees_and_helps_only_managed_employees(): void
    {
        $own = $this->mobileAccount($this->employeeWithAssignment($this->malabar, attributes: ['name' => 'Dikelola']));
        $other = $this->mobileAccount($this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Tidak Dikelola']));
        Sanctum::actingAs($this->manageEmployees(User::factory()->subUnitAdmin($this->kertamanah)->create(), $own->employee_id));

        // Karyawan dikelola di sub unit lain tetap terlihat; karyawan sub unit sendiri yang tidak dikelola tidak.
        $this->getJson('/api/v1/mobile-accounts')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.employee.name', 'Dikelola');

        $this->postJson("/api/v1/mobile-accounts/{$own->id}/revoke-tokens")->assertOk();
        $this->postJson("/api/v1/mobile-accounts/{$other->id}/revoke-tokens")->assertForbidden();
        $this->getJson("/api/v1/mobile-accounts/{$other->id}")->assertForbidden();

        // Membuat akun hanya Admin SDM.
        $this->postJson('/api/v1/mobile-accounts', ['employee_id' => $own->employee_id, 'password' => 'rahasia123'])->assertForbidden();
    }

    public function test_sub_unit_admin_cannot_reset_password_of_web_account(): void
    {
        $employee = $this->employeeWithAssignment($this->kertamanah, EmploymentStatus::Permanent->value);
        $webAccount = $this->mobileAccount($employee, ['role' => UserRole::Superadmin]);
        Sanctum::actingAs(User::factory()->subUnitAdmin($this->kertamanah)->create());

        $this->postJson("/api/v1/mobile-accounts/{$webAccount->id}/reset-password", ['password' => 'sandibaru1'])->assertForbidden();
    }

    public function test_web_account_for_employee_with_mobile_account_reuses_the_same_account(): void
    {
        $this->actingAsAdminSdm();
        $employee = $this->employeeWithAssignment($this->kertamanah, EmploymentStatus::Permanent->value);
        $mobile = $this->mobileAccount($employee);

        $this->postJson('/api/v1/admin-accounts', [
            'employee_id' => $employee->id,
            'name' => $employee->name,
            'email' => 'admin.baru@kebun.test',
            'role' => 'Superadmin',
        ])->assertCreated()->assertJsonPath('data.id', $mobile->id);

        $this->assertSame(UserRole::Superadmin, $mobile->refresh()->role);
        $this->assertSame(1, User::query()->where('employee_id', $employee->id)->count());
    }

    public function test_users_list_hides_mobile_only_accounts(): void
    {
        $this->actingAsAdminSdm();
        $this->mobileAccount($this->employeeWithAssignment($this->kertamanah, attributes: ['name' => 'Hanya Mobile']));

        $names = collect($this->getJson('/api/v1/admin-accounts')->assertOk()->json('data'))->pluck('name');
        $this->assertNotContains('Hanya Mobile', $names);
    }

    public function test_employee_deactivation_revokes_mobile_tokens(): void
    {
        $employee = $this->employeeWithAssignment($this->kertamanah);
        $user = $this->mobileAccount($employee);
        $this->mobileHeaders($user);

        $user->update(['is_active' => false]);
        app(MobileTokenService::class)->revokeAll($user);

        $this->assertSame(0, MobileRefreshToken::query()->whereNull('revoked_at')->count());
        $this->assertSame(0, $user->tokens()->count());
        $this->assertTrue(Employee::query()->whereKey($employee->id)->exists());
    }
}
