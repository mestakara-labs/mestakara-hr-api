<?php

namespace Tests\Feature\Mobile;

use App\Enums\EmploymentStatus;
use App\Models\Employee;
use App\Models\MobileRefreshToken;
use App\Models\SubUnit;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Mobile\SupervisorTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Login, token, perangkat, dan kemampuan di aplikasi mobile (Bagian A).
 */
class MobileAuthTest extends TestCase
{
    use MobileTestHelpers, RefreshDatabase;

    private SubUnit $subUnit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subUnit = SubUnit::factory()->create(['name' => 'Kebun Kertamanah']);
    }

    private function login(array $overrides = []): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/v1/mobile/login', [
            'login' => 'siti.rahma',
            'password' => 'rahasia123',
            'device_id' => 'hp-siti',
            'device_name' => 'Xiaomi Redmi 13C',
            ...$overrides,
        ]);
    }

    private function siti(): User
    {
        $employee = $this->employeeWithAssignment($this->subUnit, attributes: ['name' => 'Siti Rahmawati', 'registration_number' => 'C-0112', 'nik' => null]);

        return $this->mobileAccount($employee, ['username' => 'siti.rahma']);
    }

    public function test_login_with_any_identifier_case_insensitive_binds_device_and_returns_capabilities(): void
    {
        $this->siti();

        $this->login(['login' => 'c-0112'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['access_token', 'refresh_token', 'expires_in', 'user' => ['id', 'name', 'capabilities', 'device']]])
            ->assertJsonPath('data.expires_in', 3600)
            ->assertJsonPath('data.user.name', 'Siti Rahmawati')
            ->assertJsonPath('data.user.registration_number', 'C-0112')
            ->assertJsonPath('data.user.device.name', 'Xiaomi Redmi 13C')
            ->assertJsonPath('data.user.capabilities', [
                'can_clock_self' => true,
                'can_clock_for_subordinates' => false,
                'can_approve' => false,
                'can_self_service' => true,
                'can_submit_overtime' => true,
                'is_superadmin' => false,
                'is_sub_unit_admin' => false,
            ]);

        $this->assertSame(1, UserDevice::query()->count());
        $this->assertDatabaseHas('user_account_events', ['event' => 'first_login_bound', 'device_name' => 'Xiaomi Redmi 13C']);
        $this->login(['login' => 'SITI.RAHMA'])->assertOk();
    }

    public function test_wrong_password_returns_422_with_code(): void
    {
        $this->siti();

        $this->login(['password' => 'salah'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_credentials')
            ->assertJsonMissingPath('success');
    }

    public function test_second_device_is_refused_with_device_bound(): void
    {
        $this->siti();
        $this->login()->assertOk();

        $this->login(['device_id' => 'hp-lain'])
            ->assertForbidden()
            ->assertJsonPath('code', 'device_bound');
    }

    public function test_refresh_rotates_token_with_grace_period_and_rejects_other_device(): void
    {
        $this->siti();
        $refresh = $this->login()->json('data.refresh_token');

        $first = $this->postJson('/api/v1/mobile/refresh', ['refresh_token' => $refresh, 'device_id' => 'hp-siti'])
            ->assertOk()
            ->json('data');
        $this->assertNotSame($refresh, $first['refresh_token']);

        // Respons hilang: token lama masih diterima selama masa tenggang.
        $this->postJson('/api/v1/mobile/refresh', ['refresh_token' => $refresh, 'device_id' => 'hp-siti'])->assertOk();

        $this->travel(6)->minutes();
        $this->postJson('/api/v1/mobile/refresh', ['refresh_token' => $refresh, 'device_id' => 'hp-siti'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'refresh_invalid');

        $this->postJson('/api/v1/mobile/refresh', ['refresh_token' => $first['refresh_token'], 'device_id' => 'hp-lain'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'refresh_invalid');

        $this->assertSame(64, strlen(MobileRefreshToken::query()->value('token_hash')));
    }

    public function test_access_token_expires_after_one_hour(): void
    {
        $this->siti();
        $access = $this->login()->json('data.access_token');

        $this->withToken($access)->getJson('/api/v1/mobile/me')->assertOk();

        $this->travel(61)->minutes();
        Auth::forgetGuards();
        $this->withToken($access)->getJson('/api/v1/mobile/me')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'unauthenticated');
    }

    public function test_pending_events_header_is_stored_on_the_device(): void
    {
        $user = $this->siti();

        $this->withHeaders([...$this->mobileHeaders($user), 'X-Pending-Events' => '3'])
            ->getJson('/api/v1/mobile/me')
            ->assertOk()
            ->assertHeader('x-server-time');

        $device = UserDevice::query()->first();
        $this->assertSame(3, $device->pending_events_count);
        $this->assertNotNull($device->pending_reported_at);
        $this->assertNotNull($device->last_seen_at);
    }

    public function test_mobile_only_account_cannot_use_web_and_web_token_cannot_use_mobile(): void
    {
        $this->siti();

        $this->postJson('/api/v1/login', ['login' => 'siti.rahma', 'password' => 'rahasia123'])
            ->assertForbidden()
            ->assertJsonPath('message', 'Akun ini tidak punya akses web.');

        $mobileToken = $this->login()->json('data.access_token');
        Auth::forgetGuards();
        $this->withToken($mobileToken)->getJson('/api/v1/me')->assertForbidden();

        $admin = User::factory()->create(['email' => 'sdm@x.test', 'password' => 'Rahasia#1']);
        $webToken = $admin->createToken('dashboard')->plainTextToken;
        Auth::forgetGuards();
        $this->withToken($webToken)->getJson('/api/v1/mobile/me')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'token_invalid');
    }

    public function test_supervisor_capabilities_come_from_position_relations(): void
    {
        $budi = $this->employeeWithAssignment($this->subUnit, EmploymentStatus::Permanent->value, ['name' => 'Budi Santoso']);
        $dewi = $this->employeeWithAssignment($this->subUnit, attributes: ['name' => 'Dewi Lestari']);
        $siti = $this->employeeWithAssignment($this->subUnit, attributes: ['name' => 'Siti']);
        $this->linkSupervisor($dewi, $budi);
        $this->linkSupervisor($siti, $dewi);
        $budiAccount = $this->mobileAccount($budi);

        $this->withHeaders($this->mobileHeaders($budiAccount))
            ->getJson('/api/v1/mobile/me')
            ->assertOk()
            ->assertJsonPath('data.capabilities', [
                'can_clock_self' => false,
                'can_clock_for_subordinates' => true,
                'can_approve' => true,
                'can_self_service' => false,
                'can_submit_overtime' => true,
                'is_superadmin' => false,
                'is_sub_unit_admin' => false,
            ]);
    }

    public function test_ended_supervisor_assignment_passes_authority_one_level_up(): void
    {
        $chief = $this->employeeWithAssignment($this->subUnit, EmploymentStatus::Permanent->value);
        $foreman = $this->employeeWithAssignment($this->subUnit, EmploymentStatus::Permanent->value, assignment: ['start_date' => '2019-01-01', 'end_date' => '2020-06-30']);
        $picker = $this->employeeWithAssignment($this->subUnit);
        $this->linkSupervisor($foreman, $chief);
        $this->linkSupervisor($picker, $foreman);

        $tree = app(SupervisorTree::class);
        $this->assertSame([$picker->id], $tree->subordinateIdsOf($chief->id, '2026-11-03'));
        $this->assertSame([], $tree->subordinateIdsOf($foreman->id, '2026-11-03'));
        $this->assertTrue($tree->isSupervisorOf($foreman->id, $picker->id, '2020-03-01'));
    }

    public function test_change_password_and_logout(): void
    {
        $user = $this->siti();
        $headers = $this->mobileHeaders($user);

        $this->withHeaders($headers)->postJson('/api/v1/mobile/change-password', [
            'current_password' => 'salah123', 'new_password' => 'baru12345', 'new_password_confirmation' => 'baru12345',
        ])->assertStatus(422)->assertJsonPath('code', 'wrong_password');

        $this->withHeaders($headers)->postJson('/api/v1/mobile/change-password', [
            'current_password' => 'rahasia123', 'new_password' => 'baru12345', 'new_password_confirmation' => 'baru12345',
        ])->assertOk();

        $this->withHeaders($headers)->postJson('/api/v1/mobile/logout')->assertOk();
        Auth::forgetGuards();
        $this->withHeaders($headers)->getJson('/api/v1/mobile/me')->assertUnauthorized();
    }

    public function test_employee_identifier_changes_follow_to_the_account(): void
    {
        $user = $this->siti();
        $employee = Employee::query()->find($user->employee_id);

        $employee->update(['registration_number' => 'C-0999', 'email' => 'siti@kebun.test']);

        $user->refresh();
        $this->assertSame('C-0999', $user->registration_number);
        $this->assertSame('siti@kebun.test', $user->email);
    }
}
