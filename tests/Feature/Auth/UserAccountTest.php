<?php

namespace Tests\Feature\Auth;

use App\Enums\Ability;
use App\Enums\EmployeeActiveStatus;
use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\PositionAssignment;
use App\Models\SubUnit;
use App\Models\User;
use App\Services\Account\UserAccountService;
use App\Services\Mobile\MobileTokenService;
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

    public function test_create_gives_role_to_mobile_account_and_login_uses_mobile_password(): void
    {
        Sanctum::actingAs($this->admin);
        $subUnit = SubUnit::factory()->create();
        $employee = $this->activeEmployeeIn($subUnit, ['nik' => '20230007']);
        $mobile = $this->mobileAccount($employee, 'Mobile#123');
        $managed = $this->activeEmployeeIn($subUnit);

        $this->postJson('/api/v1/admin-accounts', [
            'employee_id' => $employee->id,
            'role' => 'Admin Sub Unit',
            'sub_unit_id' => $subUnit->id,
            'managed_employee_ids' => [$employee->id, $managed->id],
        ])
            ->assertCreated()
            ->assertJsonPath('data.id', $mobile->id)
            ->assertJsonPath('data.nik', '20230007')
            ->assertJsonPath('data.name', $employee->name)
            ->assertJsonPath('data.role', 'Admin Sub Unit')
            ->assertJsonPath('data.sub_unit.id', $subUnit->id)
            ->assertJsonPath('data.managed_employees', ['total' => 2, 'in_sub_unit' => 2, 'other_sub_units' => 0])
            ->assertJsonPath('data.is_active', true);

        // Login web memakai pengenal & kata sandi akun mobile.
        $this->postJson('/api/v1/login', ['login' => '20230007', 'password' => 'Mobile#123'])->assertOk();
        $this->assertSame(1, User::query()->where('employee_id', $employee->id)->count());
    }

    public function test_superadmin_ignores_sub_unit_and_managed_employees(): void
    {
        Sanctum::actingAs($this->admin);
        $employee = $this->activeEmployeeIn();
        $this->mobileAccount($employee);

        $this->postJson('/api/v1/admin-accounts', [
            'employee_id' => $employee->id, 'role' => 'Superadmin',
            'sub_unit_id' => SubUnit::factory()->create()->id, 'managed_employee_ids' => [$employee->id],
        ])
            ->assertCreated()
            ->assertJsonPath('data.sub_unit', null)
            ->assertJsonPath('data.managed_employees', null);
        $this->assertSame(0, User::query()->where('employee_id', $employee->id)->first()->managedEmployees()->count());
    }

    public function test_sub_unit_admin_needs_sub_unit_and_managed_employees(): void
    {
        Sanctum::actingAs($this->admin);
        $employee = $this->activeEmployeeIn();
        $mobile = $this->mobileAccount($employee);

        $this->postJson('/api/v1/admin-accounts', ['employee_id' => $employee->id, 'role' => 'Admin Sub Unit', 'managed_employee_ids' => [$employee->id]])
            ->assertUnprocessable()
            ->assertJsonPath('errors.sub_unit_id.0', 'Sub unit wajib dipilih untuk Admin Sub Unit');
        $this->postJson('/api/v1/admin-accounts', ['employee_id' => $employee->id, 'role' => 'Admin Sub Unit', 'sub_unit_id' => SubUnit::factory()->create()->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.managed_employee_ids.0', 'Pilih minimal satu karyawan yang dikelola.');

        // Gagal = peran tidak ikut tersimpan.
        $this->assertNull($mobile->refresh()->role);
    }

    public function test_employee_needs_active_mobile_account_without_role(): void
    {
        Sanctum::actingAs($this->admin);
        $withoutMobile = $this->activeEmployeeIn();
        $withRole = $this->activeEmployeeIn();
        User::factory()->create(['employee_id' => $withRole->id]);
        $inactive = Employee::factory()->create(['active_status' => EmployeeActiveStatus::Inactive->value]);

        $this->postJson('/api/v1/admin-accounts', ['employee_id' => $withoutMobile->id, 'role' => 'Superadmin'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_id.0', 'Karyawan belum punya akun mobile. Buat dulu di menu Akun & Perangkat.');
        $this->postJson('/api/v1/admin-accounts', ['employee_id' => $withRole->id, 'role' => 'Superadmin'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_id.0', 'Karyawan ini sudah punya akun role');
        $this->postJson('/api/v1/admin-accounts', ['employee_id' => $inactive->id, 'role' => 'Superadmin'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.employee_id.0', 'Karyawan sudah nonaktif');
        $this->postJson('/api/v1/admin-accounts', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['employee_id', 'role']);
    }

    public function test_update_role_and_sub_unit_keeps_or_resets_managed_list(): void
    {
        Sanctum::actingAs($this->admin);
        $gunungMas = SubUnit::factory()->create();
        $kertamanah = SubUnit::factory()->create();
        $employee = $this->activeEmployeeIn($gunungMas);
        $user = User::factory()->subUnitAdmin($gunungMas)->create(['employee_id' => $employee->id, 'password' => 'Lama#1234']);
        $user->managedEmployees()->attach($employee->id);
        $kertamanahEmployee = $this->activeEmployeeIn($kertamanah);

        // Ganti sub unit: daftar tetap; kata sandi tidak tersentuh.
        $this->putJson("/api/v1/admin-accounts/{$user->id}", ['role' => 'Admin Sub Unit', 'sub_unit_id' => $kertamanah->id, 'password' => 'Baru#5678'])
            ->assertOk()
            ->assertJsonPath('data.sub_unit.id', $kertamanah->id)
            ->assertJsonPath('data.managed_employees', ['total' => 1, 'in_sub_unit' => 0, 'other_sub_units' => 1]);
        $this->assertTrue(Hash::check('Lama#1234', $user->refresh()->password));

        // Admin Sub Unit -> Superadmin: daftar dihapus.
        $this->putJson("/api/v1/admin-accounts/{$user->id}", ['role' => 'Superadmin'])
            ->assertOk()
            ->assertJsonPath('data.managed_employees', null);
        $this->assertSame(0, $user->managedEmployees()->count());

        // Superadmin -> Admin Sub Unit: daftar bawaan = karyawan aktif di sub unit baru.
        $this->putJson("/api/v1/admin-accounts/{$user->id}", ['role' => 'Admin Sub Unit', 'sub_unit_id' => $kertamanah->id])
            ->assertOk()
            ->assertJsonPath('data.managed_employees', ['total' => 1, 'in_sub_unit' => 1, 'other_sub_units' => 0]);
        $this->assertSame([$kertamanahEmployee->id], $user->managedEmployees()->pluck('employees.id')->all());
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

    public function test_delete_revokes_role_but_keeps_mobile_account(): void
    {
        Sanctum::actingAs($this->admin);
        $employee = $this->activeEmployeeIn();
        $user = User::factory()->subUnitAdmin()->create(['employee_id' => $employee->id]);
        $user->managedEmployees()->attach($employee->id);
        $user->createToken('dashboard');
        $user->createToken(MobileTokenService::TOKEN_NAME_PREFIX.'perangkat');

        $this->deleteJson("/api/v1/admin-accounts/{$user->id}")->assertOk();

        $user->refresh();
        $this->assertNull($user->role);
        $this->assertNull($user->sub_unit_id);
        $this->assertTrue($user->is_active);
        $this->assertSame(0, $user->managedEmployees()->count());
        $this->assertSame([MobileTokenService::TOKEN_NAME_PREFIX.'perangkat'], $user->tokens()->pluck('name')->all());

        // Akun tanpa karyawan (akun awal seeder) tetap dihapus.
        $seeded = User::factory()->subUnitAdmin()->create();
        $this->deleteJson("/api/v1/admin-accounts/{$seeded->id}")->assertOk();
        $this->assertModelMissing($seeded);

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

        $this->putJson("/api/v1/admin-accounts/{$this->admin->id}", ['role' => 'Admin Sub Unit', 'sub_unit_id' => SubUnit::factory()->create()->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.role.0', 'Superadmin aktif terakhir tidak boleh diturunkan perannya');

        // Dengan Admin SDM aktif lain, penurunan peran boleh.
        User::factory()->create();
        $this->putJson("/api/v1/admin-accounts/{$this->admin->id}", ['role' => 'Admin Sub Unit', 'sub_unit_id' => SubUnit::factory()->create()->id])->assertOk();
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

    /** Karyawan aktif yang menjabat di sub unit tersebut (bawaan: sub unit baru). */
    private function activeEmployeeIn(?SubUnit $subUnit = null, array $attributes = []): Employee
    {
        $assignment = PositionAssignment::factory()->create(['sub_unit_id' => ($subUnit ?? SubUnit::factory()->create())->id]);
        $assignment->employee->update(['active_status' => EmployeeActiveStatus::Active->value, ...$attributes]);

        return $assignment->employee->refresh();
    }

    /** Akun mobile (tanpa peran) milik karyawan, pengenalnya disalin dari data karyawan. */
    private function mobileAccount(Employee $employee, string $password = 'password'): User
    {
        return User::factory()->create([
            'employee_id' => $employee->id, 'role' => null, 'name' => $employee->name, 'nik' => $employee->nik,
            'email' => null, 'registration_number' => $employee->registration_number, 'password' => $password,
        ]);
    }
}
