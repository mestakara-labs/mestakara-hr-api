<?php

namespace Tests\Feature\Auth;

use App\Enums\Ability;
use App\Enums\EmployeeActiveStatus;
use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\SubUnit;
use App\Models\User;
use App\Services\Account\UserAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pengujian menu Akun (/admin-accounts) dan data peran di /login & /me.
 */
class UserAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['name' => 'Admin Utama']);
    }

    // ---------------------------------------------------------------------
    // Data user login: role, sub_unit, abilities
    // ---------------------------------------------------------------------

    public function test_me_for_sub_unit_admin_returns_role_sub_unit_and_limited_abilities(): void
    {
        $gunungMas = SubUnit::factory()->create(['name' => 'Agrowisata Gunung Mas', 'afdeling_code' => 'AFD03']);
        Sanctum::actingAs(User::factory()->subUnitAdmin($gunungMas)->create());

        $response = $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.role', 'Admin Sub Unit')
            ->assertJsonPath('data.position', 'Admin Sub Unit')
            ->assertJsonPath('data.sub_unit', ['id' => $gunungMas->id, 'name' => 'Agrowisata Gunung Mas', 'afdeling_code' => 'AFD03']);

        $this->assertSame([
            'dashboard.lihat', 'analitik.lihat', 'karyawan.lihat', 'karyawan.ubah-data-diri', 'absensi.kelola',
            'lembur.kelola', 'jadwal.kelola', 'regu.kelola', 'master.lihat',
            'akun-mobile.lihat', 'akun-mobile.bantu', 'absen-bertanda.tinjau', 'lembur.rekap', 'absen-manual.kelola', 'rekap-hadir.lihat',
        ], $response->json('data.abilities'));
    }

    public function test_login_for_admin_sdm_returns_all_abilities_without_sub_unit(): void
    {
        User::factory()->create(['email' => 'sdm@agrowisata.test', 'password' => 'Rahasia#1']);

        $this->postJson('/api/v1/login', ['login' => 'sdm@agrowisata.test', 'password' => 'Rahasia#1'])
            ->assertOk()
            ->assertJsonPath('data.user.role', 'Superadmin')
            ->assertJsonPath('data.user.sub_unit', null)
            ->assertJsonPath('data.user.abilities', array_map(fn (Ability $ability) => $ability->value, Ability::cases()));
    }

    // ---------------------------------------------------------------------
    // Tambah & ubah akun
    // ---------------------------------------------------------------------

    public function test_create_sub_unit_admin_copies_nik_from_employee(): void
    {
        Sanctum::actingAs($this->admin);
        $employee = Employee::factory()->create(['nik' => '20230007']);
        $subUnit = SubUnit::factory()->create();

        $response = $this->postJson('/api/v1/admin-accounts', $this->form($employee, [
            'role' => 'Admin Sub Unit', 'sub_unit_id' => $subUnit->id,
        ]))
            ->assertCreated()
            ->assertJsonPath('data.nik', '20230007')
            ->assertJsonPath('data.role', 'Admin Sub Unit')
            ->assertJsonPath('data.sub_unit.id', $subUnit->id)
            ->assertJsonPath('data.employee.id', $employee->id)
            ->assertJsonPath('data.is_active', true);

        $user = User::find($response->json('data.id'));
        $this->assertTrue(Hash::check('Rahasia#123', $user->password));
        // Akun baru bisa login dengan NIK karyawan.
        $this->postJson('/api/v1/login', ['login' => '20230007', 'password' => 'Rahasia#123'])->assertOk();
    }

    public function test_employee_without_nik_gets_account_without_nik(): void
    {
        Sanctum::actingAs($this->admin);
        $employee = Employee::factory()->create(['nik' => null]);

        $this->postJson('/api/v1/admin-accounts', $this->form($employee))
            ->assertCreated()
            ->assertJsonPath('data.nik', null)
            ->assertJsonPath('data.sub_unit', null);
    }

    public function test_role_and_sub_unit_must_match(): void
    {
        Sanctum::actingAs($this->admin);
        $employee = Employee::factory()->create();

        $this->postJson('/api/v1/admin-accounts', $this->form($employee, ['role' => 'Admin Sub Unit']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.sub_unit_id.0', 'Sub unit wajib dipilih untuk Admin Sub Unit');

        $this->postJson('/api/v1/admin-accounts', $this->form($employee, ['sub_unit_id' => SubUnit::factory()->create()->id]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.sub_unit_id.0', 'Superadmin tidak terikat sub unit; kosongkan sub unit');
    }

    public function test_one_employee_one_account_and_inactive_employee_is_refused(): void
    {
        Sanctum::actingAs($this->admin);
        $owner = Employee::factory()->create();
        User::factory()->create(['employee_id' => $owner->id]);
        $inactive = Employee::factory()->create(['active_status' => EmployeeActiveStatus::Inactive->value]);

        $this->postJson('/api/v1/admin-accounts', $this->form($owner))
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_id.0', 'Karyawan ini sudah punya akun');
        $this->postJson('/api/v1/admin-accounts', $this->form($inactive))
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_id.0', 'Karyawan sudah nonaktif');
        $this->postJson('/api/v1/admin-accounts', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['employee_id', 'name', 'email', 'role', 'password']);
    }

    public function test_update_keeps_password_when_empty_and_resets_when_filled(): void
    {
        Sanctum::actingAs($this->admin);
        $employee = Employee::factory()->create();
        $user = User::factory()->create(['employee_id' => $employee->id, 'password' => 'Lama#1234']);

        $this->putJson("/api/v1/admin-accounts/{$user->id}", $this->form($employee, ['name' => 'Nama Baru', 'password' => '']))
            ->assertOk()
            ->assertJsonPath('data.name', 'Nama Baru');
        $this->assertTrue(Hash::check('Lama#1234', $user->refresh()->password));

        $this->putJson("/api/v1/admin-accounts/{$user->id}", $this->form($employee, ['password' => 'Baru#5678']))->assertOk();
        $this->assertTrue(Hash::check('Baru#5678', $user->refresh()->password));
    }

    public function test_index_and_show(): void
    {
        Sanctum::actingAs($this->admin);
        $other = User::factory()->subUnitAdmin()->create(['name' => 'Budi']);

        $this->getJson('/api/v1/admin-accounts')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.name', 'Budi');
        $this->getJson("/api/v1/admin-accounts/{$other->id}")
            ->assertOk()
            ->assertJsonPath('data.role', 'Admin Sub Unit')
            ->assertJsonPath('data.sub_unit.id', $other->sub_unit_id);
    }

    // ---------------------------------------------------------------------
    // Aktif / nonaktif / hapus & pengaman Admin SDM terakhir
    // ---------------------------------------------------------------------

    public function test_deactivate_revokes_tokens_and_activate_restores(): void
    {
        Sanctum::actingAs($this->admin);
        $user = User::factory()->subUnitAdmin()->create();
        $user->createToken('dashboard');

        $this->postJson("/api/v1/admin-accounts/{$user->id}/deactivate")
            ->assertOk()
            ->assertJsonPath('data.is_active', false);
        $this->assertSame(0, $user->tokens()->count());

        $this->postJson("/api/v1/admin-accounts/{$user->id}/activate")
            ->assertOk()
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.deactivated_at', null);
    }

    public function test_account_of_inactive_employee_cannot_be_activated(): void
    {
        Sanctum::actingAs($this->admin);
        $employee = Employee::factory()->create(['active_status' => EmployeeActiveStatus::Inactive->value]);
        $user = User::factory()->inactive()->create(['employee_id' => $employee->id]);

        $this->postJson("/api/v1/admin-accounts/{$user->id}/activate")
            ->assertUnprocessable()
            ->assertJsonPath('errors.is_active.0', 'Karyawan pemilik akun sudah nonaktif, jadi akunnya tidak bisa diaktifkan');
    }

    public function test_delete_account_but_not_your_own(): void
    {
        Sanctum::actingAs($this->admin);
        $user = User::factory()->subUnitAdmin()->create();

        $this->deleteJson("/api/v1/admin-accounts/{$user->id}")->assertOk();
        $this->assertModelMissing($user);

        $this->deleteJson("/api/v1/admin-accounts/{$this->admin->id}")
            ->assertUnprocessable()
            ->assertJsonPath('errors.user.0', 'Anda tidak dapat menghapus akun Anda sendiri');
        $this->postJson("/api/v1/admin-accounts/{$this->admin->id}/deactivate")
            ->assertUnprocessable()
            ->assertJsonPath('errors.is_active.0', 'Anda tidak dapat menonaktifkan akun Anda sendiri');
    }

    public function test_last_active_admin_sdm_cannot_be_demoted(): void
    {
        Sanctum::actingAs($this->admin);
        $employee = Employee::factory()->create();
        $this->admin->update(['employee_id' => $employee->id]);

        $this->putJson("/api/v1/admin-accounts/{$this->admin->id}", $this->form($employee, [
            'role' => 'Admin Sub Unit', 'sub_unit_id' => SubUnit::factory()->create()->id,
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.role.0', 'Superadmin aktif terakhir tidak boleh diturunkan perannya');

        // Dengan Admin SDM aktif lain, penurunan peran boleh.
        User::factory()->create();
        $this->putJson("/api/v1/admin-accounts/{$this->admin->id}", $this->form($employee, [
            'role' => 'Admin Sub Unit', 'sub_unit_id' => SubUnit::factory()->create()->id,
        ]))->assertOk();
    }

    public function test_last_active_admin_sdm_cannot_be_deactivated_or_deleted(): void
    {
        $accounts = app(UserAccountService::class);
        // Pelaku lain (mis. Admin SDM yang tokennya belum habis) — pengaman tetap berlaku.
        $actor = User::factory()->create(['role' => UserRole::Superadmin, 'is_active' => false]);

        foreach (['deactivate' => 'is_active', 'delete' => 'user'] as $action => $field) {
            try {
                $accounts->{$action}($this->admin, $actor);
                $this->fail("{$action} seharusnya ditolak");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }

        $this->assertTrue($this->admin->refresh()->is_active);
    }

    /** Isian form akun untuk karyawan tsb. */
    private function form(Employee $employee, array $override = []): array
    {
        return array_merge([
            'employee_id' => $employee->id,
            'name' => $employee->name,
            'email' => 'akun.'.$employee->id.'@agrowisata.test',
            'role' => 'Superadmin',
            'sub_unit_id' => null,
            'password' => 'Rahasia#123',
        ], $override);
    }
}
